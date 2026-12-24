<?php

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Log;

class MastercardPaymentService
{
    protected function makeClient(): Client
    {
        return new Client(['timeout' => 30]);
    }

    private function authHeaders(): array
    {
        $merchantId  = config('mastercard.merchant_id');
        $apiUsername = config('mastercard.api_username') ?: $merchantId;
        $apiPassword = config('mastercard.api_password');
        return [$merchantId, $apiUsername, $apiPassword];
    }

    private function txUrl(string $gatewayOrderId, string $transactionId): string
    {
        $base    = rtrim(config('mastercard.gateway'), '/');
        $version = config('mastercard.api_version');
        [$merchantId] = $this->authHeaders();
        return "{$base}/api/rest/version/{$version}/merchant/{$merchantId}/order/{$gatewayOrderId}/transaction/{$transactionId}";
    }

    /**
     * Step 1 of 3DS: INITIATE_AUTHENTICATION.
     *
     * Creates the transaction on the gateway and determines whether 3DS is
     * required for this card / order.
     *
     * Correct payload: only apiOperation + order.currency + session.id.
     * Do NOT include order.amount, authentication.*, or sourceOfFunds — MPGS
     * rejects them as unexpected parameters at this stage.
     *
     * Returns:
     *   ['success' => true, 'authentication_required' => false] — 3DS not required, call PAY directly
     *   ['success' => true, 'authentication_required' => true]  — must call authenticatePayer() next
     *   ['success' => false, ...]
     */
    public function initiateAuthentication(
        string $gatewayOrderId,
        string $transactionId,
        string $currency,
        string $sessionId
    ): array {
        [, $apiUsername, $apiPassword] = $this->authHeaders();
        if (!$apiUsername || !$apiPassword) {
            return ['success' => false, 'error' => 'PAYMENT_CONFIG_MISSING', 'message' => 'payment_gateway_not_configured', 'status' => 503];
        }

        $url     = $this->txUrl($gatewayOrderId, $transactionId);
        $payload = [
            'apiOperation'   => 'INITIATE_AUTHENTICATION',
            'authentication' => [
                'channel' => 'PAYER_BROWSER',
                'purpose' => 'PAYMENT_TRANSACTION',
            ],
            'order'          => ['currency' => $currency],
            'session'        => ['id' => $sessionId],
        ];

        try {
            $response     = $this->makeClient()->put($url, [
                'auth'    => [$apiUsername, $apiPassword],
                'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
                'body'    => json_encode($payload),
            ]);
            $statusCode   = $response->getStatusCode();
            $body         = json_decode($response->getBody()->getContents(), true);
        } catch (RequestException $e) {
            $statusCode = $e->hasResponse() ? $e->getResponse()->getStatusCode() : 502;
            $body       = $e->hasResponse() ? json_decode($e->getResponse()->getBody()->getContents(), true) : null;
            Log::error('Mastercard INITIATE_AUTHENTICATION failed', ['status' => $statusCode, 'body' => $body]);
            return [
                'success' => false, 'error' => 'INITIATE_AUTH_FAILED',
                'message' => $body['error']['explanation'] ?? $body['error']['message'] ?? 'payment_gateway_error',
                'status'  => $statusCode,
            ];
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            Log::warning('Mastercard INITIATE_AUTHENTICATION failed', ['status' => $statusCode, 'body' => $body]);
            return [
                'success' => false, 'error' => 'INITIATE_AUTH_FAILED',
                'message' => $body['error']['explanation'] ?? $body['error']['message'] ?? 'payment_gateway_error',
                'status'  => $statusCode,
            ];
        }

        // Per the MPGS 3DS guide: call AUTHENTICATE_PAYER only when
        // transaction.authenticationStatus is AUTHENTICATION_AVAILABLE.
        // gatewayRecommendation=PROCEED means "proceed WITH authentication",
        // not "3DS not required". The old check read PROCEED as "skip 3DS",
        // went straight to PAY with authentication.transactionId=auth_1 and
        // MPGS rejected every card payment with "Value 'auth_1' is invalid.
        // The transaction is in an invalid state." (prod, Sep-Oct 2026).
        $recommendation = (string) ($body['response']['gatewayRecommendation'] ?? '');
        $authStatus     = (string) ($body['transaction']['authenticationStatus'] ?? '');
        $available      = $authStatus === 'AUTHENTICATION_AVAILABLE';

        if (! $available && $recommendation === 'RESUBMIT_WITH_ALTERNATIVE_PAYMENT_DETAILS') {
            Log::info('Mastercard INITIATE_AUTHENTICATION: card not eligible', [
                'authentication_status' => $authStatus,
                'recommendation' => $recommendation,
            ]);
            return [
                'success' => false, 'error' => 'CARD_NOT_SUPPORTED',
                'message' => 'card_not_supported_use_another',
                'status'  => 422,
            ];
        }

        return [
            'success' => true,
            // Kept for callers: true = must run AUTHENTICATE_PAYER next.
            'authentication_required' => $available,
            'authentication_status'   => $authStatus,
            'recommendation'          => $recommendation,
        ];
    }

