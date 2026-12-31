# Skills nhóm — LiveGuard (Livestream & Moderation)

Thư mục này là bộ skill tài liệu chuẩn của repository (`skills/`). Đây là nguồn canonical duy nhất; không nhân bản sang thư mục khác trừ khi nhóm thống nhất đồng bộ một nguồn.

## Quy ước chung

- Tên thư mục dùng `kebab-case` và `name` trong YAML frontmatter trùng tên thư mục.
- Mỗi `SKILL.md` có đầy đủ frontmatter (`name`, `description`, `scope`) và 5 mục chuẩn: **Khi nào dùng**, **Quy tắc bắt buộc**, **Bước thực hiện**, **Tiêu chí nghiệm thu**, **Anti-patterns**.
- Skill chỉ mô tả quy tắc, phạm vi an toàn và quy trình; tuyệt đối không chứa `.env`, connection string, password, raw API key hay secret. Dùng placeholder như `<LAN_IP>`, `<RADMIN_IP>`, `<NEON_TEST_BRANCH>`.
- **Vùng bảo vệ mặc định:** Không tự ý sửa `apps/ai-service/*`, `apps/web-php/public/js/comments.js`, `apps/web-php/public/js/chat-optimistic.js`, `apps/web-php/public/js/chat-engagement.js`, hoặc thay đổi DB schema/migration khi chưa có yêu cầu và phê duyệt rõ ràng.
- Mọi trạng thái `DONE`, `PARTIAL`, `BLOCKED`, `MISSING` phải dựa trên bằng chứng repository hoặc output lệnh thực tế; UAT trình duyệt luôn cần người dùng xác nhận thủ công.

## Cách kích hoạt

Gọi tên skill trong prompt, ví dụ:

```text
Sử dụng skill `youtube-live-ui` để cập nhật giao diện trang kênh, giữ nguyên chat JS và theme tím–hồng.
```

## Danh sách skill

| Skill | Phạm vi (`scope`) | Khi nào nên dùng |
|---|---|---|
| [`youtube-live-ui`](youtube-live-ui/SKILL.md) | P4/P1 | Sửa UI Watch/Player HLS, Live Chat layout, trang Kênh, Hồ sơ/Bảo mật, trang Đăng nhập/Đăng ký 50/50, Dark/Light theme, focus-ring và accessibility |
| [`ai-moderation-contract`](ai-moderation-contract/SKILL.md) | P1/P2/P3 | Làm việc với contract FastAPI (`POST /v1/moderate`), ngưỡng phòng Laravel, fallback `pending_review`, idempotency và moderation logs |
| [`neon-db-safety`](neon-db-safety/SKILL.md) | P1/P3, mọi thành viên | Cấu hình `apps/web-php/.env`, kiểm tra nhánh Neon `dev-test-e2e`, chạy migration/seed an toàn và bảo vệ secret |
| [`radmin-lan-collab`](radmin-lan-collab/SKILL.md) | P1/P2/P4, DevOps | Chạy demo đa máy qua Radmin/LAN với `scripts/start-demo.ps1` (`-WithMedia`, `-CheckOnly`, `-Stop`) và cấu hình firewall/session |
| [`release-gate-audit`](release-gate-audit/SKILL.md) | P1-P4, release reviewer | Rà soát tiến độ release, đối chiếu bằng chứng test/git/UAT mà không ghi đè DB hoặc code nghiệp vụ |
