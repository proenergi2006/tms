<?php

namespace App\Modules\Monitoring\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\DriverScoring\Models\DriverTripScore;
use App\Modules\MasterData\Models\Driver;
use App\Modules\Monitoring\Models\DriverCoaching;
use Illuminate\Http\Request;

/** Tugas coaching driver (BRD FR-DRV-07): dibuat dari dashboard Safety atau manual; OVERDUE otomatis bila lewat tenggat. */
class CoachingController extends Controller
{
    public function index(Request $request)
    {
        DriverCoaching::query()->where('status', 'OPEN')->whereDate('due_date', '<', today())->update(['status' => 'OVERDUE']);
        $q = DriverCoaching::query()->orderByRaw("CASE status WHEN 'OVERDUE' THEN 0 WHEN 'OPEN' THEN 1 ELSE 2 END")->orderBy('due_date');
        if ($request->user()->isBranchScoped()) {
            $q->where('branch_id', $request->user()->branch_id);
        }
        if ($request->filled('status')) {
            $q->where('status', $request->query('status'));
        }

        return response()->json(['data' => $q->limit(200)->get()]);
    }

    public function store(Request $request)
    {
        $d = $request->validate([
            'syop_driver_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'max:300'], 'due_date' => ['nullable', 'date'], 'period' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
        ]);
        $driver = Driver::query()->where('syop_driver_id', $d['syop_driver_id'])->first();
        abort_if($request->user()->isBranchScoped() && $driver?->branch_id !== $request->user()->branch_id, 404);

        return response()->json(DriverCoaching::query()->create($d + [
            'due_date' => $d['due_date'] ?? now()->addDays(14)->toDateString(), // BRD: coaching D/E ≤ 14 hari
            'driver_name' => $driver?->name ?? DriverTripScore::query()->where('syop_driver_id', $d['syop_driver_id'])->value('driver_name'),
            'branch_id' => $driver?->branch_id, 'created_by' => $request->user()->id,
        ]), 201);
    }

    public function complete(Request $request, int $id)
    {
        $d = $request->validate(['result' => ['required', 'string', 'max:1000']]);
        $c = DriverCoaching::query()->findOrFail($id);
        abort_if($request->user()->isBranchScoped() && $c->branch_id !== $request->user()->branch_id, 404);
        $c->update(['status' => 'DONE', 'result' => $d['result'], 'done_at' => now()]);

        return response()->json($c);
    }
}
