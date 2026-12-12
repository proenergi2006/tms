<?php

namespace App\Modules\DriverScoring\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\DriverScoring\Models\DriverMonthlyScore;
use App\Modules\DriverScoring\Models\DriverScoreConfig;
use App\Modules\DriverScoring\Models\DriverScoreEvent;
use App\Modules\DriverScoring\Models\DriverTripScore;
use App\Modules\DriverScoring\Services\DriverScoringService;
use App\Modules\DriverScoring\Services\ScoringDefaults;
use App\Modules\MasterData\Models\Branch;
use App\Modules\Monitoring\Services\DashboardService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class DriverScoringController extends Controller
{
    public function __construct(private readonly DriverScoringService $service, private readonly DashboardService $dashboard) {}

    private function period(Request $request): string
    {
        $period = (string) $request->query('period', now()->format('Y-m'));

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) ? $period : now()->format('Y-m');
    }

    /** Role cabang hanya melihat cabangnya; driver tanpa cabang tersembunyi dari mereka (pola sama FleetMonitoring). */
    private function scoped(Builder $query, Request $request): Builder
    {
        $user = $request->user();

        return $user->isBranchScoped() ? $query->where('branch_id', $user->branch_id) : $query;
    }

    /** GET /driver-scoring/ranking?period=YYYY-MM[&branch_id] — ranking + ringkasan periode. */
    public function ranking(Request $request)
    {
        $period = $this->period($request);
        $query = $this->scoped(DriverMonthlyScore::query()->where('period', $period), $request);
        if ($request->filled('branch_id')) {
            $query->where('branch_id', (int) $request->query('branch_id'));
        }
        $rows = $query->get();
        $branches = Branch::query()->whereIn('id', $rows->pluck('branch_id')->filter()->unique())->pluck('name', 'id');

        $ranked = $rows->where('ranked', true)->whereNotNull('final_score');
        $data = $ranked->sortByDesc('final_score')->values()->map(fn ($r, $i) => ['rank' => $i + 1] + $this->monthlyRow($r, $branches))
            ->concat($rows->diff($ranked)->sortByDesc('km')->values()->map(fn ($r) => ['rank' => null] + $this->monthlyRow($r, $branches)))
            ->values();

        $start = Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfDay();

        // Kolom Event: "dihitung" = Valid dan terikat trip driver periode ini (yang memotong skor); "total" = semua Valid.
        $end = $start->copy()->endOfMonth();
        $driverIds = $rows->pluck('syop_driver_id');
        $valid = DriverScoreEvent::query()->where('review_status', DriverScoreEvent::VALID);
        $totals = (clone $valid)->whereIn('syop_driver_id', $driverIds)->whereBetween('occurred_at', [$start, $end])
            ->selectRaw('syop_driver_id, count(*) as n')->groupBy('syop_driver_id')->pluck('n', 'syop_driver_id');
        $tripIds = DriverTripScore::query()->where('period', $period)->whereIn('syop_driver_id', $driverIds)->get(['id_dsd', 'syop_driver_id'])->pluck('syop_driver_id', 'id_dsd');
        $scored = (clone $valid)->whereIn('id_dsd', $tripIds->keys())->pluck('id_dsd')->countBy(fn ($idDsd) => $tripIds[$idDsd]);
        $data = $data->map(fn ($r) => array_merge($r, [
            'event_count' => $r['status'] === DriverMonthlyScore::FINAL ? $r['event_count'] : (int) ($totals[$r['syop_driver_id']] ?? 0),
            'scored_events' => (int) ($scored[$r['syop_driver_id']] ?? 0),
        ]));

        // Driver yang punya event alert tetapi belum punya skor bulanan resmi: tampil sebagai ESTIMASI di bawah peringkat.
        $branchFilter = $request->user()->isBranchScoped() ? (int) $request->user()->branch_id : ($request->filled('branch_id') ? (int) $request->query('branch_id') : null);
        $settings = $this->service->settingsFor($start);
        $estimates = $this->dashboard->alertDriverScores($branchFilter, $start, $start->copy()->endOfMonth())
            ->reject(fn ($d) => $rows->contains('syop_driver_id', $d['syop_driver_id']))->filter(fn ($d) => $d['events'] > 0)->sortBy('score')->values()
            ->map(fn ($d) => [
                'rank' => null, 'syop_driver_id' => $d['syop_driver_id'], 'driver_name' => $d['name'], 'branch' => $d['branch'], 'trips' => 0, 'km' => $d['km'],
                'scores' => ['safety' => $d['score']], 'final_score' => $d['score'], 'grade' => $this->service->grade((float) $d['score'], $settings), 'ranked' => false,
                'event_count' => $d['events'], 'scored_events' => $d['events'], 'has_zero_tolerance' => false, 'status' => 'ESTIMATE', 'provisional' => true, 'pending' => $d['pending'], 'km_source' => $d['km_source'],
            ]);
        $data = $data->concat($estimates)->values();
        $pending = $this->scoped(DriverScoreEvent::query()->where('review_status', DriverScoreEvent::NEW)
            ->whereBetween('occurred_at', [$start, $start->copy()->endOfMonth()]), $request)->count();

        // Belum ada driver berperingkat (jarak < minimum): rata-rata, grade, dan cabang memakai semua skor resmi
        // yang ada, ditandai sementara. Peringkat tetap mengikuti aturan jarak minimum.
        $scoredRows = $rows->whereNotNull('final_score');
        $interim = $ranked->isEmpty() && $scoredRows->isNotEmpty();
        $basis = $interim ? $scoredRows : $ranked;

        return response()->json([
            'period' => $period,
            'summary' => [
                'drivers' => $rows->count(),
                'ranked' => $ranked->count(),
                'insufficient_data' => $rows->count() - $ranked->count(),
                'average_score' => $basis->isEmpty() ? null : round($basis->avg('final_score'), 1),
                'grade_distribution' => collect(['A', 'B', 'C', 'D', 'E'])->mapWithKeys(fn ($g) => [$g => $basis->where('grade', $g)->count()]),
                'interim' => $interim,
                'min_km_month' => $settings['min_km_month'],
                'pending_events' => $pending,
                'estimated_drivers' => $estimates->count(),
                'zero_tolerance' => $rows->where('has_zero_tolerance', true)->count(),
                'total_km' => round($rows->sum('km')),
                'finalized' => $rows->isNotEmpty() && $rows->every(fn ($r) => $r->status === DriverMonthlyScore::FINAL),
                'branches' => $rows->groupBy('branch_id')->map(function ($g, $id) use ($branches, $interim) {
                    $b = $g->whereNotNull('final_score');
                    $b = $interim ? $b : $b->where('ranked', true);

                    return ['branch' => $branches[$id] ?? '-', 'drivers' => $g->count(), 'average_score' => $b->isEmpty() ? null : round($b->avg('final_score'), 1)];
                })->values(),
            ],
            'data' => $data,
        ]);
    }

    /** @return array<string, mixed> */
    private function monthlyRow(DriverMonthlyScore $r, $branches): array
    {
        return [
            'syop_driver_id' => $r->syop_driver_id, 'driver_name' => $r->driver_name, 'branch' => $branches[$r->branch_id] ?? null,
            'trips' => $r->trips, 'km' => round($r->km), 'scores' => $r->scores, 'final_score' => $r->final_score, 'grade' => $r->grade,
            'ranked' => $r->ranked, 'event_count' => $r->event_count, 'has_zero_tolerance' => $r->has_zero_tolerance, 'status' => $r->status,
        ];
    }

    /** GET /driver-scoring/drivers/{syopDriverId}?period — profil driver (FR-DRV-06). */
    public function driver(Request $request, int $syopDriverId)
    {
        $period = $this->period($request);
        $months = $this->scoped(DriverMonthlyScore::query()->where('syop_driver_id', $syopDriverId), $request)
            ->orderByDesc('period')->limit(6)->get()->reverse()->values();
        abort_if($months->isEmpty(), 404, 'Driver belum punya data penilaian.');

        $branches = Branch::query()->whereIn('id', $months->pluck('branch_id')->filter())->pluck('name', 'id');
        $current = $months->firstWhere('period', $period);
        $start = Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfDay();

        return response()->json([
            'period' => $period,
            'driver' => ['syop_driver_id' => $syopDriverId, 'name' => $months->last()->driver_name, 'branch' => $branches[$months->last()->branch_id] ?? null],
            'current' => $current ? $this->monthlyRow($current, $branches) : null,
            'trend' => $months->map(fn ($m) => ['period' => $m->period, 'final_score' => $m->final_score, 'grade' => $m->grade, 'km' => round($m->km)]),
            'trips' => DriverTripScore::query()->where('syop_driver_id', $syopDriverId)->where('period', $period)->orderByDesc('started_at')->get()
                ->map(fn ($t) => [
                    'id_dsd' => $t->id_dsd, 'no_spj' => $t->no_spj, 'nomor_do' => $t->nomor_do, 'customer' => $t->customer, 'plate' => $t->plate,
                    'started_at' => $t->started_at, 'km' => $t->km, 'scores' => $t->scores, 'points' => $t->points,
                    'final_score' => $t->final_score, 'grade' => $t->grade, 'has_zero_tolerance' => $t->has_zero_tolerance,
                ]),
            'events' => DriverScoreEvent::query()->where('syop_driver_id', $syopDriverId)
                ->whereBetween('occurred_at', [$start, $start->copy()->endOfMonth()])->orderByDesc('occurred_at')->limit(200)->get(),
        ]);
    }

    /** GET /driver-scoring/events?status&type&period&syop_driver_id&per_page — antrean review (FR-DRV-02). */
    public function events(Request $request)
    {
        $query = $this->scoped(DriverScoreEvent::query()->with(['reviewer:id,name', 'appeal:id,event_id,status'])->orderByDesc('occurred_at'), $request);
        if ($request->filled('status')) {
            $query->where('review_status', $request->query('status'));
        }
        if ($request->filled('type')) {
            $query->where('type', $request->query('type'));
        }
        if ($request->filled('syop_driver_id')) {
            $query->where('syop_driver_id', (int) $request->query('syop_driver_id'));
        }
        if ($request->filled('period')) {
            $start = Carbon::createFromFormat('Y-m-d', $this->period($request).'-01')->startOfDay();
            $query->whereBetween('occurred_at', [$start, $start->copy()->endOfMonth()]);
        }

        $page = $query->paginate(min(max($request->integer('per_page', 20), 1), 100));
        $names = DriverTripScore::query()->whereIn('syop_driver_id', $page->pluck('syop_driver_id'))->pluck('driver_name', 'syop_driver_id');

        return response()->json([
            'data' => $page->getCollection()->map(fn ($e) => $e->toArray() + ['driver_name' => $names[$e->syop_driver_id] ?? null]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()],
        ]);
    }

    /** PATCH /driver-scoring/events/{id}/review */
    public function review(Request $request, int $id)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([DriverScoreEvent::VALID, DriverScoreEvent::FALSE_ALARM, DriverScoreEvent::EXCLUDED])],
            'note' => ['nullable', 'string', 'max:500', Rule::requiredIf(fn () => in_array($request->input('status'), [DriverScoreEvent::FALSE_ALARM, DriverScoreEvent::EXCLUDED], true))],
        ]);

        $event = $this->scoped(DriverScoreEvent::query(), $request)->findOrFail($id);
        $result = $this->service->reviewEvent($event, $data['status'], $data['note'] ?? null, $request->user());
        if (! $result['ok']) {
            return response()->json(['message' => $result['message']], 422);
        }

        return response()->json($event->refresh());
    }

    /**
     * POST /driver-scoring/events/bulk-review — review banyak event sekaligus.
     * Dua cara: `ids` (centang, maks 500) atau `filter` {period, type?, syop_driver_id?} untuk SEMUA event berstatus NEW yang cocok (maks 5000).
     */
    public function bulkReview(Request $request)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([DriverScoreEvent::VALID, DriverScoreEvent::FALSE_ALARM, DriverScoreEvent::EXCLUDED])],
            'note' => ['nullable', 'string', 'max:500', Rule::requiredIf(fn () => in_array($request->input('status'), [DriverScoreEvent::FALSE_ALARM, DriverScoreEvent::EXCLUDED], true))],
            'ids' => ['nullable', 'array', 'max:500', 'required_without:filter'],
            'ids.*' => ['integer'],
            'filter' => ['nullable', 'array', 'required_without:ids'],
            'filter.period' => ['required_with:filter', 'date_format:Y-m'],
            'filter.type' => ['nullable', 'string', 'max:60'],
            'filter.syop_driver_id' => ['nullable', 'integer'],
        ]);

        $query = $this->scoped(DriverScoreEvent::query(), $request);
        if (! empty($data['ids'])) {
            $query->whereIn('id', $data['ids']);
        } else {
            $f = $data['filter'];
            $start = Carbon::createFromFormat('Y-m-d', $f['period'].'-01')->startOfDay();
            $query->where('review_status', DriverScoreEvent::NEW)->whereBetween('occurred_at', [$start, $start->copy()->endOfMonth()]);
            if (! empty($f['type'])) {
                $query->where('type', $f['type']);
            }
            if (! empty($f['syop_driver_id'])) {
                $query->where('syop_driver_id', (int) $f['syop_driver_id']);
            }
            $query->limit(5000);
        }

        $result = $this->service->bulkReview($query->get(), $data['status'], $data['note'] ?? null, $request->user());

        return response()->json($result);
    }

    /** GET /driver-scoring/config */
    public function config(Request $request)
    {
        $current = DriverScoreConfig::query()->whereDate('effective_from', '<=', now())->orderByDesc('effective_from')->orderByDesc('id')->first();
        $upcoming = DriverScoreConfig::query()->whereDate('effective_from', '>', now())->orderBy('effective_from')->first();

        return response()->json([
            'current' => ['settings' => $this->service->settingsFor(now()), 'effective_from' => $current?->effective_from?->toDateString(), 'is_default' => $current === null],
            'upcoming' => $upcoming ? ['settings' => $upcoming->settings, 'effective_from' => $upcoming->effective_from->toDateString()] : null,
            'history' => DriverScoreConfig::query()->with('author:id,name')->orderByDesc('id')->limit(20)->get()
                ->map(fn ($c) => ['id' => $c->id, 'effective_from' => $c->effective_from->toDateString(), 'note' => $c->note, 'author' => $c->author?->name, 'created_at' => $c->created_at]),
        ]);
    }

    /** PUT /driver-scoring/config — versi baru berlaku mulai tanggal 1 bulan berikutnya (BR-10). */
    public function updateConfig(Request $request)
    {
        $data = $request->validate([
            'weights' => ['required', 'array'],
            'weights.*' => ['required', 'numeric', 'min:0', 'max:100'],
            'active_categories' => ['required', 'array', 'min:1'],
            'active_categories.*' => [Rule::in(ScoringDefaults::CATEGORIES)],
            'scale' => ['required', 'numeric', 'min:0.1', 'max:20'],
            'min_km_floor' => ['required', 'numeric', 'min:1', 'max:5000'],
            'min_km_month' => ['required', 'numeric', 'min:0', 'max:20000'],
            'speeding_min_kmh' => ['required', 'numeric', 'min:40', 'max:200'],
            'auto_valid_days' => ['required', 'integer', 'min:1', 'max:30'],
            'grades' => ['required', 'array'],
            'grades.A' => ['required', 'numeric', 'between:0,100'],
            'grades.B' => ['required', 'numeric', 'between:0,100'],
            'grades.C' => ['required', 'numeric', 'between:0,100'],
            'grades.D' => ['required', 'numeric', 'between:0,100'],
            'types' => ['required', 'array'],
            'types.*.points' => ['required', 'numeric', 'min:0', 'max:100'],
            'types.*.level' => ['required', 'integer', 'in:1,2'],
            'types.*.review' => ['required', 'in:auto,manual'],
            'types.*.zero_tolerance' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        if (abs(collect($data['weights'])->sum() - 100) > 0.001) {
            return response()->json(['message' => 'Total bobot semua kategori harus 100.', 'errors' => ['weights' => ['Total bobot harus 100.']]], 422);
        }
        $g = $data['grades'];
        if (! ($g['A'] > $g['B'] && $g['B'] > $g['C'] && $g['C'] > $g['D'])) {
            return response()->json(['message' => 'Ambang grade harus menurun: A > B > C > D.', 'errors' => ['grades' => ['Ambang grade harus menurun.']]], 422);
        }

        $base = $this->service->settingsFor(now());
        $types = $base['types'];
        foreach ($data['types'] as $key => $values) {
            if (isset($types[$key])) {
                $types[$key] = array_merge($types[$key], $values);
            }
        }
        $settings = array_merge($base, collect($data)->except(['note', 'types'])->all(), ['types' => $types]);

        $config = DriverScoreConfig::query()->create([
            'effective_from' => now()->addMonthNoOverflow()->startOfMonth(), 'settings' => $settings, 'note' => $data['note'] ?? null, 'created_by' => $request->user()->id,
        ]);

        return response()->json(['id' => $config->id, 'effective_from' => $config->effective_from->toDateString()], 201);
    }

    /** POST /driver-scoring/sync — tarik data trip dari OSPOD & hitung ulang. */
    public function sync(Request $request)
    {
        $days = min(max($request->integer('days', 14), 1), 60);
        $result = $this->service->syncFromOspod(now()->subDays($days)->startOfDay(), now());

        return response()->json($result, $result['ok'] ? 200 : 502);
    }

    /** POST /driver-scoring/periods/{period}/finalize */
    public function finalize(Request $request, string $period)
    {
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period), 404);
        $result = $this->service->finalizePeriod($period, $request->user(), $request->boolean('force'));

        return response()->json($result, $result['ok'] ? 200 : 422);
    }
}
