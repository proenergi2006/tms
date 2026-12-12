<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\DriverScoring\Models\DriverMonthlyScore;
use App\Modules\DriverScoring\Models\DriverScoreEvent;
use App\Modules\DriverScoring\Models\DriverTripScore;
use App\Modules\DriverScoring\Services\DriverScoringService;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\Driver;
use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Models\Route;
use App\Modules\Monitoring\Models\TripFact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Penilaian Driver — sinkron OSPOD, rumus skor, review, konfigurasi, finalisasi (BRD Penilaian Driver). */
class DriverScoringTest extends TestCase
{
    use RefreshDatabase;

    private function actor(string $role = 'logistik_ho', array $permissions = ['driver-score.view', 'driver-score.review', 'driver-score.configure'], ?Branch $branch = null): User
    {
        $roleModel = Role::create(['name' => $role]);
        foreach ($permissions as $name) {
            $roleModel->permissions()->attach(Permission::firstOrCreate(['name' => $name]));
        }
        $user = User::factory()->create(['role_id' => $roleModel->id, 'branch_id' => $branch?->id]);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    /** @return array<string, mixed> */
    private function trip(array $override = []): array
    {
        $start = now()->subHours(8)->toIso8601String();

        $trip = array_replace_recursive([
            'id_dsd' => 5001, 'no_spj' => 'SPJ-5001', 'nomor_do' => 'DO-5001', 'customer' => 'PT Maju',
            'driver' => ['syop_driver_id' => 77, 'nama' => 'BUDI'], 'kendaraan_plat' => 'B 1 TES', 'kapasitas_kl' => 8,
            'mulai_at' => $start, 'selesai_at' => now()->subHours(2)->toIso8601String(), 'sampai_pool_at' => now()->subHour()->toIso8601String(),
            'km' => 200, 'ping_count' => 40, 'rest_hours_before_shift' => 12, 'is_insufficient_rest' => false, 'is_night_driving' => false,
            'events' => [['type' => 'speeding', 'occurred_at' => now()->subHours(5)->toIso8601String(), 'latitude' => '-6.2', 'longitude' => '106.8', 'speed_kmh' => 100, 'detail' => []]],
            'sop' => ['tahap_lengkap' => 8, 'p2h_berangkat' => true, 'p2h_pulang' => true, 'foto_bongkaran' => true, 'tanda_tangan' => true, 'realisasi_volume' => true, 'terlambat_tiba' => false],
        ], $override);

        // array_replace_recursive tak bisa mengosongkan daftar — 'events' diganti utuh.
        if (array_key_exists('events', $override)) {
            $trip['events'] = $override['events'];
        }

        return $trip;
    }

    private function fakeOspod(array $trips): void
    {
        config(['services.ospod.base_url' => 'http://ospod.test/api', 'services.ospod.tms_api_key' => 'k']);
        Http::swap(new Factory);
        Http::fake(['ospod.test/*' => Http::response(['data' => $trips, 'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => count($trips)]])]);
    }

    private function sync(array $trips): void
    {
        $this->fakeOspod($trips);
        $result = app(DriverScoringService::class)->syncFromOspod(now()->subDays(14), now());
        $this->assertTrue($result['ok']);
    }

    public function test_sync_links_earlier_vehicle_alerts_to_the_trip(): void
    {
        $mk = fn (string $ext, string $plate, int $hoursAgo, string $status = 'VALID', array $detail = ['atribusi' => 'default']) => DriverScoreEvent::query()->create([
            'source' => 'vendor', 'external_id' => $ext, 'syop_driver_id' => 2586, 'plate' => $plate, 'type' => 'harsh_braking',
            'category' => 'safety', 'level' => 1, 'occurred_at' => now()->subHours($hoursAgo), 'review_status' => $status, 'detail' => $detail,
        ]);
        $during = $mk('in', 'B1TES', 4);
        $parked = $mk('out', 'B 1 TES', 20);
        $otherUnit = $mk('other', 'B 2 TES', 4);
        $otherDriver = $mk('session', 'B 1 TES', 4, 'VALID', ['atribusi' => 'session']);

        $this->sync([$this->trip(['events' => []])]);

        $this->assertSame(5001, (int) $during->fresh()->id_dsd);
        $this->assertSame(77, (int) $during->fresh()->syop_driver_id); // dari driver default pindah ke driver trip
        $this->assertNull($parked->fresh()->id_dsd);
        $this->assertNull($otherUnit->fresh()->id_dsd);
        $this->assertNull($otherDriver->fresh()->id_dsd);
        $this->assertLessThan(100, DriverTripScore::query()->where('id_dsd', 5001)->first()->scores['safety']);
    }

    public function test_sync_converts_ospod_wib_times_to_app_timezone(): void
    {
        $utc = now()->utc()->subHours(8)->startOfMinute();
        $wib = fn ($t) => $t->copy()->setTimezone('Asia/Jakarta')->toIso8601String();
        $alert = DriverScoreEvent::query()->create([
            'source' => 'vendor', 'external_id' => 'tz', 'syop_driver_id' => 77, 'plate' => 'B 1 TES', 'type' => 'harsh_braking',
            'category' => 'safety', 'level' => 1, 'occurred_at' => $utc->copy()->addMinutes(30), 'review_status' => 'VALID',
        ]);

        $this->sync([$this->trip(['mulai_at' => $wib($utc), 'selesai_at' => $wib($utc->copy()->addHour()), 'sampai_pool_at' => $wib($utc->copy()->addHour()), 'events' => []])]);

        $this->assertSame($utc->toDateTimeString(), TripFact::query()->where('id_dsd', 5001)->first()->started_at->toDateTimeString());
        $this->assertSame($utc->toDateTimeString(), DriverTripScore::query()->where('id_dsd', 5001)->first()->started_at->toDateTimeString());
        $this->assertSame(5001, (int) $alert->fresh()->id_dsd);
    }

    public function test_sync_creates_events_trip_and_monthly_score_with_review_gate(): void
    {
        $branch = Branch::create(['code' => 'B'.uniqid(), 'name' => 'Cabang '.uniqid()]);
        Driver::create(['syop_driver_id' => 77, 'name' => 'BUDI', 'branch_id' => $branch->id, 'status' => 'aktif']);

        $this->sync([$this->trip()]);

        // Speeding dari PWA menunggu review (manual) → belum mengurangi skor (BR-03).
        $event = DriverScoreEvent::where('type', 'speeding')->firstOrFail();
        $this->assertSame('NEW', $event->review_status);
        $this->assertSame($branch->id, $event->branch_id);
        $trip = DriverTripScore::where('id_dsd', 5001)->firstOrFail();
        $this->assertEquals(100.0, $trip->scores['behavior']);
        $this->assertEquals(100.0, $trip->scores['sop']);
        $this->assertNull($trip->scores['safety']); // belum ada perangkat DMS/ADAS → tidak dinilai, bukan 100 gratis

        $user = $this->actor();
        $this->patchJson("/api/v1/driver-scoring/events/{$event->id}/review", ['status' => 'VALID'])->assertOk();

        // 100 − 5 poin ÷ max(200 km, lantai 100) × 100 × skala 3 = 92.5 ; final = (92.5×25 + 100×20) ÷ 45
        $trip->refresh();
        $this->assertEquals(92.5, $trip->scores['behavior']);
        $this->assertEquals(95.83, $trip->final_score);
        $this->assertSame('A', $trip->grade);

        $monthly = DriverMonthlyScore::where('syop_driver_id', 77)->firstOrFail();
        $this->assertEquals(95.83, $monthly->final_score);
        $this->assertFalse($monthly->ranked); // 200 km < 300 km (BR-07)
        $this->assertSame($user->id, $event->refresh()->reviewed_by);
    }

    public function test_short_trip_uses_km_floor_and_sop_penalties_are_per_trip(): void
    {
        $this->sync([$this->trip(['km' => 20, 'sop' => ['p2h_pulang' => false]])]);
        DriverScoreEvent::where('type', 'speeding')->update(['review_status' => 'VALID']);
        app(DriverScoringService::class)->recomputeTrips([5001]);

        $trip = DriverTripScore::firstOrFail();
        $this->assertEquals(85.0, $trip->scores['behavior']); // 20 km → pembagi lantai 100, bukan 20 (yang akan jadi 25)
        $this->assertEquals(95.0, $trip->scores['sop']);      // p2h pulang tidak ada: −5 poin, tak diencerkan km
    }

    public function test_false_alarm_needs_note_and_is_not_counted(): void
    {
        $this->sync([$this->trip()]);
        $event = DriverScoreEvent::where('type', 'speeding')->firstOrFail();
        $this->actor();

        $this->patchJson("/api/v1/driver-scoring/events/{$event->id}/review", ['status' => 'FALSE_ALARM'])->assertStatus(422);
        $this->patchJson("/api/v1/driver-scoring/events/{$event->id}/review", ['status' => 'FALSE_ALARM', 'note' => 'GPS loncat'])->assertOk();

        $this->assertEquals(100.0, DriverTripScore::firstOrFail()->scores['behavior']);
    }

    public function test_level_two_events_auto_validate_after_three_days_but_level_one_wait(): void
    {
        $old = now()->subDays(5)->toIso8601String();
        $this->sync([$this->trip(['mulai_at' => now()->subDays(5)->subHours(6)->toIso8601String(), 'events' => [
            ['type' => 'speeding', 'occurred_at' => $old, 'latitude' => null, 'longitude' => null, 'speed_kmh' => 110, 'detail' => []],
            ['type' => 'harsh_braking', 'occurred_at' => $old, 'latitude' => null, 'longitude' => null, 'speed_kmh' => null, 'detail' => []],
        ]])]);

        $this->assertSame('VALID', DriverScoreEvent::where('type', 'speeding')->value('review_status'));
        $this->assertSame('NEW', DriverScoreEvent::where('type', 'harsh_braking')->value('review_status'));
    }

    public function test_speeding_below_threshold_is_ignored_and_ingest_is_idempotent(): void
    {
        $trip = $this->trip(['events' => [
            ['type' => 'speeding', 'occurred_at' => now()->subHours(5)->toIso8601String(), 'latitude' => null, 'longitude' => null, 'speed_kmh' => 85, 'detail' => []],
        ]]);
        $this->sync([$trip]);
        $this->assertSame(0, DriverScoreEvent::where('type', 'speeding')->count()); // 85 < batas 90 (80 + toleransi 10)

        $this->sync([$this->trip()]);
        $this->sync([$this->trip()]);
        $this->assertSame(1, DriverScoreEvent::where('type', 'speeding')->count());
    }

    public function test_missing_sop_creates_auto_valid_events_only_when_trip_is_final(): void
    {
        $this->sync([$this->trip(['events' => [], 'sampai_pool_at' => null, 'selesai_at' => now()->subHour()->toIso8601String(), 'sop' => ['p2h_pulang' => false, 'tanda_tangan' => false]])]);
        // Baru selesai 1 jam lalu & belum sampai pool: P2H pulang/POD mungkin masih diisi → belum dihitung.
        $this->assertSame(0, DriverScoreEvent::count());

        $this->sync([$this->trip(['events' => [], 'sop' => ['p2h_pulang' => false, 'tanda_tangan' => false]])]);
        $this->assertEqualsCanonicalizing(['p2h_pulang_missing', 'pod_incomplete'], DriverScoreEvent::pluck('type')->all());
        $this->assertSame(['VALID', 'VALID'], DriverScoreEvent::pluck('review_status')->all());
        $this->assertEquals(90.0, DriverTripScore::firstOrFail()->scores['sop']);
    }

    public function test_permissions_and_branch_scope(): void
    {
        $jkt = Branch::create(['code' => 'B'.uniqid(), 'name' => 'Cabang '.uniqid()]);
        $sby = Branch::create(['code' => 'B'.uniqid(), 'name' => 'Cabang '.uniqid()]);
        Driver::create(['syop_driver_id' => 77, 'name' => 'BUDI', 'branch_id' => $sby->id, 'status' => 'aktif']);
        $this->sync([$this->trip()]);
        $period = now()->subHours(8)->format('Y-m');

        $this->actor('kepala_pool', ['driver-score.view'], $jkt);
        $this->getJson("/api/v1/driver-scoring/ranking?period={$period}")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/driver-scoring/drivers/77')->assertNotFound();
        $this->patchJson('/api/v1/driver-scoring/events/1/review', ['status' => 'VALID'])->assertForbidden();
        $this->putJson('/api/v1/driver-scoring/config', [])->assertForbidden();
    }

    public function test_ranking_orders_ranked_drivers_first_and_reports_summary(): void
    {
        $this->sync([$this->trip(['km' => 400]), $this->trip(['id_dsd' => 5002, 'driver' => ['syop_driver_id' => 78, 'nama' => 'ANI'], 'km' => 50, 'events' => []])]);
        $this->actor();

        $json = $this->getJson('/api/v1/driver-scoring/ranking?period='.now()->subHours(8)->format('Y-m'))->assertOk()->json();
        $this->assertSame(2, $json['summary']['drivers']);
        $this->assertSame(1, $json['summary']['ranked']);
        $this->assertSame(1, $json['summary']['insufficient_data']);
        $this->assertSame(1, $json['summary']['pending_events']);
        $this->assertSame(1, $json['data'][0]['rank']);
        $this->assertNull($json['data'][1]['rank']);
    }

    public function test_config_validation_and_new_version_applies_next_month(): void
    {
        $this->actor();
        $settings = app(DriverScoringService::class)->settingsFor(now());
        $payload = collect($settings)->only(['weights', 'active_categories', 'scale', 'min_km_floor', 'min_km_month', 'speeding_min_kmh', 'auto_valid_days', 'grades', 'types'])->all();

        $bad = $payload;
        $bad['weights']['sop'] = 50;
        $this->putJson('/api/v1/driver-scoring/config', $bad)->assertStatus(422);

        $bad = $payload;
        $bad['grades']['B'] = 95;
        $this->putJson('/api/v1/driver-scoring/config', $bad)->assertStatus(422);

        $ok = $payload;
        $ok['types']['speeding']['points'] = 8;
        $ok['note'] = 'Kalibrasi pilot';
        $this->putJson('/api/v1/driver-scoring/config', $ok)->assertCreated();

        $this->assertSame(5.0, (float) app(DriverScoringService::class)->settingsFor(now())['types']['speeding']['points']);
        $this->assertSame(8.0, (float) app(DriverScoringService::class)->settingsFor(now()->addMonthNoOverflow()->startOfMonth())['types']['speeding']['points']);
        $this->getJson('/api/v1/driver-scoring/config')->assertOk()->assertJsonPath('history.0.note', 'Kalibrasi pilot');
    }

    public function test_finalize_blocks_on_pending_events_then_locks_the_period(): void
    {
        $this->sync([$this->trip()]);
        $user = $this->actor();
        $period = now()->subHours(8)->format('Y-m');

        $this->postJson("/api/v1/driver-scoring/periods/{$period}/finalize")->assertStatus(422);

        $event = DriverScoreEvent::where('type', 'speeding')->firstOrFail();
        $this->patchJson("/api/v1/driver-scoring/events/{$event->id}/review", ['status' => 'VALID'])->assertOk();
        $this->postJson("/api/v1/driver-scoring/periods/{$period}/finalize")->assertOk()->assertJsonPath('count', 1);

        $this->assertSame('FINAL', DriverMonthlyScore::firstOrFail()->status);
        $this->patchJson("/api/v1/driver-scoring/events/{$event->id}/review", ['status' => 'FALSE_ALARM', 'note' => 'x'])->assertStatus(422);
        $this->assertSame($user->id, DriverMonthlyScore::firstOrFail()->finalized_by);
    }

    public function test_vendor_events_use_the_same_path_and_zero_tolerance_is_flagged(): void
    {
        $this->sync([$this->trip(['events' => []])]);
        $service = app(DriverScoringService::class);

        $new = $service->ingestEvent('vendor', 'VND-1', [
            'syop_driver_id' => 77, 'id_dsd' => 5001, 'type' => 'manhole_outside_geofence', 'occurred_at' => now()->subHours(3)->toIso8601String(),
        ]);
        $again = $service->ingestEvent('vendor', 'VND-1', [
            'syop_driver_id' => 77, 'id_dsd' => 5001, 'type' => 'manhole_outside_geofence', 'occurred_at' => now()->subHours(3)->toIso8601String(),
        ]);
        $this->assertTrue($new);
        $this->assertFalse($again);
        $this->assertFalse($service->ingestEvent('vendor', 'VND-2', ['syop_driver_id' => 77, 'type' => 'tipe_ngawur', 'occurred_at' => now()->toIso8601String()]));

        $service->recomputeTrips([5001]);
        $this->assertTrue(DriverTripScore::firstOrFail()->has_zero_tolerance); // BR-08: investigasi walau belum direview
        $this->assertTrue(DriverMonthlyScore::firstOrFail()->has_zero_tolerance);
    }

    public function test_route_deviation_creates_alert_and_sop_event_only_when_beyond_tolerance(): void
    {
        $branch = Branch::create(['code' => 'B'.uniqid(), 'name' => 'Cabang '.uniqid()]);
        Driver::create(['syop_driver_id' => 77, 'name' => 'BUDI', 'branch_id' => $branch->id, 'status' => 'aktif']);
        Route::create(['name' => 'Terminal A → PT Maju', 'origin' => 'Terminal A', 'destination' => 'PT Maju', 'origin_key' => 'terminal a', 'destination_key' => 'pt maju', 'std_km' => 200, 'tolerance_pct' => 25]);

        // 230 km (+15%) masih dalam toleransi; 300 km (+50%) menyimpang.
        $this->sync([
            $this->trip(['id_dsd' => 6001, 'no_spj' => 'SPJ-6001', 'terminal' => 'Terminal  A', 'tujuan' => 'PT Maju', 'km' => 230, 'events' => []]),
            $this->trip(['id_dsd' => 6002, 'no_spj' => 'SPJ-6002', 'terminal' => 'terminal a', 'tujuan' => 'PT MAJU', 'km' => 300, 'events' => []]),
        ]);

        $this->assertNotNull(TripFact::where('id_dsd', 6001)->value('route_id')); // spasi/huruf besar tidak menghalangi pencocokan
        $this->assertSame(0, DriverScoreEvent::where('id_dsd', 6001)->where('type', 'route_deviation')->count());
        $this->assertSame(1, DriverScoreEvent::where('id_dsd', 6002)->where('type', 'route_deviation')->count());
        $this->assertSame(1, Alert::where('type', 'route_deviation')->count());

        // Sinkron ulang tidak menggandakan event/alert.
        $this->sync([$this->trip(['id_dsd' => 6002, 'no_spj' => 'SPJ-6002', 'terminal' => 'terminal a', 'tujuan' => 'PT MAJU', 'km' => 300, 'events' => []])]);
        $this->assertSame(1, Alert::where('type', 'route_deviation')->count());
    }

    public function test_driver_sees_own_score_and_appeal_flow_accept_removes_the_penalty(): void
    {
        config(['services.ospod_consumer.api_key' => 'k']);
        $branch = Branch::create(['code' => 'B'.uniqid(), 'name' => 'Cabang '.uniqid()]);
        Driver::create(['syop_driver_id' => 77, 'name' => 'BUDI', 'branch_id' => $branch->id, 'status' => 'aktif']);
        $this->sync([$this->trip()]);
        $event = DriverScoreEvent::where('type', 'speeding')->firstOrFail();
        $user = $this->actor();
        $this->patchJson("/api/v1/driver-scoring/events/{$event->id}/review", ['status' => 'VALID'])->assertOk(); // skor turun ke 95.83

        $api = fn () => $this->withHeader('X-OSPOD-Api-Key', 'k');
        $mine = $api()->getJson('/api/v1/ospod/driver-score?syop_driver_id=77')->assertOk()->json('data');
        $this->assertEquals(95.83, $mine['current']['final_score']);
        $e = collect($mine['events'])->firstWhere('id', $event->id);
        $this->assertTrue($e['can_appeal']);
        $this->assertNull($e['appeal']);

        // Driver lain tidak bisa membanding event milik orang lain; alasan terlalu pendek ditolak.
        $api()->postJson('/api/v1/ospod/driver-score/appeals', ['syop_driver_id' => 99, 'event_id' => $event->id, 'reason' => 'bukan saya yang ngebut'])->assertStatus(422);
        $api()->postJson('/api/v1/ospod/driver-score/appeals', ['syop_driver_id' => 77, 'event_id' => $event->id, 'reason' => 'pendek'])->assertStatus(422);
        $api()->postJson('/api/v1/ospod/driver-score/appeals', ['syop_driver_id' => 77, 'event_id' => $event->id, 'reason' => 'GPS meloncat saat melewati terowongan, saya tidak ngebut'])->assertCreated();
        $api()->postJson('/api/v1/ospod/driver-score/appeals', ['syop_driver_id' => 77, 'event_id' => $event->id, 'reason' => 'GPS meloncat saat melewati terowongan lagi'])->assertStatus(422); // satu banding per event

        $q = $this->getJson('/api/v1/driver-scoring/appeals?status=PENDING')->assertOk()->json('data');
        $this->assertCount(1, $q);
        $this->postJson("/api/v1/driver-scoring/appeals/{$q[0]['id']}/decide", ['accept' => true, 'note' => 'Lonjakan GPS terkonfirmasi'])->assertOk()->assertJsonPath('status', 'ACCEPTED');

        // Diterima → event jadi FALSE_ALARM, skor kembali 100, dan tidak bisa diputuskan dua kali.
        $this->assertSame('FALSE_ALARM', $event->fresh()->review_status);
        $this->assertEquals(100.0, DriverTripScore::where('id_dsd', 5001)->first()->scores['behavior']);
        $this->postJson("/api/v1/driver-scoring/appeals/{$q[0]['id']}/decide", ['accept' => false, 'note' => 'coba lagi'])->assertStatus(422);

        $after = collect($api()->getJson('/api/v1/ospod/driver-score?syop_driver_id=77')->json('data.events'))->firstWhere('id', $event->id);
        $this->assertSame('ACCEPTED', $after['appeal']['status']);
        $this->assertFalse($after['can_appeal']);

        // Tanpa API key server-to-server → ditolak.
        $this->withHeader('X-OSPOD-Api-Key', 'salah')->getJson('/api/v1/ospod/driver-score?syop_driver_id=77')->assertStatus(401);
    }
}
