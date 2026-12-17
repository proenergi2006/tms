<?php

namespace App\Modules\Monitoring\Telematics;

/**
 * Katalog kode event KANONIK → tipe event kita (+ level & severity alert).
 * Kode vendor yang berbeda dipetakan lewat tabel telematics_event_maps (per
 * vendor); bila tidak ada entri, dipakai katalog ini (kode kanonik).
 * severity null = hanya masuk penilaian, tanpa alert.
 */
class EventCatalog
{
    /** @var array<string, array{0: string, 1: int|null, 2: string|null, 3: string}> kode => [tipe, level, severity, judul alert] */
    public const DEFAULT = [
        'dms_fatigue_l1' => ['dms_fatigue_l1', 1, 'high', 'Driver mengantuk (DMS, level 1)'],
        'dms_fatigue_l2' => ['dms_fatigue_l2', 2, 'critical', 'Driver mengantuk (DMS, mata tertutup)'],
        'dms_yawn' => ['dms_fatigue_l1', 1, 'low', 'Driver menguap (DMS)'],
        'dms_phone' => ['dms_phone', 2, 'critical', 'Driver memakai HP saat berjalan'],
        'dms_smoking' => ['dms_smoking', 1, 'medium', 'Driver merokok'],
        'dms_seatbelt' => ['dms_seatbelt', 1, 'medium', 'Driver tanpa sabuk pengaman'],
        'dms_distraction' => ['dms_distraction', 1, null, 'Driver terdistraksi'],
        'camera_blocked' => ['camera_blocked', 2, 'critical', 'Kamera kabin ditutup/dimatikan'],
        'adas_forward_collision' => ['adas_forward_collision', 1, 'high', 'Potensi tabrakan depan (ADAS)'],
        'adas_lane_departure' => ['adas_lane_departure', 1, null, 'Keluar jalur (ADAS)'],
        'adas_headway' => ['adas_headway', 1, null, 'Jarak aman terlalu dekat (ADAS)'],
        'harsh_braking' => ['harsh_braking', 1, null, 'Rem mendadak'],
        'harsh_acceleration' => ['harsh_acceleration', 1, null, 'Gas mendadak'],
        'harsh_cornering' => ['harsh_cornering', 1, null, 'Belok tajam'],
        'overspeed' => ['speeding', 2, null, 'Overspeed'],
        'idle_long' => ['idle_over_15_min', 1, null, 'Idle terlalu lama'],
        'fuel_over_standard' => ['fuel_over_standard', 1, null, 'Konsumsi BBM di atas standar'],
        // Dievaluasi terhadap geofence resmi sebelum dinilai (lihat TelematicsIngestService)
        'manhole_open' => ['manhole_open', 2, 'critical', 'Man hole dibuka di luar lokasi resmi'],
        'bottom_loading' => ['bottom_loading', 2, 'critical', 'Bottom loading di luar lokasi resmi'],
        'sos' => ['sos', 2, 'critical', 'Tombol SOS ditekan'],
        // Alert perangkat/keselamatan dari katalog alert McEasy: hanya alert (tanpa skor driver; tipe tak dikenal diabaikan penilaian).
        'gps_removal_high' => ['gps_removal_high', 2, 'critical', 'Kemungkinan tinggi GPS dicabut'],
        'gps_removal_suspect' => ['gps_removal_suspect', 1, 'high', 'Potensi GPS dicabut'],
        'device_low_power' => ['device_low_power', 1, 'high', 'Daya perangkat lemah / indikasi perusakan'],
        'adas_human_detection' => ['adas_human_detection', 1, 'high', 'Pejalan kaki terdeteksi di depan (ADAS)'],
        'engine_overheat' => ['engine_overheat', 1, 'high', 'Temperatur mesin tinggi'],
        'shock' => ['shock', 1, 'medium', 'Guncangan/benturan terdeteksi'],
        'geofence_long_stop' => ['geofence_long_stop', 1, 'medium', 'Berhenti terlalu lama di dalam geofence'],
    ];
}
