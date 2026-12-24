<?php

namespace App\Http\Controllers\Api\V1;

use App\Core\Models\SquadCartItem;
use App\Core\Models\SquadMember;
use App\Core\Models\SquadPayment;
use App\Core\Models\SquadSession;
use App\Core\Models\Store;
use App\Exceptions\SquadException;
use App\Http\Controllers\Controller;
use App\Services\Squad\SquadPricing;
use App\Services\SquadOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SquadController extends Controller
{
    public function __construct(private SquadOrderService $service, private SquadPricing $pricing) {}

    /** GET /api/v1/squad — list current user's active squads (host or member) */
    public function index(): JsonResponse
    {
        $customer = auth('api')->user();

        $sessions = SquadSession::query()
            // Include split-pay-in-flight states so members in the pay
            // window still see the squad on their lobby.
            ->whereIn('status', ['open', 'locked', 'awaiting_payments', 'partially_paid'])
            ->where(function ($q) use ($customer) {
                $q->where('host_id', $customer->id)
                  ->orWhereHas('members', fn ($m) => $m->where('customer_id', $customer->id));
            })
            ->with(['host', 'store', 'members', 'cartItems.product', 'payments'])
            ->orderByDesc('updated_at')
            ->get();

        return apiSuccess([
            'squads' => $sessions->map(fn ($s) => $this->formatSession($s))->values(),
        ]);
    }

    /** POST /api/v1/squad — create a squad with no store assigned (set at checkout) */
    public function create(Request $request): JsonResponse
    {
        $customer = auth('api')->user();

        try {
            $session = $this->service->createSession($customer);
        } catch (\DomainException $e) {
            return $this->squadError($e);
        }

        return apiSuccess(['session' => $this->formatSession($session)], 201);
    }

    /** POST /api/v1/squad/join */
    public function join(Request $request): JsonResponse
    {
        $data     = $request->validate(['invite_code' => ['required', 'string', 'max:8']]);
        $customer = auth('api')->user();

        try {
            $member = $this->service->joinSession($customer, strtoupper($data['invite_code']));
        } catch (\DomainException $e) {
            return $this->squadError($e);
        }

        $session = $member->session->load(['host', 'store', 'members']);
        return apiSuccess(['session' => $this->formatSession($session)]);
    }

    /** GET /api/v1/squad/{session} */
    public function show(SquadSession $session): JsonResponse
    {
        $this->authorizeAccess($session);
        $session->load(['host', 'store', 'members', 'cartItems.product', 'cartItems.member', 'payments']);
        return apiSuccess(['session' => $this->formatSession($session)]);
    }

    /** DELETE /api/v1/squad/{session} */
    public function cancel(SquadSession $session): JsonResponse
    {
        $customer = auth('api')->user();
        try {
            $this->service->cancelSession($customer, $session);
        } catch (\DomainException $e) {
            return $this->squadError($e);
        }
        return apiSuccess(['message' => 'Session cancelled.']);
    }

    /**
     * POST /api/v1/squad/{session}/leave
     *
     * A non-host member removes themselves from the squad. Host can't
     * call this — they have to use `cancel` (DELETE), which ends the
     * session for everyone. Membership row + their cart lines are
     * removed; the squad continues for the remaining members.
     */
    public function leave(SquadSession $session): JsonResponse
    {
        $customer = auth('api')->user();
        $membership = $session->members()->where('customer_id', $customer->id)->first();
        if (!$membership) {
            return apiError('SQUAD_ERROR', 'You are not a member of this squad.', 422);
        }
        if ($membership->is_host) {
            return apiError(
                'SQUAD_ERROR',
                'Hosts must cancel the squad instead of leaving.',
                422,
            );
        }

        try {
            $this->service->leaveSession($membership);
        } catch (\DomainException $e) {
            return $this->squadError($e);
        }

        return apiSuccess(['message' => 'You left the squad.']);
    }

    /** POST /api/v1/squad/{session}/lock */
    public function lock(SquadSession $session): JsonResponse
    {
        $customer = auth('api')->user();
        try {
            $this->service->lockSession($customer, $session);
        } catch (\DomainException $e) {
            return $this->squadError($e);
        }
        return apiSuccess(['message' => 'Session locked.']);
    }

    /**
     * POST /api/v1/squad/{session}/checkout — host triggers split-pay.
     *
     * Replaces the single-pay flow. Returns the updated session with
     * the new `payments[]` block + `payment_deadline_at`. Members get
     * an FCM push fan-out via NotifySquadPaymentRequestListener.
     */
    public function checkout(Request $request, SquadSession $session): JsonResponse
    {
        $data = $request->validate([
            'store_id'   => ['required', 'integer', 'exists:stores,id'],
            'promo_code' => ['nullable', 'string'],
        ]);
        $customer = auth('api')->user();
        $store    = Store::findOrFail($data['store_id']);

        // Host check first: non-members must not learn the cart contents
        // from the availability error below.
        if ($session->host_id !== $customer->id) {
            return apiError('SQUAD_ERROR', 'Only the host can perform this action.', 422);
        }

        // Same per-branch availability guard as the single-customer checkout:
        // a squad cart built before an item was switched off at this branch
        // must not start split-pay.
        $items = $session->cartItems()->with('product')->get();
        $unavailableResponse = $this->guardItemsAvailableAtStore(
            $items->map(fn (SquadCartItem $item) => $this->availabilityLine(
                $item->item_type,
                $item->product_id,
                $item->configuration,
                $item->name ?? $item->product?->getName(app()->getLocale())
            ))->values(),
            // Finalize sends the order to the session's store once it is set.
            (int) ($session->store_id ?? $store->id)
        );
        if ($unavailableResponse) {
            return $unavailableResponse;
        }

        try {
            $session = $this->service->initiateSplitCheckout(
                $customer,
                $session,
                $store,
                $data + ['checked_item_ids' => $items->pluck('id')->all()]
            );
        } catch (\DomainException $e) {
            return $this->squadError($e);
        }

        $session->load(['host', 'store', 'members', 'cartItems.product', 'payments']);
        return apiSuccess(['session' => $this->formatSession($session)]);
    }

    /**
     * POST /api/v1/squad/{session}/pay — caller opens MPGS for their share.
     * Returns the gateway credentials (session_id, session_js_url,
     * gateway_order_id) plus the idempotency_key the verify step needs.
     */
    public function startPayment(SquadSession $session): JsonResponse
    {
        $customer = auth('api')->user();
        try {
            $result = $this->service->startPayment($customer, $session);
        } catch (\DomainException $e) {
            return $this->squadError($e);
        }

        $payment = $result['payment'];
        return apiSuccess([
            'payment' => [
                'id'              => $payment->id,
                'idempotency_key' => $payment->idempotency_key,
                'share_piasters'  => $payment->share_piasters,
                'status'          => $payment->status,
            ],
            'gateway' => [
                'session_id'     => $result['session_id'],
                'session_js_url' => $result['session_js_url'],
                // The app loads the card form with this as the page origin.
                'webview_base_url' => $result['webview_base_url'],
                'gateway_order'  => $result['gateway_order'],
                'transaction_id' => $result['transaction_id'],
                'amount_egp'     => $result['amount_egp'],
                'currency'       => $result['currency'],
            ],
            'deadline_at' => $result['deadline_at'],
        ]);
    }

    /**
     * POST /api/v1/squad/{session}/pay/verify — the caller's card details
     * are stored at the gateway. The server runs 3DS and the charge, like
     * OrderController::checkout. Answers either with the bank challenge to
     * show (requires_3ds) or with the payment result; status `paying` then
     * means the gateway's answer is not known yet and is being checked.
     */
    public function verifyPayment(Request $request, SquadSession $session): JsonResponse
    {
        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'browser_details' => ['nullable', 'array'],
        ]);
        $data['browser_details'] = ($data['browser_details'] ?? []) + ['ipAddress' => $request->ip()];
        $customer = auth('api')->user();
        try {
            $result = $this->service->verifyPayment($customer, $session, $data);
        } catch (\DomainException $e) {
            return $this->squadError($e);
        }

        $payment = $result['payment'];
        if ($result['redirect_html'] !== null) {
            return apiSuccess([
                'requires_3ds'        => true,
                'redirect_html'       => $result['redirect_html'],
                'callback_url_prefix' => $this->frontendUrl(),
                'payment'             => ['id' => $payment->id, 'status' => $payment->status],
            ]);
        }

        $session->refresh()->load(['host', 'store', 'members', 'cartItems.product', 'payments']);
        return apiSuccess([
            'requires_3ds' => false,
            'payment' => [
                'id'             => $payment->id,
                'status'         => $payment->status,
                'failed_reason'  => $payment->failed_reason,
                'paid_at'        => optional($payment->paid_at)->toIso8601String(),
            ],
            'session' => $this->formatSession($session),
        ]);
    }

    /**
     * GET|POST /api/v1/payment/mastercard/squad-3ds-return/{ref} — public.
     * The card issuer sends the member's browser here after the challenge.
     * {ref} is the attempt's random gateway order id. Charges the share
     * (once, however often this is called) and forwards the browser.
     */
    public function handle3dsReturn(Request $request, string $ref): Response
    {
        $recommendation = $request->input('response_gatewayRecommendation')
            ?? $request->input('response.gatewayRecommendation');

        $result = $this->service->completeChallenge($ref, is_string($recommendation) ? $recommendation : '');

        $url = $this->frontendUrl() . '/squad'
            . ($result['session_id'] !== null ? '/' . $result['session_id'] : '')
            . '?' . ($result['error'] === null ? 'payment=success' : 'payment_error=' . urlencode($result['error']));
        $script = json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);

        return response(
            '<html><head></head><body><script>window.top.location.href=' . $script . '</script></body></html>',
            200,
            ['Content-Type' => 'text/html']
        );
    }

    /**
     * POST /api/v1/squad/{session}/push-now — host force-finalize with
     * whoever's already paid. Pending rows become timed_out.
     */
    public function pushNow(SquadSession $session): JsonResponse
    {
        $customer = auth('api')->user();
        try {
            $order = $this->service->pushNow($customer, $session);
        } catch (\DomainException $e) {
            return $this->squadError($e);
        }
        return apiSuccess(['order_id' => $order->id, 'total' => $order->total]);
    }

    /**
     * POST /api/v1/squad/{session}/skip-member — host marks one stuck
     * member as skipped. Their items drop from finalize.
     */
    public function skipMember(Request $request, SquadSession $session): JsonResponse
    {
        $data = $request->validate([
            'member_id' => ['required', 'integer', 'exists:squad_members,id'],
        ]);
        $customer = auth('api')->user();
        $member = SquadMember::where('id', $data['member_id'])
            ->where('squad_session_id', $session->id)
            ->firstOrFail();

        try {
            $payment = $this->service->skipMember($customer, $session, $member);
        } catch (\DomainException $e) {
            return $this->squadError($e);
        }

        return apiSuccess([
            'payment_id' => $payment->id,
            'status'     => $payment->status,
        ]);
    }

    private function squadError(\DomainException $e): JsonResponse
    {
        return $e instanceof SquadException
            ? apiError($e->errorCode, $e->getMessage(), $e->httpStatus)
            : apiError('SQUAD_ERROR', $e->getMessage(), 422);
    }

    private function frontendUrl(): string
    {
        return rtrim((string) config('mastercard.frontend_url', 'http://localhost:3000'), '/');
    }

    private function authorizeAccess(SquadSession $session): void
    {
        $customer = auth('api')->user();
        if (! $session->members()->where('customer_id', $customer->id)->exists()) {
            abort(403, 'You are not a member of this squad.');
        }
    }

    private function formatSession(SquadSession $session): array
    {
        $extras    = $session->relationLoaded('cartItems')
            ? $this->pricing->extras($session->cartItems)
            : [];
        $subtotal  = $session->relationLoaded('cartItems')
            ? $session->cartItems->sum(fn ($i) => $i->lineTotal())
            : 0;

        $payments = $session->relationLoaded('payments')
            ? $session->payments->sortBy('id') // the DB may order them by status
            : collect();

        // Summary counts the UI uses to render the status board headline
        // ("3 paid · 1 pending · 0 dropped") without iterating client-side.
        $summary = [
            'paid'      => $payments->where('status', SquadPayment::STATUS_PAID)->count(),
            'pending'   => $payments->whereIn('status', [SquadPayment::STATUS_PENDING, SquadPayment::STATUS_PAYING])->count(),
            'failed'    => $payments->where('status', SquadPayment::STATUS_FAILED)->count(),
            'skipped'   => $payments->where('status', SquadPayment::STATUS_SKIPPED)->count(),
            'timed_out' => $payments->where('status', SquadPayment::STATUS_TIMED_OUT)->count(),
            'refunded'  => $payments->where('status', SquadPayment::STATUS_REFUNDED)->count(),
        ];

        return [
            'id'          => $session->id,
            'invite_code' => $session->invite_code,
            'status'      => $session->status,
            'order_id'    => $session->order_id,
            'expires_at'  => $session->expires_at->toIso8601String(),
            'payment_deadline_at' => optional($session->payment_deadline_at)->toIso8601String(),
            'payment_method'      => $session->payment_method,
            'store'       => $session->relationLoaded('store') && $session->store !== null
                ? ['id' => $session->store->id, 'name_en' => $session->store->getNameLocalized('en')]
                : null,
            'host'        => $session->relationLoaded('host') ? $session->hostSummary() : null,
            'members'     => $session->relationLoaded('members')
                ? $session->members->map(fn ($m) => [
                    'id'          => $m->id,
                    'customer_id' => $m->customer_id,
                    'nickname'    => $m->nickname,
                    'is_host'     => $m->is_host,
                    'item_count'  => $session->relationLoaded('cartItems')
                        ? $session->cartItems->where('squad_member_id', $m->id)->count()
                        : 0,
                ])
                : [],
            'cart'        => $session->relationLoaded('cartItems') ? [
                'items'      => $session->cartItems->map(fn ($i) => [
                    'id'         => $i->id,
                    'product_id' => $i->product_id,
                    'name_en'    => $i->product?->getName('en') ?? '',
                    'name_ar'    => $i->product?->getName('ar') ?? '',
                    'quantity'   => $i->quantity,
                    'unit_price' => $i->unit_price,
                    'line_total' => $i->lineTotal(),
                    'note'       => $i->note,
                    'name'       => $i->name,
                    'item_type'  => $i->item_type,
                    'modifiers'  => $i->modifiers,
                    'configuration' => $i->configuration,
                    'extras'     => $extras[$i->id] ?? [],
                    'member_id'  => $i->squad_member_id,
                ]),
                'subtotal'   => $subtotal,
                'item_count' => $session->cartItems->sum('quantity'),
            ] : null,
            'payments'    => $session->relationLoaded('payments')
                ? $payments->map(fn (SquadPayment $p) => [
                    'id'              => $p->id,
                    'member_id'       => $p->squad_member_id,
                    'share_piasters'  => $p->share_piasters,
                    'status'          => $p->status,
                    'paid_at'         => optional($p->paid_at)->toIso8601String(),
                    'failed_reason'   => $p->failed_reason,
                    'idempotency_key' => $p->idempotency_key,
                    // The last charge has no clear answer yet: wait, don't
                    // retry. Also true for a share that timed out meanwhile.
                    'being_checked'   => $p->isInFlight(),
                    'refund_pending'  => $p->awaitsRefund(),
                    'refund_failed'   => $p->refundFailed(),
                ])->values()
                : [],
            'payment_summary' => $summary,
        ];
    }
}
