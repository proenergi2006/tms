<?php

namespace App\Modules\Monitoring\Services;

use App\Models\User;
use App\Modules\Fleet\Models\Fleet;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Peta bawaan McEasy (Live View Link) untuk disematkan di Control Tower. Link berlaku
 * sementara: dibuat sekali, disimpan di cache, dan diganti sebelum kedaluwarsa.
 */
class McEasyLiveMapService
{
    private const DURATION_MINUTES = 480;

    /** @return string|null null = belum dikonfigurasi, tidak ada unit, atau McEasy menolak. */
    public function linkFor(User $user, ?int $branchId): ?string
    {
        $config = (array) config('telematics.vendors.mceasy');
        if (empty($config['token']) || empty($config['base_url'])) {
            return null;
        }

        $plates = $this->plates($config, $user->isBranchScoped() ? (int) $user->branch_id : $branchId);
        if ($plates === []) {
            return null;
        }

        $key = 'mceasy.live-map.'.sha1(implode('|', $plates));
        if ($link = Cache::get($key)) {
            return $link;
        }

        try {
            $response = Http::withToken((string) $config['token'])->acceptJson()->timeout(15)
                ->post(rtrim((string) $config['base_url'], '/').'/live-data/create_temp_live_view', [
                    'name' => 'TMS Control Tower',
                    'duration' => self::DURATION_MINUTES,
                    'licensePlates' => $plates,
                    'pickedColumns' => ['driverName', 'engineStatus', 'lastSeen', 'speed'],
                    'sourceMode' => 'GPS',
                ]);
        } catch (Throwable $e) {
            Log::warning('McEasy: gagal membuat link peta.', ['exception' => $e->getMessage()]);

            return null;
        }

        $link = $response->json('data.link');
        if (! $response->successful() || ! is_string($link) || ! str_starts_with($link, 'https://')) {
            Log::warning('McEasy: link peta ditolak.', ['status' => $response->status(), 'message' => $response->json('message')]);

            return null;
        }

        // Diganti 1 jam sebelum kedaluwarsa supaya layar yang sedang terbuka tidak mati.
        Cache::put($key, $link, now()->addMinutes(self::DURATION_MINUTES - 60));

        return $link;
    }

    /**
     * Link peta McEasy untuk tautan berbagi publik: sama seperti linkFor() tetapi TANPA kolom nama driver.
     * Link bawaan McEasy ini memang dirancang untuk dibagikan dan kedaluwarsa sendiri.
     */
    public function publicLink(?int $branchId): ?string
    {
        $config = (array) config('telematics.vendors.mceasy');
        if (empty($config['token']) || empty($config['base_url'])) {
            return null;
        }
        $plates = $this->plates($config, $branchId);
        if ($plates === []) {
            return null;
        }

        $key = 'mceasy.live-map.public.'.sha1(implode('|', $plates));
        if ($link = Cache::get($key)) {
            return $link;
        }

        try {
            $response = Http::withToken((string) $config['token'])->acceptJson()->timeout(15)
                ->post(rtrim((string) $config['base_url'], '/').'/live-data/create_temp_live_view', [
                    'name' => 'TMS Control Tower (tautan berbagi)', 'duration' => self::DURATION_MINUTES, 'licensePlates' => $plates,
                    'pickedColumns' => ['engineStatus', 'lastSeen', 'speed'], 'sourceMode' => 'GPS',
                ]);
        } catch (Throwable $e) {
            Log::warning('McEasy: gagal membuat link peta publik.', ['exception' => $e->getMessage()]);

            return null;
        }
        $link = $response->json('data.link');
        if (! $response->successful() || ! is_string($link) || ! str_starts_with($link, 'https://')) {
            return null;
        }
        Cache::put($key, $link, now()->addMinutes(self::DURATION_MINUTES - 60));

        return $link;
    }

    /**
     * Unit yang dipantau (TELEMATICS_MCEASY_PLATES, atau seluruh armada), dibatasi cabang bila perlu.
     *
     * @param  array<string, mixed>  $config
     * @return array<int, string>
     */
    private function plates(array $config, ?int $branchId): array
    {
        $only = array_values(array_filter(array_map('trim', explode(',', (string) ($config['plates'] ?? '')))));
        $fleet = Fleet::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($only !== [], fn ($q) => $q->whereIn('plate_number', $only));

        return $only !== [] && ! $branchId ? $only : $fleet->orderBy('plate_number')->pluck('plate_number')->all();
    }
}
