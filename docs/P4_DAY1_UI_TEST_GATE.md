# P4 — UI, dataset và dependency gate cuối Ngày 1

## 1. Phạm vi và nguồn đối chiếu

Tài liệu này chuẩn bị phần UI/kiểm thử của P4, không tích hợp hoặc gọi FastAPI thật. Đối chiếu được thực hiện với:

- Laravel migrations, routes, policies, views và `docs/CONTRACT.md` trong repo.
- Cấu hình Neon dev/test cho `Streaming_db`, schema `public` (chỉ đối chiếu catalog; không đọc dữ liệu người dùng hay thay đổi DB). Không dùng tài liệu này làm xác nhận trạng thái production.
- Fixture mẫu tại [`../datasets/p4_moderation_fixtures.json`](../datasets/p4_moderation_fixtures.json).

### Migration và bảng đang có trên Neon

Catalog nhánh dev/test ghi nhận bảy Laravel migrations: `create_users_table`, `create_cache_table`, `create_jobs_table`, `create_streams_table`, `create_comments_table`, `create_moderation_logs_table`, `create_api_clients_table` (đều batch 1).

Các bảng lõi `users`, `streams`, `comments`, `moderation_logs`, `api_clients` cùng bảng `migrations`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs` hiện có trong `public`. Không thấy bảng `external_api_clients`.

## 2. Bảng đối chiếu Contract / Schema

| Hạng mục | Laravel / Neon hiện có | Tên hoặc yêu cầu đầu vào | Đánh giá P4 |
|---|---|---|---|
| Vai trò | `users.role`: `viewer`, `streamer`, `moderator`, `admin`; default `viewer`; có check constraint. | Bốn role như yêu cầu. | **READY** — dùng đúng tên hiện hành. |
| Phòng | `streams.owner_id`, `title`, `description`, `stream_source_url`, `is_live`, `spam_threshold NUMERIC(3,2)` default `0.60`, giới hạn 0–1. | `owner_id`, URL video, trạng thái live và ngưỡng theo phòng. | **READY** — có trường số ngưỡng trong form tạo/sửa phòng; chưa có slider dạng range. |
| Bình luận | `comments.stream_id`, nullable `user_id`, nullable `external_author_name`, `body`, `status VARCHAR(20)`, nullable `spam_score NUMERIC(4,3)`, `moderation_source`, unique `idempotency_key`, timestamps; có index `(stream_id,status,created_at)`. | Dự kiến `approved`, `pending_review`, `hidden`, `rejected`. | **NEED_CONFIRM** — core chỉ cho phép `published`, `pending_review`, `hidden`; DB check constraint từ chối `approved` và `rejected`. |
| Tên trạng thái UI | Feed/controller/API dùng `published`; hành động duyệt chuyển comment sang `published`. | UI mô tả “approved/đã duyệt”. | **NEED_CONFIRM** — đề xuất chỉ hiển thị nhãn “Đã duyệt” nhưng giữ giá trị lưu/API là `published`. Xác nhận với P1/P3 trước khi viết assertion dùng `approved`. |
| Từ chối | Không có trạng thái `rejected` trong migration, DB constraint, bộ lọc hay route moderation; hiện có `approve`, `hide`, `restore`. | Có trạng thái `rejected`, thao tác từ chối. | **BLOCKED** nếu Ngày 1 yêu cầu bắt buộc từ chối: cần P1/P3 chốt có thêm status/action/migration hay không. Không giả lập như thể backend đã hỗ trợ. |
| Client API ngoài | Bảng thật là `api_clients(id,name,key_hash,is_active,created_at)`; `key_hash` unique. | Tên dự kiến `external_api_clients`. | **NEED_CONFIRM** — API/contract hiện dùng `api_clients`. Giữ tên hiện tại trong UI/test trừ khi P1 xác nhận migration đổi tên. |
| Nhật ký | `moderation_logs(comment_id,actor_id,action,old_status,new_status,old_reason,new_reason,created_at)`; FK tới comment/user. | Xem lịch sử và lý do thao tác. | **READY** — UI có thể render lịch sử; các status cũ/mới phải dùng enum backend, không hard-code `approved`. |
| Schema theo phòng | Các FK/index chính hiện diện trên Neon; `spam_threshold` có check 0–1. | Lọc comment theo stream và status. | **READY** — polling và moderation query cần luôn giới hạn theo `stream_id`. |

### Role và quyền mà UI/test phải phản ánh

| Role | Feed phòng | Bình luận `pending_review` | Màn moderation / thao tác |
|---|---|---|---|
| `viewer` | Chỉ thấy `published`. | Chỉ thấy thông báo của comment do chính mình gửi; không thấy body pending của người khác. | Không truy cập `/moderation`, không duyệt/ẩn/khôi phục. |
| `streamer` | Như viewer; được sửa phòng/ngưỡng thuộc sở hữu mình. | Theo quy tắc người gửi. | Không phải moderator chỉ vì sở hữu stream; không thao tác moderation. |
| `moderator` | Feed công khai chỉ có `published`. | Hàng chờ moderation thấy nội dung để xử lý; polling public không đưa pending vào feed. | Có hàng chờ; hiện hỗ trợ duyệt (`published`), ẩn (`hidden`), khôi phục (`published`); chưa có từ chối. |
| `admin` | Theo quyền quản trị. | Có thể xem qua moderation queue. | Policy bypass cho admin và route queue cho phép admin; có thống kê. |

## 3. Payload và contract cho UI/test

### FastAPI moderation — contract, chưa gọi service thật trong P4

Request theo `docs/CONTRACT.md` và schema FastAPI hiện tại:

```json
{
  "comment_id": 42,
  "stream_id": 12,
  "author_id": 34,
  "text": "Bình luận cần kiểm duyệt",
  "threshold": 0.6,
  "recent_hashes": []
}
```

`author_id` có thể `null` với comment ngoài. Contract hiện yêu cầu response có `spam_score` 0–1, `label` (`normal`, `spam`, `review`) và `reason` nullable. Laravel tự so sánh score với `streams.spam_threshold` để lưu `published` hoặc `pending_review`; AI không quyết định status và không thể tự đặt `hidden`. Response FastAPI cũ có `status` vẫn được chấp nhận chuyển tiếp, nhưng Laravel kiểm tra rồi bỏ qua field đó.

### API comment ngoài

`POST /api/v1/external/comments` nhận `X-API-Key`, `Idempotency-Key` và body:

```json
{
  "stream_id": 12,
  "author_name": "Tài khoản tích hợp mẫu",
  "body": "Xin chào mọi người!"
}
```

Test contract: key hợp lệ + key idempotency mới → `201`; retry cùng key/cùng nội dung → `200`, `duplicate=true`; cùng key/khác nội dung → `409`; API key sai/không active → `401`; payload/key thiếu hoặc sai → `422`. Không ghi raw API key vào fixture hoặc log.

### Polling comment và thay đổi moderation

Request polling dùng `GET /streams/{stream}/comments?after_id=...&after_moderation_log_id=...`. Response hiện có `comments`, `comment_updates`, `removed_ids`, `own_statuses`, `next_after_id`, `next_moderation_log_id`. Test feed phải kiểm tra comment được duyệt sau cursor cũ được thêm vào feed, comment bị ẩn được gỡ khỏi feed, và nội dung pending chỉ trả cho đúng tác giả.

### Hành động moderation

Route hiện tại là `PATCH /moderation/comments/{comment}/{action}`, với action `approve`, `hide`, `restore`; payload có `reason` optional. `approve`/`restore` lưu status `published`; `hide` lưu `hidden`. Chưa có action `reject`.

## 4. Wireframe màn hình moderation

```text
┌──────────────────────── HÀNG CHỜ KIỂM DUYỆT ────────────────────────┐
│ Stream [Tất cả ▾] Trạng thái [Chờ duyệt ▾] Từ [____] Đến [____]    │
│                                               [Lọc] [Xóa lọc]      │
├─────────────────────────────────────────────────────────────────────┤
│ [Chờ duyệt] Tác giả · Tên stream · thời gian · score (nếu có)       │
│ Nội dung comment (escaped text; không render HTML do người dùng gửi)│
│ Lý do [________________________] [Duyệt] [Ẩn] [Lịch sử ▾]          │
│   Nhật ký: actor · action · status cũ → status mới · reason · time  │
├─────────────────────────────────────────────────────────────────────┤
│ [Đã đăng] ... [Ẩn] [Lịch sử ▾]                                     │
│ [Ẩn] ... [Khôi phục] [Lịch sử ▾]                                   │
│ Trang trước  1  2  3  Trang sau                                    │
└─────────────────────────────────────────────────────────────────────┘
```

- Chỉ moderator/admin thấy trang queue và action; viewer/streamer nhận `403` nếu truy cập trực tiếp.
- Bộ lọc bám contract hiện có: `stream_id`, `status`, `from`, `to`; pagination giữ query filters.
- Các lựa chọn status phản ánh backend: `pending_review`, `published` (nhãn giao diện “Đã duyệt”), `hidden`.
- Nút “Từ chối” và filter “rejected” chỉ được thêm sau khi P1/P3 chốt enum và API.
- Mỗi status cần badge có chữ, không chỉ dùng màu. Có thông báo loading, lỗi, danh sách rỗng; điều khiển form/nút dùng được bằng bàn phím và focus dễ thấy.
- Lịch sử hiển thị actor, action, `old_status → new_status`, `old_reason → new_reason`, thời gian; mọi trường văn bản render escaped.

## 5. Dataset và test cases mẫu

Fixture ở [`../datasets/p4_moderation_fixtures.json`](../datasets/p4_moderation_fixtures.json) gồm:

- Bình luận bình thường/tích cực và link hợp lệ.
- Spam link, seeding/lừa đảo, quảng cáo lặp, nội dung lặp từ.
- Ca biên để moderator đánh giá thủ công; nhãn fixture là nhãn đánh giá, không khẳng định AI đã phân loại đúng.
- Kiểm tra API idempotency: retry cùng key/nội dung và reuse key với nội dung khác.
- Kiểm tra quyền theo role, XSS escaped, pending riêng người gửi, moderation history và cursor polling.

**Nguyên tắc assertion:** status kiểm thử backend dùng `published`, `pending_review`, `hidden`; không assert `approved`/`rejected` cho tới khi schema/API được chốt. Các nhãn dữ liệu `normal`, `spam`, `review` là nhãn đánh giá dataset, không phải giá trị cột `comments.status`.

## 5.1. Đo FN/FP và trạng thái triển khai ngưỡng

Fixture là ví dụ tổng hợp do nhóm tự soạn; không lấy văn bản từ dataset bên
thứ ba nên không có license bên ngoài áp dụng. Metadata nguồn và giới hạn được
lưu ngay trong `datasets/p4_moderation_fixtures.json`. Bộ dữ liệu chỉ có 10
mẫu, nhãn thủ công và không đại diện lưu lượng thật.

Đã chạy `apps/ai-service/main.py` trên `datasets/p4_moderation_fixtures.json`
(schema_version 1) trước khi tích hợp Qwen/Ollama, tính `pending_review` là dự
đoán spam. Đây là kết quả lịch sử của scoring phiên bản cũ, không phải kết quả
đánh giá mô hình Qwen hiện tại. Chỉ tính các mẫu có `expected_label` là
`normal` hoặc `spam`; hai mẫu `review` được loại khỏi confusion matrix vì chưa
có nhãn nhị phân xác nhận.

| Ngưỡng | Mẫu được tính | FN | FP | Kết quả |
|---:|---:|---:|---:|---|
| `0.60` | 8 | 2 | 0 | `spam-seeding` và `spam-scam` bị bỏ lọt; không có mẫu normal bị đưa vào review. |
| `0.20` | 8 | 2 | 1 | Không giảm FN; `normal-single-link` thành FP. |
| `0.21` đến `0.75` | 8 | 2 | 0 | Cùng kết quả với ngưỡng `0.60`; đổi ngưỡng trong khoảng này không cải thiện phân loại. |
| `0.76` | 8 | 3 | 0 | `spam-multiple-links` cũng bị bỏ lọt. |

**Giới hạn/diễn giải:** các FN/FP trên chỉ mô tả 8 mẫu nhị phân của scoring
cũ ở những ngưỡng đã liệt kê; không đủ để suy ra precision/recall production,
không có khoảng tin cậy, và không đo drift hay khác biệt giữa phòng/ngôn ngữ.
Hai mẫu `review` không được tính. Chưa có FN/FP được đo lại cho Qwen hiện tại,
nên không dùng bảng này để khẳng định chất lượng model hoặc chốt ngưỡng
production.

**Quyết định:** giữ ngưỡng hiện hành `0.60` theo phòng như cấu hình tạm. Không
hạ ngưỡng chỉ dựa trên bộ fixture nhỏ này. Muốn hiệu chỉnh đáng tin cậy cần
tập comment thực tế đã được moderator gán nhãn, quy tắc nhãn rõ ràng, tách
train/calibration và holdout, lưu version model/dataset/threshold, rồi tính
confusion matrix (FN/FP) trên holdout. Không đưa dữ liệu nhạy cảm vào fixture
công khai.

**Hàng chờ:** là comment được lưu trong DB (`comments.status` là
`pending_review`/`hidden`), không phải tác vụ moderation trong async worker.
`CommentController::store` gọi `CommentModerationService::moderate` ngay trong
request; cấu hình queue mặc định `database` và bảng `jobs` có sẵn nhưng luồng
này không dispatch job.

**Điều khiển ngưỡng / release:** vào Tạo phòng hoặc Cài đặt phòng để chỉnh
ngưỡng (`apps/web-php/resources/views/streams/form.blade.php`, input
`#spam_threshold`, loại `number` — không phải slider). Code hiện có trong
workspace; chưa có bằng chứng deployment nên trạng thái release production
chưa xác nhận.

