# Master Plan: Nâng cấp Bot An Nhà Zalo thành Hệ thống AI Agent (3 Phases)

> **Dự án:** `bed-app-annha` (`/Users/macbookpro2020/bed-app-annha`, Backend Laravel tại `be/`)  
> **Production VPS:** `45.119.213.183` (`https://crm.annha.vn`, app `/var/www/bed-app-annha/be`, worker `bed-app-annha-queue.service`)  
> **Mục tiêu:** Chuyển đổi `@Bot An Nhà` từ single-loop tool-calling chatbot thành hệ thống AI Agent có độ tin cậy cao, quan sát được (observability), vẽ được biểu đồ & tổng hợp báo cáo toàn công ty, ghi nhớ thói quen người dùng, định tuyến intent/skill thông minh và có bộ Eval tự động.

---

## 0. Bối cảnh sự cố gốc & Trạng thái hiện tại (Baseline)

### 0.1. Kết quả điều tra sự cố `11:10 (+07)` ngày 17/12/2026
- **Triệu chứng:** Người dùng nhắn `@Bot An Nhà Tôi muốn bạn báo cáo gửi tôi theo biểu đồ và đúng yêu cầu của tôi (nếu tôi không nói chi tiết thì bạn chỉ cần đưa ra số liệu chung tổng quan)` → Bot trả: `"Xin lỗi, tôi chưa có câu trả lời phù hợp cho yêu cầu này."`
- **Bằng chứng runtime trên VPS `45.119.213.183`:**
  - `11:10:06 +07`: Webhook HTTP `200`.
  - `04:10:08–04:10:22 UTC`: `ProcessZaloBotUpdateJob` chạy `14s DONE`, **0 ERROR / 0 WARNING / 0 Exception**.
  - `04:10:12–13 UTC`: MCP Tools chạy thành công, tính tổng chi phí lần lượt cho cả 6 dự án (`project 1..6`).
  - **Nguyên nhân gốc:** **Không phải lỗi MCP Tool**. Sau khi gọi xong 6 dự án, Anthropic (`ANTHROPIC_MODEL=claude-haiku-5-5`, `ANTHROPIC_MAX_TOKENS=2048`) trả HTTP 200 nhưng không có block `type === 'text'` nào khác rỗng (`$replyText === ''`), khiến `ClaudeZaloAgentService.php:218-223` âm thầm trả câu fallback mà không ghi bất kỳ log nào.

---

## HƯỚNG DẪN CHẠY NGHIỆM THU TỪ ĐOẠN HỘI THOẠI KHÁC (HANDOFF PROTOCOL)

Để giao cho một đoạn hội thoại mới triển khai và nghiệm thu độc lập từng Phase, chỉ cần gửi prompt theo mẫu:

- **Triển khai Phase 1:**
  > Đọc file `be/docs/ZALO_AGENT_UPGRADE_PLAN.md` và triển khai đầy đủ **Phase 1**. Chạy toàn bộ test và tiêu chí nghiệm thu của Phase 1, báo cáo kết quả kèm output thật từ terminal. Không tự ý sửa DB production hoặc xóa file.
- **Triển khai Phase 2:**
  > Đọc file `be/docs/ZALO_AGENT_UPGRADE_PLAN.md` và triển khai đầy đủ **Phase 2** (yêu cầu Phase 1 đã pass). Chạy toàn bộ PHPUnit tests (kể cả RBAC leakage & query count), báo cáo kết quả và giữ `ZALO_BOT_CHARTS_ENABLED=false` cho đến khi smoke test `zalo-bot:test-photo` trên VPS pass.
- **Triển khai Phase 3:**
  > Đọc file `be/docs/ZALO_AGENT_UPGRADE_PLAN.md` và triển khai đầy đủ **Phase 3** (yêu cầu Phase 1 & 2 đã pass). Chạy toàn bộ PHPUnit tests, `zalo-bot:eval --mode=mock`, `zalo-bot:send-scheduled-reports --dry-run` và báo cáo nghiệm thu.

---

# PHASE 1: CORE AGENT RELIABILITY, OBSERVABILITY & PROMPT PLAYBOOK

> **Mục tiêu:** Chặn triệt để lỗi trả text rỗng *"Xin lỗi, tôi chưa có câu trả lời phù hợp..."*, có đầy đủ trace cho mọi lượt gọi LLM, hỗ trợ biểu đồ Unicode & báo cáo tổng quan mặc định, và tự động reload queue worker khi deploy.  
> **Rủi ro:** Thấp — **0 DB migration**, giữ nguyên 100% tương thích ngược với bảng `zalo_messages` và các test hiện tại.

### 1.1. Danh sách file thay đổi / tạo mới
| File | Hành động | Mục đích |
|---|---|---|
| `be/app/Services/ZaloBot/ClaudeZaloAgentService.php` | Sửa | Observability trace, explicit `stop_reason` recovery loop, 1-shot Final Synthesis, Model Fallback, Prompt Playbook |
| `be/app/Jobs/ProcessZaloBotUpdateJob.php` | Sửa | Tăng `$timeout` từ `120` lên `180` giây |
| `be/config/zalo_bot.php` | Sửa | Thêm `anthropic_fallback_model`, `anthropic_fallback_on_empty` |
| `be/.env.example` | Sửa | Tài liệu hóa biến môi trường mới |
| `.github/workflows/deploy.yml` | Sửa | Thêm `php artisan queue:restart` sau `php artisan optimize` |
| `be/tests/Feature/ZaloBot/ClaudeZaloAgentReliabilityTest.php` | Tạo mới | 7 Feature tests phủ toàn bộ recovery & trace |

