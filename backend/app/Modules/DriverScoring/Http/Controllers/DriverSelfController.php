<?php

namespace App\Modules\DriverScoring\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\DriverScoring\Models\DriverMonthlyScore;
use App\Modules\DriverScoring\Models\DriverScoreAppeal;
use App\Modules\DriverScoring\Models\DriverScoreEvent;
use App\Modules\DriverScoring\Models\DriverTripScore;
use App\Modules\DriverScoring\Services\AppealService;
use App\Modules\DriverScoring\Services\DriverScoringService;
use Illuminate\Http\Request;

/**
 * Skor & banding untuk driver SENDIRI — dikonsumsi OSPOD/PWA server-to-server (X-OSPOD-Api-Key). OSPOD sudah
 * memastikan syop_driver_id berasal dari token driver yang login; endpoint ini hanya melayani id itu.
 */
class DriverSelfController extends Controller
{
    public function __construct(private readonly AppealService $appeals, private readonly DriverScoringService $scoring) {}

    /** GET /ospod/driver-score?syop_driver_id */
    public function show(Request $request)
    {
        $driverId = $request->validate(['syop_driver_id' => ['required', 'integer']])['syop_driver_id'];
        $period = now()->format('Y-m');
        $months = DriverMonthlyScore::query()->where('syop_driver_id', $driverId)->orderByDesc('period')->limit(6)->get()->reverse()->values();
        $current = $months->firstWhere('period', $period);
        $settings = $this->scoring->settingsFor(now());

        $events = DriverScoreEvent::query()->with('appeal')->where('syop_driver_id', $driverId)->where('occurred_at', '>=', now()->startOfMonth()->subMonth())
            ->orderByDesc('occurred_at')->limit(60)->get()
            ->map(fn (DriverScoreEvent $e) => [
                'id' => $e->id, 'type' => $e->type, 'category' => $e->category, 'no_spj' => $e->no_spj, 'occurred_at' => $e->occurred_at->toIso8601String(),
                'review_status' => $e->review_status, 'points' => $settings['types'][$e->type]['points'] ?? null,
                'appeal' => $e->appeal ? ['status' => $e->appeal->status, 'decision_note' => $e->appeal->decision_note] : null,
                'can_appeal' => $this->appeals->canAppeal($e),
            ]);

        return response()->json(['data' => [
            'period' => $period, 'appeal_window_days' => AppealService::WINDOW_DAYS,
            'current' => $current ? ['final_score' => $current->final_score, 'grade' => $current->grade, 'km' => round($current->km), 'trips' => $current->trips, 'event_count' => $current->event_count, 'scores' => $current->scores, 'status' => $current->status] : null,
            'trend' => $months->map(fn ($m) => ['period' => $m->period, 'final_score' => $m->final_score, 'grade' => $m->grade]),
            'events' => $events,
        ]]);
    }

    /** POST /ospod/driver-score/appeals {syop_driver_id, event_id, reason} */
    public function appeal(Request $request)
    {
        $d = $request->validate(['syop_driver_id' => ['required', 'integer'], 'event_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:10', 'max:1000']]);
        $r = $this->appeals->submit($d['syop_driver_id'], $d['event_id'], $d['reason']);

        return $r['ok'] ? response()->json(['data' => ['status' => $r['appeal']->status]], 201) : response()->json(['message' => $r['message']], 422);
    }

    /** GET /driver-scoring/appeals?status — antrean banding untuk tim logistik (scoped cabang). */
    public function index(Request $request)
    {
        $user = $request->user();
        $q = DriverScoreAppeal::query()->with(['event', 'decider:id,name'])->orderByRaw("case when status = 'PENDING' then 0 else 1 end")->orderByDesc('created_at')
            ->when($user->isBranchScoped(), fn ($b) => $b->where('branch_id', $user->branch_id))
            ->when($request->filled('status'), fn ($b) => $b->where('status', $request->query('status')));

        $rows = $q->limit(100)->get();
        $names = DriverTripScore::query()->whereIn('syop_driver_id', $rows->pluck('syop_driver_id'))->pluck('driver_name', 'syop_driver_id');

        return response()->json(['data' => $rows->map(fn ($r) => $r->toArray() + ['driver_name' => $names[$r->syop_driver_id] ?? null])]);
    }

    /** POST /driver-scoring/appeals/{id}/decide {accept, note} */
    public function decide(Request $request, int $id)
    {
        $d = $request->validate(['accept' => ['required', 'boolean'], 'note' => ['required', 'string', 'min:3', 'max:500']]);
        $user = $request->user();
        $appeal = DriverScoreAppeal::query()->when($user->isBranchScoped(), fn ($b) => $b->where('branch_id', $user->branch_id))->findOrFail($id);
        $r = $this->appeals->decide($appeal, (bool) $d['accept'], $d['note'], $user);

        return $r['ok'] ? response()->json($appeal->refresh()) : response()->json(['message' => $r['message']], 422);
    }
}
