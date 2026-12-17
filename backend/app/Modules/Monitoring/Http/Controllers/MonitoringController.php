<?php

namespace App\Modules\Monitoring\Http\Controllers;

use App\Modules\Monitoring\Services\ReverseGeocoder;
use App\Modules\Fleet\Models\Fleet;
use App\Http\Controllers\Controller;
use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Services\AlertService;
use App\Modules\Monitoring\Services\DashboardService;
use App\Modules\Monitoring\Services\IntercomService;
use App\Modules\Monitoring\Services\LiveStreamService;
use App\Modules\Monitoring\Services\McEasyDashboardService;
use App\Modules\Monitoring\Services\McEasyLiveMapService;
use App\Modules\Monitoring\Services\TripTrailService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class MonitoringController extends Controller
{
    public function __construct(private readonly DashboardService $dashboards, private readonly AlertService $alerts, private readonly LiveStreamService $live) {}

    /** GET /monitoring/intercom?plate= — kemampuan intercom unit + pesan cepat */
    public function intercomInfo(Request $request, IntercomService $intercom)
    {
        $plate = trim((string) $request->query('plate'));
        abort_if($plate === '', 422, 'Plat wajib diisi.');

        return response()->json(['data' => $intercom->info($request->user(), $plate)]);
    }

    /** POST /monitoring/intercom/voice {plate, text} — bacakan pesan di speaker kabin */
    public function intercomVoice(Request $request, IntercomService $intercom)
    {
        $d = $request->validate(['plate' => ['required', 'string', 'max:20'], 'text' => ['required', 'string', 'min:3', 'max:120']]);
        $r = $intercom->voice($request->user(), $d['plate'], $d['text']);

        return response()->json(['data' => $r], $r['result'] === 'failed' ? 502 : ($r['result'] === 'unavailable' ? 422 : 200));
    }

    /** POST /monitoring/intercom/talk-log {plate, seconds, demo} — catat sesi bicara langsung */
    public function intercomTalkLog(Request $request, IntercomService $intercom)
    {
        $d = $request->validate(['plate' => ['required', 'string', 'max:20'], 'seconds' => ['required', 'integer', 'min:0', 'max:3600'], 'demo' => ['boolean']]);
        $intercom->logTalk($request->user(), $d['plate'], $d['seconds'], (bool) ($d['demo'] ?? false));

        return response()->json(['message' => 'Tercatat.']);
    }

    /** GET /monitoring/live-stream?plate=… — alamat siaran langsung kamera unit */
    public function liveStream(Request $request)
    {
        $plate = trim((string) $request->query('plate'));
        abort_if($plate === '', 422, 'Plat wajib diisi.');

        return response()->json(['data' => $this->live->forPlate($request->user(), $plate)]);
    }

    /** GET /monitoring/live-map?branch_id — link peta McEasy untuk disematkan (null bila tidak tersedia). */
    public function liveMap(Request $request, McEasyLiveMapService $map)
    {
        return response()->json(['data' => ['url' => $map->linkFor($request->user(), $request->filled('branch_id') ? (int) $request->query('branch_id') : null)]]);
    }

    /** GET /monitoring/mceasy/overview?branch_id — status unit + 7 hari terakhir (tab Kendaraan/Bahan Bakar). */
    public function mceasyOverview(Request $request, McEasyDashboardService $dash)
    {
        return response()->json(['data' => $dash->overview($request->user(), $request->filled('branch_id') ? (int) $request->query('branch_id') : null)]);
    }

    /** GET /monitoring/mceasy/summary?month=YYYY-MM&branch_id — rangkuman bulanan (tab Rangkuman). */
    public function mceasySummary(Request $request, McEasyDashboardService $dash)
    {
        $d = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        return response()->json(['data' => $dash->summary($request->user(), $request->filled('branch_id') ? (int) $request->query('branch_id') : null, $d['month'] ?? now('Asia/Jakarta')->format('Y-m'))]);
    }

    /** GET /monitoring/mceasy/fuel?from&to&branch_id — tab Bahan Bakar (maks 62 hari; default 7 hari terakhir). */
    public function mceasyFuel(Request $request, McEasyDashboardService $dash)
    {
        $d = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'], 'type' => ['nullable', 'string', 'max:120'], 'plate' => ['nullable', 'string', 'max:30']]);
        $to = isset($d['to']) ? Carbon::parse($d['to'], 'Asia/Jakarta')->endOfDay() : now('Asia/Jakarta');
        $from = isset($d['from']) ? Carbon::parse($d['from'], 'Asia/Jakarta')->startOfDay() : $to->copy()->subDays(6)->startOfDay();
        abort_if($from->diffInDays($to) > 62, 422, 'Rentang maksimal 62 hari.');

        return response()->json(['data' => $dash->fuel($request->user(), $request->filled('branch_id') ? (int) $request->query('branch_id') : null, $from, $to, $d['type'] ?? null, $d['plate'] ?? null)]);
    }

    /** GET /monitoring/reports — daftar 31 laporan + pilihan plat dan geolokasi. */
    public function reportCatalog(Request $request, \App\Modules\Monitoring\Services\McEasyReportService $reports)
    {
        $branch = $request->filled('branch_id') ? (int) $request->query('branch_id') : null;

        return response()->json(['data' => ['reports' => $reports->catalog(), 'plates' => $reports->plates($request->user(), $branch), 'geofences' => $reports->geofences()]]);
    }

    /** GET /monitoring/mceasy/geofences — geofence McEasy (lingkaran/poligon) untuk digambar di peta TMS. */
    public function mceasyGeofences(\App\Modules\Monitoring\Services\McEasyGeofenceService $svc)
    {
        return response()->json(['data' => $svc->all()]);
    }

    /** GET /monitoring/daily-summary?branch_id — angka alert hari ini (WIB) untuk disalin sebagai laporan harian HO. */
    public function dailySummary(Request $request)
    {
        $user = $request->user();
        $start = now('Asia/Jakarta')->startOfDay()->setTimezone('UTC');
        $q = Alert::query()->where('occurred_at', '>=', $start);
        if ($user->isBranchScoped()) {
            $q->where('branch_id', $user->branch_id);
        } elseif ($request->filled('branch_id')) {
            $q->where('branch_id', (int) $request->query('branch_id'));
        }
        $all = $q->get(['id', 'type', 'severity', 'status', 'title', 'plate', 'driver_name', 'occurred_at', 'sla_due_at']);
        $open = $all->where('status', '!=', 'CLOSED');

        return response()->json(['data' => [
            'date' => now('Asia/Jakarta')->toDateString(),
            'total' => $all->count(),
            'open' => $open->count(),
            'closed' => $all->count() - $open->count(),
            'by_severity' => collect(['critical', 'high', 'medium', 'low'])->mapWithKeys(fn ($s) => [$s => $all->where('severity', $s)->count()])->all(),
            'sla_late' => $open->where('status', 'NEW')->filter(fn ($a) => $a->sla_due_at && $a->sla_due_at->isPast())->count(),
            'sos' => $all->where('type', 'sos')->count(),
            'offline_open' => $open->where('type', 'device_offline')->count(),
            'gps_security' => $all->whereIn('type', ['gps_removal_high', 'gps_removal_suspect', 'device_low_power'])->count(),
            'critical' => $open->where('severity', 'critical')->sortByDesc('occurred_at')->take(10)->map(fn ($a) => [
                'title' => $a->title, 'plate' => $a->plate, 'driver_name' => $a->driver_name, 'status' => $a->status, 'occurred_at' => $a->occurred_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
            ])->values()->all(),
            'top_types' => $all->groupBy('title')->map->count()->sortDesc()->take(5)->map(fn ($n, $title) => ['title' => (string) $title, 'count' => $n])->values()->all(),
        ]]);
    }

    /** POST /alerts/bulk-close {ids[], resolution} — tutup banyak alert sekaligus (dalam cakupan cabang user). */
    public function bulkClose(Request $request)
    {
        $d = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer'], 'resolution' => ['required', 'string', 'max:500']]);
        $q = Alert::query()->whereIn('id', $d['ids']);
        if ($request->user()->isBranchScoped()) {
            $q->where(fn ($w) => $w->where('branch_id', $request->user()->branch_id)->orWhereNull('branch_id'));
        }
        $closed = 0;
        foreach ($q->where('status', '!=', 'CLOSED')->get() as $alert) {
            $this->alerts->close($alert, $request->user(), $d['resolution']);
            $closed++;
        }

        return response()->json(['data' => ['closed' => $closed, 'skipped' => count($d['ids']) - $closed]]);
    }

    /** GET /monitoring/mceasy/notifications?from&to&plate&alert_code&page&per_page — semua notifikasi McEasy apa adanya. */
    public function mceasyNotifications(Request $request, \App\Modules\Monitoring\Services\McEasyNotificationService $svc)
    {
        $d = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'], 'plate' => ['nullable', 'string', 'max:30'], 'alert_code' => ['nullable', 'integer'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:5', 'max:100']]);
        $to = isset($d['to']) ? Carbon::parse($d['to'], 'Asia/Jakarta')->endOfDay() : now('Asia/Jakarta');
        $from = isset($d['from']) ? Carbon::parse($d['from'], 'Asia/Jakarta')->startOfDay() : $to->copy()->subDays(1)->startOfDay();
        abort_if($from->diffInDays($to) > 31, 422, \App\Modules\Monitoring\Services\ReportText::tr('Rentang maksimal 31 hari.'));

        return response()->json(['data' => $svc->list($request->user(), $request->filled('branch_id') ? (int) $request->query('branch_id') : null, $from, $to, $d['plate'] ?? null, isset($d['alert_code']) ? (int) $d['alert_code'] : null, (int) ($d['page'] ?? 1), (int) ($d['per_page'] ?? 25))]);
    }

    /** GET /monitoring/reports/{key}?from&to&plate&geofence_id[&format=csv] */
    public function reportRun(Request $request, string $key, \App\Modules\Monitoring\Services\McEasyReportService $reports)
    {
        $d = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'], 'plate' => ['nullable', 'string', 'max:30'], 'geofence_id' => ['nullable', 'integer'], 'format' => ['nullable', 'in:json,csv']]);
        $to = isset($d['to']) ? Carbon::parse($d['to'], 'Asia/Jakarta')->endOfDay() : now('Asia/Jakarta');
        $from = isset($d['from']) ? Carbon::parse($d['from'], 'Asia/Jakarta')->startOfDay() : $to->copy()->subDays(6)->startOfDay();
        abort_if($from->diffInDays($to) > 62, 422, \App\Modules\Monitoring\Services\ReportText::tr('Rentang maksimal 62 hari.'));

        $result = $reports->run($key, $request->user(), $request->filled('branch_id') ? (int) $request->query('branch_id') : null, $from, $to, $d['plate'] ?? null, isset($d['geofence_id']) ? (int) $d['geofence_id'] : null);
        $result['from'] = $from->toDateString();
        $result['to'] = $to->toDateString();

        if (($d['format'] ?? 'json') !== 'csv') {
            return response()->json(['data' => $result]);
        }

        // CSV dengan BOM supaya Excel membaca UTF-8; sel diawali = + - @ diberi tanda kutip agar tidak dieksekusi sebagai rumus.
        $safe = fn ($v) => is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && ! is_numeric($v) && ! preg_match('/^-$/', $v) ? "'".$v : $v;
        $name = 'laporan-'.$key.'-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv';

        return response()->streamDownload(function () use ($result, $safe) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_column($result['columns'], 'label'));
            foreach ($result['rows'] as $row) {
                fputcsv($out, array_map(fn ($c) => $safe($row[$c['key']] ?? ''), $result['columns']));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** GET /monitoring/trail-units — plat yang boleh dilihat jalurnya. */
    public function trailUnits(Request $request, TripTrailService $trail)
    {
        return response()->json(['data' => $trail->units($request->user())]);
    }

    /** GET /monitoring/trail?plate&start&end — jalur perjalanan dari McEasy (maks 48 jam). */
    public function trail(Request $request, TripTrailService $trail)
    {
        $d = $request->validate(['plate' => ['required', 'string', 'max:20'], 'start' => ['required', 'date'], 'end' => ['required', 'date', 'after:start']]);

        return response()->json(['data' => $trail->trail($request->user(), $d['plate'], \Illuminate\Support\Carbon::parse($d['start']), \Illuminate\Support\Carbon::parse($d['end']))]);
    }

    /** GET /monitoring/video-history?plate&channel&start&end — waktu setempat, maksimal 6 jam. */
    public function videoHistory(Request $request)
    {
        $data = $request->validate([
            'plate' => ['required', 'string', 'max:20'],
            'channel' => ['required', 'integer', 'between:1,8'],
            'start' => ['required', 'date'],
            'end' => ['required', 'date', 'after:start'],
        ]);
        $start = \Illuminate\Support\Carbon::parse($data['start']);
        $end = \Illuminate\Support\Carbon::parse($data['end']);
        abort_if($start->diffInMinutes($end) > 360, 422, 'Rentang waktu maksimal 6 jam.');

        return response()->json(['data' => $this->live->historyFor($request->user(), $data['plate'], (int) $data['channel'], $start, $end)]);
    }

    /** GET /monitoring/cameras — unit berkamera + status online. */
    public function cameras(Request $request)
    {
        return response()->json(['data' => $this->live->cameras($request->user())]);
    }

    private function period(Request $r): string
    {
        $p = (string) $r->query('period', now()->format('Y-m'));

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $p) ? $p : now()->format('Y-m');
    }

    /** GET /dashboards/{pillar}?branch_id&period|date — pillar: monitoring | safety | fleet | customer */
    public function dashboard(Request $request, string $pillar)
    {
        $branch = $this->dashboards->branchFor($request->user(), $request->filled('branch_id') ? (int) $request->query('branch_id') : null);

        return response()->json(['branch_id' => $branch, 'data' => match ($pillar) {
            'monitoring' => $this->dashboards->monitoring($request->user(), $branch),
            'safety' => $this->dashboards->safety($branch, $request->query('date')),
            'fleet' => $this->dashboards->fleet($branch, $this->period($request)),
            'customer' => $this->dashboards->customer($branch, $this->period($request)),
            default => abort(404),
        }]);
    }

    /** GET /alerts?status=open|closed|all&severity&type&per_page */
    public function alertIndex(Request $request)
    {
        $user = $request->user();
        $q = Alert::query()->with(['acknowledger:id,name', 'handler:id,name'])->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END")->orderByDesc('occurred_at');
        if ($user->isBranchScoped()) {
            $q->where('branch_id', $user->branch_id);
        } elseif ($request->filled('branch_id')) {
            $q->where('branch_id', (int) $request->query('branch_id'));
        }
        match ($request->query('status', 'open')) {
            'closed' => $q->where('status', 'CLOSED'),
            'all' => null,
            default => $q->where('status', '!=', 'CLOSED'),
        };
        foreach (['severity', 'type'] as $f) {
            if ($request->filled($f)) {
                $q->where($f, $request->query($f));
            }
        }
        $page = $q->paginate(min(max($request->integer('per_page', 25), 1), 100));

        return response()->json(['data' => $page->items(), 'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    /** GET /monitoring/media?plate&type&from&to&page — galeri video/foto kejadian dari alert kendaraan. */
    public function mediaIndex(Request $request)
    {
        $d = $request->validate([
            'plate' => ['nullable', 'string', 'max:30'], 'type' => ['nullable', 'string', 'max:60'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $base = Alert::query()->where(fn ($w) => $w->whereNotNull('video_url')->orWhereNotNull('detail->foto'));
        if ($request->user()->isBranchScoped()) {
            $base->where(fn ($w) => $w->where('branch_id', $request->user()->branch_id)->orWhereNull('branch_id'));
        }
        $plates = (clone $base)->whereNotNull('plate')->distinct()->orderBy('plate')->pluck('plate');
        $types = (clone $base)->orderByDesc('occurred_at')->limit(1000)->get(['type', 'title'])->unique('type')
            ->map(fn ($a) => ['value' => $a->type, 'title' => $a->title])->sortBy('title')->values();

        $q = (clone $base)->orderByDesc('occurred_at');
        foreach (['plate', 'type'] as $f) {
            if (! empty($d[$f])) {
                $q->where($f, $d[$f]);
            }
        }
        if (! empty($d['from'])) {
            $q->where('occurred_at', '>=', Carbon::parse($d['from'], 'Asia/Jakarta')->startOfDay()->utc());
        }
        if (! empty($d['to'])) {
            $q->where('occurred_at', '<=', Carbon::parse($d['to'], 'Asia/Jakarta')->endOfDay()->utc());
        }
        $page = $q->paginate(24);
        $fleets = Fleet::query()->whereIn('plate_number', collect($page->items())->pluck('plate')->filter()->unique())
            ->get(['plate_number', 'brand', 'model', 'fleet_type'])->keyBy('plate_number');

        return response()->json([
            'data' => collect($page->items())->map(fn (Alert $a) => [
                'id' => $a->id, 'plate' => $a->plate, 'type' => $a->type, 'title' => $a->title, 'severity' => $a->severity,
                'occurred_at' => $a->occurred_at->toIso8601String(), 'has_video' => (bool) $a->video_url, 'has_photo' => ! empty($a->detail['foto']),
                'channel' => $this->cameraChannel($a), 'latitude' => $a->latitude !== null ? (float) $a->latitude : null, 'longitude' => $a->longitude !== null ? (float) $a->longitude : null,
                'geofence' => $a->detail['geofence'] ?? null, 'address' => $a->detail['alamat'] ?? null, 'driver_name' => $a->driver_name ?: ($a->detail['mceasy_driver_name'] ?? null),
                'vehicle_type' => ($f = $fleets[$a->plate] ?? null) ? implode(' / ', array_filter([$f->fleet_type, $f->model, $f->brand])) : null,
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'plates' => $plates, 'types' => $types, 'web_url' => config('telematics.vendors.mceasy.web_media_url'),
        ]);
    }

    /** GET /monitoring/media/{id} — tautan video/foto yang masih berlaku dan alamat kejadian. */
    public function mediaShow(Request $request, int $id)
    {
        return response()->json(['data' => $this->live->freshAlertMedia($this->findAlert($request, $id))]);
    }

    /** GET /monitoring/media/{id}/address — nama jalan kejadian; disimpan di alert supaya hanya dicari sekali. */
    public function mediaAddress(Request $request, int $id, ReverseGeocoder $geocoder)
    {
        $alert = $this->findAlert($request, $id);
        $address = $alert->detail['alamat'] ?? null;
        if (! $address) {
            $address = $geocoder->address($alert->latitude !== null ? (float) $alert->latitude : null, $alert->longitude !== null ? (float) $alert->longitude : null);
            if ($address) {
                $alert->forceFill(['detail' => ($alert->detail ?? []) + ['alamat' => $address]])->save();
            }
        }

        return response()->json(['data' => ['address' => $address]]);
    }

    /** Nomor kamera dari nama file McEasy: HW_<imei>_<mulai>_<selesai>_<zona>_<kamera>.mp4 */
    private function cameraChannel(Alert $alert): ?int
    {
        foreach ([$alert->video_url, $alert->detail['foto'] ?? null] as $url) {
            $file = basename((string) parse_url((string) $url, PHP_URL_PATH));
            if (preg_match('/_\d{14}_(?:\d{14}_)?-?\d+_(\d{1,2})\.\w+$/', $file, $m)) {
                return (int) $m[1];
            }
        }

        return null;
    }

    /** GET /alerts/{id}/video — tautan klip yang masih berlaku (diminta ulang ke vendor). */
    public function alertVideo(Request $request, int $id)
    {
        return response()->json(['data' => ['url' => $this->live->freshAlertVideo($this->findAlert($request, $id))]]);
    }

    private function findAlert(Request $request, int $id): Alert
    {
        $q = Alert::query();
        if ($request->user()->isBranchScoped()) {
            $q->where(fn ($w) => $w->where('branch_id', $request->user()->branch_id)->orWhereNull('branch_id'));
        }

        return $q->findOrFail($id);
    }

    public function acknowledge(Request $request, int $id)
    {
        return response()->json($this->alerts->acknowledge($this->findAlert($request, $id), $request->user())->refresh());
    }

    public function handle(Request $request, int $id)
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return response()->json($this->alerts->handle($this->findAlert($request, $id), $request->user(), $data['note'] ?? null)->refresh());
    }

    public function close(Request $request, int $id)
    {
        $data = $request->validate(['resolution' => ['required', 'string', 'max:500']]);

        return response()->json($this->alerts->close($this->findAlert($request, $id), $request->user(), $data['resolution'])->refresh());
    }
}
