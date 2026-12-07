<?php

namespace App\Modules\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

class DriverCoaching extends Model
{
    protected $guarded = [];

    protected $casts = ['due_date' => 'date', 'done_at' => 'datetime'];
}
