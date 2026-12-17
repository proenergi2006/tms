<?php

namespace App\Modules\Monitoring\Services;

use App\Models\User;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Models\TelematicsDevice;
use App\Modules\Monitoring\Telematics\McEasyProvider;
use App\Modules\Monitoring\Telematics\TelematicsProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Siaran langsung kamera unit (jalan + pengemudi/DMS). TMS tidak menyimpan video:
 * hanya meminta adapter vendor memberi alamat stream, lalu diputar di browser.
 * Selama vendor belum terhubung hasilnya kosong dengan alasan yang jelas; stream
 * contoh (demo) hanya muncul di mode simulasi dan selalu ditandai demo.
 */
class LiveStreamService
{
    public function __construct(private readonly SettingsService $settings) {}

    /** @return array<string, mixed> */
    public function forPlate(User $user, string $plate): array
    {
        $fleet = Fleet::query()->where('plate_number', $plate)->first();
        abort_if($fleet && $user->isBranchScoped() && $fleet->branch_id && (int) $fleet->branch_id !== (int) $user->branch_id, 403, 'Unit ini bukan milik cabang Anda.');

        $device = $this->configuredCamera($plate) ?? TelematicsDevice::query()->where('plate', $plate)->first();
        $streams = [];
        $reason = 'no_device';
        if ($device) {
            $config = config("telematics.vendors.{$device->vendor}");
            if (is_array($config)) {
                /** @var TelematicsProvider $provider */
                $provider = new $config['adapter']($config);
                $streams = $provider->liveStreams($device);
            }
            $reason = $streams === [] ? 'not_configured' : null;
        }

        $demo = false;
        if ($streams === [] && $this->settings->get('simulation')) {
            $demo = true;
            $reason = null;
            $url = (string) config('telematics.demo_stream_url');
            $streams = [
                ['channel' => 1, 'label' => 'Kamera jalan (depan)', 'url' => $url, 'type' => 'hls'],
                ['channel' => 2, 'label' => 'Kamera pengemudi (DMS)', 'url' => $url, 'type' => 'hls'],
            ];
        }

        // Akses kamera pengemudi itu sensitif: siapa menonton unit apa, kapan, selalu tercatat.
        Log::info('camera.live', ['user_id' => $user->id, 'plate' => $plate, 'available' => $streams !== [], 'demo' => $demo]);

        return [
            'plate' => $plate,
            'available' => $streams !== [],
            'reason' => $reason,
            'demo' => $demo,
            'camera_status' => $device?->camera_status,
            'last_seen_at' => $device?->last_seen_at,
            'streams' => $streams,
        ];
    }

    /**
     * Siaran kamera JALAN (channel 1) untuk tautan berbagi publik. Kamera pengemudi (DMS) dan intercom TIDAK pernah
     * diberikan. Unit harus berada dalam cakupan cabang tautan.
     *
     * @return array<string, mixed>
     */
    public function forShare(\App\Modules\Monitoring\Models\ShareLink $link, string $plate): array
    {
        $fleet = Fleet::query()->where('plate_number', $plate)->where('status', '!=', 'nonaktif')->first();
        abort_if($fleet === null || ($link->branch_id && (int) $fleet->branch_id !== (int) $link->branch_id), 403, 'Unit ini tidak termasuk dalam tautan.');

        $device = $this->configuredCamera($plate) ?? TelematicsDevice::query()->where('plate', $plate)->first();
        $streams = [];
        if ($device && is_array($config = config("telematics.vendors.{$device->vendor}"))) {
            /** @var TelematicsProvider $provider */
            $provider = new $config['adapter']($config);
            $streams = array_values(array_filter($provider->liveStreams($device), fn ($s) => (int) ($s['channel'] ?? 0) === 1));
        }

        // Akses kamera lewat tautan publik selalu tercatat.
        Log::info('camera.live.share', ['share_link_id' => $link->id, 'plate' => $plate, 'available' => $streams !== []]);

        return ['plate' => $plate, 'available' => $streams !== [], 'streams' => $streams];
    }

    /**
     * Alamat klip alert yang masih berlaku. Tautan bawaan vendor kedaluwarsa, jadi diminta ulang
     * ke vendor tiap diputar; bila gagal, dipakai tautan tersimpan.
     */
    public function freshAlertVideo(Alert $alert): ?string
    {
        return $this->freshAlertMedia($alert)['video'];
    }

    /**
     * Video dan foto kejadian dengan tautan yang masih berlaku; yang tersimpan diperbarui.
     *
     * @return array{video: string|null, photo: string|null}
     */
    public function freshAlertMedia(Alert $alert): array
    {
        $config = config('telematics.vendors.mceasy');
        $detail = $alert->detail ?? [];
        $stored = array_filter([$alert->video_url, $detail['foto'] ?? null]);
        // Tautan yang masih lama berlakunya dipakai lagi, supaya galeri (banyak kartu) tidak membebani API McEasy.
        $expired = collect($stored)->contains(fn ($u) => ! $this->stillValid((string) $u));
        if (is_array($config) && $alert->plate && $expired && ! empty($detail['mceasy_alert_code'])) {
            $fresh = (new McEasyProvider($config))->freshMedia($alert->plate, $alert->occurred_at, (int) $detail['mceasy_alert_code']);
            if ($fresh !== null) {
                if ($fresh['photo']) {
                    $detail['foto'] = $fresh['photo'];
                }
                $alert->forceFill(['video_url' => $fresh['video'] ?: $alert->video_url, 'detail' => $detail])->save();
            }
        }

        return ['video' => $alert->video_url ?: null, 'photo' => $detail['foto'] ?? null];
    }