### 1.2. Thiết kế kỹ thuật chi tiết

#### A. Observability & Execution Trace (`ClaudeZaloAgentService.php`)
- `zalo_messages.meta` đã là cột `json()->nullable()` (`2026_12_16_120001_create_zalo_bot_tables.php:35`) cast sang `array` (`ZaloMessage.php:25`). **Giữ nguyên** 2 key cũ `tools` và `pending_action_ids`.
- **Trước vòng `for` (`L79–83`):** Khởi tạo:
  - `$startedAt = hrtime(true);`
  - `$roundTraces = [];`
  - `$totalUsage = ['input_tokens' => 0, 'output_tokens' => 0, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0];`
  - `$finalStopReason = '';` `$lastBlockTypes = [];` `$activeModel = $model;` `$recoveryMode = null;`
- **Trong mỗi vòng gọi Anthropic (`L102–146`):**
  - Đo `$roundLatencyMs` quanh `Http::timeout(...)->post(...)`.
  - Ghi nhận `$stopReason`, `$blockTypes = array_map(fn($b) => (string) ($b['type'] ?? 'unknown'), $contentBlocks)`, `$usage = $data['usage'] ?? []` và cộng dồn vào `$totalUsage`.
  - Append metadata gọn (không chứa raw payload/PII) vào `$roundTraces[]`:
    ```php
    [
        'round' => $round,
        'phase' => 'loop',
        'model' => $activeModel,
        'stop_reason' => $stopReason,
        'content_block_types' => $blockTypes,
        'text_len' => mb_strlen($textParts, 'UTF-8'),
        'tools' => $roundToolNames,
        'usage' => $roundUsage,
        'latency_ms' => $roundLatencyMs,
    ]
    ```
  - Nếu `($stopReason !== 'tool_use' && $textParts === '') || in_array($stopReason, ['max_tokens', 'refusal', 'pause_turn'], true)` → gọi `Log::warning('Zalo Bot anomalous Anthropic round', [...])`.
- **Cuối phiên (`L218–242`):**
  - Nếu `$replyText === ''` trước fallback cuối (`L219`) → `Log::warning('Zalo Bot empty reply fallback triggered', [...])`.
  - Luôn gọi `Log::info('Zalo Bot agent turn completed', ['chat_id', 'user_id', 'model', 'stop_reason', 'rounds', 'used_tools', 'usage', 'latency_ms', 'recovery_mode', 'reply_len'])`.
  - Lưu vào `zalo_messages.meta`:
    ```php
    'meta' => [
        'tools' => array_values(array_unique($usedTools)),
        'pending_action_ids' => array_map(static fn ($a) => $a->id, $pendingActions),
        'model' => $activeModel,
        'stop_reason' => $finalStopReason,
        'rounds' => count($roundTraces),
        'content_block_types' => $lastBlockTypes,
        'usage' => $totalUsage,
        'latency_ms' => $totalLatencyMs,
        'recovery_mode' => $recoveryMode,
        'round_traces' => $roundTraces,
    ]
    ```

#### B. Reliability & Recovery Loop (`ClaudeZaloAgentService.php:84-223`)
- Thêm biến trạng thái: `$hasToolResults = false`, `$needsSynthesis = false`, `$synthesisReason = ''`, `$pauseContinues = 0`.
- **Không** gán nhầm text đệm giữa chừng (`"Để tôi kiểm tra..."`) ở vòng `tool_use` thành câu trả lời cuối cùng — chỉ gán `$replyText = $textParts` ở terminal round.
- **Xử lý tường minh từng `stop_reason`:**
  1. `tool_use`:
     - Nếu `$round < $maxToolRounds`: chạy tools, append `assistant` (`tool_use`) + `user` (`tool_result`), đặt `$hasToolResults = true`, tiếp tục vòng lặp.
     - Nếu `$round >= $maxToolRounds`: đặt `$needsSynthesis = true; $synthesisReason = 'max_tool_rounds'; break;` (không bỏ phí dữ liệu đã gọi).
  2. `end_turn` / `stop_sequence`:
     - Nếu `$textParts !== ''`: `$replyText = $textParts; break;`
     - Nếu `$textParts === ''` và `$hasToolResults`: `$needsSynthesis = true; $synthesisReason = 'empty_end_turn'; break;`
     - Nếu `$textParts === ''` và `!$hasToolResults`: `break;` (sẽ thử Model Fallback nếu bật).
  3. `max_tokens`:
     - Nếu `$textParts !== ''`: `$replyText = $textParts . "\n\n(Phản hồi đã được rút gọn do chạm giới hạn độ dài.)"; $recoveryMode = 'max_tokens_notice'; break;`
     - Nếu `$textParts === ''`: nếu `$hasToolResults` → `$needsSynthesis = true; $synthesisReason = 'max_tokens_empty'; break;` ngược lại thử fallback hoặc trả thông báo chạm giới hạn độ dài rõ ràng.
  4. `pause_turn`:
     - Nếu `$pauseContinues < 1`: append `$normalizedContentBlocks` dạng `assistant`, tăng `$pauseContinues`, set `$recoveryMode = 'pause_turn_continue'`, `continue;`. Nếu vẫn pause khi hết lượt và `$hasToolResults` → `$needsSynthesis = true; break;`.
  5. `refusal`:
     - `Log::warning(...)`; nếu có `$textParts` thì dùng; nếu không và có fallback model thì thử 1 lần fallback; nếu không → trả `'⚠️ Yêu cầu này bị mô hình AI từ chối xử lý. Vui lòng diễn đạt lại cụ thể hơn theo dữ liệu ERP.'` (`$recoveryMode = 'refusal_notice'`).
