<?php

namespace App\Services\Kiosk;

use App\Core\Models\KioskTerminalPayment as Attempt;
use App\Core\Models\Order;
use App\Core\Models\PaymentMethod;
use App\Core\Models\PaymentTransaction;
use App\Core\Models\PromoCode;
use App\Events\OrderCreated;
use App\Events\OrderStatusUpdated;
use App\Http\Exceptions\ApiException;
use App\Jobs\PushOrderToFoodics;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Card payments on the terminal next to the kiosk (KIP-43).
 *
 * The kiosk drives the terminal; the server only keeps the truth. The order
 * waits as pending_payment until an attempt is approved. "No answer" is
 * never "declined", and approved money is never forgotten: when the order
 * can no longer take it, it is kept with needs_refund.
 *
 * Every state change locks the ORDER row first, so results, new attempts,
 * cancels and admin voids for one order run one after the other. Events and
 * the Foodics push run after the commit, only for the request that made the
 * change.
 */
class TerminalPaymentService
{
    /** The kiosk's test terminal: never real money, so never in production. */
    public const DRIVER_PRETEND = 'pretend';

    private const CANCEL_UNPAID_AFTER_MINUTES = 30;

    private const ALERT_UNRESOLVED_AFTER_MINUTES = 5;

    private const REPUSH_AFTER_MINUTES = 2;

    /** An order Foodics keeps refusing gets one new job per this many minutes. */
    private const REPUSH_EVERY_MINUTES = 30;

    /** In total per order: Foodics may have taken it and only the answer got lost. */
    private const MAX_REPUSHES = 2;

    public function __construct(private readonly KioskFoodicsPush $foodicsPush)
    {
    }

    public function enabledFor(int $storeId): bool
    {
        return in_array($storeId, (array) config('kiosk.terminal_store_ids', []), true);
    }

    /** A terminal order of this store, or 404. */
    public function findOrder(int $storeId, int $orderId, bool $withDeleted = false): Order
    {
        return Order::query()
            ->when($withDeleted, fn ($q) => $q->withTrashed())
            ->where('store_id', $storeId)
            ->where('payment_channel', Order::CHANNEL_TERMINAL)
            ->find($orderId)
            ?? throw new ApiException('ORDER_NOT_FOUND', 'order_not_found', 404);
    }

    /** PaymentState: what the kiosk shows and decides on. */
    public function state(Order $order): array
    {
        $attempt = $order->terminalPayments()->latest('id')->first();

        return [
            'order_id' => $order->id,
            'pickup_code' => $order->pickup_code,
            'total' => (float) $order->total,
            'foodics_reference' => $order->foodics_reference,
            'foodics_order_id' => $order->foodics_order_id,
            'amount' => $this->amountDue($order),
            'currency' => 'EGP',
            'state' => match (true) {
                $order->isPaidOnTerminal() => 'paid',
                in_array($order->status, ['cancelled', 'voided'], true) => 'cancelled',
                $order->payment_method === 'cash' => 'cashier',
                (bool) $attempt?->isUnresolved() => 'unresolved',
                default => 'awaiting',
            },
            // Staff said "not paid": no new attempt, cashier or cancel only.
            'card_blocked' => $order->hasStaffOnlyNoPayment(),
            'attempt' => $attempt ? [
                'attempt_id' => $attempt->attempt_id,
                'status' => $attempt->status,
                'needs_refund' => $attempt->needs_refund,
            ] : null,
        ];
    }

