<?php

namespace App\Modules\Monitoring\Services;

use App\Modules\Fleet\Models\Fleet;
use App\Modules\Fleet\Models\FleetOdometerReading;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Odometer harian dari McEasy (GET /odometers?date=YYYY-MM-DD&identifier=plat, tanggal zona UTC+7).
 * Angka ini hasil hitungan McEasy, bukan baca langsung dari ECU, jadi dicocokkan dulu dengan dasbor truk
 * sebelum dipakai sebagai sumber utama (config telematics.odometer_source).
 */
class McEasyOdometerService
{
    /** @return array{saved: int, skipped: int} */
    public function pull(Carbon $date): array
    {
        $config = (array) config('telematics.vendors.mceasy');
        $base = rtrim((string) ($config['base_url'] ?? ''), '/');
        $token = (string) ($config['token'] ?? '');
        if ($base === '' || $token === '') {
            return ['saved' => 0, 'skipped' => 0];
        }

        $only = array_values(array_filter(array_map('trim', explode(',', (string) ($config['plates'] ?? '')))));
        $fleets = Fleet::query()->where('status', '!=', 'nonaktif')
            ->when($only !== [], fn ($q) => $q->whereIn('plate_number', $only))->get()->keyBy('plate_number');

        $day = $date->copy()->setTimezone('Asia/Jakarta')->toDateString();
        $saved = 0;
        $skipped = 0;

        // Satu permintaan per unit: parameter identifier menjaga cakupan sesuai token dan tidak bergantung
        // pada perilaku McEasy bila identifier dikosongkan.
        foreach ($fleets as $plate => $fleet) {
            $row = $this->fetch($base, $token, $day, (string) $plate);
            $km = $row['odometer'] ?? null;
            if (! is_numeric($km) || (float) $km <= 0) {
                $skipped++;

                continue;
            }
            FleetOdometerReading::query()->updateOrCreate(
                ['fleet_id' => $fleet->id, 'reading_date' => $day, 'source' => 'mceasy'],
                ['odometer_km' => (float) $km],
            );
            $saved++;
        }

        return ['saved' => $saved, 'skipped' => $skipped];
    }

    /** @return array<string, mixed>|null */
    private function fetch(string $base, string $token, string $day, string $plate): ?array
    {
        try {
            $response = Http::withToken($token)->acceptJson()->timeout(20)->get("{$base}/odometers", ['date' => $day, 'identifier' => $plate]);
        } catch (Throwable $e) {
            Log::warning('McEasy: gagal mengambil odometer.', ['plate' => $plate, 'exception' => $e->getMessage()]);

            return null;
        }
        if (! $response->successful()) {
            Log::warning('McEasy: odometer ditolak.', ['plate' => $plate, 'status' => $response->status()]);

            return null;
        }

        foreach ((array) $response->json('data') as $row) {
            if (is_array($row) && preg_replace('/\s*-\s*CAM$/i', '', (string) ($row['licensePlate'] ?? '')) === $plate) {
                return $row;
            }
        }

        return null;
    }
}
