<?php

namespace App\Modules\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

class DriverUnitSession extends Model
{
    protected $table = 'driver_unit_sessions';

    protected $guarded = [];

    protected $casts = ['login_at' => 'datetime', 'logout_at' => 'datetime'];
}
