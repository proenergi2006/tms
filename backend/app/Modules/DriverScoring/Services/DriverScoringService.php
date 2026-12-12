<?php

namespace App\Modules\DriverScoring\Services;

use App\Models\User;
use App\Modules\DriverScoring\Models\DriverMonthlyScore;
use App\Modules\DriverScoring\Models\DriverScoreConfig;
use App\Modules\DriverScoring\Models\DriverScoreEvent;
use App\Modules\DriverScoring\Models\DriverTripScore;
use App\Modules\MasterData\Models\Driver;
use App\Modules\Monitoring\Services\AlertService;
use App\Modules\Monitoring\Services\RouteService;
use App\Modules\Monitoring\Services\TripFactsService;
use App\Support\OspodTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mesin Penilaian Driver (BRD bab 6-8). Sumber event: POD PWA lewat OSPOD
 * (`syncFromOspod`) dan, nanti, adapter vendor (`ingestEvent`). Hanya event
 * VALID yang mengurangi skor (BR-03).
 *
 * Rumus (perbaikan atas BR-02, lihat hasil review BRD):
 *  - kategori per-km (safety/behavior/efficiency): 100 − poin ÷ max(km, lantai) × 100 × skala;
 *    lantai km mencegah trip pendek berfluktuasi liar.
 *  - kategori per-trip (sop): 100 − poin trip; bulanan = rata-rata skor trip
 *    (pelanggaran per-trip tidak boleh "diencerkan" km tempuh).
 *  - final = rata-rata terbobot hanya atas kategori AKTIF & terukur.
 */
class DriverScoringService
{
    // -- Konfigurasi --

    /** @return array<string, mixed> */
    public function settingsFor(Carbon $at): array
    {
        $config = DriverScoreConfig::query()->whereDate('effective_from', '<=', $at)->orderByDesc('effective_from')->orderByDesc('id')->first();

        return $config?->settings ?? ScoringDefaults::settings();
    }

    public function configIdFor(Carbon $at): ?int
    {
        return DriverScoreConfig::query()->whereDate('effective_from', '<=', $at)->orderByDesc('effective_from')->orderByDesc('id')->value('id');
    }

    // -- Sinkron dari OSPOD --

    /** @return array{ok: bool, trips: int, events: int} */
    public function syncFromOspod(Carbon $from, Carbon $to): array
    {
        $baseUrl = config('services.ospod.base_url');
        $apiKey = config('services.ospod.tms_api_key');
        if (empty($baseUrl) || empty($apiKey)) {
            return ['ok' => false, 'trips' => 0, 'events' => 0];
        }

        $trips = 0;
        $events = 0;
        $touched = [];
        $page = 1;

        try {
            do {
                $response = Http::withHeaders(['X-TMS-Api-Key' => $apiKey])->timeout(30)
                    ->get(rtrim($baseUrl, '/').'/tms/trip-metrics', ['date_from' => $from->toDateString(), 'date_to' => $to->toDateString(), 'page' => $page, 'per_page' => 50]);
                if (! $response->successful()) {
                    Log::warning('DriverScoring: OSPOD trip-metrics non-2xx.', ['status' => $response->status()]);

                    return ['ok' => false, 'trips' => $trips, 'events' => $events];
                }

                foreach ($response->json('data') ?? [] as $trip) {
                    $count = $this->ingestTrip($trip);
                    if ($count !== null) {
                        $trips++;
                        $events += $count;
                        $touched[] = (int) $trip['id_dsd'];
                    }
                }
                $last = (int) $response->json('meta.last_page', 1);
                $page++;
            } while ($page <= $last);
        } catch (Throwable $e) {
            Log::error('DriverScoring: gagal menarik trip-metrics.', ['exception' => $e->getMessage()]);

            return ['ok' => false, 'trips' => $trips, 'events' => $events];
        }

        $touched = array_merge($touched, $this->applyAutoValidation());
        $this->recomputeTrips(array_unique($touched));

        return ['ok' => true, 'trips' => $trips, 'events' => $events];
    }

