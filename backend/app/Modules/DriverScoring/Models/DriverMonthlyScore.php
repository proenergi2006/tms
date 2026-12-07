<?php

namespace App\Modules\DriverScoring\Models;

use Illuminate\Database\Eloquent\Model;

class DriverMonthlyScore extends Model
{
    public const PROVISIONAL = 'PROVISIONAL';

    public const DRAFT = 'DRAFT';

    public const FINAL = 'FINAL';

    protected $guarded = [];

    protected $casts = [
        'scores' => 'array', 'ranked' => 'boolean', 'has_zero_tolerance' => 'boolean', 'km' => 'float',
        'final_score' => 'float', 'finalized_at' => 'datetime', 'computed_at' => 'datetime',
    ];
}
