<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'avatar_path',
        'banner_path',
        'bio',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function streams(): HasMany
    {
        return $this->hasMany(Stream::class, 'owner_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    public function subscriptions(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'channel_subscriptions',
            'subscriber_id',
            'streamer_id',
        )->withTimestamps();
    }

    public function subscribers(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'channel_subscriptions',
            'streamer_id',
            'subscriber_id',
        )->withTimestamps();
    }

    public function blockedUsers(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'channel_blocks',
            'streamer_id',
            'blocked_user_id',
        )
            ->withPivot(['id', 'blocked_by_user_id', 'expires_at'])
            ->where(function ($query): void {
                $query->whereNull('channel_blocks.expires_at')
                    ->orWhere('channel_blocks.expires_at', '>', now());
            })
            ->withTimestamps();
    }

    public function blockedBy(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'channel_blocks',
            'blocked_user_id',
            'streamer_id',
        )
            ->withPivot(['id', 'blocked_by_user_id', 'expires_at'])
            ->where(function ($query): void {
                $query->whereNull('channel_blocks.expires_at')
                    ->orWhere('channel_blocks.expires_at', '>', now());
            })
            ->withTimestamps();
    }

    public function avatarUrl(): ?string
    {
        $path = trim((string) $this->avatar_path);
        if ($path === '') {
            return null;
        }

        return str_starts_with($path, 'http://') || str_starts_with($path, 'https://')
            ? $path
            : asset('storage/'.ltrim($path, '/'));
    }

    public function bannerUrl(): ?string
    {
        $path = trim((string) $this->banner_path);
        if ($path === '') {
            return null;
        }

        return str_starts_with($path, 'http://') || str_starts_with($path, 'https://')
            ? $path
            : asset('storage/'.ltrim($path, '/'));
    }

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }
}
