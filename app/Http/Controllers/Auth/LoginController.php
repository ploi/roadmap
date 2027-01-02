<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use App\Models\UserSocial;
use Illuminate\Http\Request;
use App\Settings\GeneralSettings;
use App\Http\Controllers\Controller;
use App\SocialProviders\SsoProvider;
use App\Providers\RouteServiceProvider;
use Illuminate\Support\Facades\Session;
use Laravel\Socialite\Facades\Socialite;
use Illuminate\Foundation\Auth\AuthenticatesUsers;

class LoginController extends Controller
{
    use AuthenticatesUsers;

    protected $redirectTo = RouteServiceProvider::HOME;

    public function __construct()
    {
        $this->middleware('guest')->except('logout');
    }

    /**
     * Handle a login request.
     *
     * Mirrors the AuthenticatesUsers trait's login(), but when the credentials
     * are valid and the account has two-factor authentication enabled it
     * redirects to the 2FA challenge instead of completing the login. The user
     * is not authenticated until the challenge is passed. SSO/Socialite logins
     * are unaffected since they authenticate in handleProviderCallback().
     */
    public function login(Request $request)
    {
        $this->validateLogin($request);

        if ($this->hasTooManyLoginAttempts($request)) {
            $this->fireLockoutEvent($request);

            return $this->sendLockoutResponse($request);
        }

        $provider = $this->guard()->getProvider();
        $user = $provider->retrieveByCredentials($this->credentials($request));

        if (! $user || ! $provider->validateCredentials($user, $this->credentials($request))) {
            $this->incrementLoginAttempts($request);

            return $this->sendFailedLoginResponse($request);
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $this->clearLoginAttempts($request);

            $request->session()->put([
                'login.id' => $user->getKey(),
                'login.remember' => $request->boolean('remember'),
            ]);

            return redirect()->route('two-factor.login');
        }

        $this->guard()->login($user, $request->boolean('remember'));

        return $this->sendLoginResponse($request);
    }

    public function redirectToProvider($provider = 'sso')
    {
        return Socialite::driver($provider)->redirect();
    }

    public function handleProviderCallback(Request $request, $provider = 'sso')
    {
        if ($request->input('error') === 'access_denied') {
            return redirect()->route('login')->withErrors([
                'Denied access to login'
            ]);
        }

        $social = Socialite::driver($provider)->user();

        $userSocial = UserSocial::query()
            ->where('provider_id', $social->getId())
            ->where('provider', 'sso')
            ->whereNotNull('provider_id')
            ->first();

        // If we already have a social user, login using that.
        if ($userSocial) {
            $user = $userSocial->user;

            $user->markEmailAsVerified();

            auth()->guard()->login($user, remember: true);

            return redirect()->intended($this->redirectPath());
        }

        $user = User::query()
            ->where('email', $social->getEmail())
            ->first();

        if (!$user) {
            $user = User::create([
                'name' => $social->getName(),
                'email' => $social->getEmail(),
            ]);

            $user->markEmailAsVerified();

            $user->userSocials()->create([
                'name' => $social->getName(),
                'provider' => 'sso',
                'provider_id' => $social->getId(),
                'access_token' => $social->token ? $social->token : null,
                'refresh_token' => $social->refreshToken ? $social->refreshToken : null
            ]);

            auth()->guard()->login($user, remember: true);

            return redirect()->intended($this->redirectPath());
        }

        if ($user && !$userSocial) {
            // Anybody can register with this email address, so only the SSO user has proven to own it.
            if (! $user->hasVerifiedEmail()) {
                $user->revokeAccess();
            }

            $user->userSocials()->create([
                'name' => $social->getName(),
                'provider' => 'sso',
                'provider_id' => $social->getId(),
                'access_token' => $social->token ? $social->token : null,
                'refresh_token' => $social->refreshToken ? $social->refreshToken : null
            ]);

            $user->markEmailAsVerified();

            auth()->guard()->login($user, remember: true);

            return redirect()->intended($this->redirectPath());
        }

        return redirect()->route('home');
    }

    public function showLoginForm(Request $request)
    {
        if ($request->has('intended')) {
            $intended = $request->input('intended');

            if (is_string($intended) && $this->isSafeIntendedUrl($request, $intended)) {
                Session::put('url.intended', $intended);
            } else {
                Session::forget('url.intended');
            }
        }

        if (SsoProvider::isForced()) {
            return to_route('oauth.login');
        }

        return view('auth.login', [
            'hasSsoLoginAvailable' => SsoProvider::isEnabled(),
            'hasPasskeyLoginAvailable' => app(GeneralSettings::class)->enable_passkeys,
        ]);
    }

    private function isSafeIntendedUrl(Request $request, string $intended): bool
    {
        if (str_starts_with($intended, '/')) {
            return ! str_starts_with($intended, '//')
                && ! str_starts_with($intended, '/\\');
        }

        $parts = parse_url($intended);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme === $request->getScheme()
            && strcasecmp($parts['host'], $request->getHost()) === 0
            && $port === $request->getPort();
    }
}
