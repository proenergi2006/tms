<?php

namespace App\Modules\DriverScoring\Services;

use App\Models\User;
use App\Modules\DriverScoring\Models\DriverMonthlyScore;
use App\Modules\DriverScoring\Models\DriverScoreAppeal;
use App\Modules\DriverScoring\Models\DriverScoreEvent;
use Illuminate\Support\Carbon;

/** Banding driver: diajukan dari PWA (lewat OSPOD), diputuskan tim logistik di TMS. Diterima → event jadi FALSE_ALARM dan skor dihitung ulang. */
class AppealService
{
    /** Batas hari setelah kejadian untuk mengajukan banding. */
    public const WINDOW_DAYS = 14;

    public function __construct(private readonly DriverScoringService $scoring) {}

    public function canAppeal(DriverScoreEvent $e): bool
    {
        $has = $e->relationLoaded('appeal') ? $e->appeal !== null : $e->appeal()->exists();

        return ! $has && in_array($e->review_status, [DriverScoreEvent::NEW, DriverScoreEvent::VALID], true)
            && $e->occurred_at->gte(now()->subDays(self::WINDOW_DAYS)) && ! $this->periodFinal($e);
    }

    private function periodFinal(DriverScoreEvent $e): bool
    {
        return DriverMonthlyScore::query()->where('syop_driver_id', $e->syop_driver_id)->where('period', $e->occurred_at->format('Y-m'))->where('status', DriverMonthlyScore::FINAL)->exists();
    }

    /** @return array{ok: bool, message?: string, appeal?: DriverScoreAppeal} */
    public function submit(int $driverId, int $eventId, string $reason): array
    {
        $event = DriverScoreEvent::query()->with('appeal')->where('syop_driver_id', $driverId)->find($eventId);
        if (! $event) {
            return ['ok' => false, 'message' => 'Event tidak ditemukan.'];
        }
        if ($event->appeal) {
            return ['ok' => false, 'message' => 'Event ini sudah pernah dibanding.'];
        }
        if (! in_array($event->review_status, [DriverScoreEvent::NEW, DriverScoreEvent::VALID], true)) {
            return ['ok' => false, 'message' => 'Event ini sudah tidak mengurangi skor — tidak perlu banding.'];
        }
        if ($event->occurred_at->lt(now()->subDays(self::WINDOW_DAYS))) {
            return ['ok' => false, 'message' => 'Batas pengajuan banding '.self::WINDOW_DAYS.' hari sudah lewat.'];
        }
        if ($this->periodFinal($event)) {
            return ['ok' => false, 'message' => 'Skor periode ini sudah FINAL.'];
        }

        return ['ok' => true, 'appeal' => DriverScoreAppeal::query()->create([
            'event_id' => $event->id, 'syop_driver_id' => $driverId, 'branch_id' => $event->branch_id, 'reason' => $reason, 'status' => DriverScoreAppeal::PENDING,
        ])];
    }

    /** @return array{ok: bool, message?: string} */
    public function decide(DriverScoreAppeal $appeal, bool $accept, string $note, User $user): array
    {
        if ($appeal->status !== DriverScoreAppeal::PENDING) {
            return ['ok' => false, 'message' => 'Banding ini sudah diputuskan.'];
        }

        if ($accept) {
            $result = $this->scoring->reviewEvent($appeal->event, DriverScoreEvent::FALSE_ALARM, 'Banding driver diterima: '.$note, $user);
            if (! $result['ok']) {
                return $result;
            }
        }

        $appeal->update(['status' => $accept ? DriverScoreAppeal::ACCEPTED : DriverScoreAppeal::REJECTED, 'decision_note' => $note, 'decided_by' => $user->id, 'decided_at' => Carbon::now()]);

        return ['ok' => true];
    }
}
