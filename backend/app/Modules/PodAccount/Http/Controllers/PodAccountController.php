<?php

namespace App\Modules\PodAccount\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PodAccount\Services\PodAccountService;
use Illuminate\Http\Request;

class PodAccountController extends Controller
{
    public function __construct(private readonly PodAccountService $service) {}

    /** GET /pod-accounts — daftar akun login OSPOD (proxy OSPOD, branch-scoped). */
    public function index(Request $request)
    {
        $result = $this->service->list($request->user());

        if (! $result['ok']) {
            return response()->json(['message' => 'Tidak bisa memuat data akun POD dari OSPOD.'], 502);
        }

        // Dibungkus {"data": [...]} secara eksplisit (BEDA dari respon
        // mentah OSPOD sendiri yang tidak dibungkus — lihat
        // TmsDriverController di OSPOD) supaya konsisten dengan konvensi
        // endpoint TMS lain yang frontend-nya selalu baca `.data.data`
        // (lihat ShipmentsList.vue).
        return response()->json(['data' => $result['data']]);
    }

    /**
     * POST /pod-accounts — provisioning akun baru untuk driver LOKAL TMS
     * (driver_id, bukan syop_driver_id — service yang menerjemahkannya).
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'driver_id' => ['required', 'integer'],
            'no_telepon' => ['required', 'string', 'max:30'],
            'pin' => ['required', 'digits_between:6,20'],
        ]);

        return $this->respond($this->service->provision($data, $request->user()), 201);
    }

    /** PATCH /pod-accounts/{id} — ubah no_telepon/status aktif, TIDAK menyentuh PIN. */
    public function update(Request $request, int $id)
    {
        $data = $request->validate([
            'no_telepon' => ['sometimes', 'string', 'max:30'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return $this->respond($this->service->update($id, $data, $request->user()));
    }

    /** POST /pod-accounts/{id}/reset-pin */
    public function resetPin(Request $request, int $id)
    {
        $data = $request->validate([
            'pin' => ['required', 'digits_between:6,20'],
        ]);

        return $this->respond($this->service->resetPin($id, $data, $request->user()));
    }

    /** POST /pod-accounts/{id}/unlock — buka lockout TANPA mengganti PIN. */
    public function unlock(Request $request, int $id)
    {
        return $this->respond($this->service->unlock($id, $request->user()));
    }

    /** GET /pod-accounts/{id}/behavior-summary — rekap kepatuhan (?date_from&date_to, default bulan berjalan). */
    public function behaviorSummary(Request $request, int $id)
    {
        $query = $request->only(['date_from', 'date_to']);

        return $this->respond($this->service->behaviorSummary($id, $query, $request->user()));
    }

    /** GET /pod-accounts/behavior-summary — rekap kepatuhan LINTAS driver, diurutkan per jumlah insiden. */
    public function fleetBehaviorSummary(Request $request)
    {
        $query = $request->only(['date_from', 'date_to']);
        $result = $this->service->fleetBehaviorSummary($query, $request->user());

        if (! $result['ok']) {
            return response()->json(['message' => 'Tidak bisa memuat rekap perilaku dari OSPOD.'], 502);
        }

        return response()->json($result['data']);
    }

    private function respond(array $result, int $successStatus = 200)
    {
        if ($result['ok']) {
            return response()->json($result['data'], $successStatus);
        }

        if (isset($result['message'])) {
            return response()->json(['message' => $result['message']], $result['status']);
        }

        return match ($result['status']) {
            404 => response()->json(['message' => 'Akun POD tidak ditemukan.'], 404),
            422 => response()->json(['message' => 'Data tidak valid.', 'errors' => $result['data']['errors'] ?? null], 422),
            default => response()->json(['message' => 'Tidak bisa menghubungi OSPOD.'], 502),
        };
    }
}
