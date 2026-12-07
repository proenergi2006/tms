<?php

namespace App\Modules\FleetMonitoring\Services;

use App\Models\User;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\MasterData\Models\Driver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Menjembatani ke OSPOD (repo terpisah, mobile driver POD) untuk fitur Fleet
 * Monitoring — posisi live driver & standby. Ini panggilan HTTP eksternal
 * PERTAMA di TMS (integrasi SYOP sebelumnya lewat koneksi DB langsung, lihat
 * App\Modules\SyopIntegration) — API key server-to-server disimpan di
 * config('services.ospod'), TIDAK PERNAH dikirim ke browser (frontend
 * memanggil endpoint TMS ini, bukan OSPOD langsung).
 */
class FleetMonitoringService
{
    /**
     * @return array{data: array<int, array<string, mixed>>, ospod_reachable: bool}
     */
    public function positionsFor(User $user): array
    {
        $positions = $this->enrichedPositions();

        if ($positions === null) {
            return ['data' => [], 'ospod_reachable' => false];
        }

        // Branch-scoping (User::isBranchScoped/canAccessBranch, pola yang
        // sama dengan FleetController) — driver yang belum ke-sync ke tabel
        // driver lokal TMS (branch tidak diketahui) DISEMBUNYIKAN dari role
        // branch-scoped (lebih aman menyembunyikan daripada salah bocorkan
        // lintas cabang), tapi tetap terlihat oleh role global (logistik_ho,
        // manajemen, dst.).
        if ($user->isBranchScoped()) {
            $positions = $positions->filter(
                fn (array $position) => ($position['driver']['branch']['id'] ?? null) === $user->branch_id
            );
        }

        return ['data' => $positions->values()->all(), 'ospod_reachable' => true];
    }

    /**
     * Widget "Risiko Armada Aktif" — driver yang SEDANG jalan (posisi live,
     * branch-scoped sama seperti positionsFor()) tapi kendaraannya punya
     * dokumen legal kedaluwarsa/akan habis (Fleet::legalDocs()), ATAU SIM
     * driver itu sendiri kedaluwarsa/akan habis (Driver::license_expiry).
     * Hanya posisi yang punya minimal satu isu yang dikembalikan — bukan
     * daftar semua posisi seperti positionsFor().
     *
     * @return array{data: array<int, array<string, mixed>>, ospod_reachable: bool}
     */
    public function activeFleetRisks(User $user): array
    {
        $positions = $this->positionsFor($user);

        return ['data' => $this->risksFromPositions($positions['data']), 'ospod_reachable' => $positions['ospod_reachable']];
    }

    /**
     * SEMUA risiko lintas cabang, TANPA branch-scoping — dipakai
     * CheckActiveFleetRisks (command terjadwal, tidak punya konteks User
     * yang login), pola sama persis dengan allPositions() vs positionsFor().
     *
     * @return array<int, array<string, mixed>>|null null kalau OSPOD tidak bisa dihubungi.
     */
    public function allActiveFleetRisks(): ?array
    {
        $positions = $this->allPositions();

        return $positions === null ? null : $this->risksFromPositions($positions);
    }

