<?php

namespace App\Services;

use App\Core\Models\Customer;
use App\Core\Models\Order;
use App\Core\Models\PaymentMethod;
use App\Core\Models\Product;
use App\Core\Models\SquadCartItem;
use App\Core\Models\SquadMember;
use App\Core\Models\SquadPayment;
use App\Core\Models\SquadReplacedCharge;
use App\Core\Models\SquadSession;
use App\Core\Models\Store;
use App\Core\Repositories\OrderRepository;
use App\Events\OrderCreated;
use App\Events\SquadCheckoutInitiated;
use App\Events\SquadEvent;
use App\Exceptions\AppOnlyProductException;
use App\Exceptions\SquadException;
use App\Jobs\FinalizeSquadOrderJob;
use App\Jobs\PushOrderToFoodics;
use App\Services\Squad\SquadPaymentRefunder;
use App\Services\Squad\SquadPricing;
use App\Support\ClientPlatform;
use App\Support\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Group ordering where every member pays their own share by card.
 *
 * Money rules that the code below relies on:
 *  - Every change to a session or a share happens in a DB transaction that
 *    first locks the squad_sessions row (see locked()), so checkout, pay,
 *    skip, push-now, cancel and finalize run one after the other.
 *  - Gateway calls, events and broadcasts happen outside that lock.
 *  - A share is charged only by the request that moved its row to
 *    "charging", and once per gateway order.
 *  - A PAY without a clear answer is "unknown": the member cannot try
 *    again and the squad cannot close until the gateway has been asked.
 */
class SquadOrderService
{
    private const MAX_MEMBERS = 10;
    private const SESSION_TTL_MINUTES = 30;
    private const PAYMENT_WINDOW_MINUTES = 10;

    /** A charge still "running" after this long lost its request (PAY times out at 30s). */
    private const STALE_CHARGE_SECONDS = 90;
    /** Believe "not paid" from the gateway only when the PAY had time to arrive. */
    private const LOOKUP_TRUST_SECONDS = 60;
    /** After the deadline, how long an unknown charge can hold up the others. */
    private const UNKNOWN_GRACE_MINUTES = 10;
    /**
     * How long after the payment deadline a squad may still become an order.
     * Covers the grace above plus a worker or scheduler outage of 20 minutes;
     * later than that nobody is waiting for the food.
     */
    private const ORDER_WINDOW_MINUTES = 30;
    /** An authentication still "running" after this long lost its request. */
    private const STALE_AUTHENTICATION_SECONDS = 150;

    private const COLLECTING = ['awaiting_payments', 'partially_paid'];

    public function __construct(
        private MastercardPaymentService $mastercard,
        private SquadPricing $pricing,
        private SquadPaymentRefunder $refunder,
        private OrderRepository $orders,
    ) {
    }

    /**
     * Create a squad with no store assigned. The host picks a store at checkout.
     */
    public function createSession(Customer $host): SquadSession
    {
        $session = SquadSession::create([
            'host_id'     => $host->id,
            'store_id'    => null,
            'invite_code' => $this->generateInviteCode(),
            'status'      => 'open',
            'expires_at'  => now()->addMinutes(self::SESSION_TTL_MINUTES),
        ]);

        SquadMember::create([
            'squad_session_id' => $session->id,
            'customer_id'      => $host->id,
            'nickname'         => $host->name,
            'joined_at'        => now(),
            'is_host'          => true,
        ]);

        return $session->load(['host', 'store', 'members']);
    }

    public function joinSession(Customer $customer, string $inviteCode): SquadMember
    {
        $found = SquadSession::where('invite_code', $inviteCode)->first();
        if (! $found) {
            throw new \DomainException('Session not found or is no longer open.');
        }

        $member = $this->locked($found, function (SquadSession $session) use ($customer) {
            if ($session->status !== 'open') {
                throw new \DomainException('Session not found or is no longer open.');
            }
            if ($session->isExpired()) {
                throw new \DomainException('This squad session has expired.');
            }
            if ($session->members()->count() >= self::MAX_MEMBERS) {
                throw new \DomainException('This squad is full (max ' . self::MAX_MEMBERS . ' members).');
            }
            if ($session->members()->where('customer_id', $customer->id)->exists()) {
                throw new \DomainException('You are already in this squad.');
            }

            return SquadMember::create([
                'squad_session_id' => $session->id,
                'customer_id'      => $customer->id,
                'nickname'         => $customer->name,
                'joined_at'        => now(),
                'is_host'          => false,
            ]);
        });

        $this->notify($found->id, 'SquadMemberJoined', [
            'member_id'  => $member->id,
            'nickname'   => $member->nickname,
            'joined_at'  => $member->joined_at->toIso8601String(),
        ]);

        return $member;
    }

    /**
     * A member leaves with their items. Not once checkout has started:
     * deleting a member also deletes their payment row.
     */
    public function leaveSession(SquadMember $member): void
    {
        $this->locked($member->session, function (SquadSession $session) use ($member) {
            if ($session->isAwaitingPayments()) {
                throw new \DomainException('You cannot leave while payments are being collected.');
            }
            if (! in_array($session->status, ['open', 'locked'], true)) {
                throw new \DomainException('This squad is already closed.');
            }

            $session->cartItems()->where('squad_member_id', $member->id)->delete();
            $member->delete();
        });
    }

    public function addItem(SquadMember $member, array $dto): SquadCartItem
    {
        $product = Product::findOrFail($dto['product_id']);

        // Secret-menu products can only be ordered from the mobile app.
        if (! $product->isVisibleOnPlatform()) {
            throw new \DomainException((new AppOnlyProductException())->getMessage());
        }

        $line = $this->priced(fn () => $this->pricing->price($dto));

        $item = $this->locked($member->session, function (SquadSession $session) use ($member, $dto, $line) {
            if ($session->status !== 'open') {
                throw new \DomainException('Cart is locked or session is closed.');
            }
            if ($session->isExpired()) {
                throw new \DomainException('This squad session has expired.');
            }

            $item = SquadCartItem::create($line + [
                'squad_session_id' => $session->id,
                'squad_member_id'  => $member->id,
                'quantity'         => $dto['quantity'] ?? 1,
                'modifiers'        => $dto['modifiers'] ?? null,
                'note'             => $dto['note'] ?? null,
            ]);

            // Reset TTL on activity
            $session->update(['expires_at' => now()->addMinutes(self::SESSION_TTL_MINUTES)]);

            return $item;
        });

        $this->notifyCart($member->squad_session_id);

        return $item;
    }

