---
name: ai-moderation-contract
description: Giữ contract FastAPI và quy tắc áp ngưỡng/fallback của Laravel.
scope: P1/P2/P3
---

# AI moderation contract

## Khi nào dùng

Dùng khi sửa FastAPI, Laravel moderation, idempotency, polling hoặc fixture/FN/FP.

## Quy tắc bắt buộc

- FastAPI `POST /v1/moderate` trả `spam_score`, `targeted_abuse_score`,
  `label`, `reason`; không tự quyết `status`.
- Laravel áp ngưỡng theo từng phòng để chọn `published` hoặc `pending_review`.
  Không tự động `hidden` theo AI chưa chốt.
- Timeout/lỗi AI (bao gồm 504) fallback `pending_review`.
- Trạng thái hỗ trợ: `published`, `pending_review`, `hidden`; không thêm bật
  `rejected`. Giữ `api_clients` và không thêm `moderation_reason` riêng.
- Request/response và headers tham chiếu `docs/CONTRACT.md`.

## Bước thực hiện

1. Đọc `docs/CONTRACT.md`, `apps/ai-service/main.py`,
   `apps/ai-service/tests/` và moderation controllers của Laravel.
2. Đối chiếu model/contract trước khi sửa:
   `spam_score`, `targeted_abuse_score`, `label`, `reason` không được đổi
   thành legacy `status`.
   Chỉ dùng `targeted_abuse_score` có độ tin cậy cao để auto-block; không
   auto-block chỉ dựa vào keyword/rule hoặc `spam_score`.
3. Kiểm tra ngưỡng room trong Laravel, không để AI quyết trạng thái.
4. Kiểm tra timeout/fallback và ghi log moderation; không log raw API key.
5. Test:
   - FastAPI/Python tests;
   - `php artisan test` trong `apps/web-php`;
   - live integration chỉ khi thực sự chạy FastAPI thật;
   - idempotency duplicate/race;
   - FN/FP fixture được ghi rõ giới hạn.

## Tiêu chí nghiệm thu

- Contract response không có legacy `status` trong luồng mới.
- AI lỗi/timeout tạo/bảo lưu comment `pending_review`.
- Cùng `idempotency_key` không tạo bản ghi trùng; race không trả 500.
- Raw API key không xuất hiện response/log.
- Fixture test không bị trình bày như benchmark production.

## Anti-patterns

- FastAPI trả `status` và Laravel tin status thay vì áp threshold.
- `Http::fake` hoặc fixture được gọi là live E2E.
- Chỉ test success; bỏ race, timeout 504 và invalid response.
- Tự động `hidden` vì điểm AI chưa được nhóm chốt.
- In payload/header chứa raw API key.

