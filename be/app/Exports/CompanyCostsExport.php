<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class CompanyCostsExport implements FromArray, WithTitle, ShouldAutoSize, WithStyles
{
    protected $costs;

    public function __construct($costs)
    {
        $this->costs = $costs;
    }

    public function title(): string
    {
        return 'Chi Phí Công Ty';
    }

    public function array(): array
    {
        $rows = [
            ['BÁO CÁO TỔNG HỢP CHI PHÍ CÔNG TY'],
            ['Ngày xuất báo cáo: ' . now()->format('d/m/Y H:i')],
            [''],
            [
                'STT', 'Tên khoản chi', 'Phân loại', 'Nhóm chi phí',
                'Đối tác / Nhà cung cấp', 'Số tiền (VNĐ)', 'Ngày chi',
                'Người tạo', 'BĐH duyệt', 'Kế toán duyệt', 'Trạng thái', 'Ghi chú'
            ]
        ];

        $stt = 1;
        $totalAmount = 0;

        foreach ($this->costs as $c) {
            $amount = (float) ($c->amount ?? 0);
            $totalAmount += $amount;

            $catLabel = match ($c->expense_category) {
                'capex'   => 'CAPEX',
                'opex'    => 'OPEX',
                'payroll' => 'Lương',
                default   => $c->expense_category ? strtoupper($c->expense_category) : '—'
            };

            $statusLabel = match ($c->status) {
                'draft'                        => 'Nháp',
                'pending_management_approval'  => 'Chờ BĐH duyệt',
                'pending_accountant_approval'  => 'Chờ KT xác nhận',
                'approved'                     => 'Đã thanh toán',
                'rejected'                     => 'Từ chối',
                default                        => $c->status
            };

            $mgmt = $c->managementApprover ? ($c->managementApprover->name . ($c->management_approved_at ? ' (' . $c->management_approved_at->format('d/m/Y') . ')' : '')) : '—';
            $acc = $c->accountantApprover ? ($c->accountantApprover->name . ($c->accountant_approved_at ? ' (' . $c->accountant_approved_at->format('d/m/Y') . ')' : '')) : '—';

            $rows[] = [
                $stt++,
                $c->name ?? '—',
                $catLabel,
                $c->costGroup?->name ?? '—',
                $c->supplier?->name ?? '—',
                $amount,
                $c->cost_date ? \Carbon\Carbon::parse($c->cost_date)->format('d/m/Y') : '—',
                $c->creator?->name ?? '—',
                $mgmt,
                $acc,
                $statusLabel,
                $c->description ?? '—'
            ];
        }

        $rows[] = [''];
        $rows[] = ['', '', '', '', 'TỔNG CỘNG:', $totalAmount];
        return $rows;
    }

    public function styles(Worksheet $sheet)
    {
        $sheet->mergeCells('A1:L1');
        $sheet->mergeCells('A2:L2');

        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(15)->getColor()->setRGB('1B4F72');
        $sheet->getStyle('A2')->getFont()->setItalic(true)->setSize(10)->getColor()->setRGB('555555');

        // Bật tính năng AutoFilter của Excel cho dòng tiêu đề từ cột A đến L
        $sheet->setAutoFilter('A4:L4');

        $highestRow = $sheet->getHighestRow();
        // Định dạng số có dấu phân cách hàng nghìn cho cột F (Số tiền) và căn phải
        $sheet->getStyle('F5:F' . $highestRow)->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle('F5:F' . $highestRow)->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
        $sheet->getStyle('E' . $highestRow . ':F' . $highestRow)->getFont()->setBold(true);

        return [
            4 => [
                'font' => ['bold' => true, 'color' => ['rgb' => '1B4F72']],
                'fill' => [
                    'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                    'startColor' => ['rgb' => 'E8F4F8']
                ]
            ],
        ];
    }
}
