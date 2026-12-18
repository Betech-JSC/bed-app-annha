# Hướng Dẫn Triển Khai Zalo Bot ERP (Zalo Bot Manager)

Tài liệu hướng dẫn từng bước tạo bot trên **Zalo Bot Manager (`bot.zaloplatforms.com`)**, thêm bot vào nhóm Zalo, cấu hình `.env` trên VPS `45.119.213.183` (`https://crm.annha.vn`), đăng ký webhook, liên kết tài khoản ERP và xác nhận thao tác ghi/phê duyệt bằng cú pháp `XN <MÃ>` / `HUY <MÃ>`.

---

## 1. Tạo Bot trên Zalo Bot Manager

1. Truy cập **Zalo Bot Manager**: `https://bot.zaloplatforms.com` và đăng nhập bằng tài khoản Zalo quản trị.
2. Chọn **Tạo Bot mới** (Create Bot):
   - **Tên Bot**: Bắt buộc bắt đầu bằng `Bot ` (theo quy định của Zalo Bot Platform), ví dụ: `Bot ERP An Nha`.
   - Tải ảnh đại diện và mô tả ngắn cho bot.
3. Sau khi tạo xong, sao chép **Bot Token** (dạng `<bot_id>:<secret>`).
4. Ghi nhớ chính xác tên bot để cấu hình `ZALO_BOT_NAME` trong `.env`.

> **Lưu ý về API chính thức**:
> - Endpoint API: `https://bot-api.zaloplatforms.com/bot{BOT_TOKEN}/{method}`
> - Header xác thực webhook: `X-Bot-Api-Secret-Token`
> - Giới hạn độ dài 1 tin nhắn: **2.000 ký tự** (hệ thống tự động chia nhỏ ở ngưỡng 1.900 ký tự và không dùng inline keyboard).

---

## 2. Thêm Bot vào Nhóm Zalo (trên Zalo Mobile)

1. Mở ứng dụng **Zalo Mobile** trên điện thoại.
2. Tìm kiếm tên bot vừa tạo (VD: `Bot ERP An Nha`) và mở khung chat riêng với bot (hoặc gửi `/start`).
3. Để đưa bot vào nhóm công việc:
   - Mở **Nhóm Zalo** mong muốn -> chạm biểu tượng **Menu góc trên phải** -> **Thêm thành viên**.
   - Tìm tên bot (`Bot ERP An Nha`) và thêm vào nhóm.
4. Trong nhóm, gửi lệnh `/chatid` (hoặc `@Bot ERP An Nha /chatid`) để lấy **Chat ID** của nhóm nếu muốn giới hạn whitelist qua `ZALO_BOT_ALLOWED_CHAT_IDS`.

---

## 3. Cấu Hình `.env` trên VPS Production (`45.119.213.183`)

SSH vào VPS production:

```bash
ssh root@45.119.213.183
cd /var/www/bed-app-annha/be
```

Bổ sung các biến sau vào file `.env`:

```env
# --- Zalo Bot Platform (bot.zaloplatforms.com) ---
ZALO_BOT_ENABLED=true
ZALO_BOT_API_BASE_URL=https://bot-api.zaloplatforms.com
ZALO_BOT_TOKEN=<BOT_TOKEN_TU_ZALO_BOT_MANAGER>
ZALO_BOT_NAME="Bot ERP An Nha"
ZALO_BOT_WEBHOOK_SECRET=<CHUOI_BI_MAT_NGAU_NHIEN_32_KY_TU>

# Danh sách chat_id được phép dùng bot (phân tách bằng dấu phẩy; để trống = cho phép tất cả)
ZALO_BOT_ALLOWED_CHAT_IDS=

# Quyền thao tác MCP qua Zalo Bot (mặc định chỉ đọc cho an toàn)
ZALO_BOT_ALLOW_WRITE=false
ZALO_BOT_ALLOW_APPROVE=false

# Cấu hình Claude AI (Anthropic Messages API)
ANTHROPIC_API_KEY=<ANTHROPIC_API_KEY>
ANTHROPIC_MODEL=claude-sonnet-4-5
ANTHROPIC_VERSION=2023-06-01
ANTHROPIC_MAX_TOKENS=2048
ZALO_BOT_MAX_TOOL_ROUNDS=6
ZALO_BOT_HISTORY_LIMIT=16
ZALO_BOT_PENDING_ACTION_TTL_MINUTES=10
ZALO_BOT_QUEUE_NAME=default
```

Tạo nhanh chuỗi `ZALO_BOT_WEBHOOK_SECRET` an toàn:

```bash
openssl rand -hex 24
```

Chạy migration và làm mới cache cấu hình:

```bash
php artisan migrate --force
php artisan config:clear
php artisan route:clear
```

---

## 4. Đăng Ký & Kiểm Tra Webhook

Webhook URL mặc định trên production là:

`https://crm.annha.vn/api/zalo-bot/webhook`

Đăng ký webhook với Zalo Bot Platform:

```bash
php artisan zalo-bot:set-webhook
```

Hoặc chỉ định URL tùy chỉnh:

