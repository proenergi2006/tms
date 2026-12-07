<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\DriverScoring\Models\DriverScoreEvent;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\Maintenance\Models\Request;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\Driver;
use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Models\CustomerComplaint;
use App\Modules\Monitoring\Models\Geofence;
use App\Modules\Monitoring\Models\IntercomLog;
use App\Modules\Monitoring\Models\TelematicsDevice;
use App\Modules\Monitoring\Models\TripFact;
use App\Modules\Monitoring\Services\AlertService;
use App\Modules\Monitoring\Services\SettingsService;
use App\Modules\Monitoring\Services\TelematicsIngestService;
use App\Modules\SyopIntegration\Contracts\SyopDataProviderInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Platform Monitoring: webhook perangkat, alert, geofence, dashboard (BRD Penilaian Driver + mockup Dashboard Logistik). */
class MonitoringPlatformTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(); // tidak ada panggilan nyata ke OSPOD
        config(['telematics.vendors.generic.secret' => 'rahasia-test', 'services.ospod.base_url' => null]);
        $this->branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 77, 'name' => 'BUDI', 'branch_id' => $this->branch->id, 'status' => 'aktif']);
        Fleet::create(['plate_number' => 'B 1 TES', 'fleet_type' => 'tangki', 'branch_id' => $this->branch->id, 'status' => 'aktif', 'capacity' => 16]);
    }

    private function actor(array $permissions = ['dashboard.view', 'alert.handle', 'monitoring.manage', 'complaint.manage', 'driver-score.review'], string $role = 'logistik_ho', ?Branch $branch = null): User
    {
        $r = Role::create(['name' => $role]);
        foreach ($permissions as $p) {
            $r->permissions()->attach(Permission::firstOrCreate(['name' => $p]));
        }
        $u = User::factory()->create(['role_id' => $r->id, 'branch_id' => $branch?->id]);
        $this->actingAs($u, 'sanctum');

        return $u;
    }

    private function ingest(array $items): array
    {
        return app(TelematicsIngestService::class)->handleBatch('generic', $items);
    }

    private function trip(array $o = []): TripFact
    {
        return TripFact::create($o + [
            'id_dsd' => 900, 'no_spj' => 'SPJ-900', 'customer' => 'PT Maju', 'branch_id' => $this->branch->id, 'syop_driver_id' => 77, 'plate' => 'B 1 TES',
            'started_at' => now()->subHours(5), 'sampai_pool_at' => now()->addHours(5), 'km' => 200,
        ]);
    }

    // ── Webhook ──

    private function signed(array $body, ?string $secret = 'rahasia-test'): array
    {
        $raw = json_encode($body);
        $ts = (string) time();

        return [$raw, ['X-Signature' => 'sha256='.hash_hmac('sha256', $ts.'.'.$raw, $secret), 'X-Timestamp' => $ts, 'Content-Type' => 'application/json']];
    }

    public function test_webhook_rejects_bad_signature_and_unknown_vendor_and_replay(): void
    {
        [$raw, $headers] = $this->signed(['items' => []], 'salah');
        $this->call('POST', '/api/v1/telematics/webhook/generic', [], [], [], $this->server($headers), $raw)->assertUnauthorized();

        [$raw, $headers] = $this->signed(['items' => []]);
        $this->call('POST', '/api/v1/telematics/webhook/tidak-ada', [], [], [], $this->server($headers), $raw)->assertNotFound();

        $headers['X-Timestamp'] = (string) (time() - 3600); // signature cocok untuk ts lama? tidak — ts diubah → HMAC beda
        $this->call('POST', '/api/v1/telematics/webhook/generic', [], [], [], $this->server($headers), $raw)->assertUnauthorized();
    }

    /** @param array<string, string> $headers */
    private function server(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $out['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $out;
    }

    public function test_webhook_accepts_signed_batch_and_is_idempotent(): void
    {
        $items = [['kind' => 'event', 'id' => 'e1', 'plate' => 'B 1 TES', 'driver_id' => 77, 'code' => 'DMS_FATIGUE_L2', 'time' => now()->subMinute()->toIso8601String(), 'lat' => -6.2, 'lng' => 106.8, 'speed' => 64, 'video_url' => 'https://v/clip.mp4']];
        [$raw, $headers] = $this->signed(['items' => $items]);

        $this->call('POST', '/api/v1/telematics/webhook/generic', [], [], [], $this->server($headers), $raw)->assertStatus(202)->assertJsonPath('received', 1);
        [$raw, $headers] = $this->signed(['items' => $items]);
        $this->call('POST', '/api/v1/telematics/webhook/generic', [], [], [], $this->server($headers), $raw)->assertStatus(202)->assertJsonPath('duplicates', 1);

        $this->assertSame(1, Alert::count());
        $this->assertSame(1, DriverScoreEvent::where('type', 'dms_fatigue_l2')->count());
    }

    // ── Event → alert & penilaian ──

    public function test_fatigue_event_creates_critical_alert_with_video_and_scoring_event_attributed_to_driver(): void
    {
        $this->trip();
        $this->ingest([['kind' => 'event', 'id' => 'e1', 'plate' => 'B 1 TES', 'code' => 'dms_fatigue_l2', 'time' => now()->subMinutes(2)->toIso8601String(), 'lat' => -6.2, 'lng' => 106.8, 'video_url' => 'https://v/1.mp4']]);

        $alert = Alert::firstOrFail();
        $this->assertSame('critical', $alert->severity);
        $this->assertSame('https://v/1.mp4', $alert->video_url);
        $this->assertSame(77, (int) $alert->syop_driver_id);
        $this->assertSame($this->branch->id, $alert->branch_id);
        $event = DriverScoreEvent::firstOrFail();
        $this->assertSame('vendor', $event->source);
        $this->assertTrue($event->detail['perlu_konfirmasi']); // atribusi dari SPJ, bukan login unit
        $this->assertSame(900, (int) $event->id_dsd);
    }

    public function test_session_login_takes_priority_over_spj_attribution(): void
    {
        Driver::create(['syop_driver_id' => 88, 'name' => 'ANI', 'branch_id' => $this->branch->id, 'status' => 'aktif']);
        $this->trip();
        $this->ingest([['kind' => 'session', 'id' => 's1', 'plate' => 'B 1 TES', 'driver_id' => 88, 'action' => 'login', 'time' => now()->subHour()->toIso8601String()]]);
        $this->ingest([['kind' => 'event', 'id' => 'e2', 'plate' => 'B 1 TES', 'code' => 'dms_phone', 'time' => now()->toIso8601String()]]);

        $this->assertSame(88, (int) DriverScoreEvent::firstOrFail()->syop_driver_id);
        $this->assertFalse(DriverScoreEvent::firstOrFail()->detail['perlu_konfirmasi']);
    }

    public function test_manhole_only_violation_outside_official_geofence(): void
    {
        $this->trip();
        Geofence::create(['name' => 'Terminal A', 'type' => 'terminal', 'latitude' => -6.2, 'longitude' => 106.8, 'radius_m' => 300]);

        $this->ingest([['kind' => 'event', 'id' => 'm1', 'plate' => 'B 1 TES', 'code' => 'manhole_open', 'time' => now()->toIso8601String(), 'lat' => -6.2001, 'lng' => 106.8001]]);
        $this->assertSame(0, Alert::count()); // di dalam terminal = sah

        $this->ingest([['kind' => 'event', 'id' => 'm2', 'plate' => 'B 1 TES', 'code' => 'manhole_open', 'time' => now()->toIso8601String(), 'lat' => -6.5, 'lng' => 106.8]]);
        $this->assertSame('manhole_outside_geofence', Alert::firstOrFail()->type);
        $this->assertTrue(DriverScoreEvent::where('type', 'manhole_outside_geofence')->exists());
    }

    public function test_unknown_event_code_is_recorded_as_failed_not_fatal(): void
    {
        $r = $this->ingest([['kind' => 'event', 'id' => 'x', 'plate' => 'B 1 TES', 'code' => 'ngawur', 'time' => now()->toIso8601String()], ['kind' => 'event', 'id' => 'y', 'plate' => 'B 1 TES', 'code' => 'dms_smoking', 'time' => now()->toIso8601String()]]);

        $this->assertSame(['received' => 1, 'duplicates' => 0, 'failed' => 1], $r);
    }

    // ── Kondisi kendaraan ──

    public function test_unscheduled_stop_idle_and_fuel_drop_raise_alerts(): void
    {
        $this->trip();
        $pos = fn (string $id, int $minAgo, float $lat, float $speed, bool $ign = true) => ['kind' => 'position', 'id' => $id, 'plate' => 'B 1 TES', 'time' => now()->subMinutes($minAgo)->toIso8601String(), 'lat' => $lat, 'lng' => 106.8, 'speed' => $speed, 'ignition' => $ign];

        $this->ingest([$pos('p1', 30, -6.5, 0), $pos('p2', 5, -6.5, 0)]); // diam 25 menit di luar geofence, mesin hidup
        $types = Alert::pluck('type')->all();
        $this->assertContains('unscheduled_stop', $types);
        $this->assertContains('idle_engine_on', $types);

        $this->ingest([
            ['kind' => 'fuel', 'id' => 'f1', 'plate' => 'B 1 TES', 'time' => now()->subMinutes(8)->toIso8601String(), 'level_liters' => 180],
            ['kind' => 'fuel', 'id' => 'f2', 'plate' => 'B 1 TES', 'time' => now()->subMinutes(1)->toIso8601String(), 'level_liters' => 120],
        ]);
        $fuel = Alert::where('type', 'fuel_drop')->firstOrFail();
        $this->assertSame('critical', $fuel->severity);
        $this->assertEquals(60.0, $fuel->detail['turun_liter']);
    }

    public function test_stop_inside_pool_geofence_does_not_alert_and_moving_without_login_does(): void
    {
        Geofence::create(['name' => 'Pool', 'type' => 'pool', 'latitude' => -6.5, 'longitude' => 106.8, 'radius_m' => 500]);
        $this->ingest([['kind' => 'position', 'id' => 'a', 'plate' => 'B 1 TES', 'time' => now()->subMinutes(40)->toIso8601String(), 'lat' => -6.5, 'lng' => 106.8, 'speed' => 0, 'ignition' => false],
            ['kind' => 'position', 'id' => 'b', 'plate' => 'B 1 TES', 'time' => now()->toIso8601String(), 'lat' => -6.5, 'lng' => 106.8, 'speed' => 0, 'ignition' => false]]);
        $this->assertSame(0, Alert::count());

        $this->ingest([['kind' => 'position', 'id' => 'c', 'plate' => 'B 1 TES', 'time' => now()->addSecond()->toIso8601String(), 'lat' => -6.51, 'lng' => 106.8, 'speed' => 50, 'ignition' => true]]);
        $this->assertSame('unit_without_login', Alert::firstOrFail()->type);
    }

    public function test_device_online_again_auto_closes_offline_alert(): void
    {
        $this->ingest([['kind' => 'health', 'id' => 'h0', 'plate' => 'B 1 TES', 'device_id' => 'D1', 'time' => now()->subHour()->toIso8601String(), 'camera_status' => 'ok']]);
        $this->artisan('monitoring:evaluate')->assertSuccessful();
        $this->assertSame('device_offline', Alert::firstOrFail()->type);

        $this->ingest([['kind' => 'position', 'id' => 'p', 'plate' => 'B 1 TES', 'device_id' => 'D1', 'time' => now()->toIso8601String(), 'lat' => -6.2, 'lng' => 106.8, 'speed' => 0, 'ignition' => false]]);
        $this->assertSame('CLOSED', Alert::where('type', 'device_offline')->firstOrFail()->status);
    }

    // ── Siklus alert ──

    public function test_branch_role_cannot_touch_other_branch_alert(): void
    {
        $other = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        $mine = Alert::create(['type' => 'sos', 'severity' => 'critical', 'title' => 'SOS', 'branch_id' => $this->branch->id, 'occurred_at' => now()->subSeconds(90), 'sla_due_at' => now()->addMinutes(3), 'status' => 'NEW']);
        $theirs = Alert::create(['type' => 'sos', 'severity' => 'critical', 'title' => 'SOS', 'branch_id' => $other->id, 'occurred_at' => now(), 'status' => 'NEW']);

        $this->actor(['dashboard.view', 'alert.handle'], 'kepala_pool', $this->branch);
        $this->postJson("/api/v1/alerts/{$theirs->id}/acknowledge")->assertNotFound(); // alert cabang lain: role cabang tak boleh
        $this->postJson("/api/v1/alerts/{$mine->id}/acknowledge")->assertOk()->assertJsonPath('status', 'ACK');
    }

    public function test_alert_lifecycle(): void
    {
        $a = Alert::create(['type' => 'sos', 'severity' => 'critical', 'title' => 'SOS', 'occurred_at' => now()->subSeconds(100), 'status' => 'NEW']);
        $this->actor();

        $r = $this->postJson("/api/v1/alerts/{$a->id}/acknowledge")->assertOk()->json();
        $this->assertSame('ACK', $r['status']);
        $this->assertGreaterThanOrEqual(100, $r['response_seconds']);
        $this->postJson("/api/v1/alerts/{$a->id}/handle", ['note' => 'driver dihubungi'])->assertOk()->assertJsonPath('status', 'HANDLING');
        $this->postJson("/api/v1/alerts/{$a->id}/close")->assertStatus(422);
        $this->postJson("/api/v1/alerts/{$a->id}/close", ['resolution' => 'aman'])->assertOk()->assertJsonPath('status', 'CLOSED');
        $this->getJson('/api/v1/alerts')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/alerts?status=closed')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_alert_dedupe_keeps_single_open_alert(): void
    {
        $svc = app(AlertService::class);
        [, $n1] = $svc->raise(['type' => 'x', 'severity' => 'low', 'title' => 't', 'dedupe_key' => 'k1']);
        [, $n2] = $svc->raise(['type' => 'x', 'severity' => 'low', 'title' => 't', 'dedupe_key' => 'k1']);

        $this->assertTrue($n1);
        $this->assertFalse($n2);
        $this->assertSame(1, Alert::count());
    }

    // ── Dashboard ──

    public function test_customer_dashboard_computes_otif_losses_laytime_eta_epod_and_complaints(): void
    {
        $s = now()->startOfMonth()->addDay()->setTime(8, 0);
        $this->trip(['id_dsd' => 1, 'started_at' => $s, 'tiba_customer_at' => $s->copy()->addHours(4), 'selesai_at' => $s->copy()->addHours(6), 'signed_at' => $s->copy()->addHours(7),
            'eta_at' => $s->copy()->addHours(4), 'delivered_at' => $s->copy()->addHours(4)->addMinutes(10), 'volume_muat_l' => 10000, 'volume_realisasi_l' => 9990, 'late_arrival' => false, 'sampai_pool_at' => $s->copy()->addHours(9)]);
        $this->trip(['id_dsd' => 2, 'started_at' => $s, 'tiba_customer_at' => $s->copy()->addHours(4), 'selesai_at' => $s->copy()->addHours(8), 'signed_at' => $s->copy()->addHours(9),
            'eta_at' => $s->copy()->addHours(4), 'delivered_at' => $s->copy()->addHours(6), 'volume_muat_l' => 10000, 'volume_realisasi_l' => 10000, 'late_arrival' => true, 'sampai_pool_at' => $s->copy()->addHours(9)]);
        CustomerComplaint::create(['customer' => 'PT Maju', 'type' => 'keterlambatan', 'reported_at' => $s, 'branch_id' => $this->branch->id]);
        $this->actor();

        $d = $this->getJson('/api/v1/dashboards/customer?period='.$s->format('Y-m'))->assertOk()->json('data');

        $this->assertSame(50, $d['kpis']['eta_accuracy_pct']);        // 1 dari 2 trip dalam ±30 menit
        $this->assertSame(50, $d['kpis']['otif_pct']);                // trip 1: tepat waktu tapi 10 L kurang (0.1% > toleransi 0.5%? tidak: lolos) → hanya trip 1 OTIF
        $this->assertEquals(1.0, $d['kpis']['epod_hours']);           // 1 jam setelah selesai bongkar
        $this->assertEquals(50.0, $d['kpis']['complaints_per_100']);  // 1 komplain / 2 trip
        $this->assertNull($d['kpis']['pod_to_invoice_days']);         // SYOP tak terjangkau di tes → null, bukan dikarang
        $this->assertEquals(3.0, $d['rows'][0]['laytime_hours']);     // rata-rata 2 jam & 4 jam
        $this->assertEquals(0.05, $d['rows'][0]['losses_pct']);       // 10 L dari 20.000 L
    }

    public function test_dashboards_return_for_all_pillars_and_scope_branch_role(): void
    {
        $this->trip();
        $this->actor(['dashboard.view'], 'kepala_pool', $this->branch);

        foreach (['monitoring', 'safety', 'fleet', 'customer'] as $pillar) {
            $this->getJson("/api/v1/dashboards/{$pillar}?branch_id=999")->assertOk()->assertJsonPath('branch_id', $this->branch->id); // dikunci ke cabang sendiri
        }
        $this->getJson('/api/v1/dashboards/tidak-ada')->assertNotFound();
    }

    public function test_monitoring_dashboard_counts_units_by_phase_and_devices(): void
    {
        Fleet::create(['plate_number' => 'B 2 TES', 'fleet_type' => 'tangki', 'branch_id' => $this->branch->id, 'status' => 'maintenance']);
        $this->ingest([['kind' => 'position', 'id' => 'p', 'device_id' => 'D1', 'plate' => 'B 1 TES', 'time' => now()->toIso8601String(), 'lat' => -6.2, 'lng' => 106.8, 'speed' => 0, 'ignition' => true]]);
        $this->actor();

        $d = $this->getJson('/api/v1/dashboards/monitoring?branch_id='.$this->branch->id)->assertOk()->json('data');

        $this->assertSame(2, $d['kpis']['operating_units']);
        $this->assertSame(1, $d['kpis']['phase']['maintenance']);
        $this->assertSame(['online' => 1, 'total' => 1], $d['devices']);
        $this->assertCount(1, $d['units']);
    }

    public function test_safety_dashboard_ranks_drivers_and_counts_fatigue_composition(): void
    {
        $this->trip(['started_at' => now()->startOfWeek()->addHours(8), 'km' => 300]);
        $this->ingest([['kind' => 'event', 'id' => 'e1', 'plate' => 'B 1 TES', 'driver_id' => 77, 'code' => 'dms_fatigue_l2', 'time' => now()->startOfWeek()->addHours(9)->toIso8601String()]]);
        DriverScoreEvent::query()->update(['review_status' => 'VALID']);
        $this->actor();

        $d = $this->getJson('/api/v1/dashboards/safety?date='.now()->toDateString())->assertOk()->json('data');

        $this->assertSame(1, $d['kpis']['drivers']);
        $this->assertSame(1, $d['kpis']['fatigue_events']);
        $this->assertEquals(90.0, $d['top'][0]['score']);   // 100 − 10 poin ÷ 300 km × 100 × skala 3
        $this->assertSame('kantuk', $d['composition'][0]['key']);
    }

    // ── Data master & pengaturan ──

    public function test_complaint_links_to_trip_and_coaching_defaults_14_days(): void
    {
        $this->trip();
        $this->actor();

        $c = $this->postJson('/api/v1/complaints', ['customer' => 'PT Maju', 'no_spj' => 'SPJ-900', 'type' => 'perilaku_driver'])->assertCreated()->json();
        $this->assertSame(900, (int) $c['id_dsd']);
        $this->assertSame(77, (int) $c['syop_driver_id']);
        $this->postJson("/api/v1/complaints/{$c['id']}/close", ['resolution' => 'sudah dibina'])->assertOk()->assertJsonPath('status', 'closed');

        $k = $this->postJson('/api/v1/coachings', ['syop_driver_id' => 77, 'reason' => 'Skor grade D'])->assertCreated()->json();
        $this->assertSame(now()->addDays(14)->toDateString(), substr($k['due_date'], 0, 10));
        $this->postJson("/api/v1/coachings/{$k['id']}/complete", ['result' => 'selesai'])->assertOk()->assertJsonPath('status', 'DONE');
    }

    public function test_settings_geofence_and_permissions(): void
    {
        $this->actor();
        $this->putJson('/api/v1/monitoring/settings', ['targets' => ['eta_accuracy_pct' => 90]])->assertOk()->assertJsonPath('data.targets.eta_accuracy_pct', 90);
        $this->putJson('/api/v1/monitoring/settings', ['targets' => ['eta_accuracy_pct' => -1]])->assertStatus(422);

        $g = $this->postJson('/api/v1/monitoring/geofences', ['name' => 'Pool JKT', 'type' => 'pool', 'latitude' => -6.2, 'longitude' => 106.8, 'radius_m' => 400, 'active' => true])->assertCreated()->json();
        $this->getJson('/api/v1/monitoring/geofences')->assertOk()->assertJsonCount(1, 'data');
        $this->deleteJson("/api/v1/monitoring/geofences/{$g['id']}")->assertOk();

        $this->actor(['dashboard.view'], 'viewer_saja');
        $this->putJson('/api/v1/monitoring/settings', [])->assertForbidden();
        $this->postJson('/api/v1/alerts/1/acknowledge')->assertForbidden();
    }

    public function test_live_camera_stream_needs_permission_and_vendor_config(): void
    {
        $this->actor(['dashboard.view'], 'tanpa_kamera');
        $this->getJson('/api/v1/monitoring/live-stream?plate='.urlencode('B 1 TES'))->assertForbidden();

        $this->actor(['camera.live'], 'operator');
        $this->getJson('/api/v1/monitoring/live-stream')->assertStatus(422);

        // Belum ada perangkat → jelas "belum terhubung", bukan stream palsu.
        $this->getJson('/api/v1/monitoring/live-stream?plate='.urlencode('B 1 TES'))->assertOk()
            ->assertJsonPath('data.available', false)->assertJsonPath('data.reason', 'no_device')->assertJsonPath('data.demo', false);

        // Perangkat ada, vendor belum diisi URL live → not_configured.
        TelematicsDevice::create(['vendor' => 'generic', 'device_id' => 'DEV9', 'plate' => 'B 1 TES']);
        $this->getJson('/api/v1/monitoring/live-stream?plate='.urlencode('B 1 TES'))->assertJsonPath('data.reason', 'not_configured');

        // Template URL diisi → 2 kanal (jalan + pengemudi) dengan ID perangkat terisi.
        config(['telematics.vendors.generic.live_url_template' => 'https://vendor.test/live/{device_id}/{channel}.m3u8']);
        $this->getJson('/api/v1/monitoring/live-stream?plate='.urlencode('B 1 TES'))->assertOk()
            ->assertJsonPath('data.available', true)->assertJsonPath('data.demo', false)
            ->assertJsonPath('data.streams.1.url', 'https://vendor.test/live/DEV9/2.m3u8')->assertJsonPath('data.streams.1.label', 'Kamera pengemudi (DMS)');
    }

    public function test_live_camera_demo_only_in_simulation_and_branch_scoped(): void
    {
        $other = Branch::create(['code' => 'SMD', 'name' => 'Samarinda']);
        $this->actor(['camera.live'], 'op_smd', $other);
        $this->getJson('/api/v1/monitoring/live-stream?plate='.urlencode('B 1 TES'))->assertForbidden();

        // Role pusat yang punya cabang asal (mis. logistik_ho) tetap boleh melihat unit cabang lain.
        $this->actor(['camera.live', 'intercom.talk'], 'logistik_ho', $other);
        $this->getJson('/api/v1/monitoring/live-stream?plate='.urlencode('B 1 TES'))->assertOk();
        $this->getJson('/api/v1/monitoring/intercom?plate='.urlencode('B 1 TES'))->assertOk();

        $this->actor(['camera.live'], 'op_jkt', $this->branch);
        $this->getJson('/api/v1/monitoring/live-stream?plate='.urlencode('B 1 TES'))->assertJsonPath('data.available', false);

        app(SettingsService::class)->set('simulation', true);
        $this->getJson('/api/v1/monitoring/live-stream?plate='.urlencode('B 1 TES'))->assertJsonPath('data.available', true)->assertJsonPath('data.demo', true);
    }

    public function test_pod_to_invoice_days_uses_syop_invoice_dates(): void
    {
        $s = now()->startOfMonth()->addDay()->setTime(8, 0);
        $this->trip(['id_dsd' => 11, 'started_at' => $s, 'selesai_at' => $s->copy()->addHours(6), 'delivered_at' => $s->copy()->addHours(6)]);
        $this->trip(['id_dsd' => 12, 'started_at' => $s, 'selesai_at' => $s->copy()->addHours(6), 'delivered_at' => $s->copy()->addHours(6)]);
        $this->trip(['id_dsd' => 13, 'started_at' => $s, 'selesai_at' => $s->copy()->addHours(6), 'delivered_at' => $s->copy()->addHours(6)]); // belum ditagih

        $syop = \Mockery::mock(SyopDataProviderInterface::class);
        $syop->shouldReceive('getInvoiceByDsd')->once()->andReturn([
            11 => ['no_invoice' => 'INV-1', 'tgl_invoice' => $s->copy()->addDays(2)->toDateString(), 'is_lunas' => false],
            12 => ['no_invoice' => 'INV-2', 'tgl_invoice' => $s->copy()->addDays(4)->toDateString(), 'is_lunas' => true],
        ]);
        $this->app->instance(SyopDataProviderInterface::class, $syop);
        $this->actor();

        $d = $this->getJson('/api/v1/dashboards/customer?period='.$s->format('Y-m'))->assertOk()->json('data');
        $this->assertEquals(3.0, $d['kpis']['pod_to_invoice_days']); // rata-rata 2 & 4 hari; trip 13 belum ditagih tidak dihitung
    }

    public function test_route_master_suggestions_crud_and_fuel_baseline_per_route(): void
    {
        $s = now()->startOfMonth()->addDay()->setTime(8, 0);
        foreach ([200, 210, 190, 205] as $i => $km) {
            $this->trip(['id_dsd' => 700 + $i, 'origin' => 'Terminal A', 'destination' => 'PT Maju', 'km' => $km, 'started_at' => $s->copy()->addHours($i)]);
        }
        $this->trip(['id_dsd' => 799, 'origin' => 'Terminal B', 'destination' => 'PT Lain', 'km' => 50]); // hanya 1 trip → bukan saran
        $this->actor();

        $sug = $this->getJson('/api/v1/monitoring/routes/suggestions')->assertOk()->json('data');
        $this->assertCount(1, $sug);
        $this->assertSame(202.5, $sug[0]['std_km']); // median 200 & 205

        $r = $this->postJson('/api/v1/monitoring/routes', ['origin' => 'Terminal A', 'destination' => 'pt maju', 'std_km' => 200, 'tolerance_pct' => 20, 'baseline_kml' => 3.2])->assertCreated()->json();
        $this->assertSame('Terminal A → pt maju', $r['name']);
        $this->postJson('/api/v1/monitoring/routes', ['origin' => 'terminal  a', 'destination' => 'PT Maju', 'std_km' => 100])->assertStatus(422); // duplikat
        $this->getJson('/api/v1/monitoring/routes/suggestions')->assertJsonCount(0, 'data');
        $this->assertSame(4, TripFact::whereNotNull('route_id')->count()); // trip lama ikut terhubung

        $this->getJson('/api/v1/monitoring/routes')->assertOk()->assertJsonPath('data.0.trips', 4);
        $this->putJson("/api/v1/monitoring/routes/{$r['id']}", ['origin' => 'Terminal A', 'destination' => 'PT Maju', 'std_km' => 150, 'tolerance_pct' => 20])->assertOk();
        // std 150, toleransi 20% → 190/200/205/210 semuanya menyimpang
        $d = $this->getJson('/api/v1/dashboards/fleet?period='.$s->format('Y-m'))->assertOk()->json('data.route_deviation');
        $this->assertSame(4, $d['count']);
        $this->assertSame(4, $d['trips_on_route']);

        $this->deleteJson("/api/v1/monitoring/routes/{$r['id']}")->assertOk();
        $this->assertSame(0, TripFact::whereNotNull('route_id')->count());
    }

    public function test_wo_causes_prefer_structured_failure_category_over_keyword_guess(): void
    {
        $u = $this->actor();
        $fleet = Fleet::first();
        $base = ['type' => 'perbaikan', 'maintenance_nature' => 'corrective', 'priority' => 'low', 'fleet_id' => $fleet->id, 'requested_by' => $u->id, 'description' => 'x', 'status' => 'submitted'];
        Request::create($base + ['request_no' => 'R-1', 'diagnosis' => 'ban bocor', 'failure_category' => 'rem']); // dipilih manusia: Rem
        Request::create($base + ['request_no' => 'R-2', 'diagnosis' => 'ban bocor']);                                // lama: ditebak → Ban

        $causes = collect($this->getJson('/api/v1/dashboards/fleet?period='.now()->format('Y-m'))->assertOk()->json('data.wo_causes'))->pluck('count', 'cause');
        $this->assertSame(1, $causes['Rem']);
        $this->assertSame(1, $causes['Ban']);
    }

    public function test_critical_alerts_notify_telegram_and_whatsapp_with_threshold_branch_override_and_sla_escalation(): void
    {
        config(['alert_notify.telegram.bot_token' => 'TOK', 'alert_notify.whatsapp.url' => 'https://wa.test/send', 'alert_notify.whatsapp.token' => 'WAK']);
        $this->actor();
        $settings = app(SettingsService::class);
        $alerts = app(AlertService::class);

        // Default: mati → tidak ada panggilan keluar.
        $alerts->raise(['type' => 'sos', 'severity' => 'critical', 'title' => 'SOS 1', 'plate' => 'B 1 TES']);
        Http::assertNothingSent();

        $this->putJson('/api/v1/monitoring/settings', ['notify' => ['enabled' => true, 'min_severity' => 'critical', 'telegram_chat_id' => '-100', 'whatsapp_numbers' => ['08111'],
            'by_branch' => [(string) $this->branch->id => ['telegram_chat_id' => '-200', 'whatsapp_numbers' => []]]]])->assertOk();

        // Di bawah ambang → tidak dikirim.
        $alerts->raise(['type' => 'eta_late', 'severity' => 'high', 'title' => 'ETA', 'plate' => 'B 1 TES']);
        Http::assertNothingSent();

        // Kritis → Telegram memakai chat cabang (-200, menggantikan umum); cabang tanpa nomor WhatsApp sendiri memakai nomor umum.
        [$a] = $alerts->raise(['type' => 'sos', 'severity' => 'critical', 'title' => 'SOS 2', 'plate' => 'B 1 TES', 'branch_id' => $this->branch->id]);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.telegram.org/botTOK/sendMessage') && $r['chat_id'] === '-200' && str_contains($r['text'], 'SOS 2'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'wa.test'));
        $this->assertNotNull($a->fresh()->notified_at);

        // Mode simulasi tidak pernah mengirim.
        Http::fake();
        $settings->set('simulation', true);
        $alerts->raise(['type' => 'sos', 'severity' => 'critical', 'title' => 'SIM', 'plate' => 'B 1 TES']);
        Http::assertNothingSent();
        $settings->set('simulation', false);

        // Eskalasi SLA: kritis tanpa branch (umum) belum diakui & lewat batas → kirim sekali (Telegram + WhatsApp).
        [$b] = $alerts->raise(['type' => 'sos', 'severity' => 'critical', 'title' => 'SOS 3', 'plate' => 'B 1 TES', 'occurred_at' => now()->subMinutes(30)]);
        Http::fake();
        $this->artisan('monitoring:evaluate')->assertSuccessful();
        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.telegram.org') && str_contains($r['text'], 'SLA TERLEWAT'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'wa.test'));
        $this->assertNotNull($b->fresh()->escalated_at);
        $sent = count(Http::recorded());
        $this->artisan('monitoring:evaluate')->assertSuccessful();
        Http::assertSentCount($sent); // tidak mengirim ulang untuk alert yang sudah dieskalasi
    }

    public function test_intercom_voice_and_talk_need_permission_are_logged_and_use_vendor_only_when_configured(): void
    {
        $this->actor(['dashboard.view'], 'tanpa_intercom');
        $this->getJson('/api/v1/monitoring/intercom?plate='.urlencode('B 1 TES'))->assertForbidden();

        $u = $this->actor(['intercom.talk'], 'operator');
        // Belum ada perangkat → tidak tersedia, dan pesan suara tidak mengarang keberhasilan.
        $this->getJson('/api/v1/monitoring/intercom?plate='.urlencode('B 1 TES'))->assertOk()->assertJsonPath('data.voice_available', false)->assertJsonPath('data.talk_available', false)->assertJsonPath('data.reason', 'no_device');
        $this->postJson('/api/v1/monitoring/intercom/voice', ['plate' => 'B 1 TES', 'text' => 'Harap berhenti dan istirahat.'])->assertStatus(422)->assertJsonPath('data.result', 'unavailable');

        TelematicsDevice::create(['vendor' => 'generic', 'device_id' => 'DEV9', 'plate' => 'B 1 TES']);
        config(['telematics.vendors.generic.base_url' => 'https://vendor.test/api', 'telematics.vendors.generic.token' => 'T', 'telematics.vendors.generic.voice_enabled' => true,
            'telematics.vendors.generic.intercom_url_template' => 'wss://vendor.test/intercom/{device_id}']);
        Http::swap(new Factory); // buang Http::fake() global dari setUp (stub pertama selalu menang)
        Http::fake(['vendor.test/*' => Http::sequence()->push([], 200)->push([], 500)]); // 1× sukses lalu 1× gagal

        $info = $this->getJson('/api/v1/monitoring/intercom?plate='.urlencode('B 1 TES'))->assertOk()->json('data');
        $this->assertTrue($info['voice_available']);
        $this->assertSame('wss://vendor.test/intercom/DEV9', $info['talk']['url']);
        $this->assertCount(5, $info['presets']);

        $this->postJson('/api/v1/monitoring/intercom/voice', ['plate' => 'B 1 TES', 'text' => 'Harap berhenti dan istirahat.'])->assertOk()->assertJsonPath('data.result', 'sent');
        Http::assertSent(fn ($r) => $r->url() === 'https://vendor.test/api/devices/DEV9/voice' && $r['text'] === 'Harap berhenti dan istirahat.' && $r->hasHeader('Authorization', 'Bearer T'));
        $this->postJson('/api/v1/monitoring/intercom/voice', ['plate' => 'B 1 TES', 'text' => 'x'])->assertStatus(422); // terlalu pendek

        $this->postJson('/api/v1/monitoring/intercom/voice', ['plate' => 'B 1 TES', 'text' => 'Harap kurangi kecepatan.'])->assertStatus(502);

        $this->postJson('/api/v1/monitoring/intercom/talk-log', ['plate' => 'B 1 TES', 'seconds' => 12])->assertOk();
        $this->assertSame(['sent', 'failed', 'sent', 'unavailable'], IntercomLog::orderByDesc('id')->pluck('result')->all());
        $this->assertSame($u->id, IntercomLog::first()->user_id);

        // Mode simulasi: tidak menyentuh vendor sama sekali.
        app(SettingsService::class)->set('simulation', true);
        Http::fake();
        $this->postJson('/api/v1/monitoring/intercom/voice', ['plate' => 'B 1 TES', 'text' => 'Harap kurangi kecepatan.'])->assertOk()->assertJsonPath('data.result', 'demo');
        Http::assertNothingSent();
    }
}
