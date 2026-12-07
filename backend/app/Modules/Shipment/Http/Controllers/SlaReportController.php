<?php

namespace App\Modules\Shipment\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Shipment\Exports\SlaReportExport;
use App\Modules\Shipment\Services\ShipmentService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Rekap keterlambatan loading/tiba per driver untuk periode tanggal muat —
 * sebelumnya estimasi vs aktual (lihat ShipmentResource::sla, dari
 * pro_po_detail.tgl_etl_po/tgl_eta_po vs pro_po_ds_detail.tanggal_loaded/
 * tanggal_delivered) HANYA bisa dilihat satu shipment per satu shipment (di
 * ShipmentDetail), tidak ada agregat lintas shipment untuk memantau TREN
 * keterlambatan per driver/periode. Datanya sendiri SUDAH ADA (proxy OSPOD
 * yang sama dipakai ShipmentController) — laporan ini murni agregasi, bukan
 * sumber data baru. Pola sama persis dengan FuelLossReportController.
 *
 * Hanya shipment status 'selesai' yang diikutkan — shipment yang belum
 * selesai bisa saja belum punya aktual_tiba (bahkan aktual_loading), datanya
 * belum lengkap untuk dianalisis.
 */
class SlaReportController extends Controller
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
            new SlaReportExport($result['rows']),
            'laporan-sla-pengiriman.'.($isCsv ? 'csv' : 'xlsx'),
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
            $sla = $shipment['sla'] ?? [];
            $syopDriverId = $shipment['driver']['syop_driver_id'] ?? 'unknown';
            $bucket = $buckets[$syopDriverId] ?? [
                'driver_nama' => $shipment['driver']['nama'] ?? 'Tidak diketahui',
                'branch' => $shipment['driver']['branch']['name'] ?? null,
                'shipment_count' => 0,
                'loading_evaluated_count' => 0,
                'late_loading_count' => 0,
                'sum_selisih_loading_menit' => 0,
                'tiba_evaluated_count' => 0,
                'late_tiba_count' => 0,
                'sum_selisih_tiba_menit' => 0,
            ];

            $bucket['shipment_count']++;

            // selisih_*_menit null berarti estimasi ATAU aktual tidak
            // tersedia (lihat ShipmentResource::slaSelisihMenit) — bukan
            // "tepat waktu", jadi TIDAK dihitung sebagai on-time. Dikeluarkan
            // sepenuhnya dari denominator ($late_percent), bukan diam-diam
            // dianggap 0 keterlambatan.
            if (($sla['selisih_loading_menit'] ?? null) !== null) {
                $bucket['loading_evaluated_count']++;
                $bucket['sum_selisih_loading_menit'] += (int) $sla['selisih_loading_menit'];

                if ($sla['terlambat_loading'] ?? false) {
                    $bucket['late_loading_count']++;
                }
            }

            if (($sla['selisih_tiba_menit'] ?? null) !== null) {
                $bucket['tiba_evaluated_count']++;
                $bucket['sum_selisih_tiba_menit'] += (int) $sla['selisih_tiba_menit'];

                if ($sla['terlambat_tiba'] ?? false) {
                    $bucket['late_tiba_count']++;
                }
            }

            $buckets[$syopDriverId] = $bucket;
        }

        $rows = collect($buckets)
            ->map(function (array $bucket) {
                $bucket['avg_selisih_loading_menit'] = $bucket['loading_evaluated_count'] > 0
                    ? round($bucket['sum_selisih_loading_menit'] / $bucket['loading_evaluated_count'], 1)
                    : null;
                $bucket['avg_selisih_tiba_menit'] = $bucket['tiba_evaluated_count'] > 0
                    ? round($bucket['sum_selisih_tiba_menit'] / $bucket['tiba_evaluated_count'], 1)
                    : null;

                $evaluated = $bucket['loading_evaluated_count'] + $bucket['tiba_evaluated_count'];
                $late = $bucket['late_loading_count'] + $bucket['late_tiba_count'];
                $bucket['late_percent'] = $evaluated > 0 ? round(($late / $evaluated) * 100, 2) : null;

                unset($bucket['sum_selisih_loading_menit'], $bucket['sum_selisih_tiba_menit']);

                return $bucket;
            })
            // Persentase keterlambatan terbesar duluan — paling butuh
            // perhatian tim logistik/manajemen. null (tidak ada data
            // dievaluasi sama sekali) ditaruh paling akhir, bukan dianggap 0.
            ->sortByDesc(fn (array $bucket) => $bucket['late_percent'] ?? -1)
            ->values()
            ->all();

        return ['ok' => true, 'rows' => $rows];
    }
}
