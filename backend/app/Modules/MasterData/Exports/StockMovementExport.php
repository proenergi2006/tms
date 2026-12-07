<?php

namespace App\Modules\MasterData\Exports;

use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

/**
 * Ekspor riwayat stok satu sparepart. Baris ditulis manual lewat AfterSheet
 * (setCellValueExplicit), bukan FromArray — alasannya sama dengan
 * FleetProfitabilityExport: nilai 0 (mis. stok sesudah = 0) hilang lewat
 * perbandingan longgar PhpSpreadsheet::fromArray().
 */
class StockMovementExport implements ShouldAutoSize, WithEvents, WithHeadings
{
    public function __construct(private readonly array $rows) {}

    public function headings(): array
    {
        return ['Tanggal', 'Tipe', 'Perubahan', 'Stok Sebelum', 'Stok Sesudah', 'WO', 'Oleh', 'Catatan'];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $sheet->getStyle(1)->getFont()->setBold(true);

                $r = 2;
                foreach ($this->rows as $row) {
                    $sheet->setCellValueExplicit("A{$r}", $row['date'], DataType::TYPE_STRING);
                    $sheet->setCellValueExplicit("B{$r}", $row['type'], DataType::TYPE_STRING);
                    $sheet->setCellValueExplicit("C{$r}", $row['qty_change'], DataType::TYPE_NUMERIC);
                    $sheet->setCellValueExplicit("D{$r}", $row['stock_before'], DataType::TYPE_NUMERIC);
                    $sheet->setCellValueExplicit("E{$r}", $row['stock_after'], DataType::TYPE_NUMERIC);
                    $sheet->setCellValueExplicit("F{$r}", (string) ($row['work_order_id'] ?? ''), DataType::TYPE_STRING);
                    $sheet->setCellValueExplicit("G{$r}", $row['user'], DataType::TYPE_STRING);
                    $sheet->setCellValueExplicit("H{$r}", $row['notes'], DataType::TYPE_STRING);
                    $r++;
                }
            },
        ];
    }
}
