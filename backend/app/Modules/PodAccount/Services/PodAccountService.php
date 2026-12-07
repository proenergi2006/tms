<?php

namespace App\Modules\PodAccount\Services;

use App\Models\AuditLog;
use App\Models\User;
use App\Modules\MasterData\Models\Driver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Menjembatani ke OSPOD (repo terpisah) untuk manajemen akun login driver
 * (pod_drivers) — pola sama dengan ShipmentService/FleetMonitoringService
 * (HTTP server-to-server, API key di config('services.ospod'), TIDAK PERNAH
 * dikirim ke browser, branch-scoping via cross-reference syop_driver_id ->
 * Driver lokal TMS). Menutup gap yang didokumentasikan di OSPOD sendiri
 * (mobile/login_screen.dart): sebelumnya SATU-SATUNYA cara provisioning akun
 * baru atau reset PIN driver adalah admin menjalankan
 * `php artisan pod:provision-driver` manual di server OSPOD.
 */
class PodAccountService
{
    /**
     * @return array{ok: bool, status: int, data: array<int, array<string, mixed>>|null}
     */
    public function list(User $user): array
    {
        $response = $this->request('get', 'drivers');

        if ($response === null) {
            return ['ok' => false, 'status' => 503, 'data' => null];
        }

        if (! $response->successful()) {
            Log::warning('PodAccountService: OSPOD merespons non-2xx pada list.', ['status' => $response->status()]);

            return ['ok' => false, 'status' => $response->status(), 'data' => null];
        }

        $items = $this->enrichWithBranch($response->json() ?? []);

        if ($user->isBranchScoped()) {
            // Sama pola dengan ShipmentService/FleetMonitoringService — akun
            // yang syop_driver_id-nya belum ke-sync ke tabel Driver lokal
            // TMS (branch tidak diketahui) DISEMBUNYIKAN dari role
            // branch-scoped, lebih aman menyembunyikan daripada salah
            // bocorkan lintas cabang.
            $items = array_values(array_filter(
                $items,
                fn (array $account) => ($account['branch']['id'] ?? null) === $user->branch_id
            ));
        }

        return ['ok' => true, 'status' => 200, 'data' => $items];
    }

    /**
     * @param  array{driver_id: int, no_telepon: string, pin: string}  $data  driver_id = id Driver LOKAL TMS (bukan syop_driver_id).
     * @return array{ok: bool, status: int, data: array<string, mixed>|null, message?: string}
     */
    public function provision(array $data, User $user): array
    {
        $driver = Driver::find($data['driver_id']);

        if ($driver === null) {
            return ['ok' => false, 'status' => 404, 'data' => null, 'message' => 'Driver tidak ditemukan.'];
        }

        if ($driver->syop_driver_id === null) {
            return ['ok' => false, 'status' => 422, 'data' => null, 'message' => 'Driver ini belum tersinkron dari SYOP (syop_driver_id kosong) — sinkronkan dulu dari Master Data.'];
        }

        if (! $user->canAccessBranch($driver->branch_id)) {
            return ['ok' => false, 'status' => 403, 'data' => null, 'message' => 'Anda hanya dapat mengelola driver cabang Anda sendiri.'];
        }

        $response = $this->request('post', 'drivers', [
            'syop_driver_id' => $driver->syop_driver_id,
            'nama' => $driver->name,
            'no_telepon' => $data['no_telepon'],
            'pin' => $data['pin'],
        ]);

        $result = $this->relay($response);

        if ($result['ok']) {
            // PIN TIDAK PERNAH dicatat (bahkan sebagai hash) — before_data null
            // karena akun belum ada sebelumnya.
            $this->log($user, 'pod_account.provision', $result['data']['id'], null, [
                'no_telepon' => $data['no_telepon'],
                'nama' => $driver->name,
            ]);
        }

        return $result;
    }

    /**
     * @param  array{no_telepon?: string, is_active?: bool}  $data
     * @return array{ok: bool, status: int, data: array<string, mixed>|null, message?: string}
     */
    public function update(int $id, array $data, User $user): array
    {
        $guard = $this->authorizeAccess($id, $user);
        if (! $guard['ok']) {
            return $guard;
        }

        $result = $this->relay($this->request('patch', "drivers/{$id}", $data));

        if ($result['ok']) {
            $this->log($user, 'pod_account.update', $id, [
                'no_telepon' => $guard['data']['no_telepon'] ?? null,
                'is_active' => $guard['data']['is_active'] ?? null,
            ], $data);
        }

        return $result;
    }

