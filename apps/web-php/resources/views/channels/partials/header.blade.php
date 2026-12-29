@php
    $streamerAvatarUrl = $streamer->avatarUrl();
    $streamerBannerUrl = $streamer->bannerUrl();
    $activeTab = $activeTab ?? 'home';
@endphp

<section class="channel-banner {{ $streamerBannerUrl ? 'has-image' : '' }}" aria-label="Ảnh bìa kênh">
    @if ($streamerBannerUrl)
        <img src="{{ $streamerBannerUrl }}" alt="Ảnh nền kênh {{ $streamer->name }}">
    @endif
</section>
<section class="channel-profile">
    <span class="channel-avatar channel-avatar-large" aria-hidden="true"
        style="background-color: {{ \App\Support\AvatarColor::for($streamer->id, $streamer->name) }}">
        @if ($streamerAvatarUrl)
            <img class="avatar-img" src="{{ $streamerAvatarUrl }}" alt="">
        @else
            {{ mb_strtoupper(mb_substr($streamer->name, 0, 1)) }}
        @endif
    </span>
    <div class="channel-profile-copy">
        <h1>{{ $streamer->name }}</h1>
        <p>
            {{ number_format($streamer->subscribers_count) }} người đăng ký
            · {{ number_format($totalStreamsCount) }} phòng
            · <span class="{{ $isLive ? 'stat-live-viewers' : '' }}">{{ $isLive ? 'Đang trực tiếp' : 'Chưa phát trực tiếp' }}</span>
        </p>
    </div>
    <div class="channel-profile-actions">
        @if ($isOwner)
            @can('create', \App\Models\Stream::class)
                <a class="button" href="{{ route('streams.create') }}">Phát trực tiếp</a>
            @endcan
            <a class="button button-quiet" href="{{ route('profile.edit') }}">Cài đặt kênh</a>
        @endif
        @can('manageBlocks', $streamer)
            <a class="button button-quiet" href="{{ route('channels.blocks.index', $streamer) }}">Người dùng đã chặn</a>
        @endcan
        @if (! $isOwner)
            @if (auth()->check())
                @if ($isSubscribed)
                    <form method="POST" action="{{ route('channels.unsubscribe', $streamer) }}">
                        @csrf
                        @method('DELETE')
                        <button class="small-button" type="submit">Đã đăng ký</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('channels.subscribe', $streamer) }}">
                        @csrf
                        <button class="button" type="submit">Đăng ký</button>
                    </form>
                @endif
            @else
                <a class="button" href="{{ route('login') }}">Đăng ký</a>
            @endif
        @endif
    </div>
</section>

<nav class="channel-tabs" aria-label="Nội dung kênh">
    <a href="{{ route('channels.show', ['streamer' => $streamer, 'tab' => 'home']) }}" @class(['active' => $activeTab === 'home'])>Trang chủ / Tất cả</a>
    <a href="{{ route('channels.show', ['streamer' => $streamer, 'tab' => 'live']) }}" @class(['active' => $activeTab === 'live'])>Trực tiếp</a>
    <a href="{{ route('channels.show', ['streamer' => $streamer, 'tab' => 'videos']) }}" @class(['active' => $activeTab === 'videos'])>Video</a>
    <a href="{{ route('channels.show', ['streamer' => $streamer, 'tab' => 'about']) }}" @class(['active' => $activeTab === 'about'])>Giới thiệu</a>
    @can('manageBlocks', $streamer)
        <a href="{{ route('channels.blocks.index', $streamer) }}" @class(['active' => $activeTab === 'blocks'])>Người dùng bị chặn</a>
    @endcan
</nav>
