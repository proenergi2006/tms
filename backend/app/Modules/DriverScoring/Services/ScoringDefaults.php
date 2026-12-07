<?php

namespace App\Modules\DriverScoring\Services;

/**
 * Pengaturan penilaian awal, mengikuti BRD Penilaian Driver bab 8 (bobot,
 * poin pengurang, grade). SEMUA angka ini USULAN AWAL — nilai final
 * ditetapkan Logistik Manager lewat layar Konfigurasi (versi baru berlaku
 * mulai periode berikutnya, BR-10), bukan diubah di kode.
 *
 * `active_categories` sengaja hanya behavior + sop: Safety (DMS/ADAS) dan
 * Efisiensi (CANbus) butuh perangkat vendor yang belum terpasang. Selama
 * itu bobot dibagi ulang di antara kategori yang aktif (final = rata-rata
 * terbobot kategori aktif), bukan memberi nilai 100 gratis.
 *
 * Tipe event 'pwa' dihasilkan dari data POD PWA; tipe 'vendor' disiapkan
 * agar adapter perangkat nanti cukup memetakan event vendor ke tipe-tipe ini.
 */
class ScoringDefaults
{
    public const CATEGORIES = ['safety', 'behavior', 'sop', 'efficiency'];

    /** Kategori yang dinilai per kilometer (sisanya per trip) — lihat DriverScoringService. */
    public const PER_KM_CATEGORIES = ['safety', 'behavior', 'efficiency'];

    /** @return array<string, mixed> */
    public static function settings(): array
    {
        $t = fn (string $category, float $points, int $level, string $review, bool $zero = false, string $source = 'pwa') => [
            'category' => $category, 'points' => $points, 'level' => $level, 'review' => $review,
            'zero_tolerance' => $zero, 'source' => $source,
        ];

        return [
            'weights' => ['safety' => 40, 'behavior' => 25, 'sop' => 20, 'efficiency' => 15],
            'active_categories' => ['behavior', 'sop'],
            // BRD bab 8 (BR-02) setara skala 1. Pada simulasi data POD, skala 1 membuat hampir semua
            // driver grade A (skor 96–100) walau ada belasan episode ngebut — tak membedakan.
            // 3 = usulan awal yang lebih membedakan; kalibrasi final lewat masa shadow.
            'scale' => 3.0,
            'min_km_floor' => 100,
            'min_km_month' => 300,
            'min_pings_for_behavior' => 5,
            'speeding_min_kmh' => 90,
            'auto_valid_days' => 3,
            'grades' => ['A' => 90, 'B' => 80, 'C' => 70, 'D' => 60],
            'types' => [
                // Dari POD PWA
                'speeding' => $t('behavior', 5, 2, 'manual'),
                'harsh_braking' => $t('behavior', 2, 1, 'manual'),
                'harsh_acceleration' => $t('behavior', 2, 1, 'manual'),
                'insufficient_rest' => $t('behavior', 5, 2, 'auto'),
                'continuous_driving' => $t('behavior', 5, 2, 'auto', false, 'vendor'),
                'long_stop' => $t('efficiency', 0, 1, 'manual'),
                'p2h_berangkat_missing' => $t('sop', 5, 2, 'auto'),
                'p2h_pulang_missing' => $t('sop', 5, 2, 'auto'),
                'pod_incomplete' => $t('sop', 5, 2, 'auto'),
                'late_delivery' => $t('sop', 3, 1, 'manual'),
                'route_deviation' => $t('sop', 3, 1, 'manual'),
                // Disiapkan untuk perangkat vendor (DMS/ADAS/kamera eksternal/CANbus)
                'dms_fatigue_l1' => $t('safety', 5, 1, 'manual', false, 'vendor'),
                'dms_fatigue_l2' => $t('safety', 10, 2, 'manual', false, 'vendor'),
                'dms_phone' => $t('safety', 10, 2, 'manual', false, 'vendor'),
                'dms_distraction' => $t('safety', 3, 1, 'manual', false, 'vendor'),
                'adas_headway' => $t('safety', 3, 1, 'manual', false, 'vendor'),
                'dms_smoking' => $t('safety', 5, 1, 'manual', false, 'vendor'),
                'dms_seatbelt' => $t('safety', 5, 1, 'manual', false, 'vendor'),
                'camera_blocked' => $t('safety', 0, 2, 'manual', true, 'vendor'),
                'adas_forward_collision' => $t('safety', 3, 1, 'manual', false, 'vendor'),
                'adas_lane_departure' => $t('safety', 3, 1, 'manual', false, 'vendor'),
                'harsh_cornering' => $t('behavior', 2, 1, 'manual', false, 'vendor'),
                'manhole_outside_geofence' => $t('sop', 20, 2, 'manual', true, 'vendor'),
                'bottom_loading_unauthorized' => $t('sop', 20, 2, 'manual', true, 'vendor'),
                'route_deviation' => $t('sop', 3, 1, 'manual', false, 'vendor'),
                'fuel_over_standard' => $t('efficiency', 5, 1, 'auto', false, 'vendor'),
                'idle_over_15_min' => $t('efficiency', 2, 1, 'auto', false, 'vendor'),
            ],
        ];
    }
}
