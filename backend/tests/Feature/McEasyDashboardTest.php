<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Monitoring\Services\McEasyDashboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class McEasyDashboardTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->make(['id' => 1, 'branch_id' => null]);
    }

    public function test_overview_counts_states_and_daily_distance(): void
    {
        Cache::flush();
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.plates' => 'B 1 TES,B 2 TES']);
        $today = now('Asia/Jakarta')->startOfDay()->addHours(3)->setTimezone('UTC');
        Http::fake([
            '*/vehicles/statuses' => Http::response(['data' => [
                ['vehicleId' => 11, 'licensePlate' => 'B 1 TES', 'lastPacket' => now()->toIso8601String(), 'speed' => 40, 'motionStatus' => 'M', 'calculatedMotionStatus' => 'M', 'engineOn' => true, 'fuelFiltered' => 80, 'fuelCapacity' => 320],
                ['vehicleId' => 12, 'licensePlate' => 'B 1 TES - CAM', 'lastPacket' => now()->subDay()->toIso8601String(), 'calculatedMotionStatus' => 'O'],
                ['vehicleId' => 21, 'licensePlate' => 'B 2 TES', 'lastPacket' => now()->toIso8601String(), 'speed' => 0, 'motionStatus' => 'P', 'calculatedMotionStatus' => 'P', 'engineOn' => false],
            ]]),
            '*/trips*' => Http::response(['data' => [
                'totalMovingTripDistance' => 12.5, 'totalMovingTripDuration' => '01:30:00', 'totalHourStop' => '10:00:00',
                'summaryTrips' => [['type' => 'M', 'startTime' => $today->toIso8601String(), 'stopTime' => $today->copy()->addHour()->toIso8601String(), 'tripMileage' => 12.5, 'maxSpeed' => 55]],
            ]]),
        ]);

        $o = app(McEasyDashboardService::class)->overview($this->user(), null);

        $this->assertSame(1, $o['counts']['berjalan']);
        $this->assertSame(1, $o['counts']['parkir']);
        $this->assertSame(0, $o['counts']['offline']); // CAM offline tidak mengalahkan GPS
        $this->assertSame(25, $o['units'][0]['fuel_pct']);
        $this->assertEqualsWithDelta(25.0, collect($o['daily'])->sum('distance_km'), 0.01); // 2 unit × 12,5 km
        $this->assertSame(60, collect($o['daily'])->firstWhere('date', now('Asia/Jakarta')->toDateString())['drive_minutes'] / 2);
    }

    public function test_safety_counts_unreviewed_alert_events_with_mceasy_distance(): void
    {
        Cache::flush();
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.plates' => 'B 1 TES']);
        $week = now()->subWeek()->startOfWeek();
        \App\Modules\DriverScoring\Models\DriverScoreEvent::query()->create([
            'source' => 'vendor', 'external_id' => 'mcn-test-1', 'syop_driver_id' => 2586, 'plate' => 'B 1 TES', 'type' => 'dms_fatigue_l1',
            'category' => 'safety', 'level' => 1, 'occurred_at' => $week->copy()->addDays(2)->setHour(23), 'review_status' => 'NEW',
        ]);
        Http::fake([
            '*/vehicles/statuses' => Http::response(['data' => [['vehicleId' => 11, 'licensePlate' => 'B 1 TES', 'lastPacket' => now()->toIso8601String()]]]),
            '*/trips*' => Http::response(['data' => ['totalMovingTripDistance' => 250.0, 'totalMovingTripDuration' => '05:00:00', 'totalHourStop' => '01:00:00', 'summaryTrips' => []]]),
        ]);

        $d = app(\App\Modules\Monitoring\Services\DashboardService::class)->safety(null, $week->toDateString());

        $this->assertSame(1, $d['kpis']['drivers']);
        $this->assertSame(1, $d['kpis']['fatigue_events']);
        $this->assertSame(1, $d['provisional']['pending_events']);
        $this->assertSame(1, $d['provisional']['km_from_mceasy']);
        $this->assertEquals(250, $d['top'][0]['km']);
    }

    public function test_driver_ranking_lists_alert_only_drivers_as_estimates(): void
    {
        Cache::flush();
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.plates' => 'B 1 TES']);
        $month = now()->subMonth()->startOfMonth();
        \App\Modules\DriverScoring\Models\DriverScoreEvent::query()->create([
            'source' => 'vendor', 'external_id' => 'mcn-test-rank', 'syop_driver_id' => 2586, 'plate' => 'B 1 TES', 'type' => 'harsh_braking',
            'category' => 'safety', 'level' => 1, 'occurred_at' => $month->copy()->addDays(3), 'review_status' => 'NEW',
        ]);
        Http::fake([
            '*/vehicles/statuses' => Http::response(['data' => [['vehicleId' => 11, 'licensePlate' => 'B 1 TES', 'lastPacket' => now()->toIso8601String()]]]),
            '*/trips*' => Http::response(['data' => ['totalMovingTripDistance' => 400.0, 'totalMovingTripDuration' => '08:00:00', 'totalHourStop' => '01:00:00', 'summaryTrips' => []]]),
        ]);
        $role = \App\Modules\MasterData\Models\Role::create(['name' => 'logistik_ho']);
        $role->permissions()->attach(\App\Modules\MasterData\Models\Permission::firstOrCreate(['name' => 'driver-score.view']));
        $this->actingAs(User::factory()->create(['role_id' => $role->id]), 'sanctum');

        $r = $this->getJson('/api/v1/driver-scoring/ranking?period='.$month->format('Y-m'))->assertOk()->json();

        $row = collect($r['data'])->firstWhere('syop_driver_id', 2586);
        $this->assertNotNull($row);
        $this->assertTrue($row['provisional']);
        $this->assertNull($row['rank']);
        $this->assertSame('ESTIMATE', $row['status']);
        $this->assertSame(1, $r['summary']['estimated_drivers']);
    }

    public function test_ranking_separates_scored_events_from_total_valid_events(): void
    {
        $role = \App\Modules\MasterData\Models\Role::create(['name' => 'logistik_ho']);
        $role->permissions()->attach(\App\Modules\MasterData\Models\Permission::firstOrCreate(['name' => 'driver-score.view']));
        $this->actingAs(User::factory()->create(['role_id' => $role->id]), 'sanctum');
        $at = now()->startOfMonth()->addDays(2);
        $month = $at->format('Y-m');
        \App\Modules\DriverScoring\Models\DriverMonthlyScore::query()->create(['syop_driver_id' => 77, 'period' => $month, 'driver_name' => 'BUDI', 'trips' => 1, 'km' => 32, 'status' => 'PROVISIONAL', 'event_count' => 0]);
        \App\Modules\DriverScoring\Models\DriverTripScore::query()->create(['id_dsd' => 9001, 'no_spj' => 'SPJ-1', 'syop_driver_id' => 77, 'period' => $month, 'started_at' => $at, 'km' => 32]);
        foreach ([9001, null, null] as $i => $idDsd) {
            \App\Modules\DriverScoring\Models\DriverScoreEvent::query()->create([
                'source' => 'vendor', 'external_id' => "cnt-{$i}", 'syop_driver_id' => 77, 'id_dsd' => $idDsd, 'type' => 'harsh_braking',
                'category' => 'safety', 'level' => 1, 'occurred_at' => $at, 'review_status' => 'VALID',
            ]);
        }

        $row = $this->getJson('/api/v1/driver-scoring/ranking?period='.$month)->assertOk()->json('data.0');

        // Belum ada yang berperingkat → ringkasan sementara dari skor yang ada.
        \App\Modules\DriverScoring\Models\DriverMonthlyScore::query()->update(['final_score' => 98.67, 'grade' => 'A']);
        $summary = $this->getJson('/api/v1/driver-scoring/ranking?period='.$month)->json('summary');
        $this->assertTrue($summary['interim']);
        $this->assertSame(98.7, $summary['average_score']);
        $this->assertSame(1, $summary['grade_distribution']['A']);
        $this->assertSame(0, $summary['ranked']);

        $this->assertSame(1, $row['scored_events']);
        $this->assertSame(3, $row['event_count']);
    }

    public function test_summary_computes_fuel_and_idle_like_mceasy(): void
    {
        Cache::flush();
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.plates' => 'B 1 TES']);
        Http::fake([
            '*/vehicles/statuses' => Http::response(['data' => [['vehicleId' => 11, 'licensePlate' => 'B 1 TES', 'lastPacket' => now()->toIso8601String()]]]),
            '*/trips*' => Http::response(['data' => ['totalMovingTripDistance' => 300.0, 'totalMovingTripDuration' => '05:00:00', 'totalHourStart' => '08:00:00', 'totalHourStop' => '01:00:00', 'summaryTrips' => []]]),
        ]);

        $s = app(McEasyDashboardService::class)->summary($this->user(), null, now()->subMonth()->format('Y-m'));
        $cur = $s['months'][2];

        $this->assertEquals(100, $cur['fuel_liters']);
        $this->assertSame(680000, $cur['fuel_cost']);
        $this->assertSame(8 * 3600, $cur['engine_seconds']);
        $this->assertSame(3 * 3600, $cur['idle_seconds']);
        $this->assertEquals(900, $s['top_distance'][0]['distance_km']); // akumulasi 3 bulan
    }

    public function test_fuel_compares_standard_with_logged_refills(): void
    {
        Cache::flush();
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.plates' => 'B 1 TES']);
        Http::fake([
            '*/vehicles/statuses' => Http::response(['data' => [['vehicleId' => 11, 'licensePlate' => 'B 1 TES', 'lastPacket' => now()->toIso8601String()]]]),
            '*/trips*' => Http::response(['data' => ['totalMovingTripDistance' => 300.0, 'totalMovingTripDuration' => '05:00:00', 'summaryTrips' => []]]),
        ]);
        $svc = app(McEasyDashboardService::class);
        $to = now('Asia/Jakarta');
        $from = $to->copy()->subDays(6)->startOfDay();

        // Tanpa log: aktual kosong, bukan 0 (jangan tampak hemat).
        $empty = $svc->fuel($this->user(), null, $from, $to);
        $this->assertEquals(100, $empty['summary']['standard_liters']);
        $this->assertNull($empty['summary']['actual_liters']);
        $this->assertNull($empty['summary']['diff_liters']);

        $branch = \App\Modules\MasterData\Models\Branch::create(['code' => 'BBM', 'name' => 'Cabang BBM']);
        $fleet = \App\Modules\Fleet\Models\Fleet::create(['plate_number' => 'B 1 TES', 'fleet_type' => 'tangki', 'branch_id' => $branch->id, 'status' => 'aktif']);
        $fleet->fuelLogs()->create(['log_date' => $to->toDateString(), 'liters' => 130, 'cost' => 0]);
        $d = $svc->fuel($this->user(), null, $from, $to);

        $this->assertEquals(130, $d['summary']['actual_liters']);
        $this->assertEquals(-30, $d['summary']['diff_liters']);
        $this->assertSame(1, $d['refills']['count']);
        $this->assertSame('B 1 TES', $d['top_inefficient'][0]['plate']);
        $this->assertCount(6, $d['months']);

        // Filter jenis/unit
        $fleet->update(['brand' => 'UD', 'model' => 'CWE280']);
        $this->assertSame(['UD/CWE280'], $svc->fuel($this->user(), null, $from, $to)['filters']['types']);
        $this->assertSame(['B 1 TES'], $svc->fuel($this->user(), null, $from, $to, 'UD/CWE280')['selected_plates']);
        $none = $svc->fuel($this->user(), null, $from, $to, 'HINO/500');
        $this->assertSame([], $none['selected_plates']);
        $this->assertEquals(0, $none['summary']['distance_km']);
        $this->assertNull($none['summary']['actual_liters']);
    }

    public function test_media_gallery_lists_alerts_with_video_or_photo(): void
    {
        $role = \App\Modules\MasterData\Models\Role::create(['name' => 'admin_sistem']);
        $role->permissions()->attach(\App\Modules\MasterData\Models\Permission::firstOrCreate(['name' => 'camera.live']));
        $this->actingAs(User::factory()->create(['role_id' => $role->id]), 'sanctum');
        config(['telematics.vendors.mceasy.token' => null]);
        $mk = fn (string $key, ?string $video, array $detail) => \App\Modules\Monitoring\Models\Alert::query()->create([
            'type' => 'harsh_braking', 'severity' => 'medium', 'title' => 'Rem mendadak', 'plate' => 'B 1 TES', 'source' => 'vendor', 'dedupe_key' => $key,
            'video_url' => $video, 'detail' => $detail, 'occurred_at' => now(), 'sla_due_at' => now()->addHour(), 'status' => 'NEW',
        ]);
        $video = $mk('m1', 'https://x.test/a.mp4', []);
        $mk('m2', null, ['foto' => 'https://x.test/a.jpg']);
        $mk('m3', null, []);

        $video->update(['video_url' => 'https://x.test/event/HW_867395078812472_20261207183047_20261207183057_-420_2.mp4', 'latitude' => -7.1, 'longitude' => 112.5]);
        $r = $this->getJson('/api/v1/monitoring/media')->assertOk()->json();
        $this->assertSame(2, $r['meta']['total']);
        $this->assertSame(2, collect($r['data'])->firstWhere('id', $video->id)['channel']);
        config(['services.google_maps.key' => 'k']);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['maps.googleapis.com/*' => Http::response(['results' => [['formatted_address' => 'Jalan Contoh, Gresik']]])]);
        $this->getJson('/api/v1/monitoring/media/'.$video->id.'/address')->assertOk()->assertJsonPath('data.address', 'Jalan Contoh, Gresik');
        $this->assertSame('Jalan Contoh, Gresik', $video->fresh()->detail['alamat']);

        // Tanpa kunci Google: nama jalan dari OpenStreetMap.
        config(['services.google_maps.key' => null]);
        $video->fresh()->update(['latitude' => -7.2, 'detail' => []]);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response(['address' => ['road' => 'Jalan KH. Syafii', 'village' => 'Pongangan', 'county' => 'Gresik']])]);
        $this->getJson('/api/v1/monitoring/media/'.$video->id.'/address')->assertOk()->assertJsonPath('data.address', 'Jalan KH. Syafii, Pongangan, Gresik');
        $video->update(['video_url' => 'https://x.test/a.mp4']);
        $this->assertSame(['B 1 TES'], $r['plates']);
        $this->assertStringContainsString('vehicle-media', $r['web_url']);

        $this->getJson('/api/v1/monitoring/media/'.$video->id)->assertOk()->assertJsonPath('data.video', 'https://x.test/a.mp4');

        // Tautan yang masih berlaku tidak diminta ulang ke McEasy.
        config(['telematics.vendors.mceasy.token' => 'fake']);
        Http::fake();
        $fresh = 'https://x.test/b.mp4?X-Amz-Date='.now('UTC')->format('Ymd\THis\Z').'&X-Amz-Expires=43200';
        $valid = $mk('m4', $fresh, ['mceasy_alert_code' => 23]);
        $this->getJson('/api/v1/monitoring/media/'.$valid->id)->assertOk()->assertJsonPath('data.video', $fresh);
        Http::assertNothingSent();
    }

    public function test_bulk_review_by_filter_and_by_ids(): void
    {
        $role = \App\Modules\MasterData\Models\Role::create(['name' => 'logistik_ho']);
        foreach (['driver-score.view', 'driver-score.review'] as $perm) {
            $role->permissions()->attach(\App\Modules\MasterData\Models\Permission::firstOrCreate(['name' => $perm]));
        }
        $this->actingAs(User::factory()->create(['role_id' => $role->id]), 'sanctum');
        $at = now()->startOfMonth()->addDays(2);
        $mk = fn (string $ext, string $type, string $status) => \App\Modules\DriverScoring\Models\DriverScoreEvent::query()->create([
            'source' => 'vendor', 'external_id' => $ext, 'syop_driver_id' => 2586, 'plate' => 'B 1 TES', 'type' => $type,
            'category' => 'safety', 'level' => 1, 'occurred_at' => $at, 'review_status' => $status,
        ]);
        $cam1 = $mk('a', 'camera_blocked', 'NEW');
        $cam2 = $mk('b', 'camera_blocked', 'NEW');
        $brake = $mk('c', 'harsh_braking', 'NEW');
        $done = $mk('d', 'camera_blocked', 'VALID');

        // Filter: semua camera_blocked yang masih NEW di bulan ini → False alarm
        $this->postJson('/api/v1/driver-scoring/events/bulk-review', ['status' => 'FALSE_ALARM', 'note' => 'Mobil parkir', 'filter' => ['period' => $at->format('Y-m'), 'type' => 'camera_blocked']])
            ->assertOk()->assertJson(['updated' => 2, 'skipped' => 0]);
        $this->assertSame('FALSE_ALARM', $cam1->fresh()->review_status);
        $this->assertSame('FALSE_ALARM', $cam2->fresh()->review_status);
        $this->assertSame('NEW', $brake->fresh()->review_status); // jenis lain tidak tersentuh
        $this->assertSame('VALID', $done->fresh()->review_status); // yang sudah direview tidak ditimpa

        // Centang: catatan wajib untuk False alarm
        $this->postJson('/api/v1/driver-scoring/events/bulk-review', ['status' => 'FALSE_ALARM', 'ids' => [$brake->id]])->assertStatus(422);
        $this->postJson('/api/v1/driver-scoring/events/bulk-review', ['status' => 'VALID', 'ids' => [$brake->id]])->assertOk()->assertJson(['updated' => 1]);
        $this->assertSame('VALID', $brake->fresh()->review_status);
    }

    public function test_unconfigured_returns_unavailable(): void
    {
        config(['telematics.vendors.mceasy.token' => null]);

        $this->assertFalse(app(McEasyDashboardService::class)->overview($this->user(), null)['available']);
    }
}
