<?php

namespace App\Services\Kiosk;

use App\Core\Models\Cart;
use App\Core\Models\CartItem;
use App\Core\Models\Customer;
use App\Core\Models\CustomerRedeemWallet;
use App\Core\Models\LoyaltyWallet;
use App\Core\Models\Order;
use App\Core\Models\Product;
use App\Core\Models\PromoCode;
use App\Core\Models\PromoCodeUsage;
use App\Core\Models\RedeemItem;
use App\Core\Models\Setting;
use App\Core\Models\Store;
use App\Core\Repositories\OrderRepository;
use App\Events\OrderCreated;
use App\Http\Exceptions\ApiException;
use App\Services\Loyalty\OrderPointsReturn;
use App\Services\Loyalty\PointsEarning;
use App\Services\RedeemService;
use App\Services\Rewards\RewardValueCalculator;
use App\Support\ClientPlatform;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * KIP-51: a customer scans their app QR at the kiosk, spends points and/or
 * one gift on the order, and earns points on it.
 *
 * price() is the only place a member order is priced; the quote and the
 * checkout both go through it, so what was shown is what is charged.
 *
 * The QR token is a bearer secret: it must never reach a log line or an
 * error message.
 */
class KioskMemberService
{
    public const GIFT_REDEEM_ITEM = 'redeem_item';

    public const GIFT_WALLET = 'wallet';

    public const GIFT_KINDS = [self::GIFT_REDEEM_ITEM, self::GIFT_WALLET];

    public function __construct(
        private OrderRepository $orders,
        private RedeemService $redeem,
        private RewardValueCalculator $rewardValue,
        private PointsEarning $earning,
    ) {}

