@extends('layouts.app')

@section('title', 'Đăng ký · LiveGuard')
@section('body_class', 'is-auth-page')

@section('content')
    <section class="auth-shell">
        <div class="form-card auth-card auth-form-pane">
            <div class="auth-form-inner">
                <p class="eyebrow">LIVEGUARD STUDIO</p>
                <h1>Tạo tài khoản viewer</h1>
                <p class="auth-login-lead">Tài khoản đăng ký mới được cấp quyền viewer.</p>

                <form method="POST" action="{{ route('register') }}">
                    @csrf
                    <label for="name">Tên hiển thị</label>
                    <input id="name" name="name" type="text" value="{{ old('name') }}" required autocomplete="name" autofocus>
                    @error('name')
                        <span class="field-error" role="alert">{{ $message }}</span>
                    @enderror

                    <label for="email">Email</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}" required autocomplete="email">
                    @error('email')
                        <span class="field-error" role="alert">{{ $message }}</span>
                    @enderror

                    <label for="password">Mật khẩu (ít nhất 10 ký tự)</label>
                    <input id="password" name="password" type="password" required autocomplete="new-password">
                    @error('password')
                        <span class="field-error" role="alert">{{ $message }}</span>
                    @enderror

                    <label for="password_confirmation">Nhập lại mật khẩu</label>
                    <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password">

                    <button class="auth-submit-btn" type="submit">Tạo tài khoản</button>
                </form>

                <p class="auth-login-footer">Đã có tài khoản? <a href="{{ route('login') }}">Đăng nhập</a></p>
            </div>
        </div>

        @include('auth.partials.showcase')
    </section>
@endsection
