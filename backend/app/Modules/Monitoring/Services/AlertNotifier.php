<?php

namespace App\Modules\Monitoring\Services;

use App\Modules\Monitoring\Models\Alert;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Kirim alert penting ke Telegram dan/atau WhatsApp. Aturan:
 *  - hanya bila diaktifkan di Pengaturan, severity ≥ ambang, dan BUKAN mode simulasi (data simulasi tidak boleh membunyikan HP orang);
 *  - penerima per cabang (jika diisi) menggantikan penerima umum;
 *  - kegagalan kirim tidak pernah mengganggu pembuatan alert.
 */
class AlertNotifier
{
    private const RANK = ['low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4];

    public function __construct(private readonly SettingsService $settings) {}

    public function shouldNotify(Alert $alert): bool
    {
        $cfg = $this->settings->get('notify');

        return ! $this->settings->get('simulation') && ($cfg['enabled'] ?? false)
            && (self::RANK[$alert->severity] ?? 0) >= (self::RANK[$cfg['min_severity'] ?? 'critical'] ?? 4);
    }

    /** @return array{telegram: string|null, whatsapp: array<int, string>} */
    public function recipients(?int $branchId): array
    {
        $cfg = $this->settings->get('notify');
        $branch = $branchId ? ($cfg['by_branch'][$branchId] ?? $cfg['by_branch'][(string) $branchId] ?? null) : null;
        $telegram = trim((string) (($branch['telegram_chat_id'] ?? '') ?: ($cfg['telegram_chat_id'] ?? '')));
        $wa = ($branch['whatsapp_numbers'] ?? []) ?: ($cfg['whatsapp_numbers'] ?? []);

        return ['telegram' => $telegram !== '' ? $telegram : null, 'whatsapp' => array_values(array_filter(array_map('trim', (array) $wa)))];
    }

    public function message(Alert $alert, string $kind = 'new'): string
    {
        $icon = ['critical' => '🚨', 'high' => '⚠️', 'medium' => '🔔', 'low' => 'ℹ️'][$alert->severity] ?? '🔔';
        $head = $kind === 'sla' ? "⏰ SLA TERLEWAT — belum ditangani\n" : '';
        $lines = [
            $head."{$icon} [".strtoupper($alert->severity)."] {$alert->title}",
            collect([$alert->plate ? "Unit: {$alert->plate}" : null, $alert->driver_name ? "Driver: {$alert->driver_name}" : null])->filter()->implode(' · '),
            'Waktu: '.$alert->occurred_at->format('d M H:i').($alert->sla_due_at ? ' · Batas respon: '.$alert->sla_due_at->format('H:i') : ''),
            (string) config('alert_notify.dashboard_url'),
        ];

        return collect($lines)->filter()->implode("\n");
    }

    /** @return array{telegram: string, whatsapp: string} status per kanal: sent | skipped | failed */
    public function send(string $text, ?int $branchId): array
    {
        $to = $this->recipients($branchId);

        return ['telegram' => $this->telegram($to['telegram'], $text), 'whatsapp' => $this->whatsapp($to['whatsapp'], $text)];
    }

    private function telegram(?string $chatId, string $text): string
    {
        $token = (string) config('alert_notify.telegram.bot_token');
        if (! $chatId || $token === '') {
            return 'skipped';
        }

        try {
            return Http::timeout(10)->post("https://api.telegram.org/bot{$token}/sendMessage", ['chat_id' => $chatId, 'text' => $text, 'disable_web_page_preview' => true])->successful() ? 'sent' : 'failed';
        } catch (Throwable) {
            return 'failed';
        }
    }

    /** @param array<int, string> $numbers */
    private function whatsapp(array $numbers, string $text): string
    {
        $url = (string) config('alert_notify.whatsapp.url');
        if ($numbers === [] || $url === '') {
            return 'skipped';
        }

        $ok = true;
        foreach ($numbers as $number) {
            try {
                $r = Http::timeout(10)->withHeaders(['Authorization' => (string) config('alert_notify.whatsapp.token')])->asForm()
                    ->post($url, [config('alert_notify.whatsapp.target_field') => $number, config('alert_notify.whatsapp.message_field') => $text]);
                $ok = $ok && $r->successful();
            } catch (Throwable) {
                $ok = false;
            }
        }

        return $ok ? 'sent' : 'failed';
    }

    /** Kirim notifikasi satu alert (baru / SLA terlewat) dan tandai waktunya. */
    public function notify(Alert $alert, string $kind = 'new'): void
    {
        if (! $this->shouldNotify($alert)) {
            return;
        }
        $this->send($this->message($alert, $kind), $alert->branch_id);
        $alert->forceFill([$kind === 'sla' ? 'escalated_at' : 'notified_at' => now()])->save();
    }
}
