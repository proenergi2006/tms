<?php

namespace App\Modules\Shipment\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Shipment\Exports\ShipmentReportExport;
use App\Modules\Shipment\Services\ShipmentService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

class ShipmentController extends Controller
{
    public function __construct(private readonly ShipmentService $service) {}

    /**
     * GET /shipments/export — laporan pengiriman bulk per periode tanggal
     * muat, .xlsx atau .csv (?format=xlsx|csv, default xlsx). Filter sama
     * dengan index() (status/search/date_from/date_to), tapi mengambil
     * SELURUH halaman yang cocok (lihat ShipmentService::listAll), bukan
     * cuma satu halaman yang sedang ditampilkan di layar.
     */
    public function export(Request $request)
    {
        $result = $this->service->listAll(
            $request->only(['status', 'search', 'date_from', 'date_to']),
            $request->user(),
        );

        if (! $result['ok']) {
            return response()->json(['message' => 'Tidak bisa memuat data pengiriman dari OSPOD.'], 502);
        }

        $isCsv = $request->query('format') === 'csv';

        return Excel::download(
            new ShipmentReportExport($result['data']),
            'laporan-pengiriman.'.($isCsv ? 'csv' : 'xlsx'),
            $isCsv ? ExcelFormat::CSV : ExcelFormat::XLSX,
        );
    }

    /** GET /shipments/{id}/media?path=/storage/pod_photos/... — berkas bukti untuk PDF (lihat ShipmentService::media). */
    public function media(Request $request, int $id)
    {
        $result = $this->service->media($id, (string) $request->query('path', ''), $request->user());

        if (! $result['ok']) {
            return response()->json(['message' => 'Berkas tidak tersedia.'], $result['status']);
        }

        return response($result['body'], 200, ['Content-Type' => $result['type'], 'Cache-Control' => 'private, max-age=300']);
    }

    /** GET /shipments — daftar shipment lintas driver (proxy OSPOD, branch-scoped). */
    public function index(Request $request)
    {
        $result = $this->service->list(
            $request->only(['status', 'per_page', 'page', 'search', 'date_from', 'date_to']),
            $request->user(),
        );

        if (! $result['ok']) {
            return response()->json(['message' => 'Tidak bisa memuat data pengiriman dari OSPOD.'], 502);
        }

        return response()->json($result['data']);
    }

    /** GET /shipments/{id} — detail shipment (id_dsd), termasuk foto & tanda tangan. */
    public function show(Request $request, int $id)
    {
        $result = $this->service->detail($id, $request->user());

        if (! $result['ok']) {
            if ($result['status'] === 404) {
                return response()->json(['message' => 'Pengiriman tidak ditemukan.'], 404);
            }

            return response()->json(['message' => 'Tidak bisa memuat data pengiriman dari OSPOD.'], 502);
        }

        return response()->json($result['data']);
    }

    /** GET /shipments/{id}/audit-log — riwayat koreksi catatan/realisasi_volume oleh driver. */
    public function auditLog(Request $request, int $id)
    {
        $result = $this->service->auditLog($id, $request->user());

        if (! $result['ok']) {
            if ($result['status'] === 404) {
                return response()->json(['message' => 'Pengiriman tidak ditemukan.'], 404);
            }

            return response()->json(['message' => 'Tidak bisa memuat riwayat perubahan dari OSPOD.'], 502);
        }

        return response()->json(['data' => $result['data']]);
    }
}
