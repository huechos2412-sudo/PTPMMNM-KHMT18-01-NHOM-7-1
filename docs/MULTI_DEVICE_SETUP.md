# Chạy LiveGuard cho nhiều thiết bị

Hướng dẫn này dùng một Laravel server duy nhất trong mạng LAN hoặc qua một
HTTPS tunnel/domain dùng chung. Các trình duyệt truy cập cùng server nên dùng
chung session server-side và cùng PostgreSQL; không cần chạy Laravel hay kết
nối Neon riêng trên từng máy người xem.

## 1. Cấu hình database và URL

Trên máy chạy Laravel, cấu hình `apps/web-php/.env` bằng thông tin nhánh Neon
dev/test được nhóm xác nhận. Không chia sẻ nội dung `.env`.

```dotenv
APP_ENV=local
APP_DEBUG=false
APP_URL=http://<LAN_IP>:8000
DB_CONNECTION=pgsql
DB_SSLMODE=require
SESSION_DOMAIN=null
SESSION_SECURE_COOKIE=false
SESSION_DRIVER=file
```

`<LAN_IP>` là IPv4 riêng của máy chủ, ví dụ lấy bằng:

```powershell
Get-NetIPAddress -AddressFamily IPv4 |
    Where-Object { $_.IPAddress -notlike '127.*' -and $_.AddressState -eq 'Preferred' } |
    Select-Object InterfaceAlias,IPAddress
```

Chọn địa chỉ của adapter Wi-Fi/Ethernet thực sự dùng chung với client. Mọi
người phải mở cùng scheme và host, ví dụ `http://<LAN_IP>:8000`; không trộn
`localhost`, IP và hostname trong cùng một phiên đăng nhập. `SESSION_DOMAIN`
để `null` dùng cookie host-only; `SANCTUM_STATEFUL_DOMAINS` không cần vì app
hiện không dùng Sanctum. Polling/fetch dùng cùng origin Laravel nên không cần
CORS. FastAPI chỉ được Laravel gọi server-to-server.

Với HTTPS tunnel/domain, đặt `APP_URL=https://<DOMAIN>`, dùng
`SESSION_SECURE_COOKIE=true` và đảm bảo proxy chuyển tiếp scheme/host an toàn.
Đặt `TRUSTED_PROXIES` thành IP/CIDR chính xác của reverse proxy đang kết nối
đến Laravel (danh sách phân tách bằng dấu phẩy); không dùng `*`. Nếu nhà cung
cấp tunnel dùng proxy IP động, cấu hình allowlist theo tài liệu nhà cung cấp
hoặc dùng reverse proxy có dải IP ổn định. Khởi động lại ứng dụng sau khi đổi.
Không dùng URL HTTP bên trong trang HTTPS. Không mở Laravel, FastAPI hay
PostgreSQL ra Internet công cộng để tiện kiểm thử.

Sau khi cập nhật `.env`:

```powershell
Set-Location apps/web-php
php artisan config:clear
```

## 2. Khởi động trên máy chủ LAN

Terminal FastAPI (chỉ cần khi `MODERATION_DRIVER=http`):

```powershell
Set-Location apps/ai-service
.\.venv\Scripts\Activate.ps1
uvicorn main:app --host 127.0.0.1 --port 8001
```

Terminal Laravel:

```powershell
Set-Location apps/web-php
php artisan config:clear
php artisan serve --host 0.0.0.0 --port 8000
```

Terminal queue moderation (không chặn request POST bằng FastAPI):

```powershell
Set-Location apps/web-php
php artisan queue:work --queue=default --sleep=1 --tries=1
```

`MODERATION_ASYNC=true` trong `.env` để POST trả bình luận pending ngay và worker xử lý
AI ở nền. Nếu worker gián đoạn, `CommentModerationService` vẫn giữ bình luận ở
`pending_review` theo fallback contract hiện có.

Nếu vừa cài dependency hoặc sửa giao diện, build asset trước:

```powershell
npm install
npm run build
```

Chỉ cho phép TCP `8000` từ profile Private/mạng LAN tin cậy. Mở PowerShell
Administrator trên máy host nếu Windows Firewall đang chặn:

```powershell
New-NetFirewallRule -DisplayName "LiveGuard LAN 8000" `
    -Direction Inbound -Action Allow -Protocol TCP -LocalPort 8000 -Profile Private
```

Không cần mở cổng FastAPI `8001` cho các trình duyệt; chỉ mở trong mạng riêng
nếu Laravel và FastAPI nằm trên hai host riêng, giới hạn nguồn đến host Laravel.
Không mở cổng PostgreSQL/Neon trên firewall máy client.

## 3. Kiểm tra từ hai máy

1. Xác nhận server đang trỏ đúng nhánh Neon dev/test đã thống nhất và
   `DB_SSLMODE=require`. Tất cả trình duyệt đi qua cùng Laravel host; không
   dùng SQLite cục bộ cho server này.
2. Từ máy B, mở `http://<LAN_IP>:8000/streams`. Nếu không tải được, kiểm tra
   IP, cùng mạng, firewall profile Private và cổng 8000.
3. Đăng nhập hai tài khoản khác nhau ở hai trình duyệt/máy; dùng cửa sổ riêng
   nếu thử trên cùng máy. Tạo bình luận bình thường không chứa spam/link để
   nó được `published`.
4. Mở cùng stream ở cả hai máy. Máy B sẽ nhận bình luận mới qua JSON cursor
   polling mỗi giây khi tab đang mở (4 giây khi chạy nền), không cần refresh. Nếu B đang cuộn lên, danh sách không
   tự kéo xuống; bấm “Tin nhắn mới bên dưới” để tới cuối.
5. Thử gửi liên tục và retry cùng request nếu có thể; mỗi thao tác trình duyệt
   tự tạo `Idempotency-Key`. Bình luận chờ duyệt của viewer chỉ hiện với chính
   người gửi; moderator/admin và streamer sở hữu phòng có thể xem hàng chờ,
   nhưng chỉ moderator/admin được duyệt/ẩn/khôi phục.
6. Nếu gặp HTTP 419, đảm bảo mọi máy dùng chính xác cùng origin/scheme, cookie
   được bật, không dùng tab HTTPS gọi HTTP, rồi chạy `php artisan config:clear`
   và đăng nhập lại. Với tunnel HTTPS, kiểm tra HTTPS forwarding và
   `SESSION_SECURE_COOKIE=true`.
7. Nếu HLS không phát trong Chromium, kiểm tra URL playlist/segment HTTPS và
   header CORS do máy chủ media trả về cho origin của LiveGuard; HLS.js cần
   quyền tải playlist và từng segment từ origin đó.

## Lưu ý nếu chạy nhiều Laravel server

Chỉ dùng một Laravel server là cấu hình được kiểm thử đơn giản nhất. Nếu chủ
động chạy nhiều app instances, ngoài cùng Neon branch và cùng `APP_KEY`, phải
cấu hình session/cache dùng chung và đảm bảo cookie domain phù hợp. `file`
session trên từng máy là độc lập; chỉ trỏ nhiều server vào chung PostgreSQL
không tự chia sẻ phiên đăng nhập hoặc file session. Không đổi session backend
trên môi trường dùng chung nếu chưa cấu hình và kiểm thử bảng/store tương ứng.
