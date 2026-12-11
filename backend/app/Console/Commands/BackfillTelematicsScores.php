<?php

namespace App\Console\Commands;

use App\Modules\DriverScoring\Models\DriverScoreEvent;
use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Models\TelematicsEventMap;
use App\Modules\Monitoring\Models\TelematicsRawEvent;
use App\Modules\Monitoring\Services\ScoreEventBridge;
use App\Modules\Monitoring\Services\TelematicsIngestService;
use App\Modules\Monitoring\Telematics\EventCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Susulkan kejadian lama ke Review Event, mis. setelah driver tetap unit baru didaftarkan.
 * Event hasil susulan ditandai detail.backfill sehingga TIDAK ikut auto-valid.
 * Aman dijalankan berulang.
 */
class BackfillTelematicsScores extends Command
{
    protected $signature = 'telematics:backfill-scores {plate : Plat unit} {--from= : Tanggal awal, mis. 2026-12-01} {--vendor=mceasy}';

    protected $description = 'Tarik kejadian lama dari vendor dan masukkan ke Review Event Penilaian Driver.';

    public function handle(TelematicsIngestService $ingest, ScoreEventBridge $bridge): int
    {
        $plate = (string) $this->argument('plate');
        $vendor = (string) $this->option('vendor');
        $config = config("telematics.vendors.{$vendor}");
        if (! $this->option('from') || ! is_array($config)) {
            $this->error('Isi --from=YYYY-MM-DD dan vendor yang terdaftar.');

            return self::FAILURE;
        }

        $from = Carbon::parse($this->option('from'), 'Asia/Jakarta')->startOfDay();
        $lastId = (int) DriverScoreEvent::query()->max('id');

        $provider = new $config['adapter'](array_merge($config, ['plates' => $plate]));
        $pulled = $ingest->handleBatch($vendor, $provider->pull($from));
        $this->info("Tarik data: diterima {$pulled['received']}, sudah ada {$pulled['duplicates']}, gagal {$pulled['failed']}");

        $alerts = 0;
        TelematicsRawEvent::query()->where('vendor', $vendor)->where('kind', 'event')->whereNotNull('processed_at')
            ->chunkById(500, function ($rows) use ($bridge, $vendor, $plate, $from, &$alerts) {
                foreach ($rows as $row) {
                    $item = $row->payload;
                    $time = isset($item['time']) ? Carbon::parse($item['time']) : null;
                    if (($item['plate'] ?? null) !== $plate || $time === null || $time->lt($from)) {
                        continue;
                    }

                    $code = strtolower((string) ($item['code'] ?? ''));
                    $type = TelematicsEventMap::query()->where('vendor', $vendor)->where('vendor_code', $code)->value('event_type')
                        ?? (EventCatalog::DEFAULT[$code][0] ?? null);
                    // SOS tidak dinilai; man hole/bottom loading butuh cek geofence saat kejadian.
                    if ($type === null || in_array($type, ['sos', 'manhole_open', 'bottom_loading'], true)) {
                        continue;
                    }

                    $who = $bridge->record('vendor', "{$vendor}:{$item['id']}", $type, $plate, $time, isset($item['driver_id']) ? (int) $item['driver_id'] : null, [
                        'latitude' => $item['lat'] ?? null, 'longitude' => $item['lng'] ?? null, 'speed_kmh' => $item['speed'] ?? null,
                        'detail' => ($item['detail'] ?? []) + array_filter(['video_url' => $item['video_url'] ?? null]),
                    ]);

                    if ($who['driver_id'] !== null) {
                        $alerts += Alert::query()->where('dedupe_key', "evt:{$vendor}:{$item['id']}")->whereNull('syop_driver_id')
                            ->update(['syop_driver_id' => $who['driver_id'], 'driver_name' => $who['driver_name']]);
                    }
                }
            });

        $created = DriverScoreEvent::query()->where('id', '>', $lastId)->where('plate', $plate)->get();
        foreach ($created as $event) {
            $event->update(['detail' => ($event->detail ?? []) + ['backfill' => true]]);
        }

        $this->info("Event penilaian baru: {$created->count()} (perlu review: {$created->where('review_status', DriverScoreEvent::NEW)->count()})");
        $this->info("Alert yang dilengkapi nama driver: {$alerts}");

        return self::SUCCESS;
    }
}
