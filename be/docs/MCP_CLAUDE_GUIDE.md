# BED CRM — Claude & MCP Integration Guide

> **Implementation Status: Live / Implemented** — `laravel/mcp` (`^0.4.1`) is installed in `be/composer.json`, root `.mcp.json` is configured, and `App\Mcp\Servers\ErpMcpServer` exposes **35 Tools**, **9 Resources**, and **4 Prompts** over both local `stdio` and remote Streamable HTTP (`POST /mcp`).
>
> **Master Implementation Plan**: For phase-by-phase architecture notes, file blueprints, and test matrices, see [`be/docs/MCP_IMPLEMENTATION_PLAN.md`](MCP_IMPLEMENTATION_PLAN.md).

---

## 1. Architecture & Dual Transports

### Implemented Server Architecture: Native Laravel MCP inside `be/`

BED CRM is a **Construction ERP/CRM** (`be/`, PHP `^8.2`, Laravel `^11.1`, Inertia + Vue 3) with 97 Eloquent models, domain services in `be/app/Services/`, 9 observers, and project-scoped RBAC (`AuthorizationService`).

- **Native Laravel MCP (`laravel/mcp` `^0.4.1`)**: Implemented in `be/app/Mcp/` (`ErpMcpServer`, `Support/`, `Tools/`, `Resources/`, `Prompts/`) and routed via `be/routes/ai.php`.
  - Reuses Eloquent models, `AuthorizationService` RBAC, domain services (`ProjectService`, `ProjectTaskService`, `ApprovalActionService`, `AcceptanceService`, `ChangeRequestService`, `FinancialService`, `ProjectBudgetService`, `MaterialBillService`, `AdditionalCostService`, `MonthlyPlanService`, `SupplierService`, `AttachmentService`), Laravel Validator, and DB transactions directly with zero duplicated business logic.
  - Deploys automatically via `.github/workflows/deploy.yml` (`composer install --no-dev --optimize-autoloader`, `php artisan migrate --force`, `optimize`).

### Dual Transport Strategy

| Transport | Entrypoint | Primary Clients | Auth & Isolation | Use Case |
|---|---|---|---|---|
| **Local `stdio`** | `php artisan mcp:start bed-crm` (cwd: `be/`) | Claude Code, Claude Desktop | Local OS user + explicit `MCP_ACTOR_USER_ID` bound via `Auth::setUser()` + `AuthorizationService::can()` | Local development, local DB inspection, testing workflows |
| **Remote Streamable HTTP** | `POST /mcp` (Laravel route) | Claude Code (remote), Claude Desktop (remote), CI/automation | `auth:sanctum` Bearer token with explicit expiration & scoped abilities (`mcp:read`, `mcp:write`, `mcp:approve`) + `AuthorizationService::can()` + rate limiting | Staging / Production ERP access without SSH or direct DB credentials |

---

## 2. Quickstart Configuration Templates

> **Gitignore & Secret Hygiene**: Both root `.gitignore` and `be/.gitignore` ignore `.claude/`. Commit shared team MCP definitions in root `.mcp.json` using environment variable placeholders only—**never commit tokens or API keys**. Keep personal tokens in `.env` or `.claude/settings.local.json`.

### 2.1 Claude Code — Root `.mcp.json`

Place at `/Users/macbookpro2020/bed-app-annha/.mcp.json` (or repo root):

```json
{
  "mcpServers": {
    "bed-crm-local": {
      "command": "php",
      "args": ["be/artisan", "mcp:start", "bed-crm"],
      "env": {
        "APP_ENV": "local",
        "MCP_ENABLED": "true",
        "MCP_ALLOW_WRITE": "false",
        "MCP_ACTOR_USER_ID": "${BED_CRM_LOCAL_USER_ID}"
      }
    },
    "bed-crm-remote": {
      "type": "http",
      "url": "${BED_CRM_MCP_URL}",
      "headers": {
        "Authorization": "Bearer ${BED_CRM_MCP_TOKEN}",
        "Accept": "application/json, text/event-stream"
      }
    }
  }
}
```

### 2.2 Claude Desktop — `claude_desktop_config.json`

