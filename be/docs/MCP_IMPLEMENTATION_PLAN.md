# BED CRM — Kế hoạch Triển khai Tổng thể MCP Server (Master Implementation Plan)

> **Trạng thái tài liệu**: Kế hoạch triển khai chi tiết sẵn sàng thực thi (Execution-Ready Blueprint) cho hệ thống **BED CRM** (`/Users/macbookpro2020/bed-app-annha/be`).
> **Cập nhật lần cuối**: 2026-12-15
> **Tài liệu liên quan**:
> - [`CLAUDE.md`](../../CLAUDE.md) — Entrypoint tự động nạp cho Claude Code (nguyên tắc làm việc & guardrails).
> - [`be/CLAUDE.md`](../CLAUDE.md) — Quy tắc lập trình chung (giữ nguyên, không ghi đè).
> - [`be/docs/MCP_CLAUDE_GUIDE.md`](MCP_CLAUDE_GUIDE.md) — Đặc tả kiến trúc, hợp đồng MCP Resources/Tools/Prompts & mẫu cấu hình Claude.
> - [`be/docs/AUTHORIZATION_SERVICE.md`](AUTHORIZATION_SERVICE.md) & [`be/docs/RBAC_SYSTEM.md`](RBAC_SYSTEM.md) — Hệ thống phân quyền RBAC theo dự án.
> - [`be/docs/FINANCIAL_CALCULATION.md`](FINANCIAL_CALCULATION.md) — Công thức tài chính, ngân sách và chi phí.

---

## 1. Hướng dẫn sử dụng xuyên suốt nhiều đoạn hội thoại (How to Use Across Conversations)

Kế hoạch này được thiết kế **tự chứa (self-contained)** theo từng giai đoạn (**Phase 0 → Phase 6**). Bạn có thể thực thi liên tục trong một phiên làm việc hoặc **mở đoạn hội thoại mới cho từng Phase** mà không bị mất ngữ cảnh.

### 1.1 Quy trình triển khai theo từng Phase
1. Chọn Phase tiếp theo có trạng thái `[ ] Pending` trong **Bảng theo dõi tiến độ tổng thể (Mục 2)**.
2. Copy toàn bộ khối **Prompt bàn giao sang đoạn hội thoại mới** ở cuối mục của Phase đó và dán vào đoạn hội thoại mới (hoặc chạy tiếp trong phiên hiện tại).
3. Agent thực thi đúng phạm vi file, viết test tự động, chạy các lệnh kiểm chứng (`php artisan test`, `vendor/bin/phpstan analyse`, `npx @modelcontextprotocol/inspector`).
4. Chỉ khi đạt **100% Definition of Done (DoD)** kèm bằng chứng terminal thật, cập nhật trạng thái trong **Bảng theo dõi tiến độ** từ `[ ] Pending` → `[~] In Progress` → `[x] Done` (ghi rõ ngày hoàn thành và ghi chú nếu có thay đổi).

### 1.2 Quy tắc An toàn Tuyệt đối (Strict Safe Guard Rules)
Mọi Agent và lập trình viên thực thi kế hoạch này **BẮT BUỘC** tuân thủ:
1. **Không tự ý xóa file / thư mục**: Không chạy `rm` hoặc xóa file dự án khi chưa có trong kế hoạch và chưa được người dùng xác nhận.
2. **Không phá hủy dữ liệu DB**: Tuyệt đối không chạy `migrate:fresh`, `db:seed` ghi đè dữ liệu thật, `DROP/TRUNCATE`, hoặc `forceDelete()` trên môi trường thật/staging.
3. **Bằng chứng 100% (Evidence-Based)**: Mọi kết luận "PASS" / "Hoàn tất Phase X" bắt buộc kèm output thật từ `php artisan test`, `vendor/bin/phpstan analyse`, hoặc `@modelcontextprotocol/inspector`.
4. **Không sửa `be/CLAUDE.md`**: Giữ nguyên `be/CLAUDE.md` hiện có; chỉ cập nhật `CLAUDE.md` ở root và `be/docs/MCP_*.md` khi chuyển trạng thái triển khai.

---

## 2. Bảng theo dõi tiến độ tổng thể (Master Progress Tracker)

| Phase | Trạng thái | Tên giai đoạn & Phạm vi chính | Đầu ra chính (Key Outputs) | Cổng nghiệm thu (Verification Gate) |
|---|---|---|---|---|
| **Phase 0** | `[x] Done (2026-12-15)` | Pre-flight, Environment & Package Compatibility | Chốt `laravel/mcp` (`^0.4.1`) qua `--dry-run` PASS; cài `be/vendor/` (173 packages); tạo `be/.env.testing` (gitignored); tạo & migrate DB cô lập `bed_crm_testing` (252 migrations, 133 tables); ghi nhận Larastan baseline (169 errors) & PHPUnit baseline (1 passed / 11 failed pre-existing unseeded) | `composer install` PASS, `phpstan --memory-limit=1G` baseline = 169 errors, `migrate --env=testing --force` PASS (exit 0, 252 migrations), `php artisan test --env=testing tests/Feature/VoucherRevertWorkflowTest.php` chạy thành công trên `bed_crm_testing` (1 passed, 11 failed do test cũ giả định DB đã seed) |
| **Phase 1** | `[x] Done (2026-12-15)` | Core MCP Foundation, Auth, RBAC, Dry-Run Sandbox & Audit Layer | Cài `laravel/mcp ^0.4.1`, tạo `be/config/mcp.php`, `be/routes/ai.php`, `ErpMcpServer`, `McpEnabledMiddleware`, `EnsureMcpTokenAbility`, `RateLimiter::for('mcp')`, `McpTokenCommand` (`php artisan mcp:token`), trọn bộ `app/Mcp/Support/` (`McpContext`, `McpAuthorizer`, `McpDryRunSandbox`, `NullNotificationService`, `NullExpoPushService`, `McpAuditLogger`, `McpRedactor`, `McpFieldWhitelist`), `WhoAmITool` (`mcp_whoami`), root `.mcp.json`, và `McpTestCase` + `CoreFoundationTest` | `php artisan test --env=testing tests/Feature/Mcp/CoreFoundationTest.php` PASS (`10 passed, 79 assertions`, exit 0); `vendor/bin/phpstan analyse` PASS (`[OK] No errors`, exit 0) |
| **Phase 2** | `[x] Done (2026-12-15)` | Read-Only MCP Resources & Prompts (5 ERP Domains + Redaction) | 9 MCP Resources (4 static + 5 URI templates `bedcrm://...`), 10 Read Tools (`projects_list`, `projects_get`, `finance_summary_get`, `warehouse_inventory_inspect`, `supplier_contract_inspect`, `equipment_inspect`, `approval_queue_list`, `hr_attendance_inspect`, `hr_kpi_inspect`, `activity_log_query`), 4 MCP Prompts, zero-write-on-read `Supplier` & `MaterialInventory` queries, strict `McpRedactor` & `AuthorizationService` RBAC, `ReadResourcesTest.php` | `php artisan test --env=testing tests/Feature/Mcp/ReadResourcesTest.php` PASS (`9 passed, 230 assertions`); `tests/Feature/Mcp/` PASS (`19 passed, 309 assertions`); `phpstan analyse app/Mcp` PASS (`[OK] No errors`); `@modelcontextprotocol/inspector --cli` + stdio JSON-RPC liệt kê đủ 9 Resources (4 static + 5 templates), 11 Tools, 4 Prompts (exit 0) |
| **Phase 3** | `[x] Done (2026-12-15)` | Write Tools Batch 1: Projects & Execution | Thin `MonthlyPlanService`, 8 Projects & Execution Write Tools (`project_create_draft`, `project_update`, `wbs_task_upsert`, `wbs_task_delete`, `construction_log_create`, `defect_upsert`, `project_risk_upsert`, `monthly_plan_upsert`) đăng ký trong `ErpMcpServer` (tổng 19 tools; nâng `$defaultPaginationLength = 100`), `dry_run` rollback + chặn `DefectObserver` push + cảnh báo `>= 99.9%` `AcceptanceService::pushFromTask()`, `McpFieldWhitelist` + `mcp_audit`, và `ProjectsWriteToolsTest.php` | `php artisan test --env=testing tests/Feature/Mcp/ProjectsWriteToolsTest.php` PASS (`8 passed, 243 assertions`); `tests/Feature/Mcp/` PASS (`27 passed, 553 assertions`); `phpstan analyse app/Mcp app/Services/MonthlyPlanService.php` PASS (`[OK] No errors`); `@modelcontextprotocol/inspector --cli ... --method tools/list` liệt kê đủ 19 tools (exit 0) |
| **Phase 4** | `[x] Done (2026-12-15)` | Write Tools Batch 2: Finance, Costs, Budgets & Procurement | Thin `AdditionalCostService`, 5 Finance Write Tools (`cost_draft_upsert`, `cost_draft_delete`, `budget_draft_upsert`, `additional_cost_draft_upsert`, `project_payment_draft_upsert`) + 5 Procurement Write Tools (`material_bill_draft_upsert`, `material_transaction_draft`, `supplier_upsert`, `subcontractor_payment_draft`, `equipment_allocation_draft`) đăng ký trong `ErpMcpServer` (tổng 29 tools), 100% `draft`-first, `CostObserver::deleted` cascade preview, fix cột `SupplierService::upsert()`, và `FinanceProcurementWriteToolsTest.php` | `php artisan test --env=testing tests/Feature/Mcp/FinanceProcurementWriteToolsTest.php` PASS (`8 passed, 307 assertions`); `tests/Feature/Mcp/` PASS (`35 passed, 861 assertions`); `phpstan analyse app/Mcp app/Services/MonthlyPlanService.php app/Services/AdditionalCostService.php` PASS (`[OK] No errors`); `@modelcontextprotocol/inspector --cli ... --method tools/list` liệt kê đủ 29 tools (exit 0) |
| **Phase 5** | `[x] Done (2026-12-15)` | Approval Workflow Tools & Attachment Linking | `ApprovalPermissionMap` (phủ đủ 36/36 `approve`, 35/35 `reject`, 27/27 `revert`, zero diff với `ApprovalActionService`, 422 cho `$type`/action lạ), 6 tools đăng ký trong `ErpMcpServer` (tổng 35 tools: `approval_submit`, `approval_transition` + `request()` bridge + `confirmed_by_human`, `acceptance_action`, `change_request_upsert`, `change_request_transition`, `attachment_link_existing`), và `ApprovalsAndAttachmentsTest.php` | `php artisan test --env=testing tests/Feature/Mcp/ApprovalsAndAttachmentsTest.php` PASS (`10 passed`); full MCP suite PASS (`51 passed, 1426 assertions`); `vendor/bin/phpstan analyse` PASS (`[OK] No errors`) |
| **Phase 6** | `[x] Done (2026-12-15)` | E2E QA, Security Hardening, Claude Client Verification & Production Deploy | `SecurityHardeningTest.php` (rate limit `429`, mass-assignment blocked, redaction audit, token hygiene, `forceDelete` absent, clean `stdio` JSON-RPC); full MCP suite + Larastan + `config:cache`/`route:cache`; `@modelcontextprotocol/inspector` CLI verified trên cả `stdio` (35 tools, 9 resources, 4 prompts) & Streamable HTTP (`35 tools`, `mcp_whoami`); read-only deploy readiness audit (`composer.json`, `deploy.yml`, `routes/console.php` warning); cập nhật `CLAUDE.md` & `MCP_CLAUDE_GUIDE.md` sang Live (100% parity) | `tests/Feature/Mcp/` PASS (`51 passed, 1426 assertions`, `SecurityHardeningTest`: `6 passed, 355 assertions`); Larastan `[OK] No errors`; `config:cache` & `route:cache` PASS; Inspector CLI `stdio` & HTTP PASS *(Claude Code/Desktop GUI smoke test sẵn sàng để user tự kiểm thử; VPS Nginx `/mcp` chờ user duyệt SSH)* |

---

## 3. Kiến trúc tổng thể & Quyết định xuyên suốt (Architecture & Cross-Cutting Decisions)

### 3.1 Lựa chọn Package MCP (Primary vs Fallback)
Môi trường đã xác minh trong `be/composer.json` & `be/composer.lock`:
- PHP `^8.2` (local CLI `8.4.10`, Composer `2.8.10`), `laravel/framework: ^11.1` (khóa `v11.46.1`), `laravel/sanctum: ^4.0`, `phpunit/phpunit: ^11.0`, `larastan/larastan: ^2.8`, `roave/security-advisories: dev-latest`.
- **Lựa chọn ưu tiên (Primary): `laravel/mcp`** (Official Laravel MCP package):
  - Lệnh cài dự kiến: `cd be && composer require laravel/mcp` → `php artisan vendor:publish --tag=ai-routes` (tạo `be/routes/ai.php`) → `php artisan make:mcp-server ErpMcpServer`.
  - Hỗ trợ song song `Mcp::local('bed-crm', ErpMcpServer::class)` (`stdio`) và `Mcp::web('/mcp', ErpMcpServer::class)->middleware([...])` (Streamable HTTP).
  - **Rủi ro cần kiểm ở Phase 0**: `laravel/mcp` kéo theo `illuminate/json-schema`; cần chạy `composer require laravel/mcp --dry-run` để kiểm tra xung đột với `laravel/framework v11.46.1` và `roave/security-advisories: dev-latest`.
- **Lựa chọn dự phòng (Fallback): `php-mcp/laravel:^3.0`**:
  - Chỉ kích hoạt nếu `laravel/mcp --dry-run` thất bại do xung đột phiên bản Laravel 11.
  - Lệnh cài: `cd be && composer require php-mcp/laravel:^3.0 -W` (hỗ trợ PHP `>=8.1`, Laravel `^11.0`, attribute-based discovery, `stdio` + HTTP/SSE).
  - **Quy tắc kiến trúc**: Tách toàn bộ nghiệp vụ vào `be/app/Mcp/Support/` và `be/app/Services/` sao cho tầng adapter MCP mỏng nhất có thể — dù dùng `laravel/mcp` hay `php-mcp/laravel`, toàn bộ logic auth, RBAC, dry-run, redaction và audit giữ nguyên 100%.

