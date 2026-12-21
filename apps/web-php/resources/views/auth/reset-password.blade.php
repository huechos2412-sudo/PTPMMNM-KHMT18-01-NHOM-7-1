@extends('layouts.app')

@section('title', 'Xác thực OTP · LiveGuard')

@section('content')
    <section class="form-card narrow auth-card">
        <p class="eyebrow">XÁC THỰC BẢO MẬT</p>
        <h1>Đặt lại mật khẩu</h1>
        <p>Nhập mã 6 chữ số đã gửi tới email của bạn. Mã có hiệu lực trong 10 phút.</p>
        <form method="POST" action="{{ route('password.update') }}">
            @csrf
            <label for="email">Email</label>
            <input id="email" name="email" type="email" value="{{ old('email', $email) }}" required autocomplete="email">
            <label for="otp">Mã OTP</label>
            <input id="otp" name="otp" type="text" inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" required autocomplete="one-time-code" aria-describedby="otp-help">
            <span class="auth-field-help" id="otp-help">Không chia sẻ mã này với bất kỳ ai.</span>
            <label for="password">Mật khẩu mới (ít nhất 10 ký tự)</label>
            <input id="password" name="password" type="password" minlength="10" required autocomplete="new-password">
            <label for="password_confirmation">Nhập lại mật khẩu mới</label>
            <input id="password_confirmation" name="password_confirmation" type="password" minlength="10" required autocomplete="new-password">
            <button type="submit">Xác nhận và đổi mật khẩu</button>
        </form>
        <p>Chưa nhận được mã? <a href="{{ route('password.request') }}">Yêu cầu mã mới</a></p>
    </section>
@endsection