For macOS (`~/Library/Application Support/Claude/claude_desktop_config.json`) — do **not** commit this file to git:

```json
{
  "mcpServers": {
    "bed-crm-local": {
      "command": "php",
      "args": ["/absolute/path/to/bed-app-annha/be/artisan", "mcp:start", "bed-crm"],
      "env": {
        "MCP_ENABLED": "true",
        "MCP_ALLOW_WRITE": "false",
        "MCP_ACTOR_USER_ID": "<local_user_id>"
      }
    },
    "bed-crm-remote": {
      "type": "http",
      "url": "https://<your-crm-domain>/mcp",
      "headers": {
        "Authorization": "Bearer <sanctum_mcp_token>"
      }
    }
  }
}
```

### 2.3 Environment Flags (`be/.env` & `be/.env.example`)

Add these flags to `be/.env.example` (safe defaults: disabled & read-only):

```dotenv
# MCP Server Configuration
MCP_ENABLED=false
MCP_ALLOW_WRITE=false
MCP_ALLOW_APPROVE=false
MCP_RATE_LIMIT=60
MCP_ACTOR_USER_ID=
MCP_TOKEN_EXPIRATION_MINUTES=10080
```

### 2.4 Dedicated Sanctum Token Scoping (Remote HTTP)

Mobile API tokens (`AuthController.php` with `abilities = ['*']`) are strictly rejected on `/mcp` by `EnsureMcpTokenAbility` + `McpAuthorizer`. For remote MCP access, issue dedicated least-privilege, expiring tokens via `McpTokenCommand`:

```bash
# Issue a read-only token (expires in 7 days)
cd be && php artisan mcp:token <user_id> --abilities=mcp:read --expires=7d --name="claude-desktop"

# Issue a read + write token (expires in 24 hours)
cd be && php artisan mcp:token <user_id> --abilities=mcp:read,mcp:write --expires=24h --name="claude-ops"

# Issue an approval-capable token (also requires MCP_ALLOW_APPROVE=true and confirmed_by_human=true)
cd be && php artisan mcp:token <user_id> --abilities=mcp:read,mcp:write,mcp:approve --expires=8h --name="claude-approver"

# Revoke all MCP tokens for a user
cd be && php artisan mcp:token <user_id> --revoke-all
```

- `mcp:read` — Read-only access to MCP Resources, Prompts, and read/inspect tools.
- `mcp:write` — Draft creation, non-approval edits, and `submit` actions (still subject to `MCP_ALLOW_WRITE=true` and `AuthorizationService::can()`).
- `mcp:approve` — Approval transitions via `ApprovalActionService`, `AcceptanceService`, and `ChangeRequestService` (subject to `MCP_ALLOW_APPROVE=true`, `confirmed_by_human: true` when `dry_run: false`, and project/role permissions).

### 2.5 Production Nginx Configuration for `/mcp`

On the production VPS, configure a dedicated Nginx `location = /mcp` block to support Streamable HTTP / SSE without buffering:

```nginx
location = /mcp {
    try_files $uri $uri/ /index.php?$query_string;
    proxy_buffering off;
    fastcgi_buffering off;
    proxy_read_timeout 120s;
    fastcgi_read_timeout 120s;
}
```

---

## 3. MCP Capabilities Contract (Mapped to BED CRM)

All write tools MUST call existing domain services in `be/app/Services/`—never raw `Model::create()` or `Model::update()`.

### 3.1 Resources (Read-Only Inspection with Redaction)

