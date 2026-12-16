# Hướng Dẫn Vận Hành Telegram Bot ERP 2 Chiều (BED An Nha)

Tài liệu triển khai và vận hành **Native 2-Way Telegram Bot** kết nối trực tiếp hệ thống MCP ERP trên VPS `45.119.213.183` (`/var/www/bed-app-annha/be`).

---

## 1. Tạo Bot & Cấu Hình Trên BotFather

1. Mở Telegram, tìm `@BotFather` và chạy lệnh:
   - `/newbot` -> đặt tên hiển thị (VD: `BED An Nha ERP Bot`) và username kết thúc bằng `bot` (VD: `bed_annha_erp_bot`).
   - Lưu lại **Bot Token** (`TELEGRAM_BOT_TOKEN`) và **Username** (`TELEGRAM_BOT_USERNAME`, không gồm ký tự `@`).
2. **Tắt chế độ Privacy** để bot đọc được tin nhắn tag/reply trong Group:
   - Gửi `/setprivacy` tới `@BotFather` -> chọn bot vừa tạo -> chọn **Disable**.
   - **Lưu ý quan trọng**: Nếu đã thêm bot vào nhóm từ trước, bắt buộc **xóa bot khỏi nhóm và thêm lại** sau khi đổi Privacy thì Telegram mới áp dụng.
3. *(Tùy chọn)* Cài menu lệnh nhanh bằng `/setcommands` trên `@BotFather`:
   ```text
   help - Hướng dẫn sử dụng trợ lý ERP
   link - Liên kết tài khoản ERP bằng mã
   clear - Xóa lịch sử hội thoại hiện tại
   chatid - Xem Chat ID và Topic ID
   ```

---

## 2. Cấu Hình `.env` Trên VPS (`45.119.213.183`)

SSH vào VPS và mở file `/var/www/bed-app-annha/be/.env`:

```bash
ssh root@45.119.213.183
cd /var/www/bed-app-annha/be
nano .env
```

Kiểm tra và bổ sung các biến môi trường sau:

```env
# Hàng đợi dùng database (VPS không cài Redis)
QUEUE_CONNECTION=database

# Cấu hình Telegram Bot 2 chiều (vận hành độc lập với MCP_ENABLED)
TELEGRAM_BOT_ENABLED=true
TELEGRAM_BOT_TOKEN=123456789:AAxxxxxxxxxxxxxxxxxxxxxxxxxxxx
TELEGRAM_BOT_USERNAME=bed_annha_erp_bot
# Chuỗi bí mật ngẫu nhiên (32-64 ký tự chữ/số, không khoảng trắng)
TELEGRAM_WEBHOOK_SECRET=thay_bang_chuoi_bi_mat_ngau_nhien_32_ky_tu
# Danh sách Chat ID được phép (phân tách bằng dấu phẩy). Để trống tạm thời khi lấy /chatid.
TELEGRAM_ALLOWED_CHAT_IDS=
TELEGRAM_ALLOW_WRITE=false
TELEGRAM_ALLOW_APPROVE=false
TELEGRAM_HISTORY_LIMIT=16
TELEGRAM_MAX_TOOL_ROUNDS=6
TELEGRAM_PENDING_ACTION_TTL_MINUTES=10
TELEGRAM_QUEUE_NAME=default

# Anthropic Claude API
ANTHROPIC_API_KEY=sk-ant-api03-xxxxxxxxxxxxxxxxxxxxxxxx
ANTHROPIC_MODEL=claude-sonnet-4-5
ANTHROPIC_VERSION=2023-06-01
ANTHROPIC_MAX_TOKENS=2048
```

> **Khuyến nghị an toàn**:
> - Giai đoạn đầu nên giữ `TELEGRAM_ALLOW_WRITE=false` và `TELEGRAM_ALLOW_APPROVE=false` để chỉ cho phép tra cứu dữ liệu (Read-Only).
> - Khi bật ghi/phê duyệt (`TELEGRAM_ALLOW_WRITE=true` / `TELEGRAM_ALLOW_APPROVE=true`), mọi thao tác ghi/duyệt đều chạy thử (`dry_run=true`) và yêu cầu **chính người tạo yêu cầu** bấm nút **✅ Xác nhận** trên Telegram (vẫn kiểm tra đầy đủ phân quyền RBAC theo từng dự án của tài khoản ERP đã liên kết).

---

## 3. Chạy Migration, Đăng Ký Webhook & Liên Kết Tài Khoản

```bash
cd /var/www/bed-app-annha/be

# 1. Chạy migration tạo bảng telegram_links, telegram_messages, telegram_pending_actions
php artisan migrate --force

# 2. Xóa cache cấu hình cũ
php artisan config:clear
php artisan route:clear

# 3. Đăng ký Telegram Webhook (mặc định dùng APP_URL/api/telegram/webhook)
php artisan telegram:set-webhook

# Hoặc chỉ định URL thủ công nếu cần:
# php artisan telegram:set-webhook --url=https://crm.annha.vn/api/telegram/webhook

# 4. Kiểm tra trạng thái Webhook
php artisan telegram:set-webhook --info
```

