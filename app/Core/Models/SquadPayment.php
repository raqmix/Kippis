<?php

namespace App\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class SquadPayment extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PAYING = 'paying';
    public const STATUS_PAID = 'paid';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_TIMED_OUT = 'timed_out';
    public const STATUS_REFUNDED = 'refunded';

    /*
     * gateway_stage: where the money is. A null stage (rows from before
     * KIP-42) reads as "ready".
     *
     * ready -> authenticating -> [challenge ->] charging -> settled
     *                                             |  \-> declined
     *                                             \-> unknown (looked up later)
     * paid rows that must go back: refund_due -> refunding -> refunded
     *                                               \-> refund_failed (retried)
     */
    public const STAGE_READY = 'ready';
    public const STAGE_AUTHENTICATING = 'authenticating';
    public const STAGE_CHALLENGE = 'challenge';
    public const STAGE_CHARGING = 'charging';
    public const STAGE_UNKNOWN = 'unknown';
    public const STAGE_DECLINED = 'declined';
    public const STAGE_SETTLED = 'settled';
    public const STAGE_REFUND_DUE = 'refund_due';
    public const STAGE_REFUNDING = 'refunding';
    public const STAGE_REFUND_FAILED = 'refund_failed';
    public const STAGE_REFUNDED = 'refunded';

    /** A PAY was sent and its result is not known yet: money may be moving. */
    public const IN_FLIGHT_STAGES = [self::STAGE_CHARGING, self::STAGE_UNKNOWN];

    /** The money was taken but does not belong to an order. */
    public const REFUND_STAGES = [self::STAGE_REFUND_DUE, self::STAGE_REFUNDING, self::STAGE_REFUND_FAILED];

    /** One authentication and one charge per gateway order; a retry gets a new order id. */
    public const AUTH_TRANSACTION = 'auth_1';
    public const PAY_TRANSACTION = 'pay_1';

    /** Statuses that block a fresh attempt for the same member. */
    public const ACTIVE_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PAYING,
        self::STATUS_PAID,
    ];

    /** Statuses where the finalizer should include this member's items. */
    public const FINALIZE_STATUSES = [self::STATUS_PAID];

    /** Statuses the host can no longer cancel without triggering a refund. */
    public const CHARGED_STATUSES = [self::STATUS_PAID];

    protected $fillable = [
        'squad_session_id',
        'squad_member_id',
        'share_piasters',
        'status',
        'gateway_order_id',
        'mastercard_session_id',
        'mastercard_transaction_id',
        'refund_transaction_id',
        'refunded_at',
        'idempotency_key',
        'paid_at',
        'failed_reason',
        'gateway_stage',
        'auth_transaction_id',
        'charge_started_at',
        'gateway_checked_at',
        'refund_started_at',
        'refund_attempts',
    ];

    protected function casts(): array
    {
        return [
            'share_piasters' => 'integer',
            'paid_at'        => 'datetime',
            'refunded_at'    => 'datetime',
            'charge_started_at'  => 'datetime',
            'gateway_checked_at' => 'datetime',
            'refund_started_at'  => 'datetime',
            'refund_attempts'    => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $payment) {
            if (empty($payment->idempotency_key)) {
                $payment->idempotency_key = (string) Str::uuid();
            }
        });
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(SquadSession::class, 'squad_session_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(SquadMember::class, 'squad_member_id');
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    public function isResolved(): bool
    {
        return ! in_array($this->status, [self::STATUS_PENDING, self::STATUS_PAYING], true);
    }

    /** A PAY was sent and we do not know the result yet. */
    public function isInFlight(): bool
    {
        return in_array($this->gateway_stage, self::IN_FLIGHT_STAGES, true);
    }

    /** The last try to send the money back failed; it is still owed. */
    public function refundFailed(): bool
    {
        return $this->isPaid() && $this->gateway_stage === self::STAGE_REFUND_FAILED;
    }

    /** The money was taken and is on its way back (or must be sent back). */
    public function awaitsRefund(): bool
    {
        return $this->isPaid() && in_array($this->gateway_stage, self::REFUND_STAGES, true);
    }
}