| Resource URI Pattern | Underlying Models | Redaction / Notes |
|---|---|---|
| `bedcrm://projects` | `Project`, `ProjectProgress`, `ProjectEvmMetric` | Filtered by `AuthorizationService::can($user, 'project.view', $project)` |
| `bedcrm://projects/{id}/wbs` | `ProjectPhase`, `ProjectTask`, `ProjectTaskDependency`, `ScheduleAdjustment`, `MonthlyPlan`, `MonthlyTask` | Includes critical path / progress summary |
| `bedcrm://projects/{id}/logs` | `ConstructionLog`, `Defect`, `ProjectRisk`, `ProjectComment` | Paginated; attachment metadata/URLs only (no base64 binaries) |
| `bedcrm://projects/{id}/finance` | `Contract`, `ProjectBudget`, `BudgetItem`, `Cost`, `AdditionalCost`, `Invoice`, `InputInvoice`, `ProjectPayment`, `Payment`, `Receipt`, `CashFlow`, `PettyCashTransaction` | Read-only financial snapshot aligned with `be/docs/FINANCIAL_CALCULATION.md` |
| `bedcrm://projects/{id}/procurement` | `Material`, `MaterialBill`, `MaterialBillItem`, `MaterialInventory`, `MaterialQuota`, `MaterialTransaction`, `Supplier`, `SupplierContract`, `Subcontractor`, `SubcontractorContract`, `SubcontractorPayment`, `Equipment`, `EquipmentRental`, `EquipmentPurchase`, `EquipmentAllocation`, `AssetUsage` | Includes quota vs. actual material consumption |
| `bedcrm://approvals/pending` | `Approval`, `ApprovalLog`, `Acceptance`, `AcceptanceStage`, `AcceptanceItem`, `ChangeRequest` | Scoped to items the authenticated actor is permitted to view/approve |
| `bedcrm://hr/directory` | `User`, `Role`, `Permission`, `Department`, `ProjectPersonnel`, `Attendance`, `Payroll`, `Kpi` | **Redacts** `fcm_token`, `kyc_documents`, passwords, remember tokens; Payroll restricted by HR permission |
| `bedcrm://settings/public` | `Setting` | **Allowlist only** — strictly excludes `gemini_api_key`, `openai_api_key`, and any `*key*`/`*secret*`/`*token*` rows |
| `bedcrm://attachments/{id}` | `Attachment` | Returns metadata + signed/Glide URL (`ImagesController`) — never raw file bytes |

### 3.2 Tools (35 Live Tools, Grouped by Domain)

All mutating tools accept an optional `dry_run: boolean` parameter (default `false`; **mandatory `true` first** for financial, approval, and destructive actions) and write `activity_logs` (`log_type = 'mcp_audit'`) on live execution.

#### A. System (1)
- `mcp_whoami` — Inspect authenticated MCP actor, transport (`stdio`/`http`), token abilities, and active feature flags (`MCP_ENABLED`, `MCP_ALLOW_WRITE`, `MCP_ALLOW_APPROVE`).

#### B. Read & Inspection Tools (10)
- `projects_list` — List projects accessible to the actor with status/search filters and progress summary.
- `projects_get` — Fetch detailed project profile, progress, EVM metrics, and personnel.
- `finance_summary_get` — Compute contract value, budget vs. actual costs, cash flow, and `ProjectEvmMetric` (`FinancialService`).
- `warehouse_inventory_inspect` — Inspect `MaterialInventory`, `MaterialQuota`, and recent `MaterialTransaction` records.
- `supplier_contract_inspect` — Inspect `Supplier`, `SupplierContract`, `Subcontractor`, `SubcontractorContract`, and payment balances.
- `equipment_inspect` — Inspect `Equipment`, `EquipmentRental`, `EquipmentPurchase`, `EquipmentAllocation`, and `AssetUsage`.
- `approval_queue_list` — List pending `Approval`, `Acceptance`, `ChangeRequest`, and `ApprovalLog` items scoped to the actor.
- `hr_attendance_inspect` — Inspect `Attendance` records and department/project presence summaries.
- `hr_kpi_inspect` — Inspect `Kpi` metrics and evaluation statuses.
- `activity_log_query` — Query redacted `ActivityLog` entries (including `log_type = 'mcp_audit'`).

