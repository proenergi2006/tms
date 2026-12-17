<?php

namespace App\Modules\Monitoring\Services;

/**
 * Terjemahan teks Laporan Kendaraan. Teks sumber berbahasa Indonesia; bahasa Inggris dipakai bila
 * permintaan membawa header X-App-Locale: en (dikirim frontend sesuai pilihan bahasa pengguna). Header khusus dipakai
 * karena Accept-Language bawaan (mis. dari klien HTTP/tes) hampir selalu berisi en-US.
 */
class ReportText
{
    public static function english(): bool
    {
        return str_starts_with(strtolower((string) request()->header('X-App-Locale', '')), 'en');
    }

    public static function tr(string $text): string
    {
        return self::english() ? (self::EN[$text] ?? $text) : $text;
    }

    /** @var array<string, string> */
    private const EN = [
        // Kelompok
        'Pengiriman' => 'Delivery', 'Kendaraan' => 'Vehicle', 'Geolokasi' => 'Geolocation', 'Peringatan' => 'Alerts', 'Servis' => 'Service',
        'Bahan Bakar' => 'Fuel', 'Temperatur' => 'Temperature', 'Pintu' => 'Door', 'Power Take Off (PTO)' => 'Power Take Off (PTO)', 'Pengemudi' => 'Driver',
        // Judul
        'Laporan Quick Assignment' => 'Quick Assignment Report', 'Laporan Detail Quick Assignment' => 'Quick Assignment Detail Report',
        'Riwayat Perjalanan Kendaraan' => 'Vehicle Trip History', 'Manajemen Kendaraan' => 'Vehicle Management', 'Ringkasan Perjalanan Kendaraan' => 'Vehicle Trip Summary',
        'Ringkasan Penggunaan Kendaraan' => 'Vehicle Usage Summary', 'Riwayat Kendaraan Berhenti' => 'Vehicle Stop History', 'GPS Offline' => 'GPS Offline',
        'Riwayat Koneksi GPS' => 'GPS Connection History', 'Riwayat Offline GPS' => 'GPS Offline History', 'Ringkasan Total Jam Kerja Kendaraan' => 'Vehicle Total Working Hours Summary',
        'Detail Jam Kerja' => 'Working Hours Detail', 'Status Kendaraan' => 'Vehicle Status', 'Jendela Waktu' => 'Time Window',
        'Riwayat Kendaraan Keluar dan Masuk Geolokasi' => 'Vehicle Geolocation Entry and Exit History', 'Durasi Perjalanan antar Geolokasi' => 'Travel Duration between Geolocations',
        'Riwayat Geolokasi Rute' => 'Route Geolocation History', 'Durasi Kendaraan Didalam Geolokasi' => 'Vehicle Duration inside Geolocation',
        'Pelanggaran Kecepatan Melebihi Batas Aman' => 'Speed Limit Violations', 'Riwayat Peringatan Kendaraan' => 'Vehicle Alert History', 'Ringkasan Peringatan Kendaraan' => 'Vehicle Alert Summary',
        'Detail Penjadwalan Servis' => 'Service Schedule Detail', 'Riwayat Bahan Bakar Kendaraan' => 'Vehicle Fuel History', 'Ringkasan Bahan Bakar Kendaraan' => 'Vehicle Fuel Summary',
        'Ringkasan Harian Bahan Bakar Kendaraan' => 'Vehicle Daily Fuel Summary', 'Riwayat Temperatur' => 'Temperature History', 'Durasi Pintu Terbuka' => 'Door Open Duration',
        'Ringkasan Jam Kerja dan PTO' => 'Working Hours and PTO Summary', 'Durasi PTO Aktif' => 'PTO Active Duration', 'Manajemen Pengemudi' => 'Driver Management',
        'Ringkasan Operasional Pengemudi' => 'Driver Operations Summary',
        // Deskripsi
        'Lihat dan unduh laporan Quick Assignment.' => 'View and download the Quick Assignment report.',
        'Lihat dan unduh laporan detail Quick Assignment.' => 'View and download the Quick Assignment detail report.',
        'Daftar segmen perjalanan kendaraan: waktu mulai dan selesai, jarak, dan kecepatan. Jalur di peta ada di menu Riwayat Perjalanan.' => 'Vehicle trip segments: start and end time, distance and speed. The route on the map is in the Trip History menu.',
        'Detail operasional kendaraan: total jarak tempuh, total durasi perjalanan dan berhenti.' => 'Vehicle operations detail: total distance, total travel and stop duration.',
        'Ringkasan trip: jarak tempuh, kecepatan, dan estimasi penggunaan bahan bakar.' => 'Trip summary: distance, speed and estimated fuel usage.',
        'Akumulasi harian operasional kendaraan: jarak tempuh dan durasi perjalanan.' => 'Daily vehicle operations: distance and travel duration.',
        'Total durasi kendaraan berhenti, status ACC on/off, dan lokasi saat berhenti.' => 'Total vehicle stop duration, ACC on/off status and stop location.',
        'Waktu mulai GPS offline, durasi, dan lokasi terakhir.' => 'GPS offline start time, duration and last location.',
        'Kekuatan sinyal GSM pada GPS di lokasi-lokasi yang dilewati kendaraan.' => 'GSM signal strength of the GPS at the locations the vehicle passed.',
        'Durasi offline dan lokasi offline.' => 'Offline duration and offline location.',
        'Durasi kendaraan beroperasi dan waktu terakhir mesin menyala.' => 'Vehicle operating duration and the last time the engine was on.',
        'Durasi kendaraan beroperasi per hari: waktu mulai dan selesai.' => 'Vehicle operating duration per day: start and end time.',
        'Status kendaraan, lokasi terakhir, dan level bahan bakar.' => 'Vehicle status, last location and fuel level.',
        'Detail aktivitas kendaraan masuk hingga keluar suatu geolokasi.' => 'Vehicle activity details from entering to leaving a geolocation.',
        'Riwayat kendaraan yang keluar dan masuk pada geolokasi tertentu.' => 'History of vehicles entering and leaving a specific geolocation.',
        'Durasi perjalanan kendaraan antar geolokasi selama periode tertentu.' => 'Vehicle travel duration between geolocations during a period.',
        'Catatan anomali perjalanan pada rute kendaraan yang berulang.' => 'Trip anomaly records on a vehicle\'s recurring route.',
        'Durasi kendaraan di dalam sebuah geolokasi, waktu masuk dan waktu keluar.' => 'Vehicle duration inside a geolocation, with entry and exit time.',
        'Catatan pelanggaran overspeed beserta kecepatan dan lokasi saat terjadi.' => 'Overspeed violation records with the speed and location at the time.',
        'Detail peringatan beserta kendaraan, pengemudi, waktu, dan lokasi kejadian.' => 'Alert details with vehicle, driver, time and location.',
        'Akumulasi peringatan dari setiap pengemudi pada periode tertentu.' => 'Accumulated alerts per driver during a period.',
        'Jadwal servis kendaraan: status keterlambatan dan kapan servis selanjutnya.' => 'Vehicle service schedule: overdue status and the next service date.',
        'Riwayat pengisian bahan bakar kendaraan.' => 'Vehicle refueling history.',
        'Volume bahan bakar standar dan aktual per kendaraan beserta selisihnya.' => 'Standard and actual fuel volume per vehicle and the difference.',
        'Akumulasi harian bahan bakar: standar dan pengisian.' => 'Daily fuel: standard and refueling.',
        'Riwayat sensor suhu saat pintu terbuka/tertutup, ACC on/off, dan refrigerator.' => 'Temperature sensor history for door open/closed, ACC on/off and refrigerator.',
        'Total durasi sensor pintu terbuka, waktu pintu terbuka dan tertutup, serta lokasi.' => 'Total door-open sensor duration, door open and close times, and location.',
        'Durasi kendaraan beroperasi dan durasi PTO aktif per hari.' => 'Vehicle operating duration and PTO active duration per day.',
        'Total durasi PTO aktif beserta lokasi mulai hingga selesai.' => 'Total PTO active duration with start to end location.',
        'Operasional setiap pengemudi: jumlah trip, jarak tempuh, dan total durasi.' => 'Operations of each driver: trip count, distance and total duration.',
        'Akumulasi harian operasional pengemudi.' => 'Daily driver operations.',
        // Catatan
        'Fitur Quick Assignment McEasy tidak dipakai di TMS; pengiriman dikelola di menu Pengiriman.' => 'The McEasy Quick Assignment feature is not used in TMS; deliveries are managed in the Shipments menu.',
        'Data ini tidak disediakan oleh API McEasy; hanya ada di aplikasi McEasy.' => 'This data is not provided by the McEasy API; it is only available in the McEasy application.',
        'Menunggu uji endpoint ritase McEasy.' => 'Waiting for the McEasy ritage endpoint to be tested.',
        'Lokasi mulai dan selesai belum tersedia dari API.' => 'Start and end locations are not available from the API yet.',
        'Dari master Armada dan jadwal servis TMS.' => 'From the TMS Fleet master and service schedule.',
        'Dari log BBM TMS (bukan sensor tangki).' => 'From the TMS fuel log (not a tank sensor).',
        'Standar dihitung dari jarak GPS ÷ km/L; aktual dari log BBM TMS.' => 'Standard is calculated from GPS distance ÷ km/L; actual is from the TMS fuel log.',
        'Aktual harian hanya terisi pada hari pengisian.' => 'Daily actual is only filled on refueling days.',
        'Dari trip PWA (OSPOD), bukan dari GPS McEasy.' => 'From PWA (OSPOD) trips, not from McEasy GPS.',
        'Idle = durasi mesin hidup dikurangi durasi bergerak.' => 'Idle = engine-on duration minus moving duration.',
        'Pengemudi mengikuti atribusi alert; unit tanpa pengemudi pasti dibebankan ke pengemudi bawaan unit.' => 'The driver follows the alert attribution; units without a confirmed driver are assigned to the unit\'s default driver.',
        'McEasy belum terhubung (token API belum diisi di server).' => 'McEasy is not connected (the API token has not been set on the server).',
        'Laporan ini belum tersedia.' => 'This report is not available yet.',
        'McEasy menolak sebagian permintaan: ' => 'McEasy rejected some requests: ',
        'tidak ada jawaban dari McEasy' => 'no response from McEasy',
        'Estimasi BBM = jarak ÷ ' => 'Estimated fuel = distance ÷ ', ' km/L (bukan sensor).' => ' km/L (not a sensor reading).',
        // Kolom dan ringkasan
        'Plat' => 'Plate', 'Mulai' => 'Start', 'Selesai' => 'End', 'Durasi' => 'Duration', 'Jarak (km)' => 'Distance (km)', 'Kec. rata-rata (km/j)' => 'Avg. speed (km/h)',
        'Kec. maks (km/j)' => 'Max speed (km/h)', 'Segmen perjalanan' => 'Trip segments', 'Total jarak' => 'Total distance', 'Total jarak (km)' => 'Total distance (km)',
        'Durasi perjalanan' => 'Travel duration', 'Durasi berhenti' => 'Stop duration', 'Unit' => 'Units', 'Trip' => 'Trips', 'Estimasi BBM (L)' => 'Estimated fuel (L)', 'Estimasi BBM' => 'Estimated fuel',
        'Tanggal' => 'Date', 'Mesin hidup (beroperasi)' => 'Engine on (operating)', 'Bergerak' => 'Moving', 'Idle' => 'Idle', 'Berhenti' => 'Stopped',
        'Perjalanan terakhir selesai' => 'Last trip ended', 'Durasi bergerak' => 'Moving duration', 'Status' => 'Status', 'Kecepatan (km/j)' => 'Speed (km/h)', 'Mesin' => 'Engine',
        'Terakhir terlihat' => 'Last seen', 'Level BBM (sensor)' => 'Fuel level (sensor)', 'Lokasi terakhir (koordinat)' => 'Last location (coordinates)', 'Mulai berhenti' => 'Stop start',
        'Selesai berhenti' => 'Stop end', 'ACC' => 'ACC', 'Lokasi (koordinat)' => 'Location (coordinates)', 'Berhenti saat ACC ON' => 'Stopped with ACC ON', 'Berhenti saat ACC OFF' => 'Stopped with ACC OFF',
        'Masuk' => 'Entry', 'Keluar' => 'Exit', 'Waktu' => 'Time', 'Batas (km/j)' => 'Limit (km/h)', 'Lokasi' => 'Location', 'Pelanggaran' => 'Violations', 'Tingkat' => 'Severity',
        'Jenis peringatan' => 'Alert type', 'Jumlah' => 'Count', 'Total peringatan' => 'Total alerts', 'Servis terakhir' => 'Last service', 'Interval servis' => 'Service interval',
        'Jatuh tempo (waktu)' => 'Due date (time)', 'Odometer terakhir (log BBM)' => 'Last odometer (fuel log)', 'Km sejak servis' => 'Km since service', 'Perlu servis' => 'Service needed',
        'Liter' => 'Liters', 'Biaya (Rp)' => 'Cost (Rp)', 'Odometer' => 'Odometer', 'Jam mesin' => 'Engine hours', 'Total pengisian' => 'Total refueling', 'Total biaya' => 'Total cost',
        'BBM standar (L)' => 'Standard fuel (L)', 'BBM aktual - log (L)' => 'Actual fuel - log (L)', 'Selisih (L)' => 'Difference (L)', 'Biaya standar (Rp)' => 'Standard cost (Rp)',
        'Keterangan' => 'Remarks', 'BBM standar' => 'Standard fuel', 'BBM aktual (log)' => 'Actual fuel (log)', 'Pengisian - log (L)' => 'Refueling - log (L)', 'Rata-rata km/trip' => 'Avg. km/trip',
        'Total durasi trip' => 'Total trip duration', 'Perlu' => 'Needed',
        // Nilai sel
        'Berjalan' => 'Moving', 'Diam (mesin hidup)' => 'Idle (engine on)', 'Parkir' => 'Parked', 'Offline' => 'Offline', 'Hidup' => 'On', 'Mati' => 'Off', 'Tidak diketahui' => 'Unknown',
        'Aman' => 'OK', 'Jadwal belum diatur' => 'Schedule not set', 'Boros' => 'Overuse', 'Hemat' => 'Saving', 'Tidak' => 'No',
        'Akselerasi Mendadak' => 'Harsh Acceleration', 'Pengereman Mendadak' => 'Harsh Braking', 'Belok Tajam' => 'Sharp Cornering', 'Rentang maksimal 62 hari.' => 'Maximum range is 62 days.',
        'Rentang maksimal 31 hari.' => 'Maximum range is 31 days.', 'McEasy belum dikonfigurasi.' => 'McEasy is not configured.', 'Tidak ada unit yang boleh dilihat.' => 'No units available to you.', 'McEasy menolak permintaan' => 'McEasy rejected the request', 'Gagal menghubungi McEasy.' => 'Could not reach McEasy.', 'Filter kode hanya memindai data terbaru; persempit rentang tanggal.' => 'The code filter only scans the most recent data; narrow the date range.',
        'km' => 'km', 'jam mesin' => 'engine hours', ' bln' => ' mo', ' jam' => ' h', 'waktu' => 'time',
    ];
}
