---
name: youtube-live-ui
description: Giao diện Watch/Live Chat kiểu YouTube, media, accessibility và moderation drawer.
scope: P4/P1
---

# YouTube live UI

## Khi nào dùng

Dùng khi sửa trang livestream, Live Chat, trang tạo/chuẩn bị livestream,
moderation drawer hoặc media player.

## Quy tắc bắt buộc

- Trang tạo/chuẩn bị livestream dùng ảnh/video tượng trưng; không ép bật camera.
- Giữ bố cục Watch + Live Chat và không thay backend contract.
- Trang xem tham chiếu
  `apps/web-php/resources/views/streams/show.blade.php`,
  layout `apps/web-php/resources/views/layouts/app.blade.php`,
  CSS/JS liên quan trong `apps/web-php/public/css/app.css`,
  `apps/web-php/public/js/app-ui.js`, `apps/web-php/public/js/comments.js`.
- HLS/native playback kiểm tra cả native và `hls.js` fallback.
- Drawer phải xử lý focus, `inert`/`aria-hidden`, Tab order và `Esc`.
- Lý do kiểm duyệt lấy từ `moderation_logs`/history; không coi
  `moderation_reason: null` là lý do thật.

## Bước thực hiện

1. Đọc trang hiện có và routes/controller liên quan trước khi đổi markup.
2. Giữ tỷ lệ player, chat viewport, lọc role và threshold controls.
3. Kiểm tra mobile/desktop, dark/light, nav/logout trùng lặp và scroll chat.
4. Với drawer:
   - khóa/ẩn vùng không hoạt động bằng `inert`/`aria-hidden`;
   - tránh Tab vào control ẩn;
   - đóng bằng nút và `Esc`;
   - kiểm tra focus return.
5. Kiểm tra HLS/native trên Chromium và trình duyệt mục tiêu;
   HLS fallback cần `hls.js`/asset hiện có.
6. Cập nhật [docs/UAT_DAY2_CHECKLIST.md](../../docs/UAT_DAY2_CHECKLIST.md)
   bằng checklist thủ công thực tế; không ghi PASS thay người test.

## Tiêu chí nghiệm thu

- 16:9 player, Live Chat rõ ràng; trạng thái pending/hidden theo RBAC.
- HLS/native có checklist; lỗi media được mô tả với origin/CORS nếu có.
- Drawer đóng không giữ Tab focus và mở/đóng bằng keyboard.
- UI có fallback lý do rõ ràng khi không có log/histories.
- Trang tạo livestream không yêu cầu camera và dùng media placeholder.

## Anti-patterns

- P4 sửa backend/route/migration trái ranh giới.
- Bắt camera/microphone vì UI yêu cầu livestream thật.
- Phụ thuộc `moderation_reason: null`.
- Giả lập PASS HLS/accessibility mà không người dùng test.
- Chỉ kiểm desktop hoặc một Chromium build.
