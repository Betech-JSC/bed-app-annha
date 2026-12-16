# CLAUDE.md — BED CRM (An Nha Construction ERP/CRM)

Root entrypoint auto-loaded by Claude Code. For general coding discipline, also follow [`be/CLAUDE.md`](be/CLAUDE.md) (do not modify or overwrite it). For full MCP architecture, tool contracts, and setup templates, read [`be/docs/MCP_CLAUDE_GUIDE.md`](be/docs/MCP_CLAUDE_GUIDE.md).

## 1. Project Overview

- **Product**: **BED CRM** — Construction ERP/CRM (Quản lý dự án xây dựng, tiến độ WBS, tài chính/ngân sách, vật tư/nhà thầu phụ, phê duyệt & nhân sự).
- **Application Root**: `be/` (Laravel `^11.1`, PHP `^8.2`, Inertia `^1.0`, Vue `^3.2`, Ant Design Vue `4.2.1`, TailwindCSS `^3.4`, Vite `^5.2` with SSR, Sanctum `^4.0`, Reverb `^1.5`, Firebase `^6.1`).
- **Repository Notes**: Mobile app (`fe/`) is excluded via `.gitignore` and is not present in this repo. Locale is single-language Vietnamese (`vi`, see `be/app/Http/Middleware/SetLocale.php` and `be/lang/vi/`).
- **Scale**: 97 Eloquent models (`be/app/Models/`), 62 domain services (`be/app/Services/`), 73 API controllers, 35 Admin Inertia controllers, 9 observers (`be/app/Observers/`), 22 CRM Vue modules (`be/resources/js/Pages/Crm/`).

## 2. MCP Server Discovery & Connection

> **Status**: **Live / Implemented** (`laravel/mcp` `^0.4.1` installed in `be/composer.json`, root `.mcp.json` configured, `ErpMcpServer` exposing **35 Tools**, **9 Resources**, and **4 Prompts**). Full tool contracts, setup templates, and guardrails are documented in [`be/docs/MCP_CLAUDE_GUIDE.md`](be/docs/MCP_CLAUDE_GUIDE.md).

- **Live Server Inventory**: **35 Tools** (1 System, 10 Read, 8 Projects/Execution, 10 Finance/Procurement, 6 Approvals/Attachments), **9 Resources** (`bedcrm://...`), and **4 Prompts** registered in `be/app/Mcp/Servers/ErpMcpServer.php`.
- **Claude Code Auto-Discovery**: Shared project MCP servers are configured in root `.mcp.json` (committed with env placeholders only — never hardcode tokens). Note that `.claude/` is gitignored in both root `.gitignore` and `be/.gitignore`; keep personal secrets in `.env` or `.claude/settings.local.json`.
- **Local `stdio` Transport**: Runs `php artisan mcp:start bed-crm` inside `be/` with `MCP_ENABLED=true` and `MCP_ACTOR_USER_ID=<id>` for local database/workflow work.
- **Remote Streamable HTTP Transport**: Connects to `POST /mcp` using a scoped, expiring Sanctum Bearer token (`php artisan mcp:token <user_id> --abilities=mcp:read --expires=7d`) with abilities (`mcp:read`, `mcp:write`, `mcp:approve`) + `AuthorizationService` RBAC checks + `throttle:mcp` rate limiting.

## 3. When to Use MCP Tools vs. Direct File Editing

| Task Type | Use | Why |
|---|---|---|
| Reading/updating CRM/ERP records (dự án, ngân sách, chi phí, phiếu vật tư, nghiệm thu, phê duyệt) | **MCP Resources & Tools** | Preserves domain service invariants, RBAC (`AuthorizationService::can()`), validation, and `activity_logs` auditing. |
| Modifying source code, migrations, Vue pages, tests, or docs | **Direct file editing** (`be/`) | Standard code development workflow verified via PHPUnit, Larastan, and Vite build. |

Never bypass domain services with ad-hoc tinker/SQL scripts to mutate ERP business data when an MCP tool or service method exists.

### Standard MCP Operating Loop

