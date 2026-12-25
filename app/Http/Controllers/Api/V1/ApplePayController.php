<?php

namespace App\Http\Controllers\Api\V1;

use App\Core\Models\Store;
use App\Core\Repositories\CartRepository;
use App\Core\Repositories\OrderRepository;
use App\Core\Repositories\PaymentMethodRepository;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\OrderResource;
use App\Services\CartPaymentClaim;
use App\Services\MastercardPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * @group Apple Pay APIs
 */
class ApplePayController extends Controller
{
    public function __construct(
        private OrderRepository $orderRepository,
        private PaymentMethodRepository $paymentMethodRepository,
        private CartRepository $cartRepository,
        private MastercardPaymentService $mastercardPayment,
    ) {
    }

    /**
     * Validate Apple Pay merchant session.
     *
     * Called by the web client during `ApplePaySession.onvalidatemerchant`.
     * Proxies a request to Apple's servers using the merchant identity
     * certificate to obtain a merchant session object, which is then
     * returned to the frontend to complete validation.
     *
     * @bodyParam validation_url string required The URL provided by Apple in the onvalidatemerchant event. Example: https://apple-pay-gateway.apple.com/paymentservices/startSession
     *
     * @response 200 {"success": true, "data": {"merchant_session": {}}}
     * @response 503 {"success": false, "error": {"code": "APPLE_PAY_NOT_CONFIGURED"}}
     */
    public function merchantSession(Request $request): JsonResponse
    {
        $request->validate(['validation_url' => 'required|url']);

        $merchantId   = config('apple_pay.merchant_id');
        $certPath     = config('apple_pay.merchant_cert_path');
        $keyPath      = config('apple_pay.merchant_key_path');
        $domainName   = config('apple_pay.domain_name');
        $displayName  = config('apple_pay.display_name', 'Kippis');

        if (!$merchantId || !$certPath || !$keyPath) {
            return apiError('APPLE_PAY_NOT_CONFIGURED', 'apple_pay_not_configured', 503);
        }

        $validationUrl = $request->input('validation_url');

        // Ensure the validation URL is an Apple domain to prevent SSRF
        if (!str_ends_with(parse_url($validationUrl, PHP_URL_HOST), '.apple.com')) {
            return apiError('INVALID_VALIDATION_URL', 'invalid_apple_pay_validation_url', 422);
        }

        try {
            /** @var \Illuminate\Http\Client\Response $response */
            $response = Http::withOptions([
                'cert'    => $certPath,
                'ssl_key' => $keyPath,
            ])->post($validationUrl, [
                'merchantIdentifier' => $merchantId,
                'domainName'         => $domainName,
                'displayName'        => $displayName,
            ]);

            if (!$response->successful()) {
                Log::warning('Apple Pay merchant session failed', [
                    'status' => $response->status(),
                    'body'   => $response->body(),
                ]);
                return apiError('MERCHANT_SESSION_FAILED', 'apple_pay_merchant_session_failed', 502);
            }

            return apiSuccess(['merchant_session' => $response->json()]);
        } catch (\Exception $e) {
            Log::error('Apple Pay merchant session error', ['message' => $e->getMessage()]);
            return apiError('MERCHANT_SESSION_ERROR', 'apple_pay_gateway_unreachable', 502);
        }
    }

    /**
     * Process an Apple Pay payment token.
     *
     * Receives the encrypted Apple Pay payment token from the client
     * (mobile or web), submits it to the payment gateway (MPGS Wallet API),
     * and creates the order upon success.
     *
     * @bodyParam payment_token object required The Apple Pay payment token from PKPaymentToken/ApplePayPayment. Example: {}
     * @bodyParam store_id int required The ID of the pickup store. Example: 1
     *
     * @response 200 {"success": true, "data": {"order_id": 42, "order_number": "ORD-001"}}
     * @response 422 {"success": false, "error": {"code": "VALIDATION_ERROR"}}
     */
    public function process(Request $request): JsonResponse
    {
        $request->validate([
            'payment_token' => 'required|array',
            'store_id'      => 'required|integer|exists:stores,id',
        ]);

        $cartId = $this->cartRepository->findActiveCartForWrite($request->user()->id)?->id;
        if (!$cartId) {
            return apiError('CART_EMPTY', 'cart_is_empty', 422);
        }

        $claim = CartPaymentClaim::take($cartId);
        if (!$claim) {
            return apiError('PAYMENT_IN_PROGRESS', 'payment_in_progress', 409);
        }

        try {
            return $this->processClaimedCart($request, $claim, $cartId);
        } finally {
            $claim->close();
        }
    }