    /** @param array<string, mixed> $trip  @return int|null jumlah event BARU; null = dilewati */
    private function ingestTrip(array $trip): ?int
    {
        $driverId = $trip['driver']['syop_driver_id'] ?? null;
        if ($driverId === null || empty($trip['mulai_at']) || empty($trip['id_dsd'])) {
            return null;
        }

        $started = OspodTime::parse($trip['mulai_at']);
        $period = $started->copy()->setTimezone(OspodTime::zone())->format('Y-m'); // periode mengikuti bulan lokal
        $settings = $this->settingsFor($started);
        $branchId = Driver::query()->where('syop_driver_id', $driverId)->value('branch_id');
        $fact = app(TripFactsService::class)->upsert($trip, $branchId);
        $sop = $trip['sop'] ?? [];
        $endAt = OspodTime::parse($trip['sampai_pool_at'] ?? $trip['selesai_at'] ?? $trip['mulai_at']);
        $isFinal = ! empty($trip['sampai_pool_at']) || (! empty($trip['selesai_at']) && Carbon::parse($trip['selesai_at'])->lte(now()->subDay()));

        $candidates = [];
        foreach ($trip['events'] ?? [] as $e) {
            if ($e['type'] === 'speeding' && (float) ($e['speed_kmh'] ?? 0) < $settings['speeding_min_kmh']) {
                continue;
            }
            $at = Carbon::parse($e['occurred_at']);
            $candidates[] = $e + ['external_id' => "pwa:{$trip['id_dsd']}:{$e['type']}:{$at->timestamp}"];
        }

        $sopFlags = [
            'insufficient_rest' => ! empty($trip['is_insufficient_rest']),
            'p2h_berangkat_missing' => empty($sop['p2h_berangkat']),
            'p2h_pulang_missing' => $isFinal && empty($sop['p2h_pulang']),
            'pod_incomplete' => $isFinal && ! (($sop['tanda_tangan'] ?? false) && ($sop['realisasi_volume'] ?? false) && ($sop['foto_bongkaran'] ?? false)),
            'late_delivery' => ($sop['terlambat_tiba'] ?? null) === true,
        ];
        foreach ($sopFlags as $type => $flag) {
            if ($flag) {
                $detail = $type === 'insufficient_rest' ? ['rest_hours' => $trip['rest_hours_before_shift']] : [];
                $candidates[] = ['type' => $type, 'occurred_at' => $endAt->toIso8601String(), 'latitude' => null, 'longitude' => null, 'speed_kmh' => null, 'detail' => $detail, 'external_id' => "pwa:{$trip['id_dsd']}:{$type}"];
            }
        }

        // Deviasi rute baku: jarak tempuh jauh melebihi jarak baku rute + toleransi (hanya trip yang sudah final).
        $dev = $isFinal && $fact ? app(RouteService::class)->deviation($fact->route, (float) ($trip['km'] ?? 0)) : null;
        if ($dev) {
            $detail = ['rute' => $dev['route']->name, 'jarak_baku_km' => $dev['std_km'], 'jarak_tempuh_km' => $dev['km'], 'deviasi_pct' => $dev['deviation_pct']];
            $candidates[] = ['type' => 'route_deviation', 'occurred_at' => $endAt->toIso8601String(), 'latitude' => null, 'longitude' => null, 'speed_kmh' => null, 'detail' => $detail, 'external_id' => "pwa:{$trip['id_dsd']}:route_deviation"];
            app(AlertService::class)->raise([
                'type' => 'route_deviation', 'severity' => 'medium', 'title' => "Menyimpang dari rute baku +{$dev['deviation_pct']}% ({$dev['route']->name})",
                'plate' => $trip['kendaraan_plat'], 'syop_driver_id' => $driverId, 'driver_name' => $trip['driver']['nama'] ?? null, 'branch_id' => $branchId, 'id_dsd' => $trip['id_dsd'],
                'occurred_at' => $endAt, 'dedupe_key' => "route:{$trip['id_dsd']}", 'detail' => $detail + ['no_spj' => $trip['no_spj']],
            ]);
        }

        $created = 0;
        foreach ($candidates as $c) {
            $c['occurred_at'] = OspodTime::parse($c['occurred_at'])->toIso8601String();
            // Event lama yang tersimpan bergeser zona waktu dibetulkan jamnya saja (hasil review tetap).
            DriverScoreEvent::query()->where('source', 'pwa')->where('external_id', $c['external_id'])->get()
                ->each(fn (DriverScoreEvent $e) => $e->update(['occurred_at' => Carbon::parse($c['occurred_at'])]));
            $created += $this->ingestEvent('pwa', $c['external_id'], [
                'syop_driver_id' => $driverId, 'id_dsd' => $trip['id_dsd'], 'no_spj' => $trip['no_spj'], 'plate' => $trip['kendaraan_plat'],
                'type' => $c['type'], 'occurred_at' => $c['occurred_at'], 'latitude' => $c['latitude'], 'longitude' => $c['longitude'],
                'speed_kmh' => $c['speed_kmh'], 'detail' => $c['detail'] ?? null,
            ], $branchId) ? 1 : 0;
        }

        DriverTripScore::query()->updateOrCreate(['id_dsd' => $trip['id_dsd']], [
            'no_spj' => $trip['no_spj'], 'nomor_do' => $trip['nomor_do'], 'customer' => $trip['customer'],
            'syop_driver_id' => $driverId, 'driver_name' => $trip['driver']['nama'], 'branch_id' => $branchId, 'plate' => $trip['kendaraan_plat'],
            'period' => $period, 'started_at' => $started, 'km' => $trip['km'], 'ping_count' => $trip['ping_count'],
            'metrics' => [
                'sop' => $sop, 'rest_hours' => $trip['rest_hours_before_shift'], 'night' => $trip['is_night_driving'],
                'mulai_at' => $trip['mulai_at'], 'selesai_at' => $trip['selesai_at'], 'sampai_pool_at' => $trip['sampai_pool_at'], 'final' => $isFinal,
                'covered' => ['behavior' => $trip['ping_count'] >= $settings['min_pings_for_behavior']],
            ],
        ]);

        return $created;
    }