- **1-Shot Final Synthesis Call (không gắn `tools`):**
  - Chạy đúng 1 lần sau vòng `for` khi `$needsSynthesis && $hasToolResults`.
  - **Quy tắc chống lỗi HTTP 400 role-alternation của Anthropic:** Sau vòng gọi tool, phần tử cuối của `$messages` đang là `role: 'user'` với `content: [tool_result, ...]`. Phải **append `['type' => 'text', 'text' => $synthesisPrompt]` vào mảng `content` của phần tử `user` cuối đó** (tuyệt đối không push thêm 1 message `role: 'user'` thứ 2 liên tiếp). Chỉ push message `role: 'user'` mới nếu phần tử cuối là `assistant`.
  - Nội dung `$synthesisPrompt`: `"Dựa trên toàn bộ dữ liệu công cụ ERP đã thu thập ở trên, hãy tổng hợp ngay câu trả lời tiếng Việt đầy đủ, ngắn gọn dưới 1.800 ký tự cho người dùng. Không gọi thêm công cụ nào nữa."`
  - Gửi payload **bỏ khóa `'tools'`**, dùng `$fallbackModel ?: $activeModel`, ghi vào `$roundTraces` (`phase: 'final_synthesis'`, `recovery_mode: "final_synthesis:{$synthesisReason}"`).
- **Optional Model Fallback (`be/config/zalo_bot.php`):**
  ```php
  'anthropic_fallback_model' => (string) env('ANTHROPIC_FALLBACK_MODEL', ''),
  'anthropic_fallback_on_empty' => (bool) env('ANTHROPIC_FALLBACK_ON_EMPTY', true),
  ```
  - Chỉ bắn **tối đa 1 lần** khi `$fallbackModel !== '' && $fallbackModel !== $activeModel` và (a) final synthesis vẫn rỗng hoặc (b) primary model trả text rỗng / `refusal` / HTTP `500|502|503|529` khi chưa có tool results.

