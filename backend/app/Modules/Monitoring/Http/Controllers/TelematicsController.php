<?php

namespace App\Modules\Monitoring\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Monitoring\Services\TelematicsIngestService;
use App\Modules\Monitoring\Telematics\TelematicsProvider;
use Illuminate\Http\Request;

class TelematicsController extends Controller
{
    /** POST /telematics/webhook/{vendor} — publik (tanpa Sanctum), dijaga tanda tangan HMAC per vendor. */
    public function webhook(Request $request, string $vendor, TelematicsIngestService $ingest)
    {
        $config = config("telematics.vendors.{$vendor}");
        if (! is_array($config)) {
            return response()->json(['message' => 'Vendor tidak dikenal.'], 404);
        }

        /** @var TelematicsProvider $provider */
        $provider = new $config['adapter']($config);
        $headers = collect($request->headers->all())->map(fn ($v) => $v[0] ?? '')->all();
        if (! $provider->verify($request->getContent(), $headers)) {
            return response()->json(['message' => 'Tanda tangan tidak valid.'], 401);
        }

        $items = $provider->parseWebhook($request->json()->all());

        return response()->json($ingest->handleBatch($vendor, $items), 202);
    }
}
