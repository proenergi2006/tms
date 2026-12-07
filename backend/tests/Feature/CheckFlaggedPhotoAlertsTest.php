<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\Driver;
use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * pod:check-photo-location-alerts — dorong notifikasi ke Tim Logistik untuk
 * foto bukti OSPOD dengan validasi lokasi kasar gagal (lihat
 * CheckFlaggedPhotoAlerts). Pola test SAMA dengan
 * CheckDriverBehaviorAlertsTest, bedanya sumber datanya endpoint tms/photos/flagged.
 */
class CheckFlaggedPhotoAlertsTest extends TestCase
{
    use RefreshDatabase;

    private function configureOspod(): void
    {
        config([
            'services.ospod.base_url' => 'http://ospod.test/api',
            'services.ospod.tms_api_key' => 'fake-key',
        ]);
    }

    private function timLogistikUser(Branch $branch): User
    {
        $role = Role::create(['name' => 'tim_logistik']);
        $permission = Permission::firstOrCreate(['name' => 'fleet-monitoring.view']);
        $role->permissions()->attach($permission);

        return User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch->id]);
    }

    public function test_notifies_tim_logistik_for_flagged_photo(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        $user = $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake([
            '*/tms/photos/flagged' => Http::response(['data' => [
                [
                    'id' => 27, 'jenis_foto' => 'kendaraan_tiba', 'jarak_dari_tujuan_meter' => 111639.1,
                    'taken_at' => now()->toIso8601String(),
                    'shipment' => ['id_dsd' => 16704, 'no_spj' => 'JKT-006238', 'customer' => 'PT Puninar'],
                    'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111'],
                ],
            ]], 200),
        ]);

        $this->artisan('pod:check-photo-location-alerts')->assertExitCode(0);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'type' => 'pod_photo_location',
        ]);
    }

    public function test_does_not_duplicate_notification_for_same_photo(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake([
            '*/tms/photos/flagged' => Http::response(['data' => [
                [
                    'id' => 27, 'jenis_foto' => 'kendaraan_tiba', 'jarak_dari_tujuan_meter' => 111639.1,
                    'taken_at' => now()->toIso8601String(),
                    'shipment' => ['id_dsd' => 16704, 'no_spj' => 'JKT-006238', 'customer' => 'PT Puninar'],
                    'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111'],
                ],
            ]], 200),
        ]);

        $this->artisan('pod:check-photo-location-alerts')->assertExitCode(0);
        $this->artisan('pod:check-photo-location-alerts')->assertExitCode(0);

        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_does_not_notify_when_no_flagged_photos(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake(['*/tms/photos/flagged' => Http::response(['data' => []], 200)]);

        $this->artisan('pod:check-photo-location-alerts')->assertExitCode(0);

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_skips_gracefully_when_ospod_unreachable(): void
    {
        $this->configureOspod();
        Http::fake(['*/tms/photos/flagged' => Http::response(null, 500)]);

        $this->artisan('pod:check-photo-location-alerts')->assertExitCode(0);

        $this->assertDatabaseCount('notifications', 0);
    }
}