#### C. System Prompt Fallback Playbook (`ClaudeZaloAgentService.php:320-368`)
- Đổi `$today = now()->format('Y-m-d H:i')` (`L323`) sang `now()->format('Y-m-d')` để không làm vỡ Anthropic ephemeral prompt cache mỗi phút.
- Thêm Quy tắc 6 & 7 vào cuối mục `QUY TẮC TRẢ LỜI TRÊN ZALO` (trước phần `QUY TẮC BẮT BUỘC (RULES)`):
  ```text
  6. Khi người dùng yêu cầu vẽ biểu đồ/so sánh trực quan trên Zalo (khi chưa gửi được ảnh biểu đồ), KHÔNG từ chối và KHÔNG dùng bảng Markdown hay khối mã ```. Hãy tự động dựng biểu đồ cột ngang bằng ký tự Unicode đơn giản (dùng █ và ░, tối đa 10 ô/dòng), ví dụ:
     • DA-01: ████████░░ 80% (1,2 tỷ đ)
     • DA-02: █████░░░░░ 50% (750 tr đ)
     Kèm 2–3 dòng nhận xét ngắn gọn từ số liệu thật.
  7. Khi người dùng hỏi chung chung hoặc không nêu rõ dự án/phạm vi (VD: "báo cáo tổng quan", "tình hình công ty", "vẽ biểu đồ doanh thu/chi phí"), MẶC ĐỊNH tra cứu và báo cáo tổng quan toàn công ty (tổng hợp các dự án đang hoạt động trong phạm vi quyền của người dùng, tối đa 6 dự án nổi bật nếu nhiều hơn), KHÔNG bỏ trống câu trả lời và KHÔNG chỉ hỏi ngược lại. Cuối tin nhắn có thể gợi ý ngắn 1 dòng để người dùng xem chi tiết theo từng mã dự án.
  ```

#### D. Deploy Safety (`.github/workflows/deploy.yml`)
- Chèn ngay sau `php artisan optimize` (`L65`):
  ```bash
  php artisan queue:restart
  if command -v systemctl >/dev/null 2>&1; then
    if systemctl list-unit-files | grep -q '^bed-app-annha-queue\.service'; then
      sudo -n systemctl restart bed-app-annha-queue.service 2>/dev/null || true
    fi
  fi
  ```

### 1.3. Tiêu chí nghiệm thu Phase 1 (Acceptance Gates)
- [ ] **Test suite mới (`be/tests/Feature/ZaloBot/ClaudeZaloAgentReliabilityTest.php`)** viết đủ 7 test case:
  1. `test_assistant_message_meta_persists_full_observability_trace_without_breaking_existing_keys`
  2. `test_empty_end_turn_after_tool_use_triggers_single_final_synthesis_call_without_tools`
  3. `test_max_tool_rounds_reached_with_collected_results_runs_final_synthesis`
  4. `test_max_tokens_stop_reason_handles_partial_and_empty_text`
  5. `test_refusal_stop_reason_uses_fallback_model_or_vietnamese_notice`
  6. `test_pause_turn_continues_once_and_completes`
  7. `test_system_prompt_contains_chart_unicode_fallback_and_company_overview_default`
- [ ] Chạy `cd be && php artisan test tests/Feature/ZaloBot` → **100% PASS** (0 regression trên các test cũ).
- [ ] Không còn xuất hiện câu `"Xin lỗi, tôi chưa có câu trả lời phù hợp..."` trong các kịch bản MCP tool chạy thành công.
- [ ] Mọi bản ghi assistant trong `zalo_messages` đều có đủ `meta.model`, `meta.stop_reason`, `meta.usage`, `meta.latency_ms`, `meta.recovery_mode`.
- [ ] Smoke test trên Zalo thật (sau deploy): gửi đúng câu hỏi sự cố `11:10` → nhận được báo cáo tổng quan kèm biểu đồ cột Unicode `< 1.800` ký tự, và `laravel.log` có dòng `Zalo Bot agent turn completed`.

---

# PHASE 2: AGGREGATE OVERVIEW TOOLS, CHART IMAGE DELIVERY & USER PREFERENCE MEMORY

> **Mục tiêu:** Rút gọn tra cứu toàn công ty từ N+1 vòng tool xuống **1 lượt gọi tool** (`O(1)` SQL, RBAC chặt), hỗ trợ render ảnh biểu đồ PNG nội bộ + gửi ảnh qua Zalo, và ghi nhớ thói quen người dùng + tóm tắt hội thoại dài mà không phá Prompt Cache.  
> **Điều kiện tiên quyết:** Phase 1 đã PASS.

### 2.1. Danh sách file thay đổi / tạo mới
| File | Hành động | Mục đích |
|---|---|---|
| `be/app/Services/AggregateProjectReportService.php` | Tạo mới | Gom truy vấn tổng hợp toàn công ty trong ~7 SQL queries + lọc RBAC |
| `be/app/Mcp/Tools/Read/CompanyOverviewReportTool.php` | Tạo mới | MCP Tool `company_overview_report` (`#[IsReadOnly]`, mọi tham số optional) |
| `be/app/Mcp/Tools/Read/FinanceAllProjectsSummaryTool.php` | Tạo mới | MCP Tool `finance_all_projects_summary` (`#[IsReadOnly]`, có `sort_by`) |
| `be/app/Mcp/Servers/ErpMcpServer.php` | Sửa | Đăng ký 2 tool mới vào `TOOL_CLASSES` |
| `be/app/Services/ZaloBot/ZaloChartGeneratorService.php` | Tạo mới | Render PNG 1000×600 cục bộ bằng `ext-gd` (0 rò rỉ dữ liệu ra ngoài) |
| `be/resources/fonts/DejaVuSans.ttf` | Tạo mới | Font UTF-8 tiếng Việt cho `imagettftext()` |
| `be/routes/api.php` | Sửa | Signed route `GET /api/zalo-bot/charts/{uuid}` (`signed` middleware) |
| `be/app/Services/ZaloBot/ZaloBotApiService.php` | Sửa | Thêm `sendPhoto()` (hỗ trợ cả `url` và `multipart` mode) |
| `be/app/Console/Commands/ZaloBotTestPhotoCommand.php` | Tạo mới | Lệnh smoke test `php artisan zalo-bot:test-photo <chat_id>` |
| `be/database/migrations/2026_12_18_100001_create_zalo_memory_tables.php` | Tạo mới | Tạo bảng `zalo_user_preferences` và `zalo_chat_summaries` |
| `be/app/Models/ZaloUserPreference.php` & `ZaloChatSummary.php` | Tạo mới | Models cho bộ nhớ dài hạn |
| `be/app/Services/ZaloBot/ZaloUserPreferenceService.php` | Tạo mới | CRUD whitelist preferences & format inject vào prompt |
| `be/app/Services/ZaloBot/ZaloConversationSummaryService.php` | Tạo mới | Tự động tóm tắt tin nhắn cũ vượt `history_limit` |
| `be/app/Services/ZaloBot/ZaloMcpToolBridgeService.php` | Sửa | Thêm 2 virtual tools: `zalo_render_chart` (khi `charts_enabled=true`) & `zalo_save_user_preference` |
| `be/app/Services/ZaloBot/ClaudeZaloAgentService.php` | Sửa | Tách `system` thành 2 block (Block 0 cached, Block 1 dynamic prefs+summary); trả kèm `'attachments'` |
| `be/app/Jobs/ProcessZaloBotUpdateJob.php` | Sửa | Thêm lệnh `/pref`, cập nhật `/help` & `/clear`, gửi `sendPhoto()` cho attachments |
| `be/config/zalo_bot.php` | Sửa | Thêm `charts_enabled` (default `false`), `chart_driver`, `photo_upload_mode`, `summary_model`, `summary_batch_size` |
| `be/tests/Feature/Mcp/AggregateOverviewToolsTest.php` | Tạo mới | Test O(1) query count, khớp số liệu tài chính, RBAC leakage |
| `be/tests/Feature/ZaloBot/ZaloChartDeliveryTest.php` | Tạo mới | Test PNG header, signed URL 200/403, fallback khi `sendPhoto` fail |
| `be/tests/Feature/ZaloBot/ZaloMemoryAndPreferencesTest.php` | Tạo mới | Test `/pref`, 2-block prompt cache, virtual tool, `/clear` |