## 6. Dependency gate cuối Ngày 1

| Phụ thuộc | Trạng thái | Bằng chứng / câu hỏi cần chốt |
|---|---|---|
| **P1 — Core/DB** | **READY** cho role/schema nền; **NEED_CONFIRM** cho enum và tên bảng | Neon `dev/test` đã có migrations lõi và các bảng `users`, `streams`, `comments`, `moderation_logs`, `api_clients`; role check constraint đủ bốn role. P1 xác nhận giúp: có giữ `published` (UI label “Đã duyệt”) và không hỗ trợ `rejected` trong scope, hay cần migration/action mới? Có giữ `api_clients` hay đổi thành `external_api_clients`? |
| **P2 — AI/FastAPI** | **NEED_CONFIRM** | Request/response contract và threshold đã có. Cần xác nhận `/health`, model/rule/dataset được dùng ở Ngày 2 và gửi báo cáo FN/FP cùng threshold đề xuất. Những ca biên trong fixture là dữ liệu đánh giá, không phải kết quả đã đo. |
| **P3 — Moderation/Client** | **READY** cho các action hiện hành; **NEED_CONFIRM** nếu cần rejected | Có HTTP client/fallback, queue/filter, audit và external API trong code. Xác nhận retry/idempotency giữ nguyên hành vi; chốt action/enum nếu “từ chối” là yêu cầu bắt buộc; xác nhận API/UI dùng `api_clients`. |
| **P4 — UI/Test** | **READY** cho wireframe và fixture bám core; **BLOCKED** cho filter/action `rejected` | Có thể dựng/test UI với ba status core ngay. Không thể test thực tế trạng thái `rejected` trước khi P1/P3 quyết định schema và route. |

