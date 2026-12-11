# CodeSync — Nền tảng Quản lý & Cộng tác Mã nguồn Thời gian thực

Đồ án thực hành cuối kỳ môn **Phát triển ứng dụng Web (IS207.R12)** — Khoa Hệ thống Thông tin, Trường Đại học Công nghệ Thông tin (ĐHQG-HCM), kết hợp thuật toán phân tán **Sequence CRDT (LSEQ)** từ môn **Hệ tính toán phân bố (NT533.R12)**.

- **Sinh viên thực hiện:** Nguyễn Đức Duy (24520386) & Đinh Nguyễn Tường Duy (24520366)
- **Giảng viên hướng dẫn:** ThS. Vũ Minh Sang

---

## 1. Kiến trúc hệ thống

1. **Web Platform (PHP 8 MVC + MySQL 3NF):**
   - Quản lý đăng nhập theo **Stateful Session + HttpOnly/SameSite Cookie** kèm bảo vệ CSRF, kiểm tra an toàn đường dẫn chuyển hướng, và trang **Hồ sơ cá nhân & Đổi mật khẩu**.
   - CSDL 7 bảng chuẩn **3NF** (`roles`, `users`, `languages`, `rooms`, `room_members`, `snapshots`, `invitations`).
   - Đầy đủ 7 nhóm tính năng IS207: Hiển thị có phân trang, CRUD theo phân quyền (Guest / User / Admin), Tìm kiếm AJAX (jQuery cho Explore, Dashboard, Admin Users/Rooms, Autocomplete email), Thống kê (Chart.js), In ấn (`@media print`), Gửi email (Mailer SMTP STARTTLS thuần PHP socket & Mail Outbox), Triển khai Server.
2. **Real-time Collaboration Layer (Browser LSEQ CRDT + Node.js WebSocket Relay):**
   - Lõi thuật toán LSEQ CRDT (`public/assets/js/crdt_lseq.js`) chạy trực tiếp trên trình duyệt, cấp phát tọa độ bất biến và xử lý Tombstone không xung đột.
   - Editor (`public/assets/js/editor_app.js`) hỗ trợ vá CodeMirror tăng dần (bảo toàn Undo/Redo & vùng chọn), **con trỏ từ xa theo màu sắc thành viên**, tự động làm mới **Stateless JWT (HS256)** qua `/api/rooms/{code}/ws-token`, tải xuống tệp mã nguồn, xóa & so sánh Diff từng dòng giữa các Snapshot.
   - WebSocket Relay (`realtime-relay/server.js`) xác thực JWT HS256, kiểm tra schema gói tin CRDT, lưu trạng thái phòng tạm ra đĩa (`storage/relay_state/`) chống mất dữ liệu khi khởi động lại, và thu hồi RAM phòng nhàn rỗi.

---

## 2. Hướng dẫn cài đặt & chạy cục bộ (XAMPP / WampServer / Laragon)

**Yêu cầu:** PHP 8+, MySQL 8+ (hoặc MariaDB trong XAMPP/WAMP/Laragon), và Node.js LTS.

### Bước 1: Bật MySQL và nạp CSDL mẫu
1. Khởi động **XAMPP / WampServer / Laragon** đảm bảo dịch vụ **MySQL** đang chạy ở cổng `3306` (user mặc định `root`, password rỗng — có thể chỉnh tại `config/config.php` hoặc biến môi trường).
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
Mở PowerShell tại thư mục gốc của repo (`CodeSync-IS207_Web-Application-Development`) và chạy:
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

## 3. Kiểm thử tự động (Automated Tests)

- **Kiểm thử CRDT LSEQ & WebSocket Relay (Node.js):**
```powershell
cd realtime-relay
npm test
```
- **Kiểm thử Smoke Test lõi PHP (Helpers, Pagination, JWT):**
```powershell
php tests/php_smoke_test.php
```

---

## 4. Cấu hình gửi Email thật qua Gmail SMTP (Tùy chọn)

Mặc định `MAIL_MODE` là `'log'` — toàn bộ email mời cộng tác và khôi phục mật khẩu được lưu dưới dạng HTML vào `storage/mail_logs/` để xem trực tiếp trong **Admin → Nhật ký Email**.
Để gửi email thật qua Gmail:
1. Tạo **App Password** trong tài khoản Google.
2. Cập nhật `config/config.php` hoặc biến môi trường (tham khảo `.env.example`):
   - `MAIL_MODE = 'smtp'`
   - `SMTP_USER = 'your_email@gmail.com'`
   - `SMTP_PASS = 'your_16_char_app_password'`