    /**
     * Step 2 of 3DS: AUTHENTICATE_PAYER.
     *
     * Must be called only after a successful INITIATE_AUTHENTICATION that returns
     * authentication_required = true. Uses the same transactionId.
     *
     * Returns:
     *   ['success' => true, 'requires_redirect' => false]  — frictionless / no challenge
     *   ['success' => true, 'requires_redirect' => true, 'redirect_html' => '<base64 HTML>']
     *   ['success' => false, ...]
     *
     * @param array $browserDetails Keys: colorDepth, language, screenHeight, screenWidth, timeZone, ipAddress
     */
    public function authenticatePayer(
        string $gatewayOrderId,
        string $transactionId,
        string $amount,
        string $currency,
        string $sessionId,
        string $redirectResponseUrl,
        array  $browserDetails = []
    ): array {
        [, $apiUsername, $apiPassword] = $this->authHeaders();
        if (!$apiUsername || !$apiPassword) {
            return ['success' => false, 'error' => 'PAYMENT_CONFIG_MISSING', 'message' => 'payment_gateway_not_configured', 'status' => 503];
        }

        $url = $this->txUrl($gatewayOrderId, $transactionId);

        $payload = [
            'apiOperation'   => 'AUTHENTICATE_PAYER',
            'authentication' => [
                'redirectResponseUrl' => $redirectResponseUrl,
            ],
            'device' => [
                'browser'        => 'MOZILLA',
                'browserDetails' => [
                    '3DSecureChallengeWindowSize' => 'FULL_SCREEN',
                    'acceptHeaders'               => 'application/json',
                    'colorDepth'                  => (int) ($browserDetails['colorDepth'] ?? 24),
                    'javaEnabled'                 => false,
                    'language'                    => $browserDetails['language'] ?? 'en-US',
                    'screenHeight'                => (int) ($browserDetails['screenHeight'] ?? 768),
                    'screenWidth'                 => (int) ($browserDetails['screenWidth'] ?? 1366),
                    'timeZone'                    => (int) ($browserDetails['timeZone'] ?? 0),
                ],
            ],
            'order'   => ['amount' => $amount, 'currency' => $currency],
            'session' => ['id' => $sessionId],
        ];

        if (!empty($browserDetails['ipAddress'])) {
            $payload['device']['ipAddress'] = $browserDetails['ipAddress'];
        }

        try {
            $response     = $this->makeClient()->put($url, [
                'auth'    => [$apiUsername, $apiPassword],
                'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
                'body'    => json_encode($payload),
            ]);
            $statusCode   = $response->getStatusCode();
            $responseBody = json_decode($response->getBody()->getContents(), true);
        } catch (RequestException $e) {
            $statusCode   = $e->hasResponse() ? $e->getResponse()->getStatusCode() : 502;
            $responseBody = $e->hasResponse() ? json_decode($e->getResponse()->getBody()->getContents(), true) : null;
            Log::error('Mastercard AUTHENTICATE_PAYER failed', ['status' => $statusCode, 'body' => $responseBody]);
            return [
                'success' => false,
                'error'   => 'AUTH_PAYER_FAILED',
                'message' => $responseBody['error']['explanation'] ?? $responseBody['error']['message'] ?? 'payment_gateway_error',
                'status'  => $statusCode,
            ];
        }

        $authStatus     = (string) ($responseBody['transaction']['authenticationStatus'] ?? '');
        $recommendation = (string) ($responseBody['response']['gatewayRecommendation'] ?? '');
        $redirectHtml   = $responseBody['authentication']['redirect']['html'] ?? null;

        // Challenge: MPGS returns AUTHENTICATION_PENDING plus the redirect
        // HTML that runs the issuer's challenge (OTP) in the payer's browser.
        // The two legacy values are kept in case an older API version
        // reports them; the old code only checked those, so real challenges
        // (AUTHENTICATION_PENDING) fell through to an immediate PAY.
        if ($statusCode >= 200 && $statusCode < 300 && $redirectHtml && in_array($authStatus, [
            'AUTHENTICATION_PENDING',
            'AUTHENTICATION_REDIRECT',
            'PAYER_AUTHENTICATION_IN_PROGRESS',
        ], true)) {
            return [
                'success'           => true,
                'requires_redirect' => true,
                'redirect_html'     => $redirectHtml,
            ];
        }

        // Frictionless: the issuer authenticated without a challenge (or an
        // attempt was recorded) — PAY may reference this authentication.
        if ($statusCode >= 200 && $statusCode < 300
            && in_array($authStatus, ['AUTHENTICATION_SUCCESSFUL', 'AUTHENTICATION_ATTEMPTED'], true)) {
            return ['success' => true, 'requires_redirect' => false];
        }

        // Anything else (AUTHENTICATION_FAILED / REJECTED / UNAVAILABLE, or
        // a recommendation other than PROCEED) must not be charged.
        if ($statusCode >= 200 && $statusCode < 300) {
            Log::warning('Mastercard AUTHENTICATE_PAYER not authenticated', [
                'authentication_status' => $authStatus,
                'recommendation'        => $recommendation,
            ]);
            return [
                'success' => false,
                'error'   => 'CARD_AUTH_DECLINED',
                'message' => 'card_authentication_failed',
                'status'  => 422,
            ];
        }

        Log::warning('Mastercard AUTHENTICATE_PAYER unexpected response', ['status' => $statusCode, 'body' => $responseBody]);
        return [
            'success' => false,
            'error'   => 'AUTH_PAYER_FAILED',
            'message' => $responseBody['error']['explanation'] ?? $responseBody['error']['message'] ?? 'payment_gateway_error',
            'status'  => $statusCode,
        ];
    }