    private function processClaimedCart(Request $request, CartPaymentClaim $claim, int $cartId): JsonResponse
    {
        $merchantId   = config('mastercard.merchant_id');
        $apiUsername  = config('mastercard.api_username') ?: $merchantId;
        $apiPassword  = config('mastercard.api_password');

        if (!$merchantId || !$apiPassword) {
            return apiError('PAYMENT_CONFIG_MISSING', 'payment_gateway_not_configured', 503);
        }

        $paymentMethod = $this->paymentMethodRepository->findByCode('apple_pay');
        if (!$paymentMethod) {
            return apiError('PAYMENT_METHOD_NOT_FOUND', 'apple_pay_payment_method_not_found', 404);
        }

        $base       = rtrim(config('mastercard.gateway'), '/');
        $version    = config('mastercard.api_version');
        $orderId    = 'APPLEPAY-' . strtoupper(uniqid());
        $currency   = config('mastercard.currency', 'EGP');

        $cart = $this->cartRepository->findActiveCart($request->user()->id, true);
        if (!$cart || $cart->id !== $cartId || $cart->items->isEmpty()) {
            return apiError('CART_EMPTY', 'cart_is_empty', 422);
        }

        // Same checks as OrderController::checkout(), before any charge.
        $storeId = (int) $request->input('store_id');
        if (! Store::findOrFail($storeId)->isOpenNow()) {
            return apiError('BRANCH_CLOSED', 'This branch is closed right now. Try again when it opens.', 422);
        }

        $unavailableResponse = $this->guardItemsAvailableAtStore(
            $cart->items
                ->map(fn ($item) => $this->availabilityLine(
                    $item->item_type,
                    $item->product_id,
                    $item->configuration,
                    $item->name ?? $item->product?->getName(app()->getLocale())
                ))
                ->values(),
            $storeId
        );
        if ($unavailableResponse) {
            return $unavailableResponse;
        }

        $this->cartRepository->recalculate($cart);
        $cart->refresh();

        $amount = number_format((float) $cart->total, 2, '.', '');

        $walletUrl = "{$base}/api/rest/version/{$version}/merchant/{$merchantId}/order/{$orderId}/transaction/pay";

        $applePayToken = $this->normalizePkToken($request->input('payment_token'));
        if ($applePayToken === null) {
            Log::warning('Apple Pay token normalization failed', [
                'received_keys' => array_keys($request->input('payment_token', [])),
            ]);
            return apiError('PAYMENT_TOKEN_INVALID', 'apple_pay_token_invalid', 422);
        }

        $claim->chargeStarted($orderId);
        try {
            /** @var \Illuminate\Http\Client\Response $response */
            $response = Http::withBasicAuth($apiUsername, $apiPassword)->asJson()->put($walletUrl, [
                'apiOperation' => 'PAY',
                'order'        => [
                    'amount'   => $amount,
                    'currency' => $currency,
                ],
                'sourceOfFunds' => [
                    'type'   => 'APPLE_PAY',
                    'provided' => [
                        'applePayToken' => $applePayToken,
                    ],
                ],
                'transaction' => ['reference' => $orderId],
            ]);

            if (!$response->successful() || !in_array($response->json('result'), ['SUCCESS', 'APPROVED'])) {
                Log::warning('Apple Pay MPGS payment failed', [
                    'status' => $response->status(),
                    'body'   => $response->json(),
                ]);
                if ($this->mastercardPayment->failureOutcome($response->status(), $response->json()) === 'unknown') {
                    return apiError('PAYMENT_UNCONFIRMED', 'payment_unconfirmed', 502);
                }
                $claim->settled();
                return apiError('PAYMENT_FAILED', $response->json('error.explanation') ?? 'apple_pay_payment_failed', 402);
            }
        } catch (\Exception $e) {
            // No answer: the money may have moved, so the claim stays.
            Log::error('Apple Pay MPGS payment error', ['gateway_order_id' => $orderId, 'message' => $e->getMessage()]);
            return apiError('PAYMENT_UNCONFIRMED', 'payment_unconfirmed', 502);
        }

        $claim->charged();

        $order = $this->orderRepository->createFromCart(
            $cart,
            $paymentMethod->id,
            $storeId,
            $orderId // refunds and voids need it to reach the gateway
        );
        $claim->settled();

        return apiSuccess([
            'order_id'    => $order->id,
            'pickup_code' => $order->pickup_code,
            'total'       => (float) $order->total,
        ]);
    }

    /**
     * Coerce whatever shape the Flutter side sends into the canonical
     * PKPaymentToken structure MPGS decrypts against:
     *   { paymentData, paymentMethod, transactionIdentifier }
     *
     * Handles three known shapes:
     *   1. Correct shape already          → pass through
     *   2. Legacy 1.0.3+6 wrap `{"raw": "<json-string>"}` → decode + return
     *   3. `paymentData` alone (Map)      → wrap as paymentData
     *
     * Returns null when `paymentData` cannot be derived — the caller
     * should fail the request rather than let MPGS 400 with a cryptic
     * "invalid parameter" error.
     */
    private function normalizePkToken(?array $token): ?array
    {
        if (!is_array($token) || empty($token)) {
            return null;
        }

        // Shape 1: already correct.
        if (is_array($token['paymentData'] ?? null) && !empty($token['paymentData'])) {
            return $token;
        }

        // Shape 2: legacy `{"raw": "<json-string>"}` from 1.0.3+6.
        if (isset($token['raw']) && is_string($token['raw']) && $token['raw'] !== '') {
            $decoded = json_decode($token['raw'], true);
            if (is_array($decoded) && is_array($decoded['paymentData'] ?? null)) {
                return $decoded;
            }
        }

        return null;
    }
}
