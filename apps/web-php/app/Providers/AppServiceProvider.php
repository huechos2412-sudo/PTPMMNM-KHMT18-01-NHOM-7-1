<?php

namespace App\Providers;

use App\Contracts\ModerationClientInterface;
use App\Models\Comment;
use App\Models\Stream;
use App\Models\User;
use App\Policies\ChannelPolicy;
use App\Policies\CommentPolicy;
use App\Policies\StreamPolicy;
use App\Services\HttpModerationClient;
use App\Services\MockModerationClient;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ModerationClientInterface::class, function ($app): ModerationClientInterface {
            return match (config('services.moderation.driver', 'http')) {
                'mock' => $app->make(MockModerationClient::class),
                'http' => $app->make(HttpModerationClient::class),
                default => throw new \InvalidArgumentException('Unsupported moderation driver.'),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::before(fn ($user): ?bool => $user->hasRole('admin') ? true : null);
        Gate::policy(Stream::class, StreamPolicy::class);
        Gate::policy(Comment::class, CommentPolicy::class);
        Gate::policy(User::class, ChannelPolicy::class);
        View::composer('layouts.app', function ($view): void {
            $user = auth()->user();
            $sidebarChannels = $user
                ? $user->subscriptions()
                    ->whereDoesntHave('blockedUsers', fn ($query) => $query->whereKey($user->id))
                    ->withCount(['streams as live_streams_count' => fn ($query) => $query
                        ->where('status', 'live')
                        ->where('visibility', 'public')])
                    ->orderBy('name')
                    ->limit(6)
                    ->get()
                : collect();
            $view->with('sidebarChannels', $sidebarChannels);
            $activeStreamerStream = $user?->hasRole('streamer')
                ? $user->streams()->whereIn('status', ['draft', 'live'])->first()
                : null;
            $view->with('activeStreamerStream', $activeStreamerStream);
        });
    }
}
