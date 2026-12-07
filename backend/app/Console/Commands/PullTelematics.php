<?php

namespace App\Console\Commands;

use App\Modules\Monitoring\Services\TelematicsIngestService;
use App\Modules\Monitoring\Telematics\TelematicsProvider;
use Illuminate\Console\Command;

/** Tarik data terbaru lewat REST API vendor (pelengkap webhook + rekonsiliasi harian, FR-INT-02/05). */
class PullTelematics extends Command
{
    protected $signature = 'telematics:pull {vendor? : Nama vendor di config/telematics.php} {--minutes=15 : Tarik data N menit terakhir (rekonsiliasi harian: 1440)}';

    protected $description = 'Tarik data posisi/BBM/trip/status perangkat dari API vendor telematika.';

    public function handle(TelematicsIngestService $ingest): int
    {
        $vendors = $this->argument('vendor') ? [$this->argument('vendor')] : array_keys(config('telematics.vendors'));
        foreach ($vendors as $name) {
            $config = config("telematics.vendors.{$name}");
            if (! is_array($config) || empty($config['base_url'])) {
                continue; // vendor belum dikonfigurasi (base_url kosong) — lewati
            }
            /** @var TelematicsProvider $provider */
            $provider = new $config['adapter']($config);
            $r = $ingest->handleBatch($name, $provider->pull(now()->subMinutes((int) $this->option('minutes'))));
            $this->info("{$name}: diterima {$r['received']}, duplikat {$r['duplicates']}, gagal {$r['failed']}");
        }

        return self::SUCCESS;
    }
}
