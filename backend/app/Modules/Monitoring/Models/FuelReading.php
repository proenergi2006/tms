<?php

namespace App\Modules\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

class FuelReading extends Model
{
    protected $table = 'fuel_readings';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['recorded_at' => 'datetime'];
}
