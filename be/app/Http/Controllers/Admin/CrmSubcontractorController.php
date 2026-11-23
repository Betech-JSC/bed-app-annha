<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Constants\Permissions;
use App\Models\Subcontractor;
use App\Models\Project;
use App\Models\GlobalSubcontractor;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class CrmSubcontractorController extends Controller
{
    use CrmAuthorization;
    public function index(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_VIEW);
        // Gom nhóm theo từng nhà thầu (tránh trùng dòng khi làm nhiều công trình và không gọi N+1 accessor)
        $groupQuery = DB::table('subcontractors')
            ->selectRaw('LOWER(TRIM(name)) as group_key, MAX(name) as name, MAX(category) as category, MAX(global_subcontractor_id) as global_subcontractor_id, COUNT(*) as projects_count, COALESCE(SUM(total_quote), 0) as total_quote, COALESCE(SUM(total_paid), 0) as total_paid, COALESCE(SUM(advance_payment), 0) as advance_payment, MAX(created_at) as latest_created_at')
            ->groupByRaw('LOWER(TRIM(name))');

        if ($projectId = $request->get('project_id')) {
            $groupQuery->where('project_id', $projectId);
        }
        if ($progressStatus = $request->get('progress_status')) {
            $groupQuery->where('progress_status', $progressStatus);
        }
        if ($search = $request->get('search')) {
            $groupQuery->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")->orWhere('category', 'like', "%{$search}%");
            });
        }
        if ($paymentStatus = $request->get('payment_status')) {
            match ($paymentStatus) {
                'completed' => $groupQuery->havingRaw('COALESCE(SUM(total_quote), 0) > 0 AND COALESCE(SUM(total_paid), 0) >= COALESCE(SUM(total_quote), 0)'),
                'partial' => $groupQuery->havingRaw('COALESCE(SUM(total_paid), 0) > 0 AND (COALESCE(SUM(total_quote), 0) <= 0 OR COALESCE(SUM(total_paid), 0) < COALESCE(SUM(total_quote), 0))'),
                'pending' => $groupQuery->havingRaw('COALESCE(SUM(total_paid), 0) <= 0'),
                default => null,
            };
        }

        // Bọc fromSub để Laravel đếm tổng số dòng phân trang chính xác khi có GROUP BY + HAVING
        $subcontractors = DB::query()->fromSub($groupQuery, 'grouped')
            ->orderByDesc('total_quote')
            ->orderByDesc('latest_created_at')
            ->paginate(20)->withQueryString()->through(function ($row) {
                $totalQuote = (float) $row->total_quote;
                $totalPaid = (float) $row->total_paid;
                return [
                    'group_key' => $row->group_key,
                    'name' => $row->name,
                    'category' => $row->category,
                    'projects_count' => (int) $row->projects_count,
                    'total_quote' => $totalQuote,
                    'total_paid' => $totalPaid,
                    'advance_payment' => (float) $row->advance_payment,
                    'remaining_amount' => max(0.0, $totalQuote - $totalPaid),
                    'payment_status' => ($totalQuote > 0 && $totalPaid >= $totalQuote) ? 'completed' : ($totalPaid > 0 ? 'partial' : 'pending'),
                ];
            });

        // Stats (unique subcontractor count across projects)
        $totalSubs = (int) Subcontractor::selectRaw('COUNT(DISTINCT LOWER(TRIM(name))) as cnt')->value('cnt');
        $totalQuote = Subcontractor::sum('total_quote') ?: 0;
        $totalPaid = Subcontractor::sum('total_paid') ?: 0;
        $inProgress = Subcontractor::where('progress_status', 'in_progress')->count();
        $completed = Subcontractor::where('progress_status', 'completed')->count();
        $delayed = Subcontractor::where('progress_status', 'delayed')->count();

        // Chart: By Progress Status
        $byProgress = Subcontractor::selectRaw('progress_status, COUNT(*) as cnt')
            ->groupBy('progress_status')
            ->get();

        $progressLabels = [
            'not_started' => 'Chưa bắt đầu',
            'in_progress' => 'Đang thi công',
            'completed' => 'Hoàn thành',
            'delayed' => 'Chậm tiến độ',
        ];
        $progressColors = [
            'not_started' => '#9CA3AF',
            'in_progress' => '#3B82F6',
            'completed' => '#10B981',
            'delayed' => '#EF4444',
        ];

        // Chart: By Payment Status
        $byPayment = Subcontractor::selectRaw('payment_status, COUNT(*) as cnt, SUM(total_quote) as total_quote')
            ->groupBy('payment_status')
            ->get();

        $paymentLabels = [
            'pending' => 'Chưa TT',
            'partial' => 'TT 1 phần',
            'completed' => 'Đã TT đủ',
        ];
        $paymentColors = [
            'pending' => '#F59E0B',
            'partial' => '#3B82F6',
            'completed' => '#10B981',
        ];

        // Chart: By Project (Total subcontractor value vs total paid per project)
        $byProject = Subcontractor::with('project:id,name,code')
            ->selectRaw('project_id, SUM(total_quote) as total_quote, SUM(total_paid) as total_paid')
            ->groupBy('project_id')
            ->orderByDesc('total_quote')
            ->limit(8)
            ->get();

        // Chart: Top Subcontractors by Total Quote Value (grouped by subcontractor)
        $topByValue = Subcontractor::selectRaw('MAX(name) as name, SUM(total_quote) as total_quote, SUM(total_paid) as total_paid')
            ->groupByRaw('LOWER(TRIM(name))')
            ->orderByDesc('total_quote')
            ->limit(8)
            ->get();

        // Projects for filter
        $projects = Project::orderByDesc('created_at')->get(['id', 'name', 'code']);
        $activeProjects = Project::where('status', 'in_progress')->orderByDesc('created_at')->get(['id', 'name', 'code']);

        $globalSubcontractors = GlobalSubcontractor::select('id', 'name', 'category', 'bank_name', 'bank_account_number', 'bank_account_name')->orderBy('name')->get();
        $costGroups = \App\Models\CostGroup::where('is_active', true)->orderBy('name')->get(['id', 'name']);

        return Inertia::render('Crm/Subcontractors/Index', [
            'subcontractors' => $subcontractors,
            'activeProjects' => $activeProjects,
            'stats' => [
                'totalSubs' => $totalSubs,
                'totalQuote' => $totalQuote,
                'totalPaid' => $totalPaid,
                'inProgress' => $inProgress,
                'completed' => $completed,
                'delayed' => $delayed,
            ],
            'charts' => [
                'byProgress' => [
                    'labels' => $byProgress->map(fn($s) => $progressLabels[$s->progress_status] ?? $s->progress_status)->toArray(),
                    'data' => $byProgress->pluck('cnt')->toArray(),
                    'colors' => $byProgress->map(fn($s) => $progressColors[$s->progress_status] ?? '#9CA3AF')->toArray(),
                ],
                'byPayment' => [
                    'labels' => $byPayment->map(fn($s) => $paymentLabels[$s->payment_status] ?? $s->payment_status)->toArray(),
                    'data' => $byPayment->pluck('cnt')->toArray(),
                    'colors' => $byPayment->map(fn($s) => $paymentColors[$s->payment_status] ?? '#9CA3AF')->toArray(),
                ],
                'byProject' => [
                    'labels' => $byProject->map(fn($s) => $s->project ? ($s->project->name ?: $s->project->code) : 'Khác')->toArray(),
                    'quotes' => $byProject->pluck('total_quote')->map(fn($v) => (float) $v)->toArray(),
                    'paid' => $byProject->pluck('total_paid')->map(fn($v) => (float) $v)->toArray(),
                ],
                'topByValue' => [
                    'labels' => $topByValue->pluck('name')->toArray(),
                    'quotes' => $topByValue->pluck('total_quote')->map(fn($v) => (float) $v)->toArray(),
                    'paid' => $topByValue->pluck('total_paid')->map(fn($v) => (float) $v)->toArray(),
                ],
            ],
            'projects' => $projects,
            'globalSubcontractors' => $globalSubcontractors,
            'costGroups' => $costGroups,
            'filters' => [
                'search' => $request->get('search', ''),
                'project_id' => $request->get('project_id', ''),
                'progress_status' => $request->get('progress_status', ''),
                'payment_status' => $request->get('payment_status', ''),
            ],
        ]);
    }

    public function detail(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_VIEW);
        $validated = $request->validate(['name' => 'required|string|max:255']);
        $key = mb_strtolower(trim($validated['name']));

        // Eager-load công trình và phiếu chi; map array thủ công để tránh N+1 từ $appends của model
        $rows = Subcontractor::with([
            'project:id,name,code,status',
            'globalSubcontractor:id,name,category,contact_person,phone,bank_name,bank_account_number,bank_account_name',
            'attachments',
            'costs:id,subcontractor_id,cost_group_id',
            'payments' => fn($q) => $q->with('attachments')->orderByDesc('payment_date')->orderByDesc('created_at'),
        ])->whereRaw('LOWER(TRIM(name)) = ?', [$key])->orderByDesc('created_at')->get();

        if ($rows->isEmpty()) {
            return response()->json(['subcontractor' => null, 'projects' => []]);
        }

        $projects = $rows->map(fn($sub) => $this->formatProjectDetail($sub))->values();
        $first = $rows->first();
        $gs = $first->globalSubcontractor;
        $totalQuote = (float) $projects->sum('total_quote');
        $totalPaid = (float) $projects->sum('total_paid');

        return response()->json([
            'subcontractor' => [
                'name' => $first->name, 'category' => $first->category ?: $gs?->category,
                'bank_name' => $first->bank_name ?: $gs?->bank_name,
                'bank_account_number' => $first->bank_account_number ?: $gs?->bank_account_number,
                'bank_account_name' => $first->bank_account_name ?: $gs?->bank_account_name,
                'contact_person' => $gs?->contact_person, 'phone' => $gs?->phone,
                'projects_count' => $projects->count(),
                'total_quote' => $totalQuote, 'total_paid' => $totalPaid,
                'total_advance' => (float) $projects->sum('advance_amount'),
                'remaining_amount' => max(0.0, $totalQuote - $totalPaid),
                'pending_amount' => (float) $projects->sum('pending_amount'),
                'payment_status' => ($totalQuote > 0 && $totalPaid >= $totalQuote) ? 'completed' : ($totalPaid > 0 ? 'partial' : 'pending'),
            ],
            'projects' => $projects,
        ]);
    }

    private function formatProjectDetail(Subcontractor $sub): array
    {
        $paidPayments = $sub->payments->whereIn('status', ['paid', 'accountant_confirmed']);
        $pendingAmount = (float) $sub->payments->whereIn('status', ['pending_management_approval', 'pending_accountant_confirmation'])->sum('amount');
        // Nếu DB chưa ghi advance_payment riêng, tự cộng các phiếu đã chi có nhãn "tạm ứng"
        $advanceFromPayments = (float) $paidPayments->filter(function ($p) {
            $stage = mb_strtolower($p->payment_stage ?? '');
            return str_contains($stage, 'tạm ứng') || str_contains($stage, 'tam ung');
        })->sum('amount');
        $totalQuote = (float) $sub->total_quote;
        $totalPaid = (float) $sub->total_paid;

        return [
            'id' => $sub->id, 'project_id' => $sub->project_id, 'global_subcontractor_id' => $sub->global_subcontractor_id,
            'name' => $sub->name, 'category' => $sub->category, 'total_quote' => $totalQuote, 'total_paid' => $totalPaid,
            'advance_amount' => (float) $sub->advance_payment > 0 ? (float) $sub->advance_payment : $advanceFromPayments,
            'remaining_amount' => max(0.0, $totalQuote - $totalPaid), 'pending_amount' => $pendingAmount,
            'payment_status' => $sub->payment_status, 'progress_status' => $sub->progress_status,
            'progress_start_date' => $sub->progress_start_date?->format('Y-m-d'),
            'progress_end_date' => $sub->progress_end_date?->format('Y-m-d'),
            'bank_name' => $sub->bank_name, 'bank_account_number' => $sub->bank_account_number, 'bank_account_name' => $sub->bank_account_name,
            'project' => $sub->project ? ['id' => $sub->project->id, 'name' => $sub->project->name, 'code' => $sub->project->code, 'status' => $sub->project->status] : null,
            'costs' => $sub->costs->map(fn($c) => ['id' => $c->id, 'cost_group_id' => $c->cost_group_id])->values(),
            'attachments' => $sub->attachments->map(fn($a) => ['id' => $a->id, 'original_name' => $a->original_name, 'file_name' => $a->file_name, 'file_url' => $a->file_url, 'file_path' => $a->file_path, 'file_size' => $a->file_size, 'mime_type' => $a->mime_type])->values(),
            'payments' => $sub->payments->map(fn($p) => [
                'id' => $p->id, 'payment_number' => $p->payment_number, 'payment_stage' => $p->payment_stage,
                'amount' => (float) $p->amount, 'payment_date' => $p->payment_date?->format('Y-m-d'),
                'payment_method_label' => $p->payment_method_label, 'description' => $p->description,
                'status' => $p->status, 'status_label' => $p->status_label,
                'attachments' => $p->attachments->map(fn($a) => ['id' => $a->id, 'original_name' => $a->original_name, 'file_name' => $a->file_name, 'file_url' => $a->file_url, 'file_path' => $a->file_path])->values(),
            ])->values(),
        ];
    }

    public function store(Request $request)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_CREATE);
        $validated = $request->validate([
            'project_id' => 'required|exists:projects,id',
            'global_subcontractor_id' => 'nullable|exists:global_subcontractors,id',
            'name' => 'required_without:global_subcontractor_id|string|max:255',
            'category' => 'nullable|string|max:255',
            'total_quote' => 'required|numeric|min:0',
            'bank_name' => 'nullable|string|max:255',
            'bank_account_number' => 'nullable|string|max:255',
            'bank_account_name' => 'nullable|string|max:255',
            'progress_start_date' => 'nullable|date',
            'progress_end_date' => 'nullable|date|after_or_equal:progress_start_date',
            'progress_status' => 'nullable|in:not_started,in_progress,completed,delayed',
            'create_cost' => 'nullable|boolean',
            'cost_group_id' => 'nullable|exists:cost_groups,id',
        ]);

        if (!empty($validated['global_subcontractor_id'])) {
            $gs = GlobalSubcontractor::findOrFail($validated['global_subcontractor_id']);
            $validated['name'] = $gs->name;
            $validated['bank_name'] = $validated['bank_name'] ?? $gs->bank_name;
            $validated['bank_account_number'] = $validated['bank_account_number'] ?? $gs->bank_account_number;
            $validated['bank_account_name'] = $validated['bank_account_name'] ?? $gs->bank_account_name;
        }

        DB::transaction(function () use ($validated, $request, $user) {
            $subData = collect($validated)->except(['create_cost', 'cost_group_id'])->toArray();
            
            $subcontractor = Subcontractor::create([
                ...$subData,
                'advance_payment' => 0,
                'total_paid' => 0,
                'payment_status' => 'pending',
                'progress_status' => $validated['progress_status'] ?? 'not_started',
                'created_by' => $user->id,
            ]);

            // Note: Standalone Cost records with total_quote (contract value) are not created here.
            // Subcontractor payment vouchers (Phiếu chi) are synced automatically via SubcontractorPayment models (đợt thanh toán thực tế).


            // Tạo mới chưa có file cũ nên chỉ cần upload file đính kèm cho bản ghi vừa tạo
            app(\App\Services\AttachmentService::class)->handleCrmUpload(
                $request,
                $subcontractor,
                "subcontractors/{$subcontractor->project_id}/{$subcontractor->id}",
                false
            );
        });

        return redirect()->back()->with('success', 'Đã thêm nhà thầu phụ.');
    }

    public function update(Request $request, $id)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_UPDATE);
        $sub = Subcontractor::findOrFail($id);

        $validated = $request->validate([
            'global_subcontractor_id' => 'nullable|exists:global_subcontractors,id',
            'name' => 'required_without:global_subcontractor_id|string|max:255',
            'category' => 'nullable|string|max:255',
            'total_quote' => 'required|numeric|min:0',
            'bank_name' => 'nullable|string|max:255',
            'bank_account_number' => 'nullable|string|max:255',
            'bank_account_name' => 'nullable|string|max:255',
            'progress_start_date' => 'nullable|date',
            'progress_end_date' => 'nullable|date|after_or_equal:progress_start_date',
            'progress_status' => 'nullable|in:not_started,in_progress,completed,delayed',
        ]);

        if (!empty($validated['global_subcontractor_id'])) {
            $gs = GlobalSubcontractor::findOrFail($validated['global_subcontractor_id']);
            $validated['name'] = $gs->name;
            $validated['bank_name'] = $validated['bank_name'] ?? $gs->bank_name;
            $validated['bank_account_number'] = $validated['bank_account_number'] ?? $gs->bank_account_number;
            $validated['bank_account_name'] = $validated['bank_account_name'] ?? $gs->bank_account_name;
        }

        DB::transaction(function () use ($sub, $validated, $request, $user) {
            $sub->update([...$validated, 'updated_by' => $user->id]);

            // Xóa các file người dùng đã đánh dấu, rồi upload file mới
            app(\App\Services\AttachmentService::class)->handleDeletedRequest($request, $sub);
            app(\App\Services\AttachmentService::class)->handleCrmUpload(
                $request,
                $sub,
                "subcontractors/{$sub->project_id}/{$sub->id}",
                false
            );
        });

        return redirect()->back()->with('success', 'Đã cập nhật nhà thầu phụ.');
    }

    public function destroy($id)
    {
        $user = Auth::guard('admin')->user();
        $this->crmRequire($user, Permissions::SUBCONTRACTOR_DELETE);
        $sub = Subcontractor::findOrFail($id);

        // Detach costs
        \App\Models\Cost::where('subcontractor_id', $sub->id)
            ->update(['subcontractor_id' => null]);

        $sub->delete();

        return redirect()->back()->with('success', 'Đã xóa nhà thầu phụ.');
    }
}
