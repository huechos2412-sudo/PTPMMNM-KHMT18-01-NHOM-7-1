# P4 — UI, dataset và dependency gate cuối Ngày 1

## 1. Phạm vi và nguồn đối chiếu

Tài liệu này chuẩn bị phần UI/kiểm thử của P4, không tích hợp hoặc gọi FastAPI thật. Đối chiếu được thực hiện với:

- Laravel migrations, routes, policies, views và `docs/CONTRACT.md` trong repo.
- Schema đối chiếu trên Neon nhánh `dev-test-e2e`, database `Streaming_db`, schema `public`. Không dùng tài liệu này làm xác nhận trạng thái production. Smoke E2E sau này chỉ tạo dữ liệu thử có định danh riêng trên nhánh dev/test; không seed.
- Fixture mẫu tại [`../datasets/p4_moderation_fixtures.json`](../datasets/p4_moderation_fixtures.json).

### Migration và bảng đang có trên Neon

Catalog nhánh `dev-test-e2e` ghi nhận bảy Laravel migrations: `create_users_table`, `create_cache_table`, `create_jobs_table`, `create_streams_table`, `create_comments_table`, `create_moderation_logs_table`, `create_api_clients_table` (đều batch 1).

Các bảng lõi `users`, `streams`, `comments`, `moderation_logs`, `api_clients` cùng bảng `migrations`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs` hiện có trong `public`. Không thấy bảng `external_api_clients`.

## 2. Bảng đối chiếu Contract / Schema

| Hạng mục | Laravel / Neon hiện có | Tên hoặc yêu cầu đầu vào | Đánh giá P4 |
|---|---|---|---|
| Vai trò | `users.role`: `viewer`, `streamer`, `moderator`, `admin`; default `viewer`; có check constraint. | Bốn role như yêu cầu. | **READY** — dùng đúng tên hiện hành. |
| Phòng | `streams.owner_id`, `title`, `description`, `stream_source_url`, `is_live`, `spam_threshold NUMERIC(3,2)` default `0.60`, giới hạn 0–1. | `owner_id`, URL video, trạng thái live và ngưỡng theo phòng. | **READY** — có slider `type="range"` trên trang phòng, được policy giới hạn cho chủ phòng/admin; commit UI `d60882a`. |
| Bình luận | `comments.stream_id`, nullable `user_id`, nullable `external_author_name`, `body`, `status VARCHAR(20)`, nullable `spam_score NUMERIC(4,3)`, `moderation_source`, unique `idempotency_key`, timestamps; có index `(stream_id,status,created_at)`. | `published`, `pending_review`, `hidden`. | **READY** — giữ nguyên ba giá trị hiện hành; không dùng `approved` hoặc `rejected`. |
| Tên trạng thái UI | Feed/controller/API dùng `published`; giao diện hiển thị nhãn “Đã duyệt”. | “Đã duyệt” là nhãn, không phải giá trị lưu. | **READY** — test backend assertion dùng `published`. |
| Từ chối | Không có trạng thái `rejected`; action hiện hành là `approve`, `hide`, `restore`. | Bộ trạng thái đã chốt không gồm `rejected`. | **OUT OF SCOPE** — không thêm status/action/migration `rejected`. |
| Client API ngoài | Bảng chuẩn `api_clients(id,name,key_hash,is_active,created_at)`; `key_hash` unique. | `api_clients`. | **READY** — giữ nguyên tên bảng; không có bảng `external_api_clients`. |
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

`author_id` có thể `null` với comment ngoài. Contract yêu cầu response có `spam_score`, `targeted_abuse_score` (0–1), `label` (`normal`, `spam`, `review`) và `reason` nullable. Laravel tự so sánh `spam_score` với `streams.spam_threshold` để lưu `published` hoặc `pending_review`; `targeted_abuse_score >= 0.80` tự động chặn viewer khỏi kênh khi AI xác định công kích streamer. AI không quyết định status và không thể tự đặt `hidden`. FastAPI không trả field `status`.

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

**Điều khiển ngưỡng / release:** slider nằm trên trang xem phòng trong
`apps/web-php/resources/views/streams/show.blade.php` (`#spam_threshold`,
`type="range"`), được thêm trong commit `d60882a`. Feature test kiểm tra chủ
phòng nhìn thấy slider và lưu được ngưỡng mới. Đây không phải xác nhận
deployment production.

## 6. Dependency gate cuối Ngày 1

| Phụ thuộc | Trạng thái | Bằng chứng / câu hỏi cần chốt |
|---|---|---|
| **P1 — Core/DB** | **READY** cho schema/role/threshold | Neon `dev-test-e2e` có migrations lõi và các bảng `users`, `streams`, `comments`, `moderation_logs`, `api_clients`; role check constraint đủ bốn role. Không yêu cầu đổi enum hoặc tên bảng. |
| **P2 — AI/FastAPI** | **PARTIAL** | Contract score/label/reason đã thống nhất; rule nhanh và timeout giới hạn inference. Cần báo cáo FN/FP trên tập đánh giá đủ lớn và xác nhận model latency trên môi trường triển khai. |
| **P3 — Moderation/Client** | **READY** ở mức code/test | Có HTTP client/fallback, queue/filter, audit và external API; test retry, race idempotency và key không lộ. Smoke E2E Neon xác nhận retry, timeout fallback và hai request song song hội tụ về một comment/ một log. |
| **P4 — UI/Test** | **PARTIAL** | Slider ngưỡng đã có và feature test xác nhận policy/lưu giá trị. Còn cần UAT trình duyệt cho HLS/native playback, keyboard/accessibility drawer và lý do lấy từ `moderation_logs`. |

### Còn cần nghiệm thu

1. **P2:** Ghi lại model/version, latency và FN/FP trên tập holdout có nhãn; không dùng bộ fixture 10 mẫu để khẳng định chất lượng production.
2. **P1/P3:** Smoke E2E trên `dev-test-e2e` đã xác nhận comment, score/status, moderation log, retry cùng key, HTTP 409 khi đổi nội dung, fallback khi model timeout và hai request song song; không seed.
3. **P4:** UAT trên trình duyệt mục tiêu: HLS/native playback, keyboard/focus drawer và hiển thị lý do từ `moderation_logs` (không phụ thuộc `moderation_reason: null`).

## 7. Giả định và giới hạn

- Đối chiếu Neon trong tài liệu này áp dụng cho branch `dev-test-e2e`, database `Streaming_db`, schema `public`; không khẳng định trạng thái production. Smoke E2E ghi lại một số comment thử có key riêng trên dev/test; không chạy migration/seed.
- Laravel migrations và `docs/CONTRACT.md` là contract hiện tại; status “đã duyệt” là `published`.
- Không tạo migration để đổi enum hoặc rename bảng trong nhiệm vụ P4 Ngày 1.
- Fixture tiếng Việt là dữ liệu tổng hợp do nhóm soạn, không dùng dataset ngoài; metadata này cũng được khai báo trong JSON. Nếu thêm corpus bên ngoài, cần ghi nguồn, phiên bản và license trước khi phát hành.
- Wireframe là spec/mockup tài liệu; `rejected` nằm ngoài bộ status đã chốt, và yêu cầu accessibility vẫn cần UAT.