### Câu hỏi trước khi ghép nối Ngày 2

1. **P1:** Giá trị chính thức của status đã duyệt là `published` hay `approved`? Có cần thêm `rejected` không? Tên bảng API client chuẩn là `api_clients` hay `external_api_clients`?
2. **P2:** Ngưỡng nào sẽ được đánh giá, dataset/version nào là nguồn chuẩn, và báo cáo FN/FP được bàn giao ở đâu? Những comment nào phải đưa về review bất kể score?
3. **P3:** Nếu bổ sung từ chối, action/API nào thực hiện, status transition nào hợp lệ, và moderation log lưu reason ra sao? Xác nhận response/retry của external API và polling có dùng enum `published` hiện tại.

## 7. Giả định và giới hạn

- Đối chiếu Neon trong tài liệu này áp dụng cho branch `dev/test`, database `Streaming_db`, schema `public`; không khẳng định trạng thái production và không chạy migration/seed.
- Laravel migrations và `docs/CONTRACT.md` là contract code hiện tại; trạng thái “đã duyệt” được hiểu là status backend `published` cho tới khi P1 xác nhận khác.
- Không tạo migration để đổi enum hoặc rename bảng trong nhiệm vụ P4 Ngày 1.
- Fixture tiếng Việt là dữ liệu tổng hợp do nhóm soạn, không dùng dataset ngoài; metadata này cũng được khai báo trong JSON. Nếu thêm corpus bên ngoài, cần ghi nguồn, phiên bản và license trước khi phát hành.
- Wireframe là spec/mockup tài liệu, không khẳng định màn moderation hiện đã hỗ trợ `rejected` hoặc mọi yêu cầu accessibility đã được UAT.