1. **Inspect** — Read current state & RBAC scope via MCP Resources (`bedcrm://...`) or `list_*` / `get_*` tools.
2. **Validate / Dry-Run** — Preview mutations with `dry_run: true` to check validation rules, totals, and observer side effects.
3. **Confirm** — Get explicit human approval before any financial write, approval transition, or deletion.
4. **Execute** — Apply via domain service tools (new approvable records always start in `draft`).
5. **Verify & Audit** — Re-read the resource to confirm state and verify `activity_logs` (`log_type = 'mcp_audit'`).

## 4. Mandatory Safety Guardrails (BED CRM Specific)

1. **`Model::unguard()` Is Global (`be/app/Providers/AppServiceProvider.php:28`)**: Mass-assignment protection is disabled globally. Every MCP write tool and controller MUST validate and strictly whitelist allowed fields (never allow arbitrary overwrite of `status`, `approved_by`, `owner`, or computed totals).
2. **`dry_run: true` Before High-Impact Writes**: Always run `dry_run` / preview and obtain explicit human confirmation before executing financial mutations (chi phí, ngân sách, hợp đồng, thanh toán), approval transitions, or destructive operations.
3. **`draft`-First Creation & `ApprovalActionService` Only**: All new approvable records must be created in `draft` status. State transitions (`submit`, `approve`, `reject`, `request_revert`) must go strictly through `ApprovalActionService` with dedicated approval scope — never by directly mutating `status`.
4. **No `forceDelete` (Incomplete `SoftDeletes`)**: Only 35/97 models use `SoftDeletes`. Block `forceDelete` completely and treat deletions on non-soft-deletable models as irreversible.
5. **Strict Secret & PII Redaction**: Never read, log, or return sensitive keys from `Setting` (`gemini_api_key`, `openai_api_key` — see `be/app/Services/AiChatService.php:23-28`) or private fields from `User` (`fcm_token`, `kyc_documents`).
6. **Observer, FCM & Reverb Side-Effect Awareness**: 9 Observers + `Approvable` (24 models) fire on model events. Notably, `CostObserver` sends live FCM/Reverb push notifications, triggers budget overrun alerts, and **cascade-deletes** linked `EquipmentPurchase`, `Equipment`, `EquipmentRental`, and `EquipmentAllocation` records. Dry-runs must suppress external side effects.
7. **Service-Layer Facade & Audit Logging**: Route writes through domain services (`ProjectService`, `ProjectTaskService`, `ApprovalActionService`, `MaterialBillService`, `FinancialService`, `ProjectBudgetService`), enforce `AuthorizationService::can($user, $permission, $project)`, and log every MCP write to `activity_logs` (`log_type = 'mcp_audit'`).

## 5. Verification Commands

Run all backend/frontend checks from `be/`:

```bash
# Backend tests (PHPUnit)
cd be && php artisan test

# Static analysis (Larastan / PHPStan — config: be/phpstan.neon)
cd be && vendor/bin/phpstan analyse

# Frontend client + SSR production build (Vue 3 + Inertia + Vite)
cd be && yarn build

# Frontend formatting / lint fix
cd be && yarn fix-code-style
```

## 6. Key Documentation References

- [`be/CLAUDE.md`](be/CLAUDE.md) — General LLM coding & surgical-change guidelines.
- [`be/docs/MCP_CLAUDE_GUIDE.md`](be/docs/MCP_CLAUDE_GUIDE.md) — Full MCP architecture, `.mcp.json` / Claude Desktop setup, tool/resource/prompt catalog, operating protocol, and troubleshooting.
- [`be/docs/MCP_IMPLEMENTATION_PLAN.md`](be/docs/MCP_IMPLEMENTATION_PLAN.md) — Phased Master Implementation Plan (Phase 0 → Phase 6) with exact file blueprints, test matrices, and copy-paste handoff prompts.
- [`be/docs/AUTHORIZATION_SERVICE.md`](be/docs/AUTHORIZATION_SERVICE.md) & [`be/docs/RBAC_SYSTEM.md`](be/docs/RBAC_SYSTEM.md) — Project-scoped RBAC & permissions model.
- [`be/docs/FINANCIAL_CALCULATION.md`](be/docs/FINANCIAL_CALCULATION.md) — Financial formulas & cost/budget calculation rules.
