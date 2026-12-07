<?php

namespace App\Modules\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TripFact extends Model
{
    protected $guarded = [];

    protected $casts = ['started_at' => 'datetime', 'tiba_terminal_at' => 'datetime', 'selesai_muat_at' => 'datetime', 'tiba_customer_at' => 'datetime', 'mulai_bongkar_at' => 'datetime', 'selesai_at' => 'datetime', 'sampai_pool_at' => 'datetime', 'signed_at' => 'datetime', 'eta_at' => 'datetime', 'delivered_at' => 'datetime', 'late_loading' => 'boolean', 'late_arrival' => 'boolean'];

    public function route(): BelongsTo
    {
        return $this->belongsTo(Route::class);
    }
}