### 2.2. Thiết kế kỹ thuật chi tiết

#### A. Aggregate Overview MCP Tools (O(1) Queries, Strict RBAC)
- **`AggregateProjectReportService.php`:**
  - Dùng Eloquent query builder (`selectRaw` + `groupBy('project_id')`) để tự động tuân thủ `SoftDeletes` và global scope `exclude_additional_costs` của `Cost` (`Cost.php:675-677`).
  - Lọc dự án theo đúng chuẩn `ProjectsListTool.php:80-99`: pre-filter SQL + xác thực từng project bằng `AuthorizationService::can($user, Permissions::PROJECT_VIEW, $project)`.
  - Tách riêng tập `$financeProjectIds` cho các dự án user có `FINANCE_VIEW` hoặc `COST_VIEW`. Nếu user xem được dự án nhưng không có quyền tài chính → trả `finance_redacted: true`, ẩn số liệu tiền của dự án đó và loại khỏi `finance_totals`.
  - Chi phí chung công ty (`Cost::whereNull('project_id')`) **chỉ truy vấn** khi user có quyền global `FINANCE_VIEW`/`COST_VIEW` (`null` scope).
  - Công thức doanh thu/chi phí/lợi nhuận khớp tuyệt đối với `FinancialCalculationService.php:11-114`.
- **2 MCP Tools mới (đều `#[IsReadOnly]`, mọi tham số optional):**
  1. `company_overview_report`: nhận `status?`, `from_date?`, `to_date?`, `limit` (`1..50`, default `20`). Trả về `portfolio` (tổng dự án, phân bổ trạng thái, tiến độ trung bình, defects/risks/pending approvals), `finance_totals` và danh sách `projects[]` gọn nhẹ.
  2. `finance_all_projects_summary`: nhận `status?`, `from_date?`, `to_date?`, `sort_by` (`revenue_desc|profit_desc|profit_asc|cost_desc|receivable_desc`), `include_company_costs` (default `true`), `limit`. Trả `totals` (kèm breakdown `subcontractor`/`payroll`/`other`), `company_overhead_costs`, và `projects[]` đã sắp xếp sẵn để vẽ biểu đồ.

#### B. Render Biểu Đồ Nội Bộ & Gửi Ảnh Zalo (`sendPhoto`)
- **Render cục bộ bằng `ext-gd`** (đã có sẵn trong `be/composer.json:13`, không gửi dữ liệu tài chính mật ra dịch vụ ngoài như QuickChart):
  - `ZaloChartGeneratorService`: hỗ trợ 4 loại `bar`, `grouped_bar`, `pie`, `line` kích thước `1000×600` PNG với font tiếng Việt `DejaVuSans.ttf`.
  - Lưu file tạm tại `storage/app/zalo_charts/{uuid}.png` (dọn dẹp tự động sau 24h) và cấp link `URL::temporarySignedRoute('zalo-bot.charts.show', now()->addHours(24), ['uuid' => $uuid])`.
- **Virtual tool `zalo_render_chart`:** Chỉ nạp vào Zalo Bot khi `config('zalo_bot.charts_enabled', false) === true`. Trả attachment `['type' => 'photo', 'url' => ..., 'path' => ..., 'caption' => ...]` ra ngoài để `ProcessZaloBotUpdateJob` gửi qua `$zalo->sendPhoto(...)`. Nếu `sendPhoto` thất bại → log warning, **không làm fail job**, tin nhắn text tóm tắt vẫn đến tay người dùng.
- **Giả định API ngoài cần xác minh trước khi bật production:** `be/docs/ZALO_BOT_GUIDE.md` hiện mới ghi nhận `sendMessage` và `sendChatAction`. Do đó bắt buộc giữ `ZALO_BOT_CHARTS_ENABLED=false` mặc định, chạy lệnh `php artisan zalo-bot:test-photo <chat_id>` trên VPS để xác minh endpoint `/sendPhoto` của `bot-api.zaloplatforms.com` nhận JSON `url` hay `multipart/form-data` rồi mới bật `true`.

#### C. User Preference Memory & Conversation Summarization
- **Migration `2026_12_18_100001_create_zalo_memory_tables.php`:**
  - `zalo_user_preferences`: `id`, `user_id` (`unique`, FK `users` cascade), `preferences` (`json`), `timestamps`. Whitelist keys: `default_scope` (`all_projects|my_projects|project:<id>`), `response_style` (`concise|detailed|executive`), `currency_unit` (`vnd|million|billion`), `chart_preference` (`auto|image|text|none`), `default_project_id` (`?int`), `custom_notes` (tối đa 5 mục, `<= 160` ký tự/mục).
  - `zalo_chat_summaries`: `id`, `chat_id` (`string(80)` unique), `summary` (`text`), `summarized_up_to_message_id` (`unsignedBigInteger` nullable), `message_count` (`unsignedInteger`), `timestamps`.
- **Bảo toàn Anthropic Prompt Cache (2-Block System Prompt):**
  - **Block 0 (cached, `cache_control: ephemeral`):** Instructions ERP + Quy tắc Zalo + Global `ZaloBotRule`.
  - **Block 1 (uncached, dynamic):** Ngày hiện tại, thông tin user ERP, `ZaloUserPreferenceService::formatForSystemPrompt($user)`, và `ZaloChatSummary` của `$chatId`.
