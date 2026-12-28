<?php

namespace App\Services\Loyalty;

use App\Core\Models\LoyaltyTransaction;
use App\Core\Models\LoyaltyWallet;
use App\Core\Models\Order;
use App\Core\Models\Setting;
use Illuminate\Support\Facades\DB;

/**
 * Gives back the points a customer spent as a discount on an order that
 * never went through (cancelled or voided before completion).
 */
class OrderPointsReturn
{
    /** Ledger reference_type written when an order spends points. */
    public const REF_SPENT = 'order_points_discount';

    /**
     * Its own reference_type: one such row per order is what makes the
     * return happen once, and RefundService only counts 'order' rows, so it
     * never takes these points for earned ones.
     */
    public const REF_RETURNED = 'order_points_return';

    public function __construct(private PointsExpiry $expiry) {}

    /** @return int points credited (0 when nothing was spent or it was already returned) */
    public function returnFor(Order $order): int
    {
        if (! $order->customer_id) {
            return 0;
        }

        return DB::transaction(function () use ($order) {
            // The wallet lock makes two simultaneous cancels take turns.
            $wallet = LoyaltyWallet::query()->where('customer_id', $order->customer_id)->lockForUpdate()->first();
            if (! $wallet) {
                return 0;
            }

            $rows = LoyaltyTransaction::query()
                ->where('wallet_id', $wallet->id)
                ->where('reference_id', $order->id)
                ->whereIn('reference_type', [self::REF_SPENT, self::REF_RETURNED])
                ->lockForUpdate()
                ->get(['id', 'points', 'reference_type']);
            if ($rows->contains('reference_type', self::REF_RETURNED)) {
                return 0;
            }

            // Points spent before a loyalty:rescale are in the old scale;
            // round up, as the rescale did with the balance.
            $windowStart = $this->expiry->windowStart($wallet);
            $factor = max(1, (int) Setting::get('loyalty.rescaled_factor', 1));
            $old = (int) -$rows->where('id', '<=', $windowStart)->sum('points');
            $new = (int) -$rows->where('id', '>', $windowStart)->sum('points');
            $points = (int) ceil(max(0, $old) / $factor) + max(0, $new);
            if ($points <= 0) {
                return 0;
            }

            // 'adjusted' = no expiry date. Which earn lots paid for the order
            // is not recorded, and points handed back must not expire early.
            $wallet->addPoints(
                $points,
                LoyaltyTransaction::TYPE_ADJUSTED,
                "Points returned from cancelled order #{$order->id}",
                self::REF_RETURNED,
                $order->id,
            );

            return $points;
        });
    }
}