```bash
php artisan zalo-bot:set-webhook --url="https://crm.annha.vn/api/zalo-bot/webhook"
```

Kiểm tra trạng thái webhook hiện tại:

```bash
php artisan zalo-bot:set-webhook --info
```

Xóa webhook (khi cần bảo trì):

```bash
php artisan zalo-bot:set-webhook --delete
```

---

## 5. Tái Sử Dụng Queue Worker (`bed-app-annha-queue.service`)

Zalo Bot Webhook phản hồi `200 OK` ngay lập tức (< 2 giây) và đẩy việc xử lý AI/MCP vào `ProcessZaloBotUpdateJob` trên queue `default` (hoặc queue cấu hình tại `ZALO_BOT_QUEUE_NAME`).

Trên VPS `45.119.213.183`, hệ thống đã có sẵn systemd service **`bed-app-annha-queue.service`**. Chỉ cần khởi động lại sau khi cập nhật code / `.env`:

```bash
sudo systemctl restart bed-app-annha-queue.service
sudo systemctl status bed-app-annha-queue.service
```

Xem log real-time khi kiểm thử:

```bash
tail -f /var/www/bed-app-annha/be/storage/logs/laravel.log
```

---

## 6. Liên Kết Tài Khoản ERP (`zalo-bot:link-user`)

Mỗi nhân sự cần liên kết tài khoản Zalo với tài khoản ERP để hệ thống áp dụng đúng phân quyền RBAC theo dự án.

### Cách 1: Cấp mã `/link` 1 lần (Khuyến nghị, hiệu lực 15 phút)

```bash
php artisan zalo-bot:link-user admin@annha.vn --code
```

Hệ thống sẽ xuất ra mã 8 ký tự, ví dụ: `/link A1B2C3D4`. Người dùng chỉ cần gửi đúng tin nhắn `/link A1B2C3D4` cho bot trên Zalo.

### Cách 2: Liên kết trực tiếp bằng Zalo User ID

Nếu đã biết `zalo_user_id` (lấy qua lệnh `/chatid`):

```bash
php artisan zalo-bot:link-user admin@annha.vn --zalo-id=<ZALO_USER_ID>
```

---

## 7. Hướng Dẫn Sử Dụng & Xác Nhận Thao Tác (`XN <MÃ>` / `HUY <MÃ>`)

### Các lệnh tích hợp sẵn
- `/start` hoặc `/help`: Xem hướng dẫn nhanh.
- `/chatid`: Xem `Chat ID`, loại hội thoại (`PRIVATE` / `GROUP`) và `Zalo User ID`.
- `/link <MÃ>`: Liên kết tài khoản Zalo với ERP.
- `/clear`: Xóa lịch sử hội thoại AI của khung chat hiện tại.
- `/crm <câu hỏi>` hoặc `@Bot ERP An Nha <câu hỏi>`: Tra cứu dữ liệu ERP trong nhóm hoặc chat riêng.

### Cơ chế xác nhận 2 bước cho thao tác Ghi / Phê duyệt
Vì Zalo Bot Platform không hỗ trợ nút bấm inline keyboard, khi bật `ZALO_BOT_ALLOW_WRITE=true` hoặc `ZALO_BOT_ALLOW_APPROVE=true`:

1. Khi người dùng yêu cầu tạo/sửa dữ liệu hoặc phê duyệt, bot luôn chạy thử (`dry_run=true`) trước, trả về bản tóm tắt xem trước kèm **mã xác nhận 4 chữ số** (hiệu lực mặc định 10 phút):
   > `Để thực thi, người tạo lệnh nhắn: XN 4821 (hoặc HUY 4821 để hủy, hiệu lực 10 phút).`
2. **Xác nhận thực thi**: Người tạo lệnh nhắn:
   - `XN 4821` hoặc `XACNHAN 4821` (trong nhóm có thể kèm `@Bot ERP An Nha XN 4821`).
3. **Hủy thao tác**: Người tạo lệnh nhắn:
   - `HUY 4821`
4. **Bảo mật quyền sở hữu**: Chỉ đúng `zalo_user_id` đã tạo yêu cầu mới có quyền xác nhận hoặc hủy. Nếu người khác trong nhóm nhắn `XN 4821`, hệ thống sẽ từ chối và giữ nguyên trạng thái chờ của lệnh.

> Lưu ý: khi `ZALO_BOT_READ_ONLY=true` (mặc định), bot không tạo lệnh chờ `XN` nào; mục này chỉ áp dụng khi đã đặt `ZALO_BOT_READ_ONLY=false` và bật `ZALO_BOT_ALLOW_WRITE` / `ZALO_BOT_ALLOW_APPROVE`.

## 8. Skill An Nhà và khoá chỉ đọc

Xem [`ZALO_BOT_SKILLS.md`](ZALO_BOT_SKILLS.md): nạp 5 skill bằng `php artisan zalo-bot:skills-sync`, đặt `ZALO_BOT_MAX_SKILL_PROMPT_CHARS=22000`, và khoá `ZALO_BOT_READ_ONLY`.