    /**
     * @param  array{pin: string}  $data
     * @return array{ok: bool, status: int, data: array<string, mixed>|null, message?: string}
     */
    public function resetPin(int $id, array $data, User $user): array
    {
        $guard = $this->authorizeAccess($id, $user);
        if (! $guard['ok']) {
            return $guard;
        }

        $result = $this->relay($this->request('post', "drivers/{$id}/reset-pin", $data));

        if ($result['ok']) {
            // PIN TIDAK PERNAH dicatat di before/after_data — cuma fakta
            // "PIN direset" & kapan yang relevan buat audit, bukan nilainya.
            $this->log($user, 'pod_account.reset_pin', $id, null, null);
        }

        return $result;
    }

    /**
     * @return array{ok: bool, status: int, data: array<string, mixed>|null, message?: string}
     */
    public function unlock(int $id, User $user): array
    {
        $guard = $this->authorizeAccess($id, $user);
        if (! $guard['ok']) {
            return $guard;
        }

        $result = $this->relay($this->request('post', "drivers/{$id}/unlock"));

        if ($result['ok']) {
            $this->log($user, 'pod_account.unlock', $id, [
                'failed_pin_attempts' => $guard['data']['failed_pin_attempts'] ?? null,
                'is_locked' => $guard['data']['is_locked'] ?? null,
            ], [
                'failed_pin_attempts' => 0,
                'is_locked' => false,
            ]);
        }

        return $result;
    }

    /**
     * Rekap kepatuhan/perilaku driver ini (titik henti/rem-gas mendadak/
     * episode ngebut/shift dengan istirahat kurang/shipment malam hari)
     * dalam rentang tanggal — proxy ke TmsController::behaviorSummary
     * (OSPOD). Read-only, jadi cuma butuh authorizeAccess (bukan validasi
     * request tambahan seperti update/resetPin) — role branch-scoped tetap
     * tidak boleh lihat rekap driver cabang lain.
     *
     * @param  array{date_from?: string, date_to?: string}  $query
     * @return array{ok: bool, status: int, data: array<string, mixed>|null, message?: string}
     */
    public function behaviorSummary(int $id, array $query, User $user): array
    {
        $guard = $this->authorizeAccess($id, $user);
        if (! $guard['ok']) {
            return $guard;
        }

        $response = $this->request('get', "drivers/{$id}/behavior-summary", $query);

        if ($response === null) {
            return ['ok' => false, 'status' => 503, 'data' => null];
        }

        if (! $response->successful()) {
            return ['ok' => false, 'status' => $response->status(), 'data' => null];
        }

        return ['ok' => true, 'status' => 200, 'data' => $response->json()];
    }

    /**
     * Rekap kepatuhan LINTAS SEMUA driver dalam rentang tanggal, diurutkan
     * per jumlah insiden (proxy ke TmsController::fleetBehaviorSummary di
     * OSPOD) — dipakai tampilan "driver paling perlu perhatian" di TMS
     * tanpa perlu tahu nama driver satu-satu dulu. Branch-scoping SAMA
     * pola dengan list() — cross-reference syop_driver_id, driver yang
     * belum ke-sync ke tabel Driver lokal TMS DISEMBUNYIKAN dari role
     * branch-scoped.
     *
     * @param  array{date_from?: string, date_to?: string}  $query
     * @return array{ok: bool, status: int, data: array<string, mixed>|null}
     */
    public function fleetBehaviorSummary(array $query, User $user): array
    {
        $response = $this->request('get', 'behavior-summary', $query);

        if ($response === null) {
            return ['ok' => false, 'status' => 503, 'data' => null];
        }

        if (! $response->successful()) {
            return ['ok' => false, 'status' => $response->status(), 'data' => null];
        }

        $items = $this->enrichWithBranch($response->json('data') ?? []);

        if ($user->isBranchScoped()) {
            $items = array_values(array_filter(
                $items,
                fn (array $item) => ($item['branch']['id'] ?? null) === $user->branch_id
            ));
        }

        return ['ok' => true, 'status' => 200, 'data' => [
            'period' => $response->json('period'),
            'data' => $items,
        ]];
    }

