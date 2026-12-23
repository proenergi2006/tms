<?php

namespace App\Modules\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

class VehicleState extends Model
{
    protected $table = 'vehicle_states';

    protected $guarded = [];

    protected $casts = ['device_info_at' => 'datetime', 'last_position_at' => 'datetime', 'stopped_since' => 'datetime', 'idle_since' => 'datetime', 'driving_since' => 'datetime', 'ignition' => 'boolean'];
}