- **Tương tác người dùng:**
  - Lệnh `/pref [show | set <unit|style|scope|chart|project> <val> | note <text> | delnote <1..5> | reset]` trong `ProcessZaloBotUpdateJob`.
  - Virtual tool `zalo_save_user_preference` (luôn mở cho user đã link, không cần `XN <CODE>` vì chỉ sửa sở thích cá nhân của chính user đó).
  - `/clear` xóa đồng thời `ZaloMessage` và `ZaloChatSummary` của `$chatId`.

### 2.3. Tiêu chí nghiệm thu Phase 2 (Acceptance Gates)
- [x] `cd be && php artisan test tests/Feature/ZaloBot tests/Feature/Mcp` → **100% PASS** (`96/96 passed`, `2102 assertions`, 0 regression).
- [x] Query count trên `company_overview_report` và `finance_all_projects_summary` với `>= 10` dự án seed: **`<= 12` SQL queries** (xác nhận O(1), không N+1).
- [x] **RBAC Leakage Test PASS 100%:** User không có quyền `finance.view` hoặc không thuộc Project B không bao giờ thấy Project B, không thấy số liệu tài chính Project A (`finance_redacted: true`), và không thấy chi phí chung công ty.
- [x] PNG render có magic header `\x89PNG\r\n\x1a\n` với nhãn tiếng Việt; signed URL trả `200 image/png`, URL sai/hết hạn trả `403`.
- [x] Request gửi Anthropic có đúng 2 block `system` (Block 0 cached không chứa user prefs; Block 1 chứa prefs + summary).
- [ ] Smoke test live trên VPS (`php artisan zalo-bot:test-photo <chat_id>`) xác nhận `sendPhoto` thành công trước khi bật `ZALO_BOT_CHARTS_ENABLED=true`.

---

# PHASE 3: INTENT ROUTER / SUB-AGENTS, SKILL ROUTING, PROACTIVE UX & EVAL HARNESS

> **Mục tiêu:** Phân luồng yêu cầu tự động theo profile chuyên biệt (giảm >= 40% token schema & tăng tốc truy vấn đơn giản), nạp skill theo ngữ cảnh (Progressive Disclosure), gửi Fast Ack & báo cáo định kỳ chủ động, và thiết lập bộ Eval tự động trước mỗi lần release.  
> **Điều kiện tiên quyết:** Phase 1 & Phase 2 đã PASS.

### 3.1. Danh sách file thay đổi / tạo mới
| File | Hành động | Mục đích |
|---|---|---|
| `be/app/Services/ZaloBot/DTO/AgentProfile.php` | Tạo mới | Readonly DTO định nghĩa cấu hình 1 profile sub-agent |
| `be/app/Services/ZaloBot/ZaloIntentRouterService.php` | Tạo mới | Phân loại `< 1ms` ra 4 profiles (`approval_action`, `report_analytics`, `quick_lookup`, `general`) |
| `be/database/migrations/2026_12_18_100002_add_routing_columns_to_zalo_bot_rules_table.php` | Tạo mới | Thêm `scope`, `triggers`, `tags`, `max_chars` cho `zalo_bot_rules` |
| `be/app/Models/ZaloBotRule.php` | Sửa | Khai báo fillable + casts cho cột routing mới |
| `be/app/Services/ZaloBot/ZaloSkillRouterService.php` | Tạo mới | Chấm điểm & nạp `on_demand` skills theo trigger/tag + giới hạn ký tự |
| `be/app/Services/ZaloBot/ZaloSkillImporterService.php` | Sửa | Parse thêm `scope`, `triggers`, `tags` từ YAML frontmatter khi import GitHub |
| `be/database/migrations/2026_12_18_100003_create_zalo_scheduled_reports_table.php` | Tạo mới | Tạo bảng `zalo_scheduled_reports` (gắn `user_id` làm RBAC anchor) |
| `be/app/Models/ZaloScheduledReport.php` | Tạo mới | Model lịch gửi báo cáo tự động |
| `be/app/Console/Commands/ZaloBotSendScheduledReportsCommand.php` | Tạo mới | Lệnh `zalo-bot:send-scheduled-reports` (có `--dry-run`, `--force`, idempotent) |
| `be/routes/console.php` | Sửa | Đăng ký lịch chạy `everyFiveMinutes()` với `withoutOverlapping(10)` |
| `be/tests/Fixtures/zalo_bot_evals.json` | Tạo mới | 12 kịch bản Eval thực tế (gồm case sự cố `11:10` và RBAC test) |
| `be/app/Console/Commands/ZaloBotEvalCommand.php` | Tạo mới | Lệnh `zalo-bot:eval --mode=mock|live` |
| `be/app/Services/ZaloBot/ZaloModelSelectorService.php` | Tạo mới | Allowlist & resolver cho tính năng chọn model AI theo người dùng (`/model`) |
| `be/app/Services/ZaloBot/ZaloMcpToolBridgeService.php` | Sửa | Thêm tham số `?array $allowedToolNames = null` cho `anthropicToolsForUser()`, hỗ trợ `preferred_model` trong `zalo_save_user_preference` |
| `be/app/Services/ZaloBot/ClaudeZaloAgentService.php` | Sửa | Tích hợp `ZaloIntentRouterService`, `ZaloModelSelectorService`, `ZaloSkillRouterService`, ghi `intent_profile`/`selected_model`/`model_source`/`tool_count`/`injected_skill_ids` vào `meta` |
| `be/app/Jobs/ProcessZaloBotUpdateJob.php` | Sửa | Gửi Fast Ack cho `report_analytics` (không lưu vào `zalo_messages`), thêm `/model`, `/skill route` & `/report` |
| `be/config/zalo_bot.php` | Sửa | Thêm `intent_routing_enabled`, `model_selection_enabled`, `fast_ack_enabled`, `max_skill_prompt_chars`, `models.fast`, `models.reasoning`, `models.premium`, `available_models` |
| `be/tests/Feature/ZaloBot/ZaloIntentRouterTest.php` | Tạo mới | Test 4 profiles, chuẩn hóa tiếng Việt có/không dấu, lọc subset `<= 10` tools + `fast` model, tắt `intent_routing_enabled` |
| `be/tests/Feature/ZaloBot/ZaloModelSelectionTest.php` | Tạo mới | Test `/model` menu, chọn theo số/alias/`set`/`auto`/`reset`, security allowlist, unlinked reject, `zalo_save_user_preference`, `/pref`, override Intent Router + ghi `meta` |
| `be/tests/Feature/ZaloBot/ZaloSkillRoutingTest.php` | Tạo mới | Test `always` vs `on_demand`, trigger/tag scoring, isolation, character budget, YAML frontmatter import, `/skill route` |
| `be/tests/Feature/ZaloBot/ZaloFastAckAndScheduledReportsTest.php` | Tạo mới | Test Fast Ack (không lưu `zalo_messages`), `/report` CRUD + RBAC, `--dry-run`, idempotency `last_run_at`, `$report->user` RBAC anchor |
| `be/tests/Feature/ZaloBot/ZaloBotEvalCommandTest.php` | Tạo mới | Test chạy `zalo-bot:eval --mode=mock` exit 0 đạt `12/12` và xuất `--json` |

