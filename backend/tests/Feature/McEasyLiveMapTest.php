<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Monitoring\Services\McEasyLiveMapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class McEasyLiveMapTest extends TestCase
{
    use RefreshDatabase;

    public function test_link_is_created_once_then_cached(): void
    {
        config(['telematics.vendors.mceasy.token' => 'fake', 'telematics.vendors.mceasy.plates' => 'B 1 TES']);
        Http::fake(['*/live-data/create_temp_live_view' => Http::response(['data' => ['link' => 'https://x.mceasy.test/live/1']])]);
        $service = app(McEasyLiveMapService::class);
        $user = User::factory()->make(['id' => 1, 'branch_id' => null]);

        $this->assertSame('https://x.mceasy.test/live/1', $service->linkFor($user, null));
        $this->assertSame('https://x.mceasy.test/live/1', $service->linkFor($user, null));
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['licensePlates'] === ['B 1 TES']);
    }

    public function test_no_link_without_token(): void
    {
        config(['telematics.vendors.mceasy.token' => null]);
        Http::fake();

        $this->assertNull(app(McEasyLiveMapService::class)->linkFor(User::factory()->make(['id' => 1]), null));
        Http::assertNothingSent();
    }
}
