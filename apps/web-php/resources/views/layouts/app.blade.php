<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'LiveGuard · Livestream Moderation')</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    @stack('head')
</head>
<body data-theme="dark">
    <header class="topbar">
        <a class="brand" href="{{ route('streams.index') }}" aria-label="LiveGuard, trang livestream">
            <span class="brand-mark" aria-hidden="true">
                <svg viewBox="0 0 32 32" fill="none">
                    <rect x="2" y="5" width="28" height="22" rx="8" fill="currentColor"/>
                    <path d="m13 11 8 5-8 5V11Z" fill="var(--brand-play)"/>
                </svg>
            </span>
            <span>LiveGuard</span>
        </a>

        <form class="top-search" method="GET" action="{{ route('streams.index') }}" role="search">
            <label class="sr-only" for="global-search">Tìm livestream hoặc bình luận</label>
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 4.2 4.2"/></svg>
            <input id="global-search" type="search" name="q" value="{{ request('q') }}" placeholder="Tìm livestream hoặc bình luận...">
            <button type="submit">Tìm</button>
        </form>

        <nav class="desktop-nav" aria-label="Điều hướng chính">
            <a href="{{ route('streams.index') }}">Livestream</a>
            @auth
                @if (auth()->user()->hasRole('moderator', 'admin'))
                    <a href="{{ route('moderation.index') }}">Kiểm duyệt</a>
                @endif
                @if (auth()->user()->hasRole('streamer', 'admin'))
                    <a href="{{ route('streams.create') }}">Tạo phòng</a>
                @endif
                @if (auth()->user()->hasRole('admin'))
                    <a href="{{ route('admin.statistics') }}">Thống kê</a>
                @endif
            @endauth
        </nav>

        <div class="topbar-actions">
            <div class="connection-badges" aria-label="Trạng thái dịch vụ">
                @if (request()->routeIs('streams.show') && isset($stream))
                    <span class="connection-badge {{ $stream->is_live ? 'is-live' : '' }}" id="global-live-connection"
                        data-state="{{ $stream->is_live ? 'connected' : 'disconnected' }}" aria-label="Trạng thái livestream">
                        <span class="status-dot"></span><span id="global-live-connection-label">{{ $stream->is_live ? 'ĐANG LIVE' : 'OFFLINE' }}</span>
                    </span>
                @endif
                <span class="connection-badge ai-badge" id="ai-health-status" aria-label="Trạng thái dịch vụ AI"
                    data-health-url="{{ route('moderation.health') }}" data-state="checking">
                    <span class="status-dot"></span><span id="ai-health-label">AI · Kiểm tra</span>
                </span>
            </div>
            <button class="icon-button theme-toggle" type="button" aria-label="Chuyển giao diện sáng/tối" title="Chuyển giao diện sáng/tối">
                <svg class="moon-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20.2 15.1A8.4 8.4 0 0 1 8.9 3.8 8.5 8.5 0 1 0 20.2 15.1Z"/></svg>
                <svg class="sun-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.42 1.42m11.3 11.3 1.42 1.42M2 12h2m16 0h2M4.93 19.07l1.42-1.42m11.3-11.3 1.42-1.42"/></svg>
            </button>
            @auth
                <div class="user-menu" aria-label="Tài khoản hiện tại">
                    <span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}</span>
                    <span class="user-menu-copy">
                        <strong>{{ auth()->user()->name }}</strong>
                        <span>{{ auth()->user()->role }}</span>
                    </span>
                </div>
            @else
                <a class="button button-quiet top-login" href="{{ route('login') }}">Đăng nhập</a>
            @endauth
            <button class="mobile-menu-toggle icon-button" type="button" aria-label="Mở điều hướng" aria-expanded="false">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
            </button>
        </div>
    </header>

    <div class="mobile-nav" hidden>
        <a href="{{ route('streams.index') }}">Livestream</a>
        @auth
            @if (auth()->user()->hasRole('streamer', 'admin'))
                <a href="{{ route('streams.create') }}">Tạo phòng</a>
            @endif
            @if (auth()->user()->hasRole('moderator', 'admin'))
                <a href="{{ route('moderation.index') }}">Kiểm duyệt</a>
            @endif
            @if (auth()->user()->hasRole('admin'))
                <a href="{{ route('admin.statistics') }}">Thống kê</a>
            @endif
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="link-button" type="submit">Đăng xuất</button>
            </form>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="link-button" type="submit">Đăng xuất</button>
            </form>
        @else
            <a href="{{ route('register') }}">Đăng ký</a>
        @endauth
    </div>

    <main class="site-main">
        @if (session('status'))
            <div class="toast toast-success" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="toast toast-error" role="alert">
                <strong>Chưa thể hoàn tất thao tác</strong>
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @yield('content')
    </main>
    @stack('overlays')
    <script src="{{ asset('js/app-ui.js') }}" defer></script>
    @stack('scripts')
</body>
</html>
