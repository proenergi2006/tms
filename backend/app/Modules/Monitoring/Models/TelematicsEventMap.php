<?php

namespace App\Modules\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

class TelematicsEventMap extends Model
{
    protected $table = 'telematics_event_maps';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [];
}