#### C. Projects & Site Execution — Phase 3 (8)
- `project_create_draft` — Create a new project in `draft`/initial state via `ProjectService`.
- `project_update` — Update whitelisted project fields via `ProjectService`.
- `wbs_task_upsert` — Create/update `ProjectPhase`, `ProjectTask`, or `ProjectTaskDependency` via `ProjectTaskService`.
- `wbs_task_delete` — Soft-delete a `ProjectTask` with dependency checks and `dry_run` preview (never `forceDelete`).
- `construction_log_create` — Record daily site logs (`ConstructionLog`) via `ConstructionLogService`.
- `defect_upsert` — Create/update construction `Defect` records via `DefectService`.
- `project_risk_upsert` — Create/update `ProjectRisk` records via `ProjectRiskService`.
- `monthly_plan_upsert` — Create/update `MonthlyPlan` and `MonthlyTask` records via `MonthlyPlanService`.

#### D. Finance & Procurement — Phase 4 (10)
- `budget_draft_upsert` — Create/update `ProjectBudget` and `BudgetItem` strictly in `draft` status (`ProjectBudgetService`).
- `cost_draft_upsert` — Create/update `Cost` (project or company cost) strictly in `draft` status (`CostService`).
- `cost_draft_delete` — Soft-delete a `draft` `Cost` with `CostObserver::deleted` cascade preview in `dry_run` (never `forceDelete`).
- `additional_cost_draft_upsert` — Create/update `AdditionalCost` strictly in `draft` status (`AdditionalCostService`).
- `project_payment_draft_upsert` — Create/update `ProjectPayment` strictly in `draft` status (`ProjectPaymentService`).
- `material_bill_draft_upsert` — Create/update `MaterialBill` & `MaterialBillItem` strictly in `draft` status (`MaterialBillService`).
- `material_transaction_draft` — Draft `MaterialTransaction` entries (`MaterialTransactionService`).
- `supplier_upsert` — Create/update `Supplier` master records (`SupplierService`).
- `subcontractor_payment_draft` — Create/update `SubcontractorPayment` strictly in `draft` status (`SubcontractorPaymentService`).
- `equipment_allocation_draft` — Draft `EquipmentAllocation` / equipment usage records (`EquipmentService`).

#### E. Approvals & Attachments — Phase 5 (6)
- `approval_submit` — Submit `draft` records into the approval queue across 16 supported entity types via domain services (`mcp:write`).
- `approval_transition` — Execute `approve`, `reject`, or `revert` across all 36 `ApprovalActionService` types with strict `ApprovalPermissionMap` RBAC, `request()` bridge for `notes`/`reason`, `mcp:approve` + `MCP_ALLOW_APPROVE=true`, and `confirmed_by_human: true` gate when `dry_run: false`.
- `acceptance_action` — Execute `submit` (`mcp:write`), `approve`, `reject` (auto-creates `Defect`), `revert_to_draft`, or `batch_approve` (`mcp:approve` + `confirmed_by_human: true`) via `AcceptanceService` (enforces `workflow_status` and blocks open defects).
- `change_request_upsert` — Create/update `ChangeRequest` strictly in `draft` status via `ChangeRequestService::upsert()` (`mcp:write`).
- `change_request_transition` — Execute `submit` (`mcp:write`), `approve`, `reject`, `mark_as_implemented`, or `revert_to_draft` (`mcp:approve` + `confirmed_by_human: true`) via `ChangeRequestService`.
- `attachment_link_existing` — Link existing uploaded `Attachment` IDs to an allowlisted entity (`cost`, `material_bill`, `project_payment`, `subcontractor_payment`, `acceptance`, `construction_log`, `additional_cost`, `change_request`) via `AttachmentService::linkExistingAttachments()` (no base64 uploads).

### 3.3 Prompts (Reusable Workflows)

- `project_financial_health_review(project_id)` — Reads `bedcrm://projects/{id}/finance` and `bedcrm://projects/{id}/wbs`, compares budget vs. actual costs & EVM metrics, and flags overrun risks.
- `draft_material_bill_from_quota(project_id)` — Checks `MaterialQuota` and `MaterialInventory`, validates quantities with `dry_run: true`, and prepares a `draft` `MaterialBill`.
- `triage_pending_approvals(project_id?)` — Summarizes `bedcrm://approvals/pending` with financial impact and `ApprovalLog` context, without executing any approval until explicitly confirmed.
- `monthly_site_progress_digest(project_id, month)` — Aggregates `MonthlyPlan`, `MonthlyTask`, `ConstructionLog`, `Defect`, and `ProjectRisk` into a structured Vietnamese/English status report.

