<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Models\ShareLink;
use App\Modules\Monitoring\Services\ShareLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Tautan berbagi Control Tower: token + PIN, satu sesi, data tersaring. */
class ShareLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Cache::flush();
        config(['services.ospod.base_url' => null]);
    }

    private function admin(): User
    {
        $r = Role::create(['name' => 'admin_sistem']);
        foreach (['dashboard.view', 'monitoring.manage'] as $p) {
            $r->permissions()->attach(Permission::firstOrCreate(['name' => $p]));
        }
        $u = User::factory()->create(['role_id' => $r->id, 'branch_id' => null]);
        $this->actingAs($u, 'sanctum');

        return $u;
    }

    /** @return array{0: string, 1: string, 2: int} token, pin, id */
    private function make(int $days = 7, bool $camera = false): array
    {
        $d = $this->postJson('/api/v1/monitoring/share-links', ['label' => 'Direksi', 'days' => $days, 'camera' => $camera])->assertCreated()->json('data');
        $token = basename($d['url']);
        $this->app['auth']->forgetGuards();

        return [$token, $d['pin'], $d['id']];
    }

    public function test_create_returns_token_and_pin_once_and_stores_only_hashes(): void
    {
        $this->admin();
        [$token, $pin, $id] = $this->make();

        $this->assertSame(40, strlen($token));
        $this->assertMatchesRegularExpression('/^\d{6}$/', $pin);
        $row = ShareLink::find($id);
        $this->assertNotSame($token, $row->token_hash);
        $this->assertNotSame($pin, $row->pin_hash);
    }

    public function test_pin_unlocks_and_data_is_filtered(): void
    {
        $admin = $this->admin();
        Alert::create(['type' => 'sos', 'severity' => 'critical', 'title' => 'SOS', 'plate' => 'B 1 TES', 'driver_name' => 'BASUKI SANTOSO', 'video_url' => 'https://secret/video', 'occurred_at' => now(), 'status' => 'NEW']);
        [$token, $pin] = $this->make();

        $this->getJson("/api/v1/public/share/{$token}/data")->assertUnauthorized();
        $this->postJson("/api/v1/public/share/{$token}/unlock", ['pin' => '000000'])->assertStatus(422)->assertJsonPath('code', 'wrong_pin');
        $session = $this->postJson("/api/v1/public/share/{$token}/unlock", ['pin' => $pin])->assertOk()->json('data.session');

        $res = $this->getJson("/api/v1/public/share/{$token}/data", ['X-Share-Session' => $session])->assertOk();
        $this->assertSame('Direksi', $res->json('data.label'));
        $this->assertSame('SOS', $res->json('data.alerts.0.title'));
        $this->assertStringNotContainsString('secret', $res->getContent());
        $this->assertStringNotContainsString('BASUKI', $res->getContent());
        $this->assertArrayNotHasKey('video_url', $res->json('data.alerts.0'));
        $this->assertSame($admin->id, ShareLink::first()->created_by);
    }

    public function test_only_one_session_at_a_time(): void
    {
        $this->admin();
        [$token, $pin, $id] = $this->make();
        $this->postJson("/api/v1/public/share/{$token}/unlock", ['pin' => $pin])->assertOk();

        $this->postJson("/api/v1/public/share/{$token}/unlock", ['pin' => $pin])->assertStatus(409)->assertJsonPath('code', 'busy');

        ShareLink::find($id)->update(['session_seen_at' => now()->subMinutes(5)]);
        $this->postJson("/api/v1/public/share/{$token}/unlock", ['pin' => $pin])->assertOk();
    }

    public function test_wrong_pins_lock_the_link(): void
    {
        $this->admin();
        [$token, $pin] = $this->make();
        for ($i = 0; $i < ShareLinkService::MAX_WRONG_PINS; $i++) {
            $this->postJson("/api/v1/public/share/{$token}/unlock", ['pin' => '111111'])->assertStatus(422);
        }

        $this->postJson("/api/v1/public/share/{$token}/unlock", ['pin' => $pin])->assertStatus(423);
    }

    public function test_revoked_and_expired_links_stop_working(): void
    {
        $this->admin();
        [$token, $pin, $id] = $this->make();
        $session = $this->postJson("/api/v1/public/share/{$token}/unlock", ['pin' => $pin])->json('data.session');
        $this->actingAs(User::first(), 'sanctum');
        $this->deleteJson("/api/v1/monitoring/share-links/{$id}")->assertOk();
        $this->app['auth']->forgetGuards();

        $this->getJson("/api/v1/public/share/{$token}/data", ['X-Share-Session' => $session])->assertStatus(410);
        $this->postJson("/api/v1/public/share/{$token}/unlock", ['pin' => $pin])->assertStatus(410);
        $this->getJson('/api/v1/public/share/'.str_repeat('a', 40).'/data')->assertNotFound();
    }

    public function test_driver_name_becomes_initials(): void
    {
        $svc = app(ShareLinkService::class);

        $this->assertSame('B. Santoso', $svc->initials('BASUKI SANTOSO'));
        $this->assertSame('B. Wijaya', $svc->initials('budi arif wijaya'));
        $this->assertSame('R.', $svc->initials('Rudi'));
        $this->assertNull($svc->initials(null));
    }

    public function test_creating_a_link_needs_manage_permission(): void
    {
        $r = Role::create(['name' => 'sa']);
        $r->permissions()->attach(Permission::firstOrCreate(['name' => 'dashboard.view']));
        $this->actingAs(User::factory()->create(['role_id' => $r->id]), 'sanctum');

        $this->postJson('/api/v1/monitoring/share-links', ['label' => 'x', 'days' => 1])->assertForbidden();
    }

    private function unlockSession(string $token, string $pin): string
    {
        return $this->postJson("/api/v1/public/share/{$token}/unlock", ['pin' => $pin])->assertOk()->json('data.session');
    }

    private function fakeCamera(): void
    {
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        foreach (['B 1 TES', 'B 2 TES', 'B 3 TES', 'B 4 TES'] as $plate) {
            Fleet::create(['plate_number' => $plate, 'fleet_type' => 'tangki', 'branch_id' => $branch->id, 'status' => 'aktif']);
        }
        config([
            'telematics.vendors.mceasy.cameras' => 'B 1 TES=IMEI1,B 2 TES=IMEI2,B 3 TES=IMEI3,B 4 TES=IMEI4',
            'telematics.vendors.mceasy.live_url_template' => 'https://cam.test/webview/livestream?imei={device_id}&channel={channel}&token=T',
            'telematics.vendors.mceasy.live_type' => 'iframe',
        ]);
    }

    public function test_camera_is_off_by_default_and_road_camera_only_when_on(): void
    {
        $this->admin();
        $this->fakeCamera();
        [$off, $offPin] = $this->make();
        $this->actingAs(User::first(), 'sanctum');
        [$on, $onPin] = $this->make(1, true);
        $this->app['auth']->forgetGuards();

        $s1 = $this->unlockSession($off, $offPin);
        $this->getJson("/api/v1/public/share/{$off}/camera?plate=B%201%20TES", ['X-Share-Session' => $s1])->assertForbidden();

        $s2 = $this->unlockSession($on, $onPin);
        $res = $this->getJson("/api/v1/public/share/{$on}/camera?plate=B%201%20TES", ['X-Share-Session' => $s2])->assertOk();
        $this->assertCount(1, $res->json('data.streams'));
        $this->assertSame(1, $res->json('data.streams.0.channel'));
        $this->assertStringNotContainsString('channel=2', $res->getContent());
        $this->assertStringContainsString('"detail":"B 1 TES"', json_encode(\App\Modules\Monitoring\Models\ShareLinkLog::where('action', 'camera')->first()));
    }

    public function test_camera_link_cannot_exceed_one_day_and_is_limited_in_streams(): void
    {
        $this->admin();
        $this->fakeCamera();
        $this->postJson('/api/v1/monitoring/share-links', ['label' => 'x', 'days' => 7, 'camera' => true])->assertUnprocessable();
        $d = $this->postJson('/api/v1/monitoring/share-links', ['label' => 'x', 'days' => 1, 'camera' => true])->assertCreated()->json('data');
        $token = basename($d['url']);
        $this->app['auth']->forgetGuards();
        $session = $this->unlockSession($token, $d['pin']);

        $this->getJson("/api/v1/public/share/{$token}/camera?plate=B%209%20XXX", ['X-Share-Session' => $session])->assertForbidden();
        foreach (['B 1 TES', 'B 2 TES', 'B 3 TES'] as $plate) {
            $this->getJson("/api/v1/public/share/{$token}/camera?plate=".rawurlencode($plate), ['X-Share-Session' => $session])->assertOk();
        }
        $this->getJson("/api/v1/public/share/{$token}/camera?plate=B%204%20TES", ['X-Share-Session' => $session])->assertStatus(429);
        $this->getJson("/api/v1/public/share/{$token}/camera?plate=B%201%20TES", ['X-Share-Session' => $session])->assertOk();
    }

    public function test_public_map_link_has_no_driver_name_column(): void
    {
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.base_url' => 'https://mceasy.test/v1', 'telematics.vendors.mceasy.plates' => 'B 1 TES']);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*/live-data/create_temp_live_view' => Http::response(['data' => ['link' => 'https://live.mceasy.test/abc']]), '*' => Http::response(['data' => []])]);
        $this->admin();
        [$token, $pin] = $this->make();
        $session = $this->unlockSession($token, $pin);

        $res = $this->getJson("/api/v1/public/share/{$token}/data", ['X-Share-Session' => $session])->assertOk();

        $this->assertSame('https://live.mceasy.test/abc', $res->json('data.mceasy_map_url'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'create_temp_live_view') && ! in_array('driverName', $r['pickedColumns'], true));
    }
}
