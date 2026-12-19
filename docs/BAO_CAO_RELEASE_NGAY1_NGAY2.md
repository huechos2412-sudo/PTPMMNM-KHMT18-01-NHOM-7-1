# Báo cáo nghiệm thu sau xử lý — Ngày 1 và Ngày 2

## 1. Kết luận tổng quan

**CÓ ĐIỀU KIỆN.** P1/P3 đã chạy luồng Laravel–FastAPI–Neon trên nhánh `dev-test-e2e`, gồm lưu comment/log, retry, request đồng thời và fallback. Năm lần timeout fallback đầu-cuối ghi được `pending_review`/`fallback_pending`, mỗi comment có một log; latency 4.849–5.345 giây. Warm inference nhanh, nhưng các request đầu quan sát được 4.510–6.411 giây. Trên fixture tổng hợp 10 mẫu, model có 1 false positive trong 3 mẫu bình thường; đây không phải benchmark production. P4 vẫn cần UAT thực tế trên trình duyệt.

Không chạy migration hay seeder trên Neon trong lần kiểm tra này. Các smoke-test tạo một số comment có idempotency key riêng; API client tạm đã được vô hiệu hóa. Không ghi secret hoặc connection string vào báo cáo.

## 2. Tiến độ P1–P4

| Thành viên | Ngày | Hạng mục | Trạng thái | Bằng chứng | Việc còn thiếu |
|---|---|---|---|---|---|
| **P1** | 1 | PostgreSQL/SSL, migrations, auth/RBAC, streams/comments | **DONE** | Nhánh Neon `dev-test-e2e`; `DB_SSLMODE=require`; `php artisan migrate:status` xác nhận 7 migrations `Ran`; stream test đã tồn tại. Test seeder production guard và RBAC đều pass. | Không dùng tài khoản demo ngoài local/dev/test. |
| **P1** | 2 | AI client, threshold, fallback, idempotency, audit | **DONE** cho luồng tích hợp đã đo | Live Laravel→FastAPI pass; Neon lưu score/status/log; retry và key conflict đúng; 5/5 timeout fallback lưu `pending_review`/`fallback_pending` và đúng 1 log/comment. | Chất lượng/ngưỡng model cần kết quả P2; latency toàn phần chưa có SLO nhóm phê duyệt. |
| **P2** | 1 | FastAPI, validation và response contract | **DONE** | `main.py` trả `spam_score`, `label`, `reason`, không trả status; 11 Python tests pass. | — |
| **P2** | 2 | Inference, latency và FN/FP | **PARTIAL** | Repro run 20 lần: p50 0.295 giây, p95 0.369 giây, p99 0.454 giây. 10 fixture tiếng Việt trả 200; ở threshold 0.60: FP=1/3, FN=0/5; hai ca `review` không tính binary FP/FN. | Mẫu nhỏ, tổng hợp, không có tiếng Anh/holdout. Một URL hợp lệ bị chấm 0.95; rà policy một-link và xác nhận trên tập đại diện. Request đầu 4.510–6.411 giây chưa được đo cold-start có kiểm soát. |
| **P3** | 1 | `api_clients`, xác thực, audit, idempotency | **DONE** | Key chỉ đối chiếu bằng SHA-256; bảng `api_clients`; E2E API ngoài pass. | — |
| **P3** | 2 | Retry đồng thời, không lộ raw key/log | **DONE** cho các ca đã kiểm tra | Hai Laravel worker gửi song song cùng key trả một `201` và một `200 duplicate=true`; DB có 1 comment và 1 log. Test unique-key collision cho cả web/API pass; test raw key không xuất hiện trong response/log pass; smoke-test không tìm thấy raw key trong Laravel log. | Chạy thêm concurrency/load test dưới tải production-like trước release. |
| **P4** | 1 | UI khung, schema/dataset | **DONE** | Fixture và gate bám bộ trạng thái `published`, `pending_review`, `hidden` và bảng `api_clients`. | — |
| **P4** | 2 | Threshold slider, giao diện Watch/Chat và accessibility | **PARTIAL** | Local `main` fast-forward tới `d60882a`. Drawer có `inert`, tên ARIA, vòng Tab/Escape, restore focus; API/UI có fallback lý do cho log thiếu reason. Feature tests pass. | Chưa UAT trình duyệt. HLS hiện dùng `<source>` native trực tiếp; chưa có `hls.js`, Chromium playback cần kiểm tra/khắc phục. |

## 3. Kết quả kiểm thử và E2E

