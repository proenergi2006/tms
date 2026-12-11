<?php

namespace App\Modules\Monitoring\Services;

use App\Models\User;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\Monitoring\Models\TelematicsDevice;
use App\Modules\Monitoring\Telematics\TelematicsProvider;
use Illuminate\Support\Facades\Log;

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
     * Kamera yang didaftarkan lewat .env (mis. TELEMATICS_MCEASY_CAMERAS="B 1 XX=8673...").
     * Sengaja tidak disimpan ke tabel perangkat: tanpa kiriman heartbeat, perangkat itu
     * akan terus dilaporkan offline.
     */
    private function configuredCamera(string $plate): ?TelematicsDevice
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