    /**
     * Pintu masuk SATU jalur untuk event dari sumber mana pun (POD PWA
     * sekarang, adapter vendor nanti). Idempoten lewat (source, external_id)
     * — event yang sudah ada, termasuk hasil review-nya, TIDAK ditimpa.
     *
     * @param  array<string, mixed>  $data
     * @return bool true bila event baru dibuat
     */
    public function ingestEvent(string $source, string $externalId, array $data, ?int $branchId = null): bool
    {
        $occurred = Carbon::parse($data['occurred_at']);
        $typeCfg = $this->settingsFor($occurred)['types'][$data['type']] ?? null;
        if ($typeCfg === null) {
            return false; // tipe tak dikenal — abaikan, jangan merusak skor
        }

        $event = DriverScoreEvent::query()->firstOrCreate(
            ['source' => $source, 'external_id' => $externalId],
            $data + [
                'branch_id' => $branchId, 'category' => $typeCfg['category'], 'level' => $typeCfg['level'],
                'review_status' => $typeCfg['review'] === 'auto' ? DriverScoreEvent::VALID : DriverScoreEvent::NEW,
                'review_note' => $typeCfg['review'] === 'auto' ? 'Otomatis valid (data sistem)' : null,
            ],
        );

        return $event->wasRecentlyCreated;
    }

