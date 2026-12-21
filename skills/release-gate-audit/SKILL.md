---
name: release-gate-audit
description: Rà soát tiến độ release Ngày 1/2, bằng chứng repository và UAT thủ công.
scope: P1-P4, release reviewer
---

# Release gate audit

## Khi nào dùng

Dùng khi cần đánh giá `DONE / PARTIAL / BLOCKED / MISSING`, chuẩn bị PR/release
hoặc đối chiếu báo cáo release.

## Quy tắc bắt buộc

- Đọc `docs/BAO_CAO_RELEASE_NGAY1_NGAY2.md` trước.
- Đối chiếu code, test, commit và git status; không suy đoán test đã chạy.
- Tách rõ phần đã xác nhận bằng lệnh với UAT cần người dùng bấm trình duyệt.
- Chỉ đọc repository; không chạy lệnh ghi DB, migrate/seed hoặc thay `.env`.
- Không tự kết luận fork/PR đã gộp nếu chưa có bằng chứng git/remote.

## Bước thực hiện

1. Kiểm tra branch/remote và trạng thái làm bẩn:
   `git status --short`, `git branch -vv`, `git remote -v`, `git log`.
2. Đối chiếu hạng mục Ngày 1/2 với file:
   `docs/BAO_CAO_RELEASE_NGAY1_NGAY2.md`,
   `docs/P1_DAY2_E2E.md`, `docs/UAT_DAY2_CHECKLIST.md`.
3. Lấy bằng chứng file/test/commit tương ứng; ghi rõ kết quả hoặc phần chưa
   xác minh.
4. Phân mức blocker: P0 chặn release, P1 rủi ro cao, P2 minor.
5. Cập nhật báo cáo mà không thay đổi nghiệp vụ, migration hay data.

## Tiêu chí nghiệm thu

- Có bảng P1-P4, Ngày 1/2, hạng mục, trạng thái, bằng chứng, việc còn thiếu.
- Trạng thái không “DONE” chỉ vì code tồn tại; cần test/bằng chứng phù hợp.
- UAT browser, HLS, accessibility và multi-device được tách thành checklist thủ công.
- Secrets/connection string không xuất hiện trong báo cáo.

## Anti-patterns

- Nhầm mock/fake với live FastAPI/Neon.
- Ghi “đã test browser” khi chưa có người xác nhận.
- Gộp issue ngoài `main` nhưng chưa có commit/PR merge xác thực.
- Chạy seed/migrate hoặc ghi DB trong quá trình audit.

