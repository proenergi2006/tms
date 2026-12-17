<?php

namespace App\Modules\Monitoring\Services;

use App\Modules\Monitoring\Models\DashboardSetting;

/**
 * Target KPI dan ambang batas dashboard/alert — satu tempat, bisa diubah dari
 * layar Pengaturan tanpa ubah kode. Semua angka di DEFAULTS adalah usulan
 * awal (sebagian meniru mockup dashboard logistik), BUKAN keputusan bisnis.
 */
class SettingsService
{
    public const DEFAULTS = [
        'targets' => [
            'eta_accuracy_pct' => 85, 'eta_tolerance_minutes' => 30, 'otif_pct' => 95, 'p2h_compliance_pct' => 100,
            'utilization_pct' => 80, 'availability_pct' => 90, 'safety_good_score' => 80, 'safety_good_driver_pct' => 85,
            'complaint_per_100' => 1.5, 'epod_hours' => 2, 'critical_response_seconds' => 120, 'in_full_tolerance_pct' => 0.5,
            'fuel_over_pct' => 15, 'idle_hours_per_day' => 3, 'laytime_limit_hours' => 4,
        ],
        'alert_sla_minutes' => ['critical' => 5, 'high' => 15, 'medium' => 60, 'low' => 240],
        'thresholds' => [
            'stop_minutes' => 20, 'idle_minutes' => 15, 'rest_minutes' => 15, 'continuous_driving_hours' => 4,
            'fuel_drop_liters' => 30, 'fuel_drop_window_minutes' => 10, 'device_offline_minutes' => 30, 'eta_late_minutes' => 30,
        ],
        // Baseline konsumsi (km/L) per kapasitas tangki (KL). Baseline per rute bisa ditambahkan nanti.
        'fuel_baseline_kml' => ['16' => 2.3, '10' => 2.8, '8' => 3.5, '5' => 4.5, 'default' => 2.5],
        // Standar km/L per jenis kendaraan di Dashboard McEasy (kunci = jenis seperti "QUESTER/CWE280"). Kosong = pakai km/L bawaan.
        'mceasy_fuel_kml_by_type' => [],
        // Penanda di grafik tren, mis. tanggal alert DMS & coaching mulai aktif: [{date: 'YYYY-MM-DD', label: '...'}]
        'markers' => [],
        // Notifikasi alert ke Telegram/WhatsApp (kredensial di .env, lihat config/alert_notify.php). by_branch: {branch_id: {telegram_chat_id, whatsapp_numbers[]}}
        'notify' => ['enabled' => false, 'min_severity' => 'critical', 'escalate_on_sla_breach' => true, 'telegram_chat_id' => '', 'whatsapp_numbers' => [], 'by_branch' => []],
        // Pesan suara cepat (dibacakan di speaker kabin) untuk intercom control tower.
        'voice_presets' => ['Harap kurangi kecepatan.', 'Harap berhenti dan istirahat.', 'Harap perhatikan jalan, jangan gunakan HP.', 'Harap kenakan sabuk pengaman.', 'Harap segera hubungi control tower.'],
        'simulation' => false,
    ];

    /** @return array<string, mixed> */
    public function all(): array
    {
        $stored = DashboardSetting::query()->pluck('value', 'key')->all();
        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $out[$key] = is_array($default) && isset($stored[$key]) && $this->isAssoc($default)
                ? array_replace($default, $stored[$key])
                : ($stored[$key] ?? $default);
        }

        return $out;
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key];
    }

    public function target(string $name): float
    {
        return (float) ($this->all()['targets'][$name] ?? 0);
    }

    public function set(string $key, mixed $value): void
    {
        abort_unless(array_key_exists($key, self::DEFAULTS), 422, 'Pengaturan tidak dikenal.');
        DashboardSetting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /** @param array<mixed> $a */
    private function isAssoc(array $a): bool
    {
        return $a !== [] && array_keys($a) !== range(0, count($a) - 1);
    }

    public function baselineKml(?int $capacityKl): float
    {
        $map = $this->all()['fuel_baseline_kml'];

        return (float) ($map[(string) $capacityKl] ?? $map['default']);
    }
}
