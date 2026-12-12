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

    public function test_unconfigured_returns_unavailable(): void
    {
        config(['telematics.vendors.mceasy.token' => null]);

        $this->assertFalse(app(McEasyDashboardService::class)->overview($this->user(), null)['available']);
    }
}
