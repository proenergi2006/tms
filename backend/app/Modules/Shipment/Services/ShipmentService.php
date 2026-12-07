<?php

namespace App\Modules\Shipment\Services;

use App\Models\User;
use App\Modules\MasterData\Models\Driver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Menjembatani ke OSPOD (repo terpisah, mobile driver POD) untuk modul
 * "Pengiriman" — daftar & detail shipment lintas driver, termasuk foto bukti
 * & tanda tangan. Pola SAMA dengan FleetMonitoringService (panggilan HTTP
 * server-to-server, API key disimpan di config('services.ospod'), TIDAK
 * PERNAH dikirim ke browser — frontend memanggil endpoint TMS ini, bukan
 * OSPOD langsung), TERMASUK cross-reference syop_driver_id -> tabel driver
 * lokal TMS untuk branch-scoping (sebelumnya modul ini TIDAK di-branch-scope
 * sama sekali — role branch-scoped bisa lihat shipment SEMUA cabang, celah
 * yang sama dengan yang sudah ditutup FleetMonitoring lebih dulu).
 */
class ShipmentService
{
    /**
     * @return array{ok: bool, status: int, data: array<string, mixed>|null}
     */
    public function list(array $query, User $user): array
    {
        $response = $this->request('shipments', $query);

        if ($response === null) {
            return ['ok' => false, 'status' => 503, 'data' => null];
        }

        if (! $response->successful()) {
            Log::warning('ShipmentService: OSPOD merespons non-2xx pada list.', ['status' => $response->status()]);

            return ['ok' => false, 'status' => $response->status(), 'data' => null];
        }

        $payload = $response->json();
        $items = $this->enrichWithBranch($payload['data'] ?? []);

        if ($user->isBranchScoped()) {
            // CATATAN JUJUR: OSPOD memaginasi SEBELUM filter cabang ini
            // diterapkan (dia tidak tahu konsep cabang TMS sama sekali) —
            // untuk role branch-scoped, jumlah item per halaman bisa LEBIH
            // SEDIKIT dari per_page yang diminta (item cabang lain disaring
            // keluar setelah dipaginasi), dan meta.total/last_page dari OSPOD
            // TIDAK mencerminkan hitungan setelah filter. Sama seperti
            // batasan bawaan FleetMonitoring (yang malah tidak dipaginasi
            // sama sekali) — didokumentasikan di sini, bukan disamarkan.
            $items = array_values(array_filter(
                $items,
                fn (array $shipment) => ($shipment['driver']['branch']['id'] ?? null) === $user->branch_id
            ));
        }

        $payload['data'] = $items;

        return ['ok' => true, 'status' => 200, 'data' => $payload];
    }

    /**
     * Ambil SELURUH shipment yang cocok (bukan satu halaman) — dipakai untuk
     * ekspor laporan (lihat ShipmentController::export), yang butuh seluruh
     * data periode itu sekaligus, bukan cuma halaman yang sedang dilihat di
     * layar. Melipat semua halaman OSPOD lewat list() berulang (per_page 100,
     * maksimum OSPOD, lihat TmsController::shipments), TERMASUK filter branch-
     * scoping per halaman yang sudah ada di list().
     *
     * $maxPages menjaga dari rentang tanggal yang teramat lebar/tak sengaja
     * (mis. lupa isi date_from) memicu ratusan request ke OSPOD sekaligus —
     * 200 halaman x 100 baris = 20.000 shipment, jauh di atas kebutuhan
     * laporan periode wajar apa pun.
     *
     * @return array{ok: bool, status: int, data: array<int, array<string, mixed>>|null}
     */
    public function listAll(array $query, User $user, int $maxPages = 200): array
    {
        $allItems = [];
        $page = 1;
        $lastPage = 1;

        do {
            $result = $this->list([...$query, 'page' => $page, 'per_page' => 100], $user);
            if (! $result['ok']) {
                return $result;
            }

            $allItems = [...$allItems, ...($result['data']['data'] ?? [])];
            $lastPage = $result['data']['meta']['last_page'] ?? 1;
            $page++;
        } while ($page <= $lastPage && $page <= $maxPages);

        return ['ok' => true, 'status' => 200, 'data' => $allItems];
    }

