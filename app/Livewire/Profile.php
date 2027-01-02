<?php

namespace App\Livewire;

use Closure;
use Throwable;
use ResourceBundle;
use App\Models\User;
use Livewire\Component;
use Illuminate\Support\Str;
use Filament\Actions\Action;
use Laravel\Fortify\Fortify;
use Filament\Actions\BulkAction;
use App\Settings\GeneralSettings;
use Webauthn\PublicKeyCredential;
use Filament\Support\Colors\Color;
use Illuminate\Support\Facades\Log;
use App\SocialProviders\SsoProvider;
use Illuminate\Support\Facades\Http;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Alignment;
use Filament\Forms\Contracts\HasForms;
use Filament\Schemas\Components\Group;
use Laravel\Passkeys\Support\WebAuthn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use App\Notifications\VerifyEmailChange;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Webauthn\Exception\WebauthnException;
use Filament\Actions\Contracts\HasActions;
use Laravel\Passkeys\Actions\StorePasskey;
use Filament\Forms\Components\CheckboxList;
use Laravel\Passkeys\Actions\DeletePasskey;
use Illuminate\Database\Eloquent\Collection;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Tables\Concerns\InteractsWithTable;
use Webauthn\PublicKeyCredentialCreationOptions;
use Filament\Actions\Concerns\InteractsWithActions;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

class Profile extends Component implements HasForms, HasTable, HasActions
{
    use InteractsWithForms, InteractsWithTable, InteractsWithActions;

    public $name;
    public $email;
    public $username;
    public $locale;
    public $per_page_setting;
    public $notification_settings;
    public $date_locale;
    public $hide_from_leaderboard;
    public ?string $newMcpToken = null;
    public User $user;

    public function mount(): void
    {
        $this->user = auth()->user();

        $this->form->fill([
            'name' => $this->user->name,
            'username' => $this->user->username,
            'email' => $this->user->email,
            'notification_settings' => $this->user->notification_settings,
            'per_page_setting' => $this->user->per_page_setting ?? [5],
            'locale' => $this->user->locale,
            'date_locale' => $this->user->date_locale,
            'hide_from_leaderboard' => $this->user->hide_from_leaderboard,
        ]);
    }

    protected function getFormSchema(): array
    {
        return [
            Tabs::make('profile')
                ->persistTabInQueryString()
                ->tabs([
                    Tab::make(trans('profile.tabs.account'))
                        ->key('account', isInheritable: false)
                        ->icon('heroicon-o-user')
                        ->columns()
                        ->schema([
                            TextInput::make('name')->label(trans('auth.name'))->required(),
                            TextInput::make('username')
                                ->label(trans('profile.username'))
                                ->helperText(trans('profile.username_description'))
                                ->required()
                                ->rules([
                                    'alpha_dash'
                                ])
                                ->mutateStateForValidationUsing(fn (?string $state) => Str::lower($state))
                                ->unique(table: User::class, column: 'username', ignorable: auth()->user()),
                            TextInput::make('email')
                                ->label(trans('auth.email'))
                                ->required()
                                ->email()
                                ->unique(table: User::class, column: 'email', ignorable: auth()->user()),
                            Select::make('locale')->label(trans('auth.locale'))->options($this->locales)->placeholder(trans('auth.locale_null_value'))->searchable(),
                            Select::make('date_locale')->label(trans('auth.date_locale'))->options($this->locales)->placeholder(trans('auth.date_locale_null_value'))->searchable(),
                            $this->getSaveFormActions(),
                            View::make('livewire.profile.delete-account')->columnSpanFull(),
                        ]),

                    Tab::make(trans('profile.tabs.preferences'))
                        ->key('preferences', isInheritable: false)
                        ->icon('heroicon-o-adjustments-horizontal')
                        ->columns()
                        ->schema([
                            CheckboxList::make('notification_settings')
                                ->label(trans('profile.notification_settings'))
                                ->options([
                                    'receive_mention_notifications' => trans('profile.receive_mention_notifications'),
                                    'receive_comment_reply_notifications' => trans('profile.receive_comment_reply_notifications'),
                                ]),

                            Group::make([
                                Select::make('per_page_setting')
                                    ->label(trans('profile.per-page-setting'))
                                    ->multiple()
                                    ->options([
                                        5 => '5',
                                        10 => '10',
                                        15 => '15',
                                        25 => '25',
                                        50 => '50',
                                    ])
                                    ->required()
                                    ->helperText(trans('profile.per-page-setting-helper'))
                                    ->rules(['array', 'in:5,10,15,25,50']),

                                Toggle::make('hide_from_leaderboard')
                                    ->label(trans('profile.hide-from-leaderboard'))
                                    ->helperText(trans('profile.hide-from-leaderboard-helper')),
                            ]),

                            $this->getSaveFormActions(),
                        ]),

                    Tab::make(trans('profile.tabs.security'))
                        ->key('security', isInheritable: false)
                        ->icon('heroicon-o-shield-check')
                        ->schema([
                            View::make('livewire.profile.two-factor')
                                ->viewData(fn (): array => $this->getTwoFactorViewData()),

                            View::make('livewire.profile.passkeys')
                                ->visible(fn (): bool => app(GeneralSettings::class)->enable_passkeys)
                                ->viewData(fn (): array => [
                                    'passkeys' => $this->user->passkeys()->latest()->get(),
                                ]),
                        ]),

                    Tab::make(trans('profile.mcp.heading'))
                        ->key('mcp', isInheritable: false)
                        ->icon('heroicon-o-command-line')
                        ->visible(fn (): bool => app(GeneralSettings::class)->enable_mcp)
                        ->schema([
                            View::make('livewire.profile.mcp-tokens')
                                ->viewData(fn (): array => [
                                    'mcpTokens' => $this->user->tokens()->latest()->get(),
                                ]),
                        ]),

                    Tab::make(trans('profile.social-login'))
                        ->key('social-login', isInheritable: false)
                        ->icon('heroicon-o-link')
                        ->visible(fn (): bool => SsoProvider::isEnabled())
                        ->schema([
                            View::make('livewire.profile.social-login'),
                        ]),
                ]),
        ];
    }

