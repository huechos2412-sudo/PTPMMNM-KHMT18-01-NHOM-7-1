@extends('layouts.app')

@section('title', 'Đăng ký · LiveGuard')

@section('content')
    <section class="form-card narrow">
        <h1>Tạo tài khoản viewer</h1>
        <p>Tài khoản đăng ký mới được cấp quyền viewer.</p>
        <form method="POST" action="{{ route('register') }}">
            @csrf
            <label for="name">Tên hiển thị</label>
            <input id="name" name="name" type="text" value="{{ old('name') }}" required autocomplete="name">
            <label for="email">Email</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required autocomplete="email">
            <label for="password">Mật khẩu (ít nhất 10 ký tự)</label>
            <input id="password" name="password" type="password" required autocomplete="new-password">
            <label for="password_confirmation">Nhập lại mật khẩu</label>
            <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password">
            <button type="submit">Tạo tài khoản</button>
        </form>
        <p>Đã có tài khoản? <a href="{{ route('login') }}">Đăng nhập</a></p>
    </section>
@endsection
