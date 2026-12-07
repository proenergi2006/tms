<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * pod:check-ospod-health — beri tahu admin_sistem/admin_it_ga kalau
 * integrasi OSPOD terputus berkepanjangan (lihat CheckOspodIntegrationHealth).
 * Pola test sama dengan CheckDriverBehaviorAlertsTest, bedanya sumber
 * datanya endpoint tms/fleet-positions dipakai murni sebagai probe konektivitas
 * (isinya tidak relevan).
 */
class CheckOspodIntegrationHealthTest extends TestCase
{
    use RefreshDatabase;

    private function configureOspod(): void
    {
        config([
            'services.ospod.base_url' => 'http://ospod.test/api',
            'services.ospod.tms_api_key' => 'fake-key',
        ]);
    }

    private function adminUser(string $roleName): User
    {
        $role = Role::create(['name' => $roleName]);
        $permission = Permission::firstOrCreate(['name' => 'fleet-monitoring.view']);
        $role->permissions()->attach($permission);

        return User::factory()->create(['role_id' => $role->id, 'branch_id' => null]);
    }

    public function test_does_not_notify_on_single_failure(): void
    {
        $this->configureOspod();
        $admin = $this->adminUser('admin_sistem');
        Http::fake(['*/tms/fleet-positions' => Http::response(null, 500)]);

        $this->artisan('pod:check-ospod-health')->assertExitCode(0);

        $this->assertDatabaseMissing('notifications', ['user_id' => $admin->id]);
    }

    public function test_notifies_admin_roles_after_failure_threshold(): void
    {
        $this->configureOspod();
        $adminSistem = $this->adminUser('admin_sistem');
        $adminItGa = $this->adminUser('admin_it_ga');
        Http::fake(['*/tms/fleet-positions' => Http::response(null, 500)]);

        $this->artisan('pod:check-ospod-health')->assertExitCode(0);
        $this->artisan('pod:check-ospod-health')->assertExitCode(0);
        $this->artisan('pod:check-ospod-health')->assertExitCode(0);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $adminSistem->id,
            'type' => 'ospod_integration_down',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $adminItGa->id,
            'type' => 'ospod_integration_down',
        ]);
    }

    public function test_does_not_duplicate_down_notification_across_runs(): void
    {
        $this->configureOspod();
        $this->adminUser('admin_sistem');
        Http::fake(['*/tms/fleet-positions' => Http::response(null, 500)]);

        for ($i = 0; $i < 6; $i++) {
            $this->artisan('pod:check-ospod-health')->assertExitCode(0);
        }

        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_notifies_recovery_after_being_down(): void
    {
        $this->configureOspod();
        $admin = $this->adminUser('admin_sistem');

        // Http::fake() TIDAK menggantikan stub sebelumnya untuk pola URL
        // yang sama (keduanya tetap terdaftar, yang lama tetap menang) —
        // pakai fakeSequence() supaya tiap panggilan berikutnya benar-benar
        // dapat respons yang BERBEDA dari yang sebelumnya.
        Http::fakeSequence('*/tms/fleet-positions')
            ->pushStatus(500)
            ->pushStatus(500)
            ->pushStatus(500)
            ->push(['data' => []], 200);

        $this->artisan('pod:check-ospod-health')->assertExitCode(0);
        $this->artisan('pod:check-ospod-health')->assertExitCode(0);
        $this->artisan('pod:check-ospod-health')->assertExitCode(0);
        $this->artisan('pod:check-ospod-health')->assertExitCode(0);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $admin->id,
            'type' => 'ospod_integration_recovered',
        ]);
    }

    public function test_does_not_notify_recovery_when_never_alerted(): void
    {
        $this->configureOspod();
        $admin = $this->adminUser('admin_sistem');

        // Cuma 2x gagal (di bawah ambang 3) lalu langsung pulih — tidak
        // pernah sempat mengirim notifikasi "down", jadi TIDAK ADA
        // notifikasi "recovered" juga (tidak ada yang perlu diberi tahu
        // pulih dari sesuatu yang tidak pernah mereka tahu terjadi).
        Http::fakeSequence('*/tms/fleet-positions')
            ->pushStatus(500)
            ->pushStatus(500)
            ->push(['data' => []], 200);

        $this->artisan('pod:check-ospod-health')->assertExitCode(0);
        $this->artisan('pod:check-ospod-health')->assertExitCode(0);
        $this->artisan('pod:check-ospod-health')->assertExitCode(0);

        $this->assertDatabaseMissing('notifications', ['user_id' => $admin->id]);
    }

    public function test_resets_failure_count_after_transient_recovery(): void
    {
        $this->configureOspod();
        $this->adminUser('admin_sistem');

        // 2 gagal, pulih sebentar, gagal 2 LAGI (bukan 1) — kalau counter
        // TIDAK benar-benar ter-reset ke 0 saat pulih, ini akan salah
        // melewati ambang 3 walau baru total 2 kegagalan "baru" sesudahnya.
        Http::fakeSequence('*/tms/fleet-positions')
            ->pushStatus(500)
            ->pushStatus(500)
            ->push(['data' => []], 200)
            ->pushStatus(500)
            ->pushStatus(500);

        $this->artisan('pod:check-ospod-health')->assertExitCode(0);
        $this->artisan('pod:check-ospod-health')->assertExitCode(0);
        $this->artisan('pod:check-ospod-health')->assertExitCode(0);
        $this->artisan('pod:check-ospod-health')->assertExitCode(0);
        $this->artisan('pod:check-ospod-health')->assertExitCode(0);

        $this->assertDatabaseCount('notifications', 0);
    }
}
