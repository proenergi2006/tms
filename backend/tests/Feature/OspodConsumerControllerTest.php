<?php

namespace Tests\Feature;

use App\Modules\Fleet\Models\Fleet;
use App\Modules\Fleet\Models\FleetLegalDoc;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\Driver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /api/v1/ospod/fleet-legal-docs — dikonsumsi OSPOD (repo terpisah),
 * dilindungi App\Http\Middleware\OspodApiKey. Arah KEBALIKAN dari
 * FleetMonitoringControllerTest (TMS memanggil OSPOD) — di sini OSPOD yang
 * memanggil TMS, jadi tidak ada actingAs/Sanctum sama sekali.
 */
class OspodConsumerControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.ospod_consumer.api_key' => 'test-ospod-key']);
    }

    private function makeFleet(array $overrides = []): Fleet
    {
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);

        return Fleet::create(array_merge([
            'plate_number' => 'B 9123 PE',
            'fleet_type' => 'Tangki',
            'branch_id' => $branch->id,
            'status' => 'aktif',
        ], $overrides));
    }

    private function fleetLegalDocsUrl(?string $plateNumber): string
    {
        $query = $plateNumber === null ? '' : '?'.http_build_query(['plate_number' => $plateNumber]);

        return '/api/v1/ospod/fleet-legal-docs'.$query;
    }

    public function test_rejects_request_without_api_key(): void
    {
        $this->getJson($this->fleetLegalDocsUrl('B 9123 PE'))
            ->assertStatus(401);
    }

    public function test_rejects_request_with_wrong_api_key(): void
    {
        $this->withHeader('X-OSPOD-Api-Key', 'salah')
            ->getJson($this->fleetLegalDocsUrl('B 9123 PE'))
            ->assertStatus(401);
    }

    public function test_accepts_previous_api_key_during_rotation(): void
    {
        config(['services.ospod_consumer.previous_api_key' => 'old-ospod-key']);

        $this->withHeader('X-OSPOD-Api-Key', 'old-ospod-key')
            ->getJson($this->fleetLegalDocsUrl('B 9123 PE'))
            ->assertStatus(200);
    }

    public function test_rejects_all_requests_when_api_key_not_configured(): void
    {
        config(['services.ospod_consumer.api_key' => null]);

        $this->withHeader('X-OSPOD-Api-Key', '')
            ->getJson($this->fleetLegalDocsUrl('B 9123 PE'))
            ->assertStatus(401);
    }

    public function test_rejects_missing_plate_number(): void
    {
        $this->withHeader('X-OSPOD-Api-Key', 'test-ospod-key')
            ->getJson($this->fleetLegalDocsUrl(null))
            ->assertStatus(422);
    }

    public function test_returns_fleet_found_false_for_unknown_plate(): void
    {
        $response = $this->withHeader('X-OSPOD-Api-Key', 'test-ospod-key')
            ->getJson($this->fleetLegalDocsUrl('B 0000 XX'));

        $response->assertStatus(200)->assertJson([
            'plate_number' => 'B 0000 XX',
            'fleet_found' => false,
            'docs' => [],
        ]);
    }

    public function test_returns_legal_docs_sorted_by_expiry_with_expired_and_expiring_soon_flags(): void
    {
        $fleet = $this->makeFleet();

        FleetLegalDoc::create([
            'fleet_id' => $fleet->id,
            'doc_type' => 'STNK',
            'doc_number' => 'STNK-001',
            'expiry_date' => now()->addDays(10)->toDateString(),
        ]);

        FleetLegalDoc::create([
            'fleet_id' => $fleet->id,
            'doc_type' => 'KIR',
            'doc_number' => 'KIR-001',
            'expiry_date' => now()->subDays(5)->toDateString(),
        ]);

        FleetLegalDoc::create([
            'fleet_id' => $fleet->id,
            'doc_type' => 'PAJAK',
            'doc_number' => 'PAJAK-001',
            'expiry_date' => now()->addDays(120)->toDateString(),
        ]);

        $response = $this->withHeader('X-OSPOD-Api-Key', 'test-ospod-key')
            ->getJson($this->fleetLegalDocsUrl('B 9123 PE'));

        $response->assertStatus(200)->assertJson([
            'plate_number' => 'B 9123 PE',
            'fleet_found' => true,
        ]);

        $docs = $response->json('docs');

        $this->assertCount(3, $docs);
        // Terurut expiry_date ascending: KIR (sudah lewat) -> STNK (10 hari lagi) -> PAJAK (120 hari lagi).
        $this->assertSame('KIR', $docs[0]['doc_type']);
        $this->assertTrue($docs[0]['is_expired']);
        $this->assertFalse($docs[0]['is_expiring_soon']);

        $this->assertSame('STNK', $docs[1]['doc_type']);
        $this->assertFalse($docs[1]['is_expired']);
        $this->assertTrue($docs[1]['is_expiring_soon']);

        $this->assertSame('PAJAK', $docs[2]['doc_type']);
        $this->assertFalse($docs[2]['is_expired']);
        $this->assertFalse($docs[2]['is_expiring_soon']);
    }

    private function driverLicenseStatusUrl(?int $syopDriverId): string
    {
        $query = $syopDriverId === null ? '' : '?'.http_build_query(['syop_driver_id' => $syopDriverId]);

        return '/api/v1/ospod/driver-license-status'.$query;
    }

    public function test_driver_license_status_requires_api_key(): void
    {
        $this->getJson($this->driverLicenseStatusUrl(691))
            ->assertStatus(401);
    }

    public function test_driver_license_status_rejects_missing_syop_driver_id(): void
    {
        $this->withHeader('X-OSPOD-Api-Key', 'test-ospod-key')
            ->getJson($this->driverLicenseStatusUrl(null))
            ->assertStatus(422);
    }

    public function test_driver_license_status_returns_driver_found_false_for_unknown_driver(): void
    {
        $response = $this->withHeader('X-OSPOD-Api-Key', 'test-ospod-key')
            ->getJson($this->driverLicenseStatusUrl(999999));

        $response->assertStatus(200)->assertJson([
            'driver_found' => false,
            'license_number' => null,
            'license_expiry' => null,
            'is_expired' => false,
            'is_expiring_soon' => false,
        ]);
    }

    public function test_driver_license_status_flags_expired_license(): void
    {
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create([
            'syop_driver_id' => 691,
            'name' => 'BAMBANG',
            'license_number' => 'SIM-691',
            'license_expiry' => now()->subDays(5)->toDateString(),
            'branch_id' => $branch->id,
            'status' => 'aktif',
        ]);

        $response = $this->withHeader('X-OSPOD-Api-Key', 'test-ospod-key')
            ->getJson($this->driverLicenseStatusUrl(691));

        $response->assertStatus(200)->assertJson([
            'driver_found' => true,
            'license_number' => 'SIM-691',
            'is_expired' => true,
            'is_expiring_soon' => false,
        ]);
    }

    public function test_driver_license_status_flags_expiring_soon_license(): void
    {
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create([
            'syop_driver_id' => 691,
            'name' => 'BAMBANG',
            'license_number' => 'SIM-691',
            'license_expiry' => now()->addDays(10)->toDateString(),
            'branch_id' => $branch->id,
            'status' => 'aktif',
        ]);

        $response = $this->withHeader('X-OSPOD-Api-Key', 'test-ospod-key')
            ->getJson($this->driverLicenseStatusUrl(691));

        $response->assertStatus(200)->assertJson([
            'driver_found' => true,
            'is_expired' => false,
            'is_expiring_soon' => true,
        ]);
    }

    public function test_driver_license_status_returns_null_expiry_when_not_recorded(): void
    {
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create([
            'syop_driver_id' => 691,
            'name' => 'BAMBANG',
            'license_number' => 'SIM-691',
            'license_expiry' => null,
            'branch_id' => $branch->id,
            'status' => 'aktif',
        ]);

        $response = $this->withHeader('X-OSPOD-Api-Key', 'test-ospod-key')
            ->getJson($this->driverLicenseStatusUrl(691));

        $response->assertStatus(200)->assertJson([
            'driver_found' => true,
            'license_expiry' => null,
            'is_expired' => false,
            'is_expiring_soon' => false,
        ]);
    }
}
