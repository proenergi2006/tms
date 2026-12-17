<?php

namespace Tests\Feature;

use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use App\Models\User;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\MasterData\Models\Branch;
use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Services\McEasyDashboardService;
use App\Modules\Monitoring\Services\McEasyGeofenceService;
use App\Modules\Monitoring\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Tutup alert massal, ringkasan harian, geofence McEasy, dan standar BBM per jenis kendaraan. */
class ControlTowerExtrasTest extends TestCase
{
    use RefreshDatabase;

    private function actor(string $role = 'logistik_ho', ?Branch $branch = null): User
    {
        $r = Role::create(['name' => $role]);
        foreach (['dashboard.view', 'alert.handle'] as $p) {
            $r->permissions()->attach(Permission::firstOrCreate(['name' => $p]));
        }
        $u = User::factory()->create(['role_id' => $r->id, 'branch_id' => $branch?->id]);
        $this->actingAs($u, 'sanctum');

        return $u;
    }

    private function alert(array $o = []): Alert
    {
        return Alert::create($o + ['type' => 'speeding', 'severity' => 'medium', 'title' => 'Ngebut', 'occurred_at' => now(), 'status' => 'NEW']);
    }

    public function test_bulk_close_closes_only_open_alerts_in_scope(): void
    {
        $mine = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $other = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        $this->actor('kepala_pool', $mine);
        $a = $this->alert(['branch_id' => $mine->id]);
        $b = $this->alert(['branch_id' => $mine->id]);
        $closed = $this->alert(['branch_id' => $mine->id, 'status' => 'CLOSED']);
        $foreign = $this->alert(['branch_id' => $other->id]);

        $res = $this->postJson('/api/v1/alerts/bulk-close', ['ids' => [$a->id, $b->id, $closed->id, $foreign->id], 'resolution' => 'Salah deteksi'])->assertOk();

        $this->assertSame(2, $res->json('data.closed'));
        $this->assertSame('CLOSED', $a->fresh()->status);
        $this->assertSame('Salah deteksi', $b->fresh()->resolution);
        $this->assertSame('NEW', $foreign->fresh()->status);
        $this->postJson('/api/v1/alerts/bulk-close', ['ids' => [$a->id]])->assertUnprocessable();
    }

    public function test_daily_summary_counts_today_alerts(): void
    {
        $this->actor();
        $this->alert(['severity' => 'critical', 'type' => 'sos', 'title' => 'SOS dari driver', 'plate' => 'B 1 TES']);
        $this->alert(['severity' => 'critical', 'type' => 'gps_removal_high', 'title' => 'GPS dicabut']);
        $this->alert(['severity' => 'high', 'type' => 'device_offline', 'title' => 'Offline']);
        $this->alert(['severity' => 'low', 'status' => 'CLOSED']);
        $this->alert(['occurred_at' => now()->subDays(3)]);

        $d = $this->getJson('/api/v1/monitoring/daily-summary')->assertOk()->json('data');

        $this->assertSame(4, $d['total']);
        $this->assertSame(3, $d['open']);
        $this->assertSame(2, $d['by_severity']['critical']);
        $this->assertSame(1, $d['sos']);
        $this->assertSame(1, $d['gps_security']);
        $this->assertSame(1, $d['offline_open']);
        $this->assertCount(2, $d['critical']);
    }

    public function test_geofence_parser_reads_common_shapes_and_skips_unknown(): void
    {
        $svc = app(McEasyGeofenceService::class);

        $this->assertSame(['type' => 'circle', 'lat' => -6.1, 'lng' => 106.9, 'radius_m' => 150.0], $svc->shape(['circData' => '{"lat":-6.1,"lng":106.9,"radius":150}']));
        $this->assertSame(['type' => 'circle', 'lat' => -6.1, 'lng' => 106.9, 'radius_m' => 200.0], $svc->shape(['circData' => '-6.1,106.9,200']));
        $poly = $svc->shape(['polyData' => '[[106.9,-6.1],[107.0,-6.1],[107.0,-6.2]]']);
        $this->assertSame('polygon', $poly['type']);
        $this->assertSame([-6.1, 106.9], $poly['points'][0]); // (lng,lat) dibalik jadi (lat,lng)
        $this->assertSame(3, count($svc->shape(['polyData' => 'POLYGON((106.9 -6.1, 107.0 -6.1, 107.0 -6.2, 106.9 -6.1))'])['points']) - 1);
        $this->assertNull($svc->shape(['circData' => '', 'polyData' => 'bukan koordinat']));
    }

    public function test_geofence_endpoint_returns_items(): void
    {
        Cache::flush();
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.base_url' => 'https://mceasy.test/v1']);
        Http::fake(['*/geofences' => Http::response(['data' => [
            ['geofenceId' => 5, 'fenceName' => 'Pool Cakung', 'circData' => '-6.1,106.9,300'],
            ['geofenceId' => 6, 'fenceName' => 'Rusak', 'polyData' => 'x'],
        ]])]);
        $this->actor();

        $d = $this->getJson('/api/v1/monitoring/mceasy/geofences')->assertOk()->json('data');

        $this->assertCount(1, $d['items']);
        $this->assertSame('Pool Cakung', $d['items'][0]['name']);
        $this->assertSame(1, $d['skipped']);
    }

    public function test_fuel_standard_follows_vehicle_type_setting(): void
    {
        Cache::flush();
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.plates' => 'B 1 TES,B 2 TES']);
        Http::fake([
            '*/vehicles/statuses' => Http::response(['data' => [
                ['vehicleId' => 11, 'licensePlate' => 'B 1 TES', 'lastPacket' => now()->toIso8601String()],
                ['vehicleId' => 12, 'licensePlate' => 'B 2 TES', 'lastPacket' => now()->toIso8601String()],
            ]]),
            '*/trips*' => Http::response(['data' => ['totalMovingTripDistance' => 300.0, 'totalMovingTripDuration' => '05:00:00', 'summaryTrips' => []]]),
        ]);
        $branch = Branch::create(['code' => 'BBM', 'name' => 'Cabang BBM']);
        Fleet::create(['plate_number' => 'B 1 TES', 'fleet_type' => 'tangki', 'branch_id' => $branch->id, 'status' => 'aktif', 'brand' => 'UD', 'model' => 'CWE280']);
        Fleet::create(['plate_number' => 'B 2 TES', 'fleet_type' => 'tangki', 'branch_id' => $branch->id, 'status' => 'aktif', 'brand' => 'HINO', 'model' => '500']);
        app(SettingsService::class)->set('mceasy_fuel_kml_by_type', ['UD/CWE280' => 2.0]);
        $to = now('Asia/Jakarta');

        $d = app(McEasyDashboardService::class)->fuel(User::factory()->make(['id' => 1, 'branch_id' => null]), null, $to->copy()->subDays(2)->startOfDay(), $to);

        $rows = collect($d['rows'])->keyBy('plate');
        $this->assertEquals(150, $rows['B 1 TES']['standard']); // 300 km / 2.0
        $this->assertEquals(100, $rows['B 2 TES']['standard']); // 300 km / 3 (bawaan)
        $this->assertEquals(250, $d['summary']['standard_liters']);
        $this->assertEquals(2.0, $d['standard']['by_type']['UD/CWE280']);
    }
}
