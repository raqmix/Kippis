<?php

namespace App\Http\Controllers\Api\V1;

use App\Core\Enums\OrderStatus;
use App\Core\Models\Customer;
use App\Core\Models\FoodicsModifierOption;
use App\Core\Models\Order;
use App\Core\Models\PaymentMethod;
use App\Core\Models\Store;
use App\Core\Repositories\CartRepository;
use App\Core\Repositories\OrderRepository;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\OrderResource;
use App\Http\Resources\Api\V1\Support\FoodicsOptionList;
use App\Services\CartPaymentClaim;
use App\Services\CartService;
use App\Services\MastercardPaymentService;
use App\Services\Orders\OrderReceiptPdf;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * @group Orders APIs
 */
class OrderController extends Controller
{
    public function __construct(
        private OrderRepository $orderRepository,
        private CartRepository $cartRepository,
        private CartService $cartService,
        private MastercardPaymentService $mastercardPayment
    ) {
    }

    /**
     * Checkout cart and create order
     *
     * @authenticated
     *
     * @bodyParam payment_method_id integer required Payment method ID from payment_methods table. Example: 1
     * @bodyParam store_id integer optional Store ID for the order. If not provided, uses the cart's store_id. Example: 1
     *
     * @response 201 {
     *   "success": true,
     *   "message": "order_created",
     *   "data": {
     *     "order_id": 123,
     *     "pickup_code": "ABC123",
     *     "total": 75.50
     *   }
     * }
     *
     * @response 400 {
     *   "success": false,
     *   "error": "CART_EMPTY",
     *   "message": "cart_empty"
     * }
     *
     * @response 401 {
     *   "success": false,
     *   "error": "UNAUTHORIZED",
     *   "message": "unauthorized"
     * }
     */
    public function checkout(Request $request): JsonResponse
    {
        $request->validate([
            'payment_method_id'  => 'required|integer|exists:payment_methods,id',
            'store_id'           => 'nullable|exists:stores,id',
            'mastercard_session_id' => 'nullable|string|max:100',
            'browser_details'    => 'nullable|array',
        ]);

        $customer = auth('api')->user();
        if (!$customer) {
            return apiError('UNAUTHORIZED', 'unauthorized', 401);
        }

        // Idempotency: if the client sends the same Idempotency-Key
        // twice (rapid double-tap, retry-on-timeout, etc.) return the
        // first response instead of re-charging. Cached for 30 min —
        // long enough for the 3DS window. Bound by customer so a key
        // collision across users can't leak a result.
        $idempotencyKey = $request->header('Idempotency-Key');
        $cacheKey       = $idempotencyKey
            ? 'checkout_idemp:' . $customer->id . ':' . substr(hash('sha256', $idempotencyKey), 0, 32)
            : null;
        if ($cacheKey) {
            $cached = Cache::get($cacheKey);
            if ($cached) {
                return response()->json($cached['body'], $cached['status']);
            }
        }

        $paymentMethod = PaymentMethod::findOrFail($request->input('payment_method_id'));
        if (! $paymentMethod->is_active) {
            return apiError('PAYMENT_METHOD_UNAVAILABLE', 'This payment method is not currently available. Please pick another.', 422);
        }
        if (in_array($paymentMethod->code, ['card', 'apple_pay'], true)) {
            $request->validate(['mastercard_session_id' => 'required|string|max:100']);
        }

        $cartId = $this->cartRepository->findActiveCartForWrite($customer->id)?->id;
        if (! $cartId) {
            return apiError('CART_EMPTY', 'cart_empty', 400);
        }

        $claim = CartPaymentClaim::take($cartId, $cacheKey);
        if (! $claim) {
            // The same attempt asking again gets 503, which the app reads as
            // "no answer yet": it keeps the key and later gets the order.
            return apiError(
                'PAYMENT_IN_PROGRESS',
                'payment_in_progress',
                CartPaymentClaim::isHeldBy($cartId, $cacheKey) ? 503 : 409
            );
        }

        try {
            // The first request with this key may have finished just now.
            if ($cacheKey && $cached = Cache::get($cacheKey)) {
                return response()->json($cached['body'], $cached['status']);
            }

            return $this->checkoutClaimedCart($request, $customer, $paymentMethod, $claim, $cartId, $idempotencyKey, $cacheKey);
        } finally {
            $claim->close();
        }
    }

