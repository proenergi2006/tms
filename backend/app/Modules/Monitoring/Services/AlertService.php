<?php

namespace App\Modules\Monitoring\Services;

use App\Models\User;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\MasterData\Models\Driver;
use App\Modules\Monitoring\Models\Alert;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Antrian alert Monitoring Center: severity (critical/high/medium/low), SLA
 * respons, dan siklus NEW → ACK → HANDLING → CLOSED. Dedupe lewat
 * `dedupe_key`: alert yang sama tidak dibuat ulang selama yang lama belum CLOSED.
 */
class AlertService
{
    public const SEVERITIES = ['critical', 'high', 'medium', 'low'];

    public function __construct(private readonly SettingsService $settings) {}

    /** @param array<string, mixed> $data  type, severity, title wajib. @return array{0: Alert, 1: bool} [alert, baru?] */
    public function raise(array $data): array
    {
        if (! empty($data['dedupe_key'])) {
            $open = Alert::query()->where('dedupe_key', $data['dedupe_key'])->where('status', '!=', 'CLOSED')->first();
            if ($open !== null) {
                return [$open, false];
            }
        }

        $occurred = Carbon::parse($data['occurred_at'] ?? now());
        $sla = (int) ($this->settings->get('alert_sla_minutes')[$data['severity']] ?? 60);

        if (empty($data['branch_id'])) {
            $data['branch_id'] = $this->resolveBranch($data['plate'] ?? null, $data['syop_driver_id'] ?? null);
        }

        $alert = Alert::query()->create($data + ['occurred_at' => $occurred, 'sla_due_at' => $occurred->copy()->addMinutes($sla), 'status' => 'NEW']);

        try {
            app(AlertNotifier::class)->notify($alert);
        } catch (Throwable) {
            // notifikasi gagal tidak boleh menggagalkan pembuatan alert
        }

        return [$alert, true];
    }

    private function resolveBranch(?string $plate, ?int $driverId): ?int
    {
        if ($plate) {
            $id = Fleet::query()->where('plate_number', $plate)->value('branch_id');
            if ($id) {
                return $id;
            }
        }

        return $driverId ? Driver::query()->where('syop_driver_id', $driverId)->value('branch_id') : null;
    }

    public function acknowledge(Alert $alert, User $user): Alert
    {
        if ($alert->status === 'NEW') {
            $alert->update([
                'status' => 'ACK', 'acknowledged_at' => now(), 'acknowledged_by' => $user->id,
                'response_seconds' => max(0, (int) $alert->occurred_at->diffInSeconds(now())),
            ]);
        }

        return $alert;
    }

    public function handle(Alert $alert, User $user, ?string $note = null): Alert
    {
        if ($alert->status === 'NEW') {
            $this->acknowledge($alert, $user);
        }
        if ($alert->status !== 'CLOSED') {
            $alert->update(['status' => 'HANDLING', 'handled_by' => $user->id, 'resolution' => $note ?: $alert->resolution]);
        }

        return $alert;
    }

    public function close(Alert $alert, User $user, string $resolution): Alert
    {
        if ($alert->status === 'NEW') {
            $this->acknowledge($alert, $user);
        }
        $alert->update(['status' => 'CLOSED', 'closed_at' => now(), 'handled_by' => $alert->handled_by ?? $user->id, 'resolution' => $resolution]);

        return $alert;
    }

    /** Tutup otomatis alert yang kondisinya sudah selesai (mis. perangkat online lagi). */
    public function autoClose(string $dedupeKey, string $note): void
    {
        Alert::query()->where('dedupe_key', $dedupeKey)->where('status', '!=', 'CLOSED')
            ->update(['status' => 'CLOSED', 'closed_at' => now(), 'resolution' => $note]);
    }
}