    /**
     * The save button shown at the bottom of each tab that holds form fields.
     */
    protected function getSaveFormActions(): Actions
    {
        return Actions::make([
            Action::make('save')
                ->label(trans('profile.save'))
                ->submit('submit'),
        ])->columnSpanFull();
    }

    /**
     * @return array{twoFactorEnabled: bool, twoFactorConfirmed: bool, twoFactorQrCode: ?string, twoFactorSetupKey: ?string, recoveryCodes: array<int, string>}
     */
    protected function getTwoFactorViewData(): array
    {
        $twoFactorEnabled = ! is_null($this->user->two_factor_secret);
        $twoFactorConfirmed = ! is_null($this->user->two_factor_confirmed_at);

        return [
            'twoFactorEnabled' => $twoFactorEnabled,
            'twoFactorConfirmed' => $twoFactorConfirmed,
            'twoFactorQrCode' => $twoFactorEnabled ? $this->user->twoFactorQrCodeSvg() : null,
            'twoFactorSetupKey' => $twoFactorEnabled
                ? Fortify::currentEncrypter()->decrypt($this->user->two_factor_secret)
                : null,
            'recoveryCodes' => $twoFactorConfirmed ? $this->user->recoveryCodes() : [],
        ];
    }

    public function submit(): void
    {
        $data = $this->form->getState();

        $emailChanged = $this->user->email !== $data['email'];

        if ($emailChanged) {
            // Store the pending email and send verification
            $this->user->update([
                'name' => $data['name'],
                'username' => $data['username'],
                'notification_settings' => $data['notification_settings'],
                'per_page_setting' => $data['per_page_setting'],
                'locale' => $data['locale'],
                'date_locale' => $data['date_locale'],
                'hide_from_leaderboard' => $data['hide_from_leaderboard'],
                'pending_email' => $data['email'],
                'pending_email_verified_at' => null,
            ]);

            // Send verification email to the new email address
            $tempUser = clone $this->user;
            $tempUser->email = $data['email'];
            $tempUser->notify(new VerifyEmailChange($data['email']));

            Notification::make('email-verification-sent')
                ->title('Email Verification Required')
                ->body('A verification link has been sent to your new email address. Please verify it to complete the change.')
                ->warning()
                ->send();
        } else {
            $this->user->update([
                'name' => $data['name'],
                'username' => $data['username'],
                'notification_settings' => $data['notification_settings'],
                'per_page_setting' => $data['per_page_setting'],
                'locale' => $data['locale'],
                'date_locale' => $data['date_locale'],
                'hide_from_leaderboard' => $data['hide_from_leaderboard'],
            ]);
        }

        if ($this->user->wasChanged('locale', 'date_locale')) {
            Notification::make('profile')
                ->title('Profile')
                ->body('Refresh the page to show locale changes.')
                ->info()
                ->send();
        }

        if (!$emailChanged) {
            Notification::make('profile-saved')
                ->title('Profile')
                ->body('Profile has been saved')
                ->success()
                ->send();
        }
    }

