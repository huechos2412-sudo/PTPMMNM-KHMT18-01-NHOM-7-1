# Hệ thống kiểm duyệt bình luận rác Livestream

Ứng dụng hỗ trợ streamer và moderator kiểm duyệt bình luận trong lúc livestream. Giao diện theo bố cục xem video và live chat kiểu YouTube Watch + Live Chat; backend Laravel phục vụ trang Blade và JSON polling, PostgreSQL lưu dữ liệu, còn FastAPI cung cấp điểm/nhãn phân tích spam.

> **Cảnh báo môi trường:** Khi phát triển hoặc kiểm thử với Neon, chỉ dùng nhánh **dev/test**. Không chạy migration hoặc seeder trên production nếu chưa có kế hoạch triển khai và phê duyệt rõ ràng. Không đưa `.env`, connection string, mật khẩu hay API key vào Git.

## Mục lục

- [Tổng quan và kiến trúc](#tổng-quan-và-kiến-trúc)
- [Quy ước cốt lõi](#quy-ước-cốt-lõi)
- [Yêu cầu môi trường](#yêu-cầu-môi-trường)
- [Cài đặt](#cài-đặt)
- [Chạy ứng dụng](#chạy-ứng-dụng)
- [Chạy nhiều thiết bị trong LAN](#chạy-nhiều-thiết-bị-trong-lan)
- [Tài khoản và kiểm tra nhanh](#tài-khoản-và-kiểm-tra-nhanh)
- [Kiểm thử và smoke E2E](#kiểm-thử-và-smoke-e2e)
- [Troubleshooting](#troubleshooting)
- [Tài liệu tham khảo](#tài-liệu-tham-khảo)

## Tổng quan và kiến trúc

Luồng bình luận được chấm điểm trong quá trình gửi, sau đó hiển thị và cập nhật trạng thái qua polling theo cursor mỗi vài giây. Bình luận đang chờ duyệt chỉ được thông báo cho người gửi và moderator/admin; không xuất hiện trong feed công khai.

| Thành viên | Phạm vi |
|---|---|
| **P1 — Laravel Core** | Auth/RBAC, PostgreSQL, streams/comments, chính sách truy cập và quyết định trạng thái dựa trên ngưỡng của từng phòng. |
| **P2 — AI service** | FastAPI `POST /v1/moderate`; phân tích nội dung và trả điểm/nhãn/lý do theo contract. |
| **P3 — API client & audit** | Tích hợp client ngoài, `X-API-Key`, idempotency và nhật ký `moderation_logs`. |
| **P4 — UI/UX & test** | Trải nghiệm live chat/kiểm duyệt, bộ dữ liệu, kiểm thử và bàn giao. |

```text
Browser ── Blade / JSON polling ── Laravel ── PostgreSQL (Neon/Supabase)
                                      │
                                      └── HTTP POST /v1/moderate ── FastAPI
External integration ── POST /api/v1/external/comments ── Laravel
```

Monorepo chính:

- `apps/web-php/` — ứng dụng Laravel 12.
- `apps/ai-service/` — dịch vụ FastAPI chạy độc lập.
- `apps/external-demo/` — khu vực demo tích hợp ngoài.
- `datasets/` — fixture/dataset kiểm thử.
- `infra/db/` — tài liệu/schema tham khảo cơ sở dữ liệu.
- `docs/` — contract và hướng dẫn tích hợp.

## Quy ước cốt lõi

| Hạng mục | Quy ước hiện tại |
|---|---|
| RBAC | `viewer`, `streamer`, `moderator`, `admin`. Đăng ký mới luôn tạo `viewer`; admin có toàn quyền; streamer quản lý phòng của mình; moderator xử lý hàng chờ. |
| Trạng thái bình luận | `published` (hiển thị “Đã duyệt”), `pending_review`, `hidden`. Chưa dùng `rejected`. |
| Bảng API client | `api_clients` — chỉ lưu hash của API key, không lưu key thô. |
| Quyết định moderation | AI trả `spam_score`, `targeted_abuse_score`, `label` (`normal`, `spam`, `review`) và `reason`; Laravel áp ngưỡng phòng, đồng thời chỉ auto-block khi AI xác định công kích streamer với `targeted_abuse_score >= 0.80`. AI không được tự chuyển bình luận thành `hidden`. |
| Fallback | Khi AI timeout, lỗi kết nối, HTTP lỗi hoặc trả dữ liệu không hợp lệ, Laravel giữ bình luận ở `pending_review` với `moderation_source=fallback_pending`. |
| Idempotency | Web và API ngoài dùng `Idempotency-Key`. Retry cùng key/cùng nội dung trả lại bình luận cũ; cùng key nhưng nội dung khác nhận HTTP 409. |
| Bảo vệ nội dung | Blade escape nội dung bằng cú pháp `{{ }}`; feed công khai chỉ trả `published`. |

FastAPI dùng rule nhanh cho tín hiệu spam rõ ràng (ví dụ nhiều liên kết); các trường hợp còn lại gọi mô hình Ollama. FastAPI warm-up model khi khởi động với ngân sách cold-start 30 giây và giữ model trong bộ nhớ để request warm thường hoàn tất dưới timeout Laravel `AI_SERVICE_TIMEOUT=3`. Nếu warm-up/inference lỗi hoặc vượt timeout, Laravel vẫn fail-closed sang `pending_review`; xem `/health` để xác nhận model đã sẵn sàng.

## Yêu cầu môi trường

- PHP **8.2 trở lên** và Composer.
- PHP extensions: `mbstring`, `pdo_pgsql`, `openssl`, `fileinfo`; `pdo_sqlite` để chạy test SQLite.
- PostgreSQL trên Neon/Supabase hoặc PostgreSQL tương thích. Khi dùng cloud PostgreSQL, bật SSL với `DB_SSLMODE=require`.
- Python và pip để chạy FastAPI.
- Node.js và npm nếu cần cài/build assets qua Vite.
- HLS.js được đóng gói bằng npm/Vite để hỗ trợ HLS trên Chromium; Safari dùng native HLS khi trình duyệt hỗ trợ.
- PowerShell trên các lệnh ví dụ dưới đây.

## Cài đặt

### 1. Lấy mã nguồn

```powershell
git clone <URL_REPOSITORY>
Set-Location <TEN_THU_MUC_REPOSITORY>
```

Thay `<URL_REPOSITORY>` bằng URL repository mà nhóm cung cấp. Không đưa credential vào URL clone.

### 2. Cài Laravel và tạo cấu hình local

```powershell
Set-Location apps/web-php
composer install --no-interaction
Copy-Item .env.example .env
php artisan key:generate
```

Mở `apps/web-php/.env` và cấu hình thông tin DB lấy từ secret manager/Neon console **chỉ ở máy local**:

```dotenv
APP_ENV=local
APP_DEBUG=true
DB_CONNECTION=pgsql
DB_SSLMODE=require
DB_URL=
AI_SERVICE_URL=http://127.0.0.1:8001
AI_SERVICE_TIMEOUT=3
MODERATION_DRIVER=mock
ALLOW_DEMO_SEEDING=false
```

Các giá trị trên là thiết lập mẫu, không chứa credential. Với Neon, chọn nhánh **dev/test** trước khi cấu hình DB; đặt connection URL vào `DB_URL` riêng trong `.env` hoặc cấu hình các biến `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` theo nhà cung cấp. Nếu dùng `DB_URL`, Laravel dùng URL đó làm nguồn cấu hình kết nối. Không chia sẻ nội dung `.env` hoặc in URL ra log/chat. Giữ `DB_SSLMODE=require`.

Trên Neon, tạo/chọn database và nhánh dev/test trong Neon Console. Không dùng nhánh `production` cho các bước phát triển bên dưới. Trên PostgreSQL local, tạo database rỗng trước khi migrate.

Kiểm tra kết nối và migration trước khi thay đổi schema:

```powershell
php artisan config:clear
php artisan migrate:status
```

Nếu migration còn pending, xác nhận lại chắc chắn DB là nhánh dev/test rồi mới chạy:

```powershell
php artisan migrate
```

Seeder tạo bốn tài khoản demo với mật khẩu cố định, nên **chỉ chạy sau khi xác nhận DB là local/dev/test dùng riêng**:

```powershell
php artisan db:seed
```

`DatabaseSeeder` từ chối chạy trên `APP_ENV=production` trừ khi bật `ALLOW_DEMO_SEEDING=true`. Đây là guard bổ sung, không thay thế việc xác minh DB đích; không bật cờ này trên production. Không dùng `composer run setup` cho DB production: script đó có lệnh migrate tự động.

### 3. Cài FastAPI service

Mở terminal thứ hai tại thư mục gốc repo:

```powershell
Set-Location apps/ai-service
python -m venv .venv
.\.venv\Scripts\Activate.ps1
pip install -r requirements.txt
```

### 4. Cài/build giao diện (nếu cần)

Từ `apps/web-php`:

```powershell
npm install
npm run build
```

Có thể bỏ qua bước này nếu chỉ chạy backend và assets đã được build sẵn.

## Chạy ứng dụng

Khởi động theo thứ tự sau, mỗi service trong terminal riêng:

**Terminal 1 — FastAPI** (từ `apps/ai-service`):

```powershell
.\.venv\Scripts\Activate.ps1
uvicorn main:app --host 127.0.0.1 --port 8001 --reload
```

Kiểm tra health:

```powershell
Invoke-RestMethod http://127.0.0.1:8001/health
```

Kết quả mong đợi có `status: ok`.

**Terminal 2 — Laravel** (từ `apps/web-php`):

```powershell
php artisan config:clear
php artisan serve
```

Laravel chạy mặc định tại `http://127.0.0.1:8000`. Mở trang phòng ở `/streams`.

Muốn Laravel gọi FastAPI thật, đổi trong `.env`:

```dotenv
MODERATION_DRIVER=http
AI_SERVICE_URL=http://127.0.0.1:8001
AI_SERVICE_TIMEOUT=3
```

Sau đó chạy `php artisan config:clear`. Nếu hai service ở hai máy/containers khác nhau, thay `127.0.0.1` bằng địa chỉ mà Laravel truy cập được.

## Chạy nhiều thiết bị trong LAN

Để nhiều trình duyệt cùng vào một phòng và chia sẻ live chat, chạy **một**
Laravel server trên host có kết nối tới nhánh Neon dev/test; các máy còn lại
chỉ mở trình duyệt tới cùng `http://<LAN_IP>:8000`. Không chạy SQLite riêng
trên từng client. Xem [hướng dẫn nhiều thiết bị](docs/MULTI_DEVICE_SETUP.md)
để cấu hình `APP_URL`/session, lệnh listen `0.0.0.0`, firewall Private,
HTTPS tunnel và checklist kiểm tra hai máy. Polling cursor làm mới mỗi 2 giây
khi tab đang mở; tab nền giãn thành 10 giây khi polling và 15 giây khi push
vẫn kết nối. Poll lỗi mạng/429/5xx mới tăng exponential backoff tối đa 30 giây
(429 tôn trọng `Retry-After`); một poll thành công xóa ngay trạng thái lỗi.
Polling vẫn hoạt động khi kênh push tùy chọn bị tắt hoặc mất kết nối. Khi đang
đọc tin cũ, chat không tự cuộn và có nút “Tin nhắn mới bên dưới”.

Cho buổi demo Radmin VPN, chạy
`powershell -ExecutionPolicy Bypass -File .\scripts\start-demo.ps1` từ thư mục gốc. Script chỉ chạy trên git branch và
Neon branch `dev-test-e2e`, dọn cache rồi khởi động FastAPI, queue worker và
Laravel. Laravel demo dùng proxy Python threaded trên `0.0.0.0:8000`, cân bằng
đến 4 worker PHP riêng trên `127.0.0.1:8010–8013`; nếu listener `8000` đã tồn
tại, script không thay thế nó. Script không migrate hoặc seed database. `.neon`
bị ignore và là cấu hình riêng từng
máy, vì vậy hãy giữ nhánh đó ở `dev-test-e2e` và xác nhận `.env` của Laravel
trỏ cùng nhánh trước khi xác nhận prompt an toàn trong script. Trên máy khác,
dùng `neon checkout dev-test-e2e --no-env-pull` để đổi branch pointer mà không
ghi đè `.env`; không chạy lệnh đó nếu chưa xác nhận đúng project.

## Tài khoản và kiểm tra nhanh

Chỉ dùng tài khoản dưới đây trong môi trường **local/dev/test riêng**, không dùng trên deployment có thể truy cập công khai:

| Vai trò | Email |
|---|---|
| Admin | `admin@example.com` |
| Moderator | `moderator@example.com` |
| Streamer | `streamer@example.com` |
| Viewer | `viewer@example.com` |

Mật khẩu demo hiện được định nghĩa trong seeder là `Password123!`. Hãy thay đổi hoặc xóa các tài khoản demo trước khi triển khai. Seeder tạo phòng MP4 mẫu và HLS mẫu cùng bình luận ban đầu.

1. Đăng nhập bằng viewer, mở phòng và gửi bình luận; nội dung chỉ có khoảng trắng bị từ chối.
2. Với `MODERATION_DRIVER=mock`, thử bình luận thường và nội dung có mẫu spam để thấy `published`/`pending_review`.
3. Với moderator/admin, mở `/moderation`, duyệt/ẩn/khôi phục bình luận và xem nhật ký trong giao diện phòng.
4. Với streamer, tạo/sửa phòng thuộc quyền sở hữu và chỉnh ngưỡng phòng.
5. Đăng ký tài khoản mới để kiểm tra rằng tự đăng ký luôn nhận role `viewer`.

Các route chính:

| Method | Route | Mô tả |
|---|---|---|
| GET | `/streams` | Danh sách và tìm kiếm phòng |
| GET | `/streams/{stream}` | Trang xem livestream/live chat |
| GET | `/streams/{stream}/comments?after_id=...` | Polling bình luận theo cursor |
| POST | `/streams/{stream}/comments` | Gửi bình luận (đăng nhập; cần `Idempotency-Key`) |
| GET | `/moderation` | Hàng chờ moderation (đăng nhập và policy) |
| PATCH | `/moderation/comments/{comment}/{action}` | Action `approve`, `hide`, `restore` |
| GET | `/admin/statistics` | Thống kê admin |
| GET | `/moderation/health` | Trạng thái AI/mock |
| POST | `/api/v1/external/comments` | API bình luận ngoài; cần `X-API-Key` và `Idempotency-Key` |

## Kiểm thử và smoke E2E

Automated tests dùng SQLite in-memory theo `apps/web-php/phpunit.xml`; cần bật `pdo_sqlite` cho PHP CLI:

```powershell
Set-Location apps/web-php
php artisan test
```

Hoặc chạy PHPUnit trực tiếp:

```powershell
vendor\bin\phpunit
```

Smoke E2E kết nối Laravel, FastAPI và Neon dev/test được hướng dẫn tại [`docs/P1_DAY2_E2E.md`](docs/P1_DAY2_E2E.md). Quy trình này tạo dữ liệu API client/comment trong DB nên chỉ chạy sau khi kiểm tra đúng nhánh dev/test; không chạy trên production và không seed trong quy trình smoke.

Các điểm cần xác minh:

- Gửi sạch: điểm thấp được Laravel ánh xạ thành `published`.
- Điểm bằng hoặc cao hơn ngưỡng: Laravel lưu `pending_review`; AI không tự lưu `hidden`.
- Tắt/timeout FastAPI: bình luận vẫn được ghi `pending_review` với `moderation_source=fallback_pending`.
- Retry cùng `Idempotency-Key`: một comment, không tạo log moderation mới; key trùng nhưng body khác trả 409.
- Xem `moderation_logs` để xác nhận hành động AI/fallback và moderator được ghi nhận.

## Troubleshooting

- **`mbstring` hoặc regex lỗi:** bật extension `mbstring` trong đúng `php.ini` mà PHP CLI dùng; kiểm tra bằng `php -m`.
- **Không kết nối PostgreSQL/Neon:** xác minh `DB_CONNECTION=pgsql`, DB đích là dev/test, thông tin DB còn hiệu lực và `DB_SSLMODE=require`; sau sửa `.env`, chạy `php artisan config:clear`. Không gửi URL/mật khẩu khi nhờ hỗ trợ.
- **Connection pooler:** nếu dùng Neon pooler, chọn URL/host pooler được cấp cho nhánh dev/test và xác minh kết nối bằng `php artisan migrate:status`. Không bật hoặc đổi pooling trong production khi chưa kiểm tra giới hạn kết nối và tương thích ứng dụng.
- **AI timeout/offline:** kiểm tra FastAPI `/health`, `AI_SERVICE_URL`, port `8001`, và `AI_SERVICE_TIMEOUT`; fallback bình thường là `pending_review`/`fallback_pending`.
- **HLS không phát:** một số browser không hỗ trợ HLS trực tiếp. Thử phòng MP4 để phân biệt lỗi nguồn HLS với lỗi ứng dụng; khả năng tương thích mọi trình duyệt (ví dụ cần HLS.js) hiện cần xác nhận.
- **Test báo thiếu SQLite driver:** cài/bật `pdo_sqlite` cho CLI hoặc cấu hình PHPUnit dùng PHP có extension đó.

## Tài liệu tham khảo

- [Contract schema/API/moderation](docs/CONTRACT.md)
- [Laravel setup chi tiết](apps/web-php/README.md)
- [FastAPI service](apps/ai-service/README.md)
- [P1 Day 2 E2E smoke run](docs/P1_DAY2_E2E.md)
- [P4 UI/test dependency gate](docs/P4_DAY1_UI_TEST_GATE.md)
