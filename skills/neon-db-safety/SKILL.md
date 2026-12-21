---
name: neon-db-safety
description: Cấu hình database local an toàn trên nhánh Neon dev-test-e2e.
scope: P1/P3, mọi thành viên cần chạy database local
---

# Neon DB safety

## Khi nào dùng

Dùng khi cấu hình Laravel `.env`, kiểm tra migrate/seed hoặc xác nhận nhánh DB.

## Quy tắc bắt buộc

- Chỉ thao tác test trên nhánh Neon `dev-test-e2e` (tài liệu có thể gọi
  `dev/test`; phải xác nhận đúng nhánh trước khi chạy).
- `.env` local, `.env.local`, credential và log secret không được commit.
- `DB_SSLMODE=require`. Không gửi/paste connection string, password hoặc raw API key
  vào chat/README/commit/log.
- Không seed tài khoản mẫu lên production; seed chỉ môi trường local/dev/test
  được guard rõ ràng.
- Không chạy migrate/seed nếu chưa xác nhận tên nhánh và môi trường.

## Bước thực hiện

1. Dùng [`.env.example`](../../apps/web-php/.env.example) làm template; điền
   placeholder local và không sao chép secret thật vào skill/docs.
2. Cấu hình mục PostgreSQL và
   `DB_SSLMODE=require`; xác nhận branch qua Neon console hoặc công cụ được phép,
   không in URL/credential ra terminal/chat nếu không cần.
3. Kiểm tra git: `.env` và file secret phải được ignore.
4. Với Laravel: xem `apps/web-php/.env`, chạy `php artisan config:clear` sau thay đổi.
5. Chỉ migrate/seed sau xác nhận rõ local/dev/test.

## Tiêu chí nghiệm thu

- Không có secret tracked hoặc xuất hiện trong diff/log.
- Tài liệu chỉ dùng placeholder.
- Cấu hình ghi rõ branch `dev-test-e2e`/tương đương đã thống nhất và SSL require.
- Không có seed demo production.

## Anti-patterns

- Paste full Neon connection string hoặc password.
- Dùng SQLite riêng lẻ rồi kết luận multi-device đã đồng bộ.
- Chạy seed production “để nhanh”.
- Commit `.env`, `.env.local`, `.neon` hoặc credential.

