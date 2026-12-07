<?php

namespace App\Modules\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

class TelematicsDevice extends Model
{
    protected $fillable = ['vendor', 'device_id', 'plate', 'fleet_id', 'last_seen_at', 'camera_status', 'installed_at'];

    protected $casts = ['last_seen_at' => 'datetime', 'installed_at' => 'datetime'];
}