| Kiểm tra | Kết quả | Ghi chú |
|---|---|---|
| Python: `python -m unittest discover -s tests -v` trong `apps/ai-service` | **PASS — 11 tests** | Bao gồm bounded timeout, rule fast path dưới 1 giây và contract không có `status`. |
| Laravel: `php artisan test` trong `apps/web-php` | **PASS — 36 passed, 1 skipped, 192 assertions** | Live integration test tiếp tục opt-in; đã kiểm tra riêng qua service thật. |
| Laravel ↔ FastAPI live integration | **PASS — 1 test, 4 assertions** | FastAPI thật trên máy local; test dùng ca nhiều link qua rule fast path, không gọi Ollama. Hoàn tất khoảng 0.2 giây. |
| Neon migrations | **PASS — 7 `Ran`** | Đọc trạng thái trước khi ghi E2E; không migrate/seed. |
| Neon E2E — AI/rule | **PASS** | Comment lưu `spam_score=0.75`, `status=pending_review`, `moderation_source=ai`; có đúng 1 `ai_moderate` log. |
| Neon E2E — retry/reuse key | **PASS** | Retry cùng nội dung trả `duplicate=true`; cùng key với body khác trả HTTP `409`; không nhân đôi comment/log. |
| Neon E2E — concurrent requests | **PASS** | Hai Laravel worker đồng thời; 1 response `201`, 1 response `200` duplicate; một comment và một log. |
| Neon E2E — timeout giả lập, Laravel `AI_SERVICE_TIMEOUT=3` | **PASS về fallback — 5/5** | Gọi route external thật qua Laravel; FastAPI mô phỏng timeout sau 4 giây. Tổng request lần lượt 5.345, 4.866, 5.156, 4.861, 4.849 giây (p50 4.866; p95 nearest-rank 5.345; n=5). Cả 5 comment trong Neon đều là `pending_review`/`fallback_pending` với đúng 1 log; API client tạm đã disable. |
| FastAPI live inference, model `qwen2.5:3b` | **PASS — 20/20 HTTP 200** | Repro script: p50 0.295s, p95 0.369s, p99 0.454s; sau sample đầu, warm p50 0.294s, p95/p99 0.369s. Các quan sát request đầu ở lượt trước là 4.510s và 6.411s; cold-start chưa được cô lập nên không dùng làm phân vị. |
| FastAPI fixture FN/FP | **PARTIAL — 10 mẫu** | 10/10 mẫu tiếng Việt/non-ASCII, 0 tiếng Anh; 3 normal, 5 spam, 2 review. Threshold 0.60: FP=1/3 (một URL hợp lệ), FN=0/5; hai ca review bị loại khỏi binary metric. Synthetic fixture nhỏ, không phải benchmark production. |
| Raw API key | **PASS** | Không tìm thấy key ngẫu nhiên trong response hoặc log; client dùng cho smoke-test đã được disable. |
| `git diff --check` | **PASS** | Không có whitespace error; Git có cảnh báo chuyển LF sang CRLF cho `.gitignore` trên Windows. |

`AI_SERVICE_TIMEOUT=3` giới hạn lời gọi HTTP từ Laravel tới FastAPI; không phải cam kết toàn bộ request web hoàn tất trong 3 giây. Neon metadata xác nhận endpoint `dev-test-e2e` active ở 0.25 CU và pooling đang tắt. Năm mẫu fallback có p95 5.345 giây; đây là số đo dev/test, không phải SLO production. Nhóm chưa chốt SLO toàn request. Mục tiêu tạm để thảo luận: outbound AI ≤3 giây và p95 fallback đầu-cuối ≤6 giây; năm mẫu hiện dưới mục tiêu thứ hai nhưng chưa đủ cỡ mẫu nghiệm thu. Điểm chờ lớn nhất là budget gần 3 giây dành cho AI trước khi ghi DB; phần thời gian còn lại là ghi comment/log và overhead ứng dụng, chưa được phân rã bằng tracing.

### Đánh giá tái lập và giới hạn

Chạy từ thư mục gốc khi FastAPI đang hoạt động:

```powershell
python apps/ai-service/scripts/evaluate_service.py --mode latency --runs 20 --timeout 10
python apps/ai-service/scripts/evaluate_service.py --mode fixtures --threshold 0.60 --timeout 10
```

Script không in nội dung bình luận. Lần latency gồm request đầu, vốn có thể lạnh; phân vị warm tách riêng bỏ sample thành công đầu tiên. Lượt fixture dùng cả 10 nhãn tổng hợp; `review` không tính vào FP/FN nhị phân. Bộ dữ liệu không có tiếng Anh, không đại diện lưu lượng thật; một fixture normal có URL nên FP không thể dùng riêng lẻ để kết luận chất lượng production.

## 4. Tóm tắt thay đổi trong đợt xử lý

### Git / hạ tầng

- Fast-forward `main` tới `origin/main` commit `d60882a` (slider threshold).
- Bổ sung `.gitignore` cho `__pycache__/` và `*.py[cod]`; cache Python sinh tự động đã được dọn.
- Không commit `.env`; không chạy migration hoặc seeder; không dùng production.

### AI / test

