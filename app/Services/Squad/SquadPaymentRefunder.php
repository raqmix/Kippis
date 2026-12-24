<?php

namespace App\Services\Squad;

use App\Core\Models\Order;
use App\Core\Models\PaymentTransaction;
use App\Core\Models\SquadPayment;
use App\Core\Models\SquadSession;
use App\Services\MastercardPaymentService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sends squad shares back to the card they came from. One place for all
 * reasons (late payment, squad cancelled, order cancelled, admin refund) so
 * a share is refunded once, whoever asks.
 */
class SquadPaymentRefunder
{
    /** Refund asked for by an admin: only the admin retries it. */
    public const REASON_ADMIN = 'admin_refund';

    private const STALE_REFUND_SECONDS = 120;
    private const RETRY_AFTER_MINUTES = 10;

    public function __construct(private MastercardPaymentService $mastercard) {}

    /** Mark paid shares of a session as due back. Does not call the gateway. */
    public function markDue(SquadSession $session, string $reason): void
    {
        $session->payments()
            ->where('status', SquadPayment::STATUS_PAID)
            ->where(fn ($q) => $q->whereNull('gateway_stage')->orWhere('gateway_stage', '!=', SquadPayment::STAGE_REFUNDING))
            ->update(['gateway_stage' => SquadPayment::STAGE_REFUND_DUE, 'failed_reason' => $reason]);

        // A refund that is running keeps its stage, only the reason changes.
        $session->payments()
            ->where('status', SquadPayment::STATUS_PAID)
            ->where('gateway_stage', SquadPayment::STAGE_REFUNDING)
            ->update(['failed_reason' => $reason]);
    }

    /** Refund every share of a session that is due back. True when none is left. */
    public function refundDue(SquadSession $session): bool
    {
        $due = $session->payments()
            ->where('status', SquadPayment::STATUS_PAID)
            ->whereIn('gateway_stage', SquadPayment::REFUND_STAGES)
            ->get();

        $all = true;
        foreach ($due as $payment) {
            $all = $this->refund($payment) && $all;
        }
        $this->syncCancelledOrder($session);

        return $all;
    }

    /**
     * Refund one share that is due back. True when the money is back.
     * Never throws: failures are logged as critical and retried later.
     */
    public function refund(SquadPayment $payment): bool
    {
        $claimed = SquadPayment::whereKey($payment->id)
            ->where('status', SquadPayment::STATUS_PAID)
            ->where(fn ($q) => $q
                ->whereIn('gateway_stage', [SquadPayment::STAGE_REFUND_DUE, SquadPayment::STAGE_REFUND_FAILED])
                ->orWhere(fn ($stale) => $stale
                    ->where('gateway_stage', SquadPayment::STAGE_REFUNDING)
                    ->where('refund_started_at', '<', now()->subSeconds(self::STALE_REFUND_SECONDS))))
            ->update(['gateway_stage' => SquadPayment::STAGE_REFUNDING, 'refund_started_at' => now()]);

        $payment->refresh();
        if ($claimed === 0) {
            return $payment->status === SquadPayment::STATUS_REFUNDED;
        }

        if ($payment->share_piasters === 0) {
            return $this->markRefunded($payment, null);
        }

        // An earlier try may have gone through without us hearing back.
        if ($payment->refund_transaction_id !== null) {
            $known = $this->mastercard->retrieveOrder($payment->gateway_order_id);
            if ($known['state'] === 'refunded') {
                return $this->markRefunded($payment, $payment->refund_transaction_id);
            }
            if ($known['state'] === 'unknown') {
                return $this->markFailed($payment, 'gateway_unreachable', false);
            }
        }

        // The id only changes after a clear refusal, so repeating a try with
        // an unknown result can never refund twice.
        $transactionId = 'refund_' . ($payment->refund_attempts + 1);
        $payment->update(['refund_transaction_id' => $transactionId]);

        try {
            $result = $this->mastercard->refund(
                gatewayOrderId: $payment->gateway_order_id,
                transactionId:  $transactionId,
                amount:         Money::piastersToDecimalString($payment->share_piasters),
                currency:       config('mastercard.currency', 'EGP'),
            );
        } catch (\Throwable $e) {
            return $this->markFailed($payment, $e->getMessage(), false);
        }

        return $result['success']
            ? $this->markRefunded($payment, (string) ($result['gateway_reference'] ?? $transactionId))
            : $this->markFailed($payment, (string) ($result['message'] ?? 'refund_failed'), ($result['outcome'] ?? 'unknown') === 'declined');
    }