    private function checkoutClaimedCart(
        Request $request,
        Customer $customer,
        PaymentMethod $paymentMethod,
        CartPaymentClaim $claim,
        int $cartId,
        ?string $idempotencyKey,
        ?string $cacheKey
    ): JsonResponse {
        // Lock the cart row while its total is recomputed, so a concurrent
        // /cart/sync or /cart/items can't slip past the empty-check. The
        // gateway is called outside any DB lock (a 5–30s roundtrip would
        // block every other request from this customer); the payment claim
        // is what protects against double-charges.
        $lockResult = DB::transaction(function () use ($customer, $cartId) {
            $cart = $this->cartRepository->findActiveCart($customer->id);
            // Another id: this cart was paid for just before we claimed it.
            if (!$cart || $cart->id !== $cartId || $cart->items->isEmpty()) {
                return ['error' => 'CART_EMPTY'];
            }
            \App\Core\Models\Cart::query()
                ->whereKey($cart->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->cartRepository->recalculate($cart);
            return ['cart_id' => $cart->fresh()->id];
        });

        if (isset($lockResult['error'])) {
            return apiError('CART_EMPTY', 'cart_empty', 400);
        }

        $cart = $this->cartRepository->findActiveCart($customer->id);
        if (!$cart || $cart->id !== $cartId || $cart->items->isEmpty()) {
            return apiError('CART_EMPTY', 'cart_empty', 400);
        }

        // Block checkout when the selected branch is closed. The app's
        // cart screen already disables the button, but this is the source
        // of truth in case the branch hours changed between the time the
        // user opened the cart and the time they tapped Pay.
        // The order goes to the requested branch, which may differ from the
        // one the cart was started at, so that is the branch to check.
        $checkoutStoreId = (int) ($request->input('store_id') ?? $cart->store_id);
        $store = Store::find($checkoutStoreId);
        if ($store && ! $store->isOpenNow()) {
            return apiError(
                'BRANCH_CLOSED',
                'This branch is closed right now. Try again when it opens.',
                422
            );
        }

        // Block items the branch has switched off (Foodics per-branch
        // inactive / out of stock, mirrored into product_store.is_available
        // by the catalog sync) or that aren't on its menu at all. The app
        // hides them, but a cart built before the switch-off, or against a
        // different branch, must not reach the counter.
        $unavailableResponse = $this->guardItemsAvailableAtStore(
            $cart->items
                ->map(fn ($item) => $this->availabilityLine(
                    $item->item_type,
                    $item->product_id,
                    $item->configuration,
                    $item->name ?? $item->product?->getName(app()->getLocale())
                ))
                ->values(),
            $checkoutStoreId
        );
        if ($unavailableResponse) {
            return $unavailableResponse;
        }

        if ($paymentMethod->code === 'card') {
            $gatewayOrderId = 'ord_' . $customer->id . '_' . time() . '_' . bin2hex(random_bytes(3));
            $amount         = number_format((float) $cart->total, 2, '.', '');
            $currency       = config('mastercard.currency', 'EGP');
            $sessionId      = $request->input('mastercard_session_id');
            $callbackUrl    = config('app.url') . '/api/v1/payment/mastercard/3ds-return/' . $gatewayOrderId;
            $browserDetails = $request->input('browser_details', []);
            $browserDetails['ipAddress'] = $request->ip();

            // Step 1: INITIATE_AUTHENTICATION — creates the transaction, checks if 3DS needed
            $initResult = $this->mastercardPayment->initiateAuthentication(
                $gatewayOrderId, 'auth_1', $currency, $sessionId
            );
            if (!($initResult['success'] ?? false)) {
                return apiError(
                    $initResult['error'] ?? 'INITIATE_AUTH_FAILED',
                    $initResult['message'] ?? 'payment_gateway_error',
                    $initResult['status'] ?? 502
                );
            }

            // Only reference an authentication on PAY when one actually
            // completed (frictionless here, or the 3DS challenge via
            // handle3dsReturn). Cards whose issuer doesn't support 3DS
            // pay without it.
            $authTransactionId = null;
            if ($initResult['authentication_required'] ?? false) {
                // Step 2: AUTHENTICATE_PAYER — triggers the 3DS challenge (same transactionId)
                $authResult = $this->mastercardPayment->authenticatePayer(
                    $gatewayOrderId, 'auth_1', $amount, $currency, $sessionId, $callbackUrl, $browserDetails
                );
                if (!($authResult['success'] ?? false)) {
                    return apiError(
                        $authResult['error'] ?? 'AUTH_FAILED',
                        $authResult['message'] ?? 'payment_gateway_error',
                        $authResult['status'] ?? 502
                    );
                }

                if ($authResult['requires_redirect'] ?? false) {
                    // Store pending payment data so we can complete it after 3DS redirect
                    Cache::put('mpgs_pending_' . $gatewayOrderId, [
                        'customer_id'       => $customer->id,
                        'cart_id'           => $cart->id,
                        'payment_method_id' => $paymentMethod->id,
                        'store_id'          => $request->input('store_id') ?? $cart->store_id,
                        'session_id'        => $sessionId,
                        'gateway_order_id'  => $gatewayOrderId,
                        'amount'            => $amount,
                        'currency'          => $currency,
                        // Snapshot the idempotency key so a retried checkout
                        // tap during the 3DS window can be deduped after the
                        // browser returns from the challenge.
                        'idempotency_key'   => $idempotencyKey,
                    ], now()->addMinutes(30));

                    $body = [
                        'success' => true,
                        'data' => [
                            'requires_3ds'  => true,
                            'redirect_html' => $authResult['redirect_html'],
                            // Frontend/URL prefix the mobile WebView
                            // watches for to detect the terminal
                            // redirect from handle3dsReturn — must
                            // match `mastercard.frontend_url`.
                            'callback_url_prefix' => rtrim(config('mastercard.frontend_url', ''), '/'),
                        ],
                    ];
                    if ($cacheKey) {
                        Cache::put($cacheKey, ['body' => $body, 'status' => 200], now()->addMinutes(30));
                    }
                    return response()->json($body, 200);
                }

                $authTransactionId = 'auth_1';
            }

            // No 3DS (or frictionless) — charge immediately. Pass the
            // preceding AUTHENTICATE_PAYER transaction id so MPGS
            // treats the PAY as 3DS-authenticated (frictionless still
            // counts) and doesn't scheme-block for missing 3DS.
            $result = $this->charge(
                $claim, $gatewayOrderId, 'pay_1', $amount, $currency, $sessionId, $authTransactionId
            );
            if (!($result['success'] ?? false)) {
                return apiError(
                    $result['error'] ?? 'PAY_FAILED',
                    $result['message'] ?? 'payment_gateway_error',
                    $result['status'] ?? 502
                );
            }
        }

        if ($paymentMethod->code === 'apple_pay') {
            // Apple Pay uses the same MPGS session flow as card, but the
            // token was already PUT onto the session by the native SDK
            // (sourceOfFunds.provided.card.devicePayment.paymentToken +
            // order.walletProvider = APPLE_PAY). Device authentication
            // satisfies 3DS liability shift, so we skip INITIATE_AUTH /
            // AUTHENTICATE_PAYER and go straight to PAY.
            $gatewayOrderId = 'apay_' . $customer->id . '_' . time() . '_' . bin2hex(random_bytes(3));
            $amount         = number_format((float) $cart->total, 2, '.', '');
            $currency       = config('mastercard.currency', 'EGP');
            $sessionId      = $request->input('mastercard_session_id');

            $result = $this->charge(
                $claim, $gatewayOrderId, 'pay_1', $amount, $currency, $sessionId
            );
            if (!($result['success'] ?? false)) {
                return apiError(
                    $result['error'] ?? 'PAY_FAILED',
                    $result['message'] ?? 'apple_pay_payment_failed',
                    $result['status'] ?? 502
                );
            }
        }

        $storeId = $request->input('store_id') ?? $cart->store_id;
        // Pass gateway_order_id when this was a card payment so refunds
        // can actually reach MPGS. $gatewayOrderId is set above for the
        // 'card' branch and remains undefined for cash/online — `?? null`
        // keeps the cash path unchanged.
        $order = $this->orderRepository->createFromCart(
            $cart,
            $request->input('payment_method_id'),
            $storeId,
            $gatewayOrderId ?? null
        );
        $claim->settled();

        $body = [
            'success' => true,
            'message' => 'order_created',
            'data' => [
                'order_id' => $order->id,
                'pickup_code' => $order->pickup_code,
                'total' => (float) $order->total,
            ],
        ];
        if ($cacheKey) {
            Cache::put($cacheKey, ['body' => $body, 'status' => 201], now()->addMinutes(30));
        }
        return response()->json($body, 201);
    }

    /**
     * PAY, and tell the claim what became of it. Without a clear yes or no
     * from the gateway the money may have moved, so the claim stays.
     */
    private function charge(
        CartPaymentClaim $claim,
        string $gatewayOrderId,
        string $transactionId,
        string $amount,
        string $currency,
        string $sessionId,
        ?string $authTransactionId = null
    ): array {
        $claim->chargeStarted($gatewayOrderId);

        try {
            $result = $this->mastercardPayment->pay(
                $gatewayOrderId, $transactionId, $amount, $currency, $sessionId, $authTransactionId
            );
        } catch (\Throwable $e) {
            Log::error('Mastercard Pay: no answer', ['gateway_order_id' => $gatewayOrderId, 'error' => $e->getMessage()]);
            $result = ['success' => false, 'outcome' => 'unknown'];
        }

        if ($result['success'] ?? false) {
            $claim->charged();

            return $result;
        }

        // Without credentials no request was sent.
        if (($result['outcome'] ?? 'unknown') === 'declined' || ($result['error'] ?? '') === 'PAYMENT_CONFIG_MISSING') {
            $claim->settled();

            return $result;
        }

        return [
            'success' => false, 'outcome' => 'unknown',
            'error' => 'PAYMENT_UNCONFIRMED', 'message' => 'payment_unconfirmed', 'status' => 502,
        ];
    }

    /**
     * Handle the browser redirect back from the 3DS card-issuer challenge.
     *
     * This endpoint is NOT authenticated — the browser is redirected here by
     * the card issuer after the 3DS challenge. We look up the pending payment
     * data saved in cache, charge the session, create the order, then redirect
     * the user to the frontend confirmation page.
     *
     * NOTE: This route must be outside the auth:api middleware group.
     */
    public function handle3dsReturn(Request $request, string $ref): \Symfony\Component\HttpFoundation\Response
    {
        // The browser can post the same return twice (double submit, reload).
        // One at a time: the second waits, then lands on the first one's
        // order. The lock outlives the gateway's 30s timeout.
        try {
            return Cache::lock('mpgs_3ds_return_' . $ref, 120)
                ->block(45, fn () => $this->complete3dsReturn($request, $ref));
        } catch (LockTimeoutException) {
            Log::error('3DS_RETURN_LOCK_TIMEOUT', ['gateway_order_id' => $ref]);
            $frontendUrl = rtrim(config('mastercard.frontend_url', 'http://localhost:3000'), '/');
            $url = htmlspecialchars($frontendUrl . '/checkout?payment_error=order_failed', ENT_QUOTES, 'UTF-8');
            return response('<html><head></head><body><script>window.top.location.href="' . $url . '"</script></body></html>', 200, ['Content-Type' => 'text/html']);
        }
    }

    private function complete3dsReturn(Request $request, string $ref): \Symfony\Component\HttpFoundation\Response
    {
        $frontendUrl = rtrim(config('mastercard.frontend_url', 'http://localhost:3000'), '/');

        // Already completed by an earlier return: same order, no new charge.
        if ($doneOrderId = Cache::get('mpgs_done_' . $ref)) {
            $url = htmlspecialchars($frontendUrl . '/orders/' . $doneOrderId . '?success=true', ENT_QUOTES, 'UTF-8');
            return response('<html><head></head><body><script>window.top.location.href="' . $url . '"</script></body></html>', 200, ['Content-Type' => 'text/html']);
        }

        $pending = Cache::get('mpgs_pending_' . $ref);

        if (!$pending) {
            $url = htmlspecialchars($frontendUrl . '/checkout?payment_error=session_expired', ENT_QUOTES, 'UTF-8');
            return response('<html><head></head><body><script>window.top.location.href="' . $url . '"</script></body></html>', 200, ['Content-Type' => 'text/html']);
        }

        // The ACS posts the authentication outcome back here (MPGS form
        // fields; PHP turns the dots into underscores). If the issuer did
        // not authenticate the payer, don't attempt the charge.
        $recommendation = (string) ($request->input('response_gatewayRecommendation')
            ?? $request->input('response.gatewayRecommendation')
            ?? '');
        if ($recommendation !== '' && $recommendation !== 'PROCEED') {
            Cache::forget('mpgs_pending_' . $ref);
            Log::warning('Mastercard 3DS return: not authenticated', ['recommendation' => $recommendation]);
            $url = htmlspecialchars($frontendUrl . '/checkout?payment_error=authentication_failed', ENT_QUOTES, 'UTF-8');
            return response('<html><head></head><body><script>window.top.location.href="' . $url . '"</script></body></html>', 200, ['Content-Type' => 'text/html']);
        }

        $cart = $this->cartRepository->findActiveCart($pending['customer_id']);
        $claim = $cart ? CartPaymentClaim::take($cart->id) : null;
        if ($cart && ! $claim) {
            // Another payment for this cart is running. Not `order_failed`:
            // the apps read that as "already paid".
            Log::warning('3DS_RETURN_PAYMENT_IN_PROGRESS_NOT_CHARGED', ['gateway_order_id' => $ref, 'cart_id' => $cart->id]);
            $url = htmlspecialchars($frontendUrl . '/checkout?payment_error=payment_in_progress', ENT_QUOTES, 'UTF-8');
            return response('<html><head></head><body><script>window.top.location.href="' . $url . '"</script></body></html>', 200, ['Content-Type' => 'text/html']);
        }

        try {
            return $this->chargeAfter3ds($ref, $pending, $frontendUrl, $claim, $cart?->id);
        } finally {
            $claim?->close();
        }
    }

    private function chargeAfter3ds(string $ref, array $pending, string $frontendUrl, ?CartPaymentClaim $claim, ?int $cartId): \Symfony\Component\HttpFoundation\Response
    {
        // Nothing is charged yet, so check the cart still costs what the
        // customer agreed to. The price can move during the challenge: cart
        // edited, promo ended, or the first-order offer used by another
        // order. Not `amount_mismatch`: the apps read that as "already paid".
        // It must also be the claimed cart, and the one the challenge was
        // started for (entries saved before this check have no cart_id).
        $cart = $claim ? $this->cartRepository->findActiveCart($pending['customer_id']) : null;
        if ($cart && ($cart->id !== $cartId || $cart->id !== ($pending['cart_id'] ?? $cart->id))) {
            $cart = null;
        }
        if ($cart && $cart->items->isNotEmpty()) {
            $this->cartRepository->recalculate($cart);
            $cart->refresh();
        }
        if (!$cart || $cart->items->isEmpty()
            || number_format((float) $cart->total, 2, '.', '') !== $pending['amount']) {
            Cache::forget('mpgs_pending_' . $ref);
            Log::warning('3DS_RETURN_PRICE_CHANGED_NOT_CHARGED', [
                'gateway_order_id' => $pending['gateway_order_id'] ?? null,
                'customer_id'      => $pending['customer_id'] ?? null,
                'agreed_amount'    => $pending['amount'] ?? null,
                'cart_amount_now'  => $cart?->total,
            ]);
            $url = htmlspecialchars($frontendUrl . '/checkout?payment_error=price_changed', ENT_QUOTES, 'UTF-8');
            return response('<html><head></head><body><script>window.top.location.href="' . $url . '"</script></body></html>', 200, ['Content-Type' => 'text/html']);
        }

        $result = $this->charge(
            $claim,
            $pending['gateway_order_id'],
            'pay_1',
            $pending['amount'],
            $pending['currency'],
            $pending['session_id'],
            'auth_1'
        );

        if (!($result['success'] ?? false)) {
            Cache::forget('mpgs_pending_' . $ref);
            $code = ($result['outcome'] ?? '') === 'unknown' ? 'payment_unconfirmed' : 'payment_failed';
            $url = htmlspecialchars($frontendUrl . '/checkout?payment_error=' . $code, ENT_QUOTES, 'UTF-8');
            return response('<html><head></head><body><script>window.top.location.href="' . $url . '"</script></body></html>', 200, ['Content-Type' => 'text/html']);
        }

        // PAY succeeded — create the order from the saved cart
        $cart = $this->cartRepository->findActiveCart($pending['customer_id']);

        if (!$cart || $cart->items->isEmpty()) {
            Cache::forget('mpgs_pending_' . $ref);
            // Payment charged but cart vanished between auth and return.
            // We can't safely create an order without items, and we
            // can't roll back the charge inline from this redirect
            // handler — surface a loud error log keyed on the gateway
            // order id so the operator can issue a manual refund (#7).
            Log::critical('3DS_RETURN_CART_GONE_AFTER_PAY', [
                'gateway_order_id' => $pending['gateway_order_id'] ?? null,
                'customer_id'      => $pending['customer_id'] ?? null,
                'amount'           => $pending['amount'] ?? null,
                'action_required'  => 'Manual MPGS refund needed — charge captured, no order persisted.',
            ]);
            $url = htmlspecialchars($frontendUrl . '/checkout?payment_error=order_failed', ENT_QUOTES, 'UTF-8');
            return response('<html><head></head><body><script>window.top.location.href="' . $url . '"</script></body></html>', 200, ['Content-Type' => 'text/html']);
        }

        // The amount the gateway captured is frozen from initiate-time
        // (`$pending['amount']`); if the cart total drifted between auth
        // and return (item add/remove mid-3DS, promo apply/remove) the
        // order would be persisted at a different price than what we
        // collected. Refuse to commit and let the operator manually
        // reconcile (#16).
        $this->cartRepository->recalculate($cart);
        $cart->refresh();
        $currentAmount = number_format((float) $cart->total, 2, '.', '');
        if ($currentAmount !== $pending['amount']) {
            Cache::forget('mpgs_pending_' . $ref);
            Log::critical('3DS_RETURN_AMOUNT_MISMATCH', [
                'gateway_order_id' => $pending['gateway_order_id'] ?? null,
                'customer_id'      => $pending['customer_id'] ?? null,
                'captured_amount'  => $pending['amount'] ?? null,
                'cart_amount_now'  => $currentAmount,
                'action_required'  => 'Manual MPGS refund needed — captured amount differs from current cart.',
            ]);
            $url = htmlspecialchars($frontendUrl . '/checkout?payment_error=amount_mismatch', ENT_QUOTES, 'UTF-8');
            return response('<html><head></head><body><script>window.top.location.href="' . $url . '"</script></body></html>', 200, ['Content-Type' => 'text/html']);
        }

        $order = $this->orderRepository->createFromCart(
            $cart,
            $pending['payment_method_id'],
            $pending['store_id'],
            $pending['gateway_order_id']
        );
        $claim->settled();
        Cache::put('mpgs_done_' . $ref, $order->id, now()->addMinutes(30));
        Cache::forget('mpgs_pending_' . $ref);

        // Use window.top so the redirect breaks out of the 3DS iframe on the frontend.
        $successUrl = htmlspecialchars($frontendUrl . '/orders/' . $order->id . '?success=true', ENT_QUOTES, 'UTF-8');
        return response(
            '<html><head></head><body><script>window.top.location.href="' . $successUrl . '"</script></body></html>',
            200,
            ['Content-Type' => 'text/html']
        );
    }

    /**
     * Get list of customer orders
     *
     * @authenticated
     *
     * @queryParam status string optional Filter by status. Use "active" to get orders that are active now (not completed or cancelled). Use "past" to get all orders that are not active (completed or cancelled). You can also filter by specific status: received, mixing, ready, completed, cancelled. Default: "active". Example: "past"
     * @queryParam payment_method string optional Filter by payment method. Example: "cash"
     * @queryParam store_id integer optional Filter by store ID. Example: 1
     * @queryParam date_from date optional Filter orders from date (Y-m-d). Example: "2025-01-01"
     * @queryParam date_to date optional Filter orders to date (Y-m-d). Example: "2025-12-31"
     * @queryParam total_min number optional Minimum order total. Example: 10.50
     * @queryParam total_max number optional Maximum order total. Example: 100.00
     * @queryParam sort_by string optional Sort field. Default: "created_at". Example: "total"
     * @queryParam sort_order string optional Sort order (asc, desc). Default: "desc". Example: "asc"
     * @queryParam per_page integer optional Items per page (max 100). Default: 15. Example: 20
     *
     * @response 200 {
     *   "success": true,
     *   "data": [
     *     {
     *       "id": 123,
     *       "pickup_code": "ABC123",
     *       "status": "completed",
     *       "total": 75.50
     *     }
     *   ],
     *   "pagination": {
     *     "current_page": 1,
     *     "per_page": 15,
     *     "total": 50,
     *     "last_page": 4
     *   }
     * }
     */
    public function index(Request $request): JsonResponse
    {
        $customer = auth('api')->user();
        $filters = [
            'status' => $request->query('status', 'active'),
            'payment_method' => $request->query('payment_method'),
            'store_id' => $request->query('store_id'),
            'date_from' => $request->query('date_from'),
            'date_to' => $request->query('date_to'),
            'total_min' => $request->query('total_min'),
            'total_max' => $request->query('total_max'),
            'sort_by' => $request->query('sort_by', 'created_at'),
            'sort_order' => $request->query('sort_order', 'desc'),
        ];

        $perPage = min($request->query('per_page', 15), 100);
        $orders = $this->orderRepository->getPaginatedForCustomer($customer->id, $filters, $perPage);

        // One query for the option names of every order on the page.
        FoodicsOptionList::prime($request, collect($orders->items())
            ->flatMap(fn ($order) => array_column($order->items_snapshot ?? [], 'configuration')));

        return apiSuccess(
            OrderResource::collection($orders),
            null,
            200,
            [
                'current_page' => $orders->currentPage(),
                'per_page' => $orders->perPage(),
                'total' => $orders->total(),
                'last_page' => $orders->lastPage(),
            ]
        );
    }

    /**
     * Get single order by ID
     *
     * @authenticated
     *
     * @urlParam id required The order ID. Example: 123
     *
     * @response 200 {
     *   "success": true,
     *   "data": {
     *     "id": 123,
     *     "pickup_code": "ABC123",
     *     "status": "completed",
     *     "total": 75.50,
     *     "items": []
     *   }
     * }
     *
     * @response 404 {
     *   "success": false,
     *   "error": "ORDER_NOT_FOUND",
     *   "message": "order_not_found"
     * }
     */
    public function show($id): JsonResponse
    {
        $customer = auth('api')->user();
        $order = $this->orderRepository->findByIdForCustomer((int) $id, $customer->id);

        if (!$order) {
            return apiError('ORDER_NOT_FOUND', 'order_not_found', 404);
        }

        return apiSuccess(new OrderResource($order));
    }

    /**
     * Attach a customer "frame" story photo to the order, to be printed on its
     * label. Image only; replaces any previously attached frame image.
     *
     * @authenticated
     *
     * @urlParam id required The order ID. Example: 123
     * @bodyParam image file required The composed frame image (jpeg/png/webp, max 5MB).
     */
    public function attachFrameImage(Request $request, $id): JsonResponse
    {
        $request->validate([
            'image' => 'required|image|mimes:jpeg,png,webp|max:5120',
        ]);

        $customer = auth('api')->user();
        $order = $this->orderRepository->findByIdForCustomer((int) $id, $customer->id);

        if (!$order) {
            return apiError('ORDER_NOT_FOUND', 'order_not_found', 404);
        }

        $fileHelper = new \App\Helpers\FileHelper();

        // Replace any previously attached image so files aren't orphaned.
        if ($order->frame_image_path) {
            $fileHelper->delete($order->frame_image_path, 'public');
        }

        $path = $fileHelper->uploadImage($request->file('image'), 'orders/frames', 'public', 5120);
        $order->update(['frame_image_path' => $path]);

        return apiSuccess([
            'order_id'        => $order->id,
            'frame_image_url' => $fileHelper->getUrl($path, 'public'),
        ], 'frame_image_attached');
    }

    /**
     * Lightweight status poll — WebSocket fallback for active orders.
     *
     * @authenticated
     * @urlParam id required The order ID. Example: 123
     */
    public function statusPoll($id): JsonResponse
    {
        $customer = auth('api')->user();
        $order = $this->orderRepository->findByIdForCustomer((int) $id, $customer->id);

        if (!$order) {
            return apiError('ORDER_NOT_FOUND', 'order_not_found', 404);
        }

        return apiSuccess([
            'id'         => $order->id,
            'status'     => $order->status,
            'updated_at' => $order->updated_at?->toIso8601String(),
        ]);
    }

    /**
     * Get order tracking information
     *
     * @authenticated
     *
     * @urlParam id required The order ID. Example: 123
     *
     * @response 200 {
     *   "success": true,
     *   "data": {
     *     "status": "completed",
     *     "status_label": "Completed",
     *     "pickup_code": "ABC123",
     *     "status_history": [
     *       {
     *         "status": "received",
     *         "status_label": "Received",
     *         "at": "2025-12-21T10:00:00Z",
     *         "completed": true
     *       },
     *       {
     *         "status": "mixing",
     *         "status_label": "Mixing",
     *         "at": "2025-12-21T10:15:00Z",
     *         "completed": true
     *       },
     *       {
     *         "status": "ready",
     *         "status_label": "Ready",
     *         "at": "2025-12-21T10:30:00Z",
     *         "completed": true
     *       },
     *       {
     *         "status": "completed",
     *         "status_label": "Completed",
     *         "at": "2025-12-21T10:45:00Z",
     *         "completed": true
     *       },
     *       {
     *         "status": "cancelled",
     *         "status_label": "Cancelled",
     *         "at": null,
     *         "completed": false
     *       }
     *     ]
     *   }
     * }
     *
     * @response 404 {
     *   "success": false,
     *   "error": "ORDER_NOT_FOUND",
     *   "message": "order_not_found"
     * }
     */
    public function tracking($id): JsonResponse
    {
        $customer = auth('api')->user();
        $order = $this->orderRepository->findByIdForCustomer((int) $id, $customer->id);

        if (!$order) {
            return apiError('ORDER_NOT_FOUND', 'order_not_found', 404);
        }

        // Map current status
        $currentStatusEnum = OrderStatus::tryFrom($order->status);
        $currentStatusLabel = $currentStatusEnum ? $currentStatusEnum->label() : $order->status;

        // Build status history with all possible statuses
        $statusHistory = [];

        // Define normal progression order (cancelled can happen at any point)
        $normalProgression = [
            OrderStatus::RECEIVED->value,
            OrderStatus::MIXING->value,
            OrderStatus::READY->value,
            OrderStatus::COMPLETED->value,
        ];

        $isCancelled = $order->status === OrderStatus::CANCELLED->value;

        // Determine which statuses are completed
        $completedStatuses = [];
        if ($isCancelled) {
            // If cancelled, only received and cancelled are completed
            $completedStatuses = [OrderStatus::RECEIVED->value, OrderStatus::CANCELLED->value];
        } else {
            // For normal progression, all statuses up to current are completed
            $currentIndex = array_search($order->status, $normalProgression);
            if ($currentIndex !== false) {
                $completedStatuses = array_slice($normalProgression, 0, $currentIndex + 1);
            }
        }

        // Build history for normal progression statuses
        foreach ($normalProgression as $index => $statusValue) {
            $statusEnum = OrderStatus::tryFrom($statusValue);
            $statusLabel = $statusEnum ? $statusEnum->label() : $statusValue;
            $isCompleted = in_array($statusValue, $completedStatuses);

            // Calculate timestamp: received at created_at, others estimated
            $statusTime = null;
            if ($isCompleted) {
                if ($statusValue === OrderStatus::RECEIVED->value) {
                    $statusTime = $order->created_at;
                } else {
                    // Estimate based on time difference
                    $timeDiff = $order->updated_at->diffInSeconds($order->created_at);
                    $completedCount = count($completedStatuses);
                    if ($completedCount > 1) {
                        $estimatedSeconds = ($timeDiff / ($completedCount - 1)) * $index;
                        $statusTime = $order->created_at->copy()->addSeconds($estimatedSeconds);
                    } else {
                        // Fallback: use updated_at if only one status completed
                        $statusTime = $order->updated_at;
                    }
                }
            }

            $statusHistory[] = [
                'status' => $statusValue,
                'status_label' => $statusLabel,
                'at' => $statusTime ? $statusTime->toIso8601String() : null,
                'completed' => $isCompleted,
            ];
        }

        // Add cancelled status (always last)
        $cancelledEnum = OrderStatus::CANCELLED;
        $cancelledCompleted = in_array(OrderStatus::CANCELLED->value, $completedStatuses);
        $cancelledTime = $cancelledCompleted ? $order->updated_at : null;

        $statusHistory[] = [
            'status' => OrderStatus::CANCELLED->value,
            'status_label' => $cancelledEnum->label(),
            'at' => $cancelledTime ? $cancelledTime->toIso8601String() : null,
            'completed' => $cancelledCompleted,
        ];

        return apiSuccess([
            'status' => $order->status,
            'status_label' => $currentStatusLabel,
            'pickup_code' => $order->pickup_code,
            'status_history' => $statusHistory,
        ]);
    }

    /**
     * Reorder an existing order.
     *
     * Create a new cart with the same items from a previous order, allowing the customer to reorder easily.
     *
     * @urlParam id int required The order ID to reorder. Example: 123
     *
     * @response 201 {
     *   "success": true,
     *   "message": "cart_recreated",
     *   "data": {
     *     "cart_id": 456,
     *     "store_id": 1,
     *     "items_count": 3,
     *     "subtotal": 75.00,
     *     "total": 75.00
     *   }
     * }
     *
     * @response 404 {
     *   "success": false,
     *   "error": {
     *     "code": "ORDER_NOT_FOUND",
     *     "message": "Order not found."
     *   }
     * }
     */
    public function reorder($id): JsonResponse
    {
        $customer = auth('api')->user();
        $order = $this->orderRepository->findByIdForCustomer((int) $id, $customer->id);

        if (!$order) {
            return apiError('ORDER_NOT_FOUND', 'order_not_found', 404);
        }

        // Check if order is cancelled
        if ($order->status === 'cancelled') {
            return apiError('ORDER_CANCELLED', 'cannot_reorder_cancelled_order', 400);
        }

        // Create new cart from order
        $cart = $this->cartRepository->create([
            'customer_id' => $customer->id,
            'store_id' => $order->store_id,
        ]);

        $itemsAdded = 0;
        foreach ($order->items_snapshot as $item) {
            $itemType = $item['item_type'] ?? 'product';

            if ($itemType === 'product') {
                // Handle product items
                $product = \App\Core\Models\Product::find($item['product_id']);
                if (!$product || !$product->is_active || !$product->isVisibleOnPlatform()) {
                    continue; // Skip inactive, deleted or (off-app) secret-menu products
                }

                // Extract addons from configuration if present, otherwise use modifiers
                $addons = [];
                if (isset($item['configuration']['addons']) && is_array($item['configuration']['addons'])) {
                    $addons = $item['configuration']['addons'];
                } elseif (isset($item['modifiers']) && is_array($item['modifiers'])) {
                    // Legacy format: convert modifiers to addons format
                    $addons = array_map(function ($modifier) {
                        if (is_array($modifier) && isset($modifier['modifier_id'])) {
                            return [
                                'modifier_id' => $modifier['modifier_id'],
                                'level' => $modifier['level'] ?? 1,
                            ];
                        } elseif (is_array($modifier) && isset($modifier['id'])) {
                            return [
                                'modifier_id' => $modifier['id'],
                                'level' => $modifier['level'] ?? 1,
                            ];
                        } elseif (is_numeric($modifier)) {
                            return [
                                'modifier_id' => $modifier,
                                'level' => 1,
                            ];
                        }
                        return null;
                    }, $item['modifiers']);
                    $addons = array_filter($addons); // Remove nulls
                }

                // Paid extras picked from Foodics. Options switched off since
                // the order, or blocked for this product, are dropped: they
                // are not charged for either.
                $foodicsOptionIds = array_map('intval', (array) ($item['configuration']['foodics_option_ids'] ?? []));
                if ($foodicsOptionIds) {
                    $activeIds = FoodicsModifierOption::whereIn('id', $foodicsOptionIds)->where('is_active', true)
                        ->whereNotIn('foodics_id', $product->foodicsModifiers->flatMap->excludedFoodicsIds())
                        ->pluck('id')->all();
                    $foodicsOptionIds = array_values(array_intersect($foodicsOptionIds, $activeIds));
                }

                $this->cartService->addProductToCart(
                    $cart,
                    $product,
                    $item['quantity'],
                    $addons,
                    $item['note'] ?? null,
                    $foodicsOptionIds
                );
                $itemsAdded++;
            } elseif (in_array($itemType, ['mix', 'creator_mix'])) {
                // Handle mix and creator_mix items
                $configuration = $item['configuration'] ?? [];

                // Verify base product exists if base_id is set
                if (isset($configuration['base_id'])) {
                    $baseProduct = \App\Core\Models\Product::find($configuration['base_id']);
                    if (!$baseProduct || !$baseProduct->is_active) {
                        continue; // Skip if base product is inactive or deleted
                    }
                }

                try {
                    $this->cartService->addMixToCart(
                        $cart,
                        $itemType,
                        $configuration,
                        $item['quantity'],
                        $item['ref_id'] ?? null,
                        $item['name'] ?? null,
                        $item['note'] ?? null
                    );
                    $itemsAdded++;
                } catch (\Exception $e) {
                    // Skip items that fail validation (e.g., invalid modifiers, extras, etc.)
                    continue;
                }
            }
        }

        if ($itemsAdded === 0) {
            // Delete empty cart
            $cart->delete();
            return apiError('NO_VALID_ITEMS', 'no_valid_items_to_reorder', 400);
        }

        $this->cartRepository->recalculate($cart);

        return apiSuccess([
            'cart_id' => $cart->id,
            'store_id' => $cart->store_id,
            'items_count' => $itemsAdded,
            'subtotal' => (float) $cart->subtotal,
            'total' => (float) $cart->total,
        ], 'cart_recreated', 201);
    }

    /**
     * Download order receipt as PDF
     *
     * @authenticated
     *
     * @urlParam id required The order ID. Example: 123
     *
     * @response 200
     * The response will be a PDF file download.
     *
     * @response 404 {
     *   "success": false,
     *   "error": "ORDER_NOT_FOUND",
     *   "message": "order_not_found"
     * }
     */


    public function downloadPdf($id): JsonResponse
    {
        $customer = auth('api')->user();
        $order = $this->orderRepository->findByIdForCustomer((int) $id, $customer->id);

        if (!$order) {
            return apiError('ORDER_NOT_FOUND', 'order_not_found', 404);
        }

        // The link builds the PDF when it is opened, so no receipt is stored.
        $url = URL::temporarySignedRoute(
            'download.receipt',
            now()->addMinutes(10),
            ['order' => $order->id]
        );

        return apiSuccess([
            'download_url' => $url
        ], 'pdf_generated');
    }

    /** The PDF behind downloadPdf()'s link; the signature is the permission. */
    public function receipt(Order $order, OrderReceiptPdf $receipt): \Illuminate\Http\Response
    {
        return $receipt->make($order)->download('Kippis-receipt-' . $order->id . '.pdf');
    }

    /**
     * Get active order for the authenticated customer
     *
     * Returns the most recent active order (status: received, mixing, or ready) for the authenticated customer.
     *
     * @authenticated
     *
     * @response 200 {
     *   "success": true,
     *   "data": {
     *     "id": 123,
     *     "pickup_code": "ABC123",
     *     "status": "mixing",
     *     "total": 75.50,
     *     "items": []
     *   }
     * }
     *
     * @response 404 {
     *   "success": false,
     *   "error": "ORDER_NOT_FOUND",
     *   "message": "no_active_order"
     * }
     */
    public function activeOrder(): JsonResponse
    {
        $customer = auth('api')->user();

        $order = $this->orderRepository->findActiveOrderForCustomer($customer->id);

        if (!$order) {
            return apiError('ORDER_NOT_FOUND', 'no_active_order', 404);
        }

        return apiSuccess(new OrderResource($order));
    }

    /**
     * Get last order for the authenticated customer
     *
     * @authenticated
     *
     * @response 200 {
     *   "success": true,
     *   "data": {
     *     "id": 123,
     *     "pickup_code": "ABC123",
     *     "status": "completed",
     *     "total": 75.50,
     *     "items": []
     *   }
     * }
     *
     * @response 404 {
     *   "success": false,
     *   "error": "ORDER_NOT_FOUND",
     *   "message": "order_not_found"
     * }
     */
    public function lastOrder(): JsonResponse
    {
        $customer = auth('api')->user();

        $order = \App\Core\Models\Order::where('customer_id', $customer->id)
            ->with(['store', 'promoCode', 'paymentMethod'])
            ->latest()
            ->first();

        if (!$order) {
            return apiError('ORDER_NOT_FOUND', 'order_not_found', 404);
        }

        return apiSuccess(new OrderResource($order));
    }
}