    /**
     * BR-04: event level 2 yang belum direview > N hari dianggap VALID;
     * level 1 tetap menunggu review.
     *
     * @return array<int, int> id_dsd yang skornya perlu dihitung ulang
     */
    public function applyAutoValidation(): array
    {
        $days = (int) ($this->settingsFor(now())['auto_valid_days'] ?? 3);
        $events = DriverScoreEvent::query()->where('review_status', DriverScoreEvent::NEW)->where('level', '>=', 2)
            ->where('occurred_at', '<=', now()->subDays($days))->get()
            // Event susulan (telematics:backfill-scores) selalu menunggu review manusia.
            ->reject(fn (DriverScoreEvent $e) => ! empty($e->detail['backfill']));

        foreach ($events as $event) {
            $event->update(['review_status' => DriverScoreEvent::VALID, 'review_note' => "Otomatis valid: belum direview > {$days} hari (BR-04)", 'reviewed_at' => now()]);
        }

        return $events->pluck('id_dsd')->filter()->all();
    }

    // -- Review --

    /** @return array{ok: bool, message?: string} */
    public function reviewEvent(DriverScoreEvent $event, string $status, ?string $note, User $user): array
    {
        $period = $event->occurred_at->format('Y-m');
        if (DriverMonthlyScore::query()->where('syop_driver_id', $event->syop_driver_id)->where('period', $period)->where('status', DriverMonthlyScore::FINAL)->exists()) {
            return ['ok' => false, 'message' => 'Skor periode ini sudah FINAL; event tidak bisa diubah.'];
        }

        $event->update(['review_status' => $status, 'review_note' => $note, 'reviewed_by' => $user->id, 'reviewed_at' => now()]);

        if ($event->id_dsd) {
            $this->recomputeTrips([(int) $event->id_dsd]);
        }

        return ['ok' => true];
    }

    /**
     * Review banyak event sekaligus. Event di periode yang skornya sudah FINAL dilewati. Trip terkait
     * dihitung ulang sekali di akhir (bukan per event).
     *
     * @param  iterable<DriverScoreEvent>  $events
     * @return array{updated: int, skipped: int}
     */
    public function bulkReview(iterable $events, string $status, ?string $note, User $user): array
    {
        $final = DriverMonthlyScore::query()->where('status', DriverMonthlyScore::FINAL)->get(['syop_driver_id', 'period'])
            ->mapWithKeys(fn ($m) => ["{$m->syop_driver_id}|{$m->period}" => true])->all();
        $ids = [];
        $dsds = [];
        $skipped = 0;
        foreach ($events as $e) {
            if (isset($final["{$e->syop_driver_id}|{$e->occurred_at->format('Y-m')}"])) {
                $skipped++;

                continue;
            }
            $ids[] = $e->id;
            if ($e->id_dsd) {
                $dsds[] = (int) $e->id_dsd;
            }
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            DriverScoreEvent::query()->whereIn('id', $chunk)->update(['review_status' => $status, 'review_note' => $note, 'reviewed_by' => $user->id, 'reviewed_at' => now()]);
        }
        if ($dsds !== []) {
            $this->recomputeTrips(array_values(array_unique($dsds)));
        }

        return ['updated' => count($ids), 'skipped' => $skipped];
    }

    // -- Perhitungan --

    /** @param array<int, int> $idDsds */
    public function recomputeTrips(array $idDsds): void
    {
        $months = [];
        foreach ($idDsds as $idDsd) {
            $trip = $this->recomputeTrip((int) $idDsd);
            if ($trip !== null) {
                $months["{$trip->syop_driver_id}|{$trip->period}"] = [$trip->syop_driver_id, $trip->period];
            }
        }
        foreach ($months as [$driverId, $period]) {
            $this->recomputeMonth((int) $driverId, $period);
        }
    }

