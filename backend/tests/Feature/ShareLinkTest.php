<?php

namespace Tests\Feature;

use App\Models\User;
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
    private function make(int $days = 7): array
    {
        $d = $this->postJson('/api/v1/monitoring/share-links', ['label' => 'Direksi', 'days' => $days])->assertCreated()->json('data');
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
}
