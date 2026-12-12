<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Monitoring\Services\TripTrailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TripTrailTest extends TestCase
{
    use RefreshDatabase;

    public function test_trail_is_sorted_with_distance_and_utc_window(): void
    {
        config(['telematics.vendors.mceasy.token' => 'fake']);
        Http::fake(['*/trips/*/detail*' => Http::response(['data' => [
            ['latitude' => -6.20, 'longitude' => 106.85, 'speed' => 60, 'lastPacket' => '2026-12-11T02:10:00Z', 'engineOn' => true, 'motionStatus' => 'moving'],
            ['latitude' => -6.10, 'longitude' => 106.80, 'speed' => 0, 'lastPacket' => '2026-12-11T02:00:00Z', 'engineOn' => true, 'motionStatus' => 'moving'],
            ['latitude' => 0, 'longitude' => 0, 'speed' => 0, 'lastPacket' => '2026-12-11T02:05:00Z'],
        ]])]);

        $r = app(TripTrailService::class)->trail(User::factory()->make(['id' => 1, 'branch_id' => null]), 'B 1 TES', Carbon::parse('2026-12-11 09:00:00', 'Asia/Jakarta'), Carbon::parse('2026-12-11 10:00:00', 'Asia/Jakarta'));

        $this->assertTrue($r['available']);
        $this->assertCount(2, $r['points']); // titik 0,0 dibuang
        $this->assertSame(-6.10, $r['points'][0]['lat']); // terurut menurut waktu
        $this->assertSame(60.0, (float) $r['stats']['max_speed']);
        $this->assertEqualsWithDelta(12.4, $r['stats']['distance_km'], 1.0);
        $this->assertSame(10, $r['stats']['duration_minutes']);
        Http::assertSent(fn ($req) => str_contains($req->url(), 'startDate='.rawurlencode('2026-12-11T02:00:00.000Z')));
    }

    public function test_range_over_limit_is_rejected(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(TripTrailService::class)->trail(User::factory()->make(['id' => 1, 'branch_id' => null]), 'B 1 TES', now()->subDays(5), now());
    }
}
