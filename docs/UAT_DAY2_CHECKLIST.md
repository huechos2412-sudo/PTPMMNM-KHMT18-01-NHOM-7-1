# Biên bản UAT Ngày 2 — Playback và nhật ký kiểm duyệt

Checklist này dành cho người chạy UAT trên trình duyệt thật. Các mục bên dưới
chưa được đánh dấu PASS thay cho người kiểm thử. Không ghi password, connection
string, API key hoặc nội dung nhạy cảm vào phần bằng chứng.

## Thông tin lần chạy

- Ngày/giờ:
- Người kiểm thử:
- Môi trường: local/dev-test
- Trình duyệt và phiên bản:
- Vai trò tài khoản:
- URL/ID phòng thử nghiệm (không chứa secret):
- Thư mục lưu ảnh/video/log đã che dữ liệu nhạy cảm:

## 1. MP4 và HLS/native playback

| Kết quả | Thao tác | Kỳ vọng | Bằng chứng/ghi chú |
|---|---|---|---|
| [ ] PASS [ ] FAIL [ ] N/A | Mở phòng dùng MP4 mẫu trên Chrome/Edge; phát, tạm dừng, tua và kiểm tra âm thanh. | Video phát ổn định, điều khiển dùng được, không có lỗi console/network liên quan tới media. | |
| [ ] PASS [ ] FAIL [ ] N/A | Mở nguồn HLS `.m3u8` trên Safari/iOS Safari (nếu nằm trong phạm vi); phát, tua và kiểm tra âm thanh. | Native HLS phát được, trạng thái loading/error dễ nhận biết. | |
| [ ] PASS [ ] FAIL [ ] N/A | Mở cùng nguồn HLS trên Chrome/Edge và Firefox. | Ghi nhận kết quả từng trình duyệt; không đánh dấu PASS nếu stream không phát. | |

**Lưu ý đã xác minh bằng code:** `apps/web-php/resources/js/app.js` đã tích hợp
`hls.js/light` (qua Vite) cho trình duyệt không có native HLS và hỗ trợ native HLS
trên Safari/iOS. Vẫn cần UAT thực tế trên từng trình duyệt trước khi đánh PASS.

### 1b. Livestream thật: OBS Studio → MediaMTX (RTMP 1935) → HLS (8888)

| Kết quả | Thao tác | Kỳ vọng | Bằng chứng/ghi chú |
|---|---|---|---|
| [ ] PASS [ ] FAIL [ ] N/A | Mở phòng dùng URL `.m3u8` khi chưa bật MediaMTX hoặc OBS chưa phát. | Hiển thị `poster` chờ 16:9 và trạng thái chờ tự kết nối lại; không lỗi JS chưa bắt; gửi chat và polling vẫn chạy bình thường. | |
| [ ] PASS [ ] FAIL [ ] N/A | Chạy `.\scripts\start-demo.ps1 -WithMedia` và `-CheckOnly`. | Các cổng `8000`, `8001`, `8010–8013`, `1935`, `8888` đều listening; không xung đột proxy/PHP/FastAPI. | |
| [ ] PASS [ ] FAIL [ ] N/A | Phát luồng từ OBS tới `stream-<id>` và kiểm tra `http://26.237.45.72:8888/stream-<id>/index.m3u8`. | Playlist trả HTTP 200 và có CORS header cho `http://26.237.45.72:8000`. | |
| [ ] PASS [ ] FAIL [ ] N/A | Xem đồng thời trên 2 máy qua Radmin cùng mở `http://26.237.45.72:8000/streams/<id>`. | Video + tiếng mượt, chat đa máy đồng bộ tức thì, không HTTP 419. | |
| [ ] PASS [ ] FAIL [ ] N/A | Dừng OBS giữa chừng rồi bật lại. | Player chuyển về trạng thái chờ không lỗi trang, sau đó tự kết nối lại khi OBS phát lại. | |

## 2. Drawer nhật ký — bàn phím và accessibility

| Kết quả | Thao tác | Kỳ vọng | Bằng chứng/ghi chú |
|---|---|---|---|
| [ ] PASS [ ] FAIL [ ] N/A | Đăng nhập moderator/admin, mở drawer bằng bàn phím từ nút “Xem log” hoặc “Chi tiết”. | Focus vào nút đóng; hộp thoại có tên accessible “Chi tiết kiểm duyệt”; focus không nằm ngoài drawer. | |
| [ ] PASS [ ] FAIL [ ] N/A | Nhấn Tab/Shift+Tab qua các điều khiển trong drawer. | Focus tuần hoàn trong drawer; header/nav/nội dung nền không nhận focus khi drawer mở. | |
| [ ] PASS [ ] FAIL [ ] N/A | Nhấn Escape, sau đó dùng Tab tiếp tục điều hướng. | Drawer đóng; focus trở lại nút mở; drawer đóng không còn trong tab order hoặc accessibility tree. | |
| [ ] PASS [ ] FAIL [ ] N/A | Đóng drawer bằng nút đóng và backdrop. | Hai cách đóng đều hoạt động; focus được trả về nút gọi nếu nút còn tồn tại. | |
| [ ] PASS [ ] FAIL [ ] N/A | Lặp lại với viewport hẹp và zoom 200%. | Drawer không che mất nút đóng/nội dung; không có focus bị kẹt. | |

Code hiện đã đặt drawer ngoài vùng nội dung chính khi mở, đặt `inert` cho nền,
đặt tên qua `aria-labelledby`, hỗ trợ Escape, vòng Tab và khôi phục focus. Đây là
đối chiếu code; chỉ đánh PASS sau khi hoàn tất thao tác trên trình duyệt.

## 3. Lý do kiểm duyệt và moderation_logs

| Kết quả | Thao tác | Kỳ vọng | Bằng chứng/ghi chú |
|---|---|---|---|
| [ ] PASS [ ] FAIL [ ] N/A | Mở lịch sử một bình luận có `new_reason` hoặc `old_reason`. | Lý do được hiển thị từ bản ghi `moderation_logs`, đúng với hành động và thứ tự thời gian. | |
| [ ] PASS [ ] FAIL [ ] N/A | Mở lịch sử có log nhưng cả hai trường reason đều null. | Hiển thị rõ “Không có lý do được ghi trong nhật ký này.”; không bịa lý do. | |
| [ ] PASS [ ] FAIL [ ] N/A | Mở lịch sử bình luận chưa có log. | Hiển thị thông báo chưa có nhật ký; không diễn giải `moderation_reason: null` thành lý do. | |
| [ ] PASS [ ] FAIL [ ] N/A | Thử URL history bằng viewer/streamer không có quyền. | Bị từ chối theo Policy; không lộ log hoặc lý do. | |

## 4. Tổng kết

- Kết luận: [ ] PASS [ ] FAIL [ ] CẦN SỬA
- Lỗi được ghi nhận / mã issue:
- Trình duyệt, bước tái hiện và bằng chứng đã che dữ liệu nhạy cảm:
- Người nghiệm thu:
