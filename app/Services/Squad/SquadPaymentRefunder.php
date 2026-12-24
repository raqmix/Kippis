<?php

namespace App\Services\Squad;

use App\Core\Models\Order;
use App\Core\Models\PaymentTransaction;
use App\Core\Models\SquadPayment;
use App\Core\Models\SquadReplacedCharge;
use App\Core\Models\SquadSession;
use App\Services\MastercardPaymentService;
use App\Support\ClientPlatform;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sends squad shares back to the card they came from. One place for all
 * reasons (late payment, squad cancelled, order cancelled, admin refund) so
 * a share is refunded once, whoever asks.
 */
class SquadPaymentRefunder
{
    /** Refund asked for by an admin: only the admin repeats it when it fails. */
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
        $claimed = $this->claimable(SquadPayment::whereKey($payment->id)->where('status', SquadPayment::STATUS_PAID))
            ->update(['gateway_stage' => SquadPayment::STAGE_REFUNDING, 'refund_started_at' => now()]);

        $payment->refresh();
        if ($claimed === 0) {
            return $payment->status === SquadPayment::STATUS_REFUNDED;
        }

        if ($payment->share_piasters === 0) {
            return $this->markRefunded($payment, null);
        }

        [$outcome, $detail] = $this->sendBack($payment);

        return $outcome === 'refunded'
            ? $this->markRefunded($payment, $detail)
            : $this->markFailed($payment, $detail, $outcome === 'declined');
    }

    /**
     * Refund a charge whose attempt was replaced by a later one. Same rules
     * as refund(); always logged, because the member was charged twice.
     */
    public function refundReplaced(SquadReplacedCharge $charge): bool
    {
        $claimed = $this->claimable(SquadReplacedCharge::whereKey($charge->id))
            ->update(['gateway_stage' => SquadPayment::STAGE_REFUNDING, 'refund_started_at' => now()]);

        $charge->refresh();
        if ($claimed === 0) {
            return $charge->gateway_stage === SquadPayment::STAGE_REFUNDED;
        }

        [$outcome, $detail] = $this->sendBack($charge);
        $refunded = $outcome === 'refunded';
        $charge->update($refunded ? [
            'gateway_stage'         => SquadPayment::STAGE_REFUNDED,
            'refund_transaction_id' => $detail,
            'refunded_at'           => now(),
        ] : [
            'gateway_stage'   => SquadPayment::STAGE_REFUND_FAILED,
            'refund_attempts' => $charge->refund_attempts + ($outcome === 'declined' ? 1 : 0),
        ]);

        Log::critical('SQUAD_REPLACED_ATTEMPT_CHARGED', [
            'squad_payment_id' => $charge->squad_payment_id,
            'gateway_order_id' => $charge->gateway_order_id,
            'share_piasters'   => $charge->share_piasters,
            'refunded'         => $refunded,
            'error'            => $refunded ? null : $detail,
            'action_required'  => $refunded
                ? 'Check in the gateway portal that this order was refunded.'
                : 'The member was charged and has not been refunded yet. It is tried again automatically.',
        ]);

        return $refunded;
    }

    /** Rows whose refund nobody is working on: due, failed, or cut off. */
    private function claimable(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q
            ->whereIn('gateway_stage', [SquadPayment::STAGE_REFUND_DUE, SquadPayment::STAGE_REFUND_FAILED])
            ->orWhere(fn ($stale) => $stale
                ->where('gateway_stage', SquadPayment::STAGE_REFUNDING)
                ->where('refund_started_at', '<', now()->subSeconds(self::STALE_REFUND_SECONDS))));
    }

    /**
     * Ask the gateway to refund the full amount of a claimed row.
     *
     * @return array{0: 'refunded'|'declined'|'unknown', 1: string} outcome, and the reference or error
     */
    private function sendBack(SquadPayment|SquadReplacedCharge $row): array
    {
        // An earlier try may have gone through without us hearing back.
        if ($row->refund_transaction_id !== null) {
            $known = $this->mastercard->retrieveOrder($row->gateway_order_id);
            if ($known['state'] === 'refunded') {
                return ['refunded', $row->refund_transaction_id];
            }
            if ($known['state'] === 'unknown') {
                return ['unknown', 'gateway_unreachable'];
            }
        }

        // The id only changes after a clear refusal, so repeating a try with
        // an unknown result can never refund twice.
        $transactionId = 'refund_' . ($row->refund_attempts + 1);
        $row->update(['refund_transaction_id' => $transactionId]);

        try {
            $result = $this->mastercard->refund(
                gatewayOrderId: $row->gateway_order_id,
                transactionId:  $transactionId,
                amount:         Money::piastersToDecimalString($row->share_piasters),
                currency:       config('mastercard.currency', 'EGP'),
            );
        } catch (\Throwable $e) {
            return ['unknown', $e->getMessage()];
        }

        return match (true) {
            (bool) $result['success']                       => ['refunded', (string) ($result['gateway_reference'] ?? $transactionId)],
            ($result['outcome'] ?? 'unknown') === 'declined' => ['declined', (string) ($result['message'] ?? 'refund_failed')],
            default                                         => ['unknown', (string) ($result['message'] ?? 'refund_failed')],
        };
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

    /**
     * Sweep: finish refunds that failed, were cut off or never started.
     * Handles at least one row of each kind, then stops when $timeLeft()
     * says so; the rest is picked up by the next run.
     */
    public function retryPending(?callable $timeLeft = null, int $limit = 50): void
    {
        $timeLeft ??= fn (): bool => true;
        $retryBefore = now()->subMinutes(self::RETRY_AFTER_MINUTES);
        $this->markMissedCancellations($limit);

        $rows = SquadPayment::with('session')
            ->where('status', SquadPayment::STATUS_PAID)
            ->where(fn ($q) => $q
                ->where(fn ($system) => $system
                    ->where(fn ($r) => $r->whereNull('failed_reason')->orWhere('failed_reason', '!=', self::REASON_ADMIN))
                    ->where(fn ($r) => $r
                        // Just marked: give the request that marked it time to finish.
                        ->where(fn ($d) => $d->where('gateway_stage', SquadPayment::STAGE_REFUND_DUE)->where('updated_at', '<', now()->subMinute()))
                        ->orWhere(fn ($d) => $d->whereIn('gateway_stage', [SquadPayment::STAGE_REFUNDING, SquadPayment::STAGE_REFUND_FAILED])
                            ->where('refund_started_at', '<', $retryBefore))))
                // An admin refund that was cut off is finished. One that got
                // an answer and failed is the admin's to repeat: the order is
                // still valid and may be being made.
                ->orWhere(fn ($admin) => $admin
                    ->where('failed_reason', self::REASON_ADMIN)
                    ->whereIn('gateway_stage', [SquadPayment::STAGE_REFUND_DUE, SquadPayment::STAGE_REFUNDING])
                    ->where('updated_at', '<', $retryBefore)))
            ->orderBy('refund_started_at')
            ->limit($limit)
            ->get();

        $handled = collect();
        foreach ($rows as $payment) {
            $this->refund($payment);
            $handled->push($payment);
            if (! $timeLeft()) {
                break;
            }
        }
        foreach ($handled->groupBy('squad_session_id') as $payments) {
            $session = $payments->first()->session;
            $this->syncCancelledOrder($session);
            if ($payments->contains('failed_reason', self::REASON_ADMIN)) {
                $this->logFinishedAdminRefund($session);
            }
        }

        $replaced = SquadReplacedCharge::query()
            ->where(fn ($q) => $q
                ->where(fn ($d) => $d->where('gateway_stage', SquadPayment::STAGE_REFUND_DUE)->where('updated_at', '<', now()->subMinute()))
                ->orWhere(fn ($r) => $r->whereIn('gateway_stage', [SquadPayment::STAGE_REFUNDING, SquadPayment::STAGE_REFUND_FAILED])
                    ->where('refund_started_at', '<', $retryBefore)))
            ->orderBy('refund_started_at')
            ->limit($limit)
            ->get();
        foreach ($replaced as $charge) {
            $this->refundReplaced($charge);
            if (! $timeLeft()) {
                break;
            }
        }
    }

    /**
     * Cancelled orders whose shares were never marked as due (the observer
     * failed or was skipped). Only shares settled by the KIP-42 code: older
     * ones may have been refunded by hand already.
     */
    private function markMissedCancellations(int $limit): void
    {
        SquadSession::query()
            ->whereHas('order', fn ($q) => $q
                ->where('platform', ClientPlatform::SQUAD)
                ->where('status', 'cancelled')
                ->where('refund_status', 'none'))
            ->whereHas('payments', fn ($q) => $q
                ->where('status', SquadPayment::STATUS_PAID)
                ->where('gateway_stage', SquadPayment::STAGE_SETTLED)
                ->where('share_piasters', '>', 0))
            ->limit($limit)
            ->get()
            ->each(function (SquadSession $session) {
                Log::warning('SQUAD_CANCELLED_ORDER_NOT_REFUNDED', ['squad_session_id' => $session->id, 'order_id' => $session->order_id]);
                $this->markDue($session, 'order_cancelled');
            });
    }

    /**
     * The admin's request died, so the order does not show its void or
     * refund yet, and we cannot know which of the two it was.
     */
    private function logFinishedAdminRefund(SquadSession $session): void
    {
        if ($session->payments()->where('status', SquadPayment::STATUS_PAID)->exists()
            || $session->order?->refund_status !== 'none') {
            return;
        }

        Log::critical('SQUAD_ADMIN_REFUND_FINISHED', [
            'squad_session_id' => $session->id,
            'order_id'         => $session->order_id,
            'action_required'  => 'All members are refunded after an interrupted void or refund. Repeat it in the admin panel to record it on the order; no money moves again.',
        ]);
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
