# Sơ đồ kiến trúc và phân công nhóm

## 1. Kiến trúc và stack đã thống nhất

- **Backend Web:** PHP Laravel, render giao diện bằng Blade; Alpine.js/fetch JSON cho tương tác nhẹ.
- **Dịch vụ AI:** Python FastAPI chạy local, `POST /v1/moderate`; kết hợp mô hình phân loại spam với rule phát hiện nội dung lặp/link và ngưỡng `spam_threshold` theo từng phòng livestream.
- **Cơ sở dữ liệu:** Cloud PostgreSQL miễn phí (Neon hoặc Supabase), kết nối qua SSL.
- **Cập nhật bình luận:** JSON polling theo cursor `after_id` mỗi 3–5 giây. Bình luận `pending_review` chỉ hiển thị cho người gửi.
- **API tích hợp ngoài:** `POST /api/v1/external/comments`, xác thực qua header `X-API-Key` và `Idempotency-Key`.

### Sơ đồ thành phần

```mermaid
flowchart LR
    Viewer["Người xem / Streamer / Moderator / Admin"]:::thang
    External["Nền tảng ngoài"]:::kien
    Core["Laravel Core<br/>Auth / RBAC / Stream<br/>Blade + polling after_id"]:::hoang
    Moderation["Laravel Moderation<br/>Queue / Audit / Stats / External API"]:::kien
    AI["FastAPI local<br/>POST /v1/moderate"]:::hung
    DB[("Cloud PostgreSQL<br/>SSL")]:::hoang
    Delivery["Dataset / Tests / README / Release"]:::thang

    Viewer <-->|"Trang livestream,<br/>bình luận, polling 3–5 giây"| Core
    Core -->|"Gửi nội dung cần kiểm duyệt"| Moderation
    External -->|"POST /api/v1/external/comments<br/>X-API-Key + Idempotency-Key"| Moderation
    Moderation -->|"comment + threshold<br/>timeout ngắn"| AI
    AI -->|"spam_score + targeted_abuse_score<br/>+ label + reason"| Moderation
    Core <-->|"users, streams, comments"| DB
    Moderation <-->|"comments, moderation_logs,<br/>api_clients"| DB
    Delivery -. "kiểm thử và nghiệm thu" .-> Core
    Delivery -. "kiểm thử và nghiệm thu" .-> AI
    Delivery -. "kiểm thử và nghiệm thu" .-> Moderation

    classDef hoang fill:#dbeafe,stroke:#2563eb,color:#172554,stroke-width:2px
    classDef hung fill:#ffedd5,stroke:#ea580c,color:#7c2d12,stroke-width:2px
    classDef kien fill:#dcfce7,stroke:#16a34a,color:#14532d,stroke-width:2px
    classDef thang fill:#f3e8ff,stroke:#9333ea,color:#581c87,stroke-width:2px
```

Laravel là điểm tiếp nhận cho giao diện và API ngoài, đồng thời lưu trạng thái bình luận vào PostgreSQL. FastAPI chỉ trả điểm/nhãn/lý do; Laravel áp ngưỡng của từng phòng để chọn `published` hoặc `pending_review`. Khi dịch vụ AI không sẵn sàng hoặc phản hồi không hợp lệ, bình luận phải được giữ ở `pending_review`; không đưa nội dung chưa có quyết định vào feed công khai.

## 2. Sơ đồ luồng công việc và bàn giao

Màu nền xác định người phụ trách; các nhãn **D1/D2/D3** đặt ngay trong từng nút thể hiện thời điểm thực hiện. Các luồng chạy song song theo từng thành viên, còn mũi tên nét đứt biểu diễn hợp đồng hoặc đầu ra cần bàn giao giữa các luồng.

