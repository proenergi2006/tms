<?php

namespace Tests\Feature;

use App\Modules\Fleet\Models\Fleet;
use App\Modules\Fleet\Models\FleetOdometerReading;
use App\Modules\Fleet\Models\FuelLog;
use App\Modules\MasterData\Models\Branch;
use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Models\VehicleState;
use App\Modules\Monitoring\Services\TelematicsIngestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Sensor BBM, kondisi perangkat, dan odometer harian dari McEasy. */
class TelemetrySensorsTest extends TestCase
{
    use RefreshDatabase;

    private function fleet(string $plate = 'B 1 TES'): Fleet
    {
        $branch = Branch::query()->first() ?? Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);

        return Fleet::create(['plate_number' => $plate, 'fleet_type' => 'tangki', 'branch_id' => $branch->id, 'status' => 'aktif', 'capacity' => 16]);
    }

    private function config(): void
    {
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.plates' => null, 'services.ospod.base_url' => null]);
    }

    private function statusRow(array $over = []): array
    {
        return $over + [
            'licensePlate' => 'B 1 TES', 'lastPacket' => now()->subMinutes(2)->utc()->format('Y-m-d\TH:i:s\Z'),
            'latitude' => -6.2, 'longitude' => 106.9, 'speed' => 30, 'engineOn' => true, 'direction' => 90,
            'fuelFiltered' => 44.32, 'fuelCapacity' => 315, 'battery' => 5, 'signalStrength' => 4, 'fuel' => [44.4, 44.3],
        ];
    }

    public function test_pull_stores_fuel_level_and_device_info_from_vehicle_status(): void
    {
        $this->config();
        $this->fleet();
        Http::fake([
            '*/vehicles/statuses' => Http::response(['data' => [$this->statusRow()]]),
            '*' => Http::response(['metadata' => ['total_page' => 1], 'data' => ['paginated_result' => []]]),
        ]);

        $this->artisan('telematics:pull mceasy')->assertSuccessful();
        $this->artisan('telematics:pull mceasy')->assertSuccessful(); // idempoten

        $state = VehicleState::where('plate', 'B 1 TES')->first();
        $this->assertEquals(44.32, (float) $state->fuel_level_liters);
        $this->assertEquals(315, (float) $state->fuel_capacity_liters);
        $this->assertSame(5, $state->device_battery);
        $this->assertSame(4, $state->device_signal);
        $this->assertSame(1, \App\Modules\Monitoring\Models\FuelReading::where('plate', 'B 1 TES')->count());
    }

    public function test_fuel_percent_unit_is_converted_and_absurd_values_are_ignored(): void
    {
        $this->config();
        config(['telematics.vendors.mceasy.fuel_unit' => 'percent']);
        $this->fleet();
        Http::fake([
            '*/vehicles/statuses' => Http::response(['data' => [$this->statusRow(['fuelFiltered' => 40])]]),
            '*' => Http::response(['metadata' => ['total_page' => 1], 'data' => ['paginated_result' => []]]),
        ]);
        $this->artisan('telematics:pull mceasy')->assertSuccessful();
        $this->assertEquals(126.0, (float) VehicleState::where('plate', 'B 1 TES')->value('fuel_level_liters'));

        config(['telematics.vendors.mceasy.fuel_unit' => 'liter']);
        Http::fake([
            '*/vehicles/statuses' => Http::response(['data' => [$this->statusRow(['fuelFiltered' => 9999, 'lastPacket' => now()->subMinute()->utc()->format('Y-m-d\TH:i:s\Z')])]]),
            '*' => Http::response(['metadata' => ['total_page' => 1], 'data' => ['paginated_result' => []]]),
        ]);
        $this->artisan('telematics:pull mceasy')->assertSuccessful();
        $this->assertEquals(126.0, (float) VehicleState::where('plate', 'B 1 TES')->value('fuel_level_liters')); // 9999 L > kapasitas: dibuang
    }

    public function test_sudden_fuel_drop_and_rise_outside_official_locations_raise_alerts(): void
    {
        config(['services.ospod.base_url' => null]);
        $this->fleet();
        $ingest = app(TelematicsIngestService::class);
        $fuel = fn (string $id, int $minAgo, float $liters) => ['kind' => 'fuel', 'id' => $id, 'plate' => 'B 1 TES', 'time' => now()->subMinutes($minAgo)->toIso8601String(), 'level_liters' => $liters];

        $ingest->handleBatch('mceasy', [$fuel('a', 9, 200), $fuel('b', 5, 150)]); // turun 50 L
        $ingest->handleBatch('mceasy', [$fuel('c', 1, 220)]); // naik 70 L

        $this->assertSame(1, Alert::where('type', 'fuel_drop')->count());
        $this->assertSame('critical', Alert::where('type', 'fuel_drop')->value('severity'));
        $this->assertSame(1, Alert::where('type', 'fuel_rise')->count());
        $this->assertSame('medium', Alert::where('type', 'fuel_rise')->value('severity'));
    }

    public function test_small_fuel_changes_do_not_alert(): void
    {
        config(['services.ospod.base_url' => null]);
        $this->fleet();
        $fuel = fn (string $id, int $minAgo, float $liters) => ['kind' => 'fuel', 'id' => $id, 'plate' => 'B 1 TES', 'time' => now()->subMinutes($minAgo)->toIso8601String(), 'level_liters' => $liters];

        app(TelematicsIngestService::class)->handleBatch('mceasy', [$fuel('a', 8, 200), $fuel('b', 4, 190), $fuel('c', 1, 195)]);

        $this->assertSame(0, Alert::whereIn('type', ['fuel_drop', 'fuel_rise'])->count());
    }

    public function test_odometer_pull_saves_yesterday_and_feeds_current_odometer(): void
    {
        $this->config();
        $fleet = $this->fleet();
        Http::fake(['*/odometers*' => Http::response(['data' => [['vehicleId' => 1, 'licensePlate' => 'B 1 TES', 'day' => '2026-12-22', 'odometer' => 99905.535]]])]);

        $this->artisan('telematics:pull-odometer --date=2026-12-22')->assertSuccessful();
        $this->artisan('telematics:pull-odometer --date=2026-12-22')->assertSuccessful(); // idempoten

        $this->assertSame(1, FleetOdometerReading::count());
        Http::assertSent(fn ($r) => str_contains($r->url(), 'date=2026-12-22') && str_contains($r->url(), 'identifier=B%201%20TES'));
        $this->assertSame(99906, $fleet->fresh()->currentOdometer()); // belum ada isian manual: dipakai telematika
    }

    public function test_manual_odometer_wins_unless_source_is_telemetry(): void
    {
        $fleet = $this->fleet();
        FuelLog::create(['fleet_id' => $fleet->id, 'log_date' => '2026-12-20', 'liters' => 100, 'cost' => 1, 'odometer' => 95000]);
        FleetOdometerReading::create(['fleet_id' => $fleet->id, 'reading_date' => '2026-12-22', 'odometer_km' => 99905.5, 'source' => 'mceasy']);

        $this->assertSame(95000, $fleet->fresh()->currentOdometer());

        config(['telematics.odometer_source' => 'telemetry']);
        $this->assertSame(99906, $fleet->fresh()->currentOdometer());
    }

    public function test_odometer_pull_without_token_does_nothing(): void
    {
        config(['telematics.vendors.mceasy.token' => null]);
        $this->fleet();
        Http::fake();

        $this->artisan('telematics:pull-odometer')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(0, FleetOdometerReading::count());
    }
}