### 3.2. Thiết kế kỹ thuật chi tiết

#### A. Intent Router & 4 Specialized Sub-Agent Profiles (`ZaloIntentRouterService`)
Không tốn thêm 1 lượt gọi LLM để phân loại; dùng bộ chuẩn hóa tiếng Việt có dấu + không dấu (`Str::ascii`) chạy `< 1ms`:

| Profile | Độ ưu tiên | Model mặc định | Max Rounds | Max Tokens | Fast Ack | Tập MCP Tools được cấp |
|---|---|---|---|---|---|---|
| `approval_action` | 1 | `reasoning` (`sonnet`) | 6 | 2048 | Không | 8 read context tools + nhóm write/approval tools (vẫn khóa qua `dry_run` + `ZaloPendingAction`) |
| `report_analytics` | 2 | `reasoning` (`sonnet`) | 8 | 3072 | **Có** (*"📊 Đang tổng hợp dữ liệu và phân tích báo cáo..."*) | Nhóm read báo cáo + `company_overview_report` + `finance_all_projects_summary` + `zalo_render_chart` |
| `quick_lookup` | 3 | `fast` (`haiku`) | 3 | 1024 | Không | **10 read-only tools** cơ bản (giảm ~70% token schema) |
| `general` | 4 (default) | `anthropic_model` | 6 | 2048 | Không | `null` (toàn bộ tool hợp lệ theo quyền) |

#### A2. Customer Zalo Model Selector (`/model` & `ZaloModelSelectorService`)
- Cho phép từng người dùng ERP đã liên kết Zalo chủ động chọn model AI yêu thích thông qua lệnh `/model` (menu có đánh số + đánh dấu `✓`), `/model 2`, `/model haiku|sonnet|opus`, `/model set <alias>`, `/model auto|reset`, hoặc nói tự nhiên (bot gọi `zalo_save_user_preference` với `preferred_model`).
- **Bảo mật Allowlist:** Chỉ chấp nhận các alias/model ID được khai báo trong `config('zalo_bot.available_models')` (`auto`, `haiku`, `sonnet`, `opus`), từ chối mọi model ngoài danh sách và tài khoản chưa `/link`.
- **Thứ tự ưu tiên:** Khi người dùng đã chọn model (khác `auto`), `ZaloModelSelectorService::resolveEffectiveModel()` ghi đè model mặc định của Intent Router và lưu `selected_model` + `model_source = 'user_preference'` vào `zalo_messages.meta`. Lệnh `/pref` hiển thị model đang chọn.

#### B. Skill Routing (Progressive Disclosure cho `zalo_bot_rules`)
- Migration thêm `scope` (`always` | `on_demand`, default `always` để tương thích ngược 100%), `triggers` (`json`), `tags` (`json`), `max_chars` (`unsignedInteger`).
- `ZaloSkillRouterService::selectForRequest()`:
  - Rule/skill `scope = 'always'` và không có `triggers`/`tags` → luôn nạp.
  - Rule/skill `scope = 'on_demand'` → chấm điểm: `+3` mỗi trigger khớp, `+2` nếu khớp `$profile->name`, `+1` nếu khớp `$profile->skillTags`. Chỉ nạp mục có `score > 0`, sắp xếp `score DESC, priority ASC`, và cắt theo tổng ngân sách `max_skill_prompt_chars = 8000`.