### Lấy `chat_id` và khóa nhóm được phép (`TELEGRAM_ALLOWED_CHAT_IDS`)

1. Tạm để trống `TELEGRAM_ALLOWED_CHAT_IDS=` trong `.env` và chạy `php artisan config:clear`.
2. Nhắn `/chatid` trong nhóm hoặc chat riêng -> bot sẽ trả về `Chat ID` (VD: `-1001234567890`).
3. Điền các Chat ID hợp lệ vào `TELEGRAM_ALLOWED_CHAT_IDS=-1001234567890,987654321` trong `.env` rồi chạy lại `php artisan config:clear` và restart queue worker.

### Liên kết tài khoản ERP cho nhân sự

- **Cách 1 — Cấp mã 1 lần (hiệu lực 15 phút, khuyến nghị)**:
  ```bash
  php artisan telegram:link-user admin@annha.vn --code
  ```
  Gửi lệnh `/link <MÃ>` cho nhân sự để họ nhắn trực tiếp cho bot.

- **Cách 2 — Liên kết trực tiếp bằng Telegram User ID**:
  ```bash
  php artisan telegram:link-user admin@annha.vn --telegram-id=987654321
  ```

---

## 4. Cài Đặt Queue Worker Bằng `systemd` (Khuyến Nghị Trên VPS Không Có Redis/Supervisor)

Webhook trả HTTP `200 OK` ngay lập tức và đẩy việc gọi Claude + MCP vào `ProcessTelegramUpdateJob`. Do đó **bắt buộc** phải có queue worker chạy nền liên tục.

Tạo file `/etc/systemd/system/bed-app-annha-queue.service`:

```bash
sudo nano /etc/systemd/system/bed-app-annha-queue.service
```

Dán nội dung sau (kiểm tra lại `User=www-data` và đường dẫn `/usr/bin/php` cho khớp VPS):

```ini
[Unit]
Description=BED An Nha Laravel Queue Worker (Telegram Bot & ERP Jobs)
After=network.target mysql.service

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=/var/www/bed-app-annha/be
ExecStart=/usr/bin/php /var/www/bed-app-annha/be/artisan queue:work database --queue=default --sleep=2 --tries=2 --timeout=130 --max-time=3600
Restart=always
RestartSec=5
StandardOutput=append:/var/www/bed-app-annha/be/storage/logs/queue-worker.log
StandardError=append:/var/www/bed-app-annha/be/storage/logs/queue-worker.log

[Install]
WantedBy=multi-user.target
```

Kích hoạt và khởi động service:

```bash
sudo systemctl daemon-reload
sudo systemctl enable bed-app-annha-queue.service
sudo systemctl start bed-app-annha-queue.service
sudo systemctl status bed-app-annha-queue.service
```

> **Lưu ý khi deploy code mới**: Luôn chạy `php artisan queue:restart` hoặc `sudo systemctl restart bed-app-annha-queue.service` để worker nạp code & `.env` mới nhất.

### *(Tùy chọn)* Cấu Hình Supervisor (Nếu Cài Supervisor Về Sau)

Tạo file `/etc/supervisor/conf.d/bed-app-annha-queue.conf`:

```ini
[program:bed-app-annha-queue]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/bed-app-annha/be/artisan queue:work database --queue=default --sleep=2 --tries=2 --timeout=130 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/var/www/bed-app-annha/be/storage/logs/queue-worker.log
stopwaitsecs=140
```

---

## 5. Kiểm Tra & Xử Lý Sự Cố Nhanh

| Triệu chứng | Cách kiểm tra |
|---|---|
| Bot không phản hồi trong Group | Kiểm tra `/setprivacy` = Disable (đã xóa và thêm lại bot chưa), kiểm tra đã tag `@bot_username` hoặc dùng `/crm`, kiểm tra `TELEGRAM_ALLOWED_CHAT_IDS`. |
| Webhook báo lỗi từ Telegram | Chạy `php artisan telegram:set-webhook --info`, xem trường `last_error_message`. Đảm bảo HTTPS hợp lệ và `TELEGRAM_WEBHOOK_SECRET` khớp. |
| Tin nhắn vào webhook nhưng bot im lặng | Kiểm tra worker còn chạy không: `sudo systemctl status bed-app-annha-queue.service` và xem bảng `failed_jobs` / `storage/logs/laravel.log`. |
| Nút Xác nhận báo hết hạn hoặc không có quyền | Nút xác nhận chỉ có hiệu lực trong `TELEGRAM_PENDING_ACTION_TTL_MINUTES` (mặc định 10 phút) và chỉ người tạo yêu cầu ban đầu mới bấm được. |
| Muốn tạm tắt bot | Đặt `TELEGRAM_BOT_ENABLED=false` trong `.env` và chạy `php artisan config:clear`, hoặc chạy `php artisan telegram:set-webhook --delete`. |
