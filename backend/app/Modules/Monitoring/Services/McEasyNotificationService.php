<?php

namespace App\Modules\Monitoring\Services;

use App\Models\User;
use App\Modules\Monitoring\Telematics\McEasyProvider;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Daftar notifikasi/alert McEasy apa adanya (GET /notifications), SEMUA kode alert,
 * tidak hanya yang dipetakan ke alert TMS. Hanya-baca: tidak menyimpan apa pun ke DB.
 */
class McEasyNotificationService
{
    private const SCAN_PAGES = 30;

    public function __construct(private McEasyDashboardService $dash) {}

    private function cfg(): array
    {
        return (array) config('telematics.vendors.mceasy');
    }

    /** Katalog kode alert (GET /notifications/alert-codes), cache 1 jam. @return array<int, array<string, mixed>> */
    public function catalog(): array
    {
        $c = $this->cfg();
        if (! $this->dash->configured()) {
            return [];
        }

        return Cache::remember('mceasy.alert-codes', 3600, function () use ($c) {
            try {
                $r = Http::withToken((string) $c['token'])->acceptJson()->timeout(30)->get(rtrim((string) $c['base_url'], '/').'/notifications/alert-codes');
            } catch (Throwable) {
                return [];
            }

            return $r->successful() ? collect($r->json('data') ?? [])->map(fn ($a) => [
                'code' => (int) ($a['alertCode'] ?? 0),
                'name_id' => $a['descriptionIdn'] ?? $a['descriptionEng'] ?? '',
                'name_en' => $a['descriptionEng'] ?? '',
                'category_id' => $a['alertCategories'][0]['categoryIdn'] ?? '',
                'category_en' => $a['alertCategories'][0]['categoryEng'] ?? '',
                'mapped' => isset(McEasyProvider::ALERT_CODES[(int) ($a['alertCode'] ?? 0)]),
            ])->sortBy('code')->values()->all() : [];
        });
    }

