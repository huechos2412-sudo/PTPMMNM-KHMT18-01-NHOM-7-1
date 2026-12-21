@extends('layouts.app')

@section('title', 'Không thể xem kênh · LiveGuard')

@section('content')
    <section class="channel-blocked-notice" role="alert">
        <h1>Bạn đã bị chặn khỏi kênh này</h1>
        <p>Không thể xem livestream, video hoặc bình luận của {{ $streamer?->name ?? 'kênh này' }}.</p>
        <a class="button" href="{{ route('streams.index') }}">Về trang chủ</a>
    </section>
@endsection
