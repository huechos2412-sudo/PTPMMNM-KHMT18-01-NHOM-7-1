<?php

namespace App\Providers;

use App\Contracts\ModerationClientInterface;
use App\Models\Comment;
use App\Models\Stream;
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
        View::composer('layouts.app', function ($view): void {
            $featuredStreams = Stream::query()
                ->with('owner:id,name')
                ->whereNotNull('owner_id')
                ->latest('is_live')
                ->limit(8)
                ->get();
            $view->with('sidebarStreams', $featuredStreams);
        });
    }
}
