<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Stream extends Model
{
    protected $fillable = [
        'owner_id',
        'title',
        'description',
        'stream_source_url',
        'is_live',
        'spam_threshold',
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

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }
}
