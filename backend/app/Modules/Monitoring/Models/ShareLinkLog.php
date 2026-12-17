<?php

namespace App\Modules\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

class ShareLinkLog extends Model
{
    protected $fillable = ['share_link_id', 'action', 'ip', 'user_agent'];
}