### 3.2 Cấu trúc thư mục chuẩn dưới `be/app/Mcp/`
```text
be/
├── config/
│   └── mcp.php                          # Cấu hình MCP flags, allowlists, rate limits
├── routes/
│   └── ai.php                           # Đăng ký Mcp::local('bed-crm') & Mcp::web('/mcp')
├── app/
│   ├── Console/Commands/
│   │   └── McpTokenCommand.php          # php artisan mcp:token (tạo/thu hồi Sanctum token scoped)
│   ├── Http/Middleware/
│   │   └── McpEnabledMiddleware.php     # Chặn /mcp khi MCP_ENABLED=false
│   └── Mcp/
│       ├── Servers/
│       │   └── ErpMcpServer.php         # Entrypoint MCP Server (đăng ký Resources, Tools, Prompts)
│       ├── Support/
│       │   ├── McpContext.php           # Resolve actor (stdio vs Sanctum), bind Auth::setUser()
│       │   ├── McpAuthorizer.php        # Check flags + Sanctum abilities + AuthorizationService::can()
│       │   ├── McpDryRunSandbox.php     # Transaction rollback + chặn Push/Reverb/Queue + cascade preview
│       │   ├── NullNotificationService.php  # No-op thay thế NotificationService khi dry-run
│       │   ├── NullExpoPushService.php      # No-op thay thế ExpoPushService khi dry-run
│       │   ├── McpAuditLogger.php       # Ghi activity_logs với log_type = 'mcp_audit'
│       │   ├── McpRedactor.php          # Redact Setting secrets & User PII
│       │   ├── McpFieldWhitelist.php    # Validate + Arr::only() chống Model::unguard()
│       │   └── ApprovalPermissionMap.php    # Map 36 $type của ApprovalActionService → Permissions::*
│       ├── Resources/                   # 9 Read-Only Resources (Phase 2)
│       ├── Prompts/                     # 4 Reusable Prompts (Phase 2)
│       └── Tools/
│           ├── System/                  # mcp_whoami (Phase 1)
│           ├── Read/                    # 10 Read Tools (Phase 2)
│           ├── Projects/                # Write Tools Batch 1 (Phase 3)
│           ├── Finance/                 # Write Tools Batch 2a (Phase 4)
│           ├── Procurement/             # Write Tools Batch 2b (Phase 4)
│           ├── Approvals/               # Approval & Acceptance Tools (Phase 5)
│           └── Attachments/             # attachment_link_existing (Phase 5)
└── tests/Feature/Mcp/
    ├── McpTestCase.php                  # Base test helper (seed permissions, users, Sanctum tokens)
    ├── CoreFoundationTest.php           # Phase 1
    ├── ReadResourcesTest.php            # Phase 2
    ├── ProjectsWriteToolsTest.php       # Phase 3
    ├── FinanceProcurementWriteToolsTest.php # Phase 4
    └── ApprovalsAndAttachmentsTest.php  # Phase 5
```

### 3.3 Dual Transport (`stdio` + Streamable HTTP `/mcp`)
| Tiêu chí | Local `stdio` | Remote Streamable HTTP |
|---|---|---|
| Entrypoint | `php artisan mcp:start bed-crm` (cwd: `be/`) | `POST /mcp` (đăng ký trong `be/routes/ai.php`) |
| Middleware | Không qua HTTP middleware | `['auth:sanctum', 'throttle:mcp', McpEnabledMiddleware::class]` |
| Xác định Actor | `MCP_ACTOR_USER_ID` (bắt buộc tồn tại & active) → `Auth::setUser($user)` | `$request->user('sanctum')` → `Auth::setUser($user)` |
| Lưu ý kỹ thuật | **Cấm tuyệt đối** `echo`/`dump()`/`var_dump()` ra `stdout` (làm hỏng JSON-RPC). Log chỉ ghi `stderr` hoặc `be/storage/logs/laravel.log`. | Khai báo `RateLimiter::for('mcp', ...)` trong `AppServiceProvider::boot()` (mặc định `MCP_RATE_LIMIT=60`/phút theo user ID). |

### 3.4 Sanctum Token Scoping & Expiration
- Hiện trạng `be/config/sanctum.php` đang đặt `'expiration' => null` và `AuthController.php` tạo `$user->createToken('MyApp')` không có abilities.
- **Quyết định**: Không sửa luồng login mobile/SPA hiện có. Tạo lệnh Artisan riêng `php artisan mcp:token` phát hành token có:
  - `expiresAt`: `now()->addMinutes((int) config('mcp.token_expiration_minutes', 10080))` (mặc định 7 ngày, có thể override `--expires=24h`).
  - `abilities` (tối thiểu đặc quyền — Least Privilege):
    - `mcp:read` — Đọc Resources và gọi `list_*` / `get_*` / `*_inspect` Tools.
    - `mcp:write` — Tạo bản ghi `draft` và cập nhật các trường được whitelist (đồng thời đòi `MCP_ALLOW_WRITE=true`).
    - `mcp:approve` — Chuyển trạng thái phê duyệt qua `ApprovalActionService` / `AcceptanceService` / `ChangeRequestService` (đồng thời đòi `MCP_ALLOW_APPROVE=true`).

### 3.5 Thực thi RBAC qua `AuthorizationService::can()`
- **KHÔNG** phụ thuộc vào middleware `CheckPermission` (`be/app/Http/Middleware/CheckPermission.php`) vì `stdio` bỏ qua HTTP middleware và `CheckPermission` có điểm khác biệt (bypass bằng `$user->role === 'admin'` và không kiểm tra wildcard `'*'` trong `project_personnel.permissions`).
- Mọi MCP Resource và Tool **BẮT BUỘC** gọi `McpAuthorizer::authorize($context, string $ability, string $permission, ?Project $project = null)`, trong đó kiểm tra theo thứ tự:
  1. `config('mcp.enabled') === true`.
  2. Nếu `$ability === 'mcp:write'` → `config('mcp.allow_write') === true`.
  3. Nếu `$ability === 'mcp:approve'` → `config('mcp.allow_approve') === true`.
  4. Trên HTTP transport: `$user->tokenCan($ability)` (chặn token thiếu scope hoặc token mobile `MyApp` không có ability `mcp:*`).
  5. Gọi `app(AuthorizationService::class)->can($user, $permission, $project)` — tuân thủ đúng thứ tự bypass của hệ thống (Global admin → `$project === null` → Assigned `ProjectPersonnel` JSON override / PM / Supervisor / Customer → 25 `$globalProjectPermissions`).

### 3.6 Chống Mass-Assignment do `Model::unguard()` toàn cục
- `be/app/Providers/AppServiceProvider.php:28` gọi `Model::unguard()` toàn cục, và toàn bộ backend chỉ có 1 FormRequest (`LoginRequest`).
- **Quyết định**: Mọi MCP Write Tool phải khai báo `McpFieldWhitelist`:
  1. Khai báo JSON Schema chặt chẽ (`additionalProperties: false` hoặc reject unknown keys).
  2. Chạy `Validator::make($input, $rules)` với rules tường minh.
  3. Chỉ trích xuất dữ liệu qua `Arr::only($validated, $allowedFields)` trước khi truyền vào Domain Service.
  4. **Cấm tuyệt đối** nhận các trường nhạy cảm từ client trong tool create/update thông thường: `status` (khi tạo mới luôn ép `draft`), `workflow_status`, `approval_status`, `approved_by`, `approved_at`, `owner`, `is_super_admin`, `total_amount` (khi được tính tự động).

### 3.7 `McpDryRunSandbox` — Cô lập 100% tác dụng phụ (Observers, Reverb, Expo/FCM, Queue)
Kết quả kiểm toán 9 Observers (`be/app/Observers/`) và trait `Approvable` (24 models) cho thấy **4 kênh tác dụng phụ thoát ra ngoài DB transaction**:
1. `Notification::booted()` (`be/app/Models/Notification.php:47`) gọi `broadcast(new NotificationSent($notification))` qua **Reverb WebSocket** ngay khi tạo `Notification`.
2. `NotificationService::createNotification()` và `NotifiesUsers::notifyEvent()` gọi đồng bộ `ExpoPushService::sendNotification()` (HTTP POST tới Expo/FCM).
3. `NotificationService::sendToUsers()` dispatch `App\Jobs\SendNotificationJob`.
4. `FinancialService`, `MaterialBillService`, `ApprovalActionService` gọi trực tiếp `$model->notifyEvent(...)` và `NotificationService` ngoài Observers (và `ApprovalActionService` tự gọi `DB::commit()` rồi mới dispatch notification).

Vì vậy, **`Model::withoutEvents()` đơn thuần là KHÔNG ĐỦ** (và còn làm ẩn kiểm tra cascade). `McpDryRunSandbox::run(callable $operation): array` thực thi theo cơ chế **4 lớp khóa**:
1. Lưu lại instance gốc của `NotificationService` và `ExpoPushService` trong container, bind tạm `NullNotificationService` và `NullExpoPushService` (ghi nhận danh sách notification "dự kiến sẽ gửi" vào mảng bộ nhớ `$capturedNotifications` thay vì gửi thật).
2. Bật `Queue::fake([SendNotificationJob::class])` và `Event::fake([NotificationSent::class])` trong phạm vi thực thi.
3. Mở `DB::beginTransaction()` (các `DB::beginTransaction()`/`DB::commit()` lồng bên trong Domain Service sẽ tự động trở thành SQL `SAVEPOINT` của Laravel, nên `DB::rollBack()` ở lớp ngoài vẫn hoàn tác 100% thay đổi DB!).
4. Trong khối `finally`: luôn gọi `DB::rollBack()`, khôi phục binding gốc của `NotificationService`, `ExpoPushService`, `Queue`, `Event`, và trả về payload chuẩn:
   ```json
   {
     "dry_run": true,
     "committed": false,
     "diff": { "before": {}, "after": {} },
     "side_effects_preview": {
       "notifications_suppressed": 2,
       "cascade_deletes": [],
       "warnings": []
     }
   }
   ```
5. **Cascade Preview cho `CostObserver::deleted`**: Trước khi xóa `Cost`, `McpDryRunSandbox::previewCostDeleteCascade(Cost $cost)` truy vấn sẵn số lượng và ID của `EquipmentPurchase`, `Equipment`, `EquipmentRental`, `EquipmentAllocation` liên kết để đưa vào `side_effects_preview.cascade_deletes`.

### 3.8 `McpAuditLogger` & `McpRedactor`
- **`McpAuditLogger`**: Vì chỉ 7/97 models dùng trait `Auditable`, mọi MCP Write Tool (khi `dry_run === false`) bắt buộc gọi:
  ```php
  ActivityLogService::log(
      action: "mcp:{$toolName}",
      subject: $subjectModel,
      oldValues: $redactor->redactArray($before),
      newValues: $redactor->redactArray([
          'after' => $after,
          'mcp_meta' => [
              'tool' => $toolName,
              'transport' => $context->transport, // 'stdio' | 'http'
              'token_id' => $context->tokenId,
              'args' => $redactor->redactArray($rawArgs),
          ],
      ]),
      description: $summary,
      logType: 'mcp_audit',
      projectId: $projectId
  );
  ```
- **`McpRedactor`**:
  - **`Setting`**: Chỉ trả các key thuộc `config('mcp.public_setting_allowlist')` (`['app_name', 'app_tagline', 'app_logo', 'gemini_model', 'company_name', 'company_address', 'company_phone', 'company_email']`) VÀ chặn tuyệt đối mọi key khớp pattern `/(_api_key|_key|_secret|_password|_token)$/i` (chặn `gemini_api_key`, `openai_api_key`, `smtp_password`).
  - **`User`**: Ngoài `$hidden` (`password`, `remember_token`), luôn loại bỏ `fcm_token`, `kyc_documents`, `provider_id`.

---

## 4. Kế hoạch chi tiết theo từng giai đoạn (Phase 0 → Phase 6)

---

### Phase 0 — Pre-flight, Environment & Package Compatibility Verification

#### 1. Mục tiêu & Phạm vi (Goal & Scope)
- Xác minh khả năng tương thích thực tế giữa `laravel/mcp` (ưu tiên) hoặc `php-mcp/laravel:^3.0` (fallback) với `laravel/framework v11.46.1` và `roave/security-advisories: dev-latest` bằng `--dry-run` (chưa thay đổi `composer.lock`).
- Xác lập baseline của bộ test PHPUnit, Larastan (`be/phpstan.neon`), và chiến lược DB cho PHPUnit (`be/phpunit.xml` đang comment out SQLite `:memory:` và dùng MySQL từ `be/.env`).
- Bổ sung các biến cấu hình MCP an toàn (mặc định tắt & read-only) vào `be/.env.example`.
- Ghi nhận rủi ro lịch trình `migrate:fresh --seed --force` trong `be/routes/console.php` để cô lập môi trường test/staging.

#### 2. Điều kiện tiên quyết (Prerequisites)
- Đang ở nhánh làm việc sạch trên `/Users/macbookpro2020/bed-app-annha`.
- PHP CLI `>= 8.2`, Composer `>= 2.x`, và database testing (MySQL local hoặc SQLite extension) sẵn sàng.

#### 3. Danh sách file tạo mới / chỉnh sửa
| Hành động | Đường dẫn file | Trách nhiệm |
|---|---|---|
| Chỉnh sửa | `be/.env.example` | Thêm block cấu hình MCP mặc định an toàn (`MCP_ENABLED=false`, `MCP_ALLOW_WRITE=false`, `MCP_ALLOW_APPROVE=false`, `MCP_RATE_LIMIT=60`, `MCP_ACTOR_USER_ID=`, `MCP_TOKEN_EXPIRATION_MINUTES=10080`) |
| Chỉnh sửa | `be/docs/MCP_IMPLEMENTATION_PLAN.md` | Cập nhật bảng tiến độ Phase 0 (`[x] Done`) và ghi chú kết quả chọn package (`laravel/mcp` hay `php-mcp/laravel`) |

*(Lưu ý: Phase 0 KHÔNG sửa `be/routes/console.php` và KHÔNG sửa `be/composer.json` trừ khi người dùng duyệt cài luôn ở Phase 1.)*

#### 4. Đặc tả kỹ thuật chi tiết
1. **Kiểm tra tương thích Composer (`--dry-run`)**:
   - Chạy `cd be && composer require laravel/mcp --dry-run`.
   - Nếu thành công (exit code 0, không xung đột `illuminate/json-schema` hay `roave/security-advisories`), chốt **Option A (`laravel/mcp`)**.
   - Nếu xung đột, chạy `cd be && composer require php-mcp/laravel:^3.0 -W --dry-run` và chốt **Option B (`php-mcp/laravel:^3.0`)**.
2. **Chiến lược Database cho PHPUnit**:
   - Kiểm tra `be/phpunit.xml`: hiện tại `DB_CONNECTION=sqlite` và `DB_DATABASE=:memory:` đang bị comment.
   - Kiểm tra xem `be/.env` (hoặc `be/.env.testing`) đang trỏ tới DB MySQL nào. **Tuyệt đối không chạy `RefreshDatabase` trên DB production/dữ liệu thật** — khuyến nghị tạo DB riêng `bed_crm_testing` trong `be/.env.testing` (gitignored) vì 252 migrations của dự án dùng cú pháp MySQL đặc thù (JSON, ENUM, FK constraints).
3. **Nhận diện Demo-Reset Schedule (`be/routes/console.php`)**:
   - File `be/routes/console.php` có dòng `Schedule::command('migrate:fresh --seed --force')->dailyAt('00:00');`.
   - Ghi chú rõ cho team vận hành: khi triển khai lên Production thật, **phải đảm bảo cron này được tắt/bảo vệ theo `APP_ENV=demo`**, nếu không mọi `personal_access_tokens` (MCP Sanctum token) và `activity_logs` sẽ bị xóa sạch lúc 00:00 hàng ngày!
4. **Cấu hình `be/.env.example`**:
   ```dotenv
   # MCP Server Configuration
   MCP_ENABLED=false
   MCP_ALLOW_WRITE=false
   MCP_ALLOW_APPROVE=false
   MCP_RATE_LIMIT=60
   MCP_ACTOR_USER_ID=
   MCP_TOKEN_EXPIRATION_MINUTES=10080
   ```

