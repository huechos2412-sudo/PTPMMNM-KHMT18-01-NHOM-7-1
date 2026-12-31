# LiveGuard — Hệ thống Livestream & Kiểm duyệt Bình luận

**LiveGuard** là nền tảng livestream tích hợp phát sóng video trực tiếp (**OBS Studio → MediaMTX → HLS**) cùng hệ thống **Live Chat & kiểm duyệt bình luận thời gian thực** (Laravel 12 + PostgreSQL/SQLite + FastAPI AI service). Giao diện hỗ trợ đầy đủ **Dark/Light theme** theo bảng màu tím–hồng đặc trưng của LiveGuard.

> **Cảnh báo môi trường:** Khi phát triển hoặc kiểm thử với Neon, chỉ dùng nhánh **`dev-test-e2e`** (dev/test). Không chạy migration hoặc seeder trên production nếu chưa có kế hoạch triển khai và phê duyệt rõ ràng. Không đưa `.env`, connection string, mật khẩu hay API key vào Git.

## Mục lục

- [Tổng quan & kiến trúc](#tổng-quan--kiến-trúc)
- [Tính năng nổi bật đã hoàn thiện](#tính-năng-nổi-bật-đã-hoàn-thiện)
- [Yêu cầu môi trường (Prerequisites)](#yêu-cầu-môi-trường-prerequisites)
- [Cách cài đặt chi tiết (từng bước)](#cách-cài-đặt-chi-tiết-từng-bước)
- [Chạy demo nhiều thiết bị qua Radmin/LAN & MediaMTX](#chạy-demo-nhiều-thiết-bị-qua-radminlan--mediamtx)
- [Cấu trúc thư mục chính](#cấu-trúc-thư-mục-chính)
- [Tài khoản demo & kiểm tra nhanh](#tài-khoản-demo--kiểm-tra-nhanh)
- [Quy ước phát triển & kiểm tra](#quy-ước-phát-triển--kiểm-tra)
- [Xử lý lỗi thường gặp](#xử-lý-lỗi-thường-gặp)
- [Tài liệu tham khảo](#tài-liệu-tham-khảo)

## Tổng quan & kiến trúc

```text
OBS Studio ── RTMP (1935) ── MediaMTX ── HLS (8888, hls.js) ── Trình duyệt
                                                                    │
Browser ── Blade / JSON polling / Push ── Laravel (8000) ── PostgreSQL (Neon) / SQLite
                                                │
                                                └── HTTP POST /v1/moderate ── FastAPI (8001)
External integration ── POST /api/v1/external/comments ── Laravel
```

- **Laravel Web App (`apps/web-php/`):** Ứng dụng Laravel 12 xử lý xác thực, phân quyền RBAC, quản lý kênh/phòng livestream, trình phát HLS/VOD, polling bình luận theo cursor, hàng chờ kiểm duyệt và cài đặt hồ sơ/bảo mật.
- **MediaMTX (`infra/media/`):** Nhận luồng RTMP từ OBS trên cổng `1935`, phân phối HLS (`mpegts`) trên cổng `8888` cho trình duyệt (`hls.js` / Safari native HLS), tự động ghi hình fMP4 và reset trạng thái phòng qua hook khi ngừng phát.
- **AI Moderation Service (`apps/ai-service/`):** Dịch vụ FastAPI `POST /v1/moderate` phân tích nội dung bình luận (rule nhanh + mô hình Ollama) và trả `spam_score`, `targeted_abuse_score`, `label`, `reason` theo contract.
- **Chat Push Service (`apps/chat-push/`):** Dịch vụ SSE tùy chọn; polling theo cursor vẫn hoạt động độc lập khi push tắt.

## Tính năng nổi bật đã hoàn thiện

- **Livestream HLS & Trình phát đồng bộ theme:**
  - Phát trực tiếp từ OBS qua MediaMTX (`hls.js` kèm fallback native HLS) và phát lại video mẫu/đã ghi hình.
  - Tự động phát khi mở phòng live (có fallback `muted` + nút bật tiếng nếu trình duyệt chặn autoplay), nút **Trực tiếp** quay về live edge, hỗ trợ tua lùi trong cửa sổ segment HLS (`hlsSegmentCount: 300`, `hlsSegmentDuration: 1s`).
  - Nút play giữa khung hình (`.yt-big-play`) và thanh tiến trình/scrubber (`.yt-progress-played`, `.yt-progress-thumb`) dùng dải gradient tím–hồng (`--primary`, `--accent-pink`) đồng bộ với logo **LiveGuard**; giữ riêng badge/chấm đỏ cho trạng thái `TRỰC TIẾP`.
  - Tạo phòng phát trực tiếp 1 chạm từ `+ Tạo → Phát trực tiếp` kèm modal xác nhận và thẻ thông tin OBS (`Stream ID`, `Stream Key` dạng `stream-<id>`, URL HLS).
- **Quản lý kênh & Danh sách chặn:**
  - Ẩn/hiện video (`visibility = 'hidden'`, chỉ chủ kênh/admin thấy kèm nhãn `ĐÃ ẨN`) và xóa video khỏi kênh.
  - Quản lý danh sách chặn với tùy chọn thời hạn (`1 giờ`, `1 ngày`, `7 ngày`, `30 ngày` hoặc `Vĩnh viễn`), phân quyền Streamer/Admin, tích hợp đồng bộ vào thanh header & tab của kênh (`channels/blocked-users`).
  - Tìm kiếm toàn cục hiển thị thẻ kết quả video/livestream kèm bộ lọc danh mục, trạng thái và sắp xếp.
- **Quản lý hồ sơ & Bảo mật tài khoản (`/settings/profile`):**
  - Chia 2 thẻ điều hướng rõ ràng: **Hồ sơ & Ảnh nền** (`?tab=profile`) và **Bảo mật** (`?tab=security`).
  - Cho phép tải lên/gỡ **Ảnh đại diện**, **Ảnh nền (banner)**, chỉnh sửa phần **Giới thiệu kênh (`bio`)** với khung xem trước đồng bộ trang chủ kênh; lưu thành công tự động chuyển hướng về trang kênh.
  - Tab **Bảo mật** bố cục 2 cột hỗ trợ đổi mật khẩu (tối thiểu 10 ký tự, kiểm tra `current_password`) kèm card thông tin tài khoản và hướng dẫn an toàn.
- **Trang Đăng nhập & Đăng ký 50/50 tối giản:**
  - Header tối giản (`yt-header-minimal`) chỉ giữ lại logo **LiveGuard**, ẩn hoàn toàn sidebar bên trái (`is-auth-page`).
  - Chia đều `50/50` trên desktop (xếp 1 cột trên màn hình `<= 900px`): nửa trái là form Đăng nhập/Đăng ký; nửa phải là slideshow 5 ảnh không chữ (`auth/partials/showcase.blade.php`) chuyển cảnh kiểu **"Lộ ra" (Uncover)** mượt mà, tôn trọng `prefers-reduced-motion`.
- **Theme Sáng/Tối & Thông báo tự ẩn:**
  - Hỗ trợ Dark/Light theme qua CSS token (`:root` và `:root[data-theme="light"]`).
  - Flash/toast thông báo tự động biến mất sau 4–5 giây có nút đóng thủ công; thông báo thành công dùng nền gradient tím chữ trắng đồng bộ.

## Yêu cầu môi trường (Prerequisites)

- **PHP `^8.2`** (kèm extensions: `mbstring`, `pdo_pgsql`, `openssl`, `fileinfo`; bật thêm `pdo_sqlite` nếu chạy test SQLite hoặc chạy local bằng SQLite).
- **Composer** (quản lý gói PHP).
- **Node.js & npm** (cài dependencies và build Vite bundle `hls.js` trong `apps/web-php/`).
- **Cơ sở dữ liệu:** PostgreSQL (khuyên dùng nhánh Neon `dev-test-e2e` với `DB_SSLMODE=require`) hoặc SQLite (cho chạy nhanh local/test).
- **Python 3 & pip** (nếu chạy dịch vụ AI `apps/ai-service/`).
- **MediaMTX + OBS Studio** (chỉ cần khi phát livestream RTMP → HLS thật; đặt file chạy tại `infra/media/mediamtx.exe`).

## Cách cài đặt chi tiết (từng bước)

### Bước 1: Clone repo & kiểm tra cấu trúc thư mục

```powershell
git clone <URL_REPOSITORY>
Set-Location <TEN_THU_MUC_REPOSITORY>
```

Kiểm tra nhanh các thư mục chính ở gốc repo: `apps/web-php`, `apps/ai-service`, `infra/media`, `scripts`, `docs`, `skills`.

### Bước 2: Cài đặt backend Laravel (`apps/web-php`)

```powershell
Set-Location apps/web-php
composer install --no-interaction
Copy-Item .env.example .env
php artisan key:generate
php artisan storage:link
```

> `php artisan storage:link` tạo symlink `public/storage -> storage/app/public` để hiển thị ảnh đại diện (avatar), ảnh nền (banner) và bản ghi hình.

### Bước 3: Cấu hình & khởi tạo Database Neon PostgreSQL

LiveGuard lưu toàn bộ dữ liệu ứng dụng (users, channels, streams, `bio`, avatar/banner metadata, comments, moderation logs, channel blocks, subscriptions) trên **Neon PostgreSQL** (nhánh **`dev-test-e2e`** khi phát triển/test; không dùng nhánh production và không commit `.env` hay connection string thật).

Mở `apps/web-php/.env` và điền thông tin lấy từ **Neon Console → Connection Details**:

```dotenv
APP_ENV=local
APP_DEBUG=true
APP_URL=http://127.0.0.1:8000

DB_CONNECTION=pgsql
DB_HOST=<your-neon-host>.aws.neon.tech
DB_PORT=5432
DB_DATABASE=<your-neon-database>
DB_USERNAME=<your-neon-user>
DB_PASSWORD=<your-neon-password>
DB_SSLMODE=require
DB_PERSISTENT=true
# Tùy chọn: dùng DB_URL thay cho các biến DB_* rời (nếu điền DB_URL, Laravel ưu tiên DB_URL)
DB_URL=

AI_SERVICE_URL=http://127.0.0.1:8001
AI_SERVICE_TIMEOUT=12
MODERATION_DRIVER=mock
ALLOW_DEMO_SEEDING=false
MEDIA_HLS_BASE_URL=http://127.0.0.1:8888
```

- **Direct vs Pooled connection trên Neon:**
  - **Pooled connection** (host có hậu tố `-pooler`): khuyên dùng cho traffic web/runtime nhiều kết nối đồng thời.
  - **Direct connection** (host không có `-pooler`): khuyên dùng khi chạy `php artisan migrate` hoặc thao tác DDL/schema dài.
- **Lưu ý bảo mật:** Luôn giữ `DB_SSLMODE=require`, kiểm tra `.neon` đang trỏ nhánh `dev-test-e2e`, và không đưa credential thật vào Git.

Kiểm tra kết nối, trạng thái migration và chạy migration lên Neon:

```powershell
php artisan config:clear
php artisan migrate:status
php artisan migrate
```

*(Tùy chọn, chỉ chạy trên DB dev/test trống nếu cần tài khoản mẫu: `php artisan db:seed`.)*

#### Đồng bộ dữ liệu cũ từ SQLite local sang Neon (nếu có)

Mặc định các bài test PHPUnit dùng SQLite in-memory (`phpunit.xml`), còn file `apps/web-php/database/database.sqlite` (nếu tồn tại) thường rỗng `0 byte`. Nếu bạn có dữ liệu thật trong SQLite local muốn chuyển sang Neon:
1. **Dry-run kiểm tra số bản ghi trước khi ghi:**
   ```powershell
   php artisan tinker --execute="echo json_encode(['users' => DB::connection('sqlite')->table('users')->count(), 'streams' => DB::connection('sqlite')->table('streams')->count(), 'comments' => DB::connection('sqlite')->table('comments')->count()]);"
   ```
2. **Sao lưu Neon trước khi nhập** (hoặc tạo snapshot/branch mới trên Neon Console).
3. Chạy `php artisan migrate` trên Neon để đảm bảo schema khớp 100%, sau đó xuất/nhập theo thứ tự khóa ngoại (`users` → `streams` → `comments` → `moderation_logs` → `channel_blocks` → `channel_subscriptions`) và đồng bộ lại sequence `setval(pg_get_serial_sequence(...))` trên PostgreSQL.

### Bước 4: Cài đặt & build frontend assets

Từ thư mục `apps/web-php/`:

```powershell
npm install
npm run build
```

- Khi phát triển giao diện JS (`resources/js/app.js`), có thể chạy `npm run dev` song song để Vite hot-reload.
- Các file `public/css/app.css`, `public/js/yt-player.js`, `public/js/app-ui.js`, `public/js/comments.js` được nạp trực tiếp qua `filemtime` trong `resources/views/layouts/app.blade.php`.

### Bước 5: Cài đặt & chạy dịch vụ phụ trợ (FastAPI & MediaMTX HLS)

- **Chạy FastAPI AI Service (tùy chọn — bỏ qua nếu dùng `MODERATION_DRIVER=mock`):**
  Mở terminal mới tại `apps/ai-service/`:
  ```powershell
  python -m venv .venv
  .\.venv\Scripts\Activate.ps1
  pip install -r requirements.txt
  uvicorn main:app --host 127.0.0.1 --port 8001 --reload
  ```
  Nếu dùng FastAPI thật, đổi `MODERATION_DRIVER=http` trong `apps/web-php/.env` rồi chạy `php artisan config:clear`.

- **Chạy MediaMTX cho luồng OBS → HLS (tùy chọn):**
  1. Đặt `mediamtx.exe` (v1.23.0 Windows amd64) vào `infra/media/mediamtx.exe`.
  2. File cấu hình đã có sẵn tại [`infra/media/mediamtx.yml`](infra/media/mediamtx.yml) (bật RTMP `:1935`, HLS `:8888`, `hlsAllowOrigins` cho `localhost:8000` / `127.0.0.1:8000` / `26.237.45.72:8000`).
  3. Chạy MediaMTX trực tiếp từ `infra/media/`:
     ```powershell
     Set-Location infra/media
     .\mediamtx.exe .\mediamtx.yml
     ```
  4. Cấu hình OBS Studio: **Server** `rtmp://127.0.0.1:1935/live`, **Stream Key** `stream-<id>` (hoặc copy trực tiếp trên form tạo livestream).

### Bước 6: Khởi chạy ứng dụng & kiểm tra nhanh

Tại `apps/web-php/`:

```powershell
php artisan config:clear
php artisan view:clear
php artisan serve
```

Mở trình duyệt tới `http://127.0.0.1:8000/streams` và kiểm tra nhanh:
- Trang `/login` và `/register`: header tối giản chỉ còn logo LiveGuard, không sidebar, bố cục 50/50 kèm slideshow Uncover.
- Đăng nhập tài khoản demo → thử tạo phòng livestream, mở trang kênh (`/channels/{id}`), trang cài đặt (`/settings/profile` với 2 tab Hồ sơ & Bảo mật).
- Chạy test tự động:
  ```powershell
  php artisan test
  ```

## Chạy demo nhiều thiết bị qua Radmin/LAN & MediaMTX

Repository có sẵn script [`scripts/start-demo.ps1`](scripts/start-demo.ps1) cho môi trường demo đa máy qua Radmin VPN (`http://26.237.45.72:8000`). Script chỉ cho phép chạy khi Git branch và `.neon` đều đang ở `dev-test-e2e`.

Từ thư mục gốc repo:

```powershell
# Khởi động đầy đủ FastAPI (8001), proxy 8000 + 4 PHP workers (8010-8013) và MediaMTX (1935/8888)
powershell -ExecutionPolicy Bypass -File .\scripts\start-demo.ps1 -WithMedia

# Kiểm tra cổng đang lắng nghe và trạng thái MediaMTX
powershell -ExecutionPolicy Bypass -File .\scripts\start-demo.ps1 -CheckOnly

# Dừng toàn bộ tiến trình demo và tự động reset các phòng đang live về offline
powershell -ExecutionPolicy Bypass -File .\scripts\start-demo.ps1 -Stop
```

Xem chi tiết cấu hình đa máy, firewall Windows và HTTPS tunnel tại [`docs/MULTI_DEVICE_SETUP.md`](docs/MULTI_DEVICE_SETUP.md).

## Cấu trúc thư mục chính

- `apps/web-php/` — Ứng dụng Laravel 12 (controllers, models, policies, migrations, Blade views, CSS/JS, tests).
- `apps/ai-service/` — Dịch vụ FastAPI kiểm duyệt bình luận (`main.py`, `tests/`).
- `apps/chat-push/` — Dịch vụ SSE push tùy chọn (`main.py`, `tests/`).
- `apps/external-client/` & `apps/external-demo/` — Client và ví dụ tích hợp API ngoài (`X-API-Key`).
- `infra/media/` — Cấu hình MediaMTX (`mediamtx.yml`) và nơi đặt `mediamtx.exe`.
- `infra/db/` — Tài liệu/schema tham khảo cơ sở dữ liệu.
- `scripts/` — Script chạy demo (`start-demo.ps1`, `demo-proxy.py`, `on-media-not-ready.ps1`, `on-record-complete.ps1`).
- `datasets/` — Bộ fixture kiểm thử tiếng Việt (`vi_toxicity_fixtures.json`).
- `docs/` — Contract API, hướng dẫn đa máy, smoke E2E và checklist UAT.
- `skills/` — Bộ skill tài liệu chuẩn của nhóm (`skills/README.md`).

## Tài khoản demo & kiểm tra nhanh

Chỉ dùng các tài khoản dưới đây trong môi trường **local/dev/test riêng** (mật khẩu mặc định trong seeder: `Password123!`):

| Vai trò | Email |
|---|---|
| Admin | `admin@example.com` |
| Moderator | `moderator@example.com` |
| Streamer | `streamer@example.com` |
| Viewer | `viewer@example.com` |

Các route chính:

| Method | Route | Mô tả |
|---|---|---|
| GET | `/streams` | Trang chủ danh sách & tìm kiếm phòng livestream |
| GET | `/streams/{stream}` | Trang xem livestream, player & live chat |
| GET | `/streams/{stream}/comments?after_id=...` | Polling bình luận theo cursor |
| POST | `/streams/{stream}/comments` | Gửi bình luận (đăng nhập; cần `Idempotency-Key`) |
| GET | `/channels/{streamer}` | Trang chủ kênh (tất cả, trực tiếp, video, giới thiệu) |
| GET | `/channels/{streamer}/blocked-users` | Quản lý danh sách người dùng bị chặn |
| GET / PUT | `/settings/profile` | Cài đặt hồ sơ, ảnh đại diện/banner & bio kênh |
| PUT | `/settings/profile/password` | Đổi mật khẩu tài khoản (tab Bảo mật) |
| GET | `/moderation` | Hàng chờ kiểm duyệt (moderator/admin) |
| PATCH | `/moderation/comments/{comment}/{action}` | Action `approve`, `hide`, `restore` |
| GET | `/admin/statistics` | Thống kê quản trị |
| GET | `/moderation/health` | Trạng thái AI/mock |
| POST | `/api/v1/external/comments` | API bình luận ngoài (`X-API-Key` + `Idempotency-Key`) |

## Quy ước phát triển & kiểm tra

- **Chạy kiểm thử tự động:** `Set-Location apps/web-php; php artisan test`
- **Kiểm tra định dạng & whitespace trước khi commit:** `git diff --check`
- **Dọn cache khi sửa view/route/config:** `php artisan view:clear; php artisan route:clear; php artisan config:clear`
- **Vùng bảo vệ cần cẩn trọng:** Không tự ý thay đổi logic/contract trong `apps/ai-service/*`, `apps/web-php/public/js/comments.js`, `apps/web-php/public/js/chat-optimistic.js`, `apps/web-php/public/js/chat-engagement.js` hoặc sửa schema DB ngoài migration đã được phê duyệt.

## Xử lý lỗi thường gặp

- **Thay đổi giao diện Blade/route chưa cập nhật:** Chạy `php artisan view:clear` và `php artisan route:clear` trong `apps/web-php/`, sau đó tải lại trình duyệt (`Ctrl+F5`).
- **Lỗi quyền ghi `storage/` hoặc `bootstrap/cache/` (Linux/WSL/macOS):** Đảm bảo quyền ghi cho `apps/web-php/storage` và `apps/web-php/bootstrap/cache` (ví dụ `chmod -R 775 storage bootstrap/cache`), đồng thời chạy `php artisan storage:link` nếu ảnh avatar/banner bị lỗi 404.
- **Lỗi kết nối PostgreSQL/Neon hoặc SSL:**
  - Xác minh `DB_CONNECTION=pgsql`, `DB_SSLMODE=require`, đúng nhánh `dev-test-e2e` và credential còn hiệu lực, sau đó chạy `php artisan config:clear`.
  - Nếu chạy `php artisan migrate` qua Neon `-pooler` bị treo hoặc lỗi prepared statement/advisory lock, tạm đổi `DB_HOST` / `DB_URL` sang **Direct connection** (bỏ `-pooler`) để migrate rồi chuyển lại pooler khi chạy web.
  - Nếu bật `DB_PERSISTENT=true` qua Neon pooler và gặp lỗi kết nối cũ bị đóng, đổi `DB_PERSISTENT=false` rồi chạy `php artisan config:clear`.
- **Test báo thiếu SQLite hoặc `mbstring`:** Bật `pdo_sqlite` và `mbstring` trong `php.ini` của PHP CLI (`php -m` để kiểm tra).
- **AI timeout/offline:** Kiểm tra `http://127.0.0.1:8001/health`, `AI_SERVICE_URL` và `AI_SERVICE_TIMEOUT`; khi AI offline, Laravel tự fallback bình luận sang `pending_review` (`moderation_source=fallback_pending`).
- **Luồng HLS không phát hoặc báo CORS:** Kiểm tra MediaMTX đang chạy (`.\scripts\start-demo.ps1 -CheckOnly`), `MEDIA_HLS_BASE_URL` khớp origin trình duyệt, và origin đó nằm trong `hlsAllowOrigins` của `infra/media/mediamtx.yml`.

## Tài liệu tham khảo

- [Contract schema/API/moderation](docs/CONTRACT.md)
- [Laravel setup chi tiết](apps/web-php/README.md)
- [FastAPI service](apps/ai-service/README.md)
- [Hướng dẫn nhiều thiết bị (Radmin/LAN)](docs/MULTI_DEVICE_SETUP.md)
- [P1 Day 2 E2E smoke run](docs/P1_DAY2_E2E.md)
- [Checklist UAT](docs/UAT_DAY2_CHECKLIST.md)
- [Bộ skills chuẩn của dự án](skills/README.md)
