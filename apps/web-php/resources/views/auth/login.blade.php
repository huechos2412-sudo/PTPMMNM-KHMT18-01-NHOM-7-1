@extends('layouts.app')

@section('title', 'Đăng nhập · LiveGuard')

@section('content')
    <section class="form-card narrow">
        <h1>Đăng nhập</h1>
        <form method="POST" action="{{ route('login') }}">
            @csrf
            <label for="email">Email</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required autocomplete="email">
            <label for="password">Mật khẩu</label>
            <input id="password" name="password" type="password" required autocomplete="current-password">
            <p class="auth-forgot-link"><a href="{{ route('password.request') }}">Quên mật khẩu?</a></p>
            <label class="checkbox-label">
                <input type="checkbox" name="remember" value="1">
                Ghi nhớ đăng nhập
            </label>
            <button type="submit">Đăng nhập</button>
        </form>
        <p>Chưa có tài khoản? <a href="{{ route('register') }}">Đăng ký</a></p>
    </section>
@endsection