    /** The branch or an admin cancelled the order: every member gets their money back. */
    public function markOrderCancelled(Order $order): ?SquadSession
    {
        $session = SquadSession::where('order_id', $order->id)->first();
        if ($session) {
            $this->markDue($session, 'order_cancelled');
        }

        return $session;
    }

    /**
     * Admin void / refund of a squad order. Refunds each member's own
     * payment; already refunded shares are skipped, so it can be repeated.
     *
     * @return array{success: bool, refunded: int[], failed: int[]} payment ids
     */
    public function refundOrder(SquadSession $session): array
    {
        $session->payments()
            ->where('status', SquadPayment::STATUS_PAID)
            ->where(fn ($q) => $q->whereNull('gateway_stage')->orWhereNotIn('gateway_stage', SquadPayment::REFUND_STAGES))
            ->update(['gateway_stage' => SquadPayment::STAGE_REFUND_DUE, 'failed_reason' => self::REASON_ADMIN]);

        $success = $this->refundDue($session);

        return [
            'success'  => $success,
            'refunded' => $session->payments()->where('status', SquadPayment::STATUS_REFUNDED)->pluck('id')->all(),
            'failed'   => $session->payments()->where('status', SquadPayment::STATUS_PAID)->pluck('id')->all(),
        ];
    }

    /** Sweep: finish refunds that failed or were cut off. */
    public function retryPending(int $limit = 50): void
    {
        $retryBefore = now()->subMinutes(self::RETRY_AFTER_MINUTES);

        $rows = SquadPayment::with('session.order')
            ->where('status', SquadPayment::STATUS_PAID)
            ->where(fn ($q) => $q
                // Just marked: give the request that marked it time to finish.
                ->where(fn ($d) => $d->where('gateway_stage', SquadPayment::STAGE_REFUND_DUE)->where('updated_at', '<', now()->subMinute()))
                ->orWhere(fn ($r) => $r->whereIn('gateway_stage', [SquadPayment::STAGE_REFUNDING, SquadPayment::STAGE_REFUND_FAILED])
                    ->where('refund_started_at', '<', $retryBefore)))
            // An admin refund that failed is the admin's to repeat: the
            // order is still valid and may be being made.
            ->where(fn ($q) => $q->whereNull('failed_reason')->orWhere('failed_reason', '!=', self::REASON_ADMIN))
            ->orderBy('refund_started_at')
            ->limit($limit)
            ->get();

        foreach ($rows as $payment) {
            $this->refund($payment);
        }
        foreach ($rows->pluck('session')->unique('id') as $session) {
            $this->syncCancelledOrder($session);
        }
    }

    /** Show the refund on the order once every share of a cancelled order is back. */
    private function syncCancelledOrder(SquadSession $session): void
    {
        if (! $session->order_id || $session->payments()->where('status', SquadPayment::STATUS_PAID)->exists()) {
            return;
        }

        DB::transaction(function () use ($session) {
            $order = Order::whereKey($session->order_id)->lockForUpdate()->first();
            if (! $order || $order->status !== 'cancelled' || $order->refund_status !== 'none') {
                return;
            }

            $total = Money::toPiasters((float) $order->total);
            $order->update(['refund_status' => 'full', 'refunded_amount' => $total]);
            PaymentTransaction::create([
                'order_id'         => $order->id,
                'type'             => 'refund',
                'amount'           => $total,
                'gateway'          => 'mastercard',
                'gateway_status'   => 'refunded',
                'gateway_response' => ['squad_payment_ids' => $session->payments()->where('status', SquadPayment::STATUS_REFUNDED)->pluck('id')->all()],
            ]);
        });
    }

    private function markRefunded(SquadPayment $payment, ?string $reference): bool
    {
        $payment->update([
            'status'                => SquadPayment::STATUS_REFUNDED,
            'gateway_stage'         => SquadPayment::STAGE_REFUNDED,
            'refund_transaction_id' => $reference,
            'refunded_at'           => now(),
        ]);

        return true;
    }

    private function markFailed(SquadPayment $payment, string $error, bool $declined): bool
    {
        $payment->update([
            'gateway_stage'   => SquadPayment::STAGE_REFUND_FAILED,
            'refund_attempts' => $payment->refund_attempts + ($declined ? 1 : 0),
        ]);
        Log::critical('SQUAD_REFUND_FAILED', [
            'squad_payment_id' => $payment->id,
            'squad_session_id' => $payment->squad_session_id,
            'gateway_order_id' => $payment->gateway_order_id,
            'share_piasters'   => $payment->share_piasters,
            'reason'           => $payment->failed_reason,
            'error'            => $error,
            'action_required'  => 'The member was charged and has not been refunded yet.',
        ]);

        return false;
    }
}
