<?php

namespace App\Modules\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

class Route extends Model
{
    protected $fillable = ['branch_id', 'name', 'origin', 'destination', 'origin_key', 'destination_key', 'std_km', 'tolerance_pct', 'baseline_kml', 'active'];

    protected $casts = ['std_km' => 'float', 'baseline_kml' => 'float', 'tolerance_pct' => 'integer', 'active' => 'boolean'];
}
