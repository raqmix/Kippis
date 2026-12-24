<?php

namespace App\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A charge that went through after its member had already started another
 * attempt. The squad_payments row belongs to the new attempt, so this money
 * is tracked here until it is back. Stages: SquadPayment::STAGE_REFUND*.
 */
class SquadReplacedCharge extends Model
{
    protected $fillable = [
        'squad_payment_id', 'gateway_order_id', 'share_piasters', 'gateway_stage',
        'refund_transaction_id', 'refund_attempts', 'refund_started_at', 'refunded_at',
    ];

    protected function casts(): array
    {
        return [
            'share_piasters'    => 'integer',
            'refund_attempts'   => 'integer',
            'refund_started_at' => 'datetime',
            'refunded_at'       => 'datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SquadPayment::class, 'squad_payment_id');
    }
}
