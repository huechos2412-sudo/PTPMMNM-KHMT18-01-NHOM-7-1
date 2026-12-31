---
name: ai-moderation-contract
description: Giữ contract FastAPI và quy tắc áp ngưỡng/fallback của Laravel.
scope: P1/P2/P3
---

# AI Moderation Contract

## Khi nào dùng

Dùng khi sửa hoặc kiểm tra FastAPI (`apps/ai-service/*`), Laravel moderation (`CommentController`, `CommentModerationService`, `CommentPreFilterService`, `ModerateComment`), idempotency hoặc fixture FN/FP.

## Quy tắc bắt buộc

- FastAPI `POST /v1/moderate` trả `spam_score`, `targeted_abuse_score`, `label` (`normal`, `spam`, `review`), `reason`; **không tự quyết `status`**.
- Laravel áp ngưỡng theo từng phòng để chọn `published` hoặc `pending_review`, và chỉ auto-block khi `targeted_abuse_score >= 0.80`. Không tự động chuyển thành `hidden` chỉ từ AI chưa chốt.
- Khi AI timeout, lỗi kết nối hoặc trả dữ liệu không hợp lệ, Laravel fallback về `pending_review` với `moderation_source=fallback_pending`.
- Trạng thái bình luận hỗ trợ: `published`, `pending_review`, `hidden` (không thêm `rejected`).
- Tham chiếu contract chuẩn tại `docs/CONTRACT.md`; không log raw API key trong `api_clients` hay moderation logs.
- Không tự ý sửa `apps/ai-service/*`, `apps/web-php/public/js/comments.js`, `chat-optimistic.js`, `chat-engagement.js` trong các task UI/hồ sơ thông thường.

## Bước thực hiện

1. Đọc `docs/CONTRACT.md`, `apps/ai-service/main.py`, `apps/ai-service/tests/` và các service moderation của Laravel.
2. Đối chiếu schema request/response: giữ nguyên `spam_score`, `targeted_abuse_score`, `label`, `reason`.
3. Kiểm tra logic ngưỡng phòng, fallback `pending_review`, `Idempotency-Key` (retry trả bản ghi cũ; trùng key khác body trả HTTP `409`) và ghi `moderation_logs`.
4. Chạy test tương ứng:
   - Python tests trong `apps/ai-service/` (khi có thay đổi AI);
   - `php artisan test` trong `apps/web-php/`.

## Tiêu chí nghiệm thu

- Response FastAPI giữ đúng contract, không trả legacy `status`.
- AI timeout/offline luôn fallback an toàn sang `pending_review`.
- Retry cùng `Idempotency-Key` không tạo bản ghi trùng và không trả HTTP 500 khi race.
- Không lộ raw API key trong response hoặc log.

## Anti-patterns

- Để FastAPI tự quyết định `status` hoặc tự chuyển bình luận thành `hidden`.
- Gọi test mock (`Http::fake`) hoặc fixture là live E2E.
- Bỏ qua test timeout/fallback và duplicate/race `Idempotency-Key`.
- Chỉnh sửa `apps/ai-service/*` ngoài phạm vi task được yêu cầu.