    /**
     * Step 3: PAY — charge the session after authentication.
     *
     * The session must already contain card data (populated by the browser via
     * PaymentSession.updateSessionFromForm, or by the native SDK's
     * `updateSession` for Apple Pay's devicePayment token).
     *
     * @param string|null $authenticationTransactionId Transaction id of a
     *   preceding AUTHENTICATE_PAYER call — pass it for card flows so
     *   MPGS treats the payment as 3DS-authenticated (liability shift +
     *   avoids scheme-side BLOCKs). Pass null for Apple Pay (device auth
     *   substitutes for 3DS).
     *
     * A failure also carries `outcome`: 'declined' (no money moved) or
     * 'unknown' (it may have: check retrieveOrder() before trying again).
     */
    public function pay(
        string $gatewayOrderId,
        string $transactionId,
        string $amount,
        string $currency,
        string $sessionId,
        ?string $authenticationTransactionId = null
    ): array {
        [, $apiUsername, $apiPassword] = $this->authHeaders();

        if (!$apiUsername || !$apiPassword) {
            return ['success' => false, 'error' => 'PAYMENT_CONFIG_MISSING', 'message' => 'payment_gateway_not_configured', 'status' => 503];
        }

        $url = $this->txUrl($gatewayOrderId, $transactionId);

        // sourceOfFunds.type is required by MPGS for card + wallet
        // sessions — omitting it triggers "Missing parameter. Source of
        // funds type must be provided" (seen on Apple Pay sessions
        // where the type isn't inferred from raw card fields).
        $payload = [
            'apiOperation'  => 'PAY',
            'order'         => ['amount' => $amount, 'currency' => $currency],
            'session'       => ['id' => $sessionId],
            'sourceOfFunds' => ['type' => 'CARD'],
        ];

        if ($authenticationTransactionId !== null) {
            $payload['authentication'] = ['transactionId' => $authenticationTransactionId];
        }

        try {
            $response     = $this->makeClient()->put($url, [
                'auth'    => [$apiUsername, $apiPassword],
                'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
                'body'    => json_encode($payload),
            ]);
            $statusCode   = $response->getStatusCode();
            $responseBody = json_decode($response->getBody()->getContents(), true);

            // MPGS returns HTTP 200 with `result: FAILURE` in the body
            // for scheme-side blocks (declined, BLOCKED, expired). The
            // old check trusted HTTP status alone → declined orders
            // appeared successful and got persisted + pushed to Foodics
            // while no money actually moved. Both HTTP and body must
            // agree for a PAY to count.
            $result       = $responseBody['result'] ?? null;
            $gatewayCode  = $responseBody['response']['gatewayCode'] ?? null;
            $isHttpOk     = $statusCode >= 200 && $statusCode < 300;
            $isResultOk   = $result === 'SUCCESS';
            $isCodeOk     = in_array($gatewayCode, ['APPROVED', 'APPROVED_AUTO'], true) || $gatewayCode === null;

            if ($isHttpOk && $isResultOk && $isCodeOk) {
                return ['success' => true, 'response' => $responseBody];
            }

            Log::warning('Mastercard Pay failed', [
                'status'       => $statusCode,
                'result'       => $result,
                'gateway_code' => $gatewayCode,
                'body'         => $responseBody,
            ]);
            return [
                'success' => false,
                'error'   => 'PAY_FAILED',
                'message' => $responseBody['error']['explanation']
                            ?? $responseBody['error']['message']
                            ?? ($gatewayCode ? "Payment {$gatewayCode}" : 'payment_gateway_error'),
                'status'  => $isHttpOk ? 402 : $statusCode,
                'outcome' => $this->failureOutcome($statusCode, $responseBody),
            ];
        } catch (RequestException $e) {
            $statusCode   = $e->hasResponse() ? $e->getResponse()->getStatusCode() : 502;
            $responseBody = $e->hasResponse() ? json_decode($e->getResponse()->getBody()->getContents(), true) : null;
            Log::warning('Mastercard Pay failed', ['status' => $statusCode, 'body' => $responseBody]);
            return [
                'success' => false,
                'error'   => 'PAY_FAILED',
                'message' => $responseBody['error']['explanation'] ?? $responseBody['error']['message'] ?? 'payment_gateway_error',
                'status'  => $statusCode,
                'outcome' => $this->failureOutcome($e->hasResponse() ? $statusCode : null, $responseBody),
            ];
        }
    }

