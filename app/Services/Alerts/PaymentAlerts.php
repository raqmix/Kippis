<?php

namespace App\Services\Alerts;

use App\Core\Models\Setting;

/**
 * Which log lines are emailed to the team, and what each mail says.
 *
 * A code is the exact log message. Only the context fields listed here ever
 * leave the server: never error texts, payloads or gateway bodies.
 */
final class PaymentAlerts
{
    /** Admin setting: comma-separated addresses. Empty = no alerts. */
    public const RECIPIENTS_SETTING = 'alert_emails';

    /** What names the thing that went wrong, best first. */
    private const REFERENCE_FIELDS = [
        'gateway_order_id', 'order_id', 'squad_payment_id', 'squad_session_id', 'cart_id', 'customer_id',
    ];

    private const ID_FIELDS = [
        'order_id'            => 'Order id',
        'customer_id'         => 'Customer id',
        'cart_id'             => 'Cart id',
        'store_id'            => 'Store id',
        'squad_session_id'    => 'Squad id',
        'squad_payment_id'    => 'Squad payment id',
        'paid_payment_ids'    => 'Paid squad payment ids',
        'unclear_payment_ids' => 'Unclear squad payment ids',
        'gateway_order_id'    => 'Payment reference',
    ];

    private const EGP_FIELDS = [
        'amount'          => 'Amount',
        'captured_amount' => 'Amount taken',
        'captured'        => 'Amount taken',
        'cart_amount_now' => 'Cart total now',
        'order_total'     => 'Order total',
    ];

    private const PIASTER_FIELDS = [
        'share_piasters' => 'Share amount',
        'paid_piasters'  => 'Amount paid',
        'items_piasters' => 'Items total',
    ];

