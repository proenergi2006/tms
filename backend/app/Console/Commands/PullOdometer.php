<?php

namespace App\Console\Commands;

use App\Modules\Monitoring\Services\McEasyOdometerService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class PullOdometer extends Command
{
    protected $signature = 'telematics:pull-odometer {--date= : Tanggal (YYYY-MM-DD, zona Jakarta); bawaan kemarin}';

    protected $description = 'Tarik odometer harian dari McEasy (nilai hari kemarin sudah final)';

    public function handle(McEasyOdometerService $service): int
    {
        $date = $this->option('date')
            ? Carbon::parse((string) $this->option('date'), 'Asia/Jakarta')
            : now('Asia/Jakarta')->subDay();

        $r = $service->pull($date);
        $this->info("Odometer {$date->toDateString()}: {$r['saved']} tersimpan, {$r['skipped']} dilewati.");

        return self::SUCCESS;
    }
}
