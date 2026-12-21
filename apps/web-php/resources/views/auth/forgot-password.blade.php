@extends('layouts.app')

@section('title', 'Quên mật khẩu · LiveGuard')

@section('content')
    <section class="form-card narrow auth-card">
        <p class="eyebrow">KHÔI PHỤC TÀI KHOẢN</p>
        <h1>Quên mật khẩu?</h1>
        <p>Nhập email đã đăng ký. Chúng tôi sẽ gửi mã OTP gồm 6 chữ số để xác thực.</p>
        <form method="POST" action="{{ route('password.email') }}">
            @csrf
            <label for="email">Email đã đăng ký</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required autocomplete="email" autofocus>
            <button type="submit">Gửi mã OTP</button>
        </form>
        <p><a href="{{ route('login') }}">← Quay lại đăng nhập</a></p>
    </section>
@endsection
