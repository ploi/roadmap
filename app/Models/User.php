<?php

namespace App\Models;

use Filament\Panel;
use App\Enums\UserRole;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use App\Settings\GeneralSettings;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Support\Facades\Hash;
use Filament\Models\Contracts\HasAvatar;
use Illuminate\Notifications\Notifiable;
use Filament\Models\Contracts\FilamentUser;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class User extends Authenticatable implements FilamentUser, HasAvatar, MustVerifyEmail, PasskeyUser
{
    use HasApiTokens, HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    protected $fillable = [
        'name',
        'role',
        'email',
        'username',
        'password',
        'notification_settings',
        'per_page_setting',
        'locale',
        'date_locale',
        'hide_from_leaderboard',
        'pending_email',
        'pending_email_verified_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'pending_email_verified_at' => 'datetime',
        'notification_settings' => 'array',
        'per_page_setting' => 'array',
        'role' => UserRole::class,
        'hide_from_leaderboard' => 'boolean',
    ];

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->hasAdminAccess();
    }

    public function hasAdminAccess(): bool
    {
        return in_array($this->role, [UserRole::Admin, UserRole::Employee]);
    }

    public function canImpersonate(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function hasRole(UserRole ...$roles): bool
    {
        return in_array($this->role, $roles);
    }

    public function getGravatar($size = 150): string
    {
        return sprintf(
            '%s/%s?s=%d',
            config('services.gravatar.base_url'),
            md5(strtolower(trim(Arr::get($this->attributes, 'email')))),
            (int)$size
        );
    }

    public function getFilamentAvatarUrl(): ?string
    {
        return $this->getGravatar();
    }

    public function items()
    {
        return $this->hasMany(Item::class);
    }

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_member')->using(ProjectMember::class);
    }

    public function votes(): HasMany
    {
        return $this->hasMany(Vote::class);
    }

    public function votedItems()
    {
        return $this
            ->hasManyThrough(Item::class, Vote::class, 'user_id', 'items.id', 'id', 'model_id')
            ->where('votes.model_type', Item::class);
    }

    public function comments()
    {
        return $this->hasMany(Comment::class);
    }

    public function assignedItems()
    {
        return $this->belongsToMany(Item::class, 'item_user');
    }

    public function commentedItems()
    {
        return $this->hasManyThrough(
            Item::class,
            Comment::class,
            'user_id',
            'id',
            'id',
            'item_id'
        )->withMax('comments', 'created_at')->distinct('comments.item_id');
    }

    public function mentions()
    {
        return $this
            ->morphedByMany(Comment::class, 'model', 'mentions', 'recipient_id')
            ->where('recipient_type', User::class);
    }

    public function userSocials()
    {
        return $this->hasMany(UserSocial::class);
    }

    public function wantsNotification($type)
    {
        return in_array($type, $this->notification_settings ?? []);
    }

    public function needsToVerifyEmail() : bool
    {
        return app(GeneralSettings::class)->users_must_verify_email &&
             !auth()->user()->hasVerifiedEmail();
    }

    public function isSubscribedToItem(Item $item): bool
    {
        return $item->subscribedVotes()->where('user_id', $this->id)->exists();
    }

    public function toggleVoteSubscription(int $id, string $type)
    {
        $vote = Vote::where('model_id', $id)
            ->where('model_type', $type)
            ->where('user_id', $this->id)
            ->first();

        if (!$vote) {
            return;
        }

        $vote->update(['subscribed' => !$vote->subscribed]);
    }

    /**
     * Remove everything that gives access to this account.
     *
     * The password is replaced instead of emptied, because AuthenticateSession only ends the open sessions of users
     * that have a password.
     */
    public function revokeAccess(): void
    {
        $this->forceFill([
            'password' => Hash::make(Str::random(60)),
            'remember_token' => Str::random(60),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'pending_email' => null,
        ])->save();

        $this->tokens()->delete();
        $this->passkeys()->delete();
    }

    /**
     * Mentions and profile links identify a user by username, so users with the same name each get their own.
     */
    private static function generateUniqueUsername(string $name): string
    {
        $baseUsername = Str::slug($name) ?: 'user';
        $username = $baseUsername;
        $suffix = 2;

        while (self::query()->where('username', $username)->exists()) {
            $username = "{$baseUsername}-{$suffix}";
            $suffix++;
        }

        return $username;
    }

    public static function booted()
    {
        static::creating(function (self $user) {
            $user->username = self::generateUniqueUsername($user->name);
            $user->notification_settings = [
                'receive_mention_notifications',
                'receive_comment_reply_notifications',
            ];
            $user->per_page_setting = ['5','15','25'];
        });

        static::updating(function (self $user) {
            $user->username = Str::lower($user->username);
        });
    }
}
