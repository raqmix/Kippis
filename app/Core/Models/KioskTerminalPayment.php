<?php

namespace App\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One attempt to take a card payment on the terminal next to a kiosk. */
class KioskTerminalPayment extends Model
{
    public const STARTED = 'started';
    public const APPROVED = 'approved';
    public const DECLINED = 'declined';
    public const CANCELLED = 'cancelled';
    public const TIMED_OUT = 'timed_out';
    public const UNKNOWN = 'unknown';

    /** We do not know whether the customer's money moved. */
    public const UNRESOLVED = [self::STARTED, self::UNKNOWN];

    /** A definite "no money was taken". */
    public const NOT_PAID = [self::DECLINED, self::CANCELLED, self::TIMED_OUT];

    /** What the kiosk may report. */
    public const OUTCOMES = [self::APPROVED, self::DECLINED, self::CANCELLED, self::TIMED_OUT, self::UNKNOWN];

    protected $fillable = [
        'order_id',
        'store_id',
        'attempt_id',
        'driver',
        'amount_expected',
        'amount_reported',
        'status',
        'source',
        'reference',
        'rrn',
        'auth_code',
        'card_brand',
        'card_last4',
        'terminal_id',
        'message',
        'needs_refund',
        'resolved_at',
        'unresolved_alerted_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_expected' => 'integer',
            'amount_reported' => 'integer',
            'needs_refund' => 'boolean',
            'resolved_at' => 'datetime',
            'unresolved_alerted_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function isUnresolved(): bool
    {
        return in_array($this->status, self::UNRESOLVED, true);
    }
}
