---
name: youtube-live-ui
description: Giao diện Watch/Live Chat, HLS player, kênh, hồ sơ/bảo mật, auth 50/50 và theme tím–hồng LiveGuard.
scope: P4/P1
---

# YouTube Live UI & LiveGuard Theme

## Khi nào dùng

Dùng khi chỉnh sửa giao diện Laravel Blade/CSS/JS trong `apps/web-php/` gồm: trang chủ (`streams/index.blade.php`), trang xem & trình phát (`streams/show.blade.php`, `public/js/yt-player.js`), trang chuẩn bị phát (`streams/form.blade.php`), trang kênh & danh sách chặn (`channels/show.blade.php`, `channels/blocked-users.blade.php`, `channels/partials/header.blade.php`), cài đặt hồ sơ/bảo mật (`profile/settings.blade.php`), hoặc trang Đăng nhập/Đăng ký (`auth/login.blade.php`, `auth/register.blade.php`, `auth/partials/showcase.blade.php`).

## Quy tắc bắt buộc

- **Hệ màu & Theme:** Tuân thủ CSS token của LiveGuard trong `apps/web-php/public/css/app.css` (`:root` dark theme và `:root[data-theme="light"]`).
  - Nút play giữa khung hình (`.yt-big-play`), thanh tiến trình (`.yt-progress-played`, `.yt-progress-thumb`), nút play trên thumbnail (`.thumb-play-overlay`), và logo `.yt-brand-mark` dùng dải gradient tím–hồng (`var(--primary)`, `var(--accent-pink)`).
  - Giữ riêng màu đỏ nhận diện cho chấm/badge `TRỰC TIẾP` (`.yt-live-dot`, `.live-edge-dot`, `.youtube-badge.live`).
  - Thanh thông báo thành công (`.toast-success`) dùng nền gradient tím chữ trắng `#fff` và nút đóng trắng.
- **Focus-ring & Accessibility:** Đảm bảo `:focus-visible` hiển thị trọn vẹn 4 cạnh không bị cắt bởi `overflow` của container (ví dụ `.filter-sort-select`, `.profile-remove-option input[type="checkbox"]`, `.settings-tabs a`). Drawer/modal phải xử lý `inert`/`aria-hidden`, Tab order, `Esc` và trả focus đúng chỗ.
- **Auth 50/50 & Minimal Header:** Trang Đăng nhập và Đăng ký dùng `@section('body_class', 'is-auth-page')` để ẩn sidebar, `yt-header-minimal` chỉ giữ logo LiveGuard, chia 50/50 trên desktop (`<= 900px` xếp 1 cột) với `auth/partials/showcase.blade.php` (chỉ ảnh, không chữ đè, hiệu ứng Uncover tôn trọng `prefers-reduced-motion`).
- **Media & HLS Playback:** Hỗ trợ luồng OBS → MediaMTX (HLS) qua `hls.js` trong `apps/web-php/resources/js/app.js` kèm fallback native HLS và placeholder an toàn khi chưa phát; không ép bật camera/microphone trên trình duyệt.
- **Vùng bảo vệ:** Không tự ý sửa `apps/web-php/public/js/comments.js`, `apps/web-php/public/js/chat-optimistic.js`, `apps/web-php/public/js/chat-engagement.js`, `apps/ai-service/*`, hoặc thay đổi DB schema khi chưa có yêu cầu.

## Bước thực hiện

1. Đọc Blade view, CSS rule trong `apps/web-php/public/css/app.css`, và route/controller liên quan trước khi sửa.
2. Kiểm tra tương thích cả **Dark theme** và **Light theme**, cũng như desktop + mobile (`<= 900px` / `<= 760px`).
3. Nếu sửa `apps/web-php/resources/js/app.js`, chạy `npm run build` trong `apps/web-php/`. Nếu sửa CSS/JS trong `public/`, kiểm tra cache-busting `filemtime` trong `layouts/app.blade.php`.
4. Chạy `php artisan view:clear` và các feature test liên quan trong `apps/web-php/tests/Feature/CorePlatformTest.php`, kèm `git diff --check`.
5. Với kiểm thử trình duyệt/HLS thực tế, cập nhật `docs/UAT_DAY2_CHECKLIST.md` bằng checklist thủ công; không tự ghi `PASS` thay người kiểm thử.

## Tiêu chí nghiệm thu

- Giao diện hiển thị đồng bộ trên cả dark/light theme, không vỡ layout mobile và không bị cắt focus-ring.
- Giữ nguyên logic chat polling, moderation drawer, auth/CSRF và policy phân quyền.
- `php artisan view:clear`, `git diff --check` và các test liên quan chạy sạch.

## Anti-patterns

- Sửa lẫn `comments.js`, `chat-optimistic.js`, `chat-engagement.js` hoặc `apps/ai-service/*` khi chỉ làm UI.
- Hardcode màu sắc ngoài CSS token làm lệch light/dark theme.
- Đặt chữ/badge đè lên ảnh slideshow ở trang Đăng nhập/Đăng ký hoặc làm mất `yt-header-minimal`.
- Báo cáo đã test trình duyệt/HLS thành công khi mới chỉ kiểm tra code tĩnh.
