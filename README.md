# CodeSync — Nền tảng Quản lý & Cộng tác Mã nguồn Thời gian thực

Đồ án thực hành cuối kỳ môn **Phát triển ứng dụng Web (IS207.R12)** — Khoa Hệ thống Thông tin, Trường Đại học Công nghệ Thông tin (ĐHQG-HCM), kết hợp thuật toán phân tán **Sequence CRDT (LSEQ)** từ môn **Hệ tính toán phân bố (NT533.R12)**.

- **Sinh viên thực hiện:** Nguyễn Đức Duy (24520386) & Đinh Nguyễn Tường Duy (24520366)
- **Giảng viên hướng dẫn:** ThS. Vũ Minh Sang

---

## 1. Kiến trúc hệ thống

1. **Web Platform (PHP 8 MVC + MySQL 3NF):**
   - Quản lý đăng nhập theo **Stateful Session + HttpOnly/SameSite Cookie**.
   - CSDL 7 bảng chuẩn **3NF** (`roles`, `users`, `languages`, `rooms`, `room_members`, `snapshots`, `invitations`).
   - Đầy đủ 7 nhóm tính năng IS207: Hiển thị, CRUD theo phân quyền (Guest / User / Admin), Tìm kiếm AJAX (jQuery), Thống kê (Chart.js), In ấn (`@media print`), Gửi email (PHPMailer/SMTP & Mail Outbox), Triển khai Server.
2. **Real-time Collaboration Layer (Browser LSEQ CRDT + Node.js WebSocket Relay):**
   - Lõi thuật toán LSEQ CRDT (`public/assets/js/crdt_lseq.js`) chạy trực tiếp trên trình duyệt, cấp phát tọa độ bất biến và xử lý Tombstone không xung đột.
   - PHP MVC cấp **Stateless JWT (HS256)** ngắn hạn để WebSocket Relay (`realtime-relay/server.js`) xác thực quyền phòng (`owner`, `editor`, `viewer`) mà không cần truy vấn MySQL cho từng phím gõ.

---

## 2. Hướng dẫn cài đặt & chạy cục bộ (XAMPP / WampServer / Laragon)

**Yêu cầu:** PHP 8+, MySQL 8+ (hoặc MariaDB trong XAMPP/WAMP/Laragon), và Node.js LTS.

### Bước 1: Bật MySQL và nạp CSDL mẫu
1. Khởi động **XAMPP / WampServer / Laragon** đảm bảo dịch vụ **MySQL** đang chạy ở cổng `3306` (user mặc định `root`, password rỗng — có thể chỉnh tại `config/config.php`).
2. Chạy lệnh nạp tự động 7 bảng và dữ liệu mẫu (chọn lệnh tương ứng với máy bạn):
```powershell
# Nếu PHP đã có trong PATH hoặc đang dùng Laragon:
php database/setup_db.php

# Nếu dùng XAMPP mặc định:
C:\xampp\php\php.exe database/setup_db.php

# Nếu dùng WampServer:
C:\wamp64\bin\php\php8.3.28\php.exe database/setup_db.php
```
*(Hoặc mở phpMyAdmin và import trực tiếp file `database/schema.sql`).*

### Bước 2: Khởi động hệ thống (Tự động dò PHP & cài Node packages)
Mở PowerShell tại thư mục `Final_Project` và chạy:
```powershell
powershell -ExecutionPolicy Bypass -File start_dev.ps1
```
Script `start_dev.ps1` sẽ tự động dò `php.exe` (PATH / XAMPP / WAMP / Laragon), tự chạy `npm install` trong `realtime-relay/` nếu chưa có `node_modules`, rồi bật cả 2 server:
- **Web App:** `http://127.0.0.1:8000`
- **WebSocket Relay Health:** `http://127.0.0.1:8765/health`

### Tài khoản Demo (Mật khẩu chung: `123456`)
- **Admin:** `admin@codesync.uit.edu.vn`
- **User 1:** `duynd@codesync.uit.edu.vn`
- **User 2:** `duydnt@codesync.uit.edu.vn`
- **User 3:** `sinhvien@codesync.uit.edu.vn`

---

## 3. Cấu hình gửi Email thật qua Gmail SMTP (Tùy chọn)

Mặc định `MAIL_MODE` là `'log'` — toàn bộ email mời cộng tác và khôi phục mật khẩu được lưu dưới dạng HTML vào `storage/mail_logs/` để xem trực tiếp trong **Admin → Nhật ký Email**.
Để gửi email thật qua Gmail:
1. Tạo **App Password** trong tài khoản Google.
2. Cập nhật `config/config.php`:
   - `MAIL_MODE = 'smtp'`
   - `SMTP_USER = 'your_email@gmail.com'`
   - `SMTP_PASS = 'your_16_char_app_password'`

---

## 4. Hướng dẫn Deploy lên VPS Linux (Ubuntu + Nginx/Apache + PM2)

1. Đưa thư mục dự án lên `/var/www/codesync`.
2. Trỏ Web Root (Nginx/Apache) vào `/var/www/codesync/public`.
3. Import `database/schema.sql` vào MySQL Server và cập nhật `DB_*`, `JWT_SECRET`, `RELAY_WS_URL` (dạng `wss://domain.com/ws`) trong `config/config.php`.
4. Khởi chạy WebSocket Relay bằng PM2:
   ```bash
   cd realtime-relay && npm install --production && pm2 start server.js --name codesync-relay
   ```
5. Cấu hình Reverse Proxy Nginx `/ws` trỏ tới `http://127.0.0.1:8765/ws` kèm `Upgrade` & `Connection: upgrade` headers và bật HTTPS (Certbot).