    /**
     * Record an attempt before the terminal is asked for money.
     *
     * @return bool false when this attempt was already recorded
     */
    public function start(Order $order, string $attemptId, string $driver): bool
    {
        $this->refusePretendInProduction($driver);

        try {
            return DB::transaction(function () use ($order, $attemptId, $driver) {
                $order = $this->lock($order);

                if ($order->terminalPayments()->where('attempt_id', $attemptId)->exists()) {
                    return false;
                }
                if (! $this->enabledFor((int) $order->store_id)) {
                    throw new ApiException('TERMINAL_DISABLED', 'terminal_disabled', 422);
                }
                $this->requireNoPayment($order);
                $this->requirePending($order);
                if ($order->hasStaffOnlyNoPayment()) {
                    throw new ApiException('CARD_CHECK_AT_CASHIER', 'card_check_at_cashier', 409);
                }

                Attempt::create([
                    'order_id' => $order->id,
                    'store_id' => $order->store_id,
                    'attempt_id' => $attemptId,
                    'driver' => $driver,
                    'amount_expected' => $this->amountDue($order),
                    'status' => Attempt::STARTED,
                ]);

                return true;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // The order row is locked, so only another order can hold this id.
            throw new ApiException('ATTEMPT_ID_IN_USE', 'attempt_id_in_use', 409);
        }
    }

    /**
     * Record what the terminal (or staff reading it) said about an attempt.
     *
     * @param array $result validated body of the result endpoint
     */
    public function recordResult(Order $order, string $attemptId, array $result): void
    {
        [$locked, $paidNow, $alert] = DB::transaction(function () use ($order, $attemptId, $result) {
            $order = $this->lock($order);
            $attempt = $order->terminalPayments()->where('attempt_id', $attemptId)->first()
                ?? throw new ApiException('ATTEMPT_NOT_FOUND', 'attempt_not_found', 404);
            $this->refusePretendInProduction($attempt->driver);

            $outcome = $result['outcome'];
            $reported = isset($result['amount']) ? (int) $result['amount'] : null;

            if ($attempt->status === Attempt::APPROVED) {
                return [$order, false, $this->checkLateAmount($attempt, $outcome, $reported)];
            }
            // A closed attempt only changes for money that did move after all.
            if (! $attempt->isUnresolved() && $outcome !== Attempt::APPROVED) {
                return [$order, false, null];
            }

            $attempt->fill([
                'status' => $outcome,
                'source' => $result['source'],
                'amount_reported' => $reported,
                'card_last4' => $result['card_last4'] ?? $attempt->card_last4,
                'resolved_at' => $outcome === Attempt::UNKNOWN ? null : now(),
            ]);
            foreach (['reference', 'rrn', 'auth_code', 'card_brand', 'terminal_id'] as $field) {
                $attempt->{$field} = $this->cleanText($result[$field] ?? null, 100) ?? $attempt->{$field};
            }
            $attempt->message = $this->cleanText($result['message'] ?? null, 255) ?? $attempt->message;

            if ($outcome !== Attempt::APPROVED) {
                $attempt->save();

                return [$order, false, null];
            }

            // Staff confirm "approved" without typing an amount.
            $problem = match (true) {
                $order->isPaidOnTerminal() => 'already_paid_by_another_attempt',
                $order->trashed() => 'order_deleted',
                in_array($order->status, ['cancelled', 'voided'], true) => 'order_' . $order->status,
                $order->payment_method === 'cash' => 'order_moved_to_cash',
                $order->status !== 'pending_payment' => 'order_not_waiting_for_payment',
                $reported !== null && $reported !== $attempt->amount_expected => 'amount_mismatch',
                default => null,
            };
            $attempt->needs_refund = $problem !== null;
            $attempt->save();

            if ($problem !== null) {
                return [$order, false, $this->alertContext($attempt, $problem)];
            }

            PaymentTransaction::create([
                'order_id' => $order->id,
                'type' => 'capture',
                'amount' => $attempt->amount_expected,
                'gateway' => 'other',
                'gateway_reference' => $attempt->reference ?? $attempt->rrn ?? $attempt->attempt_id,
                'gateway_status' => 'approved',
                'gateway_response' => [
                    'channel' => Order::CHANNEL_TERMINAL,
                    'attempt_id' => $attempt->attempt_id,
                    'source' => $attempt->source,
                ],
            ]);
            // Quietly: the status broadcast goes out after the commit.
            $order->updateQuietly(['status' => 'received']);

            return [$order, true, null];
        }, 3);

        if ($alert) {
            Log::critical('KIOSK_TERMINAL_PAYMENT_NEEDS_REFUND', $alert);
        }
        if ($paidNow) {
            $this->release($locked);
        }
    }

    /** The customer pays cash at the counter instead: a normal cash order from here on. */
    public function payAtCashier(Order $order): void
    {
        $changed = DB::transaction(function () use ($order) {
            $order = $this->lock($order);
            $this->requireNoPayment($order);
            if ($order->payment_method === 'cash' && ! in_array($order->status, ['cancelled', 'voided'], true)) {
                return null;
            }
            $this->requirePending($order);

            // Both columns, so the POS label and the refund path say cash.
            $order->updateQuietly([
                'status' => 'received',
                'payment_method' => 'cash',
                'payment_method_id' => PaymentMethod::where('code', 'cash')->value('id'),
            ]);

            return $order;
        }, 3);

        if ($changed) {
            $this->release($changed);
        }
    }

    /** The customer gave up: nothing was paid and the promo use is free again. */
    public function cancel(Order $order): void
    {
        $changed = DB::transaction(function () use ($order) {
            $order = $this->lock($order);
            $this->requireNoPayment($order);
            if (in_array($order->status, ['cancelled', 'voided'], true)) {
                return null;
            }
            $this->requirePending($order);

            $order->updateQuietly(['status' => 'cancelled']);
            $this->givePromoUseBack($order);

            return $order;
        }, 3);

        if ($changed) {
            $this->announceStatus($changed);
        }
    }

    /** A paid order was cancelled or voided (admin, Foodics): its money must go back. */
    public function flagMoneyOfClosedOrder(Order $order): void
    {
        $paid = $order->terminalPayments()
            ->where('status', Attempt::APPROVED)
            ->where('needs_refund', false)
            ->get();

        foreach ($paid as $attempt) {
            // Only the request that sets the flag logs it.
            $claimed = Attempt::whereKey($attempt->id)->where('needs_refund', false)->update(['needs_refund' => true]);
            if ($claimed) {
                Log::critical('KIOSK_TERMINAL_PAYMENT_NEEDS_REFUND', $this->alertContext($attempt, 'paid_order_' . $order->status));
            }
        }
    }

    /** Call once, in the transaction that ends an unpaid order. */
    public function givePromoUseBack(Order $order): void
    {
        if ($order->promo_code_id) {
            PromoCode::whereKey($order->promo_code_id)->where('used_count', '>', 0)->decrement('used_count');
        }
    }

    /** Every minute: finish what a kiosk or a crashed request left open. */
    public function settle(): void
    {
        $this->pushPaidOrders();
        $this->cancelAbandonedOrders();
        $this->returnPromoOfDeletedOrders();
        $this->alertUnresolvedAttempts();
    }

    /** Released orders whose push never went through (e.g. the process died after the commit). */
    private function pushPaidOrders(): void
    {
        $ids = Order::where('payment_channel', Order::CHANNEL_TERMINAL)
            ->whereIn('status', ['received', 'mixing', 'ready', 'completed'])
            ->whereNull('foodics_order_id')
            ->whereNull('foodics_pushed_at') // Foodics took it but sent no id
            ->where('updated_at', '<=', now()->subMinutes(self::REPUSH_AFTER_MINUTES))
            ->where('created_at', '>', now()->subDay())
            ->pluck('id');

        foreach ($ids as $id) {
            if (! Cache::add("kiosk-terminal-repush:{$id}", 1, now()->addMinutes(self::REPUSH_EVERY_MINUTES))) {
                continue;
            }
            // The count is on the order, so a cache flush cannot reset it.
            if (Order::whereKey($id)->where('foodics_repushes', '<', self::MAX_REPUSHES)->increment('foodics_repushes')) {
                Log::warning('KIOSK_TERMINAL_ORDER_REPUSHED', ['order_id' => $id]);
                PushOrderToFoodics::dispatch($id);
            } elseif (Order::whereKey($id)->where('foodics_repushes', self::MAX_REPUSHES)->increment('foodics_repushes')) {
                // One past the cap marks that this was said.
                Log::critical('KIOSK_TERMINAL_PAID_ORDER_NOT_IN_FOODICS', ['order_id' => $id]);
            }
        }
    }

    private function cancelAbandonedOrders(): void
    {
        Order::where('payment_channel', Order::CHANNEL_TERMINAL)
            ->where('status', 'pending_payment')
            ->where('created_at', '<=', now()->subMinutes(self::CANCEL_UNPAID_AFTER_MINUTES))
            ->whereDoesntHave('terminalPayments', fn ($q) => $q->whereIn('status', Attempt::UNRESOLVED))
            ->get()
            ->each(function (Order $order) {
                try {
                    $this->cancel($order);
                } catch (ApiException) {
                    // Paid, or a new attempt started, since the query: leave it.
                }
            });
    }

    /**
     * An unpaid order an admin deleted is never cancelled above. Cancelling it
     * here gives its promo use back, and only once.
     */
    private function returnPromoOfDeletedOrders(): void
    {
        $ids = Order::onlyTrashed()
            ->where('payment_channel', Order::CHANNEL_TERMINAL)
            ->where('status', 'pending_payment')
            ->whereDoesntHave('terminalPayments', fn ($q) => $q->whereIn('status', Attempt::UNRESOLVED))
            ->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id) {
                $order = Order::withTrashed()->lockForUpdate()->find($id);
                if (! $order?->trashed() || $order->status !== 'pending_payment' || $order->hasUnresolvedTerminalPayment()) {
                    return;
                }
                $order->updateQuietly(['status' => 'cancelled']);
                $this->givePromoUseBack($order);
            }, 3);
        }
    }

    private function alertUnresolvedAttempts(): void
    {
        Attempt::whereIn('status', Attempt::UNRESOLVED)
            ->whereNull('unresolved_alerted_at')
            ->where('created_at', '<=', now()->subMinutes(self::ALERT_UNRESOLVED_AFTER_MINUTES))
            ->get()
            ->each(function (Attempt $attempt) {
                // Only this column, and only while still unresolved.
                $claimed = Attempt::whereKey($attempt->id)
                    ->whereIn('status', Attempt::UNRESOLVED)
                    ->whereNull('unresolved_alerted_at')
                    ->update(['unresolved_alerted_at' => now()]);
                if ($claimed) {
                    Log::critical('KIOSK_TERMINAL_PAYMENT_UNRESOLVED', $this->alertContext($attempt, $attempt->status));
                }
            });
    }

    private function lock(Order $order): Order
    {
        return Order::withTrashed()->lockForUpdate()->findOrFail($order->id);
    }

    private function amountDue(Order $order): int
    {
        return Money::toPiasters((float) $order->total);
    }

    private function requireNoPayment(Order $order): void
    {
        if ($order->isPaidOnTerminal()) {
            throw new ApiException('ORDER_ALREADY_PAID', 'order_already_paid', 409);
        }
        if ($order->hasUnresolvedTerminalPayment()) {
            throw new ApiException('PAYMENT_UNRESOLVED', 'payment_unresolved', 409);
        }
    }

    private function requirePending(Order $order): void
    {
        if ($order->status !== 'pending_payment' || $order->trashed()) {
            throw new ApiException('ORDER_NOT_PAYABLE', 'order_not_payable', 409);
        }
    }

    private function refusePretendInProduction(string $driver): void
    {
        if ($driver === self::DRIVER_PRETEND && app()->environment('production')) {
            throw new ApiException('TERMINAL_DISABLED', 'terminal_disabled', 422);
        }
    }

    /**
     * Approved is final. But when staff approved without an amount and the
     * terminal later reports another one, somebody has to look at it.
     */
    private function checkLateAmount(Attempt $attempt, string $outcome, ?int $reported): ?array
    {
        if ($outcome !== Attempt::APPROVED || $reported === null || $attempt->amount_reported !== null) {
            return null;
        }
        $attempt->update(['amount_reported' => $reported]);

        return $reported !== $attempt->amount_expected ? $this->alertContext($attempt, 'late_amount_mismatch') : null;
    }

    private function alertContext(Attempt $attempt, string $reason): array
    {
        return [
            'order_id' => $attempt->order_id,
            'store_id' => $attempt->store_id,
            'attempt_id' => $attempt->attempt_id,
            'reason' => $reason,
            'amount_expected' => $attempt->amount_expected,
            'amount_reported' => $attempt->amount_reported,
        ];
    }

    /**
     * Send the order to the branch, after the commit. The payment is already
     * saved, so nothing here may turn the answer into an error: whatever
     * fails is picked up by kiosk:settle-terminal-payments.
     */
    private function release(Order $order): void
    {
        $this->announceStatus($order);
        try {
            event(new OrderCreated($order));
        } catch (\Throwable $e) {
            Log::error('KIOSK_TERMINAL_ORDER_EVENT_FAILED', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
        $this->foodicsPush->pushInline($order);
    }

    private function announceStatus(Order $order): void
    {
        try {
            OrderStatusUpdated::dispatch($order, 'pending_payment');
        } catch (\Throwable $e) {
            Log::error('KIOSK_TERMINAL_STATUS_EVENT_FAILED', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    /** Terminals can echo the card number: keep at most its last 4 digits. */
    private function cleanText(?string $text, int $max): ?string
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }
        $clean = preg_replace_callback(
            '/\p{Nd}(?:[\s.\-]*\p{Nd}){12,}/u',
            fn (array $m) => '****' . mb_substr(preg_replace('/\P{Nd}/u', '', $m[0]), -4),
            mb_substr($text, 0, 1000)
        );

        return $clean === null ? null : mb_substr($clean, 0, $max);
    }
}