    /**
     * @param  array<int, array<string, mixed>>  $positions
     * @return array<int, array<string, mixed>>
     */
    private function risksFromPositions(array $positions): array
    {
        $plates = collect($positions)->pluck('kendaraan_plat')->filter()->unique();

        $fleetsByPlate = Fleet::query()
            ->whereIn('plate_number', $plates)
            ->with('legalDocs')
            ->get()
            ->keyBy('plate_number');

        return collect($positions)
            ->map(fn (array $position) => $this->riskFor($position, $fleetsByPlate))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<string, Fleet>  $fleetsByPlate
     * @return array<string, mixed>|null null kalau posisi ini tidak punya isu sama sekali.
     */
    private function riskFor(array $position, Collection $fleetsByPlate): ?array
    {
        $plate = $position['kendaraan_plat'] ?? null;
        $fleet = $plate !== null ? $fleetsByPlate->get($plate) : null;

        $vehicleIssues = $fleet
            ? $fleet->legalDocs
                ->filter(fn ($doc) => $doc->expiry_date !== null && ($doc->expiry_date->isPast() || $doc->isExpiringSoon()))
                ->map(fn ($doc) => [
                    'doc_type' => $doc->doc_type,
                    'expiry_date' => $doc->expiry_date->toDateString(),
                    'is_expired' => $doc->expiry_date->isPast(),
                ])
                ->values()
                ->all()
            : [];

        $licenseIssue = $this->licenseIssueFor($position['driver']['license_expiry'] ?? null);

        if ($vehicleIssues === [] && $licenseIssue === null) {
            return null;
        }

        return [
            'id_dsd' => $position['id_dsd'],
            'driver' => $position['driver'],
            'kendaraan_plat' => $plate,
            'vehicle_issues' => $vehicleIssues,
            'license_issue' => $licenseIssue,
        ];
    }

    /**
     * @return array{expiry_date: string, is_expired: bool}|null null kalau
     *                                                           SIM tidak tercatat expiry-nya ATAU masih berlaku jauh (>30 hari).
     */
    private function licenseIssueFor(?string $licenseExpiry): ?array
    {
        if ($licenseExpiry === null) {
            return null;
        }

        $expiry = Carbon::parse($licenseExpiry);
        $isExpired = $expiry->isPast();
        $isExpiringSoon = ! $isExpired && now()->diffInDays($expiry, false) <= 30;

        if (! $isExpired && ! $isExpiringSoon) {
            return null;
        }

        return ['expiry_date' => $expiry->toDateString(), 'is_expired' => $isExpired];
    }

    /**
     * SEMUA posisi lintas cabang, TANPA branch-scoping — dipakai
     * CheckDriverBehaviorAlerts (command terjadwal, tidak punya konteks
     * User yang login) untuk memutuskan notifikasi per cabang berdasarkan
     * branch masing-masing posisi sendiri, BUKAN untuk endpoint HTTP mana
     * pun (yang tetap wajib lewat positionsFor() supaya branch-scoping
     * tetap tegak untuk pengguna manusia).
     *
     * @return array<int, array<string, mixed>>|null null kalau OSPOD tidak bisa dihubungi.
     */
    public function allPositions(): ?array
    {
        return $this->enrichedPositions()?->values()->all();
    }

    /**
     * @return Collection<int, array<string, mixed>>|null
     */
    private function enrichedPositions(): ?Collection
    {
        $rawPositions = $this->fetchFromOspod();

        if ($rawPositions === null) {
            return null;
        }

        // Cross-reference syop_driver_id -> tabel driver lokal TMS (disinkron
        // dari sumber SYOP yang sama, lihat SyopSyncService) supaya dapat
        // branch_id & data master lain (license_number) untuk branch-scoping
        // dan tampilan yang lebih kaya daripada sekadar nama/telepon mentah
        // dari OSPOD.
        $syopDriverIds = collect($rawPositions)
            ->pluck('driver.syop_driver_id')
            ->filter()
            ->unique();

        $localDriversBySyopId = Driver::query()
            ->whereIn('syop_driver_id', $syopDriverIds)
            ->with('branch:id,code,name')
            ->get()
            ->keyBy('syop_driver_id');

        return collect($rawPositions)->map(function (array $position) use ($localDriversBySyopId) {
            $syopDriverId = $position['driver']['syop_driver_id'] ?? null;
            $localDriver = $syopDriverId !== null ? $localDriversBySyopId->get($syopDriverId) : null;

            $position['driver']['branch'] = $localDriver?->branch ? [
                'id' => $localDriver->branch->id,
                'code' => $localDriver->branch->code,
                'name' => $localDriver->branch->name,
            ] : null;
            $position['driver']['license_number'] = $localDriver?->license_number;
            // Dipakai activeFleetRisks() — SIM driver sendiri, terpisah dari
            // legal doc kendaraan (Fleet::legalDocs()).
            $position['driver']['license_expiry'] = $localDriver?->license_expiry?->toDateString();

            return $position;
        });
    }

    /**
     * @return array<int, array<string, mixed>>|null null kalau OSPOD tidak
     *                                               bisa dihubungi/error — dibedakan dari array kosong (yang berarti
     *                                               "berhasil terhubung, memang tidak ada driver aktif") supaya frontend
     *                                               bisa tampilkan pesan yang tepat (lihat FleetMonitoring.vue).
     */
    private function fetchFromOspod(): ?array
    {
        $baseUrl = config('services.ospod.base_url');
        $apiKey = config('services.ospod.tms_api_key');

        if (empty($baseUrl) || empty($apiKey)) {
            Log::warning('FleetMonitoring: OSPOD_API_BASE_URL/OSPOD_TMS_API_KEY belum dikonfigurasi.');

            return null;
        }

        try {
            $response = Http::withHeaders(['X-TMS-Api-Key' => $apiKey])
                ->timeout(5)
                ->get(rtrim($baseUrl, '/').'/tms/fleet-positions');

            if (! $response->successful()) {
                Log::warning('FleetMonitoring: OSPOD merespons non-2xx.', ['status' => $response->status()]);

                return null;
            }

            return $response->json('data') ?? [];
        } catch (Throwable $e) {
            Log::error('FleetMonitoring: gagal menghubungi OSPOD.', ['exception' => $e->getMessage()]);

            return null;
        }
    }
}
