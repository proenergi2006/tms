<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\DriverScoring\Models\DriverScoreEvent;
use App\Modules\DriverScoring\Services\DriverScoringService;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\MasterData\Models\Branch;
use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Models\TelematicsDevice;
use App\Modules\Monitoring\Services\LiveStreamService;
use App\Modules\Monitoring\Models\TelematicsRawEvent;
use App\Modules\Monitoring\Models\VehicleState;
use App\Modules\Monitoring\Services\DriverAttributionService;
use App\Modules\Monitoring\Services\TelematicsIngestService;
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

    public function test_device_security_alerts_become_alerts_but_disarmed_stays_noise(): void
    {
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.plates' => null, 'services.ospod.base_url' => null]);
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Fleet::create(['plate_number' => 'B 1 TES', 'fleet_type' => 'tangki', 'branch_id' => $branch->id, 'status' => 'aktif', 'capacity' => 16]);
        $row = fn (int $code, string $min) => [
            'alertType' => 'x', 'alertCode' => $code, 'date' => now()->subMinutes((int) $min)->utc()->format('Y-m-d\TH:i:s.000\Z'),
            'latitude' => -6.2, 'longitude' => 106.9, 'licensePlate' => 'B 1 TES', 'driverName' => '',
            'geolocation' => [], 'threshold' => '', 'actual' => '', 'image' => [], 'video' => [],
        ];
        Http::fake(['vsms-v2-public.mceasy.com/*' => Http::response([
            'metadata' => ['total_page' => 1],
            'data' => ['paginated_result' => [$row(153, '9'), $row(154, '8'), $row(2, '7'), $row(134, '6'), $row(18, '5'), $row(49, '4'), $row(104, '3'), $row(1, '2')]],
        ])]);

        $this->artisan('telematics:pull mceasy')->assertSuccessful();

        $this->assertEqualsCanonicalizing(
            ['gps_removal_high', 'gps_removal_suspect', 'device_low_power', 'adas_human_detection', 'engine_overheat', 'shock', 'geofence_long_stop'],
            Alert::pluck('type')->all()
        );
        $this->assertSame('critical', Alert::where('type', 'gps_removal_high')->value('severity'));
    }

    public function test_failed_item_is_retried_on_next_delivery(): void
    {
        config(['services.ospod.base_url' => null]);
        $ingest = app(TelematicsIngestService::class);
        $item = ['kind' => 'event', 'id' => 'a1', 'plate' => 'B 1 TES', 'code' => 'tidak_dikenal', 'time' => now()->toIso8601String()];
        $this->assertSame(1, $ingest->handleBatch('mceasy', [$item])['failed']);

        $item['code'] = 'dms_fatigue_l2';
        TelematicsRawEvent::query()->update(['payload' => $item]);

        $this->assertSame(1, $ingest->handleBatch('mceasy', [$item])['received']);
        $this->assertSame(1, $ingest->handleBatch('mceasy', [$item])['duplicates']);
        $this->assertNull(TelematicsRawEvent::first()->error);
        $this->assertSame(1, Alert::count());
    }

    public function test_live_stream_uses_camera_imei_from_config(): void
    {
        config([
            'telematics.vendors.mceasy.cameras' => 'B 1 TES=867000000000001',
            'telematics.vendors.mceasy.live_url_template' => 'https://x.mceasy.test/webview/livestream?imei={device_id}&channel={channel}',
            'telematics.vendors.mceasy.live_type' => 'iframe',
        ]);

        $result = app(LiveStreamService::class)->forPlate(User::factory()->make(['id' => 1]), 'B 1 TES');

        $this->assertTrue($result['available']);
        $this->assertSame('https://x.mceasy.test/webview/livestream?imei=867000000000001&channel=1', $result['streams'][0]['url']);
        $this->assertSame(0, TelematicsDevice::count());
    }

    public function test_default_driver_is_used_when_nobody_else_is_known(): void
    {
        config(['telematics.default_drivers' => 'B 1 TES=2586', 'services.ospod.base_url' => null]);
        $attribution = app(DriverAttributionService::class);

        $who = $attribution->resolve('B 1 TES', now());
        $this->assertSame(2586, $who['driver_id']);
        $this->assertSame('default', $who['source']);
        $this->assertTrue($who['needs_confirmation']);

        $this->assertSame(7, $attribution->resolve('B 1 TES', now(), 7)['driver_id']);
        $this->assertNull($attribution->resolve('B 2 TES', now())['driver_id']);
    }

    public function test_backfill_adds_old_events_for_review_without_auto_validating(): void
    {
        config(['telematics.default_drivers' => null, 'telematics.vendors.mceasy.token' => 'fake', 'services.ospod.base_url' => null]);
        Http::fake(['vsms-v2-public.mceasy.com/*' => Http::response(['metadata' => ['total_page' => 1], 'data' => ['paginated_result' => []]])]);
        $old = now()->subDays(8);
        app(TelematicsIngestService::class)->handleBatch('mceasy', [
            ['kind' => 'event', 'id' => 'old1', 'plate' => 'B 1 TES', 'code' => 'dms_fatigue_l2', 'time' => $old->toIso8601String()],
        ]);
        $this->assertSame(0, DriverScoreEvent::count()); // belum ada driver

        config(['telematics.default_drivers' => 'B 1 TES=2586']);
        $from = now()->subDays(10)->toDateString();
        $this->artisan('telematics:backfill-scores', ['plate' => 'B 1 TES', '--from' => $from])->assertSuccessful();
        $this->artisan('telematics:backfill-scores', ['plate' => 'B 1 TES', '--from' => $from])->assertSuccessful();
        app(DriverScoringService::class)->applyAutoValidation();

        $this->assertSame(1, DriverScoreEvent::count());
        $this->assertSame(DriverScoreEvent::NEW, DriverScoreEvent::first()->review_status);
        $this->assertSame(2586, (int) Alert::first()->syop_driver_id);
        // Rentang > 7 hari dipecah jadi beberapa permintaan.
        $this->assertGreaterThanOrEqual(4, Http::recorded()->count());
    }

    public function test_pull_saves_latest_position_per_unit(): void
    {
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.plates' => 'B 1 TES', 'services.ospod.base_url' => null]);
        $status = fn (string $plate, int $minutesAgo, float $lat) => [
            'licensePlate' => $plate, 'lastPacket' => now()->subMinutes($minutesAgo)->utc()->format('Y-m-d\TH:i:s.000\Z'),
            'latitude' => $lat, 'longitude' => 106.9, 'speed' => 40, 'direction' => 90, 'engineOn' => true,
        ];
        Http::fake([
            '*/vehicles/statuses' => Http::response(['data' => [$status('B 1 TES', 10, -6.1), $status('B 1 TES - CAM', 1, -6.2), $status('B 9 LAIN', 1, -7.0)]]),
            '*/notifications*' => Http::response(['metadata' => ['total_page' => 1], 'data' => ['paginated_result' => []]]),
        ]);

        $this->artisan('telematics:pull mceasy')->assertSuccessful();

        $this->assertSame(1, VehicleState::count());
        $this->assertSame('B 1 TES', VehicleState::first()->plate);
        $this->assertEqualsWithDelta(-6.2, (float) VehicleState::first()->latitude, 0.0001);
    }

    public function test_camera_list_reports_online_status(): void
    {
        config(['telematics.vendors.mceasy.cameras' => 'B 1 TES=867000000000001,B 2 TES=555', 'telematics.vendors.mceasy.token' => 'fake']);
        Http::fake(['*/vehicles/statuses' => Http::response(['data' => [
            ['imei' => '867000000000001', 'lastPacket' => now()->subMinutes(2)->toIso8601String()],
            ['imei' => '999', 'lastPacket' => now()->toIso8601String()],
        ]])]);

        $list = app(LiveStreamService::class)->cameras(User::factory()->make(['id' => 1, 'branch_id' => null]));

        $this->assertSame('B 1 TES', $list[0]['plate']);
        $this->assertTrue($list[0]['online']);
        $this->assertFalse($list[1]['online']); // IMEI tidak muncul di McEasy
        Http::assertSentCount(1); // satu permintaan untuk semua unit
    }

    public function test_video_history_url_is_built_from_live_url(): void
    {
        config([
            'telematics.vendors.mceasy.cameras' => 'B 1 TES=867000000000001',
            'telematics.vendors.mceasy.live_url_template' => 'https://x.mceasy.test/webview/livestream?imei={device_id}&token=abc',
        ]);

        $r = app(LiveStreamService::class)->historyFor(User::factory()->make(['id' => 1]), 'B 1 TES', 3, now()->setTime(8, 0), now()->setTime(9, 0));

        parse_str(parse_url($r['url'], PHP_URL_QUERY), $q);
        $this->assertStringStartsWith('https://x.mceasy.test/webview/video-history?', $r['url']);
        $this->assertSame(['867000000000001', '3', 'abc'], [$q['imei'], $q['channel'], $q['token']]);
        $this->assertSame(now()->format('Y-m-d').'T08:00:00', $q['startTime']);
    }

    public function test_voip_url_is_built_for_the_camera_device(): void
    {
        config([
            'telematics.vendors.mceasy.cameras' => 'B 1 TES=867000000000001',
            'telematics.vendors.mceasy.live_url_template' => 'https://x.mceasy.test/webview/livestream?imei={device_id}&channel=1&token=abc',
        ]);

        $info = app(\App\Modules\Monitoring\Services\IntercomService::class)->info(User::factory()->make(['id' => 1]), 'B 1 TES');

        parse_str(parse_url($info['talk']['url'], PHP_URL_QUERY), $q);
        $this->assertSame('iframe', $info['talk']['type']);
        $this->assertStringStartsWith('https://x.mceasy.test/webview/voip?', $info['talk']['url']);
        $this->assertSame(['867000000000001', 'abc'], [$q['imei'], $q['token']]);
        $this->assertArrayNotHasKey('channel', $q);
        $this->assertTrue($info['talk_available']);
    }

    public function test_alert_video_is_refreshed_from_mceasy(): void
    {
        config(['telematics.vendors.mceasy.token' => 'fake']);
        $at = now()->startOfMinute();
        $alert = \App\Modules\Monitoring\Models\Alert::query()->create([
            'plate' => 'B 1 TES', 'type' => 'harsh_braking', 'severity' => 'high', 'title' => 'Rem mendadak', 'status' => 'NEW',
            'occurred_at' => $at, 'video_url' => 'https://old.test/expired.mp4', 'detail' => ['mceasy_alert_code' => 23],
        ]);
        Http::fake(['*/notifications*' => Http::response(['data' => ['paginated_result' => [[
            'alertCode' => 23, 'licensePlate' => 'B 1 TES - CAM', 'date' => $at->copy()->setTimezone('UTC')->toIso8601String(),
            'video' => ['https://new.test/fresh.mp4'],
        ], [
            'alertCode' => 24, 'licensePlate' => 'B 1 TES - CAM', 'date' => $at->copy()->setTimezone('UTC')->toIso8601String(),
            'video' => ['https://other.test/wrong.mp4'],
        ]], ], 'metadata' => ['total_page' => 1]])]);

        $url = app(LiveStreamService::class)->freshAlertVideo($alert);

        $this->assertSame('https://new.test/fresh.mp4', $url);
        $this->assertSame('https://new.test/fresh.mp4', $alert->fresh()->video_url);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'startDate='.rawurlencode($at->copy()->setTimezone('UTC')->subMinutes(3)->format('Y-m-d\TH:i:s.000\Z'))));
    }

    public function test_pull_does_nothing_without_token(): void
    {
        config(['telematics.vendors.mceasy.token' => null]);
        Http::fake();

        $this->artisan('telematics:pull mceasy')->assertSuccessful();

        Http::assertNothingSent();
    }
}
