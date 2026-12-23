<?php

namespace App\Modules\Fleet\Models;

use Illuminate\Database\Eloquent\Model;

/** Pembacaan odometer harian dari telematika. Tidak menggantikan isian manual di log BBM. */
class FleetOdometerReading extends Model
{
    protected $fillable = ['fleet_id', 'reading_date', 'odometer_km', 'source'];

    protected $casts = ['reading_date' => 'date:Y-m-d', 'odometer_km' => 'float'];
}