    /**
     * Ambil detail akun dari OSPOD lalu tegakkan branch-scoping SEBELUM
     * update/resetPin/unlock — supaya role branch-scoped tidak bisa
     * mengubah akun driver cabang lain lewat menebak id. 404 (bukan 403)
     * untuk konsisten dengan ShipmentService::detail — tidak membocorkan
     * keberadaan akun ke role yang tidak berwenang.
     */
    private function authorizeAccess(int $id, User $user): array
    {
        $response = $this->request('get', "drivers/{$id}");

        if ($response === null) {
            return ['ok' => false, 'status' => 503, 'data' => null];
        }

        if (! $response->successful()) {
            return ['ok' => false, 'status' => $response->status() === 404 ? 404 : $response->status(), 'data' => null];
        }

        $item = $this->enrichWithBranch([$response->json()])[0];

        if ($user->isBranchScoped() && ($item['branch']['id'] ?? null) !== $user->branch_id) {
            return ['ok' => false, 'status' => 404, 'data' => null];
        }

        return ['ok' => true, 'status' => 200, 'data' => $item];
    }

    /**
     * Audit trail (Architecture Document Bagian 7.3, NFR-05) — sebelumnya
     * aksi provisioning/reset-PIN/nonaktifkan akun POD TIDAK tercatat sama
     * sekali padahal TMS sudah punya sistem audit log umum (lihat
     * ApprovalWorkflowService::log() untuk pola yang sama). PIN (plaintext
     * ATAU hash) TIDAK PERNAH masuk before_data/after_data di sini.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function log(User $user, string $action, int $entityId, ?array $before, ?array $after): void
    {
        AuditLog::create([
            'actor_id' => $user->id,
            'action' => $action,
            'entity_type' => 'pod_account',
            'entity_id' => $entityId,
            'before_data' => $before,
            'after_data' => $after,
        ]);
    }

    private function relay(?Response $response): array
    {
        if ($response === null) {
            return ['ok' => false, 'status' => 503, 'data' => null];
        }

        if (! $response->successful()) {
            Log::warning('PodAccountService: OSPOD merespons non-2xx.', ['status' => $response->status()]);

            return ['ok' => false, 'status' => $response->status(), 'data' => $response->json()];
        }

        return ['ok' => true, 'status' => $response->status(), 'data' => $this->enrichWithBranch([$response->json()])[0]];
    }

    /**
     * @param  array<int, array<string, mixed>>  $accounts
     * @return array<int, array<string, mixed>>
     */
    private function enrichWithBranch(array $accounts): array
    {
        $syopDriverIds = collect($accounts)->pluck('syop_driver_id')->filter()->unique();

        $localDriversBySyopId = Driver::query()
            ->whereIn('syop_driver_id', $syopDriverIds)
            ->with('branch:id,code,name')
            ->get()
            ->keyBy('syop_driver_id');

        return collect($accounts)->map(function (array $account) use ($localDriversBySyopId) {
            $localDriver = ($account['syop_driver_id'] ?? null) !== null
                ? $localDriversBySyopId->get($account['syop_driver_id'])
                : null;

            $account['branch'] = $localDriver?->branch ? [
                'id' => $localDriver->branch->id,
                'code' => $localDriver->branch->code,
                'name' => $localDriver->branch->name,
            ] : null;

            return $account;
        })->values()->all();
    }

    private function request(string $method, string $path, array $data = []): ?Response
    {
        $baseUrl = config('services.ospod.base_url');
        $apiKey = config('services.ospod.tms_api_key');

        if (empty($baseUrl) || empty($apiKey)) {
            Log::warning('PodAccountService: OSPOD_API_BASE_URL/OSPOD_TMS_API_KEY belum dikonfigurasi.');

            return null;
        }

        $url = rtrim($baseUrl, '/')."/tms/{$path}";

        try {
            $client = Http::withHeaders(['X-TMS-Api-Key' => $apiKey])->timeout(10);

            return match ($method) {
                'get' => $client->get($url, $data),
                'post' => $client->post($url, $data),
                'patch' => $client->patch($url, $data),
            };
        } catch (Throwable $e) {
            Log::error('PodAccountService: gagal menghubungi OSPOD.', ['exception' => $e->getMessage()]);

            return null;
        }
    }
}