    /**
     * Refund (or partial refund) a previously captured transaction.
     *
     * @param  string $gatewayOrderId  The gateway order ID stored at capture time.
     * @param  string $transactionId   A new unique transaction ID for this refund.
     * @param  string $amount          Amount to refund in major-unit string, e.g. "15.00"
     * @param  string $currency        ISO-4217 currency code, e.g. "EGP"
     * @return array{success: bool, gateway_reference?: string, raw_response?: array, error?: string, message?: string}
     */
    public function refund(string $gatewayOrderId, string $transactionId, string $amount, string $currency): array
    {
        [, $apiUsername, $apiPassword] = $this->authHeaders();

        if (! $apiUsername || ! $apiPassword) {
            return ['success' => false, 'error' => 'PAYMENT_CONFIG_MISSING', 'message' => 'payment_gateway_not_configured', 'status' => 503];
        }

        $url     = $this->txUrl($gatewayOrderId, $transactionId);
        // MPGS REFUND wants the amount nested under `transaction`, not
        // `order`. Sending it under `order` returns HTTP 400 with
        // "Required field 'transaction.amount' was not provided" and the
        // customer stays charged. See MPGS Session API reference: REFUND
        // operates on the transaction level, not the order level.
        $payload = [
            'apiOperation' => 'REFUND',
            'transaction'  => ['amount' => $amount, 'currency' => $currency],
        ];

        try {
            $response     = $this->makeClient()->put($url, [
                'auth'    => [$apiUsername, $apiPassword],
                'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
                'body'    => json_encode($payload),
            ]);
            $statusCode   = $response->getStatusCode();
            $responseBody = json_decode($response->getBody()->getContents(), true);

            // MPGS returns HTTP 200 for BLOCKED/DECLINED refunds; only the
            // body's `result` field distinguishes a real success from a
            // gateway-level rejection. Trust both.
            $result       = $responseBody['result'] ?? null;
            $isHttpOk     = $statusCode >= 200 && $statusCode < 300;
            $isResultOk   = $result === 'SUCCESS';
            if ($isHttpOk && $isResultOk) {
                return [
                    'success'           => true,
                    'gateway_reference' => $responseBody['transaction']['id'] ?? $transactionId,
                    'raw_response'      => $responseBody,
                ];
            }

            Log::warning('Mastercard Refund failed', ['status' => $statusCode, 'body' => $responseBody]);
            return [
                'success' => false,
                'error'   => 'REFUND_FAILED',
                'message' => $responseBody['error']['explanation'] ?? $responseBody['error']['message'] ?? 'payment_gateway_error',
                'status'  => $statusCode,
                'outcome' => $this->failureOutcome($statusCode, $responseBody),
            ];
        } catch (RequestException $e) {
            $statusCode   = $e->hasResponse() ? $e->getResponse()->getStatusCode() : 502;
            $responseBody = $e->hasResponse() ? json_decode($e->getResponse()->getBody()->getContents(), true) : null;
            Log::warning('Mastercard Refund failed', ['status' => $statusCode, 'body' => $responseBody]);
            return [
                'success' => false,
                'error'   => 'REFUND_FAILED',
                'message' => $responseBody['error']['explanation'] ?? $responseBody['error']['message'] ?? $e->getMessage(),
                'status'  => $statusCode,
                'outcome' => $this->failureOutcome($e->hasResponse() ? $statusCode : null, $responseBody),
            ];
        }
    }