    public function updateItem(SquadMember $member, SquadCartItem $item, array $dto): SquadCartItem
    {
        $this->guardItemInSession($member, $item);
        if ($item->squad_member_id !== $member->id) {
            throw new \DomainException('You can only edit your own items.');
        }

        // New extras replace the old ones and are priced again.
        $changesExtras = array_intersect_key(
            array_filter($dto, fn ($v) => $v !== null),
            array_flip(['addons', 'configuration', 'foodics_option_ids', 'modifiers'])
        );
        $line = $this->priced(fn () => $changesExtras === []
            ? $this->pricing->reprice($item)
            : $this->pricing->price($changesExtras + [
                'product_id' => $item->product_id,
                'item_type'  => $item->item_type,
                'ref_id'     => $item->ref_id,
                'name'       => $item->name,
            ]));

        $this->locked($member->session, function (SquadSession $session) use ($item, $dto, $line) {
            if ($session->status !== 'open') {
                throw new \DomainException('Cart is locked.');
            }

            $item->update($line + [
                'quantity'  => $dto['quantity'] ?? $item->quantity,
                'modifiers' => $dto['modifiers'] ?? $item->modifiers,
                'note'      => array_key_exists('note', $dto) ? $dto['note'] : $item->note,
            ]);
        });

        $this->notifyCart($member->squad_session_id);

        return $item->fresh();
    }

    public function removeItem(SquadMember $member, SquadCartItem $item): void
    {
        $this->guardItemInSession($member, $item);
        // Host can remove any item; others only their own
        if (! $member->is_host && $item->squad_member_id !== $member->id) {
            throw new \DomainException('You can only remove your own items.');
        }

        $this->locked($member->session, function (SquadSession $session) use ($item) {
            if (! in_array($session->status, ['open', 'locked'], true)) {
                throw new \DomainException('Checkout has started, items can no longer be removed.');
            }
            $item->delete();
        });

        $this->notifyCart($member->squad_session_id);
    }

    public function lockSession(Customer $host, SquadSession $session): void
    {
        $this->guardIsHost($host, $session);

        $locked = $this->locked($session, function (SquadSession $session) {
            if (! in_array($session->status, ['open', 'locked'], true)) {
                throw new \DomainException('This squad can no longer be locked.');
            }
            if ($session->cartItems()->count() === 0) {
                throw new \DomainException('Cart is empty.');
            }
            $session->update(['status' => 'locked', 'locked_at' => now()]);

            return $session;
        });

        $this->notify($session->id, 'SquadLocked', [
            'locked_at'  => $locked->locked_at->toIso8601String(),
            'locked_by'  => $host->name,
        ]);
    }

    // -----------------------------------------------------------------------
    // Split-payment checkout flow
    // -----------------------------------------------------------------------

    /**
     * Host opens checkout: prices every line again, creates one payment row
     * per member with items, moves the session to `awaiting_payments` and
     * tells the members.
     *
     * $dto['checked_item_ids'] (optional) are the lines the caller checked
     * for branch availability; a cart that changed since is refused.
     */
    public function initiateSplitCheckout(Customer $host, SquadSession $session, Store $store, array $dto): SquadSession
    {
        $this->guardIsHost($host, $session);
        $deadline = now()->addMinutes(self::PAYMENT_WINDOW_MINUTES)->startOfSecond();

        $this->locked($session, function (SquadSession $session) use ($store, $dto, $deadline) {
            if (! in_array($session->status, ['open', 'locked'], true)) {
                throw new \DomainException('This squad cannot start checkout from its current state.');
            }

            $items = $session->cartItems()->with('product')->get();
            if ($items->isEmpty()) {
                throw new \DomainException('Cart is empty.');
            }
            if (isset($dto['checked_item_ids'])
                && $items->pluck('id')->sort()->values()->all() !== collect($dto['checked_item_ids'])->sort()->values()->all()) {
                throw new \DomainException('The squad cart just changed. Please check it and try again.');
            }

            // Finalize sends the order to the session's store once it is set.
            $branch = $session->store_id === null ? $store : Store::find($session->store_id);
            if ($branch && ! $branch->isOpenNow()) {
                throw new SquadException('BRANCH_CLOSED', 'This branch is closed right now. Try again when it opens.');
            }

            foreach ($items as $item) {
                $item->update($this->priced(
                    fn () => $this->pricing->reprice($item),
                    $item->name ?? $item->product?->getName(app()->getLocale())
                ));
            }

            $perMember = $items->groupBy('squad_member_id')->map(
                fn ($lines) => (int) $lines->sum(fn (SquadCartItem $i) => $i->lineTotal())
            );
            if ($perMember->sum() <= 0) {
                throw new \DomainException('Nothing to pay for.');
            }

            foreach ($perMember as $memberId => $sharePiasters) {
                // A share of zero has nothing to charge, so it is settled.
                $free = $sharePiasters === 0;
                SquadPayment::create([
                    'squad_session_id' => $session->id,
                    'squad_member_id'  => $memberId,
                    'share_piasters'   => $sharePiasters,
                    'status'           => $free ? SquadPayment::STATUS_PAID : SquadPayment::STATUS_PENDING,
                    'gateway_stage'    => $free ? SquadPayment::STAGE_SETTLED : SquadPayment::STAGE_READY,
                    'paid_at'          => $free ? now() : null,
                ]);
            }

            $session->update([
                'store_id'            => $session->store_id ?? $store->id,
                'status'              => 'awaiting_payments',
                'payment_method'      => 'card',
                'payment_deadline_at' => $deadline,
            ]);
        });

        $session->refresh()->load('payments.member.customer');

        // The deadline is enforced by this job and, if it is lost, by the
        // squad:settle-payments sweep.
        $this->quietly(fn () => FinalizeSquadOrderJob::dispatch($session->id)->delay($deadline), 'finalize_job');
        // Listener fans out FCM pushes; SquadEvent broadcasts for sockets.
        $this->quietly(fn () => SquadCheckoutInitiated::dispatch($session), 'checkout_event');
        $this->notify($session->id, 'SquadCheckoutInitiated', [
            'payment_deadline_at' => $deadline->toIso8601String(),
            'payments'            => $session->payments->map(fn ($p) => [
                'id'              => $p->id,
                'member_id'       => $p->squad_member_id,
                'share_piasters'  => $p->share_piasters,
                'status'          => $p->status,
            ])->values(),
        ]);

        return $session;
    }

    /**
     * Member starts (or restarts) paying their share. Every attempt gets a
     * new gateway order, card session and idempotency key on the same row,
     * and is refused while an earlier charge is still being checked.
     */
    public function startPayment(Customer $caller, SquadSession $session): array
    {
        $member = $session->members()->where('customer_id', $caller->id)->first();
        if (! $member) {
            throw new \DomainException('You are not a member of this squad.');
        }

        $payment = $session->payments()->where('squad_member_id', $member->id)->latest('id')->first();
        if ($payment?->gateway_stage === SquadPayment::STAGE_UNKNOWN) {
            $this->checkUnknown($payment);
            $session->refresh();
        }

        $this->guardCanStartPayment($session, $payment?->fresh());

        // Slow gateway call: outside the lock, so check again after it.
        $gatewaySessionId = $this->mintMastercardSession();

        $payment = $this->locked($session, function (SquadSession $session) use ($payment, $gatewaySessionId) {
            $payment = $payment->fresh();
            $this->guardCanStartPayment($session, $payment);

            $payment->update([
                'gateway_order_id'          => $this->generateGatewayOrderId(),
                'mastercard_session_id'     => $gatewaySessionId,
                'mastercard_transaction_id' => SquadPayment::PAY_TRANSACTION,
                'auth_transaction_id'       => null,
                'idempotency_key'           => (string) Str::uuid(),
                'status'                    => SquadPayment::STATUS_PAYING,
                'gateway_stage'             => SquadPayment::STAGE_READY,
                'charge_started_at'         => null,
                'gateway_checked_at'        => null,
                'failed_reason'             => null,
            ]);

            return $payment;
        });

        return [
            'payment'          => $payment,
            'session_id'       => $payment->mastercard_session_id,
            'gateway_order'    => $payment->gateway_order_id,
            'transaction_id'   => $payment->mastercard_transaction_id,
            'session_js_url'   => $this->mastercardSessionJsUrl(),
            'webview_base_url' => $this->gatewayOrigin(),
            'amount_egp'       => Money::piastersToDecimalString($payment->share_piasters),
            'currency'         => $this->currency(),
            'deadline_at'      => optional($session->payment_deadline_at)->toIso8601String(),
        ];
    }

    private function guardCanStartPayment(SquadSession $session, ?SquadPayment $payment): void
    {
        if (! $session->isAwaitingPayments()) {
            throw new \DomainException('This squad is not collecting payments right now.');
        }
        if ($session->isPastPaymentDeadline()) {
            throw new \DomainException('The time to pay for this squad is over.');
        }
        if (! $payment) {
            throw new \DomainException('No payment is pending for you.');
        }
        if ($payment->isInFlight()) {
            throw new SquadException(
                'PAYMENT_BEING_CHECKED',
                'We are still checking your last payment with the bank. Please wait a moment before trying again.',
                409
            );
        }
        if ($payment->isPaid()) {
            throw new \DomainException('Your share is already paid.');
        }
        if (! in_array($payment->status, [SquadPayment::STATUS_PENDING, SquadPayment::STATUS_PAYING, SquadPayment::STATUS_FAILED], true)) {
            throw new \DomainException('No payment is pending for you.');
        }
    }

    /**
     * The member's card details are stored in the gateway session: run 3DS
     * and charge, exactly like OrderController::checkout. Safe to repeat:
     * only the request that claims the row talks to the gateway.
     *
     * @param array $dto idempotency_key, browser_details (incl. ipAddress)
     * @return array{payment: SquadPayment, redirect_html: ?string} redirect_html is set when the bank wants a challenge
     */
    public function verifyPayment(Customer $caller, SquadSession $session, array $dto): array
    {
        $member = $session->members()->where('customer_id', $caller->id)->first();
        $payment = SquadPayment::where('idempotency_key', $dto['idempotency_key'] ?? '')
            ->where('squad_session_id', $session->id)
            ->first();
        if (! $member || ($payment && $payment->squad_member_id !== $member->id)) {
            throw new \DomainException('You can only verify your own payment.');
        }
        if (! $payment) {
            throw new \DomainException('This payment attempt is no longer valid. Please start again.');
        }

        if ($payment->gateway_stage === SquadPayment::STAGE_UNKNOWN) {
            $this->checkUnknown($payment);
        }

        $claimed = $this->locked($session, function (SquadSession $session) use ($payment) {
            $payment->refresh();
            if ($payment->status === SquadPayment::STATUS_PENDING) {
                throw new \DomainException('Start the payment first.');
            }
            if ($payment->status !== SquadPayment::STATUS_PAYING) {
                return false;
            }
            if ($payment->isInFlight()) {
                return false;
            }
            if (! $session->isAwaitingPayments() || $session->isPastPaymentDeadline()) {
                $payment->update([
                    'status'        => SquadPayment::STATUS_FAILED,
                    'gateway_stage' => SquadPayment::STAGE_DECLINED,
                    'failed_reason' => $session->isAwaitingPayments() ? 'deadline_elapsed' : 'session_no_longer_collecting',
                ]);

                return false;
            }

            return $this->attemptQuery($payment, [SquadPayment::STAGE_READY])
                ->update(['gateway_stage' => SquadPayment::STAGE_AUTHENTICATING]) === 1;
        });
        $payment->refresh();

        if (! $claimed) {
            // Same request again while the bank challenge is open: show it again.
            if ($payment->gateway_stage === SquadPayment::STAGE_CHALLENGE && $payment->status === SquadPayment::STATUS_PAYING) {
                $html = Cache::get($this->challengeKey($payment));
                if (is_string($html)) {
                    return ['payment' => $payment, 'redirect_html' => $html];
                }
                $payment = $this->failAttempt($payment, 'session_expired');
            }

            return ['payment' => $payment, 'redirect_html' => null];
        }

        return $this->authenticateAndCharge($payment, (array) ($dto['browser_details'] ?? []));
    }

    private function authenticateAndCharge(SquadPayment $payment, array $browserDetails): array
    {
        $amount = Money::piastersToDecimalString($payment->share_piasters);

        try {
            $auth = $this->mastercard->initiateAuthentication(
                $payment->gateway_order_id,
                SquadPayment::AUTH_TRANSACTION,
                $this->currency(),
                $payment->mastercard_session_id
            );
            $authTransactionId = null;

            if (($auth['success'] ?? false) && ($auth['authentication_required'] ?? true)) {
                $authTransactionId = SquadPayment::AUTH_TRANSACTION;
                $auth = $this->mastercard->authenticatePayer(
                    $payment->gateway_order_id,
                    SquadPayment::AUTH_TRANSACTION,
                    $amount,
                    $this->currency(),
                    $payment->mastercard_session_id,
                    rtrim((string) config('app.url'), '/') . '/api/v1/payment/mastercard/squad-3ds-return/' . $payment->gateway_order_id,
                    $browserDetails
                );
            }
        } catch (\Throwable $e) {
            // Nothing was charged yet, so this is a plain failure.
            Log::error('SQUAD_AUTHENTICATION_ERROR', ['squad_payment_id' => $payment->id, 'error' => $e->getMessage()]);
            $auth = ['success' => false, 'error' => 'GATEWAY_ERROR'];
        }

        if (! ($auth['success'] ?? false)) {
            return ['payment' => $this->failAttempt($payment, match ($auth['error'] ?? '') {
                'CARD_NOT_SUPPORTED' => 'card_not_supported_use_another',
                'CARD_AUTH_DECLINED' => 'authentication_failed',
                default              => 'payment_gateway_error',
            }), 'redirect_html' => null];
        }

        if ($auth['requires_redirect'] ?? false) {
            $html = (string) $auth['redirect_html'];
            Cache::put($this->challengeKey($payment), $html, now()->addMinutes(self::PAYMENT_WINDOW_MINUTES + 5));
            $waiting = $this->attemptQuery($payment, [SquadPayment::STAGE_AUTHENTICATING])->update([
                'gateway_stage'       => SquadPayment::STAGE_CHALLENGE,
                'auth_transaction_id' => $authTransactionId,
            ]) === 1;

            return ['payment' => $payment->refresh(), 'redirect_html' => $waiting ? $html : null];
        }

        return [
            'payment'       => $this->charge($payment, SquadPayment::STAGE_AUTHENTICATING, $authTransactionId),
            'redirect_html' => null,
        ];
    }

    /**
     * The bank sent the member back after a challenge.
     *
     * @return array{session_id: ?int, error: ?string} error null means paid
     */
    public function completeChallenge(string $gatewayOrderId, string $recommendation): array
    {
        $payment = SquadPayment::where('gateway_order_id', $gatewayOrderId)->first();
        if (! $payment) {
            return ['session_id' => null, 'error' => 'session_expired'];
        }

        if ($payment->gateway_stage === SquadPayment::STAGE_CHALLENGE && $payment->status === SquadPayment::STATUS_PAYING) {
            $payment = $recommendation !== '' && $recommendation !== 'PROCEED'
                ? $this->failAttempt($payment, 'authentication_failed')
                : $this->charge($payment, SquadPayment::STAGE_CHALLENGE, $payment->auth_transaction_id ?? SquadPayment::AUTH_TRANSACTION);
        }

        $error = match (true) {
            $payment->awaitsRefund(), $payment->status === SquadPayment::STATUS_REFUNDED => 'squad_closed',
            $payment->isPaid()     => null,
            $payment->isInFlight() => 'payment_processing',
            $payment->status === SquadPayment::STATUS_PAYING => 'payment_processing',
            $payment->failed_reason === 'authentication_failed' => 'authentication_failed',
            in_array($payment->failed_reason, ['session_no_longer_collecting', 'session_cancelled', 'deadline_elapsed', 'skipped_by_host', 'skipped_by_push_now'], true) => 'squad_closed',
            default => 'payment_failed',
        };

        return ['session_id' => $payment->squad_session_id, 'error' => $error];
    }

    /** Claim the share and send exactly one PAY for this attempt. */
    private function charge(SquadPayment $payment, string $fromStage, ?string $authTransactionId): SquadPayment
    {
        $claimed = $this->locked($payment->session, function (SquadSession $session) use ($payment, $fromStage, $authTransactionId) {
            if (! $session->isAwaitingPayments() || $session->isPastPaymentDeadline()) {
                return false;
            }

            return $this->attemptQuery($payment, [$fromStage])->update([
                'gateway_stage'       => SquadPayment::STAGE_CHARGING,
                'auth_transaction_id' => $authTransactionId,
                'charge_started_at'   => now(),
            ]) === 1;
        });

        if (! $claimed) {
            // Someone else is charging this attempt, or it is over. Only the
            // second case changes the row: failAttempt leaves the first alone.
            $open = $payment->session->fresh()->isAwaitingPayments();

            return $this->failAttempt($payment, $open ? 'deadline_elapsed' : 'session_no_longer_collecting', [$fromStage]);
        }

        try {
            $result = $this->mastercard->pay(
                gatewayOrderId: $payment->gateway_order_id,
                transactionId:  SquadPayment::PAY_TRANSACTION,
                amount:         Money::piastersToDecimalString($payment->share_piasters),
                currency:       $this->currency(),
                sessionId:      $payment->mastercard_session_id,
                authenticationTransactionId: $authTransactionId,
            );
        } catch (\Throwable $e) {
            Log::error('SQUAD_PAY_NO_ANSWER', ['squad_payment_id' => $payment->id, 'error' => $e->getMessage()]);
            $result = ['success' => false, 'outcome' => 'unknown'];
        }

        if ($result['success'] ?? false) {
            return $this->settle($payment, 'paid');
        }
        // Without credentials no request was sent.
        if (($result['outcome'] ?? 'unknown') === 'declined' || ($result['error'] ?? '') === 'PAYMENT_CONFIG_MISSING') {
            return $this->settle($payment, 'not_paid', 'payment_declined');
        }

        $payment = $this->settle($payment, 'unknown');

        return $this->checkUnknown($payment);
    }

    /**
     * Record what became of a PAY. Only the attempt that was charging (or
     * unknown) is touched, so repeated answers change nothing. A success
     * also counts after the same attempt was written off as not paid.
     *
     * Money that arrives when the share is no longer wanted (squad closed,
     * cancelled, member skipped or timed out) is sent back at once.
     */
    private function settle(SquadPayment $payment, string $state, string $reason = 'payment_declined'): SquadPayment
    {
        [$changed, $late] = $this->locked($payment->session, function (SquadSession $session) use ($payment, $state, $reason) {
            $row = SquadPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($row->gateway_order_id !== $payment->gateway_order_id) {
                if ($state !== 'paid') {
                    return [false, false];
                }
                // The row now belongs to a later attempt. Keep this money in
                // its own row until it is refunded.
                $replaced = SquadReplacedCharge::firstOrCreate(
                    ['gateway_order_id' => $payment->gateway_order_id],
                    [
                        'squad_payment_id' => $payment->id,
                        'share_piasters'   => $payment->share_piasters,
                        'gateway_stage'    => SquadPayment::STAGE_REFUND_DUE,
                    ]
                );

                return [false, $replaced];
            }
            if (! $row->isInFlight() && ! ($state === 'paid' && $row->gateway_stage === SquadPayment::STAGE_DECLINED)) {
                return [false, false];
            }

            $wanted = $session->isAwaitingPayments()
                && in_array($row->status, [SquadPayment::STATUS_PAYING, SquadPayment::STATUS_FAILED], true);

            if ($state === 'paid') {
                $row->update([
                    'status'             => SquadPayment::STATUS_PAID,
                    'paid_at'            => now(),
                    'gateway_checked_at' => now(),
                    'gateway_stage'      => $wanted ? SquadPayment::STAGE_SETTLED : SquadPayment::STAGE_REFUND_DUE,
                    'failed_reason'      => $wanted ? null : 'paid_after_squad_closed',
                ]);

                return [true, ! $wanted];
            }

            if ($state === 'unknown') {
                $row->update(['gateway_stage' => SquadPayment::STAGE_UNKNOWN]);

                return [false, false];
            }

            // not_paid, or refunded at the gateway by someone outside the app.
            $row->update([
                'gateway_stage'      => SquadPayment::STAGE_DECLINED,
                'gateway_checked_at' => now(),
            ] + ($row->status === SquadPayment::STATUS_PAYING ? [
                'status'        => SquadPayment::STATUS_FAILED,
                'failed_reason' => $state === 'refunded' ? 'payment_refunded' : $reason,
            ] : []));

            return [true, false];
        });

        if ($late instanceof SquadReplacedCharge) {
            $this->quietly(fn () => $this->refunder->refundReplaced($late), 'refund_replaced_attempt');
        }
        $payment->refresh();
        if ($late === true) {
            Log::warning('SQUAD_LATE_PAYMENT_REFUND', [
                'squad_payment_id' => $payment->id,
                'gateway_order_id' => $payment->gateway_order_id,
            ]);
            $this->refunder->refund($payment);
            $payment->refresh();
        }
        if ($changed) {
            $this->notifyPayment($payment);
            $this->evaluateFinalize($payment->session->fresh());
            $payment->refresh();
        }

        return $payment;
    }

    /** Ask the gateway what became of a PAY whose answer was lost. */
    public function checkUnknown(SquadPayment $payment): SquadPayment
    {
        if ($payment->gateway_stage !== SquadPayment::STAGE_UNKNOWN) {
            return $payment;
        }

        $known = $this->mastercard->retrieveOrder($payment->gateway_order_id);
        SquadPayment::whereKey($payment->id)->update(['gateway_checked_at' => now()]);

        if (in_array($known['state'], ['paid', 'refunded'], true)) {
            if (Money::toPiasters($known['captured']) !== $payment->share_piasters) {
                Log::critical('SQUAD_CAPTURED_AMOUNT_MISMATCH', [
                    'squad_payment_id' => $payment->id,
                    'gateway_order_id' => $payment->gateway_order_id,
                    'captured'         => $known['captured'],
                    'share_piasters'   => $payment->share_piasters,
                ]);

                return $payment->refresh();
            }

            return $this->settle($payment, $known['state']);
        }

        // "Not paid" right after a timeout may only mean "not arrived yet".
        $arrived = $payment->charge_started_at === null
            || $payment->charge_started_at->lte(now()->subSeconds(self::LOOKUP_TRUST_SECONDS));
        if ($known['state'] === 'not_paid' && $arrived) {
            return $this->settle($payment, 'not_paid', 'payment_not_completed');
        }

        return $payment->refresh();
    }

    /** End an attempt that has not been charged. Leaves any other attempt alone. */
    private function failAttempt(
        SquadPayment $payment,
        string $reason,
        array $stages = [SquadPayment::STAGE_AUTHENTICATING, SquadPayment::STAGE_CHALLENGE],
    ): SquadPayment {
        $failed = $this->locked($payment->session, function () use ($payment, $reason, $stages) {
            $row = $this->attemptQuery($payment, $stages)->lockForUpdate()->first();

            return $row !== null && $row->update([
                'status'        => SquadPayment::STATUS_FAILED,
                'gateway_stage' => SquadPayment::STAGE_DECLINED,
                'failed_reason' => $reason,
            ]);
        });

        $payment->refresh();
        if ($failed) {
            $this->notifyPayment($payment);
            $this->evaluateFinalize($payment->session->fresh());
        }

        return $payment;
    }

    /** This attempt (not a later one on the same row), still paying, in one of these stages. */
    private function attemptQuery(SquadPayment $payment, array $stages): \Illuminate\Database\Eloquent\Builder
    {
        return SquadPayment::whereKey($payment->id)
            ->where('status', SquadPayment::STATUS_PAYING)
            ->where('gateway_order_id', $payment->gateway_order_id)
            ->where(function ($q) use ($stages) {
                $q->whereIn('gateway_stage', $stages);
                if (in_array(SquadPayment::STAGE_READY, $stages, true)) {
                    $q->orWhereNull('gateway_stage');
                }
            });
    }

    /**
     * Host drops a member who has not paid; their items leave the order.
     * Not possible for a paid member or while their charge is running.
     */
    public function skipMember(Customer $host, SquadSession $session, SquadMember $member): SquadPayment
    {
        $this->guardIsHost($host, $session);
        $this->checkUnknownCharges($session);

        $payment = $this->locked($session, function (SquadSession $session) use ($member) {
            if (! $session->isAwaitingPayments()) {
                throw new \DomainException('Squad is no longer collecting payments.');
            }

            $payment = $session->payments()->where('squad_member_id', $member->id)->latest('id')->first();
            if ($payment?->isPaid()) {
                throw new \DomainException('Cannot skip a paid member.');
            }
            if (! $payment || ! in_array($payment->status, [SquadPayment::STATUS_PENDING, SquadPayment::STATUS_PAYING, SquadPayment::STATUS_FAILED], true)) {
                throw new \DomainException('No active payment for that member.');
            }
            $this->guardNoCharge($payment->isInFlight());

            $payment->update([
                'status'        => SquadPayment::STATUS_SKIPPED,
                'failed_reason' => 'skipped_by_host',
            ]);

            return $payment;
        });

        $this->notifyPayment($payment);
        $this->evaluateFinalize($session->fresh());

        return $payment;
    }

    /**
     * Host clicks "Push now" — everyone who has not paid is dropped and the
     * order is made from the paid shares. Needs at least one paid share and
     * no charge in progress.
     */
    public function pushNow(Customer $host, SquadSession $session): Order
    {
        $this->guardIsHost($host, $session);
        $this->checkUnknownCharges($session);

        // The last answer from the gateway may just have closed the squad.
        $session->refresh();
        if ($session->status === 'checked_out' && $session->order_id) {
            return Order::findOrFail($session->order_id);
        }
        if (! $session->isAwaitingPayments()) {
            throw new \DomainException('Squad is no longer collecting payments.');
        }
        if ($session->payableShares()->where('share_piasters', '>', 0)->doesntExist()) {
            throw new \DomainException('Nothing paid yet — wait for at least one share.');
        }

        return $this->finalizeSquadOrder($session, reason: 'host_push_now');
    }

    /**
     * Host cancels the squad. Paid shares are refunded right away; a refund
     * that fails is logged and retried by the sweep.
     */
    public function cancelSession(Customer $host, SquadSession $session): void
    {
        $this->guardIsHost($host, $session);
        $this->checkUnknownCharges($session);

        $this->locked($session, function (SquadSession $session) {
            if (in_array($session->status, ['checked_out', 'cancelled'], true)) {
                throw new \DomainException('Squad already closed.');
            }
            $this->guardNoCharge($session->hasChargeInFlight());

            $session->payments()
                ->whereIn('status', [SquadPayment::STATUS_PENDING, SquadPayment::STATUS_PAYING])
                ->update([
                    'status'        => SquadPayment::STATUS_FAILED,
                    'gateway_stage' => SquadPayment::STAGE_DECLINED,
                    'failed_reason' => 'session_cancelled',
                ]);
            $this->refunder->markDue($session, 'session_cancelled');
            $session->update(['status' => 'cancelled']);
        });

        $session->refresh();
        $this->refunder->refundDue($session);

        $this->notify($session->id, 'SquadCancelled', ['cancelled_by' => $host->name]);
    }

    /**
     * Close the squad: one order with the paid members' items, or cancelled
     * when nobody paid. Runs once, whoever calls it:
     *   - evaluateFinalize() (everyone paid or was skipped)
     *   - pushNow() (host)
     *   - FinalizeSquadOrderJob / the sweep (deadline)
     */
    public function finalizeSquadOrder(SquadSession $session, string $reason = 'auto'): Order
    {
        [$order, $outcome] = $this->locked($session, function (SquadSession $session) use ($reason) {
            if (! $session->isAwaitingPayments()) {
                if ($session->order_id) {
                    return [Order::findOrFail($session->order_id), 'existing'];
                }
                throw new \DomainException('Session is not in a finalizable state.');
            }

            // Too late for an order. With money in it, a person decides;
            // without, it is closed below like any other unpaid squad.
            if ($session->paymentEndedMoreThan(self::ORDER_WINDOW_MINUTES) && $session->mayHoldMoney()) {
                $firstTime = $session->payment_review_at === null;
                if ($firstTime) {
                    $session->update(['payment_review_at' => now()]);
                }

                return [null, $firstTime ? 'too_old_new' : 'too_old'];
            }

            // Never close past a running charge. At the deadline, a charge
            // whose result stays unknown stops holding up the others after a
            // while; if it turns out paid, settle() refunds it.
            $graceOver = $reason === 'deadline_elapsed'
                && $session->payment_deadline_at?->lte(now()->subMinutes(self::UNKNOWN_GRACE_MINUTES));
            $this->guardNoCharge($graceOver
                ? $session->payments()->where('status', SquadPayment::STATUS_PAYING)->where('gateway_stage', SquadPayment::STAGE_CHARGING)->exists()
                : $session->hasChargeInFlight());

            if ($reason === 'auto' && ! $session->allPaymentsResolved()) {
                throw new \DomainException('Some members have not paid yet.');
            }

            $session->payments()
                ->whereIn('status', [SquadPayment::STATUS_PENDING, SquadPayment::STATUS_PAYING])
                ->update([
                    'status'        => SquadPayment::STATUS_TIMED_OUT,
                    'failed_reason' => $reason === 'host_push_now' ? 'skipped_by_push_now' : 'deadline_elapsed',
                ]);

            $shares = $session->payableShares()->get();
            $paidPiasters = (int) $shares->sum('share_piasters');
            if ($paidPiasters === 0) {
                $session->update(['status' => 'cancelled']);

                return [null, 'no_payments'];
            }

            $items = $session->cartItems()
                ->with('product')
                ->whereIn('squad_member_id', $shares->pluck('squad_member_id'))
                ->get();
            $itemsPiasters = (int) $items->sum(fn (SquadCartItem $i) => $i->lineTotal());

            if ($itemsPiasters !== $paidPiasters) {
                // Cannot happen while the cart is locked. Better to give the
                // money back than to make an order that does not match it.
                Log::critical('SQUAD_TOTAL_MISMATCH', [
                    'squad_session_id' => $session->id,
                    'items_piasters'   => $itemsPiasters,
                    'paid_piasters'    => $paidPiasters,
                ]);
                $this->refunder->markDue($session, 'order_failed');
                $session->update(['status' => 'cancelled']);

                return [null, 'order_failed'];
            }

            $total = Money::piastersToDecimalString($paidPiasters);
            $order = Order::create([
                'platform'          => ClientPlatform::SQUAD,
                'customer_id'       => $session->host_id,
                'store_id'          => $session->store_id,
                'status'            => 'received',
                'total'             => $total,
                'subtotal'          => $total,
                'discount'          => 0,
                'payment_method'    => 'card',
                'payment_method_id' => PaymentMethod::where('code', 'card')->value('id'),
                'pickup_code'       => $this->orders->generatePickupCode(),
                // Unique per store: a second order for this squad is refused by the DB.
                'idempotency_key'   => 'squad-' . $session->id,
                'items_snapshot'    => $items->map(fn (SquadCartItem $i) => $this->pricing->snapshotLine($i))->values()->all(),
                'modifiers_snapshot' => $items->map(fn () => null)->values()->all(),
            ]);
            // gateway_order_id stays empty: there is one per member, on
            // squad_payments. RefundService handles squad orders from there.

            $session->update(['status' => 'checked_out', 'order_id' => $order->id]);

            return [$order, 'created'];
        });

        $session->refresh();

        if ($outcome === 'existing') {
            return $order;
        }

        if ($outcome === 'too_old' || $outcome === 'too_old_new') {
            if ($outcome === 'too_old_new') {
                $this->logTooOld($session);
            }
            throw new SquadException(
                'SQUAD_TOO_OLD',
                'It is too late to order for this squad. Cancel it to refund everyone who paid.'
            );
        }

        if ($order === null) {
            $this->refunder->refundDue($session);
            $this->notify($session->id, 'SquadCancelled', ['cancelled_by' => 'system', 'reason' => $outcome]);
            throw new \DomainException($outcome === 'no_payments'
                ? 'Nobody paid, so the squad was cancelled.'
                : 'The order could not be made. Everyone who paid is being refunded.');
        }

        // The order exists and is paid from here on: nothing below may fail
        // the request. If a listener throws, still send it to the branch
        // (the job does nothing when the order was already pushed).
        if (! $this->quietly(fn () => event(new OrderCreated($order)), 'order_created')) {
            $this->quietly(fn () => PushOrderToFoodics::dispatch($order->id), 'foodics_push');
        }
        $this->notify($session->id, 'SquadCheckedOut', [
            'order_id' => $order->id,
            'total'    => Money::toPiasters((float) $order->total),
            'reason'   => $reason,
        ]);

        return $order;
    }