---

## 4. Standard Claude Operating Protocol

Whenever Claude interacts with BED CRM data through MCP, follow this 5-step loop:

```text
1. Inspect (Resource / read tool)
   └─ Fetch current entity state, RBAC scope, and linked records.
2. Validate / Dry-Run
   └─ Call the write tool with `dry_run: true` to check validation rules,
      computed totals, and potential Observer/cascade side effects.
3. Confirm High-Impact Writes
   └─ Present the dry-run diff to the user and wait for explicit approval
      before any financial write, approval transition, or deletion.
4. Execute Tool
   └─ Run with `dry_run: false` (creating records in `draft` status first).
5. Verify & Audit Log
   └─ Re-read the resource to confirm state and verify an `activity_logs`
      entry (`log_type = 'mcp_audit'`) was recorded.
```

---

## 5. Project-Specific Guardrails & Pitfalls

Every implementer and AI agent MUST account for these verified BED CRM codebase constraints:

1. **Global `Model::unguard()` (`be/app/Providers/AppServiceProvider.php:28`)**
   - Eloquent mass-assignment protection is disabled globally. Passing unvalidated MCP arguments to `create()`/`fill()`/`update()` can overwrite `status`, `approved_by`, `owner`, `total_amount`, etc.
   - **Rule**: Define strict JSON Schema + Laravel Validator rules and explicit field whitelists (`Arr::only($validated, $allowedFields)`) in every MCP tool.
2. **Minimal FormRequests (`be/app/Http/Requests/Auth/LoginRequest.php`)**
   - Only 1 FormRequest exists in the entire backend; validation is currently inline across 108 controllers (`73 Api + 35 Admin`).
   - **Rule**: Do not assume validation lives on models or shared FormRequests—extract or explicitly define validation DTOs/rules per MCP tool.
3. **Observer & `Approvable` Side Effects (`be/app/Observers/`)**
   - 9 Observers and the `Approvable` trait (used by 24 models) trigger on `saved`, `updated`, and `deleted`.
   - **Critical Example — `CostObserver`**: Fires live **FCM & Reverb push notifications**, triggers budget overrun alerts, and **cascade-deletes** linked `EquipmentPurchase`, `Equipment`, `EquipmentRental`, and `EquipmentAllocation` records.
   - **Rule**: `dry_run: true` MUST suppress external side effects (e.g., `Model::withoutEvents()` inside a rolled-back transaction or pure validation/diff simulation without firing FCM/Reverb broadcasts).
4. **Incomplete `SoftDeletes` (35 / 97 Models)**
   - Deleting any of the 62 models without `SoftDeletes` permanently destroys rows.
   - **Rule**: Block `forceDelete` globally in MCP tools; restrict delete tools to soft-deletable entities with explicit confirmation.
5. **Incomplete `Auditable` Trait (7 / 97 Models)**
   - Only `Project`, `Contract`, `Cost`, `AdditionalCost`, `MaterialBill`, `EquipmentRental`, and `SubcontractorPayment` use `Auditable`.
   - `ActivityLogService::log()` reads `Auth::guard('admin')->user() ?? Auth::user()` and `Request::ip()/url()`.
   - **Rule**: On both `stdio` and HTTP transports, bind the authenticated actor via `Auth::setUser($user)` and write an explicit `activity_logs` record (`log_type = 'mcp_audit'`, tool name, redacted args, target model/ID) for **every** MCP write—even on the 90 models without `Auditable`.
6. **Sensitive Secrets & PII Redaction**
   - `Setting` stores live API keys (`gemini_api_key`, `openai_api_key` — see `be/app/Services/AiChatService.php:23-28`).
   - `User` stores `fcm_token` and `kyc_documents`.
   - **Rule**: Enforce an allowlist serializer on `Setting` and `User` MCP resources so secrets and PII can never leak into Claude's context.
