<?php

namespace App\Modules\DriverScoring\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DriverScoreAppeal extends Model
{
    public const PENDING = 'PENDING';

    public const ACCEPTED = 'ACCEPTED';

    public const REJECTED = 'REJECTED';

    protected $fillable = ['event_id', 'syop_driver_id', 'branch_id', 'reason', 'status', 'decided_by', 'decision_note', 'decided_at'];

    protected $casts = ['decided_at' => 'datetime'];

    public function event(): BelongsTo
    {
        return $this->belongsTo(DriverScoreEvent::class, 'event_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