- `apps/ai-service/main.py`: timeout inference mặc định 2 giây; ghi duration/outcome không kèm nội dung comment; rule fast path chỉ cho điểm từ `0.75` trở lên.
- `apps/ai-service/tests/test_main.py`: kiểm tra timeout, fast path và giới hạn thời gian.
- `apps/ai-service/scripts/evaluate_service.py`: đo latency FastAPI và chạy lại fixture FP/FN, không in text bình luận.
- `apps/web-php/tests/Feature/FastApiIntegrationTest.php`: live test opt-in theo timeout cấu hình và xác nhận phản hồi dưới 3 giây cho rule path.
- `apps/web-php/tests/Feature/CorePlatformTest.php`: kiểm tra API key không bị lộ và slider threshold theo policy.
- `apps/web-php/tests/Feature/IdempotencyRaceTest.php`: kiểm tra recovery khi gặp unique-key collision ở cả web và API ngoài.
- `apps/web-php/app/Http/Controllers/ModerationHistoryController.php`, `apps/web-php/public/js/comments.js`, `apps/web-php/resources/views/layouts/app.blade.php`, `apps/web-php/resources/views/streams/show.blade.php`: drawer inert/focus và fallback lý do từ moderation log.
- `docs/UAT_DAY2_CHECKLIST.md`: checklist có ô PASS/FAIL/N/A và bằng chứng cho playback, accessibility, moderation reason; chưa đánh dấu PASS thay người UAT.

### Tài liệu

- Đồng bộ `README.md`, `apps/ai-service/README.md` với contract score/label/reason và timeout/fallback.
- Cập nhật `docs/so_do_kien_truc_va_phan_cong.md`, `docs/P4_DAY1_UI_TEST_GATE.md`, `docs/P1_DAY2_E2E.md`.

## 5. Rủi ro và việc còn lại trước release

### P0 / Blocker để tuyên bố AI scoring hoàn tất

- Warm latency tốt trên bộ thử nhỏ, nhưng request đầu có thể vượt timeout và dẫn tới fallback đúng thiết kế. FP=1/3 trên ba bình luận normal (URL hợp lệ bị đưa lên 0.95); P2 cần rà lại policy một-link và đánh giá trên tập tiếng Việt/Anh có holdout trước khi chốt threshold production.

### P1 / High

- Fallback đầu-cuối đo 4.849–5.345 giây trên 5 lần; chưa có p95 đủ tin cậy. Thêm tracing/timing phân đoạn AI, Laravel persistence và Neon trước khi chốt SLO.
- Các thay đổi đang ở worktree, chưa commit. Branch `main` đã đồng bộ với `origin/main` tại `d60882a`; `.env` vẫn không được track.
- Comment smoke-test được giữ lại trên `dev-test-e2e` để làm bằng chứng; các API client tạm đã disable. Không dùng các hàng thử này trong báo cáo chất lượng model.

### P2 / Minor

- UAT thủ công trên trình duyệt mục tiêu vẫn cần làm theo `docs/UAT_DAY2_CHECKLIST.md`. Chromium HLS là rủi ro cụ thể do chưa tích hợp `hls.js`.
- Chưa có đo tải/concurrency production-like cho Neon free/pooling; không đổi cấu hình pooler nếu chưa kiểm tra giới hạn kết nối.

## 6. Checklist nghiệm thu cuối

- [x] Local `main` fast-forward tới `origin/main` / `d60882a`; cache Python được ignore.
- [x] Schema Neon dev/test được kiểm tra; 7 migrations `Ran`; không chạy seed/migrate.
- [x] Contract AI là `spam_score` + `label` + `reason`; Laravel giữ quyền quyết định status.
- [x] FastAPI timeout giới hạn; rule path live pass; lỗi/timeout model fallback `pending_review`.
- [x] Neon E2E: comment, score/status, moderation log, retry, reuse key `409`, fallback và request song song.
- [x] Xác nhận không lộ raw API key trong response/log; disable API client smoke-test.
- [x] Python tests, PHPUnit và `git diff --check` pass.
- [x] Đo latency live warm (20 mẫu) và FN/FP trên fixture (10 mẫu) bằng model thật; đã ghi rõ kích thước/giới hạn và không gọi là benchmark production.
- [ ] P2 hiệu chỉnh FP một-link; chạy holdout đủ lớn, có tiếng Việt/Anh và đo cold-start được kiểm soát.
- [ ] P1/P3 chốt SLO tổng request; đo nhiều lượt Neon kể cả compute wake-up và cấu hình pooling dự kiến.
- [ ] P4 hoàn tất UAT trình duyệt theo checklist cho MP4/HLS, keyboard/accessibility drawer và lý do từ `moderation_logs`.
- [ ] Review/commit các thay đổi hiện còn unstaged/untracked trước khi mở PR/release.

**Kết luận:** Nền tảng P1/P3 và fallback an toàn đã được xác nhận bằng request thật trên Neon `dev-test-e2e`; warm inference đáp ứng nhanh nhưng model còn rủi ro first-request timeout và FP trên mẫu nhỏ. Chưa chốt Ngày 2 cho release do thiếu holdout/SLO được phê duyệt và UAT trình duyệt chưa chạy.
