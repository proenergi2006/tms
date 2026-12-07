<?php

namespace App\Modules\Shipment\Exports;

use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Ekspor rekap keterlambatan loading/tiba per driver — lihat
 * SlaReportController::buildReport() untuk agregasinya. Sama pola dengan
 * FuelLossReportExport: baris ditulis manual lewat AfterSheet (bukan
 * FromArray) supaya nilai 0 yang SAH (mis. driver tanpa keterlambatan sama
 * sekali) tidak ikut kosong keliru akibat perbandingan `==` longgar
 * FromArray terhadap $nullValue.
 */
class SlaReportExport implements ShouldAutoSize, WithEvents, WithHeadings
{
    public function __construct(private readonly array $rows) {}

    public function rows(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return [
            'Driver', 'Cabang', 'Jumlah Pengiriman',
            'Loading Dievaluasi', 'Loading Terlambat', 'Rata-rata Selisih Loading (menit)',
            'Tiba Dievaluasi', 'Tiba Terlambat', 'Rata-rata Selisih Tiba (menit)',
            'Keterlambatan (%)',
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $sheet->getStyle(1)->getFont()->setBold(true);

                $rowNumber = 2;
                foreach ($this->rows as $row) {
                    $this->writeRow($sheet, $rowNumber, $row);
                    $rowNumber++;
                }

                $lastRow = $rowNumber - 1;
                if ($lastRow >= 2) {
                    $sheet->getStyle("C2:J{$lastRow}")
                        ->getNumberFormat()
                        ->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
                }
            },
        ];
    }

    private function writeRow(Worksheet $sheet, int $rowNumber, array $row): void
    {
        $sheet->setCellValueExplicit("A{$rowNumber}", $row['driver_nama'], DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("B{$rowNumber}", $row['branch'] ?? '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("C{$rowNumber}", $row['shipment_count'], DataType::TYPE_NUMERIC);
        $sheet->setCellValueExplicit("D{$rowNumber}", $row['loading_evaluated_count'], DataType::TYPE_NUMERIC);
        $sheet->setCellValueExplicit("E{$rowNumber}", $row['late_loading_count'], DataType::TYPE_NUMERIC);
        $this->writeNullableNumber($sheet, "F{$rowNumber}", $row['avg_selisih_loading_menit']);
        $sheet->setCellValueExplicit("G{$rowNumber}", $row['tiba_evaluated_count'], DataType::TYPE_NUMERIC);
        $sheet->setCellValueExplicit("H{$rowNumber}", $row['late_tiba_count'], DataType::TYPE_NUMERIC);
        $this->writeNullableNumber($sheet, "I{$rowNumber}", $row['avg_selisih_tiba_menit']);
        $this->writeNullableNumber($sheet, "J{$rowNumber}", $row['late_percent']);
    }

    private function writeNullableNumber(Worksheet $sheet, string $cell, ?float $value): void
    {
        if ($value === null) {
            $sheet->setCellValueExplicit($cell, '', DataType::TYPE_STRING);
        } else {
            $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_NUMERIC);
        }
    }
}
