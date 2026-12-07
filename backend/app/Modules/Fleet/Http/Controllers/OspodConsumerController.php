<?php

namespace App\Modules\Fleet\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\MasterData\Models\Driver;
use Illuminate\Http\Request;

/**
 * Dikonsumsi OSPOD (repo terpisah, App\Http\Middleware\OspodApiKey melindungi
 * seluruh route di routes/modules/ospod-consumer.php) — bukan dipanggil dari
 * frontend TMS sama sekali. Dipisah dari FleetController/FleetHistoryController
 * (yang dipakai frontend TMS, auth Sanctum + permission) supaya perbedaan
 * mekanisme auth tidak bercampur di controller yang sama.
 */
class OspodConsumerController extends Controller
{
    /**
     * GET /api/v1/ospod/fleet-legal-docs?plate_number=B 9123 PE
     *
     * fleet_found:false (bukan 404) kalau plat belum terdaftar di TMS —
     * OSPOD memperlakukan ini sebagai "belum ada info", bukan error, karena
     * tidak semua kendaraan yang muncul di proenergi tentu sudah dientri
     * lengkap di TMS.
     */
    public function legalDocs(Request $request)
    {
        $validated = $request->validate([
            'plate_number' => ['required', 'string', 'max:20'],
        ]);

        $plateNumber = $validated['plate_number'];

        $fleet = Fleet::query()->where('plate_number', $plateNumber)->first();

        if ($fleet === null) {
            return response()->json([
                'plate_number' => $plateNumber,
                'fleet_found' => false,
                'docs' => [],
            ]);
        }

        $docs = $fleet->legalDocs()->orderBy('expiry_date')->get()->map(fn ($doc) => [
            'doc_type' => $doc->doc_type,
            'doc_number' => $doc->doc_number,
            'issued_date' => $doc->issued_date?->toDateString(),
            'expiry_date' => $doc->expiry_date?->toDateString(),
            'is_expired' => $doc->expiry_date !== null && $doc->expiry_date->isPast(),
            'is_expiring_soon' => $doc->isExpiringSoon(),
        ]);

        return response()->json([
            'plate_number' => $plateNumber,
            'fleet_found' => true,
            'docs' => $docs,
        ]);
    }

    /**
     * GET /api/v1/ospod/driver-license-status?syop_driver_id=691
     *
     * driver_found:false (bukan 404) kalau driver belum tersinkron ke tabel
     * driver lokal TMS — sama alasan seperti fleet_found:false di
     * legalDocs(), bukan berarti error.
     */
    public function driverLicenseStatus(Request $request)
    {
        $validated = $request->validate([
            'syop_driver_id' => ['required', 'integer'],
        ]);

        $driver = Driver::query()->where('syop_driver_id', $validated['syop_driver_id'])->first();

        if ($driver === null) {
            return response()->json([
                'driver_found' => false,
                'license_number' => null,
                'license_expiry' => null,
                'is_expired' => false,
                'is_expiring_soon' => false,
            ]);
        }

        return response()->json([
            'driver_found' => true,
            'license_number' => $driver->license_number,
            'license_expiry' => $driver->license_expiry?->toDateString(),
            'is_expired' => $driver->isLicenseExpired(),
            'is_expiring_soon' => $driver->isLicenseExpiringSoon(),
        ]);
    }
}