    /** Once per squad (payment_review_at): nothing was ordered or refunded. */
    private function logTooOld(SquadSession $session): void
    {
        $shares = $session->payments()->where('share_piasters', '>', 0)->get();
        $paid   = $shares->where('status', SquadPayment::STATUS_PAID);

        Log::critical('SQUAD_TOO_OLD_TO_ORDER', [
            'squad_session_id'    => $session->id,
            'payment_deadline_at' => $session->payment_deadline_at?->toIso8601String(),
            'paid_payment_ids'    => $paid->pluck('id')->all(),
            'paid_piasters'       => $paid->sum('share_piasters'),
            'unclear_payment_ids' => $shares->where('status', '!=', SquadPayment::STATUS_PAID)->whereNotNull('gateway_order_id')->pluck('id')->values()->all(),
            'action_required'     => 'Members may have been charged and got no order. Check the payments in the gateway portal and refund them. Nothing is ordered or refunded automatically.',
        ]);
    }

    /**
     * Sweep, every minute: finish what a lost request, worker or delayed
     * job left behind. Every step is safe to repeat.
     *
     * Every step handles at least one row per run and then stops when its
     * share of $budgetSeconds is used, so a slow gateway cannot starve the
     * later steps. One gateway call can still run past the budget.
     */
    public function settleOpenPayments(float $budgetSeconds = 45): void
    {
        $started = hrtime(true);
        // For ->each(): false (stop) once this part of the budget is used.
        $timeLeft = fn (float $share): bool => (hrtime(true) - $started) / 1e9 < $budgetSeconds * $share;

        // Charges whose request died: the result is unknown now.
        SquadPayment::where('gateway_stage', SquadPayment::STAGE_CHARGING)
            ->where('charge_started_at', '<', now()->subSeconds(self::STALE_CHARGE_SECONDS))
            ->update(['gateway_stage' => SquadPayment::STAGE_UNKNOWN]);

        // Every minute for the first hour, then every 30 minutes.
        SquadPayment::where('gateway_stage', SquadPayment::STAGE_UNKNOWN)
            ->where(fn ($q) => $q
                ->where('charge_started_at', '>', now()->subHour())
                ->orWhereNull('gateway_checked_at')
                ->orWhere('gateway_checked_at', '<', now()->subMinutes(30)))
            ->orderBy('gateway_checked_at')
            ->limit(50)
            ->get()
            ->each(function (SquadPayment $payment) use ($timeLeft) {
                $this->quietly(function () use ($payment) {
                    $payment = $this->checkUnknown($payment);
                    if ($payment->isInFlight() && $payment->charge_started_at?->lt(now()->subHour())) {
                        Log::critical('SQUAD_PAYMENT_STILL_UNKNOWN', [
                            'squad_payment_id' => $payment->id,
                            'gateway_order_id' => $payment->gateway_order_id,
                            'action_required'  => 'Check this order in the gateway portal.',
                        ]);
                    }
                }, 'sweep_lookup');

                return $timeLeft(0.5);
            });

        // Authentications whose request died: nothing was charged, let the member retry.
        SquadPayment::where('status', SquadPayment::STATUS_PAYING)
            ->where('gateway_stage', SquadPayment::STAGE_AUTHENTICATING)
            ->where('updated_at', '<', now()->subSeconds(self::STALE_AUTHENTICATION_SECONDS))
            ->limit(50)
            ->get()
            ->each(function (SquadPayment $payment) use ($timeLeft) {
                $this->quietly(
                    fn () => $this->failAttempt($payment, 'payment_gateway_error', [SquadPayment::STAGE_AUTHENTICATING]),
                    'sweep_authentication'
                );

                return $timeLeft(0.6);
            });

        // Squads waiting for a person are left alone.
        SquadSession::whereIn('status', self::COLLECTING)
            ->whereNull('payment_review_at')
            ->orderBy('payment_deadline_at')
            ->limit(200)
            ->get()
            ->each(function (SquadSession $session) use ($timeLeft) {
                $this->quietly(fn () => $this->evaluateFinalize($session), 'sweep_finalize');

                return $timeLeft(0.8);
            });

        $this->quietly(fn () => $this->refunder->retryPending(fn () => $timeLeft(1.0)), 'sweep_refunds');
    }

    // -----------------------------------------------------------------------
    // Internal helpers
    // -----------------------------------------------------------------------

    /** Close the squad if nobody is left to wait for or the time is over. */
    private function evaluateFinalize(SquadSession $session): void
    {
        if (! $session->isAwaitingPayments()) {
            return;
        }

        $reason = match (true) {
            $session->allPaymentsResolved()    => 'auto',
            $session->isPastPaymentDeadline(),
            $session->paymentEndedMoreThan(self::ORDER_WINDOW_MINUTES) => 'deadline_elapsed',
            default                            => null,
        };

        if ($reason !== null) {
            try {
                $this->finalizeSquadOrder($session, $reason);
            } catch (\DomainException $e) {
                // A charge is still running, someone else closed it, or
                // nobody paid. The sweep comes back for the first case.
                Log::info('SQUAD_FINALIZE_NOT_DONE', ['squad_session_id' => $session->id, 'reason' => $e->getMessage()]);
            } catch (\Throwable $e) {
                // The caller just took a payment: that must still be
                // reported as paid. The sweep tries again in a minute.
                Log::critical('SQUAD_FINALIZE_FAILED', ['squad_session_id' => $session->id, 'error' => $e->getMessage()]);
            }

            return;
        }

        // At least one share is settled: lets the UI show progress and
        // gives the host the "push now" button.
        if ($session->payments()->whereIn('status', [
            SquadPayment::STATUS_PAID,
            SquadPayment::STATUS_FAILED,
            SquadPayment::STATUS_SKIPPED,
        ])->exists()) {
            SquadSession::whereKey($session->id)
                ->where('status', 'awaiting_payments')
                ->update(['status' => 'partially_paid']);
        }
    }

    /** Run $fn in a transaction that holds this squad's row lock. DB work only. */
    private function locked(SquadSession $session, callable $fn): mixed
    {
        return DB::transaction(
            fn () => $fn(SquadSession::whereKey($session->id)->lockForUpdate()->firstOrFail()),
            3
        );
    }

