<?php

namespace App\Modules\Monitoring\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\Monitoring\Models\CustomerProfile;
use App\Modules\Monitoring\Models\Geofence;
use App\Modules\Monitoring\Models\MonitoringShift;
use App\Modules\Monitoring\Models\ShiftAssignment;
use App\Modules\Monitoring\Models\TelematicsDevice;
use App\Modules\Monitoring\Models\TripFact;
use App\Modules\Monitoring\Services\AlertNotifier;
use App\Modules\Monitoring\Services\GeofenceService;
use App\Modules\Monitoring\Services\SettingsService;
use Illuminate\Http\Request;

/** Pengaturan Monitoring: target/ambang, geofence, shift & penugasan, profil customer, status perangkat. */
class MonitoringSettingsController extends Controller
{
    public function __construct(private readonly SettingsService $settings) {}

    public function settings()
    {
        return response()->json(['data' => $this->settings->all()]);
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate([
            'targets' => ['sometimes', 'array'], 'targets.*' => ['numeric', 'min:0'],
            'alert_sla_minutes' => ['sometimes', 'array'], 'alert_sla_minutes.*' => ['integer', 'min:1', 'max:10080'],
            'thresholds' => ['sometimes', 'array'], 'thresholds.*' => ['numeric', 'min:0'],
            'fuel_baseline_kml' => ['sometimes', 'array'], 'fuel_baseline_kml.*' => ['numeric', 'min:0.1'],
            'mceasy_fuel_kml_by_type' => ['sometimes', 'array', 'max:100'], 'mceasy_fuel_kml_by_type.*' => ['numeric', 'min:0.1', 'max:50'],
            'voice_presets' => ['sometimes', 'array', 'max:10'], 'voice_presets.*' => ['string', 'max:120'],
            'notify' => ['sometimes', 'array'], 'notify.enabled' => ['boolean'], 'notify.min_severity' => ['in:low,medium,high,critical'], 'notify.escalate_on_sla_breach' => ['boolean'],
            'notify.telegram_chat_id' => ['nullable', 'string', 'max:60'], 'notify.whatsapp_numbers' => ['array', 'max:20'], 'notify.whatsapp_numbers.*' => ['string', 'max:20'],
            'notify.by_branch' => ['array'], 'notify.by_branch.*.telegram_chat_id' => ['nullable', 'string', 'max:60'], 'notify.by_branch.*.whatsapp_numbers' => ['array', 'max:20'], 'notify.by_branch.*.whatsapp_numbers.*' => ['string', 'max:20'],
            'markers' => ['sometimes', 'array', 'max:20'], 'markers.*.date' => ['required', 'date'], 'markers.*.label' => ['required', 'string', 'max:80'],
        ]);
        foreach ($data as $key => $value) {
            $this->settings->set($key, $value);
        }

        return response()->json(['data' => $this->settings->all()]);
    }

    /** POST /monitoring/notify-test — kirim pesan uji ke penerima yang terkonfigurasi (cabang user, atau umum). */
    public function notifyTest(Request $request, AlertNotifier $notifier)
    {
        $branch = $request->user()->isBranchScoped() ? $request->user()->branch_id : ($request->filled('branch_id') ? (int) $request->input('branch_id') : null);
        $to = $notifier->recipients($branch);
        abort_if($to['telegram'] === null && $to['whatsapp'] === [], 422, 'Belum ada penerima (Telegram chat id / nomor WhatsApp) yang diisi.');

        return response()->json(['data' => $notifier->send('✅ Tes notifikasi TMS Pro Energi — jika pesan ini sampai, alert kritis akan dikirim ke sini.', $branch)]);
    }

    // Geofence
    public function geofences()
    {
        return response()->json(['data' => Geofence::query()->orderBy('type')->orderBy('name')->get()]);
    }

