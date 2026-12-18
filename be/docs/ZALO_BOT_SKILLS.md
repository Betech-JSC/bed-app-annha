# Skill An Nhà cho Zalo Bot

Bộ 5 skill giúp bot Zalo (Claude API của An Nhà) trả lời và lập báo cáo từ CRM theo đúng quy tắc của chủ doanh nghiệp. Skill nằm trong repo ở `be/resources/zalo-bot/skills/<tên>/SKILL.md` và được nạp vào bảng `zalo_bot_rules` (loại `skill`), rồi `ZaloSkillRouterService` chèn vào system prompt theo từng câu hỏi.

| Skill | Phạm vi | Nội dung |
|---|---|---|
| `annha-data-dictionary` | luôn chèn | Nghĩa của dữ liệu và công thức: chỉ phiếu đã duyệt mới tính, khoản khách báo đã trả chờ kế toán xác nhận, lợi nhuận dự kiến, nợ quá hạn, % vượt dự toán |
| `annha-report-routing` | luôn chèn | Luật chỉ đọc, câu hỏi nào gọi công cụ nào |
| `annha-insight-rules` | theo câu hỏi | 5 ngưỡng cảnh báo Đỏ/Vàng, so với kỳ trước |
| `annha-report-templates` | theo câu hỏi | Mẫu báo cáo ngày/tuần/tháng dạng tin Zalo, cách viết số, kiểm soát thất thoát rút gọn |
| `annha-business-context` | theo câu hỏi | Bối cảnh để giải thích số: nhà phố, báo giá theo hạng mục, mùa mưa, thiếu thợ, mục tiêu 2027 |

Bản đầy đủ của các skill (kèm script Python và dashboard HTML) dùng trong Claude Duet. Bot Zalo không có công cụ chạy code, nên bản trong repo là bản rút gọn: bot đọc số qua công cụ MCP, dùng tổng do công cụ trả về và trình bày bằng văn bản thường.

## Cài đặt sau khi deploy

1. Kiểm tra `.env` trên server:
   - `ZALO_BOT_READ_ONLY=true` (mặc định đã là `true` nếu không khai báo).
   - `ZALO_BOT_MAX_SKILL_PROMPT_CHARS=22000`. Nếu `.env` đang ghi `8000` thì sửa lại, nếu không bot chỉ chèn được 1 đến 2 skill mỗi câu.
   - Chạy `php artisan config:cache` nếu server dùng config cache.
2. Nạp skill vào DB:
   ```bash
   php artisan zalo-bot:skills-sync --dry-run   # xem trước
   php artisan zalo-bot:skills-sync
   ```
   Lệnh chỉ đọc file trong repo, không gọi mạng. Chạy lại khi skill đổi: các dòng cũ được cập nhật, không sinh bản trùng.
3. Kiểm tra trong nhóm Zalo bằng lệnh admin `/skill list`.

Cách khác không cần SSH: sau khi merge vào `main`, admin bot nhắn `/skill install https://github.com/Betech-JSC/bed-app-annha/blob/main/be/resources/zalo-bot/skills/annha-data-dictionary/SKILL.md` (lặp cho 5 skill). Lệnh artisan và `/skill sync <id>` dùng cùng `source_url` này nên cập nhật đúng một dòng.

## Khoá chỉ đọc

`ZALO_BOT_READ_ONLY=true` chặn ở code, không chỉ ở prompt:

- `ZaloMcpToolBridgeService::anthropicToolsForUser` chỉ đưa công cụ có `readOnlyHint` cho Claude.
- `ZaloMcpToolBridgeService::executeTool` từ chối mọi công cụ ghi, cả bước xem trước lẫn bước xác nhận `XN <mã>` (kể cả lệnh chờ đã tạo trước khi bật khoá).
- Phiên Zalo chỉ có ability `mcp:read`, và `McpAuthorizer` từ chối `mcp:write` / `mcp:approve` từ kênh Zalo.

Khoá này đè lên `ZALO_BOT_ALLOW_WRITE` và `ZALO_BOT_ALLOW_APPROVE`. Muốn bật lại quyền ghi phải đặt `ZALO_BOT_READ_ONLY=false` một cách tường minh.

## Sửa skill

- Mỗi `SKILL.md` có frontmatter `name`, `scope` (`always` hoặc `on_demand`), `triggers`, `tags` (tên intent như `report_analytics` hoặc tag của intent), `max_chars`.
- Tối đa 15.000 ký tự mỗi file; nên giữ phần nội dung dưới 4.500 ký tự để 5 skill vừa ngân sách 22.000 ký tự.
- Không đưa tên, số điện thoại, email khách hàng hay nhân viên vào skill. Test `ZaloBotRepoSkillsAndReadOnlyTest` kiểm tra frontmatter, độ dài, dữ liệu cá nhân và khoá chỉ đọc.
- Từ khoá `triggers` so khớp chuỗi con sau khi bỏ dấu, nên dùng cụm 2 từ (`thiếu thợ`, `mùa mưa`) thay vì một từ ngắn (`thợ` sẽ khớp cả `thông`, `thời`).
