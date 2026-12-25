<?php

namespace App\Http\Controllers\Api\V1\Kiosk;

use App\Core\Models\KioskTerminalPayment;
use App\Core\Models\Order;
use App\Http\Controllers\Controller;
use App\Http\Exceptions\ApiException;
use App\Services\Kiosk\TerminalPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @group Kiosk Terminal Payment APIs
 *
 * Card payments on the terminal next to the kiosk. The kiosk talks to the
 * terminal and reports here. Every endpoint except the first returns the
 * payment state. `amount` is in piasters.
 */
class KioskTerminalPaymentController extends Controller
{
    public function __construct(private TerminalPaymentService $payments)
    {
    }

    /**
     * Is the card terminal switched on for this store
     *
     * @response 200 {"success": true, "data": {"enabled": false}}
     */
    public function config(Request $request): JsonResponse
    {
        return apiSuccess(['enabled' => $this->payments->enabledFor($this->storeId($request))]);
    }

    /**
     * Payment state of a terminal order
     *
     * `state` is `awaiting`, `unresolved` (the latest attempt has no clear answer), `paid`, `cashier` or `cancelled`. `attempt` is the latest attempt or null.
     *
     * @urlParam id integer required The order. Example: 123
     *
     * @response 200 {
     *   "success": true,
     *   "data": {
     *     "order_id": 123,
     *     "pickup_code": "ABC123",
     *     "total": 75.50,
     *     "foodics_reference": null,
     *     "foodics_order_id": null,
     *     "amount": 7550,
     *     "currency": "EGP",
     *     "state": "unresolved",
     *     "attempt": {"attempt_id": "3f0c7a52-8a43-4f0e-9a51-2d4c1f6b9e10", "status": "started", "needs_refund": false}
     *   }
     * }
     * @response 404 {"success": false, "error": {"code": "ORDER_NOT_FOUND", "message": "Order not found."}}
     */
    public function show(Request $request, int $id): JsonResponse
    {
        return $this->reply($request, $id, fn () => 200);
    }

    /**
     * Record an attempt, before the terminal is asked for money
     *
     * 201 for a new attempt; the same attempt_id again returns 200 and changes nothing.
     *
     * @urlParam id integer required The order. Example: 123
     * @bodyParam attempt_id string required UUID made by the kiosk for this attempt. Example: 3f0c7a52-8a43-4f0e-9a51-2d4c1f6b9e10
     * @bodyParam driver string required The kiosk's terminal driver. Example: pretend
     *
     * @response 409 {"success": false, "error": {"code": "CARD_CHECK_AT_CASHIER", "message": "The card payment for this order was unclear. Please pay at the cashier."}}
     * @response 409 {"success": false, "error": {"code": "PAYMENT_UNRESOLVED", "message": "A card payment for this order has no clear answer yet. Check the terminal first."}}
     * @response 422 {"success": false, "error": {"code": "TERMINAL_DISABLED", "message": "Card payment on the terminal is not available here."}}
     */
    public function start(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'attempt_id' => 'required|uuid',
            'driver' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_\-]+$/D', 'not_regex:/[0-9]{13}/'],
        ]);

        return $this->reply($request, $id, fn (Order $order) => $this->payments->start(
            $order,
            strtolower($data['attempt_id']),
            strtolower($data['driver'])
        ) ? 201 : 200);
    }

    /**
     * Report what the terminal said about an attempt
     *
     * Safe to repeat. `approved` is final. `timed_out` means the terminal itself says the customer did not tap; when nobody knows, send `unknown`. Never send a full card number.
     *
     * @urlParam id integer required The order. Example: 123
     * @urlParam attemptId string required The attempt. Example: 3f0c7a52-8a43-4f0e-9a51-2d4c1f6b9e10
     * @bodyParam outcome string required `approved`, `declined`, `cancelled`, `timed_out` or `unknown`. Example: approved
     * @bodyParam source string required `terminal`, or `staff` when a person read it. A not-paid answer from staff blocks further card attempts (`card_blocked`). Example: terminal
     * @bodyParam amount integer Piasters. Required for `approved` from the terminal. Example: 7550
     * @bodyParam reference string Terminal reference.
     * @bodyParam rrn string Retrieval reference number.
     * @bodyParam auth_code string Authorisation code.
     * @bodyParam card_brand string Card brand. Example: Visa
     * @bodyParam card_last4 string Exactly the last 4 digits; anything else is ignored. Example: 4242
     * @bodyParam terminal_id string Terminal id.
     * @bodyParam message string Text shown by the terminal.
     */
    public function result(Request $request, int $id, string $attemptId): JsonResponse
    {
        $needsAmount = $request->input('outcome') === KioskTerminalPayment::APPROVED
            && $request->input('source') === 'terminal';

        $data = $request->validate([
            'outcome' => ['required', 'string', Rule::in(KioskTerminalPayment::OUTCOMES)],
            'source' => 'required|string|in:terminal,staff',
            'amount' => [$needsAmount ? 'required' : 'nullable', 'integer', 'min:0', 'max:4294967295'],
        ]) + $this->receiptDetails($request);

        // Also for a deleted order: the money may have moved.
        return $this->reply($request, $id, function (Order $order) use ($attemptId, $data) {
            $this->payments->recordResult($order, strtolower($attemptId), $data);

            return 200;
        }, withDeleted: true);
    }

    /**
     * Pay cash at the counter instead
     *
     * The order becomes a normal cash order and goes to the branch.
     *
     * @urlParam id integer required The order. Example: 123
     *
     * @response 409 {"success": false, "error": {"code": "ORDER_ALREADY_PAID", "message": "This order is already paid."}}
     */
    public function payAtCashier(Request $request, int $id): JsonResponse
    {
        return $this->reply($request, $id, function (Order $order) {
            $this->payments->payAtCashier($order);

            return 200;
        });
    }

    /**
     * Cancel an unpaid order
     *
     * The promo code use is given back.
     *
     * @urlParam id integer required The order. Example: 123
     *
     * @response 409 {"success": false, "error": {"code": "PAYMENT_UNRESOLVED", "message": "A card payment for this order has no clear answer yet. Check the terminal first."}}
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        return $this->reply($request, $id, function (Order $order) {
            $this->payments->cancel($order);

            return 200;
        });
    }

    /**
     * Receipt details are nice to have. A terminal that sends them in an odd
     * form must not cost us the outcome, so they are cleaned, never refused.
     */
    private function receiptDetails(Request $request): array
    {
        $details = [];
        foreach (['reference', 'rrn', 'auth_code', 'card_brand', 'card_last4', 'terminal_id', 'message'] as $field) {
            $value = $request->input($field);
            $details[$field] = is_scalar($value) ? (string) $value : null;
        }
        if (! preg_match('/^[0-9]{4}$/D', (string) $details['card_last4'])) {
            $details['card_last4'] = null;
        }

        return $details;
    }

    /** Find the order, run the action (it returns the status code), answer with the state. */
    private function reply(Request $request, int $id, callable $action, bool $withDeleted = false): JsonResponse
    {
        try {
            $order = $this->payments->findOrder($this->storeId($request), $id, $withDeleted);
            $status = $action($order);

            return apiSuccess($this->payments->state($order->refresh()), null, $status);
        } catch (ApiException $e) {
            return apiError($e->getErrorCode(), $e->getMessage(), $e->getStatusCode());
        }
    }

    private function storeId(Request $request): int
    {
        return (int) $request->attributes->get('kiosk_store')->id;
    }
}
