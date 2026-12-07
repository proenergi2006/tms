<?php

namespace App\Modules\Shipment\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Shipment\Exports\FuelLossReportExport;
use App\Modules\Shipment\Services\ShipmentService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Rekap losses/susut BBM per driver untuk periode tanggal muat — sebelumnya
 * selisih volume muatan vs realisasi bongkar HANYA bisa dilihat satu shipment
 * per satu shipment (di ShipmentDetail), tidak ada agregat lintas shipment
 * untuk memantau TREN per driver/periode. Datanya sendiri SUDAH ADA (proxy
 * OSPOD yang sama dipakai ShipmentController) — laporan ini murni agregasi,
 * bukan sumber data baru.
 *
 * Hanya shipment status 'selesai' yang diikutkan — shipment yang belum
 * bongkar tidak punya realisasi_volume_liter (masih null), tidak bisa
 * dihitung selisihnya.
 */
class FuelLossReportController extends Controller
{
    public function __construct(private readonly ShipmentService $service) {}

    public function index(Request $request)
    {
        $result = $this->buildReport($request);

        if (! $result['ok']) {
            return response()->json(['message' => 'Tidak bisa memuat data pengiriman dari OSPOD.'], 502);
        }

        return response()->json(['data' => $result['rows']]);
    }

    public function export(Request $request)
    {
        $result = $this->buildReport($request);

        if (! $result['ok']) {
            return response()->json(['message' => 'Tidak bisa memuat data pengiriman dari OSPOD.'], 502);
        }

        $isCsv = $request->query('format') === 'csv';

        return Excel::download(
            new FuelLossReportExport($result['rows']),
            'laporan-losses-bbm.'.($isCsv ? 'csv' : 'xlsx'),
            $isCsv ? ExcelFormat::CSV : ExcelFormat::XLSX,
        );
    }

    /**
     * @return array{ok: bool, rows: array<int, array<string, mixed>>}
     */
    private function buildReport(Request $request): array
    {
        $result = $this->service->listAll([
            'status' => 'selesai',
            'date_from' => $request->query('date_from'),
            'date_to' => $request->query('date_to'),
        ], $request->user());

        if (! $result['ok']) {
            return ['ok' => false, 'rows' => []];
        }

        $buckets = [];

        foreach ($result['data'] as $shipment) {
            $muatan = $shipment['volume_muatan_liter'] ?? null;
            $realisasi = $shipment['realisasi_volume_liter'] ?? null;

            // Shipment 'selesai' TAPI salah satu volume tetap null (data
            // sumber tidak lengkap) — tidak bisa dihitung selisihnya, jangan
            // ikut mencemari agregat sebagai losses nol yang palsu.
            if ($muatan === null || $realisasi === null) {
                continue;
            }

            $syopDriverId = $shipment['driver']['syop_driver_id'] ?? 'unknown';
            $bucket = $buckets[$syopDriverId] ?? [
                'driver_nama' => $shipment['driver']['nama'] ?? 'Tidak diketahui',
                'branch' => $shipment['driver']['branch']['name'] ?? null,
                'shipment_count' => 0,
                'total_muatan_liter' => 0.0,
                'total_realisasi_liter' => 0.0,
                'total_selisih_liter' => 0.0,
            ];

            $bucket['shipment_count']++;
            $bucket['total_muatan_liter'] += (float) $muatan;
            $bucket['total_realisasi_liter'] += (float) $realisasi;
            $bucket['total_selisih_liter'] += (float) $realisasi - (float) $muatan;

            $buckets[$syopDriverId] = $bucket;
        }

        $rows = collect($buckets)
            ->map(function (array $bucket) {
                $bucket['loss_percent'] = $bucket['total_muatan_liter'] > 0
                    ? round(($bucket['total_selisih_liter'] / $bucket['total_muatan_liter']) * 100, 2)
                    : null;

                return $bucket;
            })
            // Paling negatif (losses terbesar) duluan — itu yang paling
            // butuh perhatian tim logistik/manajemen.
            ->sortBy('total_selisih_liter')
            ->values()
            ->all();

        return ['ok' => true, 'rows' => $rows];
    }
}