#### 5. Test Matrix & Lệnh kiểm chứng
```bash
# 1. Kiểm tra tương thích package (không ghi file)
cd be && composer require laravel/mcp --dry-run
# (Chỉ chạy lệnh dưới nếu lệnh trên xung đột)
cd be && composer require php-mcp/laravel:^3.0 -W --dry-run

# 2. Kiểm tra PHP/Composer version và extension pdo_mysql / pdo_sqlite
php -v && composer -V && php -m | grep -E "pdo_mysql|pdo_sqlite"

# 3. Baseline Larastan (ghi nhận số lỗi hiện có trước khi thêm code MCP)
cd be && vendor/bin/phpstan analyse

# 4. Baseline PHPUnit (chỉ chạy sau khi xác nhận DB test cô lập)
cd be && php artisan test tests/Feature/VoucherRevertWorkflowTest.php
```
- **Kết quả kỳ vọng**: Biết chắc chắn package MCP nào cài được sạch sẽ; có kết quả baseline Larastan & PHPUnit; `be/.env.example` đã có đủ 6 biến `MCP_*`.

#### 6. Definition of Done (DoD) & Prompt bàn giao
**DoD**:
- [x] Đã chạy `--dry-run` và chốt chính thức 1 package (`laravel/mcp` `^0.4.1`).
- [x] Đã xác định môi trường DB testing an toàn (không ảnh hưởng DB thật) — *`be/.env.testing` (gitignored) trỏ tới `127.0.0.1:3306` / `bed_crm_testing`; đã tạo DB cô lập `bed_crm_testing` và chạy `php artisan migrate --env=testing --force` (exit code 0, 252 migrations, 133 tables)*.
- [x] Đã bổ sung 6 biến `MCP_*` vào `be/.env.example`.
- [x] Đã ghi nhận kết quả baseline Larastan & PHPUnit và cập nhật trạng thái Phase 0 trong `be/docs/MCP_IMPLEMENTATION_PLAN.md` — *Larastan baseline = `169 errors` (level 1, `--memory-limit=1G`); PHPUnit baseline trên `bed_crm_testing` = `1 passed (9 assertions), 11 failed` (exit code 2, do test cũ dùng `DatabaseTransactions` giả định DB đã seed sẵn `Project` và super-admin `User`)*.

#### Kết quả thực thi Phase 0 (2026-12-15)
- **Package MCP (Chốt Option A — `laravel/mcp` `^0.4.1`)**: `cd be && composer require laravel/mcp --dry-run` trả về **exit code 0** (`Lock file operations: 2 installs, 0 updates, 0 removals`: `illuminate/json-schema v12.40.2`, `laravel/mcp v0.4.1`), không xung đột với `laravel/framework v11.46.1` và `roave/security-advisories dev-latest`. Không cần fallback sang `php-mcp/laravel`.
- **Môi trường PHP / Composer / Extensions**: `PHP 8.4.10 (cli)` (Homebrew), `Composer 2.8.10`, cả 2 extension `pdo_mysql` và `pdo_sqlite` đều đã cài đặt.
- **Cài đặt `be/vendor/` (`composer install`)**: **PASS (exit code 0)** — `173 installs, 0 updates, 0 removals`, `php artisan package:discover` hoàn tất 13 packages. *(Lưu ý môi trường: `composer install` mặc định bị lỗi exit code 100 `Could not authenticate against github.com` do token OAuth toàn cục cũ không hợp lệ theo `composer diagnose`; đã chạy thành công với `COMPOSER_HOME=/tmp/composer-clean COMPOSER_CACHE_DIR=/Users/macbookpro2020/Library/Caches/composer` mà không sửa config toàn cục của user. Khuyến nghị user chạy `composer config --global --unset github-oauth.github.com` để dọn token cũ.)*
- **Cập nhật `be/.env.example` & Tạo `be/.env.testing`**:
  - `be/.env.example`: Đã thêm 6 biến mặc định an toàn (`MCP_ENABLED=false`, `MCP_ALLOW_WRITE=false`, `MCP_ALLOW_APPROVE=false`, `MCP_RATE_LIMIT=60`, `MCP_ACTOR_USER_ID=`, `MCP_TOKEN_EXPIRATION_MINUTES=10080`).
  - `be/.env.testing`: Đã tạo dựa trên `be/.env.example` với `APP_ENV=testing`, `APP_KEY` mới sinh, `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, `DB_PORT=3306`, `DB_DATABASE=bed_crm_testing`, `DB_USERNAME=root`, `DB_PASSWORD=`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, `SESSION_DRIVER=array` và 6 biến `MCP_*` mặc định an toàn. Đã xác minh gitignored qua `git check-ignore -v be/.env.testing` → `be/.gitignore:11:.env.*` (exit code 0).
- **Baseline Larastan (`vendor/bin/phpstan analyse`, `be/phpstan.neon` level 1 trên `app/`)**:
  - Chạy mặc định (`128M` PHP memory limit): **exit code 1** — crash OOM (`Allowed memory size of 134217728 bytes exhausted`).
  - Chạy với `--memory-limit=1G --no-progress`: **exit code 1**, ghi nhận **`[ERROR] Found 169 errors`** pre-existing trong codebase `app/` hiện có (chủ yếu do relation `roles` trên `User`, `PettyCashTransaction`, `Kpi`, v.v.). Ở Phase 1–6, chạy Larastan với `--memory-limit=1G` và đảm bảo **0 lỗi** trên toàn bộ code MCP mới (`app/Mcp`, `app/Console/Commands/McpTokenCommand.php`, `app/Http/Middleware/McpEnabledMiddleware.php`).
- **Khởi tạo DB testing cô lập `bed_crm_testing` & Baseline PHPUnit**:
  - **Tạo DB cô lập** (qua PHP PDO trên `127.0.0.1:3306`, `CREATE DATABASE IF NOT EXISTS bed_crm_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci`): **PASS (exit code 0)** — `CREATE_DATABASE_OK=bed_crm_testing`.
  - **Xác minh config `--env=testing`**: `php artisan config:show` xác nhận `database.default = mysql`, `database.connections.mysql.host = 127.0.0.1`, `database.connections.mysql.database = bed_crm_testing` (không có `bootstrap/cache/config.php`).
  - **Migrate DB cô lập** (`cd be && php artisan migrate --env=testing --force`): **PASS (exit code 0, Duration: 14s)** — chạy sạch toàn bộ **`252` migrations** (`MIGRATIONS_COUNT=252`, `TABLES_COUNT=133` trong `bed_crm_testing`).
  - **Baseline PHPUnit** (`cd be && php artisan test --env=testing tests/Feature/VoucherRevertWorkflowTest.php`): **exit code 2 (Duration: 0.52s)** — **`Tests: 11 failed, 1 passed (9 assertions)`**.
    - `1 passed`: `warehouse material bill approval updates supplier paid and clears ...` (tự tạo dữ liệu trong test, xác nhận kết nối `bed_crm_testing` + `DatabaseTransactions` hoạt động đúng).
    - `11 failed` (pre-existing trên DB sạch chưa seed): 9 test lỗi `ModelNotFoundException: No query results for model [App\Models\Project]` (gọi `Project::firstOrFail()`), 2 test lỗi phân quyền (`Chỉ Ban điều hành hoặc quản trị viên mới có thể duyệt hiệu chỉnh về nháp.` / `Chỉ Ban điều hành mới có quyền duyệt hiệu chỉnh phiếu lương về nháp.` vì `User::first() ?? User::factory()->create()` trên DB trống tạo user thường không có quyền super-admin/management).
    - **Hệ quả cho Phase 1–6**: `be/tests/Feature/Mcp/McpTestCase.php` bắt buộc phải **self-contained** (tự tạo `User`, `Role`, `Permission`, `Project`, Sanctum token bên trong `DatabaseTransactions`, không phụ thuộc dữ liệu seed sẵn).

**Prompt bàn giao copy-paste sang đoạn hội thoại mới (Phase 0)**:
> Hãy thực thi **Phase 0** theo đúng kế hoạch trong `/Users/macbookpro2020/bed-app-annha/be/docs/MCP_IMPLEMENTATION_PLAN.md` (đọc thêm `CLAUDE.md` và `be/docs/MCP_CLAUDE_GUIDE.md` để nắm guardrails).
> Nhiệm vụ:
> 1. Chạy `composer require laravel/mcp --dry-run` trong `be/` (nếu xung đột thì thử `php-mcp/laravel:^3.0 -W --dry-run`) để chốt package MCP.
> 2. Kiểm tra môi trường DB testing cho PHPUnit (`be/phpunit.xml`), chạy baseline `vendor/bin/phpstan analyse` và 1 test mẫu (tuyệt đối không chạy `migrate:fresh` trên DB thật).
> 3. Thêm 6 biến `MCP_*` mặc định an toàn vào `be/.env.example`.
> 4. Báo cáo bằng chứng terminal thật và cập nhật trạng thái Phase 0 thành `[x] Done` trong `be/docs/MCP_IMPLEMENTATION_PLAN.md`.

---

### Phase 1 — Core MCP Foundation, Auth, RBAC, Dry-Run Sandbox & Audit Layer

#### 1. Mục tiêu & Phạm vi (Goal & Scope)
- Cài đặt package MCP đã chốt ở Phase 0, đăng ký Dual Transport (`stdio` + Streamable HTTP `/mcp`), cấu hình `RateLimiter::for('mcp')`.
- Xây dựng trọn bộ tầng lõi bảo mật & hạ tầng dưới `be/app/Mcp/Support/`: `McpContext`, `McpAuthorizer`, `McpDryRunSandbox`, `NullNotificationService`, `NullExpoPushService`, `McpAuditLogger`, `McpRedactor`, `McpFieldWhitelist`.
- Xây dựng lệnh `php artisan mcp:token` phát hành/thu hồi Sanctum token có `expiresAt` và abilities (`mcp:read`, `mcp:write`, `mcp:approve`).
- Tạo file `.mcp.json` ở root repo (env placeholders only) và 1 tool chẩn đoán `mcp_whoami` để kiểm chứng toàn bộ pipeline Auth + RBAC + Redaction.

#### 2. Điều kiện tiên quyết (Prerequisites)
- Phase 0 đã `[x] Done` và đã chốt package MCP.

#### 3. Danh sách file tạo mới / chỉnh sửa
| Hành động | Đường dẫn file | Trách nhiệm |
|---|---|---|
| Chỉnh sửa | `be/composer.json`, `be/composer.lock` | Cài package MCP (`laravel/mcp` hoặc fallback `php-mcp/laravel`) |
| Tạo mới | `be/config/mcp.php` | Đọc env flags (`enabled`, `allow_write`, `allow_approve`, `rate_limit`, `actor_user_id`, `token_expiration_minutes`), `public_setting_allowlist`, `redacted_setting_patterns`, `redacted_user_fields` |
| Tạo mới | `be/routes/ai.php` | Đăng ký `Mcp::local('bed-crm', ErpMcpServer::class)` và `Mcp::web('/mcp', ErpMcpServer::class)->middleware(['auth:sanctum', 'throttle:mcp', McpEnabledMiddleware::class])` |
| Chỉnh sửa | `be/app/Providers/AppServiceProvider.php` | Thêm `RateLimiter::for('mcp', ...)` trong `boot()` (giữ nguyên `Model::unguard()` và 9 Observers) |
| Tạo mới | `be/app/Http/Middleware/McpEnabledMiddleware.php` | Trả về `403 JSON` nếu `!config('mcp.enabled')` |
| Tạo mới | `be/app/Console/Commands/McpTokenCommand.php` | Lệnh `php artisan mcp:token` tạo/liệt kê/thu hồi Sanctum token scoped & có hạn |
| Tạo mới | `be/app/Mcp/Servers/ErpMcpServer.php` | MCP Server chính (metadata: name `bed-crm`, version `1.0.0`, đăng ký Tools/Resources/Prompts) |
| Tạo mới | `be/app/Mcp/Support/McpContext.php` | Resolve `User`, transport (`stdio`/`http`), `tokenId`; gọi `Auth::setUser($user)` |
| Tạo mới | `be/app/Mcp/Support/McpAuthorizer.php` | Enforce `MCP_ENABLED`, `MCP_ALLOW_WRITE`, `MCP_ALLOW_APPROVE`, Sanctum `tokenCan()`, và `AuthorizationService::can($user, $permission, $project)` |
| Tạo mới | `be/app/Mcp/Support/NullNotificationService.php` | Kế thừa `NotificationService`, override toàn bộ phương thức gửi push/tạo notification thành no-op có ghi log bộ nhớ |
| Tạo mới | `be/app/Mcp/Support/NullExpoPushService.php` | Kế thừa `ExpoPushService`, override `sendNotification()` thành no-op có ghi log bộ nhớ |
| Tạo mới | `be/app/Mcp/Support/McpDryRunSandbox.php` | `run(callable $fn)` với `DB::beginTransaction/rollBack` + bind Null services + `Queue::fake([SendNotificationJob::class])` + `Event::fake([NotificationSent::class])` + `previewCostDeleteCascade(Cost $cost)` |
| Tạo mới | `be/app/Mcp/Support/McpAuditLogger.php` | Ghi `ActivityLogService::log()` với `log_type = 'mcp_audit'` + redact args |
| Tạo mới | `be/app/Mcp/Support/McpRedactor.php` | Allowlist/blocklist cho `Setting` và field stripping cho `User` (`fcm_token`, `kyc_documents`, `provider_id`, `password`, `remember_token`) |
| Tạo mới | `be/app/Mcp/Support/McpFieldWhitelist.php` | `validateAndFilter(array $input, array $rules, array $allowedFields): array` chống `Model::unguard()` |
| Tạo mới | `be/app/Mcp/Tools/System/WhoAmITool.php` | Tool `mcp_whoami` trả thông tin actor đã redact, transport, token abilities, và danh sách quyền global |
| Tạo mới | `.mcp.json` (root repo) | Cấu hình `bed-crm-local` (`stdio`) và `bed-crm-remote` (`http`) dùng biến môi trường `${...}` |
| Tạo mới | `be/tests/Feature/Mcp/McpTestCase.php` | Base test helper tạo user, gán role/permission, tạo Sanctum token với abilities |
| Tạo mới | `be/tests/Feature/Mcp/CoreFoundationTest.php` | Bộ test cho toàn bộ lõi Phase 1 |

#### 4. Đặc tả kỹ thuật chi tiết
1. **`McpContext::resolve(string $transport = 'http'): self`**:
   - Nếu `http`: lấy `$user = request()->user('sanctum')`; nếu null → ném `McpUnauthorizedException` (401). Lấy `$tokenId = $user->currentAccessToken()?->id`.
   - Nếu `stdio`: lấy `$userId = (int) config('mcp.actor_user_id')`; nếu `<= 0` hoặc `User::find($userId)` null → ném `McpUnauthorizedException("MCP_ACTOR_USER_ID không hợp lệ")`.
   - Bắt buộc gọi `Auth::setUser($user)` để `ActivityLogService::log()` và `Auditable` nhận diện đúng actor.
2. **`McpAuthorizer::authorize(McpContext $ctx, string $ability, ?string $permission = null, ?Project $project = null): void`**:
   - Kiểm tra `config('mcp.enabled')` → false thì ném `McpForbiddenException`.
   - Nếu `$ability === 'mcp:write'` và `!config('mcp.allow_write')` → ném `McpForbiddenException`.
   - Nếu `$ability === 'mcp:approve'` và `!config('mcp.allow_approve')` → ném `McpForbiddenException`.
   - Nếu `$ctx->transport === 'http'`: kiểm tra `$ctx->user->tokenCan($ability)` → false thì ném `McpForbiddenException`.
   - Nếu `$permission !== null`: kiểm tra `app(AuthorizationService::class)->can($ctx->user, $permission, $project)` → false thì ném `McpForbiddenException`.
3. **`McpTokenCommand` (`php artisan mcp:token`)**:
   - Signature: `mcp:token {user_id : ID của User} {--abilities=mcp:read : Danh sách abilities phân cách bằng dấu phẩy (mcp:read,mcp:write,mcp:approve)} {--expires= : Thời hạn (vd: 7d, 24h, 60m; mặc định từ config)} {--name=mcp-client : Tên token} {--revoke-all : Thu hồi toàn bộ MCP token của user}`
   - Validate abilities chỉ nằm trong `['mcp:read', 'mcp:write', 'mcp:approve']`.
   - Gọi `$user->createToken($name, $abilities, $expiresAt)->plainTextToken` và in ra console đúng 1 lần kèm cảnh báo bảo mật.
4. **`RateLimiter::for('mcp')` trong `AppServiceProvider::boot()`**:
   ```php
   RateLimiter::for('mcp', function (Request $request) {
       $limit = (int) config('mcp.rate_limit', 60);
       return Limit::perMinute($limit)->by($request->user()?->id ?: $request->ip());
   });
   ```
5. **`McpDryRunSandbox::run(callable $callback)`**:
   - Đảm bảo trong `finally` luôn restore `app()->instance(NotificationService::class, $originalNotification)` và `app()->instance(ExpoPushService::class, $originalExpo)`, reset `Queue`/`Event` faker, và `DB::rollBack()`.
   - Kiểm chứng: gọi thử một mutation kích hoạt `CostObserver` trong sandbox → số dòng DB không đổi, `Notification::count()` không đổi, 0 `SendNotificationJob` dispatched, 0 `NotificationSent` broadcast, 0 HTTP call tới Expo.

#### 5. Test Matrix & Lệnh kiểm chứng
Các test case bắt buộc trong `be/tests/Feature/Mcp/CoreFoundationTest.php`:
- `test_mcp_http_rejects_when_disabled`: `MCP_ENABLED=false` → trả 403.
- `test_mcp_http_rejects_unauthenticated_and_expired_token`: thiếu token / token hết hạn → trả 401.
- `test_mcp_http_rejects_token_without_required_ability`: token chỉ có `mcp:read` gọi action `mcp:write` hoặc token mobile `MyApp` không có ability `mcp:*` → trả 403.
- `test_mcp_authorizer_enforces_project_scoped_rbac`: user không được gán vào project và permission không thuộc `$globalProjectPermissions` → trả 403; user có `ProjectPersonnel.permissions` JSON override → PASS.
- `test_mcp_token_artisan_command_creates_scoped_expiring_token`: chạy `artisan('mcp:token', ...)` → DB `personal_access_tokens` có đúng `abilities` và `expires_at != null`.
- `test_mcp_dry_run_sandbox_rolls_back_db_and_suppresses_notifications`: tạo/cập nhật `Cost` trong `McpDryRunSandbox::run()` → DB không đổi, 0 `SendNotificationJob`, 0 `NotificationSent`, 0 `ExpoPushService` call, trả về `notifications_suppressed > 0`.
- `test_mcp_redactor_strips_setting_secrets_and_user_pii`: kiểm chứng `gemini_api_key`, `openai_api_key`, `smtp_password`, `fcm_token`, `kyc_documents`, `provider_id` bị loại bỏ 100%.
- `test_mcp_field_whitelist_blocks_unguarded_mass_assignment`: truyền `status => 'approved'`, `owner => true` → bị loại bỏ / báo lỗi validation.
- `test_mcp_audit_logger_writes_mcp_audit_record`: gọi `McpAuditLogger::record(...)` → `assertDatabaseHas('activity_logs', ['log_type' => 'mcp_audit', 'action' => 'mcp:...'])` với actor đúng và args đã redact.

```bash
cd be && php artisan test tests/Feature/Mcp/CoreFoundationTest.php
cd be && vendor/bin/phpstan analyse app/Mcp app/Console/Commands/McpTokenCommand.php app/Http/Middleware/McpEnabledMiddleware.php
```

#### 6. Definition of Done (DoD) & Prompt bàn giao
**DoD**:
- [x] Package MCP cài đặt sạch, `be/routes/ai.php`, `be/config/mcp.php`, `.mcp.json` hoạt động.
- [x] `php artisan mcp:token` tạo được token có expiry & abilities.
- [x] Toàn bộ 9 test case trong `CoreFoundationTest.php` PASS (+ `mcp_whoami` smoke test = 10/10 PASS).
- [x] `vendor/bin/phpstan analyse` báo 0 lỗi cho code mới.
- [x] Cập nhật trạng thái Phase 1 thành `[x] Done` trong `be/docs/MCP_IMPLEMENTATION_PLAN.md`.

#### Kết quả thực thi Phase 1 (2026-12-15)
- **Package & Routes**: Đã cài `laravel/mcp` `^0.4.1` (`illuminate/json-schema v12.40.2`, `laravel/mcp v0.4.1`); cấu hình `be/config/mcp.php`, `be/routes/ai.php` (`Mcp::local('bed-crm')` & `Mcp::web('/mcp')` với chuỗi middleware `McpEnabledMiddleware`, `auth:sanctum`, `EnsureMcpTokenAbility`, `throttle:mcp`), `RateLimiter::for('mcp')` trong `be/app/Providers/AppServiceProvider.php`, và `.mcp.json` tại root (chỉ dùng `${...}` env placeholders).
  - `php artisan route:list --env=testing --path=mcp -v` → **exit code 0** (`GET|HEAD mcp` & `POST mcp` gắn đầy đủ middleware).
  - `php artisan list mcp` → **exit code 0** (`mcp:inspector`, `mcp:start`, `mcp:token`).
- **Core Support & Tool**: Đã triển khai `ErpMcpServer`, `McpContext`, `McpAuthorizer`, `McpDryRunSandbox` (+ `previewCostDeleteCascade`), `NullNotificationService`, `NullExpoPushService`, `McpAuditLogger`, `McpRedactor`, `McpFieldWhitelist`, `McpUnauthorizedException`, `McpForbiddenException`, `McpTokenCommand`, và `WhoAmITool` (`mcp_whoami`).
- **Self-Contained Test Suite (`be/tests/Feature/Mcp/McpTestCase.php` & `be/tests/Feature/Mcp/CoreFoundationTest.php`)**:
  - Lệnh: `cd be && php artisan test --env=testing tests/Feature/Mcp/CoreFoundationTest.php`
  - Kết quả: **PASS (exit code 0, Duration: 0.53s) — `Tests: 10 passed (79 assertions)`** (bao phủ đầy đủ 9 test case bắt buộc + `test_mcp_whoami_tool_returns_redacted_actor_and_capabilities`, 100% self-contained với `DatabaseTransactions` trên `bed_crm_testing`).
- **Larastan Static Analysis**:
  - Lệnh: `cd be && vendor/bin/phpstan analyse app/Mcp app/Console/Commands/McpTokenCommand.php app/Http/Middleware/McpEnabledMiddleware.php --memory-limit=1G --no-progress`
  - Kết quả: **PASS (exit code 0) — `[OK] No errors`**.

**Prompt bàn giao copy-paste sang đoạn hội thoại mới (Phase 1)**:
> Hãy thực thi **Phase 1 — Core MCP Foundation, Auth, RBAC, Dry-Run Sandbox & Audit Layer** theo đúng đặc tả trong `/Users/macbookpro2020/bed-app-annha/be/docs/MCP_IMPLEMENTATION_PLAN.md` (và tuân thủ `CLAUDE.md` + `be/docs/MCP_CLAUDE_GUIDE.md`).
> Yêu cầu:
> 1. Cài package MCP đã chốt ở Phase 0, tạo `be/config/mcp.php`, `be/routes/ai.php`, `ErpMcpServer`, `McpEnabledMiddleware`, `RateLimiter::for('mcp')`, `McpTokenCommand`, và root `.mcp.json` (chỉ dùng env placeholders).
> 2. Triển khai trọn bộ `be/app/Mcp/Support/` (`McpContext`, `McpAuthorizer`, `McpDryRunSandbox`, `NullNotificationService`, `NullExpoPushService`, `McpAuditLogger`, `McpRedactor`, `McpFieldWhitelist`) và `WhoAmITool`.
> 3. Viết và chạy `be/tests/Feature/Mcp/CoreFoundationTest.php` + `vendor/bin/phpstan analyse`, đính kèm bằng chứng terminal thật, rồi cập nhật Phase 1 thành `[x] Done` trong `be/docs/MCP_IMPLEMENTATION_PLAN.md`.

---

### Phase 2 — Read-Only MCP Resources & Prompts (All 5 ERP Domains + Redaction)

#### 1. Mục tiêu & Phạm vi (Goal & Scope)
- Triển khai đầy đủ **9 MCP Resources** (read-only) bao phủ cả 5 miền nghiệp vụ ERP theo đúng URI contract trong `be/docs/MCP_CLAUDE_GUIDE.md`.
- Triển khai **10 Read Tools** (hỗ trợ lọc, phân trang, tìm kiếm có tham số) và **4 MCP Prompts** tái sử dụng.
- Đảm bảo **100% Read-Only (zero DB writes on read)** — đặc biệt tránh gọi `SupplierService::getSuppliers()` vì method này gọi `$s->recalculateFinancials()` gây ghi DB khi đọc.
- Áp dụng triệt để `AuthorizationService::can()` theo dự án và `McpRedactor` cho `User` & `Setting`.

#### 2. Điều kiện tiên quyết (Prerequisites)
- Phase 1 đã `[x] Done` (`CoreFoundationTest.php` PASS).

#### 3. Danh sách file tạo mới / chỉnh sửa
| Hành động | Đường dẫn file | Trách nhiệm |
|---|---|---|
| Tạo mới | `be/app/Mcp/Resources/ProjectsResource.php` | `bedcrm://projects` |
| Tạo mới | `be/app/Mcp/Resources/ProjectWbsResource.php` | `bedcrm://projects/{id}/wbs` |
| Tạo mới | `be/app/Mcp/Resources/ProjectLogsResource.php` | `bedcrm://projects/{id}/logs` |
| Tạo mới | `be/app/Mcp/Resources/ProjectFinanceResource.php` | `bedcrm://projects/{id}/finance` |
| Tạo mới | `be/app/Mcp/Resources/ProjectProcurementResource.php` | `bedcrm://projects/{id}/procurement` |
| Tạo mới | `be/app/Mcp/Resources/PendingApprovalsResource.php` | `bedcrm://approvals/pending` |
| Tạo mới | `be/app/Mcp/Resources/HrDirectoryResource.php` | `bedcrm://hr/directory` (redact `User`, gate `Payroll` theo `Permissions::HR_SALARY_VIEW`) |
| Tạo mới | `be/app/Mcp/Resources/PublicSettingsResource.php` | `bedcrm://settings/public` (allowlist 100%) |
| Tạo mới | `be/app/Mcp/Resources/AttachmentResource.php` | `bedcrm://attachments/{id}` (metadata + Glide URL, không base64) |
| Tạo mới | `be/app/Mcp/Tools/Read/ProjectsListTool.php` & `ProjectGetTool.php` | `projects_list`, `projects_get` |
| Tạo mới | `be/app/Mcp/Tools/Read/FinanceSummaryGetTool.php` | `finance_summary_get` (gọi `FinanceService` & `FinancialCalculationService`) |
| Tạo mới | `be/app/Mcp/Tools/Read/WarehouseInventoryInspectTool.php` | `warehouse_inventory_inspect` (gọi `MaterialQuotaService::getInventory()`, `getQuotas()`, `getWarnings()`) |
| Tạo mới | `be/app/Mcp/Tools/Read/SupplierContractInspectTool.php` | `supplier_contract_inspect` (read-only Eloquent query, KHÔNG gọi `SupplierService::getSuppliers()`) |
| Tạo mới | `be/app/Mcp/Tools/Read/EquipmentInspectTool.php` | `equipment_inspect` (gọi `EquipmentService::getEquipment()`/`getEquipmentByProject()`) |
| Tạo mới | `be/app/Mcp/Tools/Read/ApprovalQueueListTool.php` | `approval_queue_list` (lọc `Approval`, `Acceptance`, `ChangeRequest`, `ApprovalLog` theo quyền actor) |
| Tạo mới | `be/app/Mcp/Tools/Read/HrInspectTools.php` (hoặc 2 file `HrAttendanceInspectTool.php`, `HrKpiInspectTool.php`) | `hr_attendance_inspect`, `hr_kpi_inspect` |
| Tạo mới | `be/app/Mcp/Tools/Read/ActivityLogQueryTool.php` | `activity_log_query` (gọi `ActivityLogService::getFilteredLogs()`, hỗ trợ lọc `log_type=mcp_audit`) |
| Tạo mới | `be/app/Mcp/Prompts/ProjectFinancialHealthPrompt.php` | `project_financial_health_review(project_id)` |
| Tạo mới | `be/app/Mcp/Prompts/DraftMaterialBillPrompt.php` | `draft_material_bill_from_quota(project_id)` |
| Tạo mới | `be/app/Mcp/Prompts/TriagePendingApprovalsPrompt.php` | `triage_pending_approvals(project_id?)` |
| Tạo mới | `be/app/Mcp/Prompts/MonthlySiteProgressPrompt.php` | `monthly_site_progress_digest(project_id, month)` |
| Chỉnh sửa | `be/app/Mcp/Servers/ErpMcpServer.php` | Đăng ký toàn bộ 9 Resources, 10 Read Tools, 4 Prompts |
| Tạo mới | `be/tests/Feature/Mcp/ReadResourcesTest.php` | Kiểm thử đọc dữ liệu, lọc RBAC, redaction, zero-write-on-read |

