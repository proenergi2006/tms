<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Modules\MasterData\Models\Role;
use App\Services\NotificationService;
use App\Support\NewModuleAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class NewModuleAccessTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $name): User
    {
        $role = Role::firstOrCreate(['name' => $name]);
        $this->seed(RolePermissionSeeder::class);

        return User::factory()->create(['role_id' => $role->id]);
    }

    public function test_only_it_roles_get_new_module_permissions_while_restricted(): void
    {
        config(['features.new_modules_it_only' => true]);
        $logistik = $this->userWithRole('tim_logistik');
        $it = $this->userWithRole('admin_it_ga');

        foreach (NewModuleAccess::PERMISSIONS as $permission) {
            $this->assertFalse($logistik->hasPermission($permission), $permission);
            $this->assertTrue($it->hasPermission($permission), $permission);
        }
        $this->assertEmpty(array_intersect($logistik->permissionNames(), NewModuleAccess::PERMISSIONS));
        $this->assertContains('master-data.view', $logistik->permissionNames());

        $this->actingAs($logistik)->getJson('/api/v1/shipments')->assertForbidden();
        $this->actingAs($logistik)->getJson('/api/v1/reports/sla')->assertForbidden();
    }

    public function test_roles_keep_their_permissions_when_switch_is_off(): void
    {
        config(['features.new_modules_it_only' => false]);

        $this->assertTrue($this->userWithRole('tim_logistik')->hasPermission('shipment.view'));
    }

    public function test_pod_notifications_go_to_it_while_restricted(): void
    {
        Mail::fake();
        config(['features.new_modules_it_only' => true]);
        $this->userWithRole('tim_logistik');
        $it = $this->userWithRole('admin_it_ga');

        app(NotificationService::class)->notifyRoleOncePerWindow('tim_logistik', 'pod_sos_alert', 'SOS #1', 'SOS #1', 1);

        $this->assertSame([$it->id], Notification::pluck('user_id')->all());
    }

    private function foAt(string $code): User
    {
        $role = Role::firstOrCreate(['name' => 'fleet_operations']);
        $this->seed(RolePermissionSeeder::class);
        $branch = \App\Modules\MasterData\Models\Branch::firstOrCreate(['code' => $code], ['name' => $code]);

        return User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch->id]);
    }

    public function test_pilot_opens_only_shipment_for_fleet_operations_in_samarinda(): void
    {
        config(['features.new_modules_it_only' => true, 'features.pilot_shipment' => ['fleet_operations@SMD']]);
        $smd = $this->foAt('SMD');
        $jkt = $this->foAt('JKT');

        $this->assertTrue($smd->hasPermission('shipment.view'));
        $this->assertContains('shipment.view', $smd->permissionNames());
        // izin modul baru lain tetap tertutup
        $this->assertFalse($smd->hasPermission('dashboard.view'));
        $this->assertFalse($smd->hasPermission('camera.live'));
        $this->assertFalse($smd->hasPermission('monitoring.manage'));
        // cabang lain tidak ikut
        $this->assertFalse($jkt->hasPermission('shipment.view'));

        $this->assertNotSame(403, $this->actingAs($smd)->getJson('/api/v1/shipments')->status());
        $this->actingAs($jkt)->getJson('/api/v1/shipments')->assertForbidden();
        $this->actingAs($smd)->getJson('/api/v1/reports/sla')->assertForbidden();
    }

    public function test_pilot_can_be_closed_by_emptying_the_list(): void
    {
        config(['features.new_modules_it_only' => true, 'features.pilot_shipment' => []]);

        $this->assertFalse($this->foAt('SMD')->hasPermission('shipment.view'));
    }
}
