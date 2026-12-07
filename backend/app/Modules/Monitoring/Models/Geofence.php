<?php

namespace App\Modules\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

class Geofence extends Model
{
    protected $fillable = ['branch_id', 'name', 'type', 'latitude', 'longitude', 'radius_m', 'active'];

    protected $casts = ['active' => 'boolean', 'radius_m' => 'integer', 'latitude' => 'float', 'longitude' => 'float'];
}
