---
name: release-gate-audit
description: Rà soát tiến độ release, bằng chứng repository và checklist UAT thủ công.
scope: P1-P4, release reviewer
---

# Release Gate Audit

## Khi nào dùng

Dùng khi cần đánh giá trạng thái `DONE / PARTIAL / BLOCKED / MISSING`, chuẩn bị PR/merge lên `main` hoặc đối chiếu báo cáo release và UAT.

## Quy tắc bắt buộc

- Đọc `docs/BAO_CAO_RELEASE_NGAY1_NGAY2.md` và `docs/UAT_DAY2_CHECKLIST.md` trước khi kết luận.
- Chỉ dựa vào code, kết quả test chạy thực tế, commit và `git status`; tuyệt đối không suy đoán hoặc tự bịa kết quả test.
- Tách bạch phần đã xác minh bằng lệnh tự động (`php artisan test`, `git diff --check`) với phần UAT cần người dùng kiểm tra thủ công trên trình duyệt (HLS, accessibility, dark/light theme, đa máy).
- Trong quá trình audit chỉ đọc repository; không chạy lệnh ghi DB, migrate/seed hoặc sửa `.env`.
- Không đưa secret hoặc connection string vào báo cáo.

## Bước thực hiện

1. Kiểm tra trạng thái Git: `git status --short`, `git branch -vv`, `git remote -v`, `git log -n 10 --oneline`.
2. Đối chiếu các hạng mục trong `docs/BAO_CAO_RELEASE_NGAY1_NGAY2.md`, `docs/P1_DAY2_E2E.md`, `docs/UAT_DAY2_CHECKLIST.md`.
3. Chạy kiểm tra chỉ đọc / test phù hợp (`php artisan test`, `git diff --check`) và ghi nhận chính xác số lượng `passed`/`failed`.
4. Phân loại blocker theo mức độ: `P0` (chặn release), `P1` (rủi ro cao), `P2` (minor).
5. Cập nhật tài liệu audit nếu được yêu cầu, giữ nguyên code nghiệp vụ và DB.

## Tiêu chí nghiệm thu

- Báo cáo nêu rõ hạng mục, trạng thái, bằng chứng file/commit/test và phần còn thiếu.
- Không đánh dấu `DONE` khi chỉ có code mà chưa có bằng chứng kiểm thử tương ứng.
- Phần kiểm thử trình duyệt (HLS, focus-ring, slideshow, multi-device) được tách thành checklist UAT thủ công.

## Anti-patterns

- Nhầm test mock với live FastAPI/Neon E2E.
- Ghi “đã test trình duyệt” khi chưa có xác nhận từ người dùng.
- Tự ý chạy migrate/seed hoặc sửa code ứng dụng trong lúc audit.