#### 4. Đặc tả kỹ thuật chi tiết
1. **Bảng ánh xạ RBAC cho 9 Resources (bắt buộc ability `mcp:read`)**:
   | Resource URI | Permission (`App\Constants\Permissions`) | Ghi chú kỹ thuật & Redaction |
   |---|---|---|
   | `bedcrm://projects` | `Permissions::PROJECT_VIEW` (lọc từng project) | Trả `Project` + `ProjectProgress` + `ProjectEvmMetric` |
   | `bedcrm://projects/{id}/wbs` | `Permissions::PROJECT_TASK_VIEW` (scoped `$project`) | `ProjectPhase`, `ProjectTask`, `ProjectTaskDependency`, `ScheduleAdjustment`, `MonthlyPlan`, `MonthlyTask` |
   | `bedcrm://projects/{id}/logs` | `Permissions::PROJECT_VIEW` (scoped `$project`) | `ConstructionLog`, `Defect`, `ProjectRisk`, `ProjectComment` (giới hạn 50 bản ghi gần nhất + link metadata) |
   | `bedcrm://projects/{id}/finance` | `Permissions::FINANCE_VIEW` hoặc `Permissions::COST_VIEW` (scoped `$project`) | Dùng `FinanceService` (`getCashFlow`, `getProfitLoss`, `getBudgetVsActual`, `getSubcontractorDebt`, `getSupplierDebt`) + `FinancialCalculationService` |
   | `bedcrm://projects/{id}/procurement` | `Permissions::MATERIAL_VIEW` (scoped `$project`) | `MaterialQuotaService::getQuotas/getInventory/getWarnings`, `MaterialBill`, `Subcontractor*`, `Supplier*` (read-only query!), `Equipment*` |
   | `bedcrm://approvals/pending` | Kiểm tra quyền tương ứng trên từng item | Chỉ trả các bản ghi `Approval`, `Acceptance`, `ChangeRequest` mà actor có quyền xem/duyệt |
   | `bedcrm://hr/directory` | `Permissions::HR_EMPLOYEE_VIEW` | Bắt buộc qua `McpRedactor::redactUser()`. Chỉ include `Payroll` summary nếu `can($user, Permissions::HR_SALARY_VIEW)` |
   | `bedcrm://settings/public` | `Permissions::SETTINGS_VIEW` | Chỉ query `whereIn('key', config('mcp.public_setting_allowlist'))` + qua `McpRedactor::redactSettings()` |
   | `bedcrm://attachments/{id}` | Kiểm tra quyền xem trên `attachable` entity | Trả `{id, original_name, mime_type, file_size, url, glide_url, created_at}` — tuyệt đối không trả base64 |
