---
name: radmin-lan-collab
description: Chạy Laravel và FastAPI qua Radmin/LAN để nhiều máy test đồng thời.
scope: P1/P2/P4, DevOps
---

# Radmin/LAN collaboration

## Khi nào dùng

Dùng để cấu hình máy chủ Radmin/LAN, test hai máy hoặc shared host/session.

## Quy tắc bắt buộc

- Không hardcode secret/credential. IP mạng/port ví dụ có thể dùng, không phải secret.
- Laravel bind `0.0.0.0:8000` để nhận LAN/VPN; FastAPI có thể giữ
  `127.0.0.1:8001` nếu cùng máy và Laravel gọi trực tiếp.
- Các máy client dùng cùng Laravel origin/host/scheme; không trộn
  `localhost`, IP và hostname trong một phiên.
- Không mở PostgreSQL hoặc FastAPI ra Internet công cộng nếu không cần.
- Nếu reverse proxy/tunnel HTTPS, cấu hình forwarded scheme/proxy allowlist an toàn.

## Bước thực hiện

1. Xác nhận IP Radmin của máy chủ, ví dụ `26.237.45.72`, và cổng 8000.
2. Cập nhật `.env` local:
   `APP_URL=http://<RADMIN_IP>:8000`, `SESSION_DOMAIN=null`,
   `SESSION_SECURE_COOKIE=false` cho HTTP LAN, `DB_SSLMODE=require`.
   Dùng [docs/MULTI_DEVICE_SETUP.md](../../docs/MULTI_DEVICE_SETUP.md).
3. FastAPI cùng máy:
   `uvicorn main:app --host 127.0.0.1 --port 8001`.
4. Laravel:
   `php artisan config:clear`
   và `php artisan serve --host 0.0.0.0 --port 8000`.
5. Mở firewall TCP 8000 theo profile/private/Radmin subnet đã xác nhận;
   8001 chỉ mở theo nhu cầu và giới hạn nguồn.
6. Từ máy khác: ping IP, test port rồi mở `http://<RADMIN_IP>:8000/streams`.
   Đăng nhập hai tài khoản, gửi bình luận và chờ cursor polling.

## Tiêu chí nghiệm thu

- Hai máy truy cập cùng origin, giữ session, không HTTP 419.
- Comment `published` xuất hiện tự động trên máy khác; không nhân đôi.
- Cuộn lên không bị tự kéo xuống; có cơ chế tin nhắn mới phía dưới.
- Không cần secret Neon trên máy client.

## Anti-patterns

- Mỗi máy chạy SQLite/local Laravel rồi coi là đã đồng bộ.
- Đặt `SESSION_DOMAIN=localhost`/`127.0.0.1` rồi truy cập qua IP.
- Cộng `*` Trusted Proxies hoặc mở mọi port ra Public profile.
- Coi FastAPI 8001 public là bắt buộc cho browser; trình duyệt không cần cổng này.

