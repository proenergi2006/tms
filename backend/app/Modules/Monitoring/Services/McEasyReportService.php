<?php

namespace App\Modules\Monitoring\Services;

use App\Models\User;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\Fleet\Models\FuelLog;
use App\Modules\MasterData\Models\Driver;
use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Models\TripFact;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Menu Laporan Kendaraan: 31 laporan mengikuti daftar di aplikasi McEasy. Yang datanya ada di API McEasy
 * ('mceasy') atau bisa dihitung dari data TMS ('tms') berstatus ready; sisanya diberi alasan.
 *
 * Hasil setiap laporan seragam: kolom, baris, ringkasan, dan catatan — supaya satu tampilan dan satu
 * unduhan CSV melayani semuanya.
 */
class McEasyReportService
{
    private const TZ = 'Asia/Jakarta';

    private const MAX_ROWS = 2000;

    private const NA_MCEASY = 'Data ini tidak disediakan oleh API McEasy; hanya ada di aplikasi McEasy.';

    /** @var array<string, array<string, mixed>> */
    public const CATALOG = [
        'quick-assignment' => ['group' => 'Pengiriman', 'title' => 'Laporan Quick Assignment', 'desc' => 'Lihat dan unduh laporan Quick Assignment.', 'status' => 'na', 'note' => 'Fitur Quick Assignment McEasy tidak dipakai di TMS; pengiriman dikelola di menu Pengiriman.'],
        'detail-quick-assignment' => ['group' => 'Pengiriman', 'title' => 'Laporan Detail Quick Assignment', 'desc' => 'Lihat dan unduh laporan detail Quick Assignment.', 'status' => 'na', 'note' => 'Fitur Quick Assignment McEasy tidak dipakai di TMS; pengiriman dikelola di menu Pengiriman.'],

        'riwayat-perjalanan' => ['group' => 'Kendaraan', 'title' => 'Riwayat Perjalanan Kendaraan', 'desc' => 'Daftar segmen perjalanan kendaraan: waktu mulai dan selesai, jarak, dan kecepatan. Jalur di peta ada di menu Riwayat Perjalanan.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['range', 'plate']],
        'manajemen-kendaraan' => ['group' => 'Kendaraan', 'title' => 'Manajemen Kendaraan', 'desc' => 'Detail operasional kendaraan: total jarak tempuh, total durasi perjalanan dan berhenti.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['range', 'plate']],
        'ringkasan-perjalanan' => ['group' => 'Kendaraan', 'title' => 'Ringkasan Perjalanan Kendaraan', 'desc' => 'Ringkasan trip: jarak tempuh, kecepatan, dan estimasi penggunaan bahan bakar.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['range', 'plate']],
        'ringkasan-penggunaan' => ['group' => 'Kendaraan', 'title' => 'Ringkasan Penggunaan Kendaraan', 'desc' => 'Akumulasi harian operasional kendaraan: jarak tempuh dan durasi perjalanan.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['range', 'plate']],
        'riwayat-berhenti' => ['group' => 'Kendaraan', 'title' => 'Riwayat Kendaraan Berhenti', 'desc' => 'Total durasi kendaraan berhenti, status ACC on/off, dan lokasi saat berhenti.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['range', 'plate']],
        'gps-offline' => ['group' => 'Kendaraan', 'title' => 'GPS Offline', 'desc' => 'Waktu mulai GPS offline, durasi, dan lokasi terakhir.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['range', 'plate']],
        'riwayat-koneksi-gps' => ['group' => 'Kendaraan', 'title' => 'Riwayat Koneksi GPS', 'desc' => 'Kekuatan sinyal GSM pada GPS di lokasi-lokasi yang dilewati kendaraan.', 'status' => 'na', 'note' => self::NA_MCEASY],
        'riwayat-offline-gps' => ['group' => 'Kendaraan', 'title' => 'Riwayat Offline GPS', 'desc' => 'Durasi offline dan lokasi offline.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['range', 'plate']],
        'ringkasan-jam-kerja' => ['group' => 'Kendaraan', 'title' => 'Ringkasan Total Jam Kerja Kendaraan', 'desc' => 'Durasi kendaraan beroperasi dan waktu terakhir mesin menyala.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['range', 'plate']],
        'detail-jam-kerja' => ['group' => 'Kendaraan', 'title' => 'Detail Jam Kerja', 'desc' => 'Durasi kendaraan beroperasi per hari: waktu mulai dan selesai.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['range', 'plate'], 'note' => 'Lokasi mulai dan selesai belum tersedia dari API.'],
        'status-kendaraan' => ['group' => 'Kendaraan', 'title' => 'Status Kendaraan', 'desc' => 'Status kendaraan, lokasi terakhir, dan level bahan bakar.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['plate']],

        'jendela-waktu' => ['group' => 'Geolokasi', 'title' => 'Jendela Waktu', 'desc' => 'Detail aktivitas kendaraan masuk hingga keluar suatu geolokasi.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['range', 'plate', 'geofence']],
        'riwayat-keluar-masuk' => ['group' => 'Geolokasi', 'title' => 'Riwayat Kendaraan Keluar dan Masuk Geolokasi', 'desc' => 'Riwayat kendaraan yang keluar dan masuk pada geolokasi tertentu.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['range', 'plate', 'geofence']],
        'durasi-antar-geolokasi' => ['group' => 'Geolokasi', 'title' => 'Durasi Perjalanan antar Geolokasi', 'desc' => 'Durasi perjalanan kendaraan antar geolokasi selama periode tertentu.', 'status' => 'soon', 'note' => 'Menunggu uji endpoint ritase McEasy.'],
        'riwayat-geolokasi-rute' => ['group' => 'Geolokasi', 'title' => 'Riwayat Geolokasi Rute', 'desc' => 'Catatan anomali perjalanan pada rute kendaraan yang berulang.', 'status' => 'soon', 'note' => 'Menunggu uji endpoint ritase McEasy.'],
        'durasi-dalam-geolokasi' => ['group' => 'Geolokasi', 'title' => 'Durasi Kendaraan Didalam Geolokasi', 'desc' => 'Durasi kendaraan di dalam sebuah geolokasi, waktu masuk dan waktu keluar.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['range', 'plate', 'geofence']],

        'pelanggaran-kecepatan' => ['group' => 'Peringatan', 'title' => 'Pelanggaran Kecepatan Melebihi Batas Aman', 'desc' => 'Catatan pelanggaran overspeed beserta kecepatan dan lokasi saat terjadi.', 'status' => 'ready', 'source' => 'tms', 'filters' => ['range', 'plate']],
        'riwayat-peringatan' => ['group' => 'Peringatan', 'title' => 'Riwayat Peringatan Kendaraan', 'desc' => 'Detail peringatan beserta kendaraan, pengemudi, waktu, dan lokasi kejadian.', 'status' => 'ready', 'source' => 'tms', 'filters' => ['range', 'plate']],
        'ringkasan-peringatan' => ['group' => 'Peringatan', 'title' => 'Ringkasan Peringatan Kendaraan', 'desc' => 'Akumulasi peringatan dari setiap pengemudi pada periode tertentu.', 'status' => 'ready', 'source' => 'tms', 'filters' => ['range', 'plate']],

        'penjadwalan-servis' => ['group' => 'Servis', 'title' => 'Detail Penjadwalan Servis', 'desc' => 'Jadwal servis kendaraan: status keterlambatan dan kapan servis selanjutnya.', 'status' => 'ready', 'source' => 'tms', 'filters' => ['plate'], 'note' => 'Dari master Armada dan jadwal servis TMS.'],

        'riwayat-bbm' => ['group' => 'Bahan Bakar', 'title' => 'Riwayat Bahan Bakar Kendaraan', 'desc' => 'Riwayat pengisian bahan bakar kendaraan.', 'status' => 'ready', 'source' => 'tms', 'filters' => ['range', 'plate'], 'note' => 'Dari log BBM TMS (bukan sensor tangki).'],
        'ringkasan-bbm' => ['group' => 'Bahan Bakar', 'title' => 'Ringkasan Bahan Bakar Kendaraan', 'desc' => 'Volume bahan bakar standar dan aktual per kendaraan beserta selisihnya.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['range', 'plate'], 'note' => 'Standar dihitung dari jarak GPS ÷ km/L; aktual dari log BBM TMS.'],
        'ringkasan-harian-bbm' => ['group' => 'Bahan Bakar', 'title' => 'Ringkasan Harian Bahan Bakar Kendaraan', 'desc' => 'Akumulasi harian bahan bakar: standar dan pengisian.', 'status' => 'ready', 'source' => 'mceasy', 'filters' => ['range', 'plate'], 'note' => 'Aktual harian hanya terisi pada hari pengisian.'],

        'riwayat-temperatur' => ['group' => 'Temperatur', 'title' => 'Riwayat Temperatur', 'desc' => 'Riwayat sensor suhu saat pintu terbuka/tertutup, ACC on/off, dan refrigerator.', 'status' => 'na', 'note' => self::NA_MCEASY],
        'durasi-pintu' => ['group' => 'Pintu', 'title' => 'Durasi Pintu Terbuka', 'desc' => 'Total durasi sensor pintu terbuka, waktu pintu terbuka dan tertutup, serta lokasi.', 'status' => 'na', 'note' => self::NA_MCEASY],
        'jam-kerja-pto' => ['group' => 'Power Take Off (PTO)', 'title' => 'Ringkasan Jam Kerja dan PTO', 'desc' => 'Durasi kendaraan beroperasi dan durasi PTO aktif per hari.', 'status' => 'na', 'note' => self::NA_MCEASY],
        'durasi-pto' => ['group' => 'Power Take Off (PTO)', 'title' => 'Durasi PTO Aktif', 'desc' => 'Total durasi PTO aktif beserta lokasi mulai hingga selesai.', 'status' => 'na', 'note' => self::NA_MCEASY],

        'manajemen-pengemudi' => ['group' => 'Pengemudi', 'title' => 'Manajemen Pengemudi', 'desc' => 'Operasional setiap pengemudi: jumlah trip, jarak tempuh, dan total durasi.', 'status' => 'ready', 'source' => 'tms', 'filters' => ['range', 'plate'], 'note' => 'Dari trip PWA (OSPOD), bukan dari GPS McEasy.'],
        'ringkasan-operasional-pengemudi' => ['group' => 'Pengemudi', 'title' => 'Ringkasan Operasional Pengemudi', 'desc' => 'Akumulasi harian operasional pengemudi.', 'status' => 'ready', 'source' => 'tms', 'filters' => ['range', 'plate'], 'note' => 'Dari trip PWA (OSPOD), bukan dari GPS McEasy.'],
    ];

    public function __construct(private readonly McEasyDashboardService $dash) {}

    /** @return array<int, array<string, mixed>> */
    public function catalog(): array
    {
        return collect(self::CATALOG)->map(fn ($d, $key) => ['key' => $key, 'filters' => [], 'group_key' => $d['group'], 'group' => ReportText::tr($d['group']), 'title' => ReportText::tr($d['title']), 'desc' => ReportText::tr($d['desc']),
            'note' => isset($d['note']) ? ReportText::tr($d['note']) : null] + $d)->values()->all();
    }

    /** @return array<int, string> plat untuk pilihan filter: armada TMS dan unit McEasy */
    public function plates(User $user, ?int $branchId): array
    {
        $branch = $user->isBranchScoped() ? (int) $user->branch_id : $branchId;
        $fleet = Fleet::query()->whereNotNull('plate_number')->where('status', '!=', 'nonaktif')->when($branch, fn ($q) => $q->where('branch_id', $branch))->pluck('plate_number')->all();

        return collect($fleet)->merge(array_keys($this->dash->unitsFor($user, $branchId)))->unique()->sort()->values()->all();
    }

    /** @return array<int, array{id: int, name: string}> */
    public function geofences(): array
    {
        $c = (array) config('telematics.vendors.mceasy');
        if (empty($c['token']) || empty($c['base_url'])) {
            return [];
        }

        return Cache::remember('mceasy.report.geofences', 600, function () use ($c) {
            try {
                $r = Http::withToken((string) $c['token'])->acceptJson()->timeout(30)->get(rtrim((string) $c['base_url'], '/').'/geofences');
            } catch (Throwable) {
                return [];
            }

            return $r->successful() ? collect((array) $r->json('data'))->filter(fn ($g) => is_array($g) && isset($g['geofenceId']))
                ->map(fn ($g) => ['id' => (int) $g['geofenceId'], 'name' => (string) ($g['fenceName'] ?? $g['geofenceId'])])->sortBy('name')->values()->all() : [];
        });
    }

    /** @return array{columns: array<int, array<string, mixed>>, rows: array<int, array<string, mixed>>, summary: array<int, array<string, string>>, note: ?string, truncated: bool} */
    public function run(string $key, User $user, ?int $branchId, Carbon $from, Carbon $to, ?string $plate, ?int $geofenceId): array
    {
        $def = self::CATALOG[$key] ?? null;
        abort_if($def === null, 404, 'Laporan tidak dikenal.');
        if ($def['status'] !== 'ready') {
            return $this->result([], [], [], $def['note'] ?? 'Laporan ini belum tersedia.');
        }
        if (($def['source'] ?? '') === 'mceasy' && ! $this->dash->configured()) {
            return $this->result([], [], [], 'McEasy belum terhubung (token API belum diisi di server).');
        }

        $result = match ($key) {
            'riwayat-perjalanan' => $this->tripHistory($user, $branchId, $plate, $from, $to),
            'manajemen-kendaraan' => $this->vehicleManagement($user, $branchId, $plate, $from, $to),
            'ringkasan-perjalanan' => $this->tripSummary($user, $branchId, $plate, $from, $to),
            'ringkasan-penggunaan' => $this->dailyUsage($user, $branchId, $plate, $from, $to),
            'riwayat-berhenti' => $this->stops($user, $branchId, $plate, $from, $to),
            'gps-offline', 'riwayat-offline-gps' => $this->offline($user, $branchId, $plate, $from, $to),
            'ringkasan-jam-kerja' => $this->workHoursSummary($user, $branchId, $plate, $from, $to),
            'detail-jam-kerja' => $this->workHoursDetail($user, $branchId, $plate, $from, $to),
            'status-kendaraan' => $this->vehicleStatus($user, $branchId, $plate),
            'jendela-waktu', 'riwayat-keluar-masuk', 'durasi-dalam-geolokasi' => $this->geofenceDuration($user, $branchId, $plate, $from, $to, $geofenceId),
            'pelanggaran-kecepatan' => $this->speeding($user, $plate, $from, $to),
            'riwayat-peringatan' => $this->alertHistory($user, $plate, $from, $to),
            'ringkasan-peringatan' => $this->alertSummary($user, $plate, $from, $to),
            'penjadwalan-servis' => $this->serviceSchedule($user, $branchId, $plate),
            'riwayat-bbm' => $this->fuelHistory($user, $branchId, $plate, $from, $to),
            'ringkasan-bbm' => $this->fuelSummary($user, $branchId, $plate, $from, $to),
            'ringkasan-harian-bbm' => $this->fuelDaily($user, $branchId, $plate, $from, $to),
            'manajemen-pengemudi' => $this->drivers($user, $plate, $from, $to, false),
            'ringkasan-operasional-pengemudi' => $this->drivers($user, $plate, $from, $to, true),
        };
        $result['note'] = $result['note'] ?? (isset($def['note']) ? ReportText::tr($def['note']) : null);

        return $result;
    }

    // ───────────────────────── Kendaraan (API McEasy) ─────────────────────────

    /** @return array<string, array<string, mixed>> */
    private function units(User $user, ?int $branchId, ?string $plate): array
    {
        $units = $this->dash->unitsFor($user, $branchId);

        return $plate ? array_intersect_key($units, [$plate => true]) : $units;
    }

    /** @param array<string, array<string, mixed>> $units @return array<int, array<string, mixed>> */
    private function trips(array $units, Carbon $from, Carbon $to): array
    {
        return $this->dash->tripData(array_values(array_filter(array_column($units, 'vehicle_id'))), $from, $to);
    }

    private function tripHistory(User $user, ?int $branchId, ?string $plate, Carbon $from, Carbon $to): array
    {
        $units = $this->units($user, $branchId, $plate);
        $trips = $this->trips($units, $from, $to);
        $rows = [];
        foreach ($units as $p => $u) {
            foreach ($trips[$u['vehicle_id']]['segments'] ?? [] as $s) {
                $sec = max(0, Carbon::parse($s['start'])->diffInSeconds(Carbon::parse($s['stop']), false));
                $rows[] = ['_t' => $s['start'], 'plate' => $p, 'start' => $this->wib($s['start']), 'stop' => $this->wib($s['stop']), 'duration' => $this->hms($sec), 'km' => round($s['km'], 2),
                    'avg' => $sec > 0 ? round($s['km'] / ($sec / 3600), 1) : 0, 'max' => round($s['max'])];
            }
        }
        usort($rows, fn ($a, $b) => strcmp($b['_t'], $a['_t']));

        return $this->result([$this->col('plate', 'Plat'), $this->col('start', 'Mulai'), $this->col('stop', 'Selesai'), $this->col('duration', 'Durasi', true), $this->col('km', 'Jarak (km)', true), $this->col('avg', 'Kec. rata-rata (km/j)', true), $this->col('max', 'Kec. maks (km/j)', true)],
            $rows, [['label' => 'Segmen perjalanan', 'value' => (string) count($rows)], ['label' => 'Total jarak', 'value' => number_format(array_sum(array_column($rows, 'km')), 2, ',', '.').' km']]);
    }

    private function vehicleManagement(User $user, ?int $branchId, ?string $plate, Carbon $from, Carbon $to): array
    {
        $units = $this->units($user, $branchId, $plate);
        $trips = $this->trips($units, $from, $to);
        $rows = [];
        foreach ($units as $p => $u) {
            if ($t = $trips[$u['vehicle_id']] ?? null) {
                $rows[] = ['plate' => $p, 'km' => $t['distance_km'], 'move' => $this->hms($t['moving_seconds']), 'stop' => $this->hms($t['stop_seconds']),
                    'avg' => $t['moving_seconds'] > 0 ? round($t['distance_km'] / ($t['moving_seconds'] / 3600), 1) : 0, 'max' => round($t['max_speed'])];
            }
        }

        return $this->result([$this->col('plate', 'Plat'), $this->col('km', 'Total jarak (km)', true), $this->col('move', 'Durasi perjalanan', true), $this->col('stop', 'Durasi berhenti', true), $this->col('avg', 'Kec. rata-rata (km/j)', true), $this->col('max', 'Kec. maks (km/j)', true)],
            $rows, [['label' => 'Total jarak', 'value' => number_format(array_sum(array_column($rows, 'km')), 2, ',', '.').' km'], ['label' => 'Unit', 'value' => (string) count($rows)]]);
    }

    private function tripSummary(User $user, ?int $branchId, ?string $plate, Carbon $from, Carbon $to): array
    {
        $units = $this->units($user, $branchId, $plate);
        $trips = $this->trips($units, $from, $to);
        $kml = max(0.1, (float) config('telematics.vendors.mceasy.fuel_kml', 3));
        $rows = [];
        foreach ($units as $p => $u) {
            if ($t = $trips[$u['vehicle_id']] ?? null) {
                $rows[] = ['plate' => $p, 'trips' => $t['trips'], 'km' => $t['distance_km'], 'move' => $this->hms($t['moving_seconds']),
                    'avg' => $t['moving_seconds'] > 0 ? round($t['distance_km'] / ($t['moving_seconds'] / 3600), 1) : 0, 'max' => round($t['max_speed']), 'fuel' => round($t['distance_km'] / $kml, 2)];
            }
        }

        return $this->result([$this->col('plate', 'Plat'), $this->col('trips', 'Trip', true), $this->col('km', 'Jarak (km)', true), $this->col('move', 'Durasi', true), $this->col('avg', 'Kec. rata-rata (km/j)', true), $this->col('max', 'Kec. maks (km/j)', true), $this->col('fuel', 'Estimasi BBM (L)', true)],
            $rows, [['label' => 'Total jarak', 'value' => number_format(array_sum(array_column($rows, 'km')), 2, ',', '.').' km'], ['label' => 'Estimasi BBM', 'value' => number_format(array_sum(array_column($rows, 'fuel')), 2, ',', '.').' L']],
            ReportText::tr('Estimasi BBM = jarak ÷ ').number_format($kml, 1, ',', '.').ReportText::tr(' km/L (bukan sensor).'));
    }

    private function dailyUsage(User $user, ?int $branchId, ?string $plate, Carbon $from, Carbon $to): array
    {
        $units = $this->units($user, $branchId, $plate);
        $trips = $this->trips($units, $from, $to);
        $rows = [];
        foreach ($units as $p => $u) {
            foreach ($trips[$u['vehicle_id']]['daily'] ?? [] as $day => $v) {
                $rows[] = ['_d' => $day, 'date' => Carbon::parse($day)->format('d/m/Y'), 'plate' => $p, 'km' => round($v['km'], 2), 'move' => $this->hms($v['sec'])];
            }
        }
        usort($rows, fn ($a, $b) => [$b['_d'], $a['plate']] <=> [$a['_d'], $b['plate']]);

        return $this->result([$this->col('date', 'Tanggal'), $this->col('plate', 'Plat'), $this->col('km', 'Jarak (km)', true), $this->col('move', 'Durasi perjalanan', true)], $rows,
            [['label' => 'Total jarak', 'value' => number_format(array_sum(array_column($rows, 'km')), 2, ',', '.').' km']]);
    }

    private function workHoursSummary(User $user, ?int $branchId, ?string $plate, Carbon $from, Carbon $to): array
    {
        $units = $this->units($user, $branchId, $plate);
        $trips = $this->trips($units, $from, $to);
        $rows = [];
        foreach ($units as $p => $u) {
            if ($t = $trips[$u['vehicle_id']] ?? null) {
                $last = collect($t['segments'] ?? [])->max('stop');
                $rows[] = ['plate' => $p, 'engine' => $this->hms($t['engine_seconds']), 'move' => $this->hms($t['moving_seconds']), 'idle' => $this->hms(max(0, $t['engine_seconds'] - $t['moving_seconds'])), 'stop' => $this->hms($t['stop_seconds']), 'last' => $last ? $this->wib($last) : '-'];
            }
        }

        return $this->result([$this->col('plate', 'Plat'), $this->col('engine', 'Mesin hidup (beroperasi)', true), $this->col('move', 'Bergerak', true), $this->col('idle', 'Idle', true), $this->col('stop', 'Berhenti', true), $this->col('last', 'Perjalanan terakhir selesai')], $rows,
            [], 'Idle = durasi mesin hidup dikurangi durasi bergerak.');
    }

    private function workHoursDetail(User $user, ?int $branchId, ?string $plate, Carbon $from, Carbon $to): array
    {
        $units = $this->units($user, $branchId, $plate);
        $trips = $this->trips($units, $from, $to);
        $rows = [];
        foreach ($units as $p => $u) {
            $byDay = collect($trips[$u['vehicle_id']]['segments'] ?? [])->groupBy(fn ($s) => Carbon::parse($s['start'])->setTimezone(self::TZ)->toDateString());
            foreach ($byDay as $day => $segs) {
                $sec = $segs->sum(fn ($s) => max(0, Carbon::parse($s['start'])->diffInSeconds(Carbon::parse($s['stop']), false)));
                $rows[] = ['_d' => $day, 'date' => Carbon::parse($day)->format('d/m/Y'), 'plate' => $p, 'start' => $this->wib($segs->min('start'), 'H:i'), 'stop' => $this->wib($segs->max('stop'), 'H:i'),
                    'duration' => $this->hms($sec), 'km' => round($segs->sum('km'), 2)];
            }
        }
        usort($rows, fn ($a, $b) => [$b['_d'], $a['plate']] <=> [$a['_d'], $b['plate']]);

        return $this->result([$this->col('date', 'Tanggal'), $this->col('plate', 'Plat'), $this->col('start', 'Mulai'), $this->col('stop', 'Selesai'), $this->col('duration', 'Durasi bergerak', true), $this->col('km', 'Jarak (km)', true)], $rows);
    }

    private function vehicleStatus(User $user, ?int $branchId, ?string $plate): array
    {
        $labels = ['berjalan' => 'Berjalan', 'diam' => 'Diam (mesin hidup)', 'parkir' => 'Parkir', 'offline' => 'Offline'];
        $rows = [];
        foreach ($this->units($user, $branchId, $plate) as $p => $u) {
            $rows[] = ['plate' => $p, 'state' => $labels[$u['state']] ?? $u['state'], 'speed' => round($u['speed']), 'engine' => $u['engine_on'] ? 'Hidup' : 'Mati', 'seen' => $u['last_seen_at'] ? $this->wib($u['last_seen_at']) : '-',
                'fuel' => $u['fuel_liters'] === null ? '-' : $u['fuel_liters'].' L ('.$u['fuel_pct'].'%)', 'where' => $u['lat'] !== null ? round($u['lat'], 5).', '.round($u['lng'], 5) : '-'];
        }

        return $this->result([$this->col('plate', 'Plat'), $this->col('state', 'Status'), $this->col('speed', 'Kecepatan (km/j)', true), $this->col('engine', 'Mesin'), $this->col('seen', 'Terakhir terlihat'), $this->col('fuel', 'Level BBM (sensor)', true), $this->col('where', 'Lokasi terakhir (koordinat)')], $rows);
    }

    private function stops(User $user, ?int $branchId, ?string $plate, Carbon $from, Carbon $to): array
    {
        $units = $this->units($user, $branchId, $plate);
        $start = $from->copy()->utc()->format('Y-m-d\TH:i:s.000\Z');
        $end = $to->copy()->utc()->format('Y-m-d\TH:i:s.000\Z');
        [$bodies, $errors] = $this->perVehicle('/stops', $units, fn ($u) => ['vehicleId' => $u['vehicle_id'], 'startDate' => $start, 'endDate' => $end]);

        $rows = [];
        $on = 0;
        $off = 0;
        foreach ($bodies as $p => $body) {
            $block = (array) ($body['data'] ?? []);
            foreach ((array) ($block['data'] ?? []) as $s) {
                $acc = $s['acc'] ?? null;
                $rows[] = ['_t' => (string) ($s['startTime'] ?? ''), 'plate' => $p, 'start' => $this->wib($s['startTime'] ?? null), 'stop' => $this->wib($s['stopTime'] ?? null), 'duration' => (string) ($s['timeStopFormatted'] ?? $this->hms((int) ($s['totalSeconds'] ?? 0))),
                    'acc' => $acc === null ? '-' : (in_array($acc, [true, 1, '1', 'ON', 'on', 'true'], true) ? 'ON' : 'OFF'), 'driver' => $s['driver'] ?: '-',
                    'where' => isset($s['latitude'], $s['longitude']) ? round((float) $s['latitude'], 5).', '.round((float) $s['longitude'], 5) : '-'];
            }
            $on += $this->secondsOf($block['summary']['totalStopTimeAccOn'] ?? 0);
            $off += $this->secondsOf($block['summary']['totalStopTimeAccOff'] ?? 0);
        }
        usort($rows, fn ($a, $b) => strcmp($b['_t'], $a['_t']));

        return $this->result([$this->col('plate', 'Plat'), $this->col('start', 'Mulai berhenti'), $this->col('stop', 'Selesai berhenti'), $this->col('duration', 'Durasi', true), $this->col('acc', 'ACC'), $this->col('driver', 'Pengemudi'), $this->col('where', 'Lokasi (koordinat)')], $rows,
            [['label' => 'Berhenti saat ACC ON', 'value' => $this->hms($on)], ['label' => 'Berhenti saat ACC OFF', 'value' => $this->hms($off)]], $this->errorNote($errors));
    }

    private function offline(User $user, ?int $branchId, ?string $plate, Carbon $from, Carbon $to): array
    {
        $units = $this->units($user, $branchId, $plate);
        [$bodies, $errors] = $this->perVehicle('/reports/offline-history', $units, fn ($u) => ['id' => $u['vehicle_id'], 'startDate' => $from->format('Y-m-d'), 'endDate' => $to->format('Y-m-d')]);
        $rows = [];
        foreach ($bodies as $p => $body) {
            foreach ($this->listOf($body) as $item) {
                $rows[] = ['plate' => $p] + $item;
            }
        }

        return $this->dynamic($rows, $errors);
    }

    private function geofenceDuration(User $user, ?int $branchId, ?string $plate, Carbon $from, Carbon $to, ?int $geofenceId): array
    {
        $units = $this->units($user, $branchId, $plate);
        $ids = array_values(array_filter(array_column($units, 'vehicle_id')));
        if ($ids === []) {
            return $this->result([], [], []);
        }
        $c = (array) config('telematics.vendors.mceasy');
        $qs = 'start_date='.$from->format('Y-m-d').'&end_date='.$to->format('Y-m-d').'&'.implode('&', array_map(fn ($i) => "vehicleIds={$i}", $ids)).($geofenceId ? "&geofenceIds={$geofenceId}" : '');
        $errors = [];
        $items = [];
        try {
            $r = Http::withToken((string) $c['token'])->acceptJson()->timeout(60)->get(rtrim((string) $c['base_url'], '/').'/reports/vehicle-duration-in-geolocation?'.$qs);
            if ($r->successful()) {
                $items = array_values(array_filter((array) $r->json('data'), 'is_array'));
            } else {
                $errors[] = 'HTTP '.$r->status().' '.$r->json('message');
            }
        } catch (Throwable $e) {
            Log::warning('McEasy laporan: gagal mengambil durasi geolokasi.', ['exception' => $e->getMessage()]);
            $errors[] = ReportText::tr('tidak ada jawaban dari McEasy');
        }
        usort($items, fn ($a, $b) => strcmp((string) ($b['geolocationIn'] ?? ''), (string) ($a['geolocationIn'] ?? '')));
        $rows = array_map(fn ($i) => ['plate' => preg_replace('/\s*-\s*CAM$/i', '', (string) ($i['licensePlate'] ?? '')), 'driver' => ($i['driverName'] ?? '') ?: '-', 'fence' => $i['fenceName'] ?? '-',
            'in' => $i['geolocationIn'] ?? '-', 'out' => $i['geolocationOut'] ?? '-', 'duration' => $i['totalDurationFormatted'] ?? '-'], $items);

        return $this->result([$this->col('plate', 'Plat'), $this->col('driver', 'Pengemudi'), $this->col('fence', 'Geolokasi'), $this->col('in', 'Masuk'), $this->col('out', 'Keluar'), $this->col('duration', 'Durasi', true)], $rows, [], $this->errorNote($errors));
    }

    // ───────────────────────── Peringatan (alert TMS) ─────────────────────────

    private function alerts(User $user, ?string $plate, Carbon $from, Carbon $to)
    {
        return Alert::query()->whereBetween('occurred_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->when($user->isBranchScoped(), fn ($q) => $q->where(fn ($w) => $w->where('branch_id', $user->branch_id)->orWhereNull('branch_id')))
            ->when($plate, fn ($q) => $q->where('plate', $plate))->orderByDesc('occurred_at');
    }

    private function place(Alert $a): string
    {
        return $a->detail['alamat'] ?? ($a->latitude !== null ? round((float) $a->latitude, 5).', '.round((float) $a->longitude, 5) : '-');
    }

    private function speeding(User $user, ?string $plate, Carbon $from, Carbon $to): array
    {
        $rows = $this->alerts($user, $plate, $from, $to)->whereIn('type', ['overspeed', 'speeding'])->limit(self::MAX_ROWS)->get()->map(fn (Alert $a) => [
            'time' => $this->wib($a->occurred_at), 'plate' => $a->plate ?? '-', 'driver' => $a->driver_name ?: ($a->detail['mceasy_driver_name'] ?? '-') ?: '-',
            'speed' => $a->detail['aktual'] ?? '-', 'limit' => $a->detail['batas'] ?? '-', 'where' => $this->place($a), 'status' => $a->status,
        ])->all();

        return $this->result([$this->col('time', 'Waktu'), $this->col('plate', 'Plat'), $this->col('driver', 'Pengemudi'), $this->col('speed', 'Kecepatan (km/j)', true), $this->col('limit', 'Batas (km/j)', true), $this->col('where', 'Lokasi'), $this->col('status', 'Status')], $rows, [['label' => 'Pelanggaran', 'value' => (string) count($rows)]]);
    }

    private function alertHistory(User $user, ?string $plate, Carbon $from, Carbon $to): array
    {
        $rows = $this->alerts($user, $plate, $from, $to)->limit(self::MAX_ROWS + 1)->get()->map(fn (Alert $a) => [
            'time' => $this->wib($a->occurred_at), 'plate' => $a->plate ?? '-', 'title' => $a->title, 'severity' => $a->severity, 'driver' => $a->driver_name ?: ($a->detail['mceasy_driver_name'] ?? '-') ?: '-',
            'status' => $a->status, 'where' => $this->place($a),
        ])->all();

        return $this->result([$this->col('time', 'Waktu'), $this->col('plate', 'Plat'), $this->col('title', 'Peringatan'), $this->col('severity', 'Tingkat'), $this->col('driver', 'Pengemudi'), $this->col('status', 'Status'), $this->col('where', 'Lokasi')], $rows, [['label' => 'Peringatan', 'value' => (string) count($rows)]]);
    }

    private function alertSummary(User $user, ?string $plate, Carbon $from, Carbon $to): array
    {
        $rows = $this->alerts($user, $plate, $from, $to)->get()->groupBy(fn (Alert $a) => ($a->driver_name ?: ($a->detail['mceasy_driver_name'] ?? '')) ?: 'Tidak diketahui')
            ->flatMap(fn ($byDriver, $driver) => $byDriver->groupBy('type')->map(fn ($g) => ['driver' => $driver, 'type' => $g->first()->title, 'count' => $g->count()])->values())
            ->sortBy([['driver', 'asc'], ['count', 'desc']])->values()->all();

        return $this->result([$this->col('driver', 'Pengemudi'), $this->col('type', 'Jenis peringatan'), $this->col('count', 'Jumlah', true)], $rows, [['label' => 'Total peringatan', 'value' => (string) array_sum(array_column($rows, 'count'))]],
            'Pengemudi mengikuti atribusi alert; unit tanpa pengemudi pasti dibebankan ke pengemudi bawaan unit.');
    }

    // ───────────────────────── Servis, BBM, Pengemudi (data TMS) ─────────────────────────

    private function serviceSchedule(User $user, ?int $branchId, ?string $plate): array
    {
        $branch = $user->isBranchScoped() ? (int) $user->branch_id : $branchId;
        $rows = Fleet::query()->where('status', '!=', 'nonaktif')->when($branch, fn ($q) => $q->where('branch_id', $branch))->when($plate, fn ($q) => $q->where('plate_number', $plate))->orderBy('plate_number')->get()->map(function (Fleet $f) {
            $due = $f->serviceDueReasons();
            $configured = $f->service_interval_km !== null || $f->service_interval_engine_hours !== null || $f->service_interval_months !== null;
            $next = $f->service_interval_months !== null ? ($f->last_service_at ?? $f->created_at)->copy()->addMonths($f->service_interval_months) : null;
            $odo = $f->currentOdometer();

            return ['plate' => $f->plate_number, 'last' => $f->last_service_at ? Carbon::parse($f->last_service_at)->format('d/m/Y') : '-',
                'interval' => implode(' / ', array_filter([$f->service_interval_months ? $f->service_interval_months.ReportText::tr(' bln') : null, $f->service_interval_km ? number_format($f->service_interval_km, 0, ',', '.').' km' : null, $f->service_interval_engine_hours ? $f->service_interval_engine_hours.ReportText::tr(' jam') : null])) ?: '-',
                'next' => $next ? $next->format('d/m/Y') : '-', 'odo' => $odo !== null ? number_format($odo, 0, ',', '.') : '-',
                'since' => $odo !== null && $f->last_service_odometer !== null ? number_format($odo - $f->last_service_odometer, 0, ',', '.') : '-',
                'status' => ! $configured ? 'Jadwal belum diatur' : ($due !== [] ? ReportText::tr('Perlu servis').' ('.implode(', ', array_map(fn ($r) => ReportText::tr(['km' => 'km', 'engine_hours' => 'jam mesin', 'time' => 'waktu'][$r] ?? $r), $due)).')' : 'Aman')];
        })->all();

        return $this->result([$this->col('plate', 'Plat'), $this->col('last', 'Servis terakhir'), $this->col('interval', 'Interval servis'), $this->col('next', 'Jatuh tempo (waktu)'), $this->col('odo', 'Odometer terakhir (log BBM)', true), $this->col('since', 'Km sejak servis', true), $this->col('status', 'Status')], $rows,
            [['label' => 'Perlu servis', 'value' => (string) count(array_filter($rows, fn ($r) => str_starts_with($r['status'], ReportText::tr('Perlu servis'))))]]);
    }

    private function fuelHistory(User $user, ?int $branchId, ?string $plate, Carbon $from, Carbon $to): array
    {
        $branch = $user->isBranchScoped() ? (int) $user->branch_id : $branchId;
        $rows = FuelLog::query()->with('fleet:id,plate_number')->whereDate('log_date', '>=', $from->toDateString())->whereDate('log_date', '<=', $to->toDateString())
            ->whereHas('fleet', fn ($q) => $q->when($branch, fn ($w) => $w->where('branch_id', $branch))->when($plate, fn ($w) => $w->where('plate_number', $plate)))
            ->orderByDesc('log_date')->orderByDesc('id')->limit(self::MAX_ROWS)->get()->map(fn (FuelLog $l) => [
                'date' => $l->log_date->format('d/m/Y'), 'plate' => $l->fleet?->plate_number ?? '-', 'liters' => (float) $l->liters, 'cost' => (float) $l->cost,
                'odo' => $l->odometer !== null ? number_format($l->odometer, 0, ',', '.') : '-', 'hours' => $l->engine_hours ?? '-'])->all();

        return $this->result([$this->col('date', 'Tanggal'), $this->col('plate', 'Plat'), $this->col('liters', 'Liter', true), $this->col('cost', 'Biaya (Rp)', true), $this->col('odo', 'Odometer', true), $this->col('hours', 'Jam mesin', true)], $rows,
            [['label' => 'Total pengisian', 'value' => number_format(array_sum(array_column($rows, 'liters')), 2, ',', '.').' L'], ['label' => 'Total biaya', 'value' => 'Rp '.number_format(array_sum(array_column($rows, 'cost')), 0, ',', '.')]]);
    }

    private function fuelSummary(User $user, ?int $branchId, ?string $plate, Carbon $from, Carbon $to): array
    {
        $d = $this->dash->fuel($user, $branchId, $from, $to, null, $plate);
        $price = (float) ($d['standard']['price'] ?? 0);
        $rows = array_map(fn ($r) => ['plate' => $r['plate'], 'km' => $r['distance_km'], 'standard' => $r['standard'], 'actual' => $r['actual'] ?? '-', 'diff' => $r['diff'] ?? '-',
            'cost' => (int) round($r['standard'] * $price), 'status' => $r['diff'] === null ? '-' : ($r['diff'] < 0 ? 'Boros' : 'Hemat')], (array) ($d['rows'] ?? []));
        $s = (array) ($d['summary'] ?? []);

        return $this->result([$this->col('plate', 'Plat'), $this->col('km', 'Jarak (km)', true), $this->col('standard', 'BBM standar (L)', true), $this->col('actual', 'BBM aktual - log (L)', true), $this->col('diff', 'Selisih (L)', true), $this->col('cost', 'Biaya standar (Rp)', true), $this->col('status', 'Keterangan')], $rows,
            [['label' => 'BBM standar', 'value' => number_format((float) ($s['standard_liters'] ?? 0), 2, ',', '.').' L'], ['label' => 'BBM aktual (log)', 'value' => isset($s['actual_liters']) ? number_format((float) $s['actual_liters'], 2, ',', '.').' L' : '-']]);
    }

    private function fuelDaily(User $user, ?int $branchId, ?string $plate, Carbon $from, Carbon $to): array
    {
        $d = $this->dash->fuel($user, $branchId, $from, $to, null, $plate);
        $rows = array_map(fn ($r) => ['date' => Carbon::parse($r['date'])->format('d/m/Y'), 'standard' => $r['standard'], 'actual' => $r['actual'] ?? '-'], array_reverse((array) ($d['daily'] ?? [])));

        return $this->result([$this->col('date', 'Tanggal'), $this->col('standard', 'BBM standar (L)', true), $this->col('actual', 'Pengisian - log (L)', true)], $rows);
    }

    private function drivers(User $user, ?string $plate, Carbon $from, Carbon $to, bool $daily): array
    {
        $facts = TripFact::query()->whereNotNull('syop_driver_id')->whereBetween('started_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->when($user->isBranchScoped(), fn ($q) => $q->where('branch_id', $user->branch_id))->when($plate, fn ($q) => $q->where('plate', $plate))->limit(20000)->get();
        $names = Driver::query()->whereIn('syop_driver_id', $facts->pluck('syop_driver_id')->unique())->pluck('name', 'syop_driver_id');
        $seconds = fn (TripFact $t) => max(0, $t->started_at->diffInSeconds($t->sampai_pool_at ?? $t->selesai_at ?? $t->delivered_at ?? $t->started_at, false));

        $groups = $facts->groupBy(fn (TripFact $t) => $daily ? $t->started_at->copy()->setTimezone(self::TZ)->toDateString().'|'.$t->syop_driver_id : (string) $t->syop_driver_id);
        $rows = $groups->map(function ($g, $key) use ($names, $seconds, $daily) {
            $id = (int) Str::afterLast((string) $key, '|');
            $km = (float) $g->sum('km');

            return ($daily ? ['_d' => Str::before((string) $key, '|'), 'date' => Carbon::parse(Str::before((string) $key, '|'))->format('d/m/Y')] : []) + [
                'driver' => $names[$id] ?? (string) $id, 'trips' => $g->count(), 'km' => round($km, 1), 'avg' => round($km / max(1, $g->count()), 1), 'duration' => $this->hms((int) $g->sum($seconds))];
        })->values()->all();
        usort($rows, fn ($a, $b) => $daily ? [$b['_d'], $a['driver']] <=> [$a['_d'], $b['driver']] : $b['km'] <=> $a['km']);

        return $this->result(array_merge($daily ? [$this->col('date', 'Tanggal')] : [], [$this->col('driver', 'Pengemudi'), $this->col('trips', 'Trip', true), $this->col('km', 'Jarak (km)', true), $this->col('avg', 'Rata-rata km/trip', true), $this->col('duration', 'Total durasi trip', true)]), $rows,
            [['label' => 'Trip', 'value' => (string) array_sum(array_column($rows, 'trips'))], ['label' => 'Total jarak', 'value' => number_format(array_sum(array_column($rows, 'km')), 1, ',', '.').' km']]);
    }

    // ───────────────────────── Pembantu ─────────────────────────

    /** @return array<string, mixed> */
    private function col(string $key, string $label, bool $end = false): array
    {
        return ['key' => $key, 'label' => $label, 'align' => $end ? 'end' : 'start'];
    }

    /**
     * @param  array<int, array<string, mixed>>  $columns
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, array<string, string>>  $summary
     * @return array{columns: array<int, array<string, mixed>>, rows: array<int, array<string, mixed>>, summary: array<int, array<string, string>>, note: ?string, truncated: bool}
     */
    private function result(array $columns, array $rows, array $summary = [], ?string $note = null): array
    {
        $truncated = count($rows) > self::MAX_ROWS;
        $rows = array_map(fn ($r) => array_map(fn ($v) => is_string($v) ? ReportText::tr($v) : $v, array_filter($r, fn ($k) => ! str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY)), array_slice($rows, 0, self::MAX_ROWS));
        $columns = array_map(fn ($c) => ['label' => ReportText::tr($c['label'])] + $c, $columns);
        $summary = array_map(fn ($s) => ['label' => ReportText::tr($s['label'])] + $s, $summary);

        return ['columns' => $columns, 'rows' => array_values($rows), 'summary' => $summary, 'note' => $note === null ? null : ReportText::tr($note), 'truncated' => $truncated];
    }

    /** Kolom dibentuk dari isi respons (untuk endpoint yang skemanya belum dipastikan). */
    private function dynamic(array $rows, array $errors): array
    {
        $keys = collect($rows)->flatMap(fn ($r) => array_keys($r))->unique()->take(14)->values();
        $columns = $keys->map(fn ($k) => $this->col((string) $k, $k === 'plate' ? 'Plat' : Str::headline((string) $k)))->all();
        $rows = array_map(function ($r) use ($keys) {
            $out = [];
            foreach ($keys as $k) {
                $v = $r[$k] ?? null;
                $out[$k] = match (true) {
                    $v === null || $v === '' => '-',
                    is_bool($v) => $v ? 'Ya' : 'Tidak',
                    is_array($v) => json_encode($v, JSON_UNESCAPED_UNICODE),
                    is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $v) === 1 => $this->wib($v),
                    default => (string) $v,
                };
            }

            return $out;
        }, $rows);

        return $this->result($columns, $rows, [], $this->errorNote($errors));
    }

    /** @return array<int, array<string, mixed>> */
    private function listOf(array $body): array
    {
        $d = $body['data'] ?? [];
        if (is_array($d) && isset($d['data']) && is_array($d['data'])) {
            $d = $d['data'];
        }
        if (! is_array($d)) {
            return [];
        }

        return array_values(array_filter(array_is_list($d) ? $d : [$d], 'is_array'));
    }

    /**
     * Panggil satu endpoint McEasy untuk tiap unit secara paralel.
     *
     * @param  array<string, array<string, mixed>>  $units
     * @return array{0: array<string, array<string, mixed>>, 1: array<int, string>} [respons per plat, pesan error]
     */
    private function perVehicle(string $path, array $units, callable $query): array
    {
        $c = (array) config('telematics.vendors.mceasy');
        $base = rtrim((string) ($c['base_url'] ?? ''), '/');
        $out = [];
        $errors = [];
        foreach (array_chunk($units, 10, true) as $chunk) {
            try {
                $responses = Http::pool(fn (Pool $pool) => array_map(fn ($p) => $pool->as((string) $p)->withToken((string) ($c['token'] ?? ''))->acceptJson()->timeout(40)->get($base.$path, $query($chunk[$p])), array_keys($chunk)));
            } catch (Throwable $e) {
                Log::warning('McEasy laporan: gagal memanggil '.$path, ['exception' => $e->getMessage()]);
                $errors[] = ReportText::tr('tidak ada jawaban dari McEasy');

                continue;
            }
            foreach (array_keys($chunk) as $p) {
                $r = $responses[(string) $p] ?? null;
                if ($r instanceof Response && $r->successful()) {
                    $out[$p] = (array) $r->json();
                } elseif ($r instanceof Response) {
                    $errors[] = "{$p}: HTTP {$r->status()} ".$r->json('message');
                }
            }
        }

        return [$out, array_values(array_unique($errors))];
    }

    private function errorNote(array $errors): ?string
    {
        return $errors === [] ? null : ReportText::tr('McEasy menolak sebagian permintaan: ').implode('; ', array_slice($errors, 0, 3));
    }

    private function wib(mixed $v, string $format = 'd/m/Y H:i'): string
    {
        return $v ? Carbon::parse($v)->setTimezone(self::TZ)->format($format) : '-';
    }

    private function hms(int|float $seconds): string
    {
        $s = (int) max(0, $seconds);

        return sprintf(ReportText::english() ? '%d h %02d m' : '%d j %02d m', intdiv($s, 3600), intdiv($s % 3600, 60));
    }

    /** Detik dari angka atau "HH:MM:SS". */
    private function secondsOf(mixed $v): int
    {
        if (is_numeric($v)) {
            return (int) $v;
        }

        return preg_match('/^(\d+):(\d{2}):(\d{2})$/', trim((string) $v), $m) ? ((int) $m[1] * 3600) + ((int) $m[2] * 60) + (int) $m[3] : 0;
    }
}
