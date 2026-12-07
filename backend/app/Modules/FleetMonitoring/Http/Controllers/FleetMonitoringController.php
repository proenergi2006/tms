<?php

namespace App\Modules\FleetMonitoring\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\FleetMonitoring\Services\FleetMonitoringService;
use Illuminate\Http\Request;

class FleetMonitoringController extends Controller
{
    public function __construct(private readonly FleetMonitoringService $service) {}

    /** GET /fleet-monitoring/positions */
    public function positions(Request $request)
    {
        return response()->json($this->service->positionsFor($request->user()));
    }

    /** GET /fleet-monitoring/active-risks */
    public function activeRisks(Request $request)
    {
        return response()->json($this->service->activeFleetRisks($request->user()));
    }
}
