<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ApprovedBillsExport implements FromArray, WithTitle, ShouldAutoSize, WithStyles
{
    protected array $bills;
    protected string $reportTitle;

    public function __construct(array $bills, string $reportTitle = 'DANH SÁCH BILL ĐÃ DUYỆT')
    {
        $this->bills = $bills;
        $this->reportTitle = $reportTitle;
    }

    public function title(): string
    {
        return 'Bills Đã Duyệt';
    }

    public function array(): array
    {
        $rows = [
            [$this->reportTitle],
            ['Ngày xuất báo cáo: ' . now()->format('d/m/Y H:i')],
            [''],
            [
                'STT', 'Mã phiếu', 'Tên bill / Nội dung', 'Loại phiếu',
                'Dự án (DA)', 'Nhóm chi phí', 'Đối tác / NCC',
                'Số tiền (VNĐ)', 'Ngày chi / lập', 'Người tạo',
                'BĐH duyệt', 'Kế toán duyệt', 'Trạng thái', 'Ghi chú'
            ]
        ];

        $stt = 1;
        $totalAmount = 0;

        foreach ($this->bills as $b) {
            $amount = (float) ($b['amount'] ?? 0);
            $totalAmount += $amount;
            $rows[] = [
                $stt++,
                $b['code'] ?? '—',
                $b['name'] ?? '—',
                $b['type_label'] ?? '—',
                $b['project_name'] ?? 'Chi phí công ty',
                $b['category_label'] ?? '—',
                $b['partner_name'] ?? '—',
                number_format($amount, 0, ',', '.') . ' đ',
                $b['date'] ?? '—',
                $b['creator_name'] ?? '—',
                $b['management_approver'] ?? '—',
                $b['accountant_approver'] ?? '—',
                $b['status_label'] ?? '—',
                $b['description'] ?? '—'
            ];
        }

        $rows[] = [''];
        $rows[] = ['', '', '', '', '', '', 'TỔNG CỘNG:', number_format($totalAmount, 0, ',', '.') . ' đ'];
        return $rows;
    }

    public function styles(Worksheet $sheet)
    {
        $sheet->mergeCells('A1:N1');
        $sheet->mergeCells('A2:N2');

        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(15)->getColor()->setRGB('1B4F72');
        $sheet->getStyle('A2')->getFont()->setItalic(true)->setSize(10)->getColor()->setRGB('555555');

        // Bật tính năng AutoFilter cho dòng tiêu đề để người dùng lọc theo DA dễ dàng
        $sheet->setAutoFilter('A4:N4');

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
