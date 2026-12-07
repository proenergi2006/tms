<?php

namespace App\Modules\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

class TelematicsRawEvent extends Model
{
    protected $table = 'telematics_raw_events';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['payload' => 'array', 'received_at' => 'datetime', 'processed_at' => 'datetime'];
}
