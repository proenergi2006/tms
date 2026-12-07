<?php

namespace App\Modules\DriverScoring\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class DriverScoreEvent extends Model
{
    public const NEW = 'NEW';

    public const VALID = 'VALID';

    public const FALSE_ALARM = 'FALSE_ALARM';

    public const EXCLUDED = 'EXCLUDED';

    public const STATUSES = [self::NEW, self::VALID, self::FALSE_ALARM, self::EXCLUDED];

    protected $fillable = [
        'source', 'external_id', 'syop_driver_id', 'id_dsd', 'no_spj', 'plate', 'branch_id', 'type', 'category', 'level',
        'occurred_at', 'latitude', 'longitude', 'speed_kmh', 'detail', 'review_status', 'review_note', 'reviewed_by', 'reviewed_at',
    ];

    protected $casts = ['occurred_at' => 'datetime', 'reviewed_at' => 'datetime', 'detail' => 'array'];

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function appeal(): HasOne
    {
        return $this->hasOne(DriverScoreAppeal::class, 'event_id');
    }
}
