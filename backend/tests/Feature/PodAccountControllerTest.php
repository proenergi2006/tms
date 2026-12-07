<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\Driver;
use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * /api/v1/pod-accounts — proxy ke OSPOD (repo terpisah, lihat
 * App\Modules\PodAccount\Services\PodAccountService) untuk manajemen akun
 * login driver (pod_drivers). Pola sama dengan ShipmentControllerTest
 * (branch-scoping via cross-reference syop_driver_id -> Driver lokal TMS).
 */
class PodAccountControllerTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsRole(string $roleName, ?Branch $branch = null, array $permissions = ['pod-account.view', 'pod-account.manage']): User
    {
        $role = Role::create(['name' => $roleName]);

        foreach ($permissions as $name) {
            $permission = Permission::firstOrCreate(['name' => $name]);
            $role->permissions()->attach($permission);
        }

        $user = User::factory()->create([
            'role_id' => $role->id,
            'branch_id' => $branch?->id,
        ]);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    private function configureOspod(): void
    {
        config([
            'services.ospod.base_url' => 'http://ospod.test/api',
            'services.ospod.tms_api_key' => 'fake-key',
        ]);
    }

    public function test_index_rejects_user_without_permission(): void
    {
        $this->actingAsRole('driver_tanpa_izin', permissions: []);

        $this->getJson('/api/v1/pod-accounts')->assertForbidden();
    }

    public function test_index_returns_data_from_ospod(): void
    {
        $this->configureOspod();
        Http::fake([
            '*/tms/drivers' => Http::response([
                ['id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => true, 'is_locked' => false],
            ], 200),
        ]);
        $this->actingAsRole('logistik_ho');

        $response = $this->getJson('/api/v1/pod-accounts');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.nama', 'BAMBANG');
    }

    public function test_index_returns_502_when_ospod_unreachable(): void
    {
        $this->configureOspod();
        Http::fake(['*/tms/drivers' => Http::response(null, 500)]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/pod-accounts')->assertStatus(502);
    }

    public function test_store_rejects_user_without_manage_permission(): void
    {
        $this->actingAsRole('sa', permissions: ['pod-account.view']);

        $this->postJson('/api/v1/pod-accounts', [
            'driver_id' => 1,
            'no_telepon' => '081111111111',
            'pin' => '123456',
        ])->assertForbidden();
    }

    public function test_store_provisions_account_for_local_driver(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $driver = Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/drivers' => Http::response([
                'id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => true, 'is_locked' => false,
            ], 201),
        ]);
        $this->actingAsRole('admin_it_ga');

        $response = $this->postJson('/api/v1/pod-accounts', [
            'driver_id' => $driver->id,
            'no_telepon' => '081111111111',
            'pin' => '123456',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('nama', 'BAMBANG');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/tms/drivers')
                && $request['syop_driver_id'] === 691
                && $request['nama'] === 'BAMBANG'
                && $request['no_telepon'] === '081111111111'
                && $request['pin'] === '123456';
        });
    }

    public function test_store_writes_audit_log_without_leaking_pin(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $driver = Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/drivers' => Http::response([
                'id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => true, 'is_locked' => false,
            ], 201),
        ]);
        $user = $this->actingAsRole('admin_it_ga');

        $this->postJson('/api/v1/pod-accounts', [
            'driver_id' => $driver->id,
            'no_telepon' => '081111111111',
            'pin' => '123456',
        ])->assertCreated();

        $log = AuditLog::where('entity_type', 'pod_account')->where('entity_id', 1)->firstOrFail();
        $this->assertSame($user->id, $log->actor_id);
        $this->assertSame('pod_account.provision', $log->action);
        $this->assertNull($log->before_data);
        $this->assertStringNotContainsString('123456', json_encode($log->after_data));
    }

    public function test_store_returns_404_when_local_driver_not_found(): void
    {
        $this->configureOspod();
        $this->actingAsRole('admin_it_ga');

        $response = $this->postJson('/api/v1/pod-accounts', [
            'driver_id' => 999999,
            'no_telepon' => '081111111111',
            'pin' => '123456',
        ]);

        $response->assertNotFound();
    }

    public function test_store_returns_422_when_driver_not_synced_from_syop(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $driver = Driver::create(['syop_driver_id' => null, 'name' => 'BELUM SYNC', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        $this->actingAsRole('admin_it_ga');

        $response = $this->postJson('/api/v1/pod-accounts', [
            'driver_id' => $driver->id,
            'no_telepon' => '081111111111',
            'pin' => '123456',
        ]);

        $response->assertStatus(422);
    }

    public function test_store_rejects_branch_scoped_role_provisioning_driver_of_other_branch(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        $driver = Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        // tim_logistik BUKAN role global — branch-scoped ke Surabaya.
        $this->actingAsRole('tim_logistik', $surabaya);

        $response = $this->postJson('/api/v1/pod-accounts', [
            'driver_id' => $driver->id,
            'no_telepon' => '081111111111',
            'pin' => '123456',
        ]);

        $response->assertForbidden();
    }

    public function test_store_allows_branch_scoped_role_provisioning_driver_of_own_branch(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $driver = Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/drivers' => Http::response([
                'id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => true, 'is_locked' => false,
            ], 201),
        ]);
        $this->actingAsRole('tim_logistik', $jakarta);

        $response = $this->postJson('/api/v1/pod-accounts', [
            'driver_id' => $driver->id,
            'no_telepon' => '081111111111',
            'pin' => '123456',
        ]);

        $response->assertCreated();
    }

    public function test_reset_pin_forwards_to_ospod(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/drivers/1' => Http::response([
                'id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => true, 'is_locked' => false,
            ], 200),
            '*/tms/drivers/1/reset-pin' => Http::response([
                'id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => true, 'is_locked' => false, 'failed_pin_attempts' => 0,
            ], 200),
        ]);
        $this->actingAsRole('admin_it_ga');

        $response = $this->postJson('/api/v1/pod-accounts/1/reset-pin', ['pin' => '999999']);

        $response->assertOk();
        $response->assertJsonPath('failed_pin_attempts', 0);

        $log = AuditLog::where('entity_type', 'pod_account')->where('entity_id', 1)->firstOrFail();
        $this->assertSame('pod_account.reset_pin', $log->action);
        $this->assertNull($log->before_data);
        $this->assertNull($log->after_data);
        $this->assertStringNotContainsString('999999', json_encode($log->toArray()));
    }

    public function test_reset_pin_does_not_write_audit_log_when_blocked_by_branch_scope(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/drivers/1' => Http::response([
                'id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => true, 'is_locked' => false,
            ], 200),
        ]);
        $this->actingAsRole('tim_logistik', $surabaya);

        $this->postJson('/api/v1/pod-accounts/1/reset-pin', ['pin' => '999999'])->assertNotFound();

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_reset_pin_returns_404_for_account_of_other_branch(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/drivers/1' => Http::response([
                'id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => true, 'is_locked' => false,
            ], 200),
        ]);
        $this->actingAsRole('tim_logistik', $surabaya);

        $response = $this->postJson('/api/v1/pod-accounts/1/reset-pin', ['pin' => '999999']);

        $response->assertNotFound();
        // Reset PIN TIDAK PERNAH dikirim ke OSPOD karena diblokir sebelum request.
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'reset-pin'));
    }

    public function test_unlock_forwards_to_ospod(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/drivers/1' => Http::response([
                'id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => true, 'is_locked' => true, 'failed_pin_attempts' => 5,
            ], 200),
            '*/tms/drivers/1/unlock' => Http::response([
                'id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => true, 'is_locked' => false,
            ], 200),
        ]);
        $this->actingAsRole('admin_it_ga');

        $response = $this->postJson('/api/v1/pod-accounts/1/unlock');

        $response->assertOk();
        $response->assertJsonPath('is_locked', false);

        $log = AuditLog::where('entity_type', 'pod_account')->where('entity_id', 1)->firstOrFail();
        $this->assertSame('pod_account.unlock', $log->action);
        $this->assertSame(['failed_pin_attempts' => 5, 'is_locked' => true], $log->before_data);
        $this->assertSame(['failed_pin_attempts' => 0, 'is_locked' => false], $log->after_data);
    }

    public function test_update_toggles_active_status(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/drivers/1' => Http::sequence()
                ->push(['id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => true, 'is_locked' => false], 200)
                ->push(['id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => false, 'is_locked' => false], 200),
        ]);
        $this->actingAsRole('admin_it_ga');

        $response = $this->patchJson('/api/v1/pod-accounts/1', ['is_active' => false]);

        $response->assertOk();
        $response->assertJsonPath('is_active', false);

        $log = AuditLog::where('entity_type', 'pod_account')->where('entity_id', 1)->firstOrFail();
        $this->assertSame('pod_account.update', $log->action);
        $this->assertSame(['no_telepon' => '081111111111', 'is_active' => true], $log->before_data);
        $this->assertSame(['is_active' => false], $log->after_data);
    }

    // -- GET /pod-accounts/{id}/behavior-summary --

    public function test_behavior_summary_only_requires_view_permission(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/drivers/1' => Http::response([
                'id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => true, 'is_locked' => false,
            ], 200),
            '*/tms/drivers/1/behavior-summary*' => Http::response([
                'syop_driver_id' => 691, 'nama' => 'BAMBANG',
                'period' => ['from' => '2026-09-01', 'to' => '2026-09-30'],
                'total_shipments' => 3, 'total_driving_minutes' => 540,
                'excessive_stop_count' => 1, 'harsh_driving_event_count' => 2,
                'speeding_episode_count' => 0, 'insufficient_rest_shift_count' => 1,
                'night_driving_shipment_count' => 0,
            ], 200),
        ]);
        // sa punya pod-account.view TAPI BUKAN pod-account.manage — rekap
        // adalah read-only, sengaja tidak digerbang permission manage.
        $this->actingAsRole('sa', permissions: ['pod-account.view']);

        $response = $this->getJson('/api/v1/pod-accounts/1/behavior-summary');

        $response->assertOk();
        $response->assertJsonPath('total_shipments', 3);
        $response->assertJsonPath('harsh_driving_event_count', 2);
    }

    public function test_behavior_summary_rejects_user_without_view_permission(): void
    {
        $this->actingAsRole('driver_tanpa_izin', permissions: []);

        $this->getJson('/api/v1/pod-accounts/1/behavior-summary')->assertForbidden();
    }

    public function test_behavior_summary_forwards_date_range_query_params(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/drivers/1' => Http::response([
                'id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => true, 'is_locked' => false,
            ], 200),
            '*/tms/drivers/1/behavior-summary*' => Http::response(['total_shipments' => 0], 200),
        ]);
        $this->actingAsRole('sa', permissions: ['pod-account.view']);

        $this->getJson('/api/v1/pod-accounts/1/behavior-summary?date_from=2026-08-01&date_to=2026-08-31')->assertOk();

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'behavior-summary')
                && str_contains($request->url(), 'date_from=2026-08-01')
                && str_contains($request->url(), 'date_to=2026-08-31');
        });
    }

    public function test_behavior_summary_returns_404_for_account_of_other_branch(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/drivers/1' => Http::response([
                'id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111', 'is_active' => true, 'is_locked' => false,
            ], 200),
        ]);
        $this->actingAsRole('tim_logistik', $surabaya, permissions: ['pod-account.view']);

        $this->getJson('/api/v1/pod-accounts/1/behavior-summary')->assertNotFound();
    }

    // -- GET /pod-accounts/behavior-summary (lintas driver) --

    public function test_fleet_behavior_summary_returns_data_from_ospod(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/behavior-summary*' => Http::response([
                'period' => ['from' => '2026-09-01', 'to' => '2026-09-30'],
                'data' => [
                    ['id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'incident_count' => 3, 'total_shipments' => 5],
                ],
            ], 200),
        ]);
        $this->actingAsRole('sa', permissions: ['pod-account.view']);

        $response = $this->getJson('/api/v1/pod-accounts/behavior-summary');

        $response->assertOk();
        $response->assertJsonPath('data.0.nama', 'BAMBANG');
        $response->assertJsonPath('data.0.branch.code', 'JKT');
    }

    public function test_fleet_behavior_summary_filters_out_other_branches_for_branch_scoped_role(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/behavior-summary*' => Http::response([
                'period' => ['from' => '2026-09-01', 'to' => '2026-09-30'],
                'data' => [
                    ['id' => 1, 'syop_driver_id' => 691, 'nama' => 'BAMBANG', 'incident_count' => 3],
                ],
            ], 200),
        ]);
        $this->actingAsRole('tim_logistik', $surabaya, permissions: ['pod-account.view']);

        $response = $this->getJson('/api/v1/pod-accounts/behavior-summary');

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
    }

    public function test_fleet_behavior_summary_rejects_user_without_view_permission(): void
    {
        $this->actingAsRole('driver_tanpa_izin', permissions: []);

        $this->getJson('/api/v1/pod-accounts/behavior-summary')->assertForbidden();
    }
}
