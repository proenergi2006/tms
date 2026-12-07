<?php

namespace App\Modules\Monitoring\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\MasterData\Models\Driver;
use App\Modules\Monitoring\Models\CustomerComplaint;
use App\Modules\Monitoring\Models\TripFact;
use Illuminate\Http\Request;

/** Komplain customer — sumber metrik "Komplain / 100 kirim" di dashboard Customer Experience. */
class ComplaintController extends Controller
{
    public function index(Request $request)
    {
        $q = CustomerComplaint::query()->orderByDesc('reported_at');
        if ($request->user()->isBranchScoped()) {
            $q->where('branch_id', $request->user()->branch_id);
        }
        foreach (['status', 'type', 'customer'] as $f) {
            if ($request->filled($f)) {
                $q->where($f, $request->query($f));
            }
        }
        $page = $q->paginate(min(max($request->integer('per_page', 20), 1), 100));

        return response()->json(['data' => $page->items(), 'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    public function store(Request $request)
    {
        $d = $request->validate([
            'customer' => ['required', 'string', 'max:150'], 'no_spj' => ['nullable', 'string', 'max:60'],
            'type' => ['required', 'in:keterlambatan,selisih_volume,dokumen_pod,perilaku_driver,lainnya'], 'description' => ['nullable', 'string', 'max:2000'], 'reported_at' => ['nullable', 'date'],
        ]);

        // Bila No. SPJ diisi, tautkan otomatis ke trip → cabang & driver (komplain "perilaku driver" jadi dapat ditelusuri).
        $trip = ! empty($d['no_spj']) ? TripFact::query()->where('no_spj', $d['no_spj'])->first() : null;
        $user = $request->user();
        $branch = $trip?->branch_id ?? $user->branch_id ?? ($trip?->syop_driver_id ? Driver::query()->where('syop_driver_id', $trip->syop_driver_id)->value('branch_id') : null);

        return response()->json(CustomerComplaint::query()->create($d + [
            'reported_at' => $d['reported_at'] ?? now(), 'branch_id' => $branch, 'id_dsd' => $trip?->id_dsd, 'syop_driver_id' => $trip?->syop_driver_id, 'created_by' => $user->id,
        ]), 201);
    }

    public function close(Request $request, int $id)
    {
        $d = $request->validate(['resolution' => ['required', 'string', 'max:1000']]);
        $c = CustomerComplaint::query()->findOrFail($id);
        abort_if($request->user()->isBranchScoped() && $c->branch_id !== $request->user()->branch_id, 404);
        $c->update(['status' => 'closed', 'resolved_at' => now(), 'resolution' => $d['resolution']]);

        return response()->json($c);
    }
}
