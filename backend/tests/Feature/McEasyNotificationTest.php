<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Monitoring\Services\McEasyNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class McEasyNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function fake($override = null): void
    {
        Cache::flush();
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.base_url' => 'https://mceasy.test/v1', 'telematics.vendors.mceasy.plates' => 'B 1 TES']);
        Http::fake([
            '*/vehicles/statuses' => Http::response(['data' => [['vehicleId' => 11, 'licensePlate' => 'B 1 TES', 'lastPacket' => now()->toIso8601String(), 'speed' => 0, 'engineOn' => false]]]),
            '*/notifications/alert-codes*' => Http::response(['data' => [
                ['alertCode' => 8, 'descriptionEng' => 'Overspeed', 'descriptionIdn' => 'Kecepatan Melebihi Batas Aman', 'alertCategories' => [['categoryIdn' => 'Perilaku Pengemudi', 'categoryEng' => 'Driver Behavior']]],
                ['alertCode' => 3, 'descriptionEng' => 'GSM signal strength weak', 'descriptionIdn' => 'Sinyal GSM lemah', 'alertCategories' => [['categoryIdn' => 'Umum', 'categoryEng' => 'General']]],
            ]]),
            '*/notifications?*' => $override ?? Http::response(['metadata' => ['total_count' => 2, 'total_page' => 1], 'data' => ['paginated_result' => [
                ['alertType' => 'Overspeed', 'alertCode' => 8, 'date' => '2026-12-06T03:00:00.000Z', 'licensePlate' => 'B 1 TES - CAM', 'driverName' => 'Basuki', 'geolocation' => [], 'threshold' => '80', 'actual' => '95', 'image' => ['https://x/a.jpg'], 'video' => []],
                ['alertType' => 'GSM signal strength weak', 'alertCode' => 3, 'date' => '2026-12-06T04:00:00.000Z', 'licensePlate' => 'B 1 TES', 'driverName' => '', 'geolocation' => ['Pool'], 'threshold' => '', 'actual' => '', 'image' => [], 'video' => []],
            ]]]),
        ]);
    }

    private function list(?int $code = null): array
    {
        return app(McEasyNotificationService::class)->list(User::factory()->make(['id' => 1, 'branch_id' => null]), null, now()->subDay(), now(), null, $code, 1, 25);
    }

    public function test_lists_every_code_including_unmapped_ones(): void
    {
        $this->fake();
        $r = $this->list();

        $this->assertSame(2, $r['total']);
        $this->assertSame(['B 1 TES', 'B 1 TES'], array_column($r['rows'], 'plate'));
        $this->assertTrue($r['rows'][0]['mapped']);
        $this->assertFalse($r['rows'][1]['mapped']);
        $this->assertSame('Sinyal GSM lemah', $r['rows'][1]['name']);
        $this->assertSame('Pool', $r['rows'][1]['geofence']);
        $this->assertCount(2, $r['catalog']);
    }

    public function test_code_filter_keeps_only_that_code(): void
    {
        $this->fake();
        $r = $this->list(3);

        $this->assertSame(1, $r['total']);
        $this->assertSame(3, $r['rows'][0]['code']);
    }

    public function test_mceasy_rejection_becomes_a_note(): void
    {
        $this->fake(Http::response(['message' => 'bad'], 400));
        $r = $this->list();

        $this->assertSame([], $r['rows']);
        $this->assertStringContainsString('bad', $r['note']);
    }
}
