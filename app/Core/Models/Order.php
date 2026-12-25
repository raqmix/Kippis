<?php

namespace App\Core\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Database\Factories\OrderFactory;

class Order extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory()
    {
        return OrderFactory::new();
    }

    /** payment_channel of an order paid on the card terminal next to the kiosk (KIP-43). */
    public const CHANNEL_TERMINAL = 'terminal';

    protected $fillable = [
        'store_id',
        'channel_id',
        'customer_id',
        'status',
        'total',
        'subtotal',
        'tax',
        'discount',
        'payment_method',
        'payment_method_id',
        'payment_channel',
        'pos_code',
        'pickup_code',
        'idempotency_key',
        'items_snapshot',
        'modifiers_snapshot',
        'promo_code_id',
        'promo_discount',
        // Loyalty-as-discount + promotions snapshot. createFromCart has
        // always set these; they were silently dropped until they were
        // listed here.
        'wallet_item_id',
        'wallet_discount',
        'points_used',
        'points_discount',
        'applied_promotions_snapshot',
        // App-only discount (see Cart::recalculate()).
        'platform',
        'app_discount',
        'cup_card_discount',
        'discount_source',
        'app_offer_snapshot',
        'refund_status',
        'refunded_amount',
        'gateway_order_id',
        'foodics_order_id',
        'foodics_reference',
        'foodics_pushed_at',
        'foodics_polled_at',
        'frame_image_path',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'tax' => 'decimal:2',
            'discount' => 'decimal:2',
            'promo_discount' => 'decimal:2',
            'wallet_discount' => 'decimal:2',
            'points_used' => 'integer',
            'points_discount' => 'decimal:2',
            'app_discount' => 'decimal:2',
            'cup_card_discount' => 'decimal:2',
            'applied_promotions_snapshot' => 'array',
            'app_offer_snapshot' => 'array',
            'items_snapshot' => 'array',
            'modifiers_snapshot' => 'array',
            'deleted_at' => 'datetime',
            'refunded_amount' => 'integer',
            'foodics_pushed_at' => 'datetime',
            'foodics_polled_at' => 'datetime',
        ];
    }

    /**
     * Get the store that owns this order.
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * Get the channel this order was placed through.
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /**
     * Get the customer who placed this order.
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Get the promo code used in this order.
     */
    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class);
    }

    /**
     * Get the payment method used in this order.
     */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function walletItem(): BelongsTo
    {
        return $this->belongsTo(CustomerRedeemWallet::class, 'wallet_item_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /** The payment record needs its order: such an order can only be soft-deleted. */
    protected static function booted(): void
    {
        static::forceDeleting(fn (Order $order) => $order->terminalPayments()->exists() ? false : null);
    }

    /** Every attempt to take this order's money on the kiosk's card terminal. */
    public function terminalPayments(): HasMany
    {
        return $this->hasMany(KioskTerminalPayment::class);
    }

    public function isTerminalOrder(): bool
    {
        return $this->payment_channel === self::CHANNEL_TERMINAL;
    }

    /** Approved money that belongs to this order (not money that must go back). */
    public function isPaidOnTerminal(): bool
    {
        return $this->isTerminalOrder() && $this->terminalPayments()
            ->where('status', KioskTerminalPayment::APPROVED)
            ->where('needs_refund', false)
            ->exists();
    }

    /**
     * The customer's card was charged on the terminal, even if that money is
     * marked to go back. An unpaid order (wrong amount approved) and one moved
     * to cash are not: there the order itself has no card money.
     */
    public function hasTerminalCardMoney(): bool
    {
        return $this->isTerminalOrder()
            && $this->payment_method !== 'cash'
            && $this->status !== 'pending_payment'
            && $this->terminalPayments()->where('status', KioskTerminalPayment::APPROVED)->exists();
    }

    /**
     * Staff, not the terminal, said that no money was taken. That can be wrong,
     * so the order is not offered to the card again. A late "approved" replaces
     * the answer and ends this.
     */
    public function hasStaffOnlyNoPayment(): bool
    {
        return $this->isTerminalOrder() && $this->terminalPayments()
            ->where('source', 'staff')
            ->whereIn('status', KioskTerminalPayment::NOT_PAID)
            ->exists();
    }

    /** An attempt is running or ended without a clear answer: the money may have moved. */
    public function hasUnresolvedTerminalPayment(): bool
    {
        return $this->isTerminalOrder() && $this->terminalPayments()
            ->whereIn('status', KioskTerminalPayment::UNRESOLVED)
            ->exists();
    }

    /**
     * For sales figures: leave out kiosk card orders nobody paid for. Also
     * takes a plain query on the orders table.
     */
    public static function withoutUnpaidTerminal($query)
    {
        return $query->where(fn ($q) => $q
            ->whereNull('orders.payment_channel')
            ->orWhere('orders.payment_channel', '!=', self::CHANNEL_TERMINAL)
            ->orWhereNotIn('orders.status', ['pending_payment', 'voided']));
    }

    public function rating(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(OrderRating::class);
    }

    /**
     * Scope: Active orders (not completed or cancelled).
     */
    public function scopeActive($query)
    {
        return $query->whereNotIn('status', ['completed', 'cancelled']);
    }

    /**
     * Scope: Past orders (completed or cancelled).
     */
    public function scopePast($query)
    {
        return $query->whereIn('status', ['completed', 'cancelled']);
    }

    /**
     * Scope: By status.
     */
    public function scopeByStatus($query, string $status)
    {
        return $query->where('status', $status);
    }

    /**
     * Has this customer placed an order before? Cancelled and unpaid orders
     * don't count: no sale happened. Decides every "first order" offer.
     */
    public static function customerHasOrdered(int $customerId): bool
    {
        return static::where('customer_id', $customerId)
            ->whereNotIn('status', ['cancelled', 'pending_payment'])
            ->exists();
    }
}
