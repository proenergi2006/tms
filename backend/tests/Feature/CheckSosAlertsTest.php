<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\Driver;
use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * pod:check-sos-alerts — dorong notifikasi darurat ke Tim Logistik untuk
 * tombol SOS driver (lihat CheckSosAlerts). Pola test sama dengan
 * CheckFlaggedPhotoAlertsTest, sumber datanya endpoint tms/sos-alerts.
 */
class CheckSosAlertsTest extends TestCase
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

    private function fakeSosAlert(array $overrides = []): array
    {
        return array_merge([
            'id' => 55,
            'jenis' => 'kecelakaan',
            'note' => 'Ban pecah di tol.',
            'latitude' => -6.2088,
            'longitude' => 106.8456,
            'created_at' => now()->toIso8601String(),
            'shipment' => ['id_dsd' => 16704],
            'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111'],
        ], $overrides);
    }

    public function test_notifies_tim_logistik_for_sos_alert(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        $user = $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake(['*/tms/sos-alerts' => Http::response(['data' => [$this->fakeSosAlert()]], 200)]);

        $this->artisan('pod:check-sos-alerts')->assertExitCode(0);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'type' => 'pod_sos_alert',
        ]);
    }

    /** Pesan notifikasi harus memuat jenis darurat, driver, dan link lokasi supaya dispatcher bisa langsung bertindak. */
    public function test_notification_message_includes_key_details(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        $user = $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake(['*/tms/sos-alerts' => Http::response(['data' => [$this->fakeSosAlert()]], 200)]);

        $this->artisan('pod:check-sos-alerts')->assertExitCode(0);

        $notification = Notification::where('user_id', $user->id)->first();
        $this->assertStringContainsString('Kecelakaan', $notification->message);
        $this->assertStringContainsString('BAMBANG', $notification->message);
        $this->assertStringContainsString('shipment #16704', $notification->message);
        $this->assertStringContainsString('Ban pecah di tol.', $notification->message);
        $this->assertStringContainsString('-6.2088,106.8456', $notification->message);
    }

    public function test_does_not_duplicate_notification_for_same_alert(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake(['*/tms/sos-alerts' => Http::response(['data' => [$this->fakeSosAlert()]], 200)]);

        $this->artisan('pod:check-sos-alerts')->assertExitCode(0);
        $this->artisan('pod:check-sos-alerts')->assertExitCode(0);

        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_does_not_notify_when_no_alerts(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake(['*/tms/sos-alerts' => Http::response(['data' => []], 200)]);

        $this->artisan('pod:check-sos-alerts')->assertExitCode(0);

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_skips_gracefully_when_ospod_unreachable(): void
    {
        $this->configureOspod();
        Http::fake(['*/tms/sos-alerts' => Http::response(null, 500)]);

        $this->artisan('pod:check-sos-alerts')->assertExitCode(0);

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_handles_alert_without_active_shipment(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        $user = $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake(['*/tms/sos-alerts' => Http::response(['data' => [
            $this->fakeSosAlert(['shipment' => null]),
        ]], 200)]);

        $this->artisan('pod:check-sos-alerts')->assertExitCode(0);

        $notification = Notification::where('user_id', $user->id)->first();
        $this->assertStringContainsString('tidak sedang membawa shipment', $notification->message);
    }
}
