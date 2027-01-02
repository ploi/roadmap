<?php

use App\Models\Item;
use App\Models\User;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

function signInWithSso(User $user): void
{
    Socialite::fake('sso', SocialiteUser::fake([
        'id' => 'sso-id',
        'name' => 'Vera',
        'email' => $user->email,
    ]));

    test()->get('/oauth/callback')->assertRedirect(route('home'));
}

test('the first sso sign in revokes all earlier access to an account with an unconfirmed email', function () {
    $user = createUser(['email_verified_at' => null]);
    $user->forceFill([
        'two_factor_secret' => 'secret',
        'two_factor_recovery_codes' => 'codes',
        'two_factor_confirmed_at' => now(),
        'pending_email' => 'attacker@example.com',
        'remember_token' => 'old-remember-token',
    ])->save();
    $user->createToken('old token');
    createPasskeyFor($user);
    $item = Item::factory()->for($user)->create();

    signInWithSso($user);

    $this->assertAuthenticatedAs($user);
    expect($user->refresh())
        ->hasVerifiedEmail()->toBeTrue()
        ->two_factor_secret->toBeNull()
        ->two_factor_recovery_codes->toBeNull()
        ->two_factor_confirmed_at->toBeNull()
        ->pending_email->toBeNull()
        ->remember_token->not->toBe('old-remember-token')
        ->and($user->tokens()->count())->toBe(0)
        ->and($user->passkeys()->count())->toBe(0)
        ->and($user->userSocials()->count())->toBe(1)
        ->and($item->fresh()->user_id)->toBe($user->id);

    auth()->logout();

    $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('the first sso sign in ends open sessions of an account with an unconfirmed email', function () {
    $this->post(route('register'), [
        'name' => 'Vera',
        'email' => 'vera@example.com',
        'password' => 'D&#t@EVMXhfkpx*kLv3F',
        'password_confirmation' => 'D&#t@EVMXhfkpx*kLv3F',
    ]);
    $this->get(route('profile'))->assertOk();
    $attackerSession = session()->all();

    $this->flushSession();
    auth()->forgetGuards();
    signInWithSso(User::query()->where('email', 'vera@example.com')->firstOrFail());
    $this->get(route('profile'))->assertOk();

    $this->flushSession();
    auth()->forgetGuards();
    $this->withSession($attackerSession)->get(route('profile'))->assertRedirect(route('login'));
});

test('the first sso sign in keeps the password and tokens of an account with a confirmed email', function () {
    $user = createUser();
    $user->createToken('token');
    createPasskeyFor($user);

    signInWithSso($user);
    auth()->logout();

    expect($user->tokens()->count())->toBe(1)
        ->and($user->passkeys()->count())->toBe(1)
        ->and($user->userSocials()->count())->toBe(1);

    $this->post(route('login'), ['email' => $user->email, 'password' => 'password']);
    $this->assertAuthenticatedAs($user);
});
