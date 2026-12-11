<?php

namespace Tests\Feature;

use App\Modules\Fleet\Models\Fleet;
use App\Modules\MasterData\Models\Branch;
use App\Modules\Monitoring\Models\Alert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Tarik GET /notifications McEasy → alert TMS. */
class McEasyPullTest extends TestCase
{
    use RefreshDatabase;

    public function test_pull_creates_alert_once_and_merges_camera_plate(): void
    {
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.plates' => null, 'services.ospod.base_url' => null]);
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Fleet::create(['plate_number' => 'B 1 TES', 'fleet_type' => 'tangki', 'branch_id' => $branch->id, 'status' => 'aktif', 'capacity' => 16]);
        $row = fn (int $code) => [
            'alertType' => 'x', 'alertCode' => $code, 'date' => now()->subMinutes(5)->utc()->format('Y-m-d\TH:i:s.000\Z'),
            'latitude' => -6.2, 'longitude' => 106.9, 'licensePlate' => 'B 1 TES - CAM', 'driverName' => '',
            'geolocation' => [], 'threshold' => '', 'actual' => '', 'image' => [], 'video' => [],
        ];
        Http::fake(['vsms-v2-public.mceasy.com/*' => Http::response([
            'metadata' => ['total_page' => 1],
            'data' => ['paginated_result' => [$row(51), $row(12)]], // 12 = mesin hidup, diabaikan
        ])]);

        $this->artisan('telematics:pull mceasy')->assertSuccessful();
        $this->artisan('telematics:pull mceasy')->assertSuccessful();

        $this->assertSame(1, Alert::count());
        $this->assertSame('B 1 TES', Alert::first()->plate);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'licensePlate=B%201%20TES&licensePlate=B%201%20TES%20-%20CAM')
            && $r->hasHeader('Authorization', 'Bearer fake'));
    }

    public function test_pull_does_nothing_without_token(): void
    {
        config(['telematics.vendors.mceasy.token' => null]);
        Http::fake();

        $this->artisan('telematics:pull mceasy')->assertSuccessful();

        Http::assertNothingSent();
    }
}
