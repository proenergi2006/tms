<?php

namespace App\Modules\MasterData\Models;

use App\Models\User;
use App\Modules\Maintenance\Models\WorkOrder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    protected $fillable = [
        'sparepart_id', 'type', 'qty_change', 'stock_before', 'stock_after',
        'work_order_id', 'work_order_item_id', 'user_id', 'notes',
    ];

    protected $casts = [
        'qty_change' => 'integer',
        'stock_before' => 'integer',
        'stock_after' => 'integer',
    ];

    public function sparepart(): BelongsTo
    {
        return $this->belongsTo(Sparepart::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