2. **Phòng tránh side-effect ghi khi đọc**:
   - `SupplierService::getSuppliers()` có lệnh `$s->recalculateFinancials()` ghi vào DB. `SupplierContractInspectTool` và `ProjectProcurementResource` **PHẢI** dùng `Supplier::query()->with(['contracts', 'acceptances'])` (chỉ đọc), không gọi `SupplierService::getSuppliers()`.
3. **Phân trang & Giới hạn kích thước payload**:
   - Mọi Read Tool (`projects_list`, `activity_log_query`, v.v.) bắt buộc có `per_page` (mặc định `20`, tối đa `100`) và `page` để không làm tràn context window của Claude.

#### 5. Test Matrix & Lệnh kiểm chứng
Các test case bắt buộc trong `be/tests/Feature/Mcp/ReadResourcesTest.php`:
- `test_projects_resource_filters_by_project_rbac`: User A chỉ thấy project được gán; User B không gán nhận rỗng/403 khi truy cập `bedcrm://projects/{id}/wbs`.
- `test_public_settings_resource_never_exposes_api_keys_or_smtp_password`: Seed `gemini_api_key`, `openai_api_key`, `smtp_password`, `app_name` → response chỉ chứa `app_name`, không chứa bất kỳ chuỗi secret nào.
- `test_hr_directory_redacts_user_pii_and_gates_payroll`: Seed `User` có `fcm_token`, `kyc_documents`, `provider_id` → bị strip 100%; user thiếu `hr.salary.view` không thấy dữ liệu `Payroll`.
- `test_supplier_inspect_performs_zero_db_writes`: Dùng `DB::enableQueryLog()` xác nhận không có câu lệnh `INSERT`/`UPDATE`/`DELETE` nào chạy khi gọi `supplier_contract_inspect`.
- `test_attachment_resource_returns_metadata_and_url_only`: Xác nhận không có nội dung file nhị phân/base64.
- `test_all_four_prompts_render_valid_messages`: Kiểm chứng cả 4 Prompts sinh ra nội dung hợp lệ với tham số `project_id`.

```bash
cd be && php artisan test tests/Feature/Mcp/ReadResourcesTest.php
cd be && vendor/bin/phpstan analyse app/Mcp
# Kiểm tra liệt kê Resources & Prompts qua MCP Inspector (stdio)
MCP_ENABLED=true MCP_ACTOR_USER_ID=1 npx @modelcontextprotocol/inspector --cli php be/artisan mcp:start bed-crm --method resources/list
MCP_ENABLED=true MCP_ACTOR_USER_ID=1 npx @modelcontextprotocol/inspector --cli php be/artisan mcp:start bed-crm --method prompts/list
```

#### 6. Definition of Done (DoD) & Prompt bàn giao
**DoD**:
- [x] Đủ 9 Resources, 10 Read Tools, 4 Prompts đăng ký trong `ErpMcpServer`.
- [x] `ReadResourcesTest.php` PASS 100%, `phpstan` 0 lỗi.
- [x] `@modelcontextprotocol/inspector` liệt kê đủ Resources, Tools, Prompts qua `stdio` mà không lỗi JSON-RPC.
- [x] Cập nhật Phase 2 thành `[x] Done` trong `be/docs/MCP_IMPLEMENTATION_PLAN.md`.

#### Kết quả thực thi Phase 2 (2026-12-15)
- **9 MCP Resources (`be/app/Mcp/Resources/`)**: Đã triển khai và đăng ký đầy đủ 4 static resources (`ProjectsResource` → `bedcrm://projects`, `PendingApprovalsResource` → `bedcrm://approvals/pending`, `HrDirectoryResource` → `bedcrm://hr/directory`, `PublicSettingsResource` → `bedcrm://settings/public`) và 5 URI templates (`ProjectWbsResource` → `bedcrm://projects/{id}/wbs`, `ProjectLogsResource` → `bedcrm://projects/{id}/logs`, `ProjectFinanceResource` → `bedcrm://projects/{id}/finance`, `ProjectProcurementResource` → `bedcrm://projects/{id}/procurement`, `AttachmentResource` → `bedcrm://attachments/{id}`).
- **10 Read Tools (`be/app/Mcp/Tools/Read/`)**: Đã triển khai và đăng ký vào `ErpMcpServer` cùng `WhoAmITool` (tổng 11 tools): `ProjectsListTool`, `ProjectGetTool`, `FinanceSummaryGetTool`, `WarehouseInventoryInspectTool`, `SupplierContractInspectTool`, `EquipmentInspectTool`, `ApprovalQueueListTool`, `HrAttendanceInspectTool`, `HrKpiInspectTool`, `ActivityLogQueryTool`. Tất cả đảm bảo 100% read-only (zero DB writes — tránh `SupplierService::getSuppliers()` và `MaterialQuotaService::getInventory()` khi rỗng), hỗ trợ phân trang `per_page`/`page`, RBAC theo project và redaction.
- **4 MCP Prompts (`be/app/Mcp/Prompts/`)**: `ProjectFinancialHealthPrompt` (`project_financial_health_review`), `DraftMaterialBillPrompt` (`draft_material_bill_from_quota`), `TriagePendingApprovalsPrompt` (`triage_pending_approvals`), `MonthlySiteProgressPrompt` (`monthly_site_progress_digest`).
- **Self-Contained Test Suite (`be/tests/Feature/Mcp/ReadResourcesTest.php`)**:
  - Lệnh: `cd be && php artisan test --env=testing tests/Feature/Mcp/ReadResourcesTest.php`
  - Kết quả: **PASS (exit code 0, Duration: 0.88s) — `Tests: 9 passed (230 assertions)`** (bao phủ đầy đủ 6 test case bắt buộc + JSON-RPC listing 11 tools / 9 resources / 4 prompts + pagination & `activity_log_query` `log_type=mcp_audit` + các resources `logs`, `finance`, `procurement`, `approvals/pending`; cập nhật `McpTestCase::mcpJsonRpc()` gọi `Auth::forgetGuards()` để tách sạch auth state giữa nhiều request khác token trong cùng 1 test).
  - Full MCP suite (`cd be && php artisan test --env=testing tests/Feature/Mcp/`): **PASS (exit code 0, Duration: 1.19s) — `Tests: 19 passed (309 assertions)`**.
- **Larastan Static Analysis**:
  - Lệnh: `cd be && vendor/bin/phpstan analyse app/Mcp --memory-limit=1G --no-progress`
  - Kết quả: **PASS (exit code 0) — `[OK] No errors`**.
- **MCP `stdio` & Inspector CLI Verification**:
  - `APP_ENV=testing MCP_ENABLED=true MCP_ACTOR_USER_ID=1 npx --yes @modelcontextprotocol/inspector --cli php be/artisan mcp:start bed-crm --method resources/list` → **exit code 0** (4 static resources: `bedcrm://projects`, `bedcrm://approvals/pending`, `bedcrm://hr/directory`, `bedcrm://settings/public`).
  - `... --method resources/templates/list` → **exit code 0** (5 URI templates: `bedcrm://projects/{id}/wbs`, `bedcrm://projects/{id}/logs`, `bedcrm://projects/{id}/finance`, `bedcrm://projects/{id}/procurement`, `bedcrm://attachments/{id}`).
  - `... --method tools/list` → **exit code 0** (11 tools: `mcp_whoami` + 10 read tools).
  - `... --method prompts/list` → **exit code 0** (4 prompts: `project_financial_health_review`, `draft_material_bill_from_quota`, `triage_pending_approvals`, `monthly_site_progress_digest`).
  - Direct `stdio` JSON-RPC pipe (`initialize`, `notifications/initialized`, `resources/list`, `resources/templates/list`, `tools/list`, `prompts/list`) → **exit code 0**, 0 JSON-RPC errors.

**Prompt bàn giao copy-paste sang đoạn hội thoại mới (Phase 2)**:
> Hãy thực thi **Phase 2 — Read-Only MCP Resources & Prompts** theo `/Users/macbookpro2020/bed-app-annha/be/docs/MCP_IMPLEMENTATION_PLAN.md` và `be/docs/MCP_CLAUDE_GUIDE.md`.
> Yêu cầu:
> 1. Triển khai đủ 9 MCP Resources (`bedcrm://...`), 10 Read Tools và 4 Prompts, đăng ký vào `ErpMcpServer`.
> 2. Đảm bảo `SupplierContractInspectTool` dùng read-only Eloquent query (không gọi `SupplierService::getSuppliers()` vì có ghi DB), áp dụng `AuthorizationService::can()` theo project và `McpRedactor` cho `Setting` & `User`.
> 3. Viết & chạy `be/tests/Feature/Mcp/ReadResourcesTest.php`, `vendor/bin/phpstan analyse`, và kiểm tra `resources/list` + `prompts/list` bằng `@modelcontextprotocol/inspector`. Cập nhật Phase 2 thành `[x] Done` trong `be/docs/MCP_IMPLEMENTATION_PLAN.md`.

---

### Phase 3 — Write Tools Batch 1: Projects & Execution

#### 1. Mục tiêu & Phạm vi (Goal & Scope)
- Triển khai nhóm Write Tools cho miền **Dự án & Thi công**: `ProjectService`, `ProjectTaskService`, `ConstructionLogService`, `DefectService`, `ProjectRiskService`, và tạo thin service `MonthlyPlanService` cho `MonthlyPlan` / `MonthlyTask` (hiện chưa có Service riêng).
- Mọi tool đều hỗ trợ `dry_run: boolean` (qua `McpDryRunSandbox`), kiểm tra `mcp:write` + `AuthorizationService::can()`, lọc trường qua `McpFieldWhitelist`, và ghi `McpAuditLogger`.
- Xử lý cảnh báo đặc biệt: `TaskProgressService::updateTaskFromLogs()` khi đạt `>= 99.9%` sẽ tự động gọi `AcceptanceService::pushFromTask($task)` — bắt buộc cảnh báo rõ trong kết quả `dry_run`.

#### 2. Điều kiện tiên quyết (Prerequisites)
- Phase 1 & Phase 2 đã `[x] Done`.

#### 3. Danh sách file tạo mới / chỉnh sửa
| Hành động | Đường dẫn file | Trách nhiệm |
|---|---|---|
| Tạo mới | `be/app/Services/MonthlyPlanService.php` | Thin service bọc logic tạo/cập nhật `MonthlyPlan` & `MonthlyTask` (hiện đang nằm trong `CrmMonthlyPlanController` / `ApiMonthlyPlanController`) |
| Tạo mới | `be/app/Mcp/Tools/Projects/ProjectDraftCreateTool.php` | `project_create_draft` → `ProjectService::createProject()` |
| Tạo mới | `be/app/Mcp/Tools/Projects/ProjectUpdateTool.php` | `project_update` → cập nhật whitelist fields của `Project` |
| Tạo mới | `be/app/Mcp/Tools/Projects/WbsTaskUpsertTool.php` | `wbs_task_upsert` → `ProjectTaskService::upsert()`, `addDependency()`, `removeDependency()` |
| Tạo mới | `be/app/Mcp/Tools/Projects/WbsTaskDeleteTool.php` | `wbs_task_delete` → `ProjectTaskService::delete()` (soft-delete only) |
| Tạo mới | `be/app/Mcp/Tools/Projects/ConstructionLogCreateTool.php` | `construction_log_create` → `ConstructionLogService::upsert()` + `requestAdjustment()` |
| Tạo mới | `be/app/Mcp/Tools/Projects/DefectUpsertTool.php` | `defect_upsert` → `DefectService::upsertDefect()` & `transitionStatus()` |
| Tạo mới | `be/app/Mcp/Tools/Projects/ProjectRiskUpsertTool.php` | `project_risk_upsert` → `ProjectRiskService::upsert()` & `resolve()` |
| Tạo mới | `be/app/Mcp/Tools/Projects/MonthlyPlanUpsertTool.php` | `monthly_plan_upsert` → `MonthlyPlanService` |
| Chỉnh sửa | `be/app/Mcp/Servers/ErpMcpServer.php` | Đăng ký 8 Write Tools nhóm Projects & Execution |
| Tạo mới | `be/tests/Feature/Mcp/ProjectsWriteToolsTest.php` | Test toàn bộ tools Batch 1 |

#### 4. Đặc tả kỹ thuật chi tiết
| Tool Name | Underlying Service & Method | Permission (`Permissions::*`) | Whitelisted Input Fields & Guardrails |
|---|---|---|---|
| `project_create_draft` | `ProjectService::createProject($data, $user)` | `PROJECT_CREATE` | `name` (req), `code`, `description`, `address`, `customer_id`, `project_manager_id`, `supervisor_id`, `start_date`, `end_date`, `dry_run`. **Ép `status = 'planning'`** (cấm client truyền `status`). |
| `project_update` | `$project->update($whitelisted)` | `PROJECT_UPDATE` (scoped `$project`) | `project_id` (req), `name`, `description`, `address`, `start_date`, `end_date`, `supervisor_id`, `dry_run`. Cấm sửa `customer_id`, `status` (nếu không qua luồng hợp lệ). |
| `wbs_task_upsert` | `ProjectTaskService::upsert($data, $task, $user)` | `PROJECT_TASK_CREATE` / `PROJECT_TASK_UPDATE` | `project_id` (req), `task_id` (opt), `name`, `description`, `start_date`, `end_date`, `duration`, `priority`, `assigned_to`, `order`, `parent_id`, `phase_id`, `dependencies[]` (`depends_on_task_id`, `type`: `FS\|SS\|FF\|SF`), `dry_run`. Chống phụ thuộc vòng tròn qua `addDependency()`. |
| `wbs_task_delete` | `ProjectTaskService::delete($task)` | `PROJECT_TASK_DELETE` | `project_id` (req), `task_id` (req), `dry_run`. Chỉ soft-delete; báo trước số `dependencies`/`dependents` sẽ bị xóa trong `dry_run`. |
| `construction_log_create` | `ConstructionLogService::upsert($data, $log, $user)` | `Permissions::LOG_CREATE` / `LOG_UPDATE` | `project_id` (req), `log_date` (req, `Y-m-d`), `task_id` (phải là leaf task), `completion_percentage` (`0..100`, monotonic trừ SuperAdmin), `weather`, `workers_count`, `notes`, `attachment_ids[]`, `dry_run`. **Cảnh báo bắt buộc trong `dry_run`**: nếu `completion_percentage >= 99.9`, thêm warning `"Tiến độ >= 99.9% sẽ tự động kích hoạt AcceptanceService::pushFromTask()"`. |
| `defect_upsert` | `DefectService::upsertDefect()` / `transitionStatus()` | `Permissions::DEFECT_CREATE` / `DEFECT_UPDATE` / `DEFECT_VERIFY` | `project_id`, `defect_id` (opt), `task_id`, `acceptance_stage_id`, `acceptance_template_id`, `defect_type`, `description`, `severity`, `violated_criteria_ids[]`, `action` (`upsert\|in_progress\|fixed\|verified`), `dry_run`. Ghi `DefectHistory`. |
| `project_risk_upsert` | `ProjectRiskService::upsert()` / `resolve()` | `PROJECT_RISK_CREATE` / `PROJECT_RISK_UPDATE` | `project_id`, `risk_id` (opt), `title`, `description`, `category`, `probability`, `impact`, `mitigation_plan`, `resolve` (bool), `dry_run`. Tạo mới mặc định `status='identified'`. |
| `monthly_plan_upsert` | `MonthlyPlanService::upsertPlan()` / `upsertTask()` | `PROJECT_TASK_CREATE` / `PROJECT_TASK_UPDATE` | `project_id`, `month`, `year`, `title`, `tasks[]` (`title`, `assigned_to`, `due_date`, `priority`, `status`), `dry_run`. |