    /** URL S3 bertanda tangan yang masih berlaku minimal 10 menit lagi; format lain dianggap tidak diketahui (diambil ulang). */
    private function stillValid(string $url): bool
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $signedAt = isset($q['X-Amz-Date']) ? Carbon::createFromFormat('Ymd\\THis\\Z', (string) $q['X-Amz-Date'], 'UTC') : null;

        return $signedAt && $signedAt->addSeconds((int) ($q['X-Amz-Expires'] ?? 0))->gt(now()->addMinutes(10));
    }

    /**
     * Alamat riwayat video (rekaman di kartu SD unit). Akses dicatat seperti siaran langsung.
     *
     * @return array{url: string|null, reason: string|null, web_url: string|null}
     */
    public function historyFor(User $user, string $plate, int $channel, Carbon $start, Carbon $end): array
    {
        $fleet = Fleet::query()->where('plate_number', $plate)->first();
        abort_if($fleet && $user->isBranchScoped() && $fleet->branch_id && (int) $fleet->branch_id !== (int) $user->branch_id, 403, 'Unit ini bukan milik cabang Anda.');

        $device = $this->configuredCamera($plate) ?? TelematicsDevice::query()->where('plate', $plate)->first();
        $url = null;
        $reason = $device ? 'not_configured' : 'no_device';
        if ($device && is_array($config = config("telematics.vendors.{$device->vendor}"))) {
            /** @var TelematicsProvider $provider */
            $provider = new $config['adapter']($config);
            $url = $provider->videoHistoryUrl($device, $channel, $start, $end);
            $reason = $url === null ? 'not_configured' : null;
        }

        Log::info('camera.history', ['user_id' => $user->id, 'plate' => $plate, 'channel' => $channel, 'from' => $start->toDateTimeString(), 'to' => $end->toDateTimeString(), 'available' => $url !== null]);

        return ['url' => $url, 'reason' => $reason, 'web_url' => config('telematics.vendors.mceasy.web_history_url') ?: null];
    }

    /**
     * Unit yang kameranya didaftarkan di .env, beserta status online dari McEasy dan jumlah alert terbuka.
     *
     * @return array<int, array{plate: string, online: bool, last_seen_at: string|null, open_alerts: int}>
     */
    public function cameras(User $user): array
    {
        $config = (array) config('telematics.vendors.mceasy');
        $pairs = [];
        foreach (explode(',', (string) ($config['cameras'] ?? '')) as $pair) {
            [$plate, $imei] = array_pad(array_map('trim', explode('=', $pair, 2)), 2, '');
            if ($plate !== '' && $imei !== '') {
                $pairs[$plate] = $imei;
            }
        }
        if ($pairs === []) {
            return [];
        }

        if ($user->isBranchScoped()) {
            $allowed = Fleet::query()->whereIn('plate_number', array_keys($pairs))->where('branch_id', $user->branch_id)->pluck('plate_number')->all();
            $pairs = array_intersect_key($pairs, array_flip($allowed));
        }

        $lastSeen = $this->lastSeenByImei($config);
        $alerts = Alert::query()->where('status', '!=', 'CLOSED')->whereIn('plate', array_keys($pairs))
            ->selectRaw('plate, count(*) as total')->groupBy('plate')->pluck('total', 'plate');

        $list = [];
        foreach ($pairs as $plate => $imei) {
            $seen = $lastSeen[$imei] ?? null;
            $list[] = [
                'plate' => $plate,
                'online' => $seen !== null && Carbon::parse($seen)->gt(now()->subMinutes(15)),
                'last_seen_at' => $seen,
                'open_alerts' => (int) ($alerts[$plate] ?? 0),
            ];
        }

        return $list;
    }

    /**
     * Paket terakhir semua perangkat menurut McEasy, SATU permintaan (cache 60 dtk), dikunci per IMEI.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, string>
     */
    private function lastSeenByImei(array $config): array
    {
        if (empty($config['token']) || empty($config['base_url'])) {
            return [];
        }

        return Cache::remember('mceasy.last-seen', 60, function () use ($config) {
            try {
                $r = Http::withToken((string) $config['token'])->acceptJson()->timeout(20)
                    ->get(rtrim((string) $config['base_url'], '/').'/vehicles/statuses');
                if (! $r->successful()) {
                    return [];
                }

                return collect((array) $r->json('data'))->filter(fn ($v) => is_array($v) && ! empty($v['imei']) && ! empty($v['lastPacket']))
                    ->mapWithKeys(fn ($v) => [(string) $v['imei'] => (string) $v['lastPacket']])->all();
            } catch (Throwable) {
                return [];
            }
        });
    }

    /**
     * Kamera yang didaftarkan lewat .env (mis. TELEMATICS_MCEASY_CAMERAS="B 1 XX=8673...").
     * Sengaja tidak disimpan ke tabel perangkat: tanpa kiriman heartbeat, perangkat itu
     * akan terus dilaporkan offline.
     */
    public function configuredCamera(string $plate): ?TelematicsDevice
    {
        foreach ((array) config('telematics.vendors') as $vendor => $config) {
            foreach (explode(',', (string) ($config['cameras'] ?? '')) as $pair) {
                [$cameraPlate, $imei] = array_pad(array_map('trim', explode('=', $pair, 2)), 2, '');
                if ($imei !== '' && strcasecmp($cameraPlate, $plate) === 0) {
                    return new TelematicsDevice(['vendor' => $vendor, 'device_id' => $imei, 'plate' => $plate]);
                }
            }
        }

        return null;
    }
}