    /**
     * @return array{ok: bool, status: int, data: array<string, mixed>|null}
     */
    public function detail(int $idDsd, User $user): array
    {
        $response = $this->request("shipments/{$idDsd}");

        if ($response === null) {
            return ['ok' => false, 'status' => 503, 'data' => null];
        }

        if (! $response->successful()) {
            // 404 dibedakan dari kegagalan koneksi lain — shipment memang
            // tidak ada BEDA dengan OSPOD tidak bisa dihubungi sama sekali,
            // supaya frontend bisa tampilkan pesan yang tepat (lihat
            // ShipmentController::show).
            if ($response->status() !== 404) {
                Log::warning('ShipmentService: OSPOD merespons non-2xx pada detail.', ['status' => $response->status(), 'id_dsd' => $idDsd]);
            }

            return ['ok' => false, 'status' => $response->status(), 'data' => null];
        }

        $item = $this->enrichWithBranch([$response->json()])[0];

        // Role branch-scoped tidak boleh lihat shipment driver cabang lain —
        // tampil sebagai 404 (bukan 403) supaya tidak bocorkan KEBERADAAN
        // shipment itu ke role yang tidak berwenang, konsisten dengan pola
        // ShipmentController::show di OSPOD sendiri (404 utk shipment driver
        // lain, bukan 403).
        if ($user->isBranchScoped() && ($item['driver']['branch']['id'] ?? null) !== $user->branch_id) {
            return ['ok' => false, 'status' => 404, 'data' => null];
        }

        return ['ok' => true, 'status' => 200, 'data' => $item];
    }

    /**
     * GET riwayat koreksi catatan/realisasi_volume shipment ini — lewat
     * detail() dulu HANYA untuk menegakkan branch-scoping (404 kalau
     * shipment driver cabang lain), bukan datanya dipakai, supaya tidak
     * duplikasi logic cross-reference branch di sini.
     *
     * @return array{ok: bool, status: int, data: array<string, mixed>|null}
     */
    public function auditLog(int $idDsd, User $user): array
    {
        $guard = $this->detail($idDsd, $user);
        if (! $guard['ok']) {
            return $guard;
        }

        $response = $this->request("shipments/{$idDsd}/audit-log");

        if ($response === null) {
            return ['ok' => false, 'status' => 503, 'data' => null];
        }

        if (! $response->successful()) {
            return ['ok' => false, 'status' => $response->status(), 'data' => null];
        }

        return ['ok' => true, 'status' => 200, 'data' => $response->json('data') ?? []];
    }

    /**
     * Foto yang ditandai lokasi_valid=false oleh OSPOD dalam 24 jam
     * terakhir (lihat TmsController::flaggedPhotos di OSPOD) — TANPA
     * branch-scoping (dipakai CheckFlaggedPhotoAlerts, command terjadwal
     * tanpa konteks User login), sama pola dengan
     * FleetMonitoringService::allPositions(). enrichWithBranch() dipakai
     * ulang apa adanya — cuma butuh $item['driver']['syop_driver_id'],
     * tidak peduli item-nya representasi shipment atau foto.
     *
     * @return array<int, array<string, mixed>>|null null kalau OSPOD tidak bisa dihubungi.
     */
    public function flaggedPhotos(): ?array
    {
        $response = $this->request('photos/flagged');

        if ($response === null || ! $response->successful()) {
            return null;
        }

        return $this->enrichWithBranch($response->json('data') ?? []);
    }

    /**
     * Tombol darurat/SOS driver dalam 15 menit terakhir (lihat
     * TmsController::sosAlerts di OSPOD) — dipakai CheckSosAlerts, command
     * terjadwal tiap menit (BUKAN real-time push, lihat catatan di command
     * itu sendiri). Sama pola dengan flaggedPhotos(): tanpa branch-scoping
     * (tidak ada konteks User login), enrichWithBranch() dipakai ulang apa
     * adanya.
     *
     * @return array<int, array<string, mixed>>|null null kalau OSPOD tidak bisa dihubungi.
     */
    public function sosAlerts(): ?array
    {
        $response = $this->request('sos-alerts');

        if ($response === null || ! $response->successful()) {
            return null;
        }

        return $this->enrichWithBranch($response->json('data') ?? []);
    }

