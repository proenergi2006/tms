<?php

namespace App\Modules\Monitoring\Services;

use App\Models\User;
use App\Modules\MasterData\Models\Branch;
use App\Modules\Monitoring\Models\ShareLink;
use App\Modules\Monitoring\Models\ShareLinkLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Tautan berbagi Control Tower untuk management (lihat-saja, tanpa login, TANPA kamera).
 * Token acak + PIN 6 digit (hash di DB); satu PIN dipakai satu orang: hanya satu sesi aktif.
 * Data yang keluar sudah disaring: tanpa video/foto, tanpa nomor HP, nama driver jadi inisial.
 */
class ShareLinkService
{
    /** Sesi dianggap ditinggalkan bila tidak ada permintaan selama ini; perangkat lain baru boleh masuk. */
    public const SESSION_IDLE_SECONDS = 120;

    public const MAX_WRONG_PINS = 5;

    public function __construct(private readonly DashboardService $dashboards, private readonly McEasyGeofenceService $mcFences, private readonly McEasyLiveMapService $liveMap, private readonly LiveStreamService $live) {}

    /** @return array{link: ShareLink, token: string, pin: string} token dan PIN hanya tersedia saat ini. */
    public function create(User $by, string $label, ?int $branchId, int $days, bool $camera = false): array
    {
        $token = Str::random(40);
        $pin = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $link = ShareLink::create([
            'token_hash' => hash('sha256', $token), 'pin_hash' => Hash::make($pin), 'label' => $label,
            'branch_id' => $branchId, 'allow_camera' => $camera, 'created_by' => $by->id, 'expires_at' => now()->addDays($days),
        ]);

        return ['link' => $link, 'token' => $token, 'pin' => $pin];
    }

    public function find(string $token): ?ShareLink
    {
        return strlen($token) === 40 ? ShareLink::query()->where('token_hash', hash('sha256', $token))->first() : null;
    }

    private function log(ShareLink $link, string $action, Request $request, ?string $detail = null): void
    {
        ShareLinkLog::create(['share_link_id' => $link->id, 'action' => $action, 'detail' => $detail, 'ip' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 200)]);
    }

    /**
     * @return array{ok: bool, session?: string, error?: string, status?: int}
     */
    public function unlock(ShareLink $link, string $pin, Request $request): array
    {
        if (! $link->isActive()) {
            return ['ok' => false, 'error' => 'expired', 'status' => 410];
        }
        if ($link->locked_until && $link->locked_until->isFuture()) {
            $this->log($link, 'locked', $request);

            return ['ok' => false, 'error' => 'locked', 'status' => 423];
        }
        if (! Hash::check($pin, $link->pin_hash)) {
            $link->failed_attempts++;
            if ($link->failed_attempts >= self::MAX_WRONG_PINS) {
                $link->failed_attempts = 0;
                $link->locked_until = now()->addMinutes(15);
            }
            $link->save();
            $this->log($link, 'wrong_pin', $request);

            return ['ok' => false, 'error' => 'wrong_pin', 'status' => 422];
        }
        if ($link->session_hash && $link->session_seen_at && $link->session_seen_at->gt(now()->subSeconds(self::SESSION_IDLE_SECONDS))) {
            $this->log($link, 'busy', $request);

            return ['ok' => false, 'error' => 'busy', 'status' => 409];
        }

        $session = Str::random(40);
        $link->update([
            'session_hash' => hash('sha256', $session), 'session_seen_at' => now(), 'failed_attempts' => 0, 'locked_until' => null,
            'open_count' => $link->open_count + 1, 'last_opened_at' => now(),
        ]);
        $this->log($link, 'unlock', $request);

        return ['ok' => true, 'session' => $session];
    }

    public function validSession(ShareLink $link, ?string $session): bool
    {
        return $link->isActive() && $session && $link->session_hash && hash_equals($link->session_hash, hash('sha256', $session));
    }

    /** @return array<string, mixed> */
    public function data(ShareLink $link): array
    {
        $link->update(['session_seen_at' => now()]);

        return Cache::remember("share.data.{$link->id}", 20, function () use ($link) {
            $creator = $link->creator;
            abort_if($creator === null, 403, 'Pembuat tautan sudah tidak ada.');
            $d = $this->dashboards->monitoring($creator, $link->branch_id);

            return [
                'generated_at' => $d['generated_at'],
                'label' => $link->label,
                'scope' => $link->branch_id ? Branch::query()->whereKey($link->branch_id)->value('name') : null,
                'expires_at' => $link->expires_at->toIso8601String(),
                'allow_camera' => $link->allow_camera,
                'mceasy_map_url' => $this->liveMap->publicLink($link->branch_id),
                'kpis' => [
                    'operating_units' => $d['kpis']['operating_units'], 'phase' => $d['kpis']['phase'],
                    'open_alerts' => $d['kpis']['open_alerts'], 'open_by_severity' => $d['kpis']['open_by_severity'],
                    'idle_engine_on' => $d['kpis']['idle_engine_on'],
                ],
                'devices' => $d['devices'],
                'units' => collect($d['units'])->map(fn ($u) => [
                    'plate' => $u['plate'], 'lat' => $u['lat'], 'lng' => $u['lng'], 'phase' => $u['phase'], 'speed' => $u['speed'], 'driver' => $this->initials($u['driver']), 'source' => $u['source'],
                ])->values()->all(),
                'geofences' => collect($d['geofences'])->map(fn ($g) => ['name' => $g->name, 'latitude' => $g->latitude, 'longitude' => $g->longitude, 'radius_m' => $g->radius_m])->values()->all(),
                'mceasy_geofences' => $this->mcFences->all()['items'],
                'alerts' => collect($d['alerts'])->take(20)->map(fn ($a) => [
                    'id' => $a['id'], 'title' => $a['title'], 'severity' => $a['severity'], 'status' => $a['status'], 'plate' => $a['plate'], 'occurred_at' => $a['occurred_at'],
                ])->values()->all(),
            ];
        });
    }

    /** Maks. unit berbeda yang boleh disiarkan bersamaan per tautan (dalam 2 menit) — menjaga jatah stream McEasy. */
    public const MAX_CAMERAS = 3;

    /** @return array<string, mixed> */
    public function camera(ShareLink $link, string $plate, Request $request): array
    {
        abort_unless($link->allow_camera, 403, 'Kamera tidak diizinkan untuk tautan ini.');

        $key = "share.cam.{$link->id}";
        $active = collect(Cache::get($key, []))->filter(fn ($at) => $at > now()->subMinutes(2)->timestamp);
        abort_if(! $active->has($plate) && $active->count() >= self::MAX_CAMERAS, 429, 'Terlalu banyak kamera dibuka bersamaan. Tutup salah satu dulu.');

        $result = $this->live->forShare($link, $plate);
        Cache::put($key, $active->put($plate, now()->timestamp)->all(), 300);
        $this->log($link, 'camera', $request, $plate);

        return $result;
    }

    /** "BASUKI SANTOSO" → "B. Santoso"; nama tunggal → "B." */
    public function initials(?string $name): ?string
    {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);
        if ($parts === [] || $parts === false) {
            return null;
        }
        if (count($parts) === 1) {
            return mb_strtoupper(mb_substr($parts[0], 0, 1)).'.';
        }

        return mb_strtoupper(mb_substr($parts[0], 0, 1)).'. '.mb_convert_case(mb_strtolower((string) end($parts)), MB_CASE_TITLE);
    }
}
