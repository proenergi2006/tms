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

    public function test_unconfigured_returns_unavailable(): void
    {
        config(['telematics.vendors.mceasy.token' => null]);

        $this->assertFalse(app(McEasyDashboardService::class)->overview($this->user(), null)['available']);
    }
}
