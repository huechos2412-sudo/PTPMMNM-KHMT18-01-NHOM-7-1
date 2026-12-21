# Skills nhóm — Spam Comment Moderation System

Thư mục này là bộ skill tài liệu chuẩn của repository. Đây là nơi canonical:
`skills/`; không nhân bản bộ skill sang `.github/skills/` vì repo hiện không có
chứng cứ một công cụ của nhóm yêu cầu thêm đường dẫn đó. Nếu quy định công cụ
sau này yêu cầu `.github/skills/`, chỉ chọn một đường dẫn chính và đồng bộ,
không duy trì hai bản riêng.

## Quy ước

- Tên thư mục dùng kebab-case và tên skill trong frontmatter trùng tên thư mục.
- Mỗi `SKILL.md` ngắn gọn, có frontmatter `name`, `description`, `scope`.
- Skill chỉ mô tả quy tắc và quy trình; không chứa `.env`, connection string,
  password, raw API key, token hoặc secret. Dùng placeholder như
  `<LAN_IP>`, `<NEON_TEST_BRANCH>` và trích dẫn file template thay vì giá trị thật.
- Khi kích hoạt, nêu rõ P1-P4, branch/fork đang làm và yêu cầu đọc thêm file
  nào. Không giả định đã chạy DB hoặc browser test nếu chỉ có bằng chứng code.
- `DONE`, `PARTIAL`, `BLOCKED`, `MISSING` phải có bằng chứng repository hoặc log
  đã che secret. UAT trình duyệt luôn là phần người dùng xác nhận thủ công.

## Cách kích hoạt

Gọi tên skill trong prompt, ví dụ:

```text
Sử dụng skill `ai-moderation-contract` để rà soát contract và test thay đổi.
```

Hoặc dùng prompt theo vai trò P1-P4 kèm mục tiêu cụ thể. Skill không tự
thay thế quyền người dùng hoặc quyền truy cập; AI không được ghi dữ liệu DB,
seed production, commit `.env`/secret hoặc sửa nghiệp vụ ngoài yêu cầu.

## Danh sách skill

| Skill | Vai trò chính |
|---|---|
| `release-gate-audit` | Rà soát tiến độ, release gate và bằng chứng test/UAT |
| `neon-db-safety` | Cấu hình Neon test local và bảo vệ secret/data |
| `radmin-lan-collab` | Chạy Laravel/FastAPI qua Radmin/LAN và test đa máy |
| `ai-moderation-contract` | Giữ contract AI-Laravel, fallback và idempotency |
| `youtube-live-ui` | Xây UI Watch/Live Chat, media, drawer và livestream mock |