    private function checkUnknownCharges(SquadSession $session): void
    {
        $session->payments()
            ->where('status', SquadPayment::STATUS_PAYING)
            ->where('gateway_stage', SquadPayment::STAGE_UNKNOWN)
            ->get()
            ->each(fn (SquadPayment $payment) => $this->checkUnknown($payment));
    }

    private function guardNoCharge(bool $inFlight): void
    {
        if ($inFlight) {
            throw new SquadException(
                'PAYMENT_IN_PROGRESS',
                'A member is paying right now. Try again in a moment.',
                409
            );
        }
    }

    private function guardItemInSession(SquadMember $member, SquadCartItem $item): void
    {
        if ($item->squad_session_id !== $member->squad_session_id) {
            throw new \DomainException('This item is not in your squad.');
        }
    }

    /** Pricing problems are the customer's to fix, so report them as such. */
    private function priced(callable $fn, ?string $itemName = null): array
    {
        try {
            return $fn();
        } catch (\InvalidArgumentException $e) {
            throw new \DomainException(($itemName ? "{$itemName}: " : '') . $e->getMessage());
        }
    }

    private function currency(): string
    {
        return config('mastercard.currency', 'EGP');
    }

    private function challengeKey(SquadPayment $payment): string
    {
        return 'squad_3ds_challenge:' . $payment->gateway_order_id;
    }

    /** Side effects (sockets, pushes, queue) must never break a payment. */
    private function quietly(callable $fn, string $what): bool
    {
        try {
            $fn();

            return true;
        } catch (\Throwable $e) {
            Log::error('SQUAD_SIDE_EFFECT_FAILED', ['what' => $what, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function notify(int $sessionId, string $name, array $payload): void
    {
        $this->quietly(function () use ($sessionId, $name, $payload) {
            broadcast(new SquadEvent($sessionId, $name, $payload));
        }, $name);
    }

    private function notifyCart(int $sessionId): void
    {
        $this->quietly(function () use ($sessionId) {
            if ($session = SquadSession::find($sessionId)) {
                broadcast(new SquadEvent($session->id, 'SquadCartUpdated', $this->cartPayload($session)));
            }
        }, 'SquadCartUpdated');
    }

    private function notifyPayment(SquadPayment $payment): void
    {
        $this->notify($payment->squad_session_id, 'SquadPaymentUpdated', [
            'payment_id'     => $payment->id,
            'member_id'      => $payment->squad_member_id,
            'status'         => $payment->status,
            'share_piasters' => $payment->share_piasters,
            'paid_at'        => optional($payment->paid_at)->toIso8601String(),
            'failed_reason'  => $payment->failed_reason,
            'refund_failed'  => $payment->refundFailed(),
            'session_status' => SquadSession::whereKey($payment->squad_session_id)->value('status'),
        ]);
    }

    private function mintMastercardSession(): string
    {
        // Replicates MastercardHostedSessionController::createSession.
        // Kept inline rather than extracted so the controller's response
        // shape (success/error JSON) doesn't leak into the service layer.
        $merchantId  = config('mastercard.merchant_id');
        $apiUsername = config('mastercard.api_username') ?: $merchantId;
        $apiPassword = config('mastercard.api_password');
        $base        = rtrim(config('mastercard.gateway'), '/');
        $version     = config('mastercard.api_version');

        if (! $apiUsername || ! $apiPassword) {
            throw new SquadException('PAYMENT_CONFIG_MISSING', 'payment_gateway_not_configured', 503);
        }

        $url = "{$base}/api/rest/version/{$version}/merchant/{$merchantId}/session";
        try {
            $response = Http::withBasicAuth($apiUsername, $apiPassword)
                ->withHeaders(['Accept' => 'application/json', 'Content-Type' => 'application/json'])
                ->post($url, ['session' => ['authenticationLimit' => 25]]);
        } catch (ConnectionException $e) {
            Log::error('Mastercard session connection failed', ['message' => $e->getMessage()]);
            throw new SquadException('SESSION_CREATE_FAILED', 'payment_gateway_unreachable', 502);
        }

        if (! $response->successful()) {
            Log::warning('Mastercard session mint failed', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);
            throw new SquadException('SESSION_CREATE_FAILED', 'payment_gateway_error', 502);
        }

        $sessionId = $response->json('session.id');
        if (! $sessionId) {
            throw new SquadException('SESSION_CREATE_FAILED', 'invalid_gateway_response', 502);
        }
        return $sessionId;
    }

    private function mastercardSessionJsUrl(): string
    {
        $merchantId = config('mastercard.merchant_id');
        $base       = rtrim(config('mastercard.gateway'), '/');
        $version    = config('mastercard.api_version');
        return "{$base}/form/version/{$version}/merchant/{$merchantId}/session.js";
    }

    /** Origin of the gateway: the app loads the card form with this as its base URL. */
    private function gatewayOrigin(): string
    {
        $parts = parse_url((string) config('mastercard.gateway'));

        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '') . '/';
    }

    private function generateGatewayOrderId(): string
    {
        // One per attempt. Also the unguessable {ref} of the public 3DS return URL.
        return 'KIP-SQ-' . strtoupper(Str::random(12));
    }

    private function guardIsHost(Customer $caller, SquadSession $session): void
    {
        if ($session->host_id !== $caller->id) {
            throw new \DomainException('Only the host can perform this action.');
        }
    }

    private function generateInviteCode(): string
    {
        do {
            $code = strtoupper(Str::random(6));
        } while (SquadSession::where('invite_code', $code)->exists());

        return $code;
    }

    private function cartPayload(SquadSession $session): array
    {
        $session->load('cartItems.product');
        $items    = $session->cartItems;
        $extras   = $this->pricing->extras($items);
        $subtotal = $items->sum(fn ($i) => $i->lineTotal());

        return [
            'items'    => $items->map(fn ($i) => [
                'id'          => $i->id,
                'product_id'  => $i->product_id,
                'name_en'     => $i->product?->getName('en') ?? '',
                'name_ar'     => $i->product?->getName('ar') ?? '',
                'quantity'    => $i->quantity,
                'unit_price'  => $i->unit_price,
                'line_total'  => $i->lineTotal(),
                'member_id'   => $i->squad_member_id,
                'note'        => $i->note,
                'extras'      => $extras[$i->id] ?? [],
            ])->toArray(),
            'totals' => [
                'subtotal'   => $subtotal,
                'item_count' => $items->sum('quantity'),
            ],
        ];
    }
}