    public function logout()
    {
        auth()->logout();

        return redirect()->route('home');
    }

    public function logoutAction(): Action
    {
        return Action::make('logout')
            ->label(trans('profile.logout'))
            ->requiresConfirmation()
            ->modalAlignment(Alignment::Left)
            ->modalDescription('Are you sure you want to do this?')
            ->color(Color::Slate)
            ->action(fn () => $this->logout());
    }

    public function deleteAction(): Action
    {
        return Action::make('delete')
            ->label(trans('profile.delete-account'))
            ->color(Color::Red)
            ->requiresConfirmation()
            ->modalAlignment(Alignment::Left)
            ->modalDescription('Are you sure you want to do this?')
            ->schema([
                TextInput::make('email')
                    ->email()
                    ->required()
                    ->helperText('Enter your account\'s email address to delete your account')
                    ->in([auth()->user()->email])
            ])
            ->action(fn () => $this->delete());
    }
    public function viewProfileAction(): Action
    {
        return Action::make('public')
            ->label(trans('profile.view-public-profile'))
            ->color(Color::Slate)
            ->url(fn () => route('public-user', auth()->user()->username));
    }

    public function delete()
    {
        auth()->user()->delete();

        auth()->logout();

        return redirect()->route('home');
    }

    /**
     * Begin two-factor enrollment: generate a secret + recovery codes.
     * The user must then scan the QR code and confirm with a valid code.
     */
    public function enableTwoFactorAction(): Action
    {
        return Action::make('enableTwoFactor')
            ->label(trans('profile.two_factor.enable'))
            ->color(Color::Blue)
            ->schema([
                TextInput::make('current_password')
                    ->label(trans('auth.password'))
                    ->password()
                    ->required()
                    ->rule('current_password'),
            ])
            ->action(function () {
                app(EnableTwoFactorAuthentication::class)($this->user);

                $this->user->refresh();

                Notification::make('two-factor-enabled')
                    ->title(trans('profile.two_factor.enabled_notification'))
                    ->success()
                    ->send();
            });
    }

    /**
     * Confirm enrollment by verifying a code from the authenticator app.
     */
    public function confirmTwoFactorAction(): Action
    {
        return Action::make('confirmTwoFactor')
            ->label(trans('profile.two_factor.confirm'))
            ->color(Color::Blue)
            ->schema([
                TextInput::make('code')
                    ->label(trans('profile.two_factor.code'))
                    ->required()
                    ->rule(fn (): Closure => function (string $attribute, $value, Closure $fail) {
                        if (empty($this->user->two_factor_secret) ||
                            ! app(TwoFactorAuthenticationProvider::class)->verify(
                                Fortify::currentEncrypter()->decrypt($this->user->two_factor_secret),
                                $value
                            )) {
                            $fail(trans('profile.two_factor.invalid_code'));
                        }
                    }),
            ])
            ->action(function () {
                // The code has already been verified by the field rule above;
                // verifying again here would trip Fortify's replay protection.
                $this->user->forceFill(['two_factor_confirmed_at' => now()])->save();
                $this->user->refresh();

                TwoFactorAuthenticationConfirmed::dispatch($this->user);

                Notification::make('two-factor-confirmed')
                    ->title(trans('profile.two_factor.confirmed_notification'))
                    ->success()
                    ->send();
            });
    }

    /**
     * Cancel an in-progress enrollment that was never confirmed.
     */
    public function cancelTwoFactorAction(): Action
    {
        return Action::make('cancelTwoFactor')
            ->label(trans('profile.two_factor.cancel'))
            ->color(Color::Slate)
            ->action(function () {
                app(DisableTwoFactorAuthentication::class)($this->user);

                $this->user->refresh();
            });
    }

