<?php

namespace App\Console\Commands;

use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Services\AlertGenerator;
use App\Modules\Monitoring\Services\AlertNotifier;
use App\Modules\Monitoring\Services\SettingsService;
use Illuminate\Console\Command;

class EvaluateMonitoringAlerts extends Command
{
    protected $signature = 'monitoring:evaluate';

    protected $description = 'Bangkitkan alert Monitoring Center: perangkat offline, SOS/perilaku POD, ETA terlambat, servis terlewat.';

    public function handle(AlertGenerator $generator, AlertNotifier $notifier): int
    {
        $new = $generator->run();
        $new['escalated'] = $this->escalate($notifier);
        $this->info('Alert baru: '.collect($new)->map(fn ($n, $k) => "{$k}={$n}")->implode(', '));

        return self::SUCCESS;
    }

    /** Alert yang melewati batas SLA tanpa diakui → kirim sekali lagi sebagai eskalasi. */
    private function escalate(AlertNotifier $notifier): int
    {
        if (! (app(SettingsService::class)->get('notify')['escalate_on_sla_breach'] ?? false)) {
            return 0;
        }
        $due = Alert::query()->where('status', 'NEW')->whereNull('escalated_at')->where('sla_due_at', '<', now())->get();
        $due->each(fn (Alert $a) => $notifier->notify($a, 'sla'));

        return $due->count();
    }
}
