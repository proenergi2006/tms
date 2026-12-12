<?php

namespace App\Modules\Monitoring\Services;

use App\Models\User;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\Monitoring\Models\IntercomLog;
use App\Modules\Monitoring\Models\TelematicsDevice;
use App\Modules\Monitoring\Telematics\TelematicsProvider;

/**
 * Intercom control tower → speaker kabin. Dua cara, keduanya lewat adapter vendor:
 *  - pesan suara: teks dibacakan (TTS) / diputar di speaker unit — `sendVoice()`;
 *  - bicara langsung (push-to-talk): browser mengirim audio mikrofon ke gateway audio vendor — `intercom()` memberi alamatnya.
 * Tiap pemakaian dicatat (IntercomLog). Mode simulasi tidak memanggil vendor sama sekali.
 */
class IntercomService
{
    public function __construct(private readonly SettingsService $settings, private readonly LiveStreamService $live) {}

    private function guard(User $user, string $plate): ?TelematicsDevice
    {
        $fleet = Fleet::query()->where('plate_number', $plate)->first();
        abort_if($fleet && $user->isBranchScoped() && $fleet->branch_id && (int) $fleet->branch_id !== (int) $user->branch_id, 403, 'Unit ini bukan milik cabang Anda.');

        // Kamera/MDVR dari .env didahulukan: VoIP dan suara kabin lewat perangkat kamera, bukan GPS.
        return $this->live->configuredCamera($plate) ?? TelematicsDevice::query()->where('plate', $plate)->first();
    }

    private function provider(?TelematicsDevice $device): ?TelematicsProvider
    {
        $config = $device ? config("telematics.vendors.{$device->vendor}") : null;

        return is_array($config) ? new $config['adapter']($config) : null;
    }

    /** @return array<string, mixed> */
    public function info(User $user, string $plate): array
    {
        $device = $this->guard($user, $plate);
        $provider = $this->provider($device);
        $talk = $provider?->intercom($device);
        $demo = $this->settings->get('simulation') && $talk === null;

        return [
            'plate' => $plate, 'presets' => $this->settings->get('voice_presets'), 'demo' => $demo,
            'voice_available' => $demo || ($provider?->voiceSupported() ?? false),
            'talk' => $talk, 'talk_available' => $demo || $talk !== null,
            'reason' => $demo ? null : ($device === null ? 'no_device' : ($talk === null && ! $provider?->voiceSupported() ? 'not_configured' : null)),
        ];
    }

    /** @return array{result: string} */
    public function voice(User $user, string $plate, string $text): array
    {
        $device = $this->guard($user, $plate);
        $result = 'unavailable';
        if ($this->settings->get('simulation')) {
            $result = 'demo';
        } elseif ($device && ($provider = $this->provider($device))) {
            $result = $provider->sendVoice($device, $text) ? 'sent' : 'failed';
        }
        $this->log($user, $plate, 'voice', $text, null, $result);

        return ['result' => $result];
    }

    public function log(User $user, string $plate, string $kind, ?string $text, ?int $seconds, string $result): void
    {
        IntercomLog::query()->create([
            'user_id' => $user->id, 'branch_id' => Fleet::query()->where('plate_number', $plate)->value('branch_id') ?? $user->branch_id,
            'plate' => $plate, 'kind' => $kind, 'text' => $text, 'seconds' => $seconds, 'result' => $result,
        ]);
    }

    public function logTalk(User $user, string $plate, int $seconds, bool $demo): void
    {
        $this->guard($user, $plate);
        $this->log($user, $plate, 'talk', null, $seconds, $demo ? 'demo' : 'sent');
    }
}