    /**
     * Generate a fresh set of recovery codes, invalidating the old ones.
     */
    public function regenerateRecoveryCodesAction(): Action
    {
        return Action::make('regenerateRecoveryCodes')
            ->label(trans('profile.two_factor.regenerate_codes'))
            ->color(Color::Slate)
            ->requiresConfirmation()
            ->modalAlignment(Alignment::Left)
            ->action(function () {
                app(GenerateNewRecoveryCodes::class)($this->user);

                $this->user->refresh();

                Notification::make('recovery-codes-regenerated')
                    ->title(trans('profile.two_factor.codes_regenerated_notification'))
                    ->success()
                    ->send();
            });
    }

    /**
     * Disable two-factor authentication after confirming the password.
     */
    public function disableTwoFactorAction(): Action
    {
        return Action::make('disableTwoFactor')
            ->label(trans('profile.two_factor.disable'))
            ->color(Color::Red)
            ->requiresConfirmation()
            ->modalAlignment(Alignment::Left)
            ->modalDescription(trans('profile.two_factor.disable_confirmation'))
            ->schema([
                TextInput::make('current_password')
                    ->label(trans('auth.password'))
                    ->password()
                    ->required()
                    ->rule('current_password'),
            ])
            ->action(function () {
                app(DisableTwoFactorAuthentication::class)($this->user);

                $this->user->refresh();

                Notification::make('two-factor-disabled')
                    ->title(trans('profile.two_factor.disabled_notification'))
                    ->success()
                    ->send();
            });
    }

    /**
     * Begin registering a passkey after confirming the password.
     *
     * The creation options are kept in the session and sent to the browser, which
     * asks the authenticator for a new credential and hands it back to
     * finishPasskeyRegistration(). Only this action puts options in the session,
     * so finishing a registration always follows a password confirmation.
     */
    public function addPasskeyAction(): Action
    {
        return Action::make('addPasskey')
            ->label(trans('profile.passkeys.add'))
            ->visible(fn (): bool => app(GeneralSettings::class)->enable_passkeys)
            ->color(Color::Blue)
            ->modalWidth('md')
            ->schema([
                TextInput::make('name')
                    ->label(trans('profile.passkeys.name'))
                    ->placeholder(trans('profile.passkeys.name_placeholder'))
                    ->required()
                    ->maxLength(255),
                TextInput::make('current_password')
                    ->label(trans('auth.password'))
                    ->password()
                    ->required()
                    ->rule('current_password'),
            ])
            ->action(function (array $data) {
                $options = app(GenerateRegistrationOptions::class)($this->user);

                session()->put('passkey.registration', [
                    'name' => $data['name'],
                    'options' => WebAuthn::toJson($options),
                ]);

                $this->dispatch('passkey-registration-started', options: WebAuthn::toBrowserArray($options));
            });
    }

    /**
     * Verify and store the credential the browser created for the pending registration.
     *
     * @param  array<string, mixed>  $credential
     */
    public function finishPasskeyRegistration(array $credential): void
    {
        abort_unless(app(GeneralSettings::class)->enable_passkeys, 404);

        $registration = session()->pull('passkey.registration');

        if (! is_array($registration)) {
            $this->sendPasskeyFailedNotification(trans('profile.passkeys.registration_expired'));

            return;
        }

        try {
            $publicKeyCredential = WebAuthn::fromJson(json_encode($credential, JSON_THROW_ON_ERROR), PublicKeyCredential::class);
        } catch (Throwable) {
            $this->sendPasskeyFailedNotification(trans('profile.passkeys.registration_failed'));

            return;
        }

        try {
            app(StorePasskey::class)(
                $this->user,
                $registration['name'],
                $publicKeyCredential,
                WebAuthn::fromJson($registration['options'], PublicKeyCredentialCreationOptions::class),
            );
        } catch (InvalidPasskeyException) {
            $this->sendPasskeyFailedNotification(trans('profile.passkeys.registration_failed'));

            return;
        } catch (WebauthnException $exception) {
            Log::warning('Passkey registration rejected', [
                'exception' => $exception::class,
                'reason' => $exception->getMessage(),
            ]);

            $this->sendPasskeyFailedNotification(trans('profile.passkeys.registration_failed'));

            return;
        }

        Notification::make('passkey-added')
            ->title(trans('profile.passkeys.added_notification'))
            ->success()
            ->send();
    }

