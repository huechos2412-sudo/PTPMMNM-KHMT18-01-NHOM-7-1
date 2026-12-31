---
name: radmin-lan-collab
description: Chạy Laravel, FastAPI và MediaMTX qua Radmin/LAN để nhiều máy test đồng thời.
scope: P1/P2/P4, DevOps
---

# Radmin/LAN Collaboration & MediaMTX Demo

## Khi nào dùng

Dùng khi khởi động demo đa máy qua Radmin/LAN (`scripts/start-demo.ps1`), cấu hình `APP_URL`/session hoặc kiểm thử livestream OBS → MediaMTX → HLS giữa nhiều thiết bị.

## Quy tắc bắt buộc

- Không hardcode secret/credential. IP Radmin ví dụ (`<RADMIN_IP>`) và cổng demo có thể dùng trong tài liệu.
- `scripts/start-demo.ps1` chỉ chạy trên git branch và `.neon` branch `dev-test-e2e`.
- Các máy client dùng cùng origin `http://<RADMIN_IP>:8000`; không trộn `localhost` và IP trong cùng phiên để tránh lỗi CSRF/HTTP 419.
- Laravel proxy lắng nghe `0.0.0.0:8000` (cân bằng qua PHP workers `8010–8013`); FastAPI giữ `127.0.0.1:8001` khi chạy cùng máy.
- Khi bật MediaMTX (`-WithMedia`), RTMP dùng cổng `1935` và HLS dùng cổng `8888`; khi dừng bằng `-Stop`, script tự chạy `streams:reset-live` để đưa các phòng đang live về offline.

## Bước thực hiện

1. Xác nhận IP Radmin máy chủ (ví dụ `26.237.45.72`) và cấu hình `apps/web-php/.env`:
   `APP_URL=http://<RADMIN_IP>:8000`, `SESSION_DOMAIN=null`, `SESSION_SECURE_COOKIE=false`, `DB_SSLMODE=require`, `MEDIA_RTMP_URL`, `MEDIA_HLS_BASE_URL`. Tham khảo `docs/MULTI_DEVICE_SETUP.md`.
2. Kiểm tra trạng thái cổng trước khi chạy:
   `powershell -ExecutionPolicy Bypass -File .\scripts\start-demo.ps1 -CheckOnly`.
3. Khởi động demo (thêm `-WithMedia` nếu phát livestream OBS/MediaMTX):
   `powershell -ExecutionPolicy Bypass -File .\scripts\start-demo.ps1 -WithMedia`.
4. Mở firewall Windows (Private/Radmin subnet) cho cổng `8000` (và `8888`/`1935` nếu xem/phát qua mạng).
5. Trên máy khác, truy cập `http://<RADMIN_IP>:8000/streams` để kiểm tra đồng bộ chat, HLS playback và polling.
6. Khi kết thúc demo, dừng sạch bằng:
   `powershell -ExecutionPolicy Bypass -File .\scripts\start-demo.ps1 -Stop`.

## Tiêu chí nghiệm thu

- Nhiều máy truy cập cùng origin `http://<RADMIN_IP>:8000`, giữ session ổn định, không gặp HTTP 419.
- Comment `published` đồng bộ tự động qua polling; không nhân đôi và không tự cuộn khi đang đọc tin cũ.
- Dừng demo hoặc ngắt OBS tự động đưa trạng thái phòng live về `ended`/offline.

## Anti-patterns

- Chạy mỗi máy một DB local riêng rồi coi là đã đồng bộ.
- Đặt `SESSION_DOMAIN=localhost` hoặc `127.0.0.1` khi truy cập qua IP Radmin.
- Mở mọi port ra Public profile hoặc đẩy FastAPI/PostgreSQL ra Internet công cộng không cần thiết.
- Chạy `start-demo.ps1` khi đang đứng sai git branch hoặc `.neon` branch.
