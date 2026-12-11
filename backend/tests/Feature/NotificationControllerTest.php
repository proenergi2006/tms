<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PATCH /api/v1/notifications/{notification}/resolve — menandai TINDAK
 * LANJUT (beda dari is_read, lihat migration
 * add_resolved_to_notifications_table) — sebelumnya notifikasi cuma bisa
 * "dibaca", tidak ada jejak apakah masalahnya sungguh ditangani.
 */
class NotificationControllerTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsUser(): User
    {
        $role = Role::create(['name' => 'tim_logistik']);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'notification.resolve']));
        $user = User::factory()->create(['role_id' => $role->id]);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    public function test_resolve_requires_authentication(): void
    {
        $owner = User::factory()->create(['role_id' => Role::create(['name' => 'tim_logistik'])->id]);
        $notification = Notification::create(['user_id' => $owner->id, 'type' => 'pod_behavior_rest', 'message' => 'Tes']);

        $this->patchJson("/api/v1/notifications/{$notification->id}/resolve")->assertUnauthorized();
    }

    public function test_resolve_marks_notification_resolved_and_read(): void
    {
        $user = $this->actingAsUser();
        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => 'pod_behavior_rest',
            'message' => 'Driver X istirahat kurang',
            'is_read' => false,
        ]);

        $response = $this->patchJson("/api/v1/notifications/{$notification->id}/resolve", [
            'note' => 'Sudah dikonfirmasi ke driver, lanjut aman.',
        ]);

        // JsonResource tunggal (beda dari koleksi) DIBUNGKUS otomatis di
        // key "data" (default Laravel, tidak ada withoutWrapping() global
        // di app ini) — lihat test_index_includes_resolved_fields di bawah
        // untuk pembanding respons koleksi yang juga dibungkus "data".
        $response->assertOk();
        $response->assertJsonPath('data.is_read', true);
        $response->assertJsonPath('data.resolution_note', 'Sudah dikonfirmasi ke driver, lanjut aman.');
        $response->assertJsonPath('data.resolved_by', $user->name);
        $this->assertNotNull($response->json('data.resolved_at'));

        $this->assertDatabaseHas('notifications', [
            'id' => $notification->id,
            'is_read' => true,
            'resolved_by_user_id' => $user->id,
        ]);
    }

    public function test_resolve_note_is_optional(): void
    {
        $user = $this->actingAsUser();
        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => 'pod_behavior_rest',
            'message' => 'Tes',
        ]);

        $this->patchJson("/api/v1/notifications/{$notification->id}/resolve")
            ->assertOk()
            ->assertJsonPath('data.resolution_note', null);
    }

    public function test_resolve_rejects_other_users_notification(): void
    {
        $this->actingAsUser();
        $other = User::factory()->create(['role_id' => Role::create(['name' => 'admin_sistem'])->id]);
        $notification = Notification::create(['user_id' => $other->id, 'type' => 'pod_behavior_rest', 'message' => 'Tes']);

        $this->patchJson("/api/v1/notifications/{$notification->id}/resolve")->assertForbidden();
    }

    public function test_resolve_does_not_overwrite_original_resolver_on_repeat_call(): void
    {
        $user = $this->actingAsUser();
        $notification = Notification::create(['user_id' => $user->id, 'type' => 'pod_behavior_rest', 'message' => 'Tes']);

        $this->patchJson("/api/v1/notifications/{$notification->id}/resolve", ['note' => 'Catatan pertama'])->assertOk();
        $firstResolvedAt = $notification->fresh()->resolved_at;

        $this->travel(1)->hours();
        $this->patchJson("/api/v1/notifications/{$notification->id}/resolve", ['note' => 'Catatan diperbarui'])->assertOk();

        $notification->refresh();
        $this->assertTrue($notification->resolved_at->equalTo($firstResolvedAt));
        $this->assertSame('Catatan diperbarui', $notification->resolution_note);
    }

    public function test_index_includes_resolved_fields(): void
    {
        $user = $this->actingAsUser();
        Notification::create([
            'user_id' => $user->id,
            'type' => 'pod_behavior_rest',
            'message' => 'Tes',
            'resolved_at' => now(),
            'resolved_by_user_id' => $user->id,
            'resolution_note' => 'Ditangani',
        ]);

        $response = $this->getJson('/api/v1/notifications');

        $response->assertOk();
        $response->assertJsonPath('data.0.resolved_by', $user->name);
        $response->assertJsonPath('data.0.resolution_note', 'Ditangani');
    }
}
