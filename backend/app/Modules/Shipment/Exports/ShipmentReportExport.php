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
 * Ekspor laporan Pengiriman per periode tanggal muat (bulk, lintas driver) —
 * dipakai untuk .xlsx MAUPUN .csv (Excel::download menerima $writerType yang
 * sama untuk kedua format, lihat ShipmentController::export). $rows adalah
 * array shipment mentah dari ShipmentService::listAll() (bentuk sama persis
 * dengan ShipmentResource OSPOD, sudah diperkaya field driver.branch).
 *
 * Baris data ditulis manual lewat AfterSheet (bukan concern FromArray) —
 * pola sama dengan FleetProfitabilityExport: FromArray membandingkan sel
 * dengan $nullValue memakai `==` longgar, jadi volume/durasi bernilai 0 yang
 * SAH ikut kosong secara keliru. setCellValueExplicit() dengan tipe eksplisit
 * tidak kena masalah ini.
 */
class ShipmentReportExport implements ShouldAutoSize, WithEvents, WithHeadings
{
    public function __construct(private readonly array $rows) {}

    /** Dipakai tes (Excel::fake()->assertDownloaded callback) untuk memeriksa data yang diekspor. */
    public function rows(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return [
            'No. DO', 'No. SPJ', 'Status', 'Tanggal Muat',
            'Customer', 'Driver', 'Kendaraan', 'Cabang',
            'Lokasi Muat', 'Lokasi Bongkar', 'Produk',
            'Volume Muatan (L)', 'Realisasi Volume (L)', 'Selisih (L)',
            'Durasi Muat (menit)', 'Durasi Bongkar (menit)', 'Durasi Total (menit)',
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $sheet->getStyle(1)->getFont()->setBold(true);

                $rowNumber = 2;
                foreach ($this->rows as $shipment) {
                    $this->writeRow($sheet, $rowNumber, $shipment);
                    $rowNumber++;
                }

                $lastRow = $rowNumber - 1;
                if ($lastRow >= 2) {
                    $sheet->getStyle("L2:Q{$lastRow}")
                        ->getNumberFormat()
                        ->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
                }
            },
        ];
    }

    private function writeRow(Worksheet $sheet, int $rowNumber, array $shipment): void
    {
        $volumeMuatan = $shipment['volume_muatan_liter'] ?? null;
        $realisasi = $shipment['realisasi_volume_liter'] ?? null;
        $selisih = ($volumeMuatan !== null && $realisasi !== null) ? $realisasi - $volumeMuatan : null;
        $durasi = $shipment['durasi_menit'] ?? [];

        $sheet->setCellValueExplicit("A{$rowNumber}", $shipment['nomor_do'] ?? '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("B{$rowNumber}", $shipment['no_spj'] ?? '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("C{$rowNumber}", $shipment['status'] ?? '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("D{$rowNumber}", $shipment['tanggal_loading'] ?? '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("E{$rowNumber}", $shipment['customer'] ?? '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("F{$rowNumber}", $shipment['driver']['nama'] ?? '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("G{$rowNumber}", $shipment['kendaraan'] ?? '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("H{$rowNumber}", $shipment['driver']['branch']['name'] ?? '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("I{$rowNumber}", $shipment['lokasi_muat']['nama'] ?? $shipment['lokasi_muat']['alamat'] ?? '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("J{$rowNumber}", $shipment['lokasi_bongkar']['nama'] ?? $shipment['lokasi_bongkar']['alamat'] ?? '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("K{$rowNumber}", $shipment['produk']['jenis'] ?? '', DataType::TYPE_STRING);

        foreach ([
            'L' => $volumeMuatan,
            'M' => $realisasi,
            'N' => $selisih,
            'O' => $durasi['muat'] ?? null,
            'P' => $durasi['bongkar'] ?? null,
            'Q' => $durasi['total'] ?? null,
        ] as $col => $value) {
            if ($value === null) {
                $sheet->setCellValueExplicit("{$col}{$rowNumber}", '', DataType::TYPE_STRING);
            } else {
                $sheet->setCellValueExplicit("{$col}{$rowNumber}", $value, DataType::TYPE_NUMERIC);
            }
        }
    }
}
