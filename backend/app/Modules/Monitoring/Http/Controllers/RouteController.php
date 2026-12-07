<?php

namespace App\Modules\Monitoring\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Monitoring\Models\Route;
use App\Modules\Monitoring\Models\TripFact;
use App\Modules\Monitoring\Services\RouteService;
use Illuminate\Http\Request;

class RouteController extends Controller
{
    public function __construct(private readonly RouteService $routes) {}

    public function index()
    {
        $counts = TripFact::query()->whereNotNull('route_id')->selectRaw('route_id, count(*) as n')->groupBy('route_id')->pluck('n', 'route_id');

        return response()->json(['data' => Route::query()->orderBy('name')->get()->map(fn (Route $r) => $r->toArray() + ['trips' => (int) ($counts[$r->id] ?? 0)])]);
    }

    public function suggestions(Request $request)
    {
        return response()->json(['data' => $this->routes->suggest($request->filled('branch_id') ? (int) $request->query('branch_id') : null)]);
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'], 'name' => ['nullable', 'string', 'max:160'],
            'origin' => ['required', 'string', 'max:160'], 'destination' => ['required', 'string', 'max:160'],
            'std_km' => ['required', 'numeric', 'min:1', 'max:5000'], 'tolerance_pct' => ['integer', 'min:1', 'max:100'],
            'baseline_kml' => ['nullable', 'numeric', 'min:0.5', 'max:30'], 'active' => ['boolean'],
        ];
    }

    public function store(Request $request)
    {
        $d = $request->validate($this->rules());
        $d['name'] = ($d['name'] ?? null) ?: "{$d['origin']} → {$d['destination']}";
        $d['origin_key'] = RouteService::key($d['origin']);
        $d['destination_key'] = RouteService::key($d['destination']);
        abort_if(Route::query()->where('origin_key', $d['origin_key'])->where('destination_key', $d['destination_key'])->exists(), 422, 'Rute dengan titik muat dan tujuan yang sama sudah ada.');
        $route = Route::query()->create($d);
        $this->relink($route);

        return response()->json($route, 201);
    }

    public function update(Request $request, int $id)
    {
        $route = Route::query()->findOrFail($id);
        $d = $request->validate($this->rules());
        $d['name'] = ($d['name'] ?? null) ?: "{$d['origin']} → {$d['destination']}";
        $d['origin_key'] = RouteService::key($d['origin']);
        $d['destination_key'] = RouteService::key($d['destination']);
        $route->update($d);
        $this->relink($route);

        return response()->json($route);
    }

    public function destroy(int $id)
    {
        Route::query()->findOrFail($id)->delete();

        return response()->json(['message' => 'Rute dihapus.']);
    }

    /** Hubungkan trip lama yang titik muat/tujuannya cocok dengan rute ini. */
    private function relink(Route $route): void
    {
        TripFact::query()->whereNull('route_id')->whereNotNull('origin')->whereNotNull('destination')->get()
            ->filter(fn (TripFact $t) => RouteService::key($t->origin) === $route->origin_key && RouteService::key($t->destination) === $route->destination_key)
            ->each(fn (TripFact $t) => $t->update(['route_id' => $route->id]));
    }
}