    /**
     * @return array{rows: array, total: int, page: int, per_page: int, note: ?string, catalog: array}
     */
    public function list(User $user, ?int $branchId, Carbon $from, Carbon $to, ?string $plate, ?int $code, int $page, int $perPage): array
    {
        $en = ReportText::english();
        $catalog = collect($this->catalog())->keyBy('code');
        $out = ['rows' => [], 'total' => 0, 'page' => $page, 'per_page' => $perPage, 'note' => null,
            'catalog' => $catalog->map(fn ($a) => ['code' => $a['code'], 'name' => $en ? $a['name_en'] : $a['name_id'], 'category' => $en ? $a['category_en'] : $a['category_id'], 'mapped' => $a['mapped']])->values()->all()];

        if (! $this->dash->configured()) {
            $out['note'] = ReportText::tr('McEasy belum dikonfigurasi.');

            return $out;
        }

        $plates = array_keys($this->dash->unitsFor($user, $branchId));
        if ($plate) {
            $plates = array_values(array_intersect($plates, [$plate]));
        }
        if ($plates === []) {
            $out['note'] = ReportText::tr('Tidak ada unit yang boleh dilihat.');

            return $out;
        }

        $c = $this->cfg();
        $base = rtrim((string) $c['base_url'], '/');
        $plateQuery = collect($plates)->flatMap(fn ($p) => [$p, "{$p} - CAM"])->map(fn ($p) => 'licensePlate='.rawurlencode($p))->implode('&');
        $url = fn (int $pg, int $limit) => "{$base}/notifications?{$plateQuery}&".http_build_query([
            'startDate' => $from->format('Y-m-d\\TH:i:s.000\\Z'),
            'endDate' => $to->format('Y-m-d\\TH:i:s.000\\Z'),
            'limit' => $limit,
            'page' => $pg,
        ]);

        try {
            if ($code === null) {
                $r = Http::withToken((string) $c['token'])->acceptJson()->timeout(30)->get($url($page, $perPage));
                if (! $r->successful()) {
                    $out['note'] = ReportText::tr('McEasy menolak permintaan').': '.($r->json('message') ?? $r->status());

                    return $out;
                }
                $out['total'] = (int) $r->json('metadata.total_count', 0);
                $out['rows'] = collect($r->json('data.paginated_result') ?? [])->map(fn ($x) => $this->row($x, $catalog, $en))->all();

                return $out;
            }

            // Filter kode alert dilakukan di sisi TMS (parameter filter kode belum terkonfirmasi di API):
            // halaman 100 baris dipindai paralel, maksimum SCAN_PAGES halaman.
            $first = Http::withToken((string) $c['token'])->acceptJson()->timeout(30)->get($url(1, 100));
            if (! $first->successful()) {
                $out['note'] = ReportText::tr('McEasy menolak permintaan').': '.($first->json('message') ?? $first->status());

                return $out;
            }
            $all = $first->json('data.paginated_result') ?? [];
            $pages = min((int) $first->json('metadata.total_page', 1), self::SCAN_PAGES);
            if ($pages > 1) {
                $responses = Http::pool(function (Pool $pool) use ($url, $pages, $c) {
                    foreach (range(2, $pages) as $pg) {
                        $pool->as((string) $pg)->withToken((string) $c['token'])->acceptJson()->timeout(30)->get($url($pg, 100));
                    }
                });
                foreach ($responses as $resp) {
                    if (! $resp instanceof \Throwable && $resp->successful()) {
                        $all = array_merge($all, $resp->json('data.paginated_result') ?? []);
                    }
                }
            }
            $filtered = collect($all)->filter(fn ($x) => (int) ($x['alertCode'] ?? 0) === $code)->sortByDesc('date')->values();
            $out['total'] = $filtered->count();
            $out['rows'] = $filtered->slice(($page - 1) * $perPage, $perPage)->map(fn ($x) => $this->row($x, $catalog, $en))->values()->all();
            if ((int) $first->json('metadata.total_page', 1) > self::SCAN_PAGES) {
                $out['note'] = ReportText::tr('Filter kode hanya memindai data terbaru; persempit rentang tanggal.');
            }
        } catch (Throwable $e) {
            $out['note'] = ReportText::tr('Gagal menghubungi McEasy.');
        }

        return $out;
    }

    /** @param array<string, mixed> $x */
    private function row(array $x, $catalog, bool $en): array
    {
        $code = (int) ($x['alertCode'] ?? 0);
        $cat = $catalog->get($code);
        $at = isset($x['date']) ? Carbon::parse($x['date'])->setTimezone(config('app.timezone')) : null;

        return [
            'id' => substr(sha1($code.'|'.($x['licensePlate'] ?? '').'|'.($x['date'] ?? '')), 0, 16),
            'code' => $code,
            'type' => $x['alertType'] ?? '',
            'name' => $cat ? ($en ? $cat['name_en'] : $cat['name_id']) : ($x['alertType'] ?? ''),
            'category' => $cat ? ($en ? $cat['category_en'] : $cat['category_id']) : '',
            'mapped' => isset(McEasyProvider::ALERT_CODES[$code]),
            'at' => $at?->toIso8601String(),
            'plate' => preg_replace('/\s*-\s*CAM$/i', '', (string) ($x['licensePlate'] ?? '')),
            'driver' => $x['driverName'] ?? '',
            'lat' => $x['latitude'] ?? null,
            'lng' => $x['longitude'] ?? null,
            'geofence' => implode(', ', array_filter((array) ($x['geolocation'] ?? []), 'is_string')),
            'threshold' => $x['threshold'] ?? '',
            'actual' => $x['actual'] ?? '',
            'photo' => is_string($x['image'][0] ?? null) ? $x['image'][0] : null,
            'video' => is_string($x['video'][0] ?? null) ? $x['video'][0] : null,
        ];
    }
}
