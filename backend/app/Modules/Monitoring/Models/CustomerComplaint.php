<?php

namespace App\Modules\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerComplaint extends Model
{
    protected $guarded = [];

    protected $casts = ['reported_at' => 'datetime', 'resolved_at' => 'datetime'];
}
