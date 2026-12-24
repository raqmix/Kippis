<?php

namespace App\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class SquadSession extends Model
{
    protected $fillable = [
        'host_id', 'store_id', 'invite_code', 'status',
        'locked_at', 'order_id', 'expires_at',
        'payment_deadline_at', 'payment_method', 'payment_review_at',
    ];

    protected function casts(): array
    {
        return [
            'locked_at'           => 'datetime',
            'expires_at'          => 'datetime',
            'payment_deadline_at' => 'datetime',
            'payment_review_at'   => 'datetime',
        ];
    }

    public function host(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'host_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(SquadMember::class);
    }

    public function cartItems(): HasMany
    {
        return $this->hasMany(SquadCartItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SquadPayment::class);
    }

    /**
     * {id, name} for the API. The account may be deleted (then the name
     * they used in the squad is shown) or already erased (then null).
     */
    public function hostSummary(): ?array
    {
        if ($this->host_id === null) {
            return null;
        }

        return [
            'id'   => $this->host_id,
            'name' => $this->host?->name ?? $this->members->firstWhere('is_host', true)?->nickname ?? '',
        ];
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isAwaitingPayments(): bool
    {
        return in_array($this->status, ['awaiting_payments', 'partially_paid'], true);
    }

    /**
     * The active payment row for a member (pending/paying/paid), if any.
     * A failed row is reused by the next attempt with a new gateway order.
     */
    public function activePaymentForMember(int $memberId): ?SquadPayment
    {
        return $this->payments()
            ->where('squad_member_id', $memberId)
            ->whereIn('status', SquadPayment::ACTIVE_STATUSES)
            ->first();
    }

    /** Members whose share is paid and should be included in the finalized order. */
    public function paidMemberIds(): array
    {
        return $this->payableShares()->pluck('squad_member_id')->all();
    }

    /** Paid shares that belong on the order (money due back is left out). */
    public function payableShares(): HasMany
    {
        return $this->payments()
            ->where('status', SquadPayment::STATUS_PAID)
            ->where(fn ($q) => $q->whereNull('gateway_stage')
                ->orWhereNotIn('gateway_stage', SquadPayment::REFUND_STAGES));
    }

    /**
     * True when nobody is left to wait for: every member paid or was
     * skipped. A failed share does not count, that member can retry until
     * the deadline, a skip or a push-now.
     */
    public function allPaymentsResolved(): bool
    {
        return ! $this->payments()
            ->whereNotIn('status', [SquadPayment::STATUS_PAID, SquadPayment::STATUS_SKIPPED])
            ->exists();
    }

    /** A card charge for this squad is running or has an unknown result. */
    public function hasChargeInFlight(): bool
    {
        return $this->payments()
            ->whereIn('status', [SquadPayment::STATUS_PENDING, SquadPayment::STATUS_PAYING])
            ->whereIn('gateway_stage', SquadPayment::IN_FLIGHT_STAGES)
            ->exists();
    }

    /** Payment ended (or, without a deadline, the squad expired) more than $minutes ago. */
    public function paymentEndedMoreThan(int $minutes): bool
    {
        return ($this->payment_deadline_at ?? $this->expires_at)->lt(now()->subMinutes($minutes));
    }

    /**
     * A member was charged, or may have been: paid shares, charges without
     * an answer, and attempts from before KIP-42 (no stage was recorded).
     */
    public function mayHoldMoney(): bool
    {
        return $this->payments()
            ->where('share_piasters', '>', 0)
            ->where(fn ($q) => $q
                ->where('status', SquadPayment::STATUS_PAID)
                ->orWhereIn('gateway_stage', SquadPayment::IN_FLIGHT_STAGES)
                ->orWhere(fn ($old) => $old
                    ->where('status', SquadPayment::STATUS_PAYING)
                    ->whereNull('gateway_stage')
                    ->whereNotNull('gateway_order_id')))
            ->exists();
    }

    public function isPastPaymentDeadline(): bool
    {
        return $this->payment_deadline_at !== null && $this->payment_deadline_at->isPast();
    }
}