    /** @throws ApiException WALLET_NOT_FOUND */
    public function walletForQr(#[\SensitiveParameter] string $qr): LoyaltyWallet
    {
        try {
            $wallet = LoyaltyWallet::query()->where('qr_token', $qr)->with('customer')->first();
        } catch (\Throwable $e) {
            // A database error message carries the bound token: drop it.
            throw new \RuntimeException('Kiosk member lookup failed: ' . $e::class);
        }

        // A deleted account has no customer any more.
        if (! $wallet?->customer) {
            throw new ApiException('WALLET_NOT_FOUND', 'wallet_not_found', 404);
        }

        return $wallet;
    }

    /** @return array<string, mixed> the scan response; no personal data beyond the first name */
    public function scan(LoyaltyWallet $wallet, Store $store): array
    {
        $customer = $wallet->customer;
        $lastOrderId = Order::query()
            ->where('customer_id', $customer->id)
            ->where('store_id', $store->id)
            ->where('status', 'completed')
            ->latest()
            ->value('id');

        return [
            'first_name' => (string) (preg_split('/\s+/u', trim((string) $customer->name))[0] ?? ''),
            'points' => (int) $wallet->points,
            'redemption_enabled' => $this->redemptionEnabled(),
            'points_to_egp_rate' => $this->rate(),
            'max_points_per_order' => $this->maxPerOrder(),
            'gifts' => $this->gifts($wallet, $store),
            'has_last_order' => $lastOrderId !== null,
            // For POST /kiosk/reorder/confirm, so the kiosk needs no GET with the QR in it.
            'last_order_id' => $lastOrderId,
        ];
    }

    /**
     * Price the basket for this member. Writes nothing.
     *
     * @param  array{kind: string, id: int}|null  $gift
     * @return array<string, mixed>
     */
    public function quote(LoyaltyWallet $wallet, Store $store, array $items, ?string $promoCode, int $points, ?array $gift): array
    {
        $price = $this->price($wallet, $store, $items, $promoCode, $points, $gift, clampPoints: true);

        return [
            'subtotal' => $price['subtotal'],
            'gift_discount' => $price['gift_discount'],
            'promo_discount' => $price['promo_discount'],
            'points_used' => $price['points_used'],
            'points_discount' => $price['points_discount'],
            'points_cost' => $price['points_cost'],
            'discount' => $price['discount'],
            'total' => $price['total'],
            'max_points' => $price['max_points'],
            'points_to_earn' => $this->earning->calculate(new Order([
                'total' => $price['total'],
                'platform' => ClientPlatform::KIOSK,
            ]))['points'],
        ];
    }

    /**
     * Create the member's order: everything or nothing, in one transaction.
     *
     * When another request with the same idempotency key got there first,
     * its order is returned instead (wasRecentlyCreated is false).
     *
     * @param  array{kind: string, id: int}|null  $gift
     *
     * @throws ApiException
     */
    public function createOrder(
        LoyaltyWallet $wallet,
        Store $store,
        array $items,
        string $paymentMethodCode,
        ?string $promoCode,
        ?string $posCode,
        ?string $idempotencyKey,
        int $points,
        ?array $gift,
        float $expectedTotal,
    ): Order {
        // Retried on a deadlock: the app checkout locks some of these rows too.
        return DB::transaction(function () use (
            $wallet, $store, $items, $paymentMethodCode, $promoCode, $posCode, $idempotencyKey, $points, $gift, $expectedTotal
        ) {
            // Lock before the first plain read: MySQL fixes the transaction's
            // snapshot at that read, and one taken before the locks would show
            // the balance, caps and promo count as they were before a parallel
            // order. Same row order as OrderRepository::createFromCart (promo,
            // gift, wallet), then the redeem item as RedeemService::claim.
            if ($promoCode) {
                PromoCode::query()->where('code', strtoupper($promoCode))->lockForUpdate()->first();
            }
            if ($gift && $gift['kind'] === self::GIFT_WALLET) {
                CustomerRedeemWallet::query()->whereKey($gift['id'])->lockForUpdate()->first();
            }
            $wallet = LoyaltyWallet::query()->whereKey($wallet->id)->lockForUpdate()->firstOrFail();
            if ($gift && $gift['kind'] === self::GIFT_REDEEM_ITEM) {
                RedeemItem::query()->whereKey($gift['id'])->lockForUpdate()->first();
            }

            // A duplicate that waited on the locks finds the first order here,
            // before it can be refused for the points that order has spent.
            if ($idempotencyKey !== null) {
                $first = Order::where('store_id', $store->id)->where('idempotency_key', $idempotencyKey)->first();
                if ($first) {
                    return $first;
                }
            }

            $price = $this->price($wallet, $store, $items, $promoCode, $points, $gift, clampPoints: false);
            if (Money::toPiasters($price['total']) !== Money::toPiasters($expectedTotal)) {
                throw new ApiException('MEMBER_TOTAL_CHANGED', 'member_total_changed', 409);
            }

            $customer = $wallet->customer;
            $entry = $price['gift'];
            $claimed = $entry && ! $entry->exists;
            if ($claimed) {
                try {
                    $entry = $this->redeem->claimWithinTransaction($customer, $entry->redeemItem, $store->id);
                } catch (\DomainException) {
                    throw new ApiException('GIFT_UNAVAILABLE', 'gift_unavailable', 422);
                }
            }

            $promo = $price['promo'];
            $order = Order::create(array_merge(
                $this->orders->kioskOrderAttributes($store->id, $items, $price['lines'], $this->orders->kioskPaymentMethod($paymentMethodCode), $posCode, $idempotencyKey),
                [
                    'customer_id' => $customer->id,
                    'subtotal' => $price['subtotal'],
                    'discount' => $price['discount'],
                    'total' => $price['total'],
                    'wallet_item_id' => $entry?->id,
                    'wallet_discount' => $price['gift_discount'],
                    'promo_code_id' => $promo?->id,
                    'promo_discount' => $price['promo_discount'],
                    'points_used' => $price['points_used'],
                    'points_discount' => $price['points_discount'],
                ],
            ));

            if ($entry) {
                $entry->update([
                    'status' => CustomerRedeemWallet::STATUS_APPLIED,
                    'used_order_id' => $order->id,
                    'used_at' => now(),
                ] + ($claimed ? ['source_ref' => $this->claimRef($order)] : []));
            }

            if ($price['points_used'] > 0) {
                $wallet->deductPoints(
                    $price['points_used'],
                    'redeemed',
                    'Points used as discount on order #' . $order->id,
                    OrderPointsReturn::REF_SPENT,
                    $order->id,
                );
            }

            if ($promo) {
                PromoCodeUsage::create([
                    'promo_code_id' => $promo->id,
                    'customer_id' => $customer->id,
                    'order_id' => $order->id,
                    'discount_amount' => $price['promo_discount'],
                    'used_at' => now(),
                ]);
                $promo->increment('used_count');
            }

            DB::afterCommit(fn () => event(new OrderCreated($order)));

            return $order;
        }, 3);
    }

    /** The `member` block of the checkout response; the same on a replay. */
    public function orderSummary(Order $order): array
    {
        $gift = $order->walletItem;

        return [
            'points_used' => (int) $order->points_used,
            // Only a gift bought in this order cost points here, not one
            // that was already in the wallet.
            'gift_points' => $gift && $gift->source_ref === $this->claimRef($order) ? (int) $gift->points_spent : 0,
            'points_balance' => (int) LoyaltyWallet::where('customer_id', $order->customer_id)->value('points'),
        ];
    }

    private function claimRef(Order $order): string
    {
        return 'kiosk_order:' . $order->id;
    }

    /**
     * Gift first, promo on what is left, points on what is left after that.
     *
     * @param  bool  $clampPoints  quote: lower too many points to the most
     *                             that is useful; checkout: refuse them
     * @return array<string, mixed>
     */
    private function price(
        LoyaltyWallet $wallet,
        Store $store,
        array $items,
        ?string $promoCode,
        int $points,
        ?array $gift,
        bool $clampPoints,
    ): array {
        ['subtotal' => $subtotal, 'lines' => $lines] = $this->orders->priceKioskItems($items);

        $entry = null;
        $giftDiscount = 0.0;
        if ($gift) {
            $entry = $this->resolveGift($wallet, $store, $gift);
            $giftDiscount = $this->giftDiscount($entry, $lines, $subtotal);
        }
        // A gift already in the wallet was paid for when it was claimed.
        $pointsCost = $entry && ! $entry->exists ? (int) $entry->points_spent : 0;
        $balance = (int) $wallet->points - $pointsCost;
        if ($balance < 0) {
            throw new ApiException('INSUFFICIENT_POINTS', 'insufficient_points', 422);
        }

        $promo = $this->orders->resolveKioskPromo($promoCode, $subtotal);
        if ($promo && $this->promoUsedUp($promo, $wallet->customer_id)) {
            // Like any other dead code at the kiosk: no discount, no error.
            $promo = null;
        }
        $afterGift = round($subtotal - $giftDiscount, 2);
        $promoDiscount = $promo ? round(min($promo->calculateDiscount($afterGift), $afterGift), 2) : 0.0;
        $remaining = round($afterGift - $promoDiscount, 2);

        $enabled = $this->redemptionEnabled();
        $cap = $this->maxPerOrder();
        if (! $clampPoints && $points > 0) {
            if (! $enabled) {
                throw new ApiException('REDEMPTION_DISABLED', 'redemption_disabled', 422);
            }
            if ($points > $balance) {
                throw new ApiException('INSUFFICIENT_POINTS', 'insufficient_points', 422);
            }
            if ($cap > 0 && $points > $cap) {
                throw new ApiException('POINTS_CAP_EXCEEDED', 'points_cap_exceeded', 422);
            }
        }

        $spendable = $enabled ? ($cap > 0 ? min($balance, $cap) : $balance) : 0;
        [$maxPoints] = $this->pointsDiscount($spendable, $remaining);
        [$pointsUsed, $pointsDiscount] = $this->pointsDiscount(min($points, $maxPoints), $remaining);

        $discount = round($giftDiscount + $promoDiscount + $pointsDiscount, 2);

        return [
            'lines' => $lines,
            'gift' => $entry,
            'promo' => $promo,
            'subtotal' => $subtotal,
            'gift_discount' => $giftDiscount,
            'promo_discount' => $promoDiscount,
            'points_used' => $pointsUsed,
            'points_discount' => $pointsDiscount,
            'points_cost' => $pointsCost,
            'discount' => $discount,
            'total' => round($subtotal - $discount, 2),
            'max_points' => $maxPoints,
        ];
    }

    /**
     * What $points take off, with the same rate and rounding as
     * Cart::recalculate(): whole EGP steps, or the whole remaining amount
     * (piasters included) once the points are worth it. Feeding the returned
     * points back in gives the same result, so a quote can be re-sent as is.
     *
     * @return array{0: int, 1: float} points charged, EGP off
     */
    private function pointsDiscount(int $points, float $remaining): array
    {
        $rate = $this->rate();
        if ($points <= 0 || $remaining <= 0 || $rate <= 0) {
            return [0, 0.0];
        }

        $full = max(1, (int) floor(round($remaining * $rate, 6)));
        if ($points >= $full) {
            return [$full, $remaining];
        }

        $egp = intdiv($points, $rate);

        return [$egp * $rate, (float) $egp];
    }

    /**
     * The gift as a wallet entry. For a redeem item not claimed yet this is
     * an unsaved one, so both kinds are valued the same way.
     *
     * @param  array{kind: string, id: int}  $gift
     */
    private function resolveGift(LoyaltyWallet $wallet, Store $store, array $gift): CustomerRedeemWallet
    {
        if ($gift['kind'] === self::GIFT_REDEEM_ITEM) {
            if (! $this->redemptionEnabled()) {
                throw new ApiException('REDEMPTION_DISABLED', 'redemption_disabled', 422);
            }
            $item = RedeemItem::query()->with(['product', 'stores'])->find($gift['id']);
            $entry = $item && $this->claimable($wallet->customer, $item, $store) ? $this->previewEntry($item) : null;
        } else {
            $entry = CustomerRedeemWallet::query()
                ->where('customer_id', $wallet->customer_id)
                ->with(['redeemItem.product', 'redeemItem.stores'])
                ->find($gift['id']);
        }

        if (! $entry || ! $this->sellableHere($entry, $store)) {
            throw new ApiException('GIFT_UNAVAILABLE', 'gift_unavailable', 422);
        }

        return $entry;
    }

    private function previewEntry(RedeemItem $item): CustomerRedeemWallet
    {
        $entry = new CustomerRedeemWallet([
            'redeem_item_id' => $item->id,
            'reward_type' => $item->product_id ? CustomerRedeemWallet::TYPE_PRODUCT : CustomerRedeemWallet::TYPE_COUNTER,
            'points_spent' => $item->points_cost,
            'title_snapshot_json' => $item->title_json,
        ]);

        return $entry->setRelation('redeemItem', $item);
    }

    private function claimable(Customer $customer, RedeemItem $item, Store $store): bool
    {
        try {
            $this->redeem->assertClaimable($customer, $item, $store->id);
        } catch (\DomainException) {
            return false;
        }

        return true;
    }

    /** Can the kiosk of this branch apply the gift at all, whatever is in the basket? */
    private function sellableHere(CustomerRedeemWallet $entry, Store $store): bool
    {
        if (! $entry->isUsable() || ! $entry->isUsableInApp()) {
            return false;
        }

        $branches = $entry->redeemItem?->stores;
        if ($branches && $branches->isNotEmpty() && ! $branches->contains('id', $store->id)) {
            return false;
        }

        $sellable = Product::query()->active()->availableAtStore($store->id)->visibleOnPlatform(ClientPlatform::KIOSK);

        if ($entry->reward_type === CustomerRedeemWallet::TYPE_PRODUCT) {
            return $sellable->whereKey($this->giftProductId($entry))->where('base_price', '>', 0)->exists();
        }

        [$categoryIds, $productIds] = $this->giftScope($entry);

        return $sellable->where(fn ($q) => $q->whereIn('category_id', $categoryIds)->orWhereIn('id', $productIds))->exists();
    }

    /** @param  array<int, array<string, mixed>>  $lines  priced order lines */
    private function giftDiscount(CustomerRedeemWallet $entry, array $lines, float $subtotal): float
    {
        $productIds = array_map(fn (array $line) => $this->pricedProductId($line), $lines);
        $products = Product::query()->whereIn('id', array_filter($productIds))->get()->keyBy('id');

        // An in-memory cart, so the value rules stay in one place.
        $cart = (new Cart)->setRelation('items', collect($lines)->map(
            fn (array $line, int $i) => (new CartItem([
                'product_id' => $productIds[$i],
                'quantity' => $line['quantity'],
                'price' => $line['price'],
            ]))->setRelation('product', $products->get($productIds[$i]))
        ));

        // A free item with no matching line is worth 0. A product gift has a
        // fixed value, so its line has to be looked for.
        $inOrder = $entry->reward_type !== CustomerRedeemWallet::TYPE_PRODUCT
            || in_array($this->giftProductId($entry), $productIds, true);
        $value = $inOrder ? $this->rewardValue->valueFor($entry, $cart) : 0.0;
        if ($value <= 0) {
            throw new ApiException('GIFT_NOT_IN_ORDER', 'gift_not_in_order', 422);
        }

        return round(min($value, $subtotal), 2);
    }

    /**
     * The product a line was priced from. For a mix that is the configured
     * one: the product_id the kiosk sent with it was never checked.
     */
    private function pricedProductId(array $line): ?int
    {
        if (($line['item_type'] ?? 'product') === 'product') {
            return (int) $line['product_id'];
        }

        return empty($line['configuration']['foodics_option_ids'])
            ? null
            : ((int) config('mix.foodics_product_id') ?: null);
    }

    private function giftProductId(CustomerRedeemWallet $entry): ?int
    {
        return ((int) ($entry->redeemItem?->product_id ?? $entry->reward_config['product_id'] ?? 0)) ?: null;
    }

    /** @return array{0: int[], 1: int[]} category ids, product ids a free_item gift covers */
    private function giftScope(CustomerRedeemWallet $entry): array
    {
        $config = $entry->reward_type === CustomerRedeemWallet::TYPE_FREE_ITEM ? ($entry->reward_config ?? []) : [];

        return [
            array_values(array_map('intval', (array) ($config['category_ids'] ?? []))),
            array_values(array_map('intval', (array) ($config['product_ids'] ?? []))),
        ];
    }

    /** Gifts already in the wallet first (they cost nothing), then what points can buy. */
    private function gifts(LoyaltyWallet $wallet, Store $store): array
    {
        $owned = CustomerRedeemWallet::query()
            ->where('customer_id', $wallet->customer_id)
            ->where('status', CustomerRedeemWallet::STATUS_AVAILABLE)
            ->with(['redeemItem.product', 'redeemItem.stores'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get();

        $buyable = $this->redemptionEnabled()
            ? $this->redeem->availableItems($store->id)
                ->filter(fn (RedeemItem $item) => $this->claimable($wallet->customer, $item, $store))
                ->map(fn (RedeemItem $item) => $this->previewEntry($item))
            : collect();

        return $owned->concat($buyable)
            ->filter(fn (CustomerRedeemWallet $entry) => $this->sellableHere($entry, $store))
            ->map(fn (CustomerRedeemWallet $entry) => $this->giftPayload($entry, (int) $wallet->points))
            ->values()
            ->all();
    }

    private function giftPayload(CustomerRedeemWallet $entry, int $balance): array
    {
        $owned = $entry->exists;
        $cost = $owned ? 0 : (int) $entry->points_spent;
        $isProduct = $entry->reward_type === CustomerRedeemWallet::TYPE_PRODUCT;
        [$categoryIds, $productIds] = $this->giftScope($entry);
        $maxValue = $isProduct ? 0.0 : (float) ($entry->reward_config['max_value'] ?? 0);

        return [
            'kind' => $owned ? self::GIFT_WALLET : self::GIFT_REDEEM_ITEM,
            'id' => (int) ($owned ? $entry->id : $entry->redeem_item_id),
            'title_en' => $entry->getTitle('en'),
            'title_ar' => $entry->getTitle('ar'),
            'image' => $this->imageUrl($entry),
            'points_cost' => $cost,
            'affordable' => $cost <= $balance,
            'reward_type' => $entry->reward_type,
            'product_id' => $isProduct ? $this->giftProductId($entry) : null,
            'category_ids' => $categoryIds,
            'product_ids' => $productIds,
            'max_value' => $maxValue > 0 ? $maxValue : null,
            'expires_at' => $entry->expires_at?->toIso8601String(),
        ];
    }

    private function imageUrl(CustomerRedeemWallet $entry): ?string
    {
        $image = $entry->redeemItem?->image;
        if (! $image) {
            $product = $entry->redeemItem?->product
                ?? (($id = $this->giftProductId($entry)) ? Product::find($id) : null);
            $image = $product?->image;
        }
        if (! $image) {
            return null;
        }

        return str_starts_with($image, 'http') ? $image : asset('storage/' . $image);
    }

    private function promoUsedUp(PromoCode $promo, int $customerId): bool
    {
        return $promo->usage_per_user_limit
            && PromoCodeUsage::where('promo_code_id', $promo->id)->where('customer_id', $customerId)->count()
                >= $promo->usage_per_user_limit;
    }

    private function redemptionEnabled(): bool
    {
        return (bool) Setting::get('loyalty.redemption_enabled', true);
    }

    private function rate(): int
    {
        return (int) Setting::get('loyalty.points_to_egp_rate', 10);
    }

    private function maxPerOrder(): int
    {
        return max(0, (int) Setting::get('loyalty.max_points_per_order', 0));
    }
}
