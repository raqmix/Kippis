<?php

namespace App\Services;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The right to pay for one cart. Every customer flow (card, 3DS return,
 * Apple Pay, cash) takes it before charging, so a cart is paid once.
 *
 * It is not held while the customer is at the bank's 3DS page, so an
 * abandoned challenge never blocks a retry. It IS kept, until it expires,
 * when a charge may have gone through without an order: a lost gateway
 * answer, a failed order, or a crashed process.
 *
 * Needs a cache store that all PHP processes share (not `array`).
 */
final class CartPaymentClaim
{
    /** Well above the longest checkout: three gateway calls of 30s each. */
    private const SECONDS = 900;

    private ?string $chargingAs = null;

    private bool $charged = false;

    private function __construct(private Lock $lock, private int $cartId)
    {
    }

    /** Null when another payment for this cart is running or unresolved. */
    public static function take(int $cartId, ?string $attempt = null): ?self
    {
        $lock = Cache::lock('cart_payment_' . $cartId, self::SECONDS);
        if (! $lock->get()) {
            return null;
        }
        Cache::put('cart_payment_attempt_' . $cartId, $attempt, self::SECONDS);

        return new self($lock, $cartId);
    }

    /** Is the running payment this same attempt (same Idempotency-Key)? */
    public static function isHeldBy(int $cartId, ?string $attempt): bool
    {
        return $attempt !== null && Cache::get('cart_payment_attempt_' . $cartId) === $attempt;
    }

    /** Call right before the gateway is asked to take money. */
    public function chargeStarted(string $gatewayOrderId): void
    {
        $this->chargingAs = $gatewayOrderId;
        $this->charged = false;
    }

    /** The gateway said yes. Only changes what close() reports. */
    public function charged(): void
    {
        $this->charged = true;
    }

    /** No money moved, or the order for it exists. */
    public function settled(): void
    {
        $this->chargingAs = null;
    }

    /** Call in `finally`. Frees the cart unless a charge is unaccounted for. */
    public function close(): void
    {
        if ($this->chargingAs === null) {
            $this->lock->release();

            return;
        }

        Log::critical($this->charged ? 'ORDER_FAILED_AFTER_CHARGE' : 'CART_PAYMENT_UNRESOLVED', [
            'cart_id'          => $this->cartId,
            'gateway_order_id' => $this->chargingAs,
            'action_required'  => 'Check this order at MPGS: if it was captured, refund it or create the order. The customer cannot pay for this cart again for ' . (self::SECONDS / 60) . ' minutes.',
        ]);
    }
}
