<?php

namespace App\Services\Kiosk;

use App\Core\Models\Order;
use App\Integrations\Foodics\Services\FoodicsClient;
use App\Jobs\PushOrderToFoodics;
use Illuminate\Support\Facades\Log;

/** The Foodics push a kiosk request makes itself, to have the check number for the receipt. */
class KioskFoodicsPush
{
    /** Delay before the safety-net queued push after an inline fallback. */
    private const FALLBACK_PUSH_DELAY_SECONDS = 30;

    /**
     * Run the Foodics push job synchronously so the response carries the
     * Foodics reference — but only if it can go right now. The client is
     * in fail-fast mode: no waiting on the shared rate limiter, no 429/503
     * retry sleeps, and the whole push (every HTTP call in it) is capped at
     * foodics.kiosk_inline_timeout seconds (default 8). Anything slower is
     * left to the queue so the kiosk (30s HTTP timeout) always gets its
     * answer and the customer doesn't retry into a duplicate order.
     */
    public function pushInline(Order $order): void
    {
        $budget = (float) config('foodics.kiosk_inline_timeout', 8);

        try {
            $client = app(FoodicsClient::class)->withDeadline($budget);
            (new PushOrderToFoodics($order->id))->handle($client);
        } catch (\Throwable $e) {
            Log::warning('FOODICS_PUSH_INLINE_FAILED_FALLBACK_QUEUED', [
                'order_id' => $order->id,
                'error_class' => $e::class,
                'error' => $e->getMessage(),
            ]);

            // The OrderCreated listener already queued a PushOrderToFoodics
            // job, but a worker that picked it up while we held the push
            // lock skipped it (FOODICS_PUSH_SKIPPED_LOCKED) and won't retry.
            // Queue one more as a safety net. The job is idempotent: it exits
            // if the order already has a foodics_order_id, and the lock stops
            // two copies pushing at once.
            try {
                PushOrderToFoodics::dispatch($order->id)
                    ->delay(now()->addSeconds(self::FALLBACK_PUSH_DELAY_SECONDS));
            } catch (\Throwable $dispatchError) {
                Log::error('FOODICS_PUSH_FALLBACK_DISPATCH_FAILED', [
                    'order_id' => $order->id,
                    'error' => $dispatchError->getMessage(),
                ]);
            }
        }
    }
}
