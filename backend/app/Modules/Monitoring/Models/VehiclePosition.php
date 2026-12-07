<?php

namespace App\Modules\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

class VehiclePosition extends Model
{
    protected $table = 'vehicle_positions';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['recorded_at' => 'datetime', 'ignition' => 'boolean'];
}