    /**
     * code => [title, what to do, code it counts as for repeats (optional)].
     * One incident that logs two codes is mailed once.
     */
    public const CODES = [
        'ORDER_FAILED_AFTER_CHARGE' => [
            'Customer was charged but the order was not created',
            'Find the payment reference in the payment gateway. Create the order for the customer or refund the payment.',
        ],
        '3DS_RETURN_CART_GONE_AFTER_PAY' => [
            'Customer was charged but the cart was gone, so there is no order',
            'Refund the payment in the payment gateway.',
            'ORDER_FAILED_AFTER_CHARGE',
        ],
        '3DS_RETURN_AMOUNT_MISMATCH' => [
            'Customer was charged but the cart total had changed, so there is no order',
            'Refund the payment in the payment gateway.',
            'ORDER_FAILED_AFTER_CHARGE',
        ],
        'CART_PAYMENT_UNRESOLVED' => [
            'Payment has no clear result and there is no order',
            'Check the payment reference in the payment gateway. If the money was taken, refund it or create the order.',
        ],
        'FOODICS_PUSH_FAILED' => [
            'Order did not reach Foodics',
            'Tell the branch about the order or enter it in Foodics by hand, then check why it failed.',
        ],
        'FOODICS_PUSH_VALIDATION_FAILED' => [
            'Foodics rejected the order',
            'Enter the order in Foodics by hand, then check its products and options.',
            'FOODICS_PUSH_FAILED',
        ],
        'FOODICS_PUSH_AUTH_OR_ROUTE_FAILED' => [
            'Orders cannot be sent to Foodics (connection refused)',
            'Check the Foodics connection now, and enter the order in Foodics by hand.',
            'FOODICS_PUSH_FAILED',
        ],
        'FOODICS_PUSH_FALLBACK_DISPATCH_FAILED' => [
            'Kiosk order did not reach Foodics and could not be retried',
            'Enter the order in Foodics by hand.',
            'FOODICS_PUSH_FAILED',
        ],
        'KIOSK_TERMINAL_PAID_ORDER_NOT_IN_FOODICS' => [
            'Paid kiosk order did not reach Foodics',
            'Enter the order in Foodics by hand.',
            'FOODICS_PUSH_FAILED',
        ],
        'FOODICS_PUSH_SKIPPED_NO_BRANCH' => [
            'Order was not sent to Foodics: the store has no Foodics branch',
            'Enter the order in Foodics by hand and link the store to its branch.',
        ],
        'FOODICS_PUSH_SKIPPED_NO_MAPPABLE_PRODUCTS' => [
            'Order was not sent to Foodics: none of its products are linked',
            'Enter the order in Foodics by hand and check the product sync.',
        ],
        'SQUAD_PAYMENT_STILL_UNKNOWN' => [
            'Squad payment still has no result after an hour',
            'Check the payment reference in the payment gateway.',
        ],
        'SQUAD_CAPTURED_AMOUNT_MISMATCH' => [
            'Squad member was charged a different amount from their share',
            'Check the payment in the payment gateway and correct or refund it.',
        ],
        'SQUAD_REPLACED_ATTEMPT_CHARGED' => [
            'Squad member was charged by an old payment attempt',
            'Check in the payment gateway that it was refunded. A failed refund is tried again automatically.',
        ],
        'SQUAD_REFUND_FAILED' => [
            'Squad refund failed',
            'The member was charged and not refunded. Check the payment gateway and refund by hand if needed.',
        ],
        'SQUAD_REFUND_NOT_STARTED' => [
            'Refunds for a cancelled squad order did not start',
            'Check the order in the admin panel and refund the members.',
        ],
        'SQUAD_ADMIN_REFUND_FINISHED' => [
            'Squad refunds finished but the order does not show it',
            'Repeat the void or refund in the admin panel to record it. No money moves again.',
        ],
        'SQUAD_TOTAL_MISMATCH' => [
            'Squad paid an amount that does not match the items, so no order was made',
            'Check that all members are refunded.',
        ],
        'SQUAD_TOO_OLD_TO_ORDER' => [
            'Squad is too old to be ordered and members may have been charged',
            'Check the payments in the payment gateway and refund them. Nothing is refunded automatically.',
        ],
        'SQUAD_FINALIZE_FAILED' => [
            'Squad order could not be created',
            'It is tried again automatically. If there is still no order in a few minutes, create it or refund the members.',
        ],
        'KIOSK_TERMINAL_PAYMENT_UNRESOLVED' => [
            'Kiosk card terminal payment has no clear result',
            'Check the payment on the card terminal and with the customer.',
        ],
        'KIOSK_TERMINAL_PAYMENT_NEEDS_REFUND' => [
            'Kiosk card terminal payment needs a refund',
            'Refund the payment from the card terminal.',
        ],
        'KIOSK_TERMINAL_REFUND_NOT_FLAGGED' => [
            'Kiosk card terminal refund was not marked',
            'Check the order and refund the payment from the card terminal if needed.',
        ],
    ];

    /** @return list<string> */
    public static function recipients(): array
    {
        $emails = array_map('trim', explode(',', (string) Setting::get(self::RECIPIENTS_SETTING, '')));

        return array_values(array_unique(array_filter(
            $emails,
            fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        )));
    }

    /**
     * The mail lines for a log context: allowed fields only.
     *
     * @return array<string, string>
     */
    public static function details(array $context): array
    {
        $lines = [];

        foreach (self::ID_FIELDS as $field => $label) {
            $value = $context[$field] ?? null;
            $value = is_array($value)
                ? implode(', ', array_filter($value, 'is_int'))
                : (is_scalar($value) ? substr((string) $value, 0, 100) : '');
            if ($value !== '') {
                $lines[$label] = $value;
            }
        }
        foreach (self::EGP_FIELDS as $field => $label) {
            if (is_numeric($context[$field] ?? null)) {
                $lines[$label] = number_format((float) $context[$field], 2) . ' EGP';
            }
        }
        foreach (self::PIASTER_FIELDS as $field => $label) {
            if (is_numeric($context[$field] ?? null)) {
                $lines[$label] = number_format($context[$field] / 100, 2) . ' EGP';
            }
        }

        return $lines;
    }

    /** Same key = same incident, mailed once. */
    public static function repeatKey(string $code, array $context): string
    {
        $key = self::CODES[$code][2] ?? $code;

        foreach (self::REFERENCE_FIELDS as $field) {
            if (is_scalar($context[$field] ?? null)) {
                return $key . ':' . $field . ':' . $context[$field];
            }
        }

        return $key;
    }
}
