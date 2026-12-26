# Changelog

## Chưa phát hành

- README: hướng dẫn truy vấn lại các đơn còn `pending` khi IPN không tới.
- Hoàn tiền MoMo: hướng dẫn truy vấn bằng `refundId` khi lỗi mạng hoặc gặp lỗi 41.
- Đã kiểm chứng trên sandbox ngày 26/12/2026: IPN do VNPay tự gửi (thành công và bị hủy), thanh toán MoMo thành công. MoMo không gửi IPN cho hai đơn đã thử.

## 0.1.0 - 2026-12-24

Bản đầu tiên.

- VNPay 2.1.0: tạo link, xác minh kết quả, xử lý IPN, truy vấn, hoàn tiền.
- MoMo AIO v2: tạo link, xác minh kết quả, xử lý IPN, truy vấn, hoàn tiền.
- Lệnh `vnpay:diagnose` giải thích vì sao chữ ký VNPay bị sai.

Chưa kiểm chứng với cổng thật: IPN do VNPay và MoMo tự gửi, hoàn tiền thành công, thanh toán MoMo thành công, truy vấn VNPay.
