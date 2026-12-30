<!DOCTYPE html>
<html lang="vi" data-theme="dark">
<head>
    @php
        $appCssPath = public_path('css/app.css');
        $appUiJsPath = public_path('js/app-ui.js');
        $appCssVersion = file_exists($appCssPath) ? filemtime($appCssPath) : null;
        $appUiJsVersion = file_exists($appUiJsPath) ? filemtime($appUiJsPath) : null;
    @endphp
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'LiveGuard · Livestream Moderation')</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}{{ $appCssVersion ? '?v='.$appCssVersion : '' }}">
    @stack('head')
</head>
<body data-theme="dark" class="@yield('body_class')">
    @php
        $isAuthPage = request()->routeIs('login', 'register');
    @endphp
    <header class="yt-header{{ $isAuthPage ? ' yt-header-minimal' : '' }}">
        <div class="yt-header-left">
            @unless ($isAuthPage)
                <button class="icon-button sidebar-toggle" type="button" aria-label="Thu gọn hoặc mở rộng thanh bên" aria-expanded="true">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M3 12h18M3 18h18"/></svg>
                </button>
            @endunless
            <a class="yt-brand" href="{{ route('streams.index') }}" aria-label="LiveGuard">
                <span class="yt-brand-mark" aria-hidden="true"><span></span></span>
                <span>LiveGuard</span>
            </a>
        </div>
        @unless ($isAuthPage)
        @php
            $currentQuery = trim((string) request('q', ''));
            $currentStatus = request('status') ?: (request()->boolean('live') ? 'live' : 'all');
            $currentCategory = trim((string) request('category', ''));
            $currentSort = trim((string) request('sort', 'newest'));
            $isStreamsIndex = request()->routeIs('streams.index');
            $isHomeActive = $isStreamsIndex && $currentStatus === 'all' && $currentCategory === '' && $currentQuery === '';
            $isLiveNavActive = $isStreamsIndex && $currentStatus === 'live';
            $isOwnChannel = auth()->check()
                && request()->routeIs('channels.show')
                && request()->route('streamer')?->id === auth()->id();
            $ownChannelTab = request()->query('tab', 'home');
            $sidebarCategories = [
                'Trò chơi' => 'M4 12h4m-2-2v4m8-1h.01M16 11h.01M7 6h10a4 4 0 0 1 4 4v4a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4v-4a4 4 0 0 1 4-4Z',
                'Âm nhạc' => 'M9 18V5l12-2v13M9 18a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm12-2a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z',
                'Trò chuyện' => 'M21 15a4 4 0 0 1-4 4H8l-5 3V7a4 4 0 0 1 4-4h10a4 4 0 0 1 4 4Z',
                'Giáo dục' => 'M2 7l10-4 10 4-10 4L2 7Zm4 2v6c0 2 2.7 4 6 4s6-2 6-4V9',
                'Công nghệ' => 'M8 9l-3 3 3 3m8-6l3 3-3 3m-3-8-2 10',
            ];
        @endphp
        <form class="yt-search" method="GET" action="{{ route('streams.index') }}" role="search">
            <label class="sr-only" for="global-search">Tìm kiếm livestream</label>
            <input id="global-search" type="search" name="q" value="{{ request('q') }}" placeholder="Tìm kiếm phòng, kênh, danh mục…">
            @if ($currentCategory !== '')
                <input type="hidden" name="category" value="{{ $currentCategory }}">
            @endif
            @if ($currentStatus === 'live')
                <input type="hidden" name="live" value="1">
            @elseif ($currentStatus === 'ended')
                <input type="hidden" name="status" value="ended">
            @endif
            @if ($currentSort !== '' && $currentSort !== 'newest')
                <input type="hidden" name="sort" value="{{ $currentSort }}">
            @endif
            @if ($currentQuery !== '')
                <a class="yt-search-clear" href="{{ route('streams.index', array_filter(['category' => $currentCategory ?: null, 'status' => $currentStatus !== 'all' ? $currentStatus : null, 'sort' => $currentSort !== 'newest' ? $currentSort : null])) }}" aria-label="Xóa từ khóa tìm kiếm" title="Xóa tìm kiếm">×</a>
            @endif
            <button type="submit" aria-label="Tìm kiếm">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 4.2 4.2"/></svg>
            </button>
        </form>
        <div class="yt-header-right">
            <span class="ai-status" id="ai-health-status" data-health-url="{{ route('moderation.health') }}" data-state="checking">
                <span class="status-dot"></span><span id="ai-health-label">AI · Online</span>
            </span>
            <div class="create-menu">
                @auth
                    @if ($activeStreamerStream)
                        <a class="create-button" href="{{ $activeStreamerStream->isActuallyLive() ? route('streams.show', $activeStreamerStream) : route('streams.edit', $activeStreamerStream) }}">
                            {{ $activeStreamerStream->isActuallyLive() ? 'Đang phát' : 'Phòng đang chuẩn bị' }}
                        </a>
                    @else
                        <button class="create-button" type="button" aria-expanded="false">+ Tạo</button>
                        <div class="create-dropdown" hidden>
                            <a href="{{ route('streams.create') }}"><strong>Phát trực tiếp</strong><span>Tạo &amp; chuẩn bị livestream</span></a>
                        </div>
                    @endif
                @else
                    <a class="create-button" href="{{ route('login') }}">+ Tạo</a>
                @endauth
            </div>
            <button class="icon-button theme-toggle" type="button" aria-label="Chuyển giao diện">
                <svg class="moon-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20.2 15.1A8.4 8.4 0 0 1 8.9 3.8 8.5 8.5 0 1 0 20.2 15.1Z"/></svg>
                <svg class="sun-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.42 1.42m11.3 11.3 1.42 1.42M2 12h2m16 0h2M4.93 19.07l1.42-1.42m11.3-11.3 1.42-1.42"/></svg>
            </button>
            @if (auth()->user()?->hasRole('admin'))
                <div class="notification-menu">
                    <button class="icon-button notification-button notification-toggle" type="button"
                        aria-label="Thông báo báo cáo vi phạm" aria-expanded="false" aria-controls="notification-dropdown">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>
                        @if (($adminReportCount ?? 0) > 0)
                            <span class="notification-badge" aria-label="{{ $adminReportCount }} báo cáo vi phạm">{{ $adminReportCount > 99 ? '99+' : $adminReportCount }}</span>
                        @endif
                    </button>
                    <div class="notification-dropdown" id="notification-dropdown" hidden>
                        <div class="notification-dropdown-head">
                            <strong>Báo cáo vi phạm</strong>
                            <a href="{{ route('admin.statistics') }}#user-reports">Xem tất cả</a>
                        </div>
                        @forelse (($adminReports ?? collect()) as $report)
                            @php
                                $reportStream = $report->comment?->stream;
                            @endphp
                            <a class="notification-item" href="{{ $reportStream ? route('streams.show', $reportStream) : route('admin.statistics').'#user-reports' }}">
                                <strong>{{ $report->actor?->name ?? 'Người dùng' }} báo vi phạm</strong>
                                @if ($report->comment)
                                    <span>“{{ \Illuminate\Support\Str::limit($report->comment->body, 70) }}”</span>
                                @endif
                                <small>{{ $report->new_reason ?: 'Người xem báo vi phạm bình luận.' }} · {{ $report->created_at?->diffForHumans() }}</small>
                            </a>
                        @empty
                            <p class="notification-empty">Chưa có báo cáo vi phạm mới.</p>
                        @endforelse
                    </div>
                </div>
            @else
                <button class="icon-button notification-button" type="button" aria-label="Thông báo">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>
                </button>
            @endif
            @auth
                <div class="account-menu">
                    @php $headerAvatarUrl = auth()->user()->avatarUrl(); @endphp
                    <button class="header-avatar account-toggle" type="button" aria-label="Mở menu tài khoản" aria-expanded="false" aria-controls="account-dropdown" title="{{ auth()->user()->name }}">
                        @if ($headerAvatarUrl)
                            <img class="avatar-img" src="{{ $headerAvatarUrl }}" alt="{{ auth()->user()->name }}">
                        @else
                            {{ mb_substr(auth()->user()->name, 0, 1) }}
                        @endif
                    </button>
                    <div class="account-dropdown" id="account-dropdown" hidden>
                        <p class="account-name">{{ auth()->user()->name }}</p>
                        <a href="{{ route('channels.show', auth()->user()) }}">Kênh của tôi</a>
                        <a href="{{ route('profile.edit') }}">Cài đặt</a>
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit">Đăng xuất</button>
                        </form>
                    </div>
                </div>
            @else
                <a class="login-button" href="{{ route('login') }}">Đăng nhập</a>
            @endauth
        </div>
        @endunless
    </header>

    @unless ($isAuthPage)
    <div class="sidebar-backdrop" data-sidebar-backdrop hidden aria-hidden="true"></div>
    <aside class="yt-sidebar" id="yt-sidebar" aria-label="Điều hướng">
        <nav class="sidebar-nav">
            <a class="{{ $isHomeActive ? 'active' : '' }}" href="{{ route('streams.index') }}" @if ($isHomeActive) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 11 12 3l9 8v10h-6v-6H9v6H3Z"/></svg><span>Trang chủ</span>
            </a>
            <a class="{{ $isLiveNavActive ? 'active' : '' }}" href="{{ route('streams.index', ['live' => 1]) }}" @if ($isLiveNavActive) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="m10 9 5 3-5 3Z"/></svg><span>Đang trực tiếp</span>
            </a>
            @auth
                <a class="sidebar-create-mobile {{ request()->routeIs('streams.create') ? 'active' : '' }}" href="{{ $activeStreamerStream ? ($activeStreamerStream->isActuallyLive() ? route('streams.show', $activeStreamerStream) : route('streams.edit', $activeStreamerStream)) : route('streams.create') }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/></svg><span>{{ $activeStreamerStream ? ($activeStreamerStream->isActuallyLive() ? 'Phòng đang phát' : 'Phòng đang chuẩn bị') : 'Tạo livestream' }}</span>
                </a>
            @endauth

            <div class="sidebar-divider"></div>
            <p class="sidebar-heading">Danh mục</p>
            @foreach ($sidebarCategories as $catName => $iconPath)
                @php
                    $isCatActive = $isStreamsIndex && $currentCategory === $catName;
                @endphp
                <a class="{{ $isCatActive ? 'active' : '' }}" href="{{ route('streams.index', ['category' => $catName]) }}" @if ($isCatActive) aria-current="page" @endif>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $iconPath }}"/></svg><span>{{ $catName }}</span>
                </a>
            @endforeach

            <div class="sidebar-divider"></div>
            <p class="sidebar-heading">Kênh đăng ký</p>
            @forelse (($sidebarChannels ?? collect()) as $channel)
                @php
                    $isChannelActive = request()->routeIs('channels.show') && request()->route('streamer')?->id === $channel->id;
                    $sidebarChannelAvatar = $channel->avatarUrl();
                @endphp
                <a class="sidebar-channel {{ $isChannelActive ? 'active' : '' }}" href="{{ route('channels.show', $channel) }}" title="{{ $channel->name }}" @if ($isChannelActive) aria-current="page" @endif>
                    <span class="channel-avatar-mini" style="background-color: {{ \App\Support\AvatarColor::for($channel->id, $channel->name) }}">
                        @if ($sidebarChannelAvatar)
                            <img class="avatar-img" src="{{ $sidebarChannelAvatar }}" alt="">
                        @else
                            {{ mb_strtoupper(mb_substr($channel->name, 0, 1)) }}
                        @endif
                    </span>
                    <span>{{ $channel->name }}</span>
                    @if ($channel->live_streams_count > 0)<i class="live-dot" title="Đang phát trực tiếp" aria-label="Đang phát trực tiếp"></i>@endif
                </a>
            @empty
                @auth
                    <p class="sidebar-empty">Chưa đăng ký kênh nào.</p>
                @else
                    <a href="{{ route('login') }}">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3-7 8-7s8 3 8 7"/></svg><span>Đăng nhập để đăng ký</span>
                    </a>
                @endauth
            @endforelse

            <div class="sidebar-divider"></div>
            <p class="sidebar-heading">Bạn</p>
            @auth
                <a class="{{ $isOwnChannel && $ownChannelTab !== 'live' ? 'active' : '' }}" href="{{ route('channels.show', auth()->user()) }}" @if ($isOwnChannel && $ownChannelTab !== 'live') aria-current="page" @endif>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3-7 8-7s8 3 8 7"/></svg><span>Kênh của bạn</span>
                </a>
                <a class="{{ $isOwnChannel && $ownChannelTab === 'live' ? 'active' : '' }}" href="{{ route('channels.show', ['streamer' => auth()->user(), 'tab' => 'live']) }}" @if ($isOwnChannel && $ownChannelTab === 'live') aria-current="page" @endif>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m10 9 5 3-5 3Z"/></svg><span>Phòng đã tạo</span>
                </a>
                @if (auth()->user()->hasRole('moderator') || auth()->user()->hasRole('admin'))
                    <a class="{{ request()->routeIs('moderation.index') ? 'active' : '' }}" href="{{ route('moderation.index') }}" @if (request()->routeIs('moderation.index')) aria-current="page" @endif>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 5 6v5c0 5 3 8 7 10 4-2 7-5 7-10V6Z"/><path d="m9 12 2 2 4-5"/></svg><span>Hàng chờ kiểm duyệt</span>
                    </a>
                @endif
                @if (auth()->user()->hasRole('streamer'))
                    <a class="{{ request()->routeIs('channels.blocks.index') ? 'active' : '' }}" href="{{ route('channels.blocks.index', auth()->user()) }}" @if (request()->routeIs('channels.blocks.index')) aria-current="page" @endif>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m6 6 12 12"/></svg><span>Người dùng đã chặn</span>
                    </a>
                @endif
                @if (auth()->user()->hasRole('admin'))
                    <div class="sidebar-divider"></div>
                    <p class="sidebar-heading">Quản trị</p>
                    <a class="{{ request()->routeIs('admin.statistics') ? 'active' : '' }}" href="{{ route('admin.statistics') }}" @if (request()->routeIs('admin.statistics')) aria-current="page" @endif>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20V10m6 10V4m6 16v-7m4 7H2"/></svg><span>Thống kê</span>
                    </a>
                    <a class="{{ request()->routeIs('admin.reports.index') ? 'active' : '' }}" href="{{ route('admin.reports.index') }}" @if (request()->routeIs('admin.reports.index')) aria-current="page" @endif>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h11l1 4h4v9h-7l-1-4H4V4Zm0 13v4"/></svg><span>Báo cáo vi phạm</span>
                    </a>
                    <a class="{{ request()->routeIs('admin.blocks.index') ? 'active' : '' }}" href="{{ route('admin.blocks.index') }}" @if (request()->routeIs('admin.blocks.index')) aria-current="page" @endif>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m6 6 12 12"/></svg><span>Danh sách chặn</span>
                    </a>
                @endif
            @else
                <a href="{{ route('login') }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4M10 17l5-5-5-5M15 12H3"/></svg><span>Đăng nhập</span>
                </a>
            @endauth
        </nav>
    </aside>
    @endunless

    <main class="yt-main">
        @if (session('status'))
            <div class="toast toast-success" role="status" data-toast data-auto-dismiss="4000">
                <span class="toast-message">{{ session('status') }}</span>
                <button class="toast-close" type="button" data-toast-close aria-label="Đóng thông báo">×</button>
            </div>
        @endif
        @if (session('error'))
            <div class="toast toast-error" role="alert" data-toast data-auto-dismiss="4000">
                <span class="toast-message">{{ session('error') }}</span>
                <button class="toast-close" type="button" data-toast-close aria-label="Đóng thông báo">×</button>
            </div>
        @endif
        @if ($errors->any())
            <div class="toast toast-error" role="alert" data-toast data-auto-dismiss="5000">
                <div class="toast-message">
                    <strong>Chưa thể hoàn tất thao tác</strong>
                    <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                </div>
                <button class="toast-close" type="button" data-toast-close aria-label="Đóng thông báo">×</button>
            </div>
        @endif
        @yield('content')
    </main>
    @stack('overlays')
    <script src="{{ asset('js/app-ui.js') }}{{ $appUiJsVersion ? '?v='.$appUiJsVersion : '' }}" defer></script>
    @vite('resources/js/app.js')
    @stack('scripts')
</body>
</html>