#### 5. Test Matrix & Lệnh kiểm chứng
Các test case bắt buộc trong `be/tests/Feature/Mcp/ProjectsWriteToolsTest.php`:
- `test_project_create_draft_dry_run_leaves_db_empty_and_live_creates_planning_project`: Xác nhận `dry_run: true` rollback hoàn toàn (kể cả `ProjectProgress` và `ProjectPersonnel`), `dry_run: false` tạo đúng và ghi `mcp_audit`.
- `test_wbs_task_upsert_rejects_circular_dependency`: Tạo A → B rồi thêm B → A → trả lỗi validation rõ ràng.
- `test_construction_log_create_enforces_leaf_task_and_warns_at_99_9_percent`: Truyền parent task → bị từ chối; truyền `completion_percentage = 100` với `dry_run: true` → trả về warning `AcceptanceService::pushFromTask` và không tạo `Acceptance` thật trong DB.
- `test_defect_and_risk_upsert_write_audit_logs_and_suppress_observer_push_on_dry_run`: Xác nhận `DefectObserver` không bắn push khi `dry_run: true`.
- `test_write_tools_blocked_when_mcp_allow_write_is_false`: `MCP_ALLOW_WRITE=false` → 403.

```bash
cd be && php artisan test tests/Feature/Mcp/ProjectsWriteToolsTest.php
cd be && vendor/bin/phpstan analyse app/Mcp app/Services/MonthlyPlanService.php
```

#### 6. Definition of Done (DoD) & Prompt bàn giao
**DoD**:
- [x] `MonthlyPlanService` và 8 Write Tools Batch 1 hoạt động chuẩn, có `dry_run`, whitelist và `mcp_audit`.
- [x] `ProjectsWriteToolsTest.php` PASS 100%, `phpstan` 0 lỗi.
- [x] Cập nhật Phase 3 thành `[x] Done` trong `be/docs/MCP_IMPLEMENTATION_PLAN.md`.

#### Kết quả thực thi Phase 3 (2026-12-15)
- **Thin Service (`be/app/Services/MonthlyPlanService.php`)**: Bọc logic tạo/cập nhật `MonthlyPlan` & `MonthlyTask` (`upsertPlan()`, `upsertTask()`, `upsertPlanWithTasks()`, `updateTaskStatus()`, `evaluateTask()`) trong `DB::transaction`, chỉ ghi đúng cột thật trên DB (an toàn dưới global `Model::unguard()`).
- **8 Write Tools Batch 1 (`be/app/Mcp/Tools/Projects/`)**: Đã triển khai và đăng ký đầy đủ vào `ErpMcpServer` (tổng **19 tools**: 1 System + 10 Read + 8 Projects Write; nâng `$maxPaginationLength = 100`, `$defaultPaginationLength = 100` trong `ErpMcpServer` để `tools/list` trả đủ toàn bộ tool trong 1 trang):
  - `ProjectDraftCreateTool` (`project_create_draft`) — ép `status = 'planning'`, chặn mass-assignment `status`, `dry_run` rollback sạch `Project` + `ProjectProgress` + `ProjectPersonnel`.
  - `ProjectUpdateTool` (`project_update`) — whitelist chặt (`name`, `description`, `address`, `start_date`, `end_date`, `supervisor_id`), chặn `customer_id` / `status`.
  - `WbsTaskUpsertTool` (`wbs_task_upsert`) — `ProjectTaskService::upsert()` + `addDependency()` / `removeDependency()`, chặn phụ thuộc vòng tròn.
  - `WbsTaskDeleteTool` (`wbs_task_delete`) — soft-delete only (`#[IsDestructive]`), báo trước `dependencies` / `dependents` bị ảnh hưởng trong `dry_run`.
  - `ConstructionLogCreateTool` (`construction_log_create`) — ép leaf task, cảnh báo bắt buộc `AcceptanceService::pushFromTask()` khi `completion_percentage >= 99.9%`, `dry_run` không tạo `ConstructionLog` hay `Acceptance`.
  - `DefectUpsertTool` (`defect_upsert`) — `upsert` & chuyển trạng thái `in_progress`/`fixed`/`verified`, ghi `DefectHistory`, chặn 100% notification/push của `DefectObserver` khi `dry_run`.
  - `ProjectRiskUpsertTool` (`project_risk_upsert`) — mặc định `status = 'identified'`, hỗ trợ `resolve: true` (`status = 'closed'`, `resolved_date`).
  - `MonthlyPlanUpsertTool` (`monthly_plan_upsert`) — gọi `MonthlyPlanService::upsertPlanWithTasks()`, hỗ trợ `dry_run` rollback sạch `MonthlyPlan` & `MonthlyTask`.
- **Self-Contained Test Suite (`be/tests/Feature/Mcp/ProjectsWriteToolsTest.php`)**:
  - Lệnh: `cd be && php artisan test --env=testing tests/Feature/Mcp/ProjectsWriteToolsTest.php`
  - Kết quả: **PASS (exit code 0, Duration: 1.43s) — `Tests: 8 passed (243 assertions)`** (bao phủ đầy đủ 5 test case bắt buộc + `project_update` whitelist/audit + `wbs_task_delete` dependency preview/soft-delete + `monthly_plan_upsert` dry-run/live + xác nhận 19 tools).
  - Full MCP suite (`cd be && php artisan test --env=testing tests/Feature/Mcp/`): **PASS (exit code 0, Duration: 2.85s) — `Tests: 27 passed (553 assertions)`**.
- **Larastan Static Analysis**:
  - Lệnh: `cd be && vendor/bin/phpstan analyse app/Mcp app/Services/MonthlyPlanService.php --memory-limit=1G --no-progress`
  - Kết quả: **PASS (exit code 0, Duration: 10s) — `[OK] No errors`**.
- **MCP `stdio` Inspector CLI Verification**:
  - Lệnh: `APP_ENV=testing MCP_ENABLED=true MCP_ACTOR_USER_ID=1 npx --yes @modelcontextprotocol/inspector --cli php be/artisan mcp:start bed-crm --method tools/list`
  - Kết quả: **PASS (exit code 0) — Count: 19 tools** (`mcp_whoami`, 10 Read tools, và đủ 8 Projects Write tools).

**Prompt bàn giao copy-paste sang đoạn hội thoại mới (Phase 3)**:
> Hãy thực thi **Phase 3 — Write Tools Batch 1: Projects & Execution** theo `/Users/macbookpro2020/bed-app-annha/be/docs/MCP_IMPLEMENTATION_PLAN.md`.
> Yêu cầu:
> 1. Tạo thin service `be/app/Services/MonthlyPlanService.php` và 8 Write Tools dưới `be/app/Mcp/Tools/Projects/` (`project_create_draft`, `project_update`, `wbs_task_upsert`, `wbs_task_delete`, `construction_log_create`, `defect_upsert`, `project_risk_upsert`, `monthly_plan_upsert`).
> 2. Đảm bảo tất cả đi qua `McpAuthorizer` (`mcp:write`), `McpFieldWhitelist`, `McpDryRunSandbox` (kèm cảnh báo `>= 99.9%` auto-acceptance trên `construction_log_create`), và `McpAuditLogger`.
> 3. Viết & chạy `be/tests/Feature/Mcp/ProjectsWriteToolsTest.php` + `vendor/bin/phpstan analyse`, báo cáo bằng chứng thật và cập nhật Phase 3 thành `[x] Done` trong `be/docs/MCP_IMPLEMENTATION_PLAN.md`.

---

### Phase 4 — Write Tools Batch 2: Finance, Costs, Budgets & Procurement

#### 1. Mục tiêu & Phạm vi (Goal & Scope)
- Triển khai Write Tools cho 2 miền nhạy cảm cao: **Tài chính/Ngân sách/Chi phí** (`FinancialService`, `ProjectBudgetService`, `Cost`, `AdditionalCost`, `ProjectPayment`) và **Mua sắm/Vật tư/Kho/Nhà thầu phụ/Thiết bị** (`MaterialBillService`, `MaterialInventoryService`, `MaterialQuotaService`, `SupplierService`, `SubcontractorService`, `EquipmentService`).
- Áp dụng nghiêm ngặt quy tắc **`draft`-first** (mọi bản ghi có thể phê duyệt bắt buộc tạo ở trạng thái `draft`), **khuyến nghị/bắt buộc `dry_run: true` trước khi ghi tài chính**, và hiển thị **`CostObserver::deleted` cascade preview** trước khi xóa `Cost`.
- **Chặn tuyệt đối**: không lộ `EquipmentService::revertPurchaseToDraft()` (vì gọi `Equipment::...->forceDelete()`) và cảnh báo/tách riêng `InputInvoiceService::createInvoice()` (vì tự động tạo `Cost` ở trạng thái `approved`).

#### 2. Điều kiện tiên quyết (Prerequisites)
- Phase 1 & Phase 2 đã `[x] Done` (có thể chạy song song hoặc ngay sau Phase 3).

#### 3. Danh sách file tạo mới / chỉnh sửa
| Hành động | Đường dẫn file | Trách nhiệm |
|---|---|---|
| Tạo mới | `be/app/Services/AdditionalCostService.php` | Thin service bọc logic create/update `AdditionalCost` (hiện chỉ có trong `AdditionalCostController`) |
| Tạo mới | `be/app/Mcp/Tools/Finance/BudgetDraftUpsertTool.php` | `budget_draft_upsert` → `ProjectBudgetService::upsert()` |
| Tạo mới | `be/app/Mcp/Tools/Finance/CostDraftUpsertTool.php` | `cost_draft_create`, `cost_draft_update` → `FinancialService::upsertCost()` |
| Tạo mới | `be/app/Mcp/Tools/Finance/CostDraftDeleteTool.php` | `cost_draft_delete` → chỉ xóa `Cost` ở `draft`, bắt buộc trả `previewCostDeleteCascade()` trong `dry_run` |
| Tạo mới | `be/app/Mcp/Tools/Finance/AdditionalCostDraftUpsertTool.php` | `additional_cost_draft_upsert` → `AdditionalCostService::upsert()` |
| Tạo mới | `be/app/Mcp/Tools/Finance/ProjectPaymentDraftUpsertTool.php` | `project_payment_draft_upsert` → `FinancialService::upsertProjectPayment()` |
| Tạo mới | `be/app/Mcp/Tools/Procurement/MaterialBillDraftUpsertTool.php` | `material_bill_draft_create`, `material_bill_draft_update` → `MaterialBillService::upsert()` |
| Tạo mới | `be/app/Mcp/Tools/Procurement/MaterialTransactionDraftTool.php` | `material_transaction_draft` → `MaterialInventoryService::createUsageTransaction()` / `MaterialQuotaService::importMaterial()`/`exportMaterial()` |
| Tạo mới | `be/app/Mcp/Tools/Procurement/SupplierUpsertTool.php` | `supplier_upsert` → `SupplierService::upsert()`, `upsertContract()` |
| Tạo mới | `be/app/Mcp/Tools/Procurement/SubcontractorPaymentDraftTool.php` | `subcontractor_payment_draft` → `SubcontractorService::upsert()`, `FinancialService::upsertSubPayment()` |
| Tạo mới | `be/app/Mcp/Tools/Procurement/EquipmentDraftTool.php` | `equipment_allocation_draft` → `EquipmentService::upsert()`, `upsertAllocation()`, `upsertRental()`, `upsertPurchase()` |
| Chỉnh sửa | `be/app/Mcp/Servers/ErpMcpServer.php` | Đăng ký toàn bộ Write Tools Batch 2 |
| Tạo mới | `be/tests/Feature/Mcp/FinanceProcurementWriteToolsTest.php` | Test toàn bộ tools Batch 2, `draft`-first, `CostObserver` cascade preview |

#### 4. Đặc tả kỹ thuật chi tiết
1. **Quy tắc `draft`-first & Bảo vệ tài chính**:
   - `budget_draft_upsert` (`Permissions::BUDGET_CREATE` / `Permissions::BUDGET_UPDATE`, giá trị `'budgets.create'` / `'budgets.update'`): gọi `ProjectBudgetService::upsert()`, tự động chặn nếu budget đang ở `pending_approval|approved|archived`.
   - `cost_draft_create` / `cost_draft_update` (`Permissions::COST_CREATE`/`UPDATE` hoặc `COMPANY_COST_CREATE`/`UPDATE` nếu `project_id === null`): gọi `FinancialService::upsertCost()`, ép `status = 'draft'`, chặn sửa nếu `status !== 'draft'` (như `approved`, `cancelled`).
   - `cost_draft_delete` (`Permissions::COST_DELETE` / `COMPANY_COST_DELETE`): chỉ cho xóa `Cost` ở trạng thái `draft`. Khi `dry_run: true`, gọi `McpDryRunSandbox::previewCostDeleteCascade($cost)` trả về danh sách ID của `EquipmentPurchase`, `Equipment`, `EquipmentRental`, `EquipmentAllocation` sẽ bị `CostObserver::deleted` xóa dây chuyền.
   - `material_bill_draft_create` / `update` (`Permissions::MATERIAL_CREATE`/`UPDATE`): gọi `MaterialBillService::upsert()`, validate `bill_date`, `items[]` (`material_id`, `quantity >= 0.01`, `unit_price >= 0`). Ghi chú trong response mã `PVT-XXX` và `Cost` 1:1 được sync. **Không** gọi `MaterialBillService::delete()` vì method đó đọc cứng `auth('admin')->user()`.
   - `subcontractor_payment_draft` (`Permissions::SUBCONTRACTOR_PAYMENT_*` / `COST_CREATE`): gọi `FinancialService::upsertSubPayment()`, validate `amount <= remaining`.
   - `equipment_allocation_draft` (`Permissions::EQUIPMENT_*`): gọi `EquipmentService::upsertAllocation()` / `upsertRental()` / `upsertPurchase()`. **Tuyệt đối không đăng ký `revertPurchaseToDraft()`** (có `forceDelete()`).
2. **Bảo vệ `InputInvoice` (Ghi chú kiến trúc)**:
   - `InputInvoiceService::createInvoice()` tự động tạo `Cost` ở trạng thái **`approved`** khi có `project_id`. Trong Phase 4, **không** gộp `InputInvoice` vào tool `cost_draft_create` để tránh bypass quy trình duyệt chi phí. Nếu cần tạo `InputInvoice`, chỉ mở ở giai đoạn sau dưới ability `mcp:approve`.

