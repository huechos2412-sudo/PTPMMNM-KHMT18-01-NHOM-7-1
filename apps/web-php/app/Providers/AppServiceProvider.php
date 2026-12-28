<?php

namespace App\Providers;

use App\Contracts\ModerationClientInterface;
use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use App\Models\User;
use App\Policies\ChannelPolicy;
use App\Policies\CommentPolicy;
use App\Policies\StreamPolicy;
use App\Services\HttpModerationClient;
use App\Services\MockModerationClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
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
        RateLimiter::for('login', function (Request $request): array {
            $email = mb_strtolower(trim((string) $request->input('email')));
            $ipHash = hash('sha256', (string) $request->ip());
            $emailIpHash = hash('sha256', $email.'|'.$request->ip());
            $tooManyResponse = static function (Request $request, array $headers) {
                $retryAfter = max(1, (int) ($headers['Retry-After'] ?? 60));
                $response = redirect()
                    ->route('login')
                    ->withInput($request->only('email'))
                    ->withErrors([
                        'email' => "Bạn thao tác đăng nhập quá nhanh, vui lòng thử lại sau {$retryAfter} giây.",
                    ]);
                $response->headers->add($headers);

                return $response;
            };

            return [
                Limit::perMinute(max(1, (int) config('auth.login_rate_limit', 40)))
                    ->by('email-ip:'.$emailIpHash)
                    ->response($tooManyResponse),
                Limit::perMinute(max(1, (int) config('auth.login_ip_rate_limit', 120)))
                    ->by('ip:'.$ipHash)
                    ->response($tooManyResponse),
            ];
        });

        RateLimiter::for('comment-write', function (Request $request): array {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');
            $routeStream = $request->route('stream');
            $streamId = is_object($routeStream) && method_exists($routeStream, 'getKey')
                ? (string) $routeStream->getKey()
                : (is_scalar($routeStream) ? (string) $routeStream : 'unknown');
            $ipHash = hash('sha256', (string) $request->ip());
            $tooManyResponse = static function (Request $request, array $headers) {
                $retryAfter = max(1, (int) ($headers['Retry-After'] ?? 60));
                $response = response()->json([
                    'message' => "Bạn gửi bình luận quá nhanh. Vui lòng thử lại sau {$retryAfter} giây.",
                    'retry_after' => $retryAfter,
                ], 429, $headers);

                return $response;
            };

            return [
                Limit::perMinute(max(1, (int) config('services.chat.comment_rate_limit', 30)))
                    ->by('comment-user:'.$userId.':stream:'.$streamId)
                    ->response($tooManyResponse),
                Limit::perMinute(max(1, (int) config('services.chat.comment_ip_rate_limit', 300)))
                    ->by('comment-ip:'.$ipHash)
                    ->response($tooManyResponse),
            ];
        });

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
                        ->where('is_live', true)
                        ->where('visibility', 'public')])
                    ->orderByDesc('live_streams_count')
                    ->orderBy('name')
                    ->limit(12)
                    ->get()
                : collect();
            $view->with('sidebarChannels', $sidebarChannels);
            $activeStreamerStream = $user && ! $user->hasRole('admin')
                ? $user->streams()->whereIn('status', ['draft', 'live'])->first()
                : null;
            $view->with('activeStreamerStream', $activeStreamerStream);

            if ($user?->hasRole('admin')) {
                $adminReportCount = ModerationLog::query()
                    ->where('action', 'user_report')
                    ->count();
                $adminReports = ModerationLog::query()
                    ->with(['actor:id,name', 'comment:id,stream_id,body', 'comment.stream:id,title'])
                    ->where('action', 'user_report')
                    ->orderByDesc('id')
                    ->limit(8)
                    ->get();
            } else {
                $adminReportCount = 0;
                $adminReports = collect();
            }
            $view->with('adminReportCount', $adminReportCount);
            $view->with('adminReports', $adminReports);
        });
    }
}