    public function recomputeTrip(int $idDsd): ?DriverTripScore
    {
        $trip = DriverTripScore::query()->where('id_dsd', $idDsd)->first();
        if ($trip === null) {
            return null;
        }

        $settings = $this->settingsFor($trip->started_at ?? now());
        $this->linkAlertEvents($trip);
        $events = DriverScoreEvent::query()->where('id_dsd', $idDsd)->get();

        $points = array_fill_keys(ScoringDefaults::CATEGORIES, 0.0);
        foreach ($events->where('review_status', DriverScoreEvent::VALID) as $event) {
            $cfg = $settings['types'][$event->type] ?? null;
            if ($cfg !== null) {
                $points[$cfg['category']] += (float) $cfg['points'];
            }
        }

        $covered = $trip->metrics['covered'] ?? [];
        $scores = [];
        foreach (ScoringDefaults::CATEGORIES as $category) {
            $active = in_array($category, $settings['active_categories'], true);
            if (! $active || (($covered[$category] ?? true) === false)) {
                $scores[$category] = null;

                continue;
            }
            $scores[$category] = $category === 'sop'
                ? max(0.0, 100 - $points[$category])
                : $this->perKmScore($points[$category], (float) $trip->km, $settings);
        }

        $final = $this->weighted($scores, $settings['weights']);
        $zero = $events->whereIn('review_status', [DriverScoreEvent::NEW, DriverScoreEvent::VALID])
            ->contains(fn ($e) => ! empty(($settings['types'][$e->type] ?? [])['zero_tolerance']));

        $trip->update([
            'points' => $points, 'scores' => $scores, 'final_score' => $final, 'grade' => $this->grade($final, $settings),
            'has_zero_tolerance' => $zero, 'computed_at' => now(),
        ]);

        return $trip;
    }

    /**
     * Kaitkan susulan event alert (telematika) ke trip PWA: unit sama dan terjadi di antara mulai dan selesai trip.
     * Alert biasanya masuk sebelum trip tersinkron dari OSPOD, sehingga saat itu belum punya SPJ. Event yang
     * atribusinya dari bukti langsung (perangkat/sesi login) milik driver lain tidak dipindahkan.
     */
    private function linkAlertEvents(DriverTripScore $trip): void
    {
        $plate = $this->normalizePlate($trip->plate);
        if ($plate === '' || $trip->started_at === null) {
            return;
        }
        $m = $trip->metrics ?? [];
        $from = OspodTime::parse($m['mulai_at'] ?? null) ?? $trip->started_at->copy();
        $to = OspodTime::parse($m['sampai_pool_at'] ?? $m['selesai_at'] ?? null) ?? $from->copy()->addHours(24)->min(now());

        $events = DriverScoreEvent::query()->whereNull('id_dsd')->where('source', '!=', 'pwa')->whereBetween('occurred_at', [$from, $to])->get()
            ->filter(fn ($e) => $this->normalizePlate($e->plate) === $plate);
        if ($events->isEmpty() || DriverMonthlyScore::query()->where('syop_driver_id', $trip->syop_driver_id)->where('period', $trip->period)->where('status', DriverMonthlyScore::FINAL)->exists()) {
            return;
        }

        foreach ($events as $e) {
            $direct = in_array($e->detail['atribusi'] ?? null, ['device', 'session'], true);
            if ($direct && (int) $e->syop_driver_id !== (int) $trip->syop_driver_id) {
                continue;
            }
            $e->update([
                'id_dsd' => $trip->id_dsd, 'no_spj' => $trip->no_spj, 'syop_driver_id' => $trip->syop_driver_id, 'branch_id' => $trip->branch_id ?? $e->branch_id,
                'detail' => array_merge($e->detail ?? [], $direct ? [] : ['atribusi' => 'spj', 'perlu_konfirmasi' => true]),
            ]);
        }
    }

