<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Stream extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'owner_id',
        'title',
        'description',
        'stream_source_url',
        'is_live',
        'status',
        'visibility',
        'spam_threshold',
        'moderation_profile',
        'audience_rating',
        'link_policy',
        'subscriber_only_chat',
        'category',
        'media_type',
        'media_url',
        'thumbnail_path',
    ];

    protected function casts(): array
    {
        return [
            'is_live' => 'boolean',
            'subscriber_only_chat' => 'boolean',
            'spam_threshold' => 'float',
        ];
    }

    /**
     * @return list<string>
     */
    public static function categories(): array
    {
        return ['Trò chơi', 'Âm nhạc', 'Trò chuyện', 'Giáo dục', 'Công nghệ'];
    }

    public function scopePubliclyDiscoverable(Builder $query): Builder
    {
        return $query
            ->where('visibility', 'public')
            ->whereIn('status', ['live', 'ended']);
    }

    public function scopeActuallyLive(Builder $query): Builder
    {
        return $query
            ->where('status', 'live')
            ->where('is_live', true);
    }

    public function isActuallyLive(): bool
    {
        return $this->status === 'live' && (bool) $this->is_live;
    }

    public function statusBadgeText(bool $verbose = false): string
    {
        if ($this->trashed()) {
            return 'ĐÃ XÓA';
        }
        if ($this->visibility === 'hidden') {
            return 'ĐÃ ẨN';
        }
        if ($this->status === 'draft') {
            return 'NHÁP';
        }
        if ($this->isActuallyLive()) {
            return 'TRỰC TIẾP';
        }

        return $verbose ? 'ĐÃ KẾT THÚC' : 'OFFLINE';
    }

    public function fallbackThumbnailUrl(): string
    {
        $file = match (mb_strtolower(trim((string) $this->category))) {
            'trò chơi', 'gaming', 'game' => 'images/live-gaming.svg',
            'âm nhạc', 'music' => 'images/live-music.svg',
            'trò chuyện', 'chat', 'talkshow', 'podcast' => 'images/live-chat.svg',
            'giáo dục', 'education', 'học tập' => 'images/live-education.svg',
            'công nghệ', 'tech', 'lập trình' => 'images/live-tech.svg',
            default => 'images/live-placeholder.svg',
        };

        return asset($file);
    }

    public function thumbnailUrl(): string
    {
        $thumb = trim((string) $this->thumbnail_path);
        if ($thumb !== '') {
            return str_starts_with($thumb, 'http://') || str_starts_with($thumb, 'https://')
                ? $thumb
                : asset('storage/'.ltrim($thumb, '/'));
        }

        if (($this->media_type ?? 'video') === 'image' && filled($this->media_url)) {
            $media = trim((string) $this->media_url);

            return str_starts_with($media, '/')
                ? asset(ltrim($media, '/'))
                : $media;
        }

        return $this->fallbackThumbnailUrl();
    }

    public function isBlockedFor(?User $viewer): bool
    {
        if (! $viewer || $viewer->hasRole('admin') || $viewer->id === $this->owner_id) {
            return false;
        }

        return $this->owner()
            ->whereHas('blockedUsers', fn (Builder $query) => $query->whereKey($viewer->id))
            ->exists();
    }

    public function isVisibleTo(?User $viewer): bool
    {
        if ($viewer?->hasRole('admin') || $viewer?->id === $this->owner_id) {
            return true;
        }

        return $this->visibility === 'public'
            && in_array($this->status, ['live', 'ended'], true)
            && ! $this->isBlockedFor($viewer);
    }

    protected static function booted(): void
    {
        static::creating(function (Stream $stream): void {
            if (! array_key_exists('status', $stream->getAttributes())) {
                $stream->status = $stream->is_live ? 'live' : 'draft';
            }
        });
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }
}