    /**
     * RETRIEVE_ORDER: what the gateway knows about an order. Used when a PAY
     * or REFUND answer was lost, so money is never taken or sent back twice.
     *
     * 'state' is one of:
     *   paid      captured and not fully refunded
     *   refunded  captured and fully refunded
     *   not_paid  no capture and nothing pending
     *   unknown   the gateway did not give a usable answer
     *
     * @return array{state: string, captured: float, refunded: float, status: string}
     */
    public function retrieveOrder(string $gatewayOrderId): array
    {
        $unknown = ['state' => 'unknown', 'captured' => 0.0, 'refunded' => 0.0, 'status' => ''];

        [$merchantId, $apiUsername, $apiPassword] = $this->authHeaders();
        if (! $apiUsername || ! $apiPassword) {
            return $unknown;
        }

        $base    = rtrim(config('mastercard.gateway'), '/');
        $version = config('mastercard.api_version');

        try {
            $response = $this->makeClient()->get(
                "{$base}/api/rest/version/{$version}/merchant/{$merchantId}/order/{$gatewayOrderId}",
                [
                    'auth'        => [$apiUsername, $apiPassword],
                    'headers'     => ['Accept' => 'application/json'],
                    'http_errors' => false,
                    'timeout'     => 15,
                ]
            );
            $httpStatus = $response->getStatusCode();
            $body       = json_decode($response->getBody()->getContents(), true);
        } catch (\Throwable $e) {
            Log::warning('Mastercard RETRIEVE_ORDER failed', ['gateway_order_id' => $gatewayOrderId, 'error' => $e->getMessage()]);
            return $unknown;
        }

        if (! is_array($body)) {
            return $unknown;
        }

        if ($httpStatus >= 400) {
            // The gateway answers an order it has never seen with
            // INVALID_REQUEST "Unable to find order ..." (400 or 404).
            $explanation = strtolower((string) ($body['error']['explanation'] ?? ''));
            if (in_array($httpStatus, [400, 404], true)
                && ($body['error']['cause'] ?? null) === 'INVALID_REQUEST'
                && (str_contains($explanation, 'unable to find order') || str_contains($explanation, 'order not found'))) {
                return ['state' => 'not_paid', 'captured' => 0.0, 'refunded' => 0.0, 'status' => 'NOT_FOUND'];
            }
            Log::warning('Mastercard RETRIEVE_ORDER failed', ['gateway_order_id' => $gatewayOrderId, 'status' => $httpStatus]);
            return $unknown;
        }

        $captured = (float) ($body['totalCapturedAmount'] ?? 0);
        $refunded = (float) ($body['totalRefundedAmount'] ?? 0);
        $status   = strtoupper((string) ($body['status'] ?? ''));
        $answer   = ['captured' => $captured, 'refunded' => $refunded, 'status' => $status];

        if ($captured > 0) {
            return ['state' => $refunded + 0.001 >= $captured ? 'refunded' : 'paid'] + $answer;
        }

        // A PAY still being processed means the money can yet move.
        foreach ((array) ($body['transaction'] ?? []) as $transaction) {
            $type   = strtoupper((string) ($transaction['transaction']['type'] ?? ''));
            $result = strtoupper((string) ($transaction['result'] ?? ''));
            if (in_array($type, ['PAYMENT', 'CAPTURE', 'AUTHORIZATION'], true) && $result !== 'FAILURE') {
                return ['state' => 'unknown'] + $answer;
            }
        }

        $noMoneyMoved = [
            'AUTHENTICATED', 'AUTHENTICATION_INITIATED', 'AUTHENTICATION_NOT_NEEDED',
            'AUTHENTICATION_UNSUCCESSFUL', 'CANCELLED', 'FAILED', 'INITIATED',
        ];

        return ['state' => in_array($status, $noMoneyMoved, true) ? 'not_paid' : 'unknown'] + $answer;
    }

    /**
     * Did a failed PAY / REFUND certainly not move money? Only a clear
     * refusal counts; timeouts, 5xx and pending answers stay unknown.
     *
     * @param int|null $statusCode null when no HTTP answer came back
     */
    public function failureOutcome(?int $statusCode, mixed $body): string
    {
        if ($statusCode === null || ! is_array($body)) {
            return 'unknown';
        }

        if ($statusCode >= 200 && $statusCode < 300) {
            $code = (string) ($body['response']['gatewayCode'] ?? '');
            $open = ['TIMED_OUT', 'UNKNOWN', 'PENDING', 'SUBMITTED', 'SYSTEM_ERROR', 'ACQUIRER_SYSTEM_ERROR', 'APPROVED_PENDING_SETTLEMENT'];

            return ($body['result'] ?? null) === 'FAILURE' && ! in_array($code, $open, true) ? 'declined' : 'unknown';
        }

        $refused = $statusCode >= 400 && $statusCode < 500
            && ! in_array($statusCode, [408, 409, 429], true)
            && isset($body['error']);

        return $refused ? 'declined' : 'unknown';
    }
}
