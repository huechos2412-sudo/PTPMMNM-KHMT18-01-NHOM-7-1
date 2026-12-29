@extends('layouts.app')

@section('title', 'Cài đặt hồ sơ · LiveGuard')

@section('content')
    @php
        $activeTab = ($activeTab ?? 'profile') === 'security' ? 'security' : 'profile';
        $avatarUrl = $user->avatarUrl();
        $bannerUrl = $user->bannerUrl();
        $avatarInitial = mb_strtoupper(mb_substr($user->name, 0, 1));
        $avatarBg = \App\Support\AvatarColor::for($user->id, $user->name);
    @endphp

    <section class="profile-settings-page">
        <div class="blocked-users-header-links">
            <a class="back-link" href="{{ route('channels.show', $user) }}">← Quay lại kênh của tôi</a>
        </div>
        <h1>Cài đặt hồ sơ &amp; kênh</h1>
        <p class="muted">Quản lý thông tin hiển thị trên kênh và bảo mật tài khoản của bạn.</p>

        <nav class="settings-tabs" role="tablist" aria-label="Danh mục cài đặt">
            <a class="{{ $activeTab === 'profile' ? 'active' : '' }}"
               href="{{ route('profile.edit', ['tab' => 'profile']) }}"
               role="tab"
               aria-selected="{{ $activeTab === 'profile' ? 'true' : 'false' }}">
                Hồ sơ &amp; Ảnh nền
            </a>
            <a class="{{ $activeTab === 'security' ? 'active' : '' }}"
               href="{{ route('profile.edit', ['tab' => 'security']) }}"
               role="tab"
               aria-selected="{{ $activeTab === 'security' ? 'true' : 'false' }}">
                Bảo mật
            </a>
        </nav>

        @if ($activeTab === 'profile')
        <form class="profile-settings-form" method="POST" action="{{ route('profile.update') }}" enctype="multipart/form-data">
            @csrf
            @method('PUT')

            <div class="profile-channel-preview" aria-label="Xem trước giao diện kênh">
                <section class="channel-banner {{ $bannerUrl ? 'has-image' : '' }}" data-banner-preview aria-label="Xem trước ảnh bìa kênh">
                    @if ($bannerUrl)
                        <img src="{{ $bannerUrl }}" alt="Ảnh nền kênh hiện tại">
                    @endif
                </section>
                <section class="channel-profile">
                    <span class="channel-avatar channel-avatar-large" data-avatar-preview aria-hidden="true" style="background-color: {{ $avatarBg }}">
                        @if ($avatarUrl)
                            <img class="avatar-img" src="{{ $avatarUrl }}" alt="Ảnh đại diện hiện tại">
                        @else
                            {{ $avatarInitial }}
                        @endif
                    </span>
                    <div class="channel-profile-copy">
                        <h2>{{ $user->name }}</h2>
                        <p>{{ $user->email }} · Xem trước đúng giao diện trang chủ kênh</p>
                    </div>
                </section>
            </div>

            <div class="profile-upload-grid">
                <div class="profile-upload-card">
                    <h2>Ảnh đại diện (Avatar)</h2>
                    <p class="muted">Định dạng JPG, JPEG, PNG hoặc WEBP · Tối đa 2 MB · Khuyến nghị ảnh vuông.</p>
                    <label class="field" for="profile-avatar-input">
                        <span>Chọn ảnh đại diện mới</span>
                        <input id="profile-avatar-input" type="file" name="avatar" accept="image/jpeg,image/png,image/webp">
                    </label>
                    @if ($avatarUrl)
                        <label class="profile-remove-option">
                            <input type="checkbox" name="remove_avatar" value="1">
                            <span>Gỡ ảnh đại diện hiện tại (quay về chữ cái mặc định)</span>
                        </label>
                    @endif
                </div>

                <div class="profile-upload-card">
                    <h2>Ảnh nền (Banner kênh)</h2>
                    <p class="muted">Định dạng JPG, JPEG, PNG hoặc WEBP · Tối đa 5 MB · Khuyến nghị tỷ lệ ngang.</p>
                    <label class="field" for="profile-banner-input">
                        <span>Chọn ảnh nền mới</span>
                        <input id="profile-banner-input" type="file" name="banner" accept="image/jpeg,image/png,image/webp">
                    </label>
                    @if ($bannerUrl)
                        <label class="profile-remove-option">
                            <input type="checkbox" name="remove_banner" value="1">
                            <span>Gỡ ảnh nền hiện tại (quay về nền gradient mặc định)</span>
                        </label>
                    @endif
                </div>
            </div>

            <div class="profile-upload-card profile-bio-card">
                <h2>Giới thiệu kênh</h2>
                <p class="muted">Hiển thị trong tab <strong>Giới thiệu</strong> trên trang kênh của bạn (tối đa 1000 ký tự). Để trống sẽ dùng dòng mặc định.</p>
                <label class="field" for="profile-bio-input">
                    <span>Nội dung giới thiệu</span>
                    <textarea id="profile-bio-input" name="bio" rows="4" maxlength="1000" placeholder="Giới thiệu ngắn về bạn hoặc lịch livestream của kênh...">{{ old('bio', $user->bio) }}</textarea>
                </label>
            </div>

            <div class="profile-settings-actions">
                <button class="button" type="submit">Lưu thay đổi</button>
                <a class="button button-quiet" href="{{ route('channels.show', $user) }}">Hủy</a>
            </div>
        </form>
        @else
        <div class="settings-security-layout">
            <form class="profile-settings-form" method="POST" action="{{ route('profile.password.update') }}">
                @csrf
                @method('PUT')

                <div class="profile-upload-card settings-security-card">
                    <h2>Đổi mật khẩu</h2>
                    <p class="muted">Sử dụng mật khẩu tối thiểu 10 ký tự để bảo vệ tài khoản và kênh livestream của bạn.</p>

                    <label class="field" for="settings-current-password">
                        <span>Mật khẩu hiện tại</span>
                        <input id="settings-current-password" type="password" name="current_password" required autocomplete="current-password">
                        @error('current_password')
                            <span class="field-error" role="alert">{{ $message }}</span>
                        @enderror
                    </label>

                    <label class="field" for="settings-new-password">
                        <span>Mật khẩu mới</span>
                        <input id="settings-new-password" type="password" name="password" minlength="10" required autocomplete="new-password">
                        @error('password')
                            <span class="field-error" role="alert">{{ $message }}</span>
                        @enderror
                    </label>

                    <label class="field" for="settings-password-confirmation">
                        <span>Xác nhận mật khẩu mới</span>
                        <input id="settings-password-confirmation" type="password" name="password_confirmation" minlength="10" required autocomplete="new-password">
                    </label>

                    <div class="profile-settings-actions" style="margin-top: 18px;">
                        <button class="button" type="submit">Cập nhật mật khẩu</button>
                        <a class="button button-quiet" href="{{ route('channels.show', $user) }}">Hủy</a>
                    </div>
                </div>
            </form>

            <aside class="profile-upload-card settings-security-aside" aria-label="Bảo mật tài khoản">
                <h2>Bảo mật tài khoản</h2>
                <p class="muted">Thông tin đối chiếu và khuyến nghị an toàn cho tài khoản của bạn.</p>

                <dl class="settings-security-meta">
                    <div>
                        <dt>Email đăng nhập</dt>
                        <dd>{{ $user->email }}</dd>
                    </div>
                    @if ($user->created_at)
                        <div>
                            <dt>Ngày tham gia</dt>
                            <dd>{{ $user->created_at->format('d/m/Y') }}</dd>
                        </div>
                    @endif
                </dl>

                <div class="settings-security-section">
                    <h3>Yêu cầu &amp; mẹo tạo mật khẩu mạnh</h3>
                    <ul class="settings-security-list">
                        <li>Độ dài tối thiểu <strong>10 ký tự</strong> theo quy chuẩn hệ thống.</li>
                        <li>Nên kết hợp chữ hoa, chữ thường, chữ số và ký tự đặc biệt.</li>
                        <li>Không dùng lại mật khẩu cũ hoặc thông tin dễ đoán như email, tên kênh.</li>
                    </ul>
                </div>

                <div class="settings-security-section">
                    <h3>Lưu ý phiên đăng nhập</h3>
                    <p class="muted">Sau khi đổi mật khẩu thành công, phiên đăng nhập hiện tại trên trình duyệt này vẫn được giữ nguyên (session được làm mới an toàn).</p>
                </div>
            </aside>
        </div>
        @endif
    </section>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const avatarInput = document.getElementById('profile-avatar-input');
            const avatarPreview = document.querySelector('[data-avatar-preview]');
            const bannerInput = document.getElementById('profile-banner-input');
            const bannerPreview = document.querySelector('[data-banner-preview]');

            avatarInput?.addEventListener('change', () => {
                const file = avatarInput.files?.[0];
                if (!file || !avatarPreview) return;
                const img = document.createElement('img');
                img.className = 'avatar-img';
                img.src = URL.createObjectURL(file);
                img.alt = 'Xem trước ảnh đại diện';
                avatarPreview.replaceChildren(img);
            });

            bannerInput?.addEventListener('change', () => {
                const file = bannerInput.files?.[0];
                if (!file || !bannerPreview) return;
                const img = document.createElement('img');
                img.src = URL.createObjectURL(file);
                img.alt = 'Xem trước ảnh nền';
                bannerPreview.classList.add('has-image');
                bannerPreview.replaceChildren(img);
            });
        });
    </script>
@endsection