---

## 5. Triển khai Production (Docker Compose hoặc VPS Linux)

### Cách A: Chạy nhanh bằng Docker Compose
```bash
cp .env.example .env
docker compose up -d --build
```
- Web App: `http://localhost:8000`
- WebSocket Relay: `ws://localhost:8765/ws`

### Cách B: VPS Linux (Ubuntu + Nginx + PHP-FPM + PM2)
1. Đưa thư mục dự án lên `/var/www/codesync`, import `database/schema.sql` và thiết lập biến môi trường từ `.env.example`.
2. Cấu hình Nginx dựa theo mẫu `deploy/nginx.conf.example` (Web Root `/var/www/codesync/public`, proxy `/ws` tới `127.0.0.1:8765/ws`, bật HTTPS với Certbot).
3. Khởi chạy WebSocket Relay bằng PM2 với `deploy/ecosystem.config.cjs`:
   ```bash
   cd realtime-relay && npm ci --omit=dev
   pm2 start ../deploy/ecosystem.config.cjs
   ```

---

## 6. Tổng hợp các tính năng & nâng cấp đã hoàn thiện

- **Bảo mật & Phân quyền:**
  - Kiểm tra quyền truy cập thống nhất trên `ApiController::listSnapshots()`, `getSnapshot()` và `issueWsToken()` (chặn rò rỉ metadata Snapshot của phòng `private`).
  - Khóa chỉnh sửa, lưu và xóa Snapshot đối với phòng ở trạng thái `archived` (ép quyền thực tế về `viewer` cả phía PHP và JWT WebSocket).
  - Siết chặt `acceptInvitation()`: chặn token đã sử dụng/hết hạn, tự đánh dấu `expired` và đối chiếu đúng email người được mời.
  - Bổ sung `isSafeRelativeRedirect()` chống Open Redirect (`//domain-khac`) khi đăng nhập, bảo vệ CSRF cho toàn bộ form/API và tự động làm mới JWT HS256 qua `GET /api/rooms/{code}/ws-token` khi kết nối đóng với mã `4001`.
- **Chức năng Web & Quản trị:**
  - Trang **Hồ sơ cá nhân & Đổi mật khẩu** (`/profile`, `/profile/update`, `/profile/password`).
  - Thu hồi lời mời cộng tác đang chờ (`POST /rooms/{code}/invitations/{id}/delete`) trong Cài đặt phòng.
  - Sửa cấu hình ngôn ngữ lập trình trong Admin (`AdminController::updateLanguage()` + modal `#editLanguageModal`).
  - Tìm kiếm/lọc **AJAX** không tải lại trang cho Admin Users (`/api/admin/users`) và Admin Rooms (`/api/admin/rooms`), kèm phân trang (`paginate()`, `renderPagination()`) cho Explore, Admin Users, Admin Rooms và Mail Logs.
- **Editor & Tầng Real-time CRDT / WebSocket Relay:**
  - Vá CodeMirror tăng dần (`cm.replaceRange(..., '+remote')`) khi nhận thao tác từ xa, giữ nguyên lịch sử Undo/Redo và vùng chọn cục bộ.
  - Hiển thị **con trỏ & vùng chọn từ xa** theo màu sắc riêng của từng thành viên (`cursor`, `cursor_leave`, `presence`).
  - Nút **Tải xuống mã nguồn** theo phần mở rộng ngôn ngữ, nút **Xóa Snapshot**, và modal **So sánh Diff từng dòng** (LCS) giữa Snapshot với Editor hoặc Snapshot khác.
  - WebSocket Relay (`realtime-relay/server.js`) lưu trạng thái phòng tạm ra đĩa (`storage/relay_state/`) theo kiểu atomic debounce để khôi phục khi khởi động lại, dọn RAM phòng nhàn rỗi (`ROOM_IDLE_TTL_MS`), và kiểm tra schema gói tin CRDT (`isValidCrdtPacket`).
- **Kiểm thử & Triển khai:**
  - Unit & integration test Node.js (`npm test` trong `realtime-relay/`: `test_crdt.js` + `test_relay.js`).
  - PHP core smoke test (`tests/php_smoke_test.php`).
  - Bộ cấu hình triển khai mẫu: `.env.example`, `docker-compose.yml`, `deploy/Dockerfile.php`, `deploy/Dockerfile.relay`, `deploy/nginx.conf.example`, `deploy/ecosystem.config.cjs`.
