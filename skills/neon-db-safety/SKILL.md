---
name: neon-db-safety
description: Cấu hình database local an toàn trên nhánh Neon dev-test-e2e.
scope: P1/P3, mọi thành viên cần chạy database local
---

# Neon DB Safety

## Khi nào dùng

Dùng khi cấu hình `apps/web-php/.env`, kiểm tra `migrate:status` / `migrate` / `db:seed`, hoặc xác nhận nhánh database trước khi thao tác dữ liệu.

## Quy tắc bắt buộc

- Chỉ thao tác test trên nhánh Neon `dev-test-e2e` (kiểm tra `.neon` và `apps/web-php/.env` trước khi chạy).
- `.env`, `.env.local`, `.neon`, connection string, password và raw API key không được commit hoặc in ra log/chat.
- Bắt buộc `DB_CONNECTION=pgsql` và `DB_SSLMODE=require` khi dùng Neon.
- Không chạy `db:seed` trên production (`DatabaseSeeder` từ chối khi `APP_ENV=production` trừ khi có `ALLOW_DEMO_SEEDING=true`).
- Không tạo/chạy migration thay đổi schema nếu chưa được người dùng xác nhận tên nhánh và phạm vi thay đổi.

## Bước thực hiện

1. Dùng `apps/web-php/.env.example` làm template; điền thông tin kết nối cục bộ vào `apps/web-php/.env`.
2. Xác nhận nhánh `.neon` là `dev-test-e2e` và `DB_SSLMODE=require`.
3. Chạy `php artisan config:clear` và `php artisan migrate:status` trong `apps/web-php/` trước khi migrate.
4. Chỉ chạy `php artisan migrate` hoặc `php artisan db:seed` sau khi đã xác nhận đúng DB dev/test.
5. Kiểm tra `git status` để chắc chắn không có file `.env` hoặc secret nào bị tracked.

## Tiêu chí nghiệm thu

- Không có secret hoặc connection string xuất hiện trong Git diff, log hoặc tài liệu.
- `.neon` và `.env` trỏ đúng nhánh `dev-test-e2e` với `DB_SSLMODE=require`.
- Migration và test chạy đúng trên môi trường dev/test đã xác nhận.

## Anti-patterns

- Paste full Neon connection string hoặc password vào chat/commit/README.
- Dùng SQLite riêng lẻ rồi kết luận tính năng đa máy đã đồng bộ.
- Chạy migration/seed khi chưa kiểm tra nhánh DB đích.
- Commit `.env`, `.env.local`, `.neon` hoặc credential.
