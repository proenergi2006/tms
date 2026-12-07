<?php

namespace App\Modules\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

class IntercomLog extends Model
{
    protected $fillable = ['user_id', 'branch_id', 'plate', 'kind', 'text', 'seconds', 'result'];
}
