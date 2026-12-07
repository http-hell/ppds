<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    protected $fillable = [
        'medicine_id',
        'dispense_record_id',
        'dispense_item_id',
        'user_id',
        'movement_type',
        'quantity',
        'previous_balance',
        'new_balance',
        'reason',
        'remarks',
        'request_key',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'previous_balance' => 'integer',
            'new_balance' => 'integer',
        ];
    }

    public function medicine(): BelongsTo
    {
        return $this->belongsTo(Medicine::class)->withTrashed();
    }

    public function dispenseRecord(): BelongsTo
    {
        return $this->belongsTo(DispenseRecord::class)->withTrashed();
    }

    public function dispenseItem(): BelongsTo
    {
        return $this->belongsTo(DispenseItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