7. **Project-Scoped RBAC (`AuthorizationService`)**
   - Permissions depend on `AuthorizationService::can($user, $permission, $project)` (including `ProjectPersonnel` JSON overrides and `$globalProjectPermissions` — see `be/docs/AUTHORIZATION_SERVICE.md`).
   - **Rule**: Never rely solely on HTTP `CheckPermission` middleware, because `stdio` (`php artisan mcp:start`) bypasses HTTP middleware. Always invoke `AuthorizationService::can()` inside every MCP tool/resource handler.
8. **Attachments, Cache & Single-Locale i18n**
   - **Attachments**: `AttachmentService` stores files on the `public` disk (`/storage/...`, max 100MB) and serves images via `ImagesController` + Glide. Expose URLs/IDs and `linkExistingAttachments`, never raw base64 payloads.
   - **Cache**: Minimal (`Cache::` is only used for 5-second notification deduplication in `NotificationService` and `SendNotificationJob`). No page-cache invalidation is needed, only `php artisan config:clear` / `route:clear` if config/routes change.
   - **i18n**: Single-locale Vietnamese (`be/app/Http/Middleware/SetLocale.php` hardcodes `env('APP_LOCALE', 'vi')`, `be/lang/vi/`). Return Vietnamese business labels cleanly without building multi-locale fallback logic.

---

## 6. Testing & Troubleshooting

### 6.1 Automated Tests & Static Analysis

Run from `be/`:

```bash
# Run full PHPUnit suite (add MCP tests under be/tests/Feature/Mcp/)
php artisan test

# Run targeted MCP feature tests once implemented
php artisan test tests/Feature/Mcp

# Static analysis with Larastan (config: be/phpstan.neon)
vendor/bin/phpstan analyse

# Verify frontend client + SSR build if Inertia/Vue files were touched
yarn build
```

Recommended test coverage in `be/tests/Feature/Mcp/`:
- Tool input schema validation & `Model::unguard()` mass-assignment rejection (attempting to inject `status = 'approved'` or `approved_by`).
- Sanctum token rejection (missing token, expired token, missing `mcp:write`/`mcp:approve` ability).
- `AuthorizationService::can()` project-scoped RBAC denial.
- `dry_run: true` leaves DB unchanged and fires zero FCM/Reverb notifications.
- `activity_logs` records `log_type = 'mcp_audit'` on every write.
- Redaction tests confirming `gemini_api_key`, `openai_api_key`, `fcm_token`, and `kyc_documents` are never returned.

### 6.2 Interactive Inspection with MCP Inspector

Test both transports interactively before connecting Claude:

```bash
# 1. Inspect local stdio transport (CLI mode)
APP_ENV=local MCP_ENABLED=true MCP_ACTOR_USER_ID=1 \
  npx @modelcontextprotocol/inspector --cli php be/artisan mcp:start bed-crm --method tools/list

# 2. Inspect remote Streamable HTTP transport (interactive UI)
npx @modelcontextprotocol/inspector
# -> Select "Streamable HTTP", enter https://<your-crm-domain>/mcp,
#    and set Header: Authorization: Bearer <sanctum_mcp_token>
```

### 6.3 Common Troubleshooting

- **Check Laravel logs**: Inspect `be/storage/logs/laravel.log` for uncaught exceptions, validation errors, or `AuthorizationService` denials.
- **`stdio` protocol corruption**: Any `echo`, `dump()`, `var_dump()`, or PHP deprecation warning printed to `stdout` will break JSON-RPC framing on `stdio`. Ensure debug output writes strictly to `stderr` or `be/storage/logs/laravel.log`.
- **Remote HTTP `/mcp` behind Nginx (VPS)**: Ensure HTTPS is enforced, apply rate limiting aligned with `MCP_RATE_LIMIT`, and set `proxy_buffering off;` on the `/mcp` location block if using Server-Sent Events (SSE) streaming.
- **Permission denied on `stdio`**: Verify `MCP_ACTOR_USER_ID` is set and refers to an active `User` with the required `Role` / `ProjectPersonnel` permissions.
- **403 / 401 on Remote HTTP**: Confirm `MCP_ENABLED=true`, the Sanctum token has not expired, and the token carries the required ability (`mcp:read`, `mcp:write`, or `mcp:approve`).