```mermaid
flowchart LR
    subgraph Hoang["Nguyễn Việt Hoàng · Core Platform"]
        H1["D1 · Chốt schema, JSON contract, header API;<br/>dựng migrations/seeders, Auth/RBAC, stream,<br/>bình luận an toàn và polling; đẩy khung repo"]:::hoang
        H2["D2 · Ghép PHP–Python–Cloud DB;<br/>kiểm tra quyền chủ phòng/admin,<br/>ngưỡng và tương thích trạng thái/polling"]:::hoang
        H3["D3 · Chạy UAT phần Core:<br/>Auth/RBAC, XSS, pending riêng người gửi,<br/>Cloud DB và vận hành demo"]:::hoang
        H1 --> H2 --> H3
    end

    subgraph Hung["Cao Minh Hưng · AI"]
        A1["D1 · Dựng FastAPI /v1/moderate,<br/>mô hình local, rule lặp/link,<br/>/health và giả lập lỗi"]:::hung
        A2["D2 · Tích hợp threshold phòng;<br/>đánh giá ngưỡng, FN/FP,<br/>xử lý lỗi/timeout"]:::hung
        A3["D3 · Chạy ca E2E của AI;<br/>bàn giao kết quả đánh giá<br/>và trình bày service"]:::hung
        A1 --> A2 --> A3
    end

    subgraph Kien["Nguyễn Trung Kiên · Moderation / API ngoài"]
        K1["D1 · Bám contract và schema;<br/>chuẩn bị tích hợp PHP, DB,<br/>X-API-Key và idempotency"]:::kien
        K2["D2 · Client HTTP timeout/fallback;<br/>hàng chờ DB, audit duyệt/ẩn/khôi phục,<br/>thống kê admin, external-client;<br/>ghi bug thật và commit fix"]:::kien
        K3["D3 · Kiểm thử E2E API ngoài,<br/>moderation_logs, thống kê;<br/>trình bày luồng tích hợp"]:::kien
        K1 --> K2 --> K3
    end

    subgraph Thang["Mạc Đức Thắng · UI/UX / Test / Release"]
        T1["D1 · Dựng UI responsive/accessibility;<br/>chuẩn bị nguồn dataset và giấy phép,<br/>khung test PHP–Python"]:::thang
        T2["D2 · Thanh chỉnh threshold;<br/>thông báo trạng thái/lỗi/rỗng;<br/>bổ sung test tự động, ghi bug<br/>và commit sửa lỗi"]:::thang
        T3["D3 · UAT giao diện và test;<br/>chốt README/nguồn/giấy phép,<br/>tạo Git tag và Release"]:::thang
        T1 --> T2 --> T3
    end

    H1 -. "contract/schema/API ổn định" .-> A1
    H1 -. "contract/schema/API ổn định" .-> K1
    H1 -. "khung Core để tích hợp UI/test" .-> T1
    A2 -. "endpoint và kết quả FN/FP" .-> K2
    H2 -. "Core/threshold sẵn sàng" .-> T2
    K2 -. "API, logs và DB sẵn sàng" .-> H3
    K2 -. "luồng tích hợp để nghiệm thu" .-> T3
    A2 -. "service để nghiệm thu" .-> T3

    classDef hoang fill:#dbeafe,stroke:#2563eb,color:#172554,stroke-width:2px
    classDef hung fill:#ffedd5,stroke:#ea580c,color:#7c2d12,stroke-width:2px
    classDef kien fill:#dcfce7,stroke:#16a34a,color:#14532d,stroke-width:2px
    classDef thang fill:#f3e8ff,stroke:#9333ea,color:#581c87,stroke-width:2px
```

### Chú giải màu

| Màu | Thành viên | Phạm vi |
|---|---|---|
| <span style="color:#2563eb">Xanh dương</span> | Nguyễn Việt Hoàng | Core Platform, Auth, RBAC, Stream, PostgreSQL, contract |
| <span style="color:#ea580c">Cam</span> | Cao Minh Hưng | FastAPI, mô hình/rule, ngưỡng và đánh giá FN/FP |
| <span style="color:#16a34a">Xanh lá</span> | Nguyễn Trung Kiên | Moderation, audit, thống kê và API ngoài |
| <span style="color:#9333ea">Tím</span> | Mạc Đức Thắng | UI/UX, dataset, test, README và Release |

Các nhãn D1/D2/D3 chỉ đánh dấu thứ tự công việc trong sơ đồ, không phải các mục nội dung tách theo ngày. Các thành viên làm song song trong phạm vi riêng; hợp đồng chung và các mũi tên bàn giao giúp ghép nối mà không chờ nhau hoàn thành toàn bộ.

## 3. Điểm kiểm tra chéo trước khi khóa code

- **Bảo mật và hiển thị:** Không để lộ API key thô trong repository hoặc frontend; mọi bình luận phải được escape khi render để chống XSS.
- **Nhất quán trạng thái:** Bình luận `pending_review` chỉ hiện cho người gửi tại phòng livestream, không xuất hiện trong feed chung.
- **Ổn định Cloud DB miễn phí:** Kiểm tra giới hạn kết nối và thời gian sleep trước giờ nghiệm thu/triển khai để tránh lỗi khi chạy chuỗi test liên tiếp.

## 4. Hợp đồng tích hợp và nguyên tắc bàn giao

- Laravel và FastAPI dùng chung request/response đã chốt trong `docs/CONTRACT.md`; không tự ý đổi tên trường hoặc enum khi chưa cập nhật hợp đồng.
- Mỗi bình luận gửi lại khi retry phải dùng lại `Idempotency-Key`; API ngoài không được lưu hoặc ghi log API key thô.
- Giao diện công khai chỉ hiển thị `published`. `pending_review` được giữ riêng cho người gửi; `hidden` không xuất hiện trên feed.
- Mỗi PR cần nêu phạm vi, cách kiểm thử và các quyết định ảnh hưởng đến thành viên khác. Thay đổi liên quan nhiều luồng cần review chéo trước khi merge.
