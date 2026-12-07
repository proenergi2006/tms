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
 * Ekspor rekap losses/susut BBM per driver — lihat
 * FuelLossReportController::buildReport() untuk agregasinya. Sama pola
 * dengan ShipmentReportExport/FleetProfitabilityExport: baris ditulis
 * manual lewat AfterSheet (bukan FromArray) supaya nilai 0 yang SAH (mis.
 * driver tanpa losses sama sekali) tidak ikut kosong keliru akibat
 * perbandingan `==` longgar FromArray terhadap $nullValue.
 */
class FuelLossReportExport implements ShouldAutoSize, WithEvents, WithHeadings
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
            'Total Muatan (L)', 'Total Realisasi (L)', 'Total Selisih (L)', 'Selisih (%)',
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
                    $sheet->getStyle("D2:G{$lastRow}")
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
        $sheet->setCellValueExplicit("D{$rowNumber}", $row['total_muatan_liter'], DataType::TYPE_NUMERIC);
        $sheet->setCellValueExplicit("E{$rowNumber}", $row['total_realisasi_liter'], DataType::TYPE_NUMERIC);
        $sheet->setCellValueExplicit("F{$rowNumber}", $row['total_selisih_liter'], DataType::TYPE_NUMERIC);

        if ($row['loss_percent'] === null) {
            $sheet->setCellValueExplicit("G{$rowNumber}", '', DataType::TYPE_STRING);
        } else {
            $sheet->setCellValueExplicit("G{$rowNumber}", $row['loss_percent'], DataType::TYPE_NUMERIC);
        }
    }
}