#### 5. Test Matrix & Lệnh kiểm chứng
Các test case bắt buộc trong `be/tests/Feature/Mcp/FinanceProcurementWriteToolsTest.php`:
- `test_cost_draft_create_forces_draft_status_and_blocks_status_injection`: Truyền `status: 'approved'` → bị chặn/bỏ qua, bản ghi tạo ra luôn là `draft` và có `mcp_audit`.
- `test_cost_draft_delete_dry_run_previews_cascade_targets_without_deleting`: Tạo `Cost` liên kết với `EquipmentRental` → gọi `cost_draft_delete` với `dry_run: true` → response liệt kê đúng `EquipmentRental` trong `side_effects_preview.cascade_deletes`, cả `Cost` lẫn `EquipmentRental` vẫn còn nguyên trong DB, và 0 notification bắn ra.
- `test_budget_draft_upsert_blocks_editing_approved_budget`: Budget `status='approved'` → trả lỗi nghiệp vụ.
- `test_material_bill_draft_create_validates_items_and_syncs_linked_cost`: `dry_run: true` rollback cả `MaterialBill` lẫn `Cost` 1:1; `dry_run: false` tạo cả 2 ở `draft`.
- `test_subcontractor_payment_draft_rejects_amount_exceeding_remaining`: Truyền `amount > remaining` → trả lỗi validation.
- `test_project_payment_draft_dry_run_suppresses_payment_approve_notification`: Gọi `project_payment_draft_upsert` với `dry_run: true` → 0 `SendNotificationJob` / `NotificationSent`.

```bash
cd be && php artisan test tests/Feature/Mcp/FinanceProcurementWriteToolsTest.php
cd be && vendor/bin/phpstan analyse app/Mcp app/Services/AdditionalCostService.php
```

#### 6. Definition of Done (DoD) & Prompt bàn giao
**DoD**:
- [x] `AdditionalCostService` và toàn bộ Write Tools Batch 2 hoạt động, 100% `draft`-first, có `dry_run` + `CostObserver` cascade preview.
- [x] Không có bất kỳ tool nào gọi `forceDelete()` hay tạo lén `Cost` trạng thái `approved`.
- [x] `FinanceProcurementWriteToolsTest.php` PASS 100%, `phpstan` 0 lỗi.
- [x] Cập nhật Phase 4 thành `[x] Done` trong `be/docs/MCP_IMPLEMENTATION_PLAN.md`.

#### Kết quả thực thi Phase 4 (2026-12-15)
- **Thin Service (`be/app/Services/AdditionalCostService.php`)**: Bọc logic tạo/cập nhật `AdditionalCost` trong `DB::transaction`, ép `status = 'draft'` khi tạo mới, chặn sửa bản ghi không còn ở `draft`, và hỗ trợ gắn `attachment_ids`.
- **Bug Fix (`be/app/Services/SupplierService.php`)**: Sửa lỗi `SupplierService::upsert()` gán các cột không tồn tại trên bảng `suppliers` (`created_by`, `updated_by`, `bank_account_number` dưới global `Model::unguard()`), ánh xạ sang cột thật `bank_account`.
- **10 Write Tools Batch 2 (`be/app/Mcp/Tools/Finance/` & `be/app/Mcp/Tools/Procurement/`)**: Đã triển khai và đăng ký đầy đủ vào `ErpMcpServer` (tổng **29 tools**: 1 System + 10 Read + 8 Projects Write + 10 Finance/Procurement Write; giữ `$defaultPaginationLength = 100`, `$maxPaginationLength = 100`):
  - **Finance (5)**: `cost_draft_upsert` (ép `draft`, chặn tiêm `status`, chặn sửa non-draft, không gọi `InputInvoiceService`), `cost_draft_delete` (`#[IsDestructive]`, soft-delete only, trả `side_effects_preview.cascade_deletes` từ `McpDryRunSandbox::previewCostDeleteCascade`), `budget_draft_upsert` (chặn sửa `pending_approval`/`approved`/`active`/`archived`), `additional_cost_draft_upsert` (chặn thông báo `AdditionalCostObserver` khi `dry_run`), `project_payment_draft_upsert` (ép `draft`, chặn 100% `SendNotificationJob`/`NotificationSent` khi `dry_run`).
  - **Procurement (5)**: `material_bill_draft_upsert` (validate `items[]`, đồng bộ 1:1 `Cost` nháp, `dry_run` rollback cả 2), `material_transaction_draft` (`usage`/`import`/`export`), `supplier_upsert` (`supplier`/`contract` draft), `subcontractor_payment_draft` (kiểm tra chặt `amount <= remaining`), `equipment_allocation_draft` (`equipment`/`allocation`/`rental`/`purchase`, tuyệt đối không lộ `revertPurchaseToDraft`/`forceDelete`).
- **Self-Contained Test Suite (`be/tests/Feature/Mcp/FinanceProcurementWriteToolsTest.php`)**:
  - Lệnh: `cd be && php artisan test --env=testing tests/Feature/Mcp/FinanceProcurementWriteToolsTest.php`
  - Kết quả: **PASS (exit code 0, Duration: 0.84s) — `Tests: 8 passed (307 assertions)`** (bao phủ đầy đủ 6 test case bắt buộc + `additional_cost_draft_upsert` + smoke `material_transaction_draft`/`supplier_upsert`/`equipment_allocation_draft` + xác nhận không lộ `revertPurchaseToDraft` & `tools/list` = 29 tools).
  - Full MCP suite (`cd be && php artisan test --env=testing tests/Feature/Mcp/`): **PASS (exit code 0, Duration: 2.88s) — `Tests: 35 passed (861 assertions)`**.
- **Larastan Static Analysis**:
  - Lệnh: `cd be && vendor/bin/phpstan analyse app/Mcp app/Services/MonthlyPlanService.php app/Services/AdditionalCostService.php --memory-limit=1G --no-progress`
  - Kết quả: **PASS (exit code 0, Duration: 13s) — `[OK] No errors`**.
- **MCP `stdio` Inspector CLI Verification**:
  - Lệnh: `APP_ENV=testing MCP_ENABLED=true MCP_ACTOR_USER_ID=1 npx --yes @modelcontextprotocol/inspector --cli php be/artisan mcp:start bed-crm --method tools/list`
  - Kết quả: **PASS (exit code 0) — Count: 29 tools** (`mcp_whoami`, 10 Read tools, 8 Phase 3 tools, và đủ 10 Phase 4 Finance & Procurement Write tools).

**Prompt bàn giao copy-paste sang đoạn hội thoại mới (Phase 4)**:
> Hãy thực thi **Phase 4 — Write Tools Batch 2: Finance, Costs, Budgets & Procurement** theo `/Users/macbookpro2020/bed-app-annha/be/docs/MCP_IMPLEMENTATION_PLAN.md`.
> Yêu cầu:
> 1. Tạo `be/app/Services/AdditionalCostService.php` và các Write Tools dưới `be/app/Mcp/Tools/Finance/` và `be/app/Mcp/Tools/Procurement/` (`budget_draft_upsert`, `cost_draft_create/update/delete`, `additional_cost_draft_upsert`, `project_payment_draft_upsert`, `material_bill_draft_create/update`, `material_transaction_draft`, `supplier_upsert`, `subcontractor_payment_draft`, `equipment_allocation_draft`).
> 2. Đảm bảo 100% `draft`-first, `dry_run` rollback + `CostObserver::deleted` cascade preview, không lộ `revertPurchaseToDraft()` (`forceDelete`) và không tạo lén `approved` `Cost`.
> 3. Viết & chạy `be/tests/Feature/Mcp/FinanceProcurementWriteToolsTest.php` + `vendor/bin/phpstan analyse`, đính kèm bằng chứng thật và cập nhật Phase 4 thành `[x] Done` trong `be/docs/MCP_IMPLEMENTATION_PLAN.md`.

---

### Phase 5 — Approval Workflow Tools & Attachment Linking

#### 1. Mục tiêu & Phạm vi (Goal & Scope)
- Triển khai luồng **Trình duyệt (`submit`)** và **Phê duyệt / Từ chối / Hoàn về nháp (`approve`, `reject`, `revert`)** đi qua `ApprovalActionService`, `AcceptanceService`, và `ChangeRequestService`.
- Giải quyết triệt để **3 caveat đã kiểm toán của `ApprovalActionService`**:
  1. `ApprovalActionService` không tự kiểm tra quyền → xây dựng `ApprovalPermissionMap` ánh xạ đầy đủ 36 `$type` (`approve`: 36, `reject`: 35, `revert`: 27) sang đúng hằng số `Permissions::*` và bắt buộc kiểm tra qua `McpAuthorizer`.
  2. `ApprovalActionService` đọc trực tiếp `request('notes')` / `request('reason')` → cầu nối request-scoping an toàn trong MCP tool trước khi gọi service.
  3. `ApprovalActionService` tự chạy `DB::commit()` rồi mới dispatch notification → kiểm chứng `McpDryRunSandbox` rollback được toàn bộ DB (qua SQL savepoint) và chặn 100% notification.
- Áp dụng **cổng xác nhận 2 lớp**: yêu cầu `MCP_ALLOW_APPROVE=true`, token ability `mcp:approve`, và tham số xác nhận tường minh từ người dùng (`confirmed_by_human: true`) khi `dry_run: false`.
- Triển khai `attachment_link_existing` qua `AttachmentService::linkExistingAttachments()` (không nhận base64).

#### 2. Điều kiện tiên quyết (Prerequisites)
- Phase 1, Phase 2, Phase 3, Phase 4 đã `[x] Done`.

#### 3. Danh sách file tạo mới / chỉnh sửa
| Hành động | Đường dẫn file | Trách nhiệm |
|---|---|---|
| Tạo mới | `be/app/Mcp/Support/ApprovalPermissionMap.php` | Bảng ánh xạ 36 `$type` của `ApprovalActionService` → `[modelClass, permissionByAction(approve\|reject\|revert), projectResolver]` |
| Tạo mới | `be/app/Mcp/Tools/Approvals/ApprovalSubmitTool.php` | `approval_submit` — chuyển `draft` → chờ duyệt qua service của từng loại (kiểm tra điều kiện đính kèm, vd `Cost::hasAnyAttachments()`) |
| Tạo mới | `be/app/Mcp/Tools/Approvals/ApprovalTransitionTool.php` | `approval_transition` — gọi `ApprovalActionService::approve/reject/revert` với `mcp:approve` + `ApprovalPermissionMap` + `request()` bridge + `confirmed_by_human` gate |
| Tạo mới | `be/app/Mcp/Tools/Approvals/AcceptanceActionTool.php` | `acceptance_action` — `AcceptanceService::submit`, `approve`, `reject`, `revertToDraft`, `batchApprove` (chú ý cột `workflow_status`, block `has_open_defects`, `reject` tự tạo `Defect`) |
| Tạo mới | `be/app/Mcp/Tools/Approvals/ChangeRequestTool.php` | `change_request_upsert` & `change_request_transition` — `ChangeRequestService::upsert/submit/approve/reject/markAsImplemented/revertToDraft` |
| Tạo mới | `be/app/Mcp/Tools/Attachments/AttachmentLinkExistingTool.php` | `attachment_link_existing` — gọi `AttachmentService::linkExistingAttachments($ids, $entity, $description)` |
| Chỉnh sửa | `be/app/Mcp/Servers/ErpMcpServer.php` | Đăng ký 5 Tools nhóm Approvals & Attachments |
| Tạo mới | `be/tests/Feature/Mcp/ApprovalsAndAttachmentsTest.php` | Test toàn bộ Phase 5 |

#### 4. Đặc tả kỹ thuật chi tiết
1. **`ApprovalPermissionMap` (ví dụ cấu trúc ánh xạ 36 `$type`)**:
   - `project_cost` / `management` → `Cost` (`cost.approve.management`, `cost.reject`, `cost.revert`)
   - `company_cost` → `Cost` (`company_cost.approve.management`, `company_cost.reject`, `company_cost.revert`)
   - `accountant` → `Cost` (`cost.approve.accountant` hoặc `company_cost.approve.accountant`)
   - `budget` → `ProjectBudget` (`budgets.approve`, `budgets.revert`)
   - `material_bill` → `MaterialBill` (`material.approve.management` / `material.approve.accountant`, `material.revert`)
   - `sub_payment` / `sub_payment_confirm` → `SubcontractorPayment` (`subcontractor_payment.approve`, `subcontractor_payment.mark_paid`)
   - `additional_cost` → `AdditionalCost` (`additional_cost.approve`, `additional_cost.reject`, `additional_cost.confirm`, `additional_cost.revert`)
   - `contract` → `Contract` (`contract.approve.level_1` / `level_2`)
   - `acceptance` / `acceptance_supervisor` / `acceptance_customer` → `Acceptance` / `AcceptanceStage` (`acceptance.approve.level_1` / `level_2` / `level_3`)
   - `change_request` → `ChangeRequest` (`change_request.approve`, `change_request.reject`, `change_request.revert`)
   - `construction_log` → `ConstructionLog` (`log.approve` — cột `approval_status`)
   - Các loại còn lại (`project_payment*`, `payroll`, `sub_acceptance`, `supplier_acceptance`, `schedule_adjustment`, `defect_verify`, `warehouse_export`, `equipment_rental_*`, `asset_usage_*`, `equipment_purchase*`, `attendance`, `maintenance`, `warranty`) đều phải được ánh xạ tường minh; nếu `$type` không nằm trong map → từ chối ngay (`422`), **tuyệt đối không fallback cho qua**.
2. **Xử lý `request()` bridge trong `ApprovalTransitionTool`**:
   - Trước khi gọi `ApprovalActionService`, lưu giá trị cũ của `request()->only(['notes', 'reason'])`, gọi `request()->merge(['notes' => $notes, 'reason' => $reason])`, và khôi phục lại trong `finally` để không làm ô nhiễm request context.
3. **Cổng xác nhận con người (`confirmed_by_human`)**:
   - Khi `dry_run: false`, nếu `confirmed_by_human !== true` → trả về lỗi có hướng dẫn: `"Bắt buộc chạy dry_run: true, trình bày kết quả cho người dùng xác nhận và truyền confirmed_by_human: true để thực thi phê duyệt."`
4. **`attachment_link_existing`**:
   - Input: `entity_type` (allowlist: `cost`, `material_bill`, `project_payment`, `subcontractor_payment`, `acceptance`, `construction_log`, `additional_cost`, `change_request`), `entity_id`, `attachment_ids[]` (int[] tồn tại trong bảng `attachments`), `description` (opt), `dry_run`.
   - Kiểm tra `mcp:write` + quyền cập nhật của actor trên entity đích (và project của entity đó) trước khi gọi `AttachmentService::linkExistingAttachments()`.

#### 5. Test Matrix & Lệnh kiểm chứng
Các test case bắt buộc trong `be/tests/Feature/Mcp/ApprovalsAndAttachmentsTest.php`:
- `test_approval_transition_requires_mcp_approve_flag_and_token_ability`: `MCP_ALLOW_APPROVE=false` hoặc token chỉ có `mcp:write` → trả 403.
- `test_approval_transition_requires_human_confirmation_when_not_dry_run`: `dry_run: false` và thiếu `confirmed_by_human: true` → bị từ chối.
- `test_approval_transition_enforces_permission_map_before_calling_service`: User không có `cost.approve.management` → 403, trạng thái `Cost` không đổi.
- `test_approval_transition_dry_run_rolls_back_despite_inner_commit_and_sends_zero_notifications`: Chạy `approval_transition` cho `project_cost` với `dry_run: true` → `Cost.status` giữ nguyên, 0 `ApprovalLog` mới, 0 `SendNotificationJob`, 0 `NotificationSent`.
- `test_approval_transition_live_passes_notes_and_reason_via_request_bridge`: Reject một `Cost` với `reason: "Thiếu hóa đơn"` → lưu đúng lý do từ chối và ghi `mcp_audit`.
- `test_acceptance_reject_auto_creates_defect_and_blocks_approve_with_open_defects`: Kiểm chứng `AcceptanceService` qua `acceptance_action`.
- `test_attachment_link_existing_validates_entity_allowlist_and_links_ids`: Linking hợp lệ → `attachable_id` được cập nhật; `entity_type` lạ (vd `User` hoặc `Setting`) → bị từ chối.

