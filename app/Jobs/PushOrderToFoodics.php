<?php

namespace App\Jobs;

use App\Core\Models\Customer;
use App\Core\Models\FoodicsModifierOption;
use App\Core\Models\Order;
use App\Core\Models\Product;
use App\Integrations\Foodics\Exceptions\FoodicsForbiddenException;
use App\Integrations\Foodics\Exceptions\FoodicsNotFoundException;
use App\Integrations\Foodics\Exceptions\FoodicsUnauthorizedException;
use App\Integrations\Foodics\Exceptions\FoodicsValidationException;
use App\Integrations\Foodics\Services\FoodicsClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pushes a freshly-created Kippis order to Foodics POS.
 *
 * Triggered by [[push-order-to-foodics-listener]] in response to OrderCreated.
 * Idempotent — exits early if already pushed. Skipped only when the store has
 * no Foodics branch mapping. Kiosk orders (which may carry a legacy pos_code
 * handoff for counter cash) push to Foodics like any other order.
 */
class PushOrderToFoodics implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Most of the kiosk's inline time budget the customer sync may use. */
    private const INLINE_CUSTOMER_SYNC_SECONDS = 3.0;

    /** Retry up to 5 times across ~45 minutes for transient failures. */
    public int $tries = 5;

    public function __construct(public int $orderId)
    {
        // Own queue, drained before everything else by the scheduled worker
        // (routes/console.php). On the shared default queue a branch order
        // waited behind notifications, wallet pushes and analytics jobs.
        $this->onQueue('foodics');
    }

    /**
     * Backoff in seconds. A customer is standing at the counter: the first
     * retries must be quick, or one transient Foodics blip delays the order
     * by ~15 minutes (the old 30/60/180/600 ladder).
     */
    public function backoff(): array
    {
        return [10, 20, 45, 120, 300];
    }

    public function handle(FoodicsClient $client): void
    {
        // Atomic guard. Without this, two concurrent dispatches for the
        // same order both read foodics_order_id=null, both POST, both
        // succeed → Foodics ends up with two orders. We saw it happen
        // every order (refs 35942+35943, 35916+35917, etc.) — root cause
        // is a duplicate listener registration. The lock makes the race
        // unwinnable. block(0) returns null if another worker holds it.
        $lock = Cache::lock('foodics_push:' . $this->orderId, 120);
        if (! $lock->get()) {
            Log::info('FOODICS_PUSH_SKIPPED_LOCKED', ['order_id' => $this->orderId]);
            return;
        }

        try {
            $this->pushUnderLock($client);
        } finally {
            $lock->release();
        }
    }

    private function pushUnderLock(FoodicsClient $client): void
    {
        $order = Order::with(['store', 'customer', 'paymentMethod'])->find($this->orderId);

        if (! $order) {
            Log::warning('FOODICS_PUSH_SKIPPED_MISSING_ORDER', ['order_id' => $this->orderId]);
            return;
        }

        if ($order->foodics_order_id !== null) {
            Log::info('FOODICS_PUSH_SKIPPED_ALREADY_PUSHED', [
                'order_id' => $order->id,
                'foodics_order_id' => $order->foodics_order_id,
            ]);
            return;
        }

        $branchId = $order->store?->foodics_branch_id;
        if (! $branchId) {
            Log::warning('FOODICS_PUSH_SKIPPED_NO_BRANCH', [
                'order_id' => $order->id,
                'store_id' => $order->store_id,
            ]);
            return;
        }

        // Lazy customer sync: create a Foodics customer record on first push
        // for this customer so subsequent orders attach to the same profile.
        // Non-fatal: if Foodics rejects, the order still pushes without it.
        if ($order->customer && ! $order->customer->foodics_customer_id) {
            // Inside a kiosk checkout it gets only part of the time budget,
            // so a slow customer sync can't cost the order its push.
            $this->lazyCreateFoodicsCustomer(
                $client->withShareOfDeadline(self::INLINE_CUSTOMER_SYNC_SECONDS),
                $order->customer
            );
            $order->refresh();
        }

        $payload = $this->mapToFoodicsPayload($order, $branchId);

        if (empty($payload['products'])) {
            Log::warning('FOODICS_PUSH_SKIPPED_NO_MAPPABLE_PRODUCTS', [
                'order_id' => $order->id,
            ]);
            return;
        }

        $endpoint = config('foodics.endpoints.orders', 'v5/orders');

        try {
            $response = $client->post($endpoint, $payload);
        } catch (FoodicsValidationException $e) {
            // Permanent: bad payload. Don't retry; surface in failed_jobs only
            // after exhausting tries would be wasteful — fail fast.
            Log::error('FOODICS_PUSH_VALIDATION_FAILED', [
                'order_id' => $order->id,
                'message' => $e->getMessage(),
                'errors' => $e->errors,
                'payload' => $payload,
            ]);
            $this->fail($e);
            return;
        } catch (FoodicsUnauthorizedException | FoodicsForbiddenException | FoodicsNotFoundException $e) {
            // Permanent: bad token or wrong endpoint. Don't retry.
            Log::error('FOODICS_PUSH_AUTH_OR_ROUTE_FAILED', [
                'order_id' => $order->id,
                'error_class' => $e::class,
                'message' => $e->getMessage(),
            ]);
            $this->fail($e);
            return;
        }
        // Connection/timeout/rate-limit/5xx exceptions propagate naturally and
        // trigger queue retry per $tries + backoff().

        if (! $response->ok || ! is_array($response->data)) {
            Log::error('FOODICS_PUSH_FAILED_RESPONSE', [
                'order_id' => $order->id,
                'status' => $response->status_code,
                'error' => $response->error,
            ]);
            // Treat as transient — let the queue retry.
            throw new \RuntimeException(
                'Foodics order push returned non-OK response (status ' . $response->status_code . ')'
            );
        }

        $foodicsOrderId = $this->extractFoodicsOrderId($response->data);
        $foodicsReference = $this->extractFoodicsReference($response->data);

        $order->update([
            'foodics_order_id' => $foodicsOrderId,
            'foodics_reference' => $foodicsReference,
            'foodics_pushed_at' => now(),
        ]);

        Log::info('FOODICS_PUSH_SUCCESS', [
            'order_id' => $order->id,
            'foodics_order_id' => $foodicsOrderId,
            'foodics_reference' => $foodicsReference,
        ]);
    }

    /**
     * Final-failure hook — called after $tries are exhausted.
     */
    public function failed(\Throwable $e): void
    {
        Log::error('FOODICS_PUSH_FAILED', [
            'order_id' => $this->orderId,
            'message' => $e->getMessage(),
        ]);
    }

    /**
     * Customer note for the kitchen ticket. Kippis accepts 1000 characters;
     * Foodics documents no limit, and a rejected note would lose the whole
     * order, so cut at 255 and say so. The order keeps the full note.
     */
    private static function kitchenNote(mixed $note): ?string
    {
        $note = is_string($note) ? trim($note) : '';
        if ($note === '') {
            return null;
        }

        return Str::length($note) <= 255 ? $note : Str::substr($note, 0, 240) . '... [NOTE CUT]';
    }

    /**
     * Build the JSON body Foodics expects for POST /v5/orders.
     * Field names follow Foodics v5 documented conventions; the single
     * mapping site keeps it easy to adjust when the API surface drifts.
     */
    private function mapToFoodicsPayload(Order $order, string $branchId): array
    {
        $items = is_array($order->items_snapshot) ? $order->items_snapshot : [];

        // Backfill required modifier groups for cart lines that were added
        // before the Flutter required-options gate landed. Without this,
        // Foodics rejects with "Required modifier options are missing" on
        // any product where the customer didn't customize through the
        // detail screen.
        $this->fillRequiredModifierDefaults($items);

        $foodicsProductIds = $this->resolveProductFoodicsIds($items);
        $foodicsOptions = $this->resolveFoodicsOptions($items);

        $products = [];
        foreach ($items as $line) {
            $kippisProductId = $line['product_id'] ?? null;
            if (! $kippisProductId || ! isset($foodicsProductIds[$kippisProductId])) {
                Log::warning('FOODICS_PUSH_UNMAPPED_PRODUCT', [
                    'order_id' => $order->id,
                    'kippis_product_id' => $kippisProductId,
                ]);
                continue;
            }

            $options = $this->buildLineModifiers($order, $line, $foodicsOptions);

            // Foodics prices the product base and each option separately, then
            // sums them. Our line `price` is base + option prices combined, so we
            // back out the option total to recover the base unit_price — otherwise
            // Foodics adds the options on top and the order total no longer
            // reconciles (rejected with a generic "id: Invalid payload").
            $optionsTotal = array_sum(array_map(
                static fn (array $opt): float => ((float) ($opt['unit_price'] ?? 0)) * ((int) ($opt['quantity'] ?? 1)),
                $options
            ));
            $unitPrice = round((float) ($line['price'] ?? 0) - $optionsTotal, 2);

            $products[] = [
                'product_id' => $foodicsProductIds[$kippisProductId],
                'quantity' => (int) ($line['quantity'] ?? 1),
                'unit_price' => max(0.0, $unitPrice),
                'options' => $options,
                // `kitchen_notes` is the product-line field in the v5 Postman
                // collection; lines have no `notes` field.
                'kitchen_notes' => self::kitchenNote($line['note'] ?? null),
            ];
        }

        // Surface the pickup code on the printed receipt, not the kitchen
        // ticket — kitchen staff already see the Foodics check number;
        // customer-facing receipts carry the Kippis pickup code so the
        // counter can page customers by it. Field name is `customer_notes`
        // per the v5 Postman collection's POST /orders schema.
        $payload = [
            'branch_id' => $branchId,
            'type' => 2, // 2 = Takeaway in Foodics v5 order type enum (1=DineIn,2=Takeaway,3=Delivery,4=DriveThru)
            'customer_notes' => ($order->pickup_code
                ? 'Pickup #' . $order->pickup_code
                : 'Kippis #' . $order->id)
                . ' | Payment: ' . self::paymentLabel($order),
            'products' => $products,
            // Pre-discount, to match the product lines above: each line
            // carries its full undiscounted unit_price, and `discount_amount`
            // below tells Foodics what to take off. Sending the post-discount
            // total here instead made the payload self-contradictory —
            // Foodics computed lines-minus-discount but was handed a `total`
            // that already had the discount applied, and settled the
            // difference as change on the receipt (a 25.00 item with a 3.75
            // discount printed as 25.00 paid + 3.75 change).
            'total' => (float) $order->subtotal,
        ];

        // Foodics v5 rejects orders that carry `discount_amount` without a
        // matching `discount_type` (1=Value, 2=Percentage). Kippis stores
        // discounts as EGP amounts (promo evaluator returns the resolved
        // value), so we always send type 1 when there's a discount and omit
        // both fields entirely when there isn't — Foodics treats the absence
        // as "no discount".
        $discount = (float) ($order->discount ?? 0);
        if ($discount > 0) {
            $payload['discount_amount'] = $discount;
            $payload['discount_type']   = 1;
        }

        // Guard the invariant the bug above violated: whatever we send must
        // reconcile as total - discount = the amount the customer actually
        // paid. If it does not, the receipt will misreport the payment, so
        // log loudly rather than let it print wrong.
        $reconciled = round((float) $payload['total'] - $discount, 2);
        if (abs($reconciled - round((float) $order->total, 2)) > 0.01) {
            Log::error('FOODICS_PUSH_TOTAL_MISMATCH', [
                'order_id' => $order->id,
                'payload_total' => $payload['total'],
                'discount' => $discount,
                'reconciles_to' => $reconciled,
                'order_total' => (float) $order->total,
            ]);
        }

        $payments = self::foodicsPayments($order);
        if ($payments !== []) {
            $payload['payments'] = $payments;
        }

        if ($order->customer) {
            if ($order->customer->foodics_customer_id) {
                $payload['customer_id'] = $order->customer->foodics_customer_id;
            } elseif ($order->platform !== \App\Support\ClientPlatform::KIOSK) {
                // Fallback when lazy sync didn't land a foodics_customer_id —
                // ship the contact info inline so the branch still has it.
                // Not for the kiosk: the customer is at the counter, and
                // Foodics refusing the contact would refuse the order.
                $payload['customer'] = array_merge([
                    'name' => $order->customer->name,
                    'email' => $order->customer->email,
                ], self::foodicsPhoneFields($order->customer->phone, $order->customer->country_code));
            }
        }

        return $payload;
    }

    /**
     * How the customer paid, as staff should read it on the POS receipt.
     * Cash orders are not paid yet — the counter collects on pickup. Neither
     * are kiosk orders: there "card" is what the customer will pay with at the
     * cashier, so it must never read as paid.
     */
    public static function paymentLabel(Order $order): string
    {
        $code = (string) ($order->paymentMethod?->code ?? $order->payment_method ?? '');

        // A member's points or gift can cover a kiosk order in full (KIP-51).
        if (self::paidAtCounter($order) && $order->customer_id && (float) $order->total <= 0) {
            return 'NOTHING TO COLLECT - covered by points/gift';
        }

        if ($code !== '' && $code !== 'cash' && self::paidAtCounter($order)) {
            return 'CARD (Visa/Mastercard) - collect at counter';
        }

        return match ($code) {
            'cash'      => 'CASH - collect at counter',
            'card'      => 'PAID ONLINE - Card (Visa/Mastercard)',
            'apple_pay' => 'PAID ONLINE - Apple Pay',
            ''          => 'Unknown',
            default     => 'PAID ONLINE - ' . ($order->paymentMethod?->name ?? $code),
        };
    }

    /** Kiosk orders are always paid at the cashier, whatever the method. */
    private static function paidAtCounter(Order $order): bool
    {
        return $order->platform === \App\Support\ClientPlatform::KIOSK;
    }

    /**
     * Register the app payment on the Foodics order so the POS shows the
     * tender type (Card / Apple Pay) and the amount as paid. Only for
     * online payments — a cash order or a kiosk order is unpaid until the
     * counter takes the money. Needs the matching Foodics payment method id in the payment
     * method's configuration (Dashboard -> Payment Methods) and
     * FOODICS_SEND_PAYMENTS=true; otherwise nothing is sent and the order
     * still carries the payment label in customer_notes.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function foodicsPayments(Order $order): array
    {
        if (! config('foodics.send_payments', false)) {
            return [];
        }

        $method = $order->paymentMethod;
        $code = (string) ($method?->code ?? $order->payment_method ?? '');
        $amount = round((float) $order->total, 2);

        if ($code === '' || $code === 'cash' || $amount <= 0 || self::paidAtCounter($order)) {
            return [];
        }

        $foodicsMethodId = trim((string) ($method?->configuration['foodics_payment_method_id'] ?? ''));
        if ($foodicsMethodId === '') {
            Log::warning('FOODICS_PUSH_NO_PAYMENT_METHOD_MAPPING', [
                'order_id' => $order->id,
                'payment_method' => $code,
            ]);
            return [];
        }

        return [[
            'payment_method_id' => $foodicsMethodId,
            'amount' => $amount,
            'tendered' => $amount,
            'tips' => 0,
        ]];
    }

    /**
     * Foodics v5 wants the phone split into `dial_code` (int, no "+") and a
     * national `phone` with no trunk "0" — e.g. +20 / "01001234567" becomes
     * dial_code 20, phone "1001234567". Sending only `phone` was rejected
     * with 422 "dial_code is required", so app customers never got linked
     * to a Foodics customer. Defaults to Egypt (+20) when the customer has
     * no country_code. Returns [] when there's no usable phone.
     *
     * @return array{dial_code?: int, phone?: string}
     */
    public static function foodicsPhoneFields(?string $phone, ?string $countryCode): array
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if ($digits === '') {
            return [];
        }

        $dial = preg_replace('/\D+/', '', (string) $countryCode);
        if ($dial === '') {
            $dial = '20';
        }

        // Strip an international prefix the customer may have typed into the
        // phone field itself ("0020…", "20…" when that leaves a full number).
        if (str_starts_with($digits, '00' . $dial)) {
            $digits = substr($digits, 2 + strlen($dial));
        } elseif (str_starts_with($digits, $dial) && strlen($digits) - strlen($dial) >= 9) {
            $digits = substr($digits, strlen($dial));
        }

        // National trunk prefix.
        $digits = ltrim($digits, '0');

        return $digits === '' ? [] : ['dial_code' => (int) $dial, 'phone' => $digits];
    }

    /**
     * Create the customer on Foodics so we can reference them by id on future
     * orders. Best-effort: any failure is logged and ignored — the order push
     * still proceeds with inline customer info.
     */
    private function lazyCreateFoodicsCustomer(FoodicsClient $client, Customer $customer): void
    {
        $endpoint = config('foodics.endpoints.customers', 'v5/customers');

        try {
            $response = $client->post($endpoint, array_merge([
                'name'  => $customer->name,
                'email' => $customer->email,
            ], self::foodicsPhoneFields($customer->phone, $customer->country_code)));
        } catch (\Throwable $e) {
            Log::warning('FOODICS_CUSTOMER_CREATE_FAILED', [
                'customer_id' => $customer->id,
                'error_class' => $e::class,
                'message' => $e->getMessage(),
            ]);
            return;
        }

        if (! $response->ok || ! is_array($response->data)) {
            Log::warning('FOODICS_CUSTOMER_CREATE_NON_OK', [
                'customer_id' => $customer->id,
                'status' => $response->status_code,
            ]);
            return;
        }

        $data = is_array($response->data['data'] ?? null) ? $response->data['data'] : $response->data;
        $foodicsCustomerId = $data['id'] ?? null;

        if ($foodicsCustomerId !== null) {
            try {
                $customer->update(['foodics_customer_id' => (string) $foodicsCustomerId]);
            } catch (\Throwable $e) {
                Log::warning('FOODICS_CUSTOMER_SAVE_FAILED', [
                    'customer_id' => $customer->id,
                    'error_class' => $e::class,
                ]);
                return;
            }
            Log::info('FOODICS_CUSTOMER_CREATED', [
                'customer_id' => $customer->id,
                'foodics_customer_id' => $foodicsCustomerId,
            ]);
        }
    }

    /**
     * Bulk-resolve Kippis product ids → Foodics product ids.
     * Returns [kippis_id => foodics_id] for products that have a foodics_id set.
     */
    private function resolveProductFoodicsIds(array $items): array
    {
        $kippisIds = collect($items)
            ->pluck('product_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($kippisIds)) {
            return [];
        }

        return Product::query()
            ->whereIn('id', $kippisIds)
            ->whereNotNull('foodics_id')
            ->pluck('foodics_id', 'id')
            ->all();
    }

    /**
     * Bulk-resolve Kippis modifier-option ids → Foodics option id + price.
     * Selected options for both customized products and built mixes live in
     * each line's configuration.foodics_option_ids as Kippis option ids.
     * Also collects the [foodics_default_option_ids] bucket populated by
     * [fillRequiredModifierDefaults] so retroactive defaults resolve too.
     * Returns [kippis_option_id => ['foodics_id' => string, 'price' => float]].
     */
    private function resolveFoodicsOptions(array $items): array
    {
        $ids = [];
        foreach ($items as $line) {
            $cfg = $line['configuration'] ?? null;
            if (! is_array($cfg)) continue;
            foreach (['foodics_option_ids', 'foodics_default_option_ids'] as $bucket) {
                if (! empty($cfg[$bucket]) && is_array($cfg[$bucket])) {
                    foreach ($cfg[$bucket] as $id) {
                        $ids[] = (int) $id;
                    }
                }
            }
        }

        if (empty($ids)) {
            return [];
        }

        return FoodicsModifierOption::query()
            ->whereIn('id', array_values(array_unique($ids)))
            ->whereNotNull('foodics_id')
            ->get(['id', 'foodics_id', 'price'])
            ->mapWithKeys(fn ($o): array => [
                $o->id => ['foodics_id' => $o->foodics_id, 'price' => (float) $o->price],
            ])
            ->all();
    }

    /**
     * Ensure every required Foodics modifier group on each cart line has at
     * least its minimum number of options selected. Skipped groups get
     * populated from `pivot.default_option_ids` (the Foodics-declared
     * defaults), then from the first active options in sort order as a
     * final fallback. Injected ids live in a separate
     * `configuration.foodics_default_option_ids` bucket so the line's
     * `price` snapshot stays the source of truth — those defaults emit at
     * `unit_price = 0` (the customer wasn't charged for them) and the
     * Foodics-side total reconciles without re-pricing the order.
     *
     * Mutates [$items] in place.
     */
    private function fillRequiredModifierDefaults(array &$items): void
    {
        $productIds = collect($items)->pluck('product_id')->filter()->unique()->all();
        if (empty($productIds)) {
            return;
        }

        $products = Product::query()
            ->whereIn('id', $productIds)
            ->with(['foodicsModifiers.activeOptions'])
            ->get()
            ->keyBy('id');

        foreach ($items as $idx => $line) {
            $kippisProductId = $line['product_id'] ?? null;
            if (! $kippisProductId) continue;
            $product = $products->get($kippisProductId);
            if (! $product) continue;

            $cfg = is_array($line['configuration'] ?? null) ? $line['configuration'] : [];
            $alreadySelected = array_map(
                'intval',
                (array) ($cfg['foodics_option_ids'] ?? []),
            );
            $defaults = array_map(
                'intval',
                (array) ($cfg['foodics_default_option_ids'] ?? []),
            );

            foreach ($product->foodicsModifiers as $group) {
                $min = (int) ($group->pivot->minimum_options ?? 0);
                if ($min <= 0) continue;

                $sellable = $group->sellableOptions();
                $groupOptionIds = $sellable->pluck('id')->all();
                $alreadyInGroup = array_intersect(
                    array_merge($alreadySelected, $defaults),
                    $groupOptionIds,
                );
                if (count($alreadyInGroup) >= $min) continue;

                $needed = $min - count($alreadyInGroup);
                $added = 0;

                // 1) Prefer Foodics-declared defaults (UUIDs on the pivot).
                $pivotDefaults = $group->pivot->default_option_ids;
                if (is_string($pivotDefaults)) {
                    $pivotDefaults = json_decode($pivotDefaults, true) ?? [];
                }
                if (is_array($pivotDefaults) && ! empty($pivotDefaults)) {
                    $kippisIdsForDefaults = $sellable
                        ->whereIn('foodics_id', $pivotDefaults)
                        ->pluck('id')
                        ->all();
                    foreach ($kippisIdsForDefaults as $kid) {
                        if (in_array($kid, $defaults, true) || in_array($kid, $alreadySelected, true)) continue;
                        $defaults[] = (int) $kid;
                        $added++;
                        if ($added >= $needed) break;
                    }
                }

                // 2) Fallback: first active options in sort order.
                if ($added < $needed) {
                    foreach ($sellable as $opt) {
                        if (in_array($opt->id, $defaults, true) || in_array($opt->id, $alreadySelected, true)) continue;
                        $defaults[] = (int) $opt->id;
                        $added++;
                        if ($added >= $needed) break;
                    }
                }

                if ($added > 0) {
                    Log::info('FOODICS_PUSH_FILLED_REQUIRED_DEFAULTS', [
                        'kippis_product_id' => $kippisProductId,
                        'foodics_modifier_id' => $group->id,
                        'minimum' => $min,
                        'added' => $added,
                    ]);
                }
            }

            if (! empty($defaults)) {
                $cfg['foodics_default_option_ids'] = array_values(array_unique($defaults));
                $items[$idx]['configuration'] = $cfg;
            }
        }
    }

    /**
     * Build the Foodics options array for one order line. Combines any legacy
     * `modifiers` snapshot shape with the selected Foodics options stored in
     * `configuration.foodics_option_ids` (translated to Foodics option ids).
     * Each option carries its own unit_price so Foodics reconciles the total.
     *
     * @param  array<int, array{foodics_id: string, price: float}>  $foodicsOptions
     */
    private function buildLineModifiers(Order $order, array $line, array $foodicsOptions): array
    {
        $modifiers = $this->mapModifiers($line['modifiers'] ?? null);

        $cfg = $line['configuration'] ?? null;
        if (is_array($cfg) && ! empty($cfg['foodics_option_ids']) && is_array($cfg['foodics_option_ids'])) {
            foreach ($cfg['foodics_option_ids'] as $kippisOptionId) {
                $option = $foodicsOptions[(int) $kippisOptionId] ?? null;
                if ($option !== null) {
                    $modifiers[] = [
                        'modifier_option_id' => $option['foodics_id'],
                        'quantity' => 1,
                        'unit_price' => $option['price'],
                    ];
                } else {
                    Log::warning('FOODICS_PUSH_UNMAPPED_OPTION', [
                        'order_id' => $order->id,
                        'kippis_option_id' => $kippisOptionId,
                    ]);
                }
            }
        }

        // Retroactive defaults injected by [fillRequiredModifierDefaults]
        // for cart lines that predate the Flutter required-options gate.
        // Emitted at unit_price = 0 because the customer wasn't charged
        // for them — the line's `price` snapshot already represents the
        // amount paid, so adding any non-zero unit_price here would break
        // the Foodics-side total reconciliation.
        if (is_array($cfg) && ! empty($cfg['foodics_default_option_ids']) && is_array($cfg['foodics_default_option_ids'])) {
            foreach ($cfg['foodics_default_option_ids'] as $kippisOptionId) {
                $option = $foodicsOptions[(int) $kippisOptionId] ?? null;
                if ($option === null) continue;
                $modifiers[] = [
                    'modifier_option_id' => $option['foodics_id'],
                    'quantity' => 1,
                    'unit_price' => 0.0,
                ];
            }
        }

        return $modifiers;
    }

    /**
     * Snapshot modifiers come in various shapes (per cart item). Best-effort
     * pass the option ids through; Foodics ignores unknown fields per v5 docs.
     */
    private function mapModifiers(mixed $modifiers): array
    {
        if (! is_array($modifiers)) {
            return [];
        }

        $out = [];
        foreach ($modifiers as $modifier) {
            if (! is_array($modifier)) {
                continue;
            }
            $options = $modifier['options'] ?? $modifier['selected'] ?? [];
            if (! is_array($options)) {
                continue;
            }
            foreach ($options as $opt) {
                $foodicsOptionId = is_array($opt)
                    ? ($opt['foodics_id'] ?? $opt['id'] ?? null)
                    : $opt;
                if ($foodicsOptionId !== null) {
                    $out[] = ['modifier_option_id' => $foodicsOptionId, 'quantity' => 1];
                }
            }
        }
        return $out;
    }

    /**
     * Foodics v5 wraps single-resource responses as {data: {id: ...}}.
     * Tolerate either nested or flat for safety.
     */
    private function extractFoodicsOrderId(array $data): ?string
    {
        if (isset($data['data']) && is_array($data['data']) && isset($data['data']['id'])) {
            return (string) $data['data']['id'];
        }
        return isset($data['id']) ? (string) $data['id'] : null;
    }

    /**
     * Pull the human-readable check number Foodics assigns to the order —
     * what kitchen staff actually look at on the POS, and what the kiosk
     * receipt prints as "Check #…". Prefer `check_number`, fall back to
     * `number` (some Foodics order shapes use that key instead), and as a
     * last resort the per-branch `reference` so we always surface something
     * useful even if the field names drift across API versions.
     */
    private function extractFoodicsReference(array $data): ?string
    {
        $body = (isset($data['data']) && is_array($data['data'])) ? $data['data'] : $data;
        foreach (['check_number', 'number', 'reference'] as $key) {
            if (isset($body[$key]) && $body[$key] !== '' && $body[$key] !== null) {
                return (string) $body[$key];
            }
        }
        return null;
    }
}
