@extends('layouts.app')

@section('title', 'Đăng nhập · LiveGuard')
@section('body_class', 'is-auth-page')

@section('content')
    <section class="auth-shell">
        <div class="form-card auth-card auth-form-pane">
            <div class="auth-form-inner">
                <p class="eyebrow">LIVEGUARD STUDIO</p>
                <h1>Đăng nhập</h1>
                <p class="auth-login-lead">Truy cập kênh livestream, theo dõi trực tiếp và trò chuyện an toàn.</p>

                <form method="POST" action="{{ route('login') }}">
                    @csrf
                    <label for="email">Email</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}" required autocomplete="email" autofocus>
                    @error('email')
                        <span class="field-error" role="alert">{{ $message }}</span>
                    @enderror

                    <label for="password">Mật khẩu</label>
                    <input id="password" name="password" type="password" required autocomplete="current-password">
                    @error('password')
                        <span class="field-error" role="alert">{{ $message }}</span>
                    @enderror

                    <p class="auth-forgot-link"><a href="{{ route('password.request') }}">Quên mật khẩu?</a></p>

                    <label class="checkbox-label">
                        <input type="checkbox" name="remember" value="1" @checked(old('remember'))>
                        <span>Ghi nhớ đăng nhập</span>
                    </label>

                    <button class="auth-submit-btn" type="submit">Đăng nhập</button>
                </form>

                <p class="auth-login-footer">Chưa có tài khoản? <a href="{{ route('register') }}">Đăng ký</a></p>
            </div>
        </div>

        @include('auth.partials.showcase')
    </section>
@endsection