- Lệnh quản trị mới: `/skill route <id> <always|on_demand> | <trigger1, trigger2> | <tag1, tag2>`.

#### C. Proactive & Async UX
- **Fast Ack:** Trong `ProcessZaloBotUpdateJob`, trước khi gọi Anthropic cho profile `report_analytics`, gửi ngay 1 tin nhắn tiến độ qua `ZaloBotApiService::sendMessage()` và **không lưu** vào `zalo_messages` để giữ lịch sử hội thoại sạch.
- **Scheduled Reports (`zalo_scheduled_reports`):**
  - Bắt buộc gắn `user_id` làm **RBAC anchor** (mọi báo cáo định kỳ chạy đúng quyền của user đó).
  - Hỗ trợ `report_type`: `daily_briefing`, `approval_digest`, `budget_alert`, `custom_prompt`.
  - Lệnh `php artisan zalo-bot:send-scheduled-reports {--report-id=} {--dry-run} {--force}` kiểm tra cron bằng `Cron\CronExpression` theo `timezone` (`Asia/Ho_Chi_Minh`), đảm bảo idempotent qua `last_run_at`.
  - Đăng ký trong `be/routes/console.php` (active scheduler của Laravel 11+). *Lưu ý VPS:* xác nhận crontab trên `45.119.213.183` đã chạy `* * * * * php artisan schedule:run`.

#### D. Automated Eval Harness (`zalo-bot:eval`)
- Fixture `be/tests/Fixtures/zalo_bot_evals.json` gồm **12 case chuẩn** (nổi bật: `chart_overview_1110`, `vague_company_overview`, `approval_dry_run_safety`, `rbac_restricted_scope`, `skill_routing_isolation`, `skill_routing_match`, `user_model_override`, `finance_comparison_chart`, `quick_lookup_inventory`...).
- Lệnh `php artisan zalo-bot:eval {--fixture=} {--case=} {--mode=mock} {--json=} {--max-budget-tokens=60000}`:
  - `--mode=mock` (mặc định, miễn phí, chạy được trên CI): fake Anthropic để kiểm tra Router, Model Selector, Skill Selection, Tool Allowlist, RBAC, và Dry-Run Safety.
  - `--mode=live` (staging/pre-release): chạy thật trong `DB::beginTransaction()`/`rollBack()` mỗi case (không làm bẩn DB), có circuit breaker `--max-budget-tokens`, kiểm tra toàn bộ assertion (non-empty Vietnamese, forbidden fallback strings, latency, token budget, RBAC), trả exit code `0` nếu đạt 100%.

### 3.3. Tiêu chí nghiệm thu Phase 3 (Acceptance Gates)
- [x] Chạy đủ các lệnh kiểm chứng local:
  ```bash
  cd be
  php artisan test tests/Feature/ZaloBot tests/Feature/Mcp
  php artisan zalo-bot:eval --mode=mock --env=testing
  php artisan zalo-bot:send-scheduled-reports --dry-run --env=testing
  php artisan schedule:list --env=testing | grep zalo-bot
  php artisan route:cache && php artisan route:clear
  ```
- [x] **100% PASS** trên toàn bộ test cũ + 5 test suite mới của Phase 3 + Customer Model Selector (`120/120` tests, `2409` assertions).
- [x] Request `quick_lookup` gửi `<= 10` MCP tools (so với 35) và dùng model `fast` (`claude-haiku-4-5`), đồng thời hỗ trợ khách hàng ghi đè model bằng `/model` (`user_preference`).
- [x] Skill `on_demand` không bị inject vào câu hỏi không liên quan và được inject chính xác khi khớp trigger/tag trong ngân sách `max_skill_prompt_chars`.
- [x] `report_analytics` gửi Fast Ack trước khi gọi Anthropic và không chèn bản ghi Fast Ack vào `zalo_messages`.
- [x] `zalo-bot:eval --mode=mock` đạt `12/12` (exit `0`) và xuất JSON hợp lệ. *(Lưu ý: `--mode=live` cần chạy trên staging/VPS có `ANTHROPIC_API_KEY` thật).*

---

## BẢNG TỔNG HỢP CHECKLIST NGHIỆM THU TOÀN DỰ ÁN

| Phase | Migrations | Feature Tests mới | Cờ an toàn (Feature Flag) | Trạng thái |
|---|---|---|---|---|
| **Phase 1** | 0 | 1 file (7 tests) | `ANTHROPIC_FALLBACK_MODEL` (opt-in) | `[x] Đã hoàn thành & PASS 28/28 tests (239 assertions)` |
| **Phase 2** | 1 (`zalo_memory_tables`) | 3 files (11 tests) | `ZALO_BOT_CHARTS_ENABLED=false` (bật sau khi test `sendPhoto`) | `[x] Đã hoàn thành local & PASS 96/96 tests (2102 assertions) — chờ VPS smoke test sendPhoto` |
| **Phase 3 + `/model`** | 2 (`zalo_bot_rules` routing + `zalo_scheduled_reports`) | 5 files (15 tests) + 12 Eval cases | `ZALO_BOT_INTENT_ROUTING=true`, `ZALO_BOT_MODEL_SELECTION=true`, `ZALO_BOT_FAST_ACK=true` | `[x] Đã hoàn thành local & PASS 120/120 tests (2409 assertions) + 12/12 mock evals — chờ deploy VPS & live eval` |
