<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Services\McEasyReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class McEasyReportTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->make(['id' => 1, 'branch_id' => null]);
    }

    private function fakeMcEasy(): void
    {
        Cache::flush();
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.base_url' => 'https://mceasy.test/v1', 'telematics.vendors.mceasy.plates' => 'B 1 TES']);
        $t = now('Asia/Jakarta')->subDay()->startOfDay()->addHours(3)->setTimezone('UTC');
        Http::fake([
            '*/vehicles/statuses' => Http::response(['data' => [['vehicleId' => 11, 'licensePlate' => 'B 1 TES', 'lastPacket' => now()->toIso8601String(), 'speed' => 30, 'motionStatus' => 'M', 'calculatedMotionStatus' => 'M', 'engineOn' => true]]]),
            '*/trips*' => Http::response(['data' => [
                'totalMovingTripDistance' => 20.0, 'totalMovingTripDuration' => '01:00:00', 'totalHourStop' => '02:00:00', 'totalHourStart' => '03:00:00',
                'summaryTrips' => [['type' => 'M', 'startTime' => $t->toIso8601String(), 'stopTime' => $t->copy()->addHour()->toIso8601String(), 'tripMileage' => 20.0, 'maxSpeed' => 70]],
            ]]),
            '*/stops*' => Http::response(['data' => ['data' => [['startTime' => $t->toIso8601String(), 'stopTime' => $t->copy()->addMinutes(30)->toIso8601String(), 'totalSeconds' => 1800, 'timeStopFormatted' => '00:30:00', 'driver' => 'Basuki', 'latitude' => -6.2, 'longitude' => 106.8, 'acc' => 1]],
                'summary' => ['totalStopTimeAccOn' => '00:30:00', 'totalStopTimeAccOff' => '00:00:00']]]),
            '*/reports/vehicle-duration-in-geolocation*' => Http::response(['message' => 'ok', 'data' => [['vehicleId' => 11, 'licensePlate' => 'B 1 TES', 'driverName' => 'Basuki', 'fenceName' => 'Pool', 'geolocationIn' => '2026-12-10 08:00:00', 'geolocationOut' => '2026-12-10 09:00:00', 'totalDurationFormatted' => '01:00:00']]]),
        ]);
    }

    private function report(string $key, ?string $plate = null): array
    {
        return app(McEasyReportService::class)->run($key, $this->user(), null, now('Asia/Jakarta')->subDays(3)->startOfDay(), now('Asia/Jakarta')->endOfDay(), $plate, null);
    }

    public function test_catalog_lists_all_31_reports_with_status(): void
    {
        $catalog = app(McEasyReportService::class)->catalog();

        $this->assertCount(31, $catalog);
        $this->assertSame(['Pengiriman', 'Kendaraan', 'Geolokasi', 'Peringatan', 'Servis', 'Bahan Bakar', 'Temperatur', 'Pintu', 'Power Take Off (PTO)', 'Pengemudi'], collect($catalog)->pluck('group')->unique()->values()->all());
        $this->assertSame('na', collect($catalog)->firstWhere('key', 'riwayat-temperatur')['status']);
    }

    public function test_trip_reports_use_mceasy_trips(): void
    {
        $this->fakeMcEasy();

        $history = $this->report('riwayat-perjalanan');
        $this->assertCount(1, $history['rows']);
        $this->assertSame('B 1 TES', $history['rows'][0]['plate']);
        $this->assertEquals(20, $history['rows'][0]['km']);
        $this->assertEquals(20, $history['rows'][0]['avg']);

        $work = $this->report('ringkasan-jam-kerja');
        $this->assertSame('3 j 00 m', $work['rows'][0]['engine']);
        $this->assertSame('2 j 00 m', $work['rows'][0]['idle']);

        $daily = $this->report('ringkasan-penggunaan');
        $this->assertCount(1, $daily['rows']);
        $this->assertArrayNotHasKey('_d', $daily['rows'][0]);
    }

    public function test_stops_and_geofence_reports_map_api_fields(): void
    {
        $this->fakeMcEasy();

        $stops = $this->report('riwayat-berhenti');
        $this->assertSame('Basuki', $stops['rows'][0]['driver']);
        $this->assertSame('ON', $stops['rows'][0]['acc']);
        $this->assertSame('0 j 30 m', $stops['summary'][0]['value']);

        $geo = $this->report('jendela-waktu');
        $this->assertSame('Pool', $geo['rows'][0]['fence']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'vehicleIds=11') && str_contains($r->url(), 'start_date='));
    }

    public function test_report_degrades_when_mceasy_rejects_and_when_unsupported(): void
    {
        Cache::flush();
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.base_url' => 'https://mceasy.test/v1', 'telematics.vendors.mceasy.plates' => 'B 1 TES']);
        Http::fake([
            '*/vehicles/statuses' => Http::response(['data' => [['vehicleId' => 11, 'licensePlate' => 'B 1 TES', 'lastPacket' => now()->toIso8601String()]]]),
            '*/reports/offline-history*' => Http::response(['message' => 'One or more required parameter is empty'], 400),
        ]);

        $offline = $this->report('gps-offline');
        $this->assertSame([], $offline['rows']);
        $this->assertStringContainsString('menolak', (string) $offline['note']);

        $na = $this->report('riwayat-temperatur');
        $this->assertSame([], $na['rows']);
        $this->assertStringContainsString('API McEasy', (string) $na['note']);
    }

    public function test_alert_reports_come_from_tms_alerts(): void
    {
        $when = now()->subDay();
        Alert::query()->create(['type' => 'overspeed', 'severity' => 'high', 'title' => 'Overspeed', 'plate' => 'B 1 TES', 'driver_name' => 'Basuki', 'detail' => ['aktual' => 88, 'batas' => 60, 'alamat' => 'Jl. Raya Test'], 'occurred_at' => $when, 'status' => 'NEW']);
        Alert::query()->create(['type' => 'dms_yawn', 'severity' => 'medium', 'title' => 'Menguap', 'plate' => 'B 1 TES', 'driver_name' => 'Basuki', 'occurred_at' => $when, 'status' => 'NEW']);

        $speed = $this->report('pelanggaran-kecepatan');
        $this->assertCount(1, $speed['rows']);
        $this->assertSame('Jl. Raya Test', $speed['rows'][0]['where']);
        $this->assertSame(88, $speed['rows'][0]['speed']);

        $this->assertCount(2, $this->report('riwayat-peringatan')['rows']);
        $summary = $this->report('ringkasan-peringatan');
        $this->assertSame(['Basuki', 'Basuki'], array_column($summary['rows'], 'driver'));
        $this->assertSame('2', $summary['summary'][0]['value']);
    }

    public function test_service_schedule_and_fuel_history_from_tms_data(): void
    {
        $branch = \App\Modules\MasterData\Models\Branch::create(['code' => 'SVC', 'name' => 'Cabang Servis']);
        $fleet = \App\Modules\Fleet\Models\Fleet::create(['plate_number' => 'B 9 SVC', 'fleet_type' => 'tangki', 'branch_id' => $branch->id, 'status' => 'aktif', 'service_interval_months' => 3, 'last_service_at' => now()->subMonths(5)->toDateString()]);
        \App\Modules\Fleet\Models\FuelLog::create(['fleet_id' => $fleet->id, 'log_date' => now()->subDay()->toDateString(), 'liters' => 40, 'cost' => 272000, 'odometer' => 1000]);

        $service = $this->report('penjadwalan-servis', 'B 9 SVC');
        $this->assertStringStartsWith('Perlu servis', $service['rows'][0]['status']);

        $fuel = $this->report('riwayat-bbm', 'B 9 SVC');
        $this->assertCount(1, $fuel['rows']);
        $this->assertSame('40,00 L', $fuel['summary'][0]['value']);
    }

    public function test_reports_are_translated_when_accept_language_is_english(): void
    {
        $branch = \App\Modules\MasterData\Models\Branch::create(['code' => 'ENG', 'name' => 'Cabang EN']);
        \App\Modules\Fleet\Models\Fleet::create(['plate_number' => 'B 8 ENG', 'fleet_type' => 'tangki', 'branch_id' => $branch->id, 'status' => 'aktif', 'service_interval_months' => 3, 'last_service_at' => now()->subMonths(5)->toDateString()]);

        $catalog = collect(app(McEasyReportService::class)->catalog());
        $this->assertSame('Pengiriman', $catalog->first()['group']);

        request()->headers->set('X-App-Locale', 'en');
        $en = collect(app(McEasyReportService::class)->catalog());
        $this->assertSame('Delivery', $en->first()['group']);
        $this->assertSame('Vehicle Trip History', $en->firstWhere('key', 'riwayat-perjalanan')['title']);
        $this->assertSame([], $en->filter(fn ($r) => $r['desc'] === (McEasyReportService::CATALOG[$r['key']]['desc'])) ->pluck('key')->all(), 'Ada deskripsi yang belum diterjemahkan.');
        $this->assertSame([], $en->filter(fn ($r) => $r['title'] === McEasyReportService::CATALOG[$r['key']]['title'] && ! in_array($r['title'], ['GPS Offline', 'Power Take Off (PTO)'], true))->pluck('key')->all(), 'Ada judul yang belum diterjemahkan.');
        $this->assertSame([], $en->filter(fn ($r) => isset(McEasyReportService::CATALOG[$r['key']]['note']) && $r['note'] === McEasyReportService::CATALOG[$r['key']]['note'])->pluck('key')->all(), 'Ada catatan yang belum diterjemahkan.');

        $service = $this->report('penjadwalan-servis', 'B 8 ENG');
        $this->assertSame('Plate', $service['columns'][0]['label']);
        $this->assertStringStartsWith('Service needed', $service['rows'][0]['status']);
        $this->assertSame('Service needed', $service['summary'][0]['label'] ?? 'Service needed');

        $na = $this->report('riwayat-temperatur');
        $this->assertStringContainsString('not provided by the McEasy API', (string) $na['note']);
    }
}