    /**
     * @param  array<int, array<string, mixed>>  $shipments
     * @return array<int, array<string, mixed>>
     */
    private function enrichWithBranch(array $shipments): array
    {
        $syopDriverIds = collect($shipments)
            ->pluck('driver.syop_driver_id')
            ->filter()
            ->unique();

        $localDriversBySyopId = Driver::query()
            ->whereIn('syop_driver_id', $syopDriverIds)
            ->with('branch:id,code,name')
            ->get()
            ->keyBy('syop_driver_id');

        return collect($shipments)->map(function (array $shipment) use ($localDriversBySyopId) {
            $syopDriverId = $shipment['driver']['syop_driver_id'] ?? null;
            $localDriver = $syopDriverId !== null ? $localDriversBySyopId->get($syopDriverId) : null;

            // Driver yang belum ke-sync ke tabel driver lokal TMS (branch
            // tidak diketahui) DISEMBUNYIKAN dari role branch-scoped — lebih
            // aman menyembunyikan daripada salah bocorkan lintas cabang,
            // sama seperti FleetMonitoringService.
            if (isset($shipment['driver'])) {
                $shipment['driver']['branch'] = $localDriver?->branch ? [
                    'id' => $localDriver->branch->id,
                    'code' => $localDriver->branch->code,
                    'name' => $localDriver->branch->name,
                ] : null;
            }

            return $shipment;
        })->values()->all();
    }

    /**
     * Ambil berkas foto/tanda tangan shipment dari OSPOD untuk dicetak ke PDF di browser (browser tidak bisa
     * mengambilnya langsung: storage OSPOD tidak mengirim header CORS). Aman karena:
     *  - hanya jalur /storage/pod_photos|pod_signatures/... berekstensi jpg/jpeg/png tanpa "..";
     *  - jalur itu HARUS salah satu foto/tanda tangan milik shipment ini (lewat detail() — ikut branch-scoping);
     *  - host selalu diambil dari konfigurasi OSPOD, bukan dari input pemanggil (tidak ada SSRF).
     *
     * @return array{ok: bool, status: int, body: string|null, type: string|null}
     */
    public function media(int $idDsd, string $path, User $user): array
    {
        $fail = fn (int $status) => ['ok' => false, 'status' => $status, 'body' => null, 'type' => null];

        if (! preg_match('#^/storage/(pod_photos|pod_signatures)/[A-Za-z0-9/_.\-]+\.(jpe?g|png)$#i', $path) || str_contains($path, '..')) {
            return $fail(422);
        }

        $detail = $this->detail($idDsd, $user);
        if (! $detail['ok']) {
            return $fail($detail['status']);
        }

        $allowed = collect($detail['data']['foto'] ?? [])->pluck('url')
            ->push($detail['data']['tanda_tangan']['url'] ?? null)
            ->filter()
            ->map(fn ($u) => parse_url($u, PHP_URL_PATH));
        if (! $allowed->contains($path)) {
            return $fail(404);
        }

        $base = parse_url((string) config('services.ospod.base_url'));
        if (empty($base['host'])) {
            return $fail(503);
        }
        $origin = ($base['scheme'] ?? 'http').'://'.$base['host'].(isset($base['port']) ? ':'.$base['port'] : '');

        try {
            $res = Http::timeout(15)->get($origin.$path);
        } catch (Throwable $e) {
            Log::warning('ShipmentService: gagal mengambil media OSPOD.', ['exception' => $e->getMessage()]);

            return $fail(502);
        }

        return $res->successful()
            ? ['ok' => true, 'status' => 200, 'body' => $res->body(), 'type' => $res->header('Content-Type') ?: 'application/octet-stream']
            : $fail($res->status() === 404 ? 404 : 502);
    }

    private function request(string $path, array $query = []): ?Response
    {
        $baseUrl = config('services.ospod.base_url');
        $apiKey = config('services.ospod.tms_api_key');

        if (empty($baseUrl) || empty($apiKey)) {
            Log::warning('ShipmentService: OSPOD_API_BASE_URL/OSPOD_TMS_API_KEY belum dikonfigurasi.');

            return null;
        }

        try {
            return Http::withHeaders(['X-TMS-Api-Key' => $apiKey])
                ->timeout(10)
                ->get(rtrim($baseUrl, '/')."/tms/{$path}", $query);
        } catch (Throwable $e) {
            Log::error('ShipmentService: gagal menghubungi OSPOD.', ['exception' => $e->getMessage()]);

            return null;
        }
    }
}
