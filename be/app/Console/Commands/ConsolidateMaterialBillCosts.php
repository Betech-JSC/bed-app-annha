<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\MaterialBill;
use App\Models\Cost;
use App\Models\Attachment;
use Illuminate\Support\Facades\DB;

class ConsolidateMaterialBillCosts extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'materials:consolidate-bill-costs {--dry-run : Chạy thử nghiệm xem trước danh sách gộp mà không sửa DB} {--project= : Giới hạn theo ID dự án}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Gộp các bản ghi Cost bị tách lẻ từ 1 MaterialBill thành 1 Cost tổng duy nhất khớp đúng hóa đơn NCC';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $isDryRun = $this->option('dry-run');
        $projectId = $this->option('project');

        $this->info($isDryRun 
            ? '🔍 [CHẾ ĐỘ THỬ NGHIỆM - DRY-RUN] Đang quét các phiếu nhập bị phân mảnh...' 
            : '🚀 Đang thực thi gộp các phiếu nhập vật tư thành 1 phiếu chi tổng...'
        );

        $query = Cost::query()
            ->whereNotNull('material_bill_id')
            ->select('material_bill_id', DB::raw('COUNT(*) as total_costs'), DB::raw('SUM(amount) as sum_costs'))
            ->groupBy('material_bill_id')
            ->havingRaw('COUNT(*) > 1');

        if ($projectId) {
            $query->where('project_id', $projectId);
        }

        $splitBills = $query->get();

        if ($splitBills->isEmpty()) {
            $this->info('✅ Tuyệt vời! Không có phiếu nhập vật tư nào đang bị phân mảnh thành nhiều dòng chi phí.');
            return 0;
        }

        $this->warn("Tìm thấy {$splitBills->count()} phiếu nhập vật tư đang bị tách thành nhiều dòng chi phí:\n");

        $tableRows = [];
        $consolidatedCount = 0;

        foreach ($splitBills as $item) {
            $bill = MaterialBill::with(['supplier', 'items.material'])->find($item->material_bill_id);
            if (!$bill) continue;

            $costs = Cost::where('material_bill_id', $bill->id)->orderBy('id')->get();
            $billCode = $bill->bill_number ?? ('#' . $bill->id);
            $supplierName = $bill->supplier ? $bill->supplier->name : 'Chưa rõ NCC';

            $tableRows[] = [
                'Bill ID'       => $bill->id,
                'Số phiếu'      => $billCode,
                'NCC'           => $supplierName,
                'Số dòng cũ'    => $costs->count(),
                'Tổng tiền Bill'=> number_format($bill->total_amount) . ' đ',
                'Tổng tiền Cost'=> number_format($item->sum_costs) . ' đ',
            ];

            if (!$isDryRun) {
                DB::transaction(function () use ($bill, $costs, $billCode, $supplierName) {
                    $mainCost = $costs->first();
                    $primaryGroupId = $bill->cost_group_id ?: $bill->items->first()?->material?->cost_group_id;

                    // Cập nhật bản ghi chính thành phiếu chi tổng
                    $mainCost->update([
                        'amount'        => (float) $bill->total_amount,
                        'name'          => "Phiếu vật liệu #{$billCode}" . ($supplierName ? " - {$supplierName}" : ''),
                        'cost_group_id' => $primaryGroupId,
                        'supplier_id'   => $bill->supplier_id,
                        'description'   => $bill->notes ?? "Từ phiếu vật tư {$billCode}",
                        'cost_date'     => $bill->bill_date,
                    ]);

                    // Dọn dẹp các bản ghi thừa và giữ lại toàn bộ attachments
                    foreach ($costs->slice(1) as $excess) {
                        Attachment::where('attachable_type', Cost::class)
                            ->where('attachable_id', $excess->id)
                            ->update(['attachable_id' => $mainCost->id]);

                        $excess->delete();
                    }
                });

                $consolidatedCount++;
            }
        }

        $this->table(['Bill ID', 'Số phiếu', 'NCC', 'Số dòng cũ', 'Tổng tiền Bill', 'Tổng tiền Cost'], $tableRows);

        if ($isDryRun) {
            $this->info("\n💡 Trên đây là danh sách xem trước. Chạy lệnh không có cờ `--dry-run` để thực hiện gộp chính thức.");
        } else {
            $this->info("\n✅ Đã gộp thành công {$consolidatedCount} phiếu nhập về 1 dòng chi phí tổng!");
        }

        return 0;
    }
}