    /** @return array<string, mixed> */
    private function geofenceRules(): array
    {
        return [
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'], 'name' => ['required', 'string', 'max:120'],
            'type' => ['required', 'in:pool,depot,terminal,customer,site,rest_area'], 'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'], 'radius_m' => ['required', 'integer', 'min:20', 'max:20000'], 'active' => ['boolean'],
        ];
    }

    public function storeGeofence(Request $request, GeofenceService $geo)
    {
        $g = Geofence::query()->create($request->validate($this->geofenceRules()));
        $geo->forget();

        return response()->json($g, 201);
    }

    public function updateGeofence(Request $request, int $id, GeofenceService $geo)
    {
        $g = Geofence::query()->findOrFail($id);
        $g->update($request->validate($this->geofenceRules()));
        $geo->forget();

        return response()->json($g);
    }

    public function destroyGeofence(int $id)
    {
        Geofence::query()->findOrFail($id)->delete();

        return response()->json(['ok' => true]);
    }

    // Shift & penugasan
    public function shifts(Request $request)
    {
        $date = $request->query('date', today()->toDateString());

        return response()->json(['data' => [
            'shifts' => MonitoringShift::query()->orderBy('start_time')->get(),
            'assignments' => ShiftAssignment::query()->whereDate('date', $date)->with('user:id,name')->get(),
            'users' => User::query()->orderBy('name')->get(['id', 'name', 'branch_id']),
        ]]);
    }

    public function storeShift(Request $request)
    {
        return response()->json(MonitoringShift::query()->create($request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'], 'name' => ['required', 'string', 'max:60'],
            'start_time' => ['required', 'date_format:H:i'], 'end_time' => ['required', 'date_format:H:i'],
        ])), 201);
    }

    public function destroyShift(int $id)
    {
        MonitoringShift::query()->findOrFail($id)->delete();

        return response()->json(['ok' => true]);
    }

    public function assign(Request $request)
    {
        $d = $request->validate(['shift_id' => ['required', 'exists:monitoring_shifts,id'], 'user_id' => ['required', 'exists:users,id'], 'date' => ['required', 'date']]);

        return response()->json(ShiftAssignment::query()->firstOrCreate($d), 201);
    }

    public function unassign(int $id)
    {
        ShiftAssignment::query()->findOrFail($id)->delete();

        return response()->json(['ok' => true]);
    }

    // Profil customer (segmen & window time)
    public function customers()
    {
        $profiles = CustomerProfile::query()->get()->keyBy('customer_name');
        $names = TripFact::query()->whereNotNull('customer')->distinct()->pluck('customer')->merge($profiles->keys())->unique()->sort()->values();

        return response()->json(['data' => $names->map(fn ($n) => [
            'customer_name' => $n, 'segment' => $profiles[$n]->segment ?? null,
            'window_start' => isset($profiles[$n]->window_start) ? substr($profiles[$n]->window_start, 0, 5) : null,
            'window_end' => isset($profiles[$n]->window_end) ? substr($profiles[$n]->window_end, 0, 5) : null,
        ])]);
    }

    public function saveCustomer(Request $request)
    {
        $d = $request->validate([
            'customer_name' => ['required', 'string', 'max:150'], 'segment' => ['nullable', 'in:tambang,industri,perkebunan,marine,lainnya'],
            'window_start' => ['nullable', 'date_format:H:i'], 'window_end' => ['nullable', 'date_format:H:i'],
        ]);

        return response()->json(CustomerProfile::query()->updateOrCreate(['customer_name' => $d['customer_name']], $d));
    }

    // Perangkat
    public function devices(Request $request)
    {
        $offline = (int) $this->settings->get('thresholds')['device_offline_minutes'];
        $q = TelematicsDevice::query()->orderBy('plate');
        if ($request->user()->isBranchScoped()) {
            $q->whereIn('plate', Fleet::query()->where('branch_id', $request->user()->branch_id)->pluck('plate_number'));
        }

        return response()->json(['data' => $q->get()->map(fn ($d) => $d->toArray() + [
            'online' => $d->last_seen_at !== null && $d->last_seen_at->gt(now()->subMinutes($offline)),
        ])]);
    }
}
