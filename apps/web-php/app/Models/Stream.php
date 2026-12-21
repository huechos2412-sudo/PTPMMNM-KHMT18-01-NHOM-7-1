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
        'category',
        'media_type',
        'media_url',
        'thumbnail_path',
    ];

    protected function casts(): array
    {
        return [
            'is_live' => 'boolean',
            'spam_threshold' => 'float',
        ];
    }

    public function scopePubliclyDiscoverable(Builder $query): Builder
    {
        return $query
            ->where('visibility', 'public')
            ->whereIn('status', ['live', 'ended']);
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
