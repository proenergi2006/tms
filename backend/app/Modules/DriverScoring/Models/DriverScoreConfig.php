<?php

namespace App\Modules\DriverScoring\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DriverScoreConfig extends Model
{
    protected $fillable = ['effective_from', 'settings', 'note', 'created_by'];

    protected $casts = ['effective_from' => 'date', 'settings' => 'array'];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
