<?php

namespace App\Modules\Monitoring\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShareLink extends Model
{
    protected $guarded = [];

    protected $hidden = ['token_hash', 'pin_hash', 'session_hash'];

    protected $casts = ['allow_camera' => 'boolean', 'expires_at' => 'datetime', 'revoked_at' => 'datetime', 'last_opened_at' => 'datetime', 'session_seen_at' => 'datetime', 'locked_until' => 'datetime'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\MasterData\Models\Branch::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(ShareLinkLog::class);
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }

    public function status(): string
    {
        return $this->revoked_at !== null ? 'revoked' : ($this->expires_at->isPast() ? 'expired' : 'active');
    }
}
