<?php

namespace Tests\Feature;

use App\Modules\Fleet\Models\Fleet;
use App\Modules\MasterData\Models\Branch;
use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Models\FuelReading;
use App\Modules\Monitoring\Models\TelematicsDevice;
use App\Modules\Monitoring\Models\VehiclePosition;
use App\Modules\Monitoring\Telematics\McEasyProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Adapter McEasy: tanda tangan webhook, pemetaan event → item kanonik, jalur ingest penuh. */
class McEasyAdapterTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET_RAW = 'Hi this is supposed to be a secret!';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['telematics.vendors.mceasy.secret' => base64_encode(self::SECRET_RAW), 'services.ospod.base_url' => null]);
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Fleet::create(['plate_number' => 'B 1 TES', 'fleet_type' => 'tangki', 'branch_id' => $branch->id, 'status' => 'aktif', 'capacity' => 16]);
    }

    private function provider(): McEasyProvider
    {
        return new McEasyProvider(config('telematics.vendors.mceasy'));
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function body(int $eventId, array $data, string $name = 'x'): array
    {
        return ['event_time' => now()->getTimestampMs(), 'event_id' => $eventId, 'event_name' => $name, 'event_type' => 'ALARM', 'event' => ['data' => $data]];
    }

    /** @return array{0: string, 1: array<string, string>} */
    private function signed(array $body, ?string $secret = null, ?int $tsMs = null, bool $base64Secret = true): array
    {
        $raw = json_encode($body, JSON_UNESCAPED_SLASHES);
        $ts = (string) ($tsMs ?? now()->getTimestampMs());
        $key = $secret ?? ($base64Secret ? self::SECRET_RAW : base64_encode(self::SECRET_RAW));
        $sig = 'v1.0:'.base64_encode(hash_hmac('sha256', "{$ts}|>{$body['event_id']}|>{$raw}", $key, true));

        return [$raw, ['x-mceasywebhook-timestamp' => $ts, 'x-mceasywebhook-event' => (string) $body['event_id'], 'x-mceasywebhook-signature' => $sig]];
    }

    private function dms(): array
    {
        return $this->body(19, ['time' => now()->subMinute()->toIso8601String(), 'vehicle' => ['license_plate' => 'B 1 TES', 'imei' => '8686'], 'latitude' => -6.2, 'longitude' => 106.8, 'speed' => 61, 'link' => 'https://mceasy.test/clip.mp4', 'driver' => ['id' => 5]], 'Close Eye');
    }

    public function test_verify_accepts_valid_signature_and_rejects_tampering(): void
    {
        [$raw, $h] = $this->signed($this->dms());
        $this->assertTrue($this->provider()->verify($raw, $h));
        $this->assertFalse($this->provider()->verify($raw.' ', $h), 'body diubah');
        $this->assertFalse($this->provider()->verify($raw, ['x-mceasywebhook-event' => '1'] + $h), 'event id diubah');
        [$raw2, $h2] = $this->signed($this->dms(), 'secret-lain');
        $this->assertFalse($this->provider()->verify($raw2, $h2));
        unset($h['x-mceasywebhook-signature']);
        $this->assertFalse($this->provider()->verify($raw, $h), 'tanpa tanda tangan');
    }

    public function test_verify_rejects_replay_and_accepts_seconds_timestamp(): void
    {
        [$raw, $h] = $this->signed($this->dms(), null, now()->subHour()->getTimestampMs());
        $this->assertFalse($this->provider()->verify($raw, $h), 'timestamp lama');
        [$raw, $h] = $this->signed($this->dms(), null, time());
        $this->assertTrue($this->provider()->verify($raw, $h), 'detik juga diterima');
    }

    public function test_verify_fails_closed_without_secret_and_accepts_undecoded_secret(): void
    {
        [$raw, $h] = $this->signed($this->dms());
        config(['telematics.vendors.mceasy.secret' => '']);
        $this->assertFalse($this->provider()->verify($raw, $h));

        config(['telematics.vendors.mceasy.secret' => self::SECRET_RAW]); // secret tidak di-base64
        [$raw, $h] = $this->signed($this->dms(), self::SECRET_RAW);
        $this->assertTrue($this->provider()->verify($raw, $h));
    }

    public function test_parse_maps_dms_event_and_keeps_mceasy_driver_out_of_attribution(): void
    {
        $items = $this->provider()->parseWebhook($this->dms());
        $this->assertCount(1, $items);
        $this->assertSame('event', $items[0]['kind']);
        $this->assertSame('dms_fatigue_l2', $items[0]['code']);
        $this->assertSame('B 1 TES', $items[0]['plate']);
        $this->assertSame('8686', $items[0]['device_id']);
        $this->assertSame('https://mceasy.test/clip.mp4', $items[0]['video_url']);
        $this->assertArrayNotHasKey('driver_id', $items[0]);
        $this->assertSame(5, $items[0]['detail']['mceasy_driver_id']);
        $same = $this->dms();
        $this->assertSame($this->provider()->parseWebhook($same)[0]['id'], $this->provider()->parseWebhook($same)[0]['id'], 'id stabil untuk retry');
    }

    public function test_parse_maps_all_documented_alarm_codes(): void
    {
        $expect = [4 => 'overspeed', 10 => 'harsh_braking', 11 => 'harsh_acceleration', 12 => 'harsh_cornering', 18 => 'dms_fatigue_l1', 19 => 'dms_fatigue_l2',
            20 => 'dms_yawn', 21 => 'dms_distraction', 22 => 'dms_smoking', 23 => 'dms_phone', 25 => 'dms_seatbelt', 14 => 'sos', 9 => 'camera_blocked'];
        foreach ($expect as $id => $code) {
            $item = $this->provider()->parseWebhook($this->body($id, ['vehicle' => ['license_plate' => 'B 1 TES']]))[0] ?? null;
            $this->assertSame($code, $item['code'] ?? null, "event {$id}");
        }
    }

    public function test_unused_events_and_events_without_plate_are_ignored(): void
    {
        foreach ([2, 5, 6, 7, 15, 16, 26, 27, 28, 29, 8] as $id) {
            $this->assertSame([], $this->provider()->parseWebhook($this->body($id, ['vehicle' => ['license_plate' => 'B 1 TES']])), "event {$id}");
        }
        $this->assertSame([], $this->provider()->parseWebhook($this->body(19, ['latitude' => 1])), 'tanpa plat');
        $this->assertSame([], $this->provider()->parseWebhook(['event_id' => 0]));
    }

    public function test_door_becomes_manhole_only_when_configured_and_overrides_work(): void
    {
        config(['telematics.vendors.mceasy.door_as_manhole' => true, 'telematics.vendors.mceasy.event_overrides' => [24 => 'camera_blocked', 4 => '']]);
        $d = ['vehicle' => ['license_plate' => 'B 1 TES']];
        $this->assertSame('manhole_open', $this->provider()->parseWebhook($this->body(8, $d))[0]['code']);
        $this->assertSame('camera_blocked', $this->provider()->parseWebhook($this->body(24, $d))[0]['code']);
        $this->assertSame([], $this->provider()->parseWebhook($this->body(4, $d)), 'override kosong = abaikan');
    }

    public function test_parse_location_fuel_and_vehicle_status(): void
    {
        $loc = $this->provider()->parseWebhook($this->body(1, ['time' => 1_767_500_000_000, 'vehicle' => ['license_plate' => 'B 1 TES', 'imei' => '8686'], 'latitude' => -6.2, 'longitude' => 106.8, 'speed' => 40, 'engine_on' => true, 'heading' => 90]));
        $this->assertSame('position', $loc[0]['kind']);
        $this->assertTrue($loc[0]['ignition']);
        $this->assertSame(90, $loc[0]['heading']);
        $this->assertStringStartsWith('2026-01-04', $loc[0]['time'], 'ms → ISO');

        $this->assertSame([], $this->provider()->parseWebhook($this->body(1, ['vehicle' => ['license_plate' => 'B 1 TES']])), 'posisi tanpa koordinat');
        $this->assertSame([], $this->provider()->parseWebhook($this->body(3, ['vehicle' => ['license_plate' => 'B 1 TES'], 'fuel' => ['percent' => 50]])), 'persen saja tidak cukup');

        $fuel = $this->provider()->parseWebhook($this->body(3, ['vehicle' => ['license_plate' => 'B 1 TES'], 'fuel' => ['liter' => 120.5]]));
        $this->assertSame(120.5, $fuel[0]['level_liters']);

        $vs = $this->provider()->parseWebhook($this->body(51, ['vehicle' => ['license_plate' => 'B 1 TES', 'imei' => '8686'], 'latitude' => -6.2, 'longitude' => 106.8, 'fuel' => ['liter' => 80]]));
        $this->assertSame(['health', 'position', 'fuel'], array_column($vs, 'kind'));
    }

    public function test_voice_and_intercom_are_not_supported_and_pull_is_empty(): void
    {
        $dev = new TelematicsDevice(['vendor' => 'mceasy', 'device_id' => 'X', 'plate' => 'B 1 TES']);
        $this->assertFalse($this->provider()->voiceSupported());
        $this->assertFalse($this->provider()->sendVoice($dev, 'halo'));
        $this->assertNull($this->provider()->intercom($dev));
        $this->assertSame([], $this->provider()->pull(now()->subHour()));
    }

    public function test_live_stream_uses_iframe_template(): void
    {
        config(['telematics.vendors.mceasy.live_url_template' => 'https://x.mceasy.test/webview/livestream?imei={device_id}&channel={channel}&token=T']);
        $dev = new TelematicsDevice(['vendor' => 'mceasy', 'device_id' => '8686', 'plate' => 'B 1 TES']);
        $streams = $this->provider()->liveStreams($dev);
        $this->assertSame('iframe', $streams[0]['type']);
        $this->assertStringContainsString('imei=8686&channel=1', $streams[0]['url']);
    }

    public function test_full_webhook_flow_creates_alert_device_position_and_is_idempotent(): void
    {
        $dms = $this->dms();
        [$raw, $h] = $this->signed($dms);
        $this->call('POST', '/api/v1/telematics/webhook/mceasy', [], [], [], $this->server($h), $raw)->assertStatus(202)->assertJsonPath('received', 1);
        $this->assertSame(1, Alert::where('type', 'dms_fatigue_l2')->count());
        $this->assertSame('mceasy', TelematicsDevice::where('device_id', '8686')->value('vendor'));

        [$raw, $h] = $this->signed($dms); // retry vendor: isi sama
        $this->call('POST', '/api/v1/telematics/webhook/mceasy', [], [], [], $this->server($h), $raw)->assertStatus(202)->assertJsonPath('duplicates', 1);
        $this->assertSame(1, Alert::count());

        $loc = $this->body(1, ['vehicle' => ['license_plate' => 'B 1 TES', 'imei' => '8686'], 'latitude' => -6.2, 'longitude' => 106.8, 'speed' => 40, 'engine_on' => true]);
        [$raw, $h] = $this->signed($loc);
        $this->call('POST', '/api/v1/telematics/webhook/mceasy', [], [], [], $this->server($h), $raw)->assertStatus(202)->assertJsonPath('received', 1);
        $this->assertSame(1, VehiclePosition::where('plate', 'B 1 TES')->count());

        $ignored = $this->body(5, ['vehicle' => ['license_plate' => 'B 1 TES']]);
        [$raw, $h] = $this->signed($ignored);
        $this->call('POST', '/api/v1/telematics/webhook/mceasy', [], [], [], $this->server($h), $raw)->assertStatus(202)->assertJsonPath('received', 0)->assertJsonPath('failed', 0);
        $this->assertSame(0, FuelReading::count());
    }

    public function test_webhook_rejects_bad_signature(): void
    {
        [$raw, $h] = $this->signed($this->dms(), 'salah');
        $this->call('POST', '/api/v1/telematics/webhook/mceasy', [], [], [], $this->server($h), $raw)->assertUnauthorized();
        $this->assertSame(0, Alert::count());
    }

    /** @param array<string, string> $headers */
    private function server(array $headers): array
    {
        $out = ['CONTENT_TYPE' => 'application/json'];
        foreach ($headers as $k => $v) {
            $out['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $out;
    }
}
