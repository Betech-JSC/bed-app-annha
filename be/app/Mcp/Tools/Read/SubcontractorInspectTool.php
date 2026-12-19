<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Read;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Models\GlobalSubcontractor;
use App\Models\Project;
use App\Models\Subcontractor;
use App\Models\SubcontractorContract;
use App\Models\SubcontractorPayment;
use App\Models\SubcontractorProgress;
use App\Services\AuthorizationService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class SubcontractorInspectTool extends Tool
{
    protected string $name = 'subcontractor_inspect';

    protected string $title = 'Kiểm tra nhà thầu phụ, hợp đồng & thanh toán (Read-Only)';

    protected string $description = 'Tra cứu danh sách nhà thầu phụ (Subcontractor / GlobalSubcontractor) toàn công ty hoặc theo dự án, kèm hợp đồng (SubcontractorContract), thanh toán (SubcontractorPayment) và tiến độ (SubcontractorProgress). 100% chỉ đọc, không ghi DB.';

    /**
     * @param  JsonSchemaTypeFactory  $schema
     * @return array<string, mixed>
     */
    public function schema($schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Lọc theo ID dự án cụ thể (tùy chọn; bỏ trống để xem toàn công ty trong phạm vi quyền RBAC).'),
            'search' => $schema->string()->description('Tìm kiếm theo tên, hạng mục, người liên hệ, số điện thoại hoặc mã số thuế nhà thầu phụ.'),
            'progress_status' => $schema->string()->description('Lọc theo trạng thái tiến độ (not_started, in_progress, completed, delayed).'),
            'payment_status' => $schema->string()->description('Lọc theo trạng thái thanh toán (pending, partial, completed).'),
            'include_contracts' => $schema->boolean()->description('Có kèm danh sách hợp đồng nhà thầu phụ hay không (mặc định true).'),
            'include_payments' => $schema->boolean()->description('Có kèm lịch sử thanh toán nhà thầu phụ hay không (mặc định true).'),
            'include_progress' => $schema->boolean()->description('Có kèm lịch sử báo cáo tiến độ nhà thầu phụ hay không (mặc định false).'),
            'include_cancelled' => $schema->boolean()->description('Có bao gồm hợp đồng / phiếu thanh toán đã hủy (cancelled) hoặc bị từ chối (rejected) hay không (mặc định false).'),
            'page' => $schema->integer()->description('Số trang (mặc định 1).')->min(1),
            'per_page' => $schema->integer()->description('Số bản ghi mỗi trang (mặc định 20, tối đa 100).')->min(1)->max(100),
        ];
    }

    public function handle(Request $request, McpAuthorizer $authorizer, AuthorizationService $authz): Response
    {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $projectId = $request->get('project_id') !== null ? (int) $request->get('project_id') : null;
        $project = null;
        $accessibleProjectIds = null;

        if ($projectId !== null && $projectId > 0) {
            $project = Project::find($projectId);
            if (! $project instanceof Project) {
                return Response::error("Không tìm thấy dự án #{$projectId}.");
            }

            $canViewProject = $authz->can($ctx->user, Permissions::SUBCONTRACTOR_VIEW, $project)
                || $authz->can($ctx->user, Permissions::SUBCONTRACTOR_PAYMENT_VIEW, $project);

            if (! $canViewProject) {
                return Response::error("Người dùng không có quyền 'subcontractor.view' hoặc 'subcontractor_payment.view' cho dự án #{$project->id}.");
            }
        } else {
            $hasGlobalView = $authz->can($ctx->user, Permissions::SUBCONTRACTOR_VIEW)
                || $authz->can($ctx->user, Permissions::SUBCONTRACTOR_PAYMENT_VIEW);

            if (! $hasGlobalView) {
                $userId = $ctx->user->id;
                $candidateProjects = Project::query()
                    ->where(function ($q) use ($userId) {
                        $q->where('customer_id', $userId)
                            ->orWhere('project_manager_id', $userId)
                            ->orWhere('supervisor_id', $userId)
                            ->orWhereHas('personnel', function ($pq) use ($userId) {
                                $pq->where('user_id', $userId);
                            });
                    })
                    ->get();

                $accessibleProjectIds = $candidateProjects
                    ->filter(fn (Project $p): bool => $authz->can($ctx->user, Permissions::SUBCONTRACTOR_VIEW, $p)
                        || $authz->can($ctx->user, Permissions::SUBCONTRACTOR_PAYMENT_VIEW, $p))
                    ->pluck('id')
                    ->values()
                    ->all();

                if ($accessibleProjectIds === []) {
                    return Response::error("Người dùng không có quyền 'subcontractor.view' hoặc 'subcontractor_payment.view'.");
                }
            }
        }

        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(100, (int) $request->get('per_page', 20)));
        $search = $request->get('search');
        $progressStatus = $request->get('progress_status');
        $paymentStatus = $request->get('payment_status');
        $includeContracts = (bool) $request->get('include_contracts', true);
        $includePayments = (bool) $request->get('include_payments', true);
        $includeProgress = (bool) $request->get('include_progress', false);
        $includeCancelled = filter_var($request->get('include_cancelled', false), FILTER_VALIDATE_BOOLEAN);

        $eagerLoads = [
            'project:id,code,name',
            'globalSubcontractor:id,name,category,contact_person,phone,email,tax_code,address',
        ];

        if ($includeContracts) {
            $eagerLoads['contracts'] = function ($q) use ($includeCancelled) {
                if (! $includeCancelled) {
                    $q->where(fn ($sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
                }
                $q->orderByDesc('contract_date')->orderByDesc('id');
            };
        }

        if ($includePayments) {
            $eagerLoads['payments'] = function ($q) use ($includeCancelled) {
                if (! $includeCancelled) {
                    $q->where(fn ($sq) => $sq->whereNull('status')->orWhereNotIn('status', ['cancelled', 'rejected']));
                }
                $q->orderByDesc('payment_date')->orderByDesc('id');
            };
        }

        if ($includeProgress) {
            $eagerLoads['progress'] = function ($q) {
                $q->orderByDesc('progress_date')->orderByDesc('id');
            };
        }

        // Pure read-only Eloquent query — never call recalculateFinancials() or syncMainCostStatus()
        $query = Subcontractor::query()
            ->with($eagerLoads)
            ->orderByDesc('total_quote')
            ->orderByDesc('id');

        if ($project instanceof Project) {
            $query->where('project_id', $project->id);
        } elseif ($accessibleProjectIds !== null) {
            $query->whereIn('project_id', $accessibleProjectIds);
        } else {
            $query->whereHas('project');
        }

        if (is_string($progressStatus) && trim($progressStatus) !== '') {
            $query->where('progress_status', trim($progressStatus));
        }

        if (is_string($paymentStatus) && trim($paymentStatus) !== '') {
            $query->where('payment_status', trim($paymentStatus));
        }

        if (is_string($search) && trim($search) !== '') {
            $keyword = trim($search);
            $query->where(function ($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('category', 'like', "%{$keyword}%")
                    ->orWhereHas('globalSubcontractor', function ($gq) use ($keyword) {
                        $gq->where('name', 'like', "%{$keyword}%")
                            ->orWhere('contact_person', 'like', "%{$keyword}%")
                            ->orWhere('phone', 'like', "%{$keyword}%")
                            ->orWhere('tax_code', 'like', "%{$keyword}%");
                    });
            });
        }

        $summaryRow = (clone $query)
            ->reorder()
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(total_quote), 0) as total_quote, COALESCE(SUM(total_paid), 0) as total_paid, COALESCE(SUM(advance_payment), 0) as total_advance')
            ->first();

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $items = $paginator->getCollection()->map(function (Subcontractor $sub) use ($includeContracts, $includePayments, $includeProgress): array {
            $totalQuote = (float) $sub->total_quote;
            $totalPaid = (float) $sub->total_paid;
            $remainingAmount = round($totalQuote - $totalPaid, 2);
            $paymentPct = $totalQuote > 0 ? round(($totalPaid / $totalQuote) * 100, 2) : 0.0;

            $row = [
                'id' => $sub->id,
                'uuid' => $sub->uuid,
                'project_id' => $sub->project_id,
                'project' => $sub->project ? [
                    'id' => $sub->project->id,
                    'code' => $sub->project->code,
                    'name' => $sub->project->name,
                ] : null,
                'global_subcontractor_id' => $sub->global_subcontractor_id,
                'global_subcontractor' => $sub->globalSubcontractor ? [
                    'id' => $sub->globalSubcontractor->id,
                    'name' => $sub->globalSubcontractor->name,
                    'category' => $sub->globalSubcontractor->category,
                    'contact_person' => $sub->globalSubcontractor->contact_person,
                    'phone' => $sub->globalSubcontractor->phone,
                    'email' => $sub->globalSubcontractor->email,
                    'tax_code' => $sub->globalSubcontractor->tax_code,
                    'address' => $sub->globalSubcontractor->address,
                ] : null,
                'name' => $sub->name,
                'category' => $sub->category,
                'total_quote' => $totalQuote,
                'advance_payment' => (float) $sub->advance_payment,
                'total_paid' => $totalPaid,
                'remaining_amount' => $remainingAmount,
                'payment_percentage' => $paymentPct,
                'progress_start_date' => $sub->progress_start_date?->toDateString(),
                'progress_end_date' => $sub->progress_end_date?->toDateString(),
                'progress_status' => $sub->progress_status,
                'payment_status' => $sub->payment_status,
            ];

            if ($includeContracts) {
                $row['contracts'] = $sub->contracts->map(fn (SubcontractorContract $c): array => [
                    'id' => $c->id,
                    'project_id' => $c->project_id,
                    'contract_number' => $c->contract_number,
                    'contract_name' => $c->contract_name,
                    'contract_date' => $c->contract_date?->toDateString(),
                    'start_date' => $c->start_date?->toDateString(),
                    'end_date' => $c->end_date?->toDateString(),
                    'contract_value' => (float) $c->contract_value,
                    'advance_payment' => (float) $c->advance_payment,
                    'retention' => (float) $c->retention,
                    'retention_percentage' => (float) $c->retention_percentage,
                    'payment_method' => $c->payment_method,
                    'status' => $c->status,
                ])->values()->all();
            }

            if ($includePayments) {
                $row['payments'] = $sub->payments->map(fn (SubcontractorPayment $p): array => [
                    'id' => $p->id,
                    'project_id' => $p->project_id,
                    'payment_number' => $p->payment_number,
                    'payment_stage' => $p->payment_stage,
                    'amount' => (float) $p->amount,
                    'accepted_volume' => $p->accepted_volume !== null ? (float) $p->accepted_volume : null,
                    'payment_date' => $p->payment_date?->toDateString(),
                    'payment_method' => $p->payment_method,
                    'reference_number' => $p->reference_number,
                    'description' => $p->description,
                    'status' => $p->status,
                    'status_label' => $p->status_label,
                    'paid_at' => $p->paid_at?->toIso8601String(),
                ])->values()->all();
            }

            if ($includeProgress) {
                $row['progress_records'] = $sub->progress->map(fn (SubcontractorProgress $pr): array => [
                    'id' => $pr->id,
                    'project_id' => $pr->project_id,
                    'subcontractor_contract_id' => $pr->subcontractor_contract_id,
                    'progress_date' => $pr->progress_date?->toDateString(),
                    'planned_progress' => (float) $pr->planned_progress,
                    'actual_progress' => (float) $pr->actual_progress,
                    'completed_volume' => $pr->completed_volume !== null ? (float) $pr->completed_volume : null,
                    'volume_unit' => $pr->volume_unit,
                    'work_description' => $pr->work_description,
                    'issues_and_risks' => $pr->issues_and_risks,
                    'status' => $pr->status,
                ])->values()->all();
            }

            return $row;
        })->values()->all();

        $totalQuoteSum = (float) ($summaryRow->total_quote ?? 0);
        $totalPaidSum = (float) ($summaryRow->total_paid ?? 0);

        $summary = [
            'total_subcontractors' => (int) ($summaryRow->total_count ?? 0),
            'total_quote' => $totalQuoteSum,
            'total_advance_payment' => (float) ($summaryRow->total_advance ?? 0),
            'total_paid' => $totalPaidSum,
            'total_remaining' => round($totalQuoteSum - $totalPaidSum, 2),
        ];

        if ($project === null && $accessibleProjectIds === null) {
            $summary['global_catalog_count'] = GlobalSubcontractor::query()->count();
        }

        return Response::json([
            'project' => $project ? [
                'id' => $project->id,
                'code' => $project->code,
                'name' => $project->name,
            ] : null,
            'data' => $items,
            'summary' => $summary,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}