    private function normalizePlate(?string $plate): string
    {
        return preg_replace('/(CAM)?$/', '', preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $plate)), 1);
    }

    public function recomputeMonth(int $driverId, string $period): ?DriverMonthlyScore
    {
        $existing = DriverMonthlyScore::query()->where('syop_driver_id', $driverId)->where('period', $period)->first();
        if ($existing?->status === DriverMonthlyScore::FINAL) {
            return $existing;
        }

        $trips = DriverTripScore::query()->where('syop_driver_id', $driverId)->where('period', $period)->get();
        if ($trips->isEmpty()) {
            return null;
        }

        $start = Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfDay();
        $settings = $this->settingsFor($start);

        $scores = [];
        foreach (ScoringDefaults::CATEGORIES as $category) {
            if (! in_array($category, $settings['active_categories'], true)) {
                $scores[$category] = null;

                continue;
            }
            if ($category === 'sop') {
                $values = $trips->map(fn ($t) => $t->scores['sop'] ?? null)->filter(fn ($v) => $v !== null);
                $scores['sop'] = $values->isEmpty() ? null : round($values->avg(), 2);

                continue;
            }
            $coveredTrips = $trips->filter(fn ($t) => ($t->metrics['covered'][$category] ?? true) !== false);
            $scores[$category] = $coveredTrips->isEmpty() ? null : $this->perKmScore(
                (float) $coveredTrips->sum(fn ($t) => $t->points[$category] ?? 0),
                (float) $coveredTrips->sum('km'),
                $settings,
            );
        }

        $final = $this->weighted($scores, $settings['weights']);
        $km = (float) $trips->sum('km');
        $first = $trips->first();
        $isPast = $start->copy()->endOfMonth()->lt(now()->startOfMonth());

        return DriverMonthlyScore::query()->updateOrCreate(['syop_driver_id' => $driverId, 'period' => $period], [
            'driver_name' => $first->driver_name, 'branch_id' => $trips->pluck('branch_id')->filter()->first(),
            'trips' => $trips->count(), 'km' => $km, 'scores' => $scores, 'final_score' => $final,
            'grade' => $this->grade($final, $settings), 'ranked' => $km >= $settings['min_km_month'],
            'event_count' => DriverScoreEvent::query()->where('syop_driver_id', $driverId)->where('review_status', DriverScoreEvent::VALID)
                ->whereBetween('occurred_at', [$start, $start->copy()->endOfMonth()])->count(),
            'has_zero_tolerance' => $trips->contains('has_zero_tolerance', true),
            'status' => $isPast ? DriverMonthlyScore::DRAFT : DriverMonthlyScore::PROVISIONAL, 'computed_at' => now(),
        ]);
    }

    /** @return array{ok: bool, message?: string, count?: int} */
    public function finalizePeriod(string $period, User $user, bool $force = false): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfDay();
        $pending = DriverScoreEvent::query()->where('review_status', DriverScoreEvent::NEW)
            ->whereBetween('occurred_at', [$start, $start->copy()->endOfMonth()])->count();
        if ($pending > 0 && ! $force) {
            return ['ok' => false, 'message' => "Masih ada {$pending} event yang belum direview pada periode ini."];
        }

        $count = DriverMonthlyScore::query()->where('period', $period)->where('status', '!=', DriverMonthlyScore::FINAL)->update([
            'status' => DriverMonthlyScore::FINAL, 'finalized_by' => $user->id, 'finalized_at' => now(),
        ]);

        return ['ok' => true, 'count' => $count];
    }

    // -- Rumus --

    /** @param array<string, mixed> $settings */
    private function perKmScore(float $points, float $km, array $settings): float
    {
        $base = max($km, (float) $settings['min_km_floor']);

        return round(max(0.0, 100 - ($points / $base) * 100 * (float) $settings['scale']), 2);
    }

    /** @param array<string, float|null> $scores @param array<string, int|float> $weights */
    private function weighted(array $scores, array $weights): ?float
    {
        $sum = 0.0;
        $weightSum = 0.0;
        foreach ($scores as $category => $score) {
            if ($score !== null) {
                $sum += $score * (float) ($weights[$category] ?? 0);
                $weightSum += (float) ($weights[$category] ?? 0);
            }
        }

        return $weightSum > 0 ? round($sum / $weightSum, 2) : null;
    }

    /** @param array<string, mixed> $settings */
    public function grade(?float $score, array $settings): ?string
    {
        if ($score === null) {
            return null;
        }
        foreach ($settings['grades'] as $grade => $min) {
            if ($score >= $min) {
                return $grade;
            }
        }

        return 'E';
    }
}