    /**
     * Remove one of the user's own passkeys after confirming the password.
     */
    public function deletePasskeyAction(): Action
    {
        return Action::make('deletePasskey')
            ->label(trans('profile.passkeys.remove'))
            ->color(Color::Red)
            ->link()
            ->requiresConfirmation()
            ->modalAlignment(Alignment::Left)
            ->modalDescription(trans('profile.passkeys.remove_confirmation'))
            ->schema([
                TextInput::make('current_password')
                    ->label(trans('auth.password'))
                    ->password()
                    ->required()
                    ->rule('current_password'),
            ])
            ->action(function (array $arguments) {
                $passkey = $this->user->passkeys()->findOrFail((int) ($arguments['passkey'] ?? 0));

                app(DeletePasskey::class)($this->user, $passkey);

                Notification::make('passkey-removed')
                    ->title(trans('profile.passkeys.removed_notification'))
                    ->success()
                    ->send();
            });
    }

    protected function sendPasskeyFailedNotification(string $message): void
    {
        Notification::make('passkey-failed')
            ->title($message)
            ->danger()
            ->send();
    }

    /**
     * Create a personal access token for connecting an MCP client, the plain text token is only shown once.
     */
    public function createMcpTokenAction(): Action
    {
        return Action::make('createMcpToken')
            ->label(trans('profile.mcp.create_token'))
            ->visible(fn (): bool => app(GeneralSettings::class)->enable_mcp)
            ->color(Color::Blue)
            ->modalWidth('md')
            ->schema([
                TextInput::make('name')
                    ->label(trans('profile.mcp.token_name'))
                    ->placeholder(trans('profile.mcp.token_name_placeholder'))
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (array $data) {
                $this->newMcpToken = $this->user->createToken($data['name'])->plainTextToken;

                Notification::make('mcp-token-created')
                    ->title(trans('profile.mcp.token_created_notification'))
                    ->success()
                    ->send();
            });
    }

    /**
     * Revoke one of the user's own personal access tokens.
     */
    public function revokeMcpTokenAction(): Action
    {
        return Action::make('revokeMcpToken')
            ->label(trans('profile.mcp.revoke'))
            ->color(Color::Red)
            ->link()
            ->requiresConfirmation()
            ->modalAlignment(Alignment::Left)
            ->modalDescription(trans('profile.mcp.revoke_confirmation'))
            ->action(function (array $arguments) {
                $this->user->tokens()->whereKey((int) ($arguments['token'] ?? 0))->delete();

                $this->newMcpToken = null;

                Notification::make('mcp-token-revoked')
                    ->title(trans('profile.mcp.token_revoked_notification'))
                    ->success()
                    ->send();
            });
    }

    public function getLocalesProperty(): array
    {
        $locales = ResourceBundle::getLocales('');

        return collect($locales)
            ->mapWithKeys(fn ($locale) => [$locale => $locale])
            ->toArray();
    }

    public function render()
    {
        return view('livewire.profile');
    }

    protected function getTableQuery(): Builder
    {
        return auth()->user()->userSocials()->latest()->getQuery();
    }

    protected function getTableColumns(): array
    {
        return [
            TextColumn::make('name'),
            TextColumn::make('provider'),
            TextColumn::make('created_at')->label('Date')->sortable()->dateTime(),
        ];
    }

    protected function getTableBulkActions(): array
    {
        return [
            BulkAction::make('delete')
                ->action(function (Collection $records) {
                    foreach ($records as $record) {
                        $endpoint = config('services.sso.endpoints.revoke') ?? config('services.sso.url') . '/api/oauth/revoke';

                        $client = Http::withToken($record->access_token)->timeout(5);

                        if (config('services.sso.http_verify') === false) {
                            $client->withoutVerifying();
                        }

                        $client->delete($endpoint);

                        $record->delete();
                    }
                })
                ->deselectRecordsAfterCompletion()
                ->requiresConfirmation()
                ->color('danger')
                ->icon('heroicon-o-trash'),

        ];
    }
}
