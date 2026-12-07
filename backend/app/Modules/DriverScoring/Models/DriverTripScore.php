<?php

namespace App\Modules\DriverScoring\Models;

use Illuminate\Database\Eloquent\Model;

class DriverTripScore extends Model
{
    protected $guarded = [];

    protected $casts = [
        'started_at' => 'datetime', 'computed_at' => 'datetime', 'metrics' => 'array', 'points' => 'array',
        'scores' => 'array', 'has_zero_tolerance' => 'boolean', 'km' => 'float', 'final_score' => 'float',
    ];
}