```bash
cd be && php artisan test tests/Feature/Mcp/ApprovalsAndAttachmentsTest.php
cd be && vendor/bin/phpstan analyse app/Mcp
```

#### 6. Definition of Done (DoD) & Prompt bàn giao
**DoD**:
- [x] `ApprovalPermissionMap` phủ đủ 36 `$type` của `ApprovalActionService`, không có lỗ hổng fallback.
- [x] `approval_submit`, `approval_transition`, `acceptance_action`, `change_request_*`, `attachment_link_existing` hoạt động chuẩn với `mcp:approve`, `confirmed_by_human`, `dry_run`, và `mcp_audit`.
- [x] `ApprovalsAndAttachmentsTest.php` PASS 100%, `phpstan` 0 lỗi.
- [x] Cập nhật Phase 5 thành `[x] Done` trong `be/docs/MCP_IMPLEMENTATION_PLAN.md`.

**Kết quả thực thi Phase 5 (2026-12-15)**:
- `be/app/Mcp/Support/ApprovalPermissionMap.php`: đối chiếu parity 100% với `ApprovalActionService.php` (`all=36`, `approve=36/36`, `reject=35/35`, `revert=27/27`, `Diff: [[],[]]`); `$type` lạ hoặc action không hỗ trợ ném lỗi `422`, tuyệt đối không fallback.
- Đăng ký đủ 6 tool Phase 5 trong `be/app/Mcp/Servers/ErpMcpServer.php` (nâng tổng lên **35 tools, 9 resources, 4 prompts**): `approval_submit`, `approval_transition` (kèm `try/finally` `request()` bridge cho `notes`/`reason`, `mcp:approve` + `MCP_ALLOW_APPROVE=true` + `confirmed_by_human: true`), `acceptance_action` (`workflow_status`, `has_open_defects`, `reject` tự tạo `Defect`), `change_request_upsert`, `change_request_transition`, `attachment_link_existing` (allowlist 8 entity, không nhận base64).
- `php artisan test --env=testing tests/Feature/Mcp/`: **51 passed (1426 assertions), 3.90s** (trong đó `ApprovalsAndAttachmentsTest.php`: **10 passed**).
- `vendor/bin/phpstan analyse app/Mcp ... --memory-limit=1G --no-progress`: **`[OK] No errors`**.

**Prompt bàn giao copy-paste sang đoạn hội thoại mới (Phase 5)**:
> Hãy thực thi **Phase 5 — Approval Workflow Tools & Attachment Linking** theo `/Users/macbookpro2020/bed-app-annha/be/docs/MCP_IMPLEMENTATION_PLAN.md`.
> Yêu cầu:
> 1. Tạo `be/app/Mcp/Support/ApprovalPermissionMap.php` ánh xạ đủ 36 `$type` của `ApprovalActionService` sang `Permissions::*`.
> 2. Triển khai `approval_submit`, `approval_transition` (kèm `request()` bridge cho `notes`/`reason`, gate `mcp:approve` + `MCP_ALLOW_APPROVE=true` + `confirmed_by_human: true`), `acceptance_action`, `change_request_*`, và `attachment_link_existing` (allowlist entity, dùng `AttachmentService::linkExistingAttachments`).
> 3. Viết & chạy `be/tests/Feature/Mcp/ApprovalsAndAttachmentsTest.php` + `vendor/bin/phpstan analyse`, đính kèm bằng chứng thật và cập nhật Phase 5 thành `[x] Done` trong `be/docs/MCP_IMPLEMENTATION_PLAN.md`.

---

### Phase 6 — End-to-End QA, Security Hardening, Claude Client Verification & Production Deploy

#### 1. Mục tiêu & Phạm vi (Goal & Scope)
- Chạy nghiệm thu toàn diện (Full PHPUnit suite `tests/Feature/Mcp/` + regression tests hiện có + Larastan + `yarn build` nếu có đụng frontend).
- Kiểm thử tương tác cả 2 transport (`stdio` và Streamable HTTP `/mcp`) bằng `@modelcontextprotocol/inspector`.
- Smoke test thực tế kết nối từ **Claude Code** (auto-discover `.mcp.json`) và **Claude Desktop** (`claude_desktop_config.json`).
- Kiểm tra sẵn sàng triển khai VPS Production: cấu hình Nginx cho `/mcp`, xác minh `.github/workflows/deploy.yml`, quy trình cấp phát Sanctum token least-privilege, và cảnh báo tắt demo-reset trong `be/routes/console.php`.
- Cập nhật `CLAUDE.md` và `be/docs/MCP_CLAUDE_GUIDE.md` từ trạng thái *Blueprint / Planned* sang *Live / Implemented*.

#### 2. Điều kiện tiên quyết (Prerequisites)
- Phase 0 → Phase 5 đều đã `[x] Done`.

#### 3. Danh sách file tạo mới / chỉnh sửa
| Hành động | Đường dẫn file | Trách nhiệm |
|---|---|---|
| Tạo mới | `be/tests/Feature/Mcp/SecurityHardeningTest.php` | Penetration tests: rate limit `429`, mass-assignment injection, redaction toàn diện, `forceDelete` blocked, `stdout` clean check |
| Chỉnh sửa | `CLAUDE.md` | Cập nhật mục 2 (MCP Server Discovery) từ "planned / in-progress" sang trạng thái Live |
| Chỉnh sửa | `be/docs/MCP_CLAUDE_GUIDE.md` | Cập nhật banner trạng thái sang Live, đối chiếu lại danh sách Tool/Resource/Prompt thực tế 100% khớp code |
| Chỉnh sửa | `be/docs/MCP_IMPLEMENTATION_PLAN.md` | Đánh dấu Phase 6 `[x] Done` trong Master Progress Tracker |

*(Lưu ý: Cấu hình Nginx trên VPS Production chỉ áp dụng sau khi người dùng phê duyệt riêng lệnh SSH/VPS theo nguyên tắc Safe Guard.)*

#### 4. Đặc tả kỹ thuật chi tiết
1. **Security Hardening Checklist**:
   - **Rate Limiting**: Gọi vượt `MCP_RATE_LIMIT` request/phút tới `POST /mcp` → trả về HTTP `429 Too Many Requests`.
   - **Clean `stdio` Framing**: Chạy `php be/artisan mcp:start bed-crm` với payload JSON-RPC `initialize` → `stdout` chỉ chứa đúng JSON-RPC hợp lệ, không có PHP deprecation warning hay BOM/echo thừa.
   - **Token Hygiene**: Token không có ability `mcp:*` (như token mobile từ `AuthController::login`) bị từ chối `403` trên mọi endpoint `/mcp`.
   - **Redaction Audit**: Quét toàn bộ response của các Resource/Tool không chứa `gemini_api_key`, `openai_api_key`, `smtp_password`, `fcm_token`, `kyc_documents`, `provider_id`, `password`.
2. **Mẫu cấu hình Nginx Production cho `/mcp` (áp dụng trên VPS)**:
   ```nginx
   location = /mcp {
       # Bắt buộc HTTPS (redirect HTTP -> HTTPS ở server block)
       limit_req zone=mcp_limit burst=20 nodelay;
       proxy_buffering off;          # Bắt buộc cho Streamable HTTP / SSE
       proxy_read_timeout 120s;
       try_files $uri /index.php?$query_string;
   }
   ```
3. **Xác minh CI/CD (`.github/workflows/deploy.yml`)**:
   - Đảm bảo package MCP nằm trong `require` (không phải `require-dev`) của `be/composer.json` để `composer install --no-dev` trên VPS cài đầy đủ.
   - Kiểm tra `php artisan route:cache` và `php artisan config:cache` (trong lệnh `optimize` của workflow deploy) hoạt động trơn tru với `be/routes/ai.php` và `be/config/mcp.php`.
   - Trên VPS Production: đặt mặc định `MCP_ENABLED=true`, `MCP_ALLOW_WRITE=false`, `MCP_ALLOW_APPROVE=false` cho giai đoạn đầu (chỉ bật write/approve sau khi vận hành ổn định 1–2 tuần); tạo user dịch vụ chuyên biệt (least-privilege) và cấp token bằng `php artisan mcp:token <user_id> --abilities=mcp:read --expires=7d`.

#### 5. Test Matrix & Lệnh kiểm chứng
```bash
# 1. Toàn bộ MCP feature tests + security hardening
cd be && php artisan test tests/Feature/Mcp

# 2. Regression suite hiện có
cd be && php artisan test

# 3. Larastan static analysis toàn dự án / MCP
cd be && vendor/bin/phpstan analyse app/Mcp app/Console/Commands/McpTokenCommand.php app/Http/Middleware/McpEnabledMiddleware.php

# 4. Kiểm tra cache config & route (mô phỏng bước optimize trong deploy.yml)
cd be && php artisan config:cache && php artisan route:cache && php artisan config:clear && php artisan route:clear

# 5. Kiểm tra stdio qua MCP Inspector CLI
MCP_ENABLED=true MCP_ACTOR_USER_ID=1 npx @modelcontextprotocol/inspector --cli php be/artisan mcp:start bed-crm --method tools/list

# 6. Kiểm tra Streamable HTTP qua MCP Inspector UI
npx @modelcontextprotocol/inspector
# -> Chọn Streamable HTTP, URL: http://127.0.0.1:8000/mcp, Header: Authorization: Bearer <token>
```
- **Smoke test Claude Code**: Mở Claude Code tại `/Users/macbookpro2020/bed-app-annha`, chạy `/mcp` xác nhận `bed-crm-local` kết nối xanh, gọi thử `mcp_whoami` và `bedcrm://projects`, sau đó gọi thử 1 write tool với `dry_run: true`.
- **Smoke test Claude Desktop**: Cấu hình `~/Library/Application Support/Claude/claude_desktop_config.json` theo `be/docs/MCP_CLAUDE_GUIDE.md` Mục 2.2, khởi động lại Claude Desktop, gọi thử `mcp_whoami` và `project_financial_health_review`.

#### 6. Definition of Done (DoD) & Prompt bàn giao
**DoD**:
- [x] `php artisan test tests/Feature/Mcp` PASS 100% (bao gồm `SecurityHardeningTest.php`).
- [x] `vendor/bin/phpstan analyse` 0 lỗi, `config:cache` & `route:cache` PASS không lỗi closure/serialization.
- [x] `@modelcontextprotocol/inspector` PASS trên cả `stdio` và Streamable HTTP.
- [ ] Claude Code & Claude Desktop smoke test thành công *(chưa chạy trực tiếp trong GUI của Claude Code / Claude Desktop — đã xác minh giao thức qua `@modelcontextprotocol/inspector` CLI trên cả `stdio` & Streamable HTTP; sẵn sàng để người dùng smoke test thủ công trong GUI, và áp dụng cấu hình Nginx `/mcp` trên VPS sau khi người dùng phê duyệt SSH)*.
- [x] `CLAUDE.md`, `be/docs/MCP_CLAUDE_GUIDE.md` cập nhật sang trạng thái Live và `be/docs/MCP_IMPLEMENTATION_PLAN.md` đánh dấu Phase 6 `[x] Done`.

**Kết quả thực thi Phase 6 (2026-12-15)**:
- **Security Hardening (`be/tests/Feature/Mcp/SecurityHardeningTest.php`)**: **6 passed (355 assertions), 0.73s** — xác minh rate limit `429`, chặn mass-assignment (`status`, `approved_by`, `is_admin`, `role`, `id`, `created_by`), zero secret/PII leak qua `McpRedactor`, chặn token wildcard `['*']` / non-MCP (`403`), không tồn tại `forceDelete`/`revertPurchaseToDraft` trong `tools/list`, và clean `stdio` JSON-RPC `initialize`.
- **Full MCP Suite (`php artisan test --env=testing tests/Feature/Mcp/`)**: **51 passed (1426 assertions), 3.90s**.
- **Larastan (`vendor/bin/phpstan analyse app/Mcp app/Console/Commands/McpTokenCommand.php app/Http/Middleware/McpEnabledMiddleware.php app/Services/MonthlyPlanService.php app/Services/AdditionalCostService.php app/Services/SupplierService.php --memory-limit=1G --no-progress`)**: **`[OK] No errors`**.
- **Config & Route Cache (`php artisan --env=testing config:cache && route:cache && config:clear && route:clear`)**: PASS không lỗi closure/serialization.
- **MCP Inspector CLI**:
  - `stdio`: `tools/list = 35`, `resources/list = 4`, `resources/templates/list = 5` (tổng 9 resources), `prompts/list = 4`, `mcp_whoami` (`transport: stdio`, `isError: false`).
  - Streamable HTTP (`POST /mcp`): `tools/list = 35`, `mcp_whoami` (`transport: http`, `isError: false`); server tạm và token test đã được dừng & dọn sạch.
- **Deploy Readiness Audit**: `be/composer.json` có `"laravel/mcp": "^0.4.1"` trong `require`; `.github/workflows/deploy.yml` chạy `composer install --no-dev --optimize-autoloader`, `migrate --force`, `optimize`; **CẢNH BÁO NGHIÊM TRỌNG**: `be/routes/console.php:6` hiện có `Schedule::command('migrate:fresh --seed --force')->dailyAt('00:00')` không có guard môi trường — cần gỡ hoặc chặn theo `APP_ENV` trước khi bật cron trên VPS Production.
- **Live Docs**: `CLAUDE.md` (root) và `be/docs/MCP_CLAUDE_GUIDE.md` đã chuyển sang trạng thái **Live / Implemented** với 100% parity (`tools=35 missing=[]`, `resources=9 missing=[]`, `prompts=4 missing=[]`). `be/CLAUDE.md` giữ nguyên không chỉnh sửa.

**Prompt bàn giao copy-paste sang đoạn hội thoại mới (Phase 6)**:
> Hãy thực thi **Phase 6 — End-to-End QA, Security Hardening, Claude Client Verification & Production Deploy** theo `/Users/macbookpro2020/bed-app-annha/be/docs/MCP_IMPLEMENTATION_PLAN.md`.
> Yêu cầu:
> 1. Viết & chạy `be/tests/Feature/Mcp/SecurityHardeningTest.php`, sau đó chạy toàn bộ `php artisan test tests/Feature/Mcp`, `vendor/bin/phpstan analyse`, và kiểm thử `php artisan config:cache && php artisan route:cache`.
> 2. Kiểm chứng cả `stdio` và Streamable HTTP bằng `@modelcontextprotocol/inspector`.
> 3. Xác minh `.github/workflows/deploy.yml` tương thích (chưa tự động SSH lên VPS nếu chưa được duyệt), cập nhật `CLAUDE.md` và `be/docs/MCP_CLAUDE_GUIDE.md` từ Blueprint sang Live, và đánh dấu Phase 6 `[x] Done` trong `be/docs/MCP_IMPLEMENTATION_PLAN.md`.
