<?php

namespace Tests\Feature;

use App\Core\Models\Category;
use App\Core\Models\Customer;
use App\Core\Models\CustomerRedeemWallet;
use App\Core\Models\LoyaltyTransaction;
use App\Core\Models\LoyaltyWallet;
use App\Core\Models\Order;
use App\Core\Models\PaymentMethod;
use App\Core\Models\Product;
use App\Core\Models\PromoCode;
use App\Core\Models\PromoCodeUsage;
use App\Core\Models\RedeemItem;
use App\Core\Models\Setting;
use App\Core\Models\Store;
use App\Events\OrderCreated;
use App\Integrations\Foodics\Services\FoodicsAuthService;
use App\Integrations\Foodics\Services\FoodicsClient;
use App\Jobs\PushOrderToFoodics;
use App\Services\AppOffer\AppOffer;
use App\Services\RedeemService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * KIP-51: scan the app QR at the kiosk, spend points and/or one gift on the
 * order, earn points on it. sqlite ignores row locks, so what is covered
 * here is the re-check inside the transaction, not two kiosks at once.
 */
class KioskMemberRedeemTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Product $drink;

    private Customer $customer;

    private LoyaltyWallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['foodics.mode' => 'live']);
        Queue::fake();

        foreach (['cash', 'card'] as $code) {
            PaymentMethod::create(['name' => ucfirst($code), 'code' => $code, 'is_active' => true]);
        }
        $this->store = Store::factory()->create([
            'is_active' => true,
            'receive_online_orders' => true,
            'kiosk_api_key' => hash('sha256', 'test-kiosk-key'),
            'foodics_branch_id' => 'br-1',
        ]);
        $this->drink = $this->product(40);
        $this->customer = Customer::factory()->create([
            'name' => 'Testfirst Testlast',
            'email' => 'member@example.com',
            'phone' => '01000000000',
        ]);
        $this->wallet = LoyaltyWallet::create(['customer_id' => $this->customer->id, 'points' => 0]);
        $this->wallet->addPoints(1000);

        $auth = $this->createMock(FoodicsAuthService::class);
        $auth->method('getAccessToken')->willReturn('test-token');
        $this->app->instance(FoodicsAuthService::class, $auth);
        Http::fake([
            '*customers*' => Http::response(['data' => ['id' => 'fd-customer-1']], 200),
            '*' => Http::response(['data' => ['id' => 'fd-order-1', 'check_number' => 4242]], 200),
        ]);
    }

    private function product(float $price, array $attributes = []): Product
    {
        return Product::factory()->foodics()->create($attributes + ['base_price' => $price, 'is_active' => true]);
    }

    private function setting(string $key, mixed $value, string $type = 'number'): void
    {
        Setting::set("loyalty.{$key}", $value, $type, 'loyalty');
    }

    private function redeemItem(array $attributes = []): RedeemItem
    {
        return RedeemItem::create($attributes + [
            'product_id' => $this->drink->id,
            'title_json' => ['en' => 'Free drink', 'ar' => 'مشروب مجاني'],
            'points_cost' => 300,
            'is_active' => true,
        ]);
    }

    private function gift(array $attributes = []): CustomerRedeemWallet
    {
        return CustomerRedeemWallet::create($attributes + [
            'customer_id' => $this->customer->id,
            'source' => 'admin',
            'reward_type' => 'free_item',
            'reward_config' => ['product_ids' => [$this->drink->id]],
            'title_snapshot_json' => ['en' => 'Treat', 'ar' => 'هدية'],
        ]);
    }

    private function line(?Product $product = null, int $quantity = 1): array
    {
        $product ??= $this->drink;

        return ['product_id' => $product->id, 'item_type' => 'product', 'name' => 'Drink', 'quantity' => $quantity];
    }

    private function send(string $path, array $body, array $headers = [])
    {
        return $this->postJson("/api/v1/kiosk/{$path}", $body, $headers + [
            'X-Store-ID' => (string) $this->store->id,
            'X-Kiosk-API-Key' => 'test-kiosk-key',
        ]);
    }

    private function scan()
    {
        return $this->send('member/scan', ['qr' => $this->wallet->qr_token]);
    }

    private function quote(array $body = [])
    {
        return $this->send('member/quote', $body + ['qr' => $this->wallet->qr_token, 'items' => [$this->line()]]);
    }

    private function checkout(array $member = [], array $body = [], ?string $key = null)
    {
        return $this->send('orders/checkout', $body + [
            'payment_method' => 'card',
            'items' => [$this->line()],
            'member' => $member + ['qr' => $this->wallet->qr_token, 'expected_total' => 40],
        ], $key ? ['Idempotency-Key' => $key] : []);
    }

    private function points(): int
    {
        return $this->wallet->fresh()->points;
    }

    private function assertRefused($response, int $status, string $code): void
    {
        $response->assertStatus($status)->assertJsonPath('success', false)->assertJsonPath('error.code', $code);
        $this->assertSame(0, Order::count());
        $this->assertSame(1000, $this->points());
        $this->assertSame(0, CustomerRedeemWallet::where('source', 'redeem')->count());
    }

    // ---- scan -----------------------------------------------------------

    public function test_scan_returns_the_contract_and_no_personal_data(): void
    {
        $item = $this->redeemItem(['image' => 'redeem-items/x.png']);
        $gift = $this->gift(['reward_config' => ['product_ids' => [$this->drink->id], 'max_value' => 25]]);

        $res = $this->scan()->assertOk();

        $this->assertSame(
            ['first_name', 'points', 'redemption_enabled', 'points_to_egp_rate', 'max_points_per_order', 'gifts', 'has_last_order', 'last_order_id'],
            array_keys($res->json('data'))
        );
        $res->assertJsonPath('data.first_name', 'Testfirst')
            ->assertJsonPath('data.points', 1000)
            ->assertJsonPath('data.points_to_egp_rate', 10)
            ->assertJsonPath('data.has_last_order', false)
            ->assertJsonPath('data.last_order_id', null)
            ->assertJsonPath('data.gifts.0.kind', 'wallet')
            ->assertJsonPath('data.gifts.0.id', $gift->id)
            ->assertJsonPath('data.gifts.0.product_ids', [$this->drink->id])
            ->assertJsonPath('data.gifts.0.points_cost', 0)
            ->assertJsonPath('data.gifts.1.kind', 'redeem_item')
            ->assertJsonPath('data.gifts.1.id', $item->id)
            ->assertJsonPath('data.gifts.1.product_id', $this->drink->id)
            ->assertJsonPath('data.gifts.1.points_cost', 300)
            ->assertJsonPath('data.gifts.1.affordable', true)
            ->assertJsonPath('data.gifts.1.max_value', null);
        $this->assertEquals(25, $res->json('data.gifts.0.max_value'));
        $this->assertStringStartsWith('http', $res->json('data.gifts.1.image'));
        $this->assertNoPersonalData($res->getContent());
    }

    private function assertNoPersonalData(string $body): void
    {
        foreach (['Testlast', 'member@example.com', '01000000000', 'customer_id', 'qr_token', $this->wallet->qr_token] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
    }

    public function test_scan_leaves_out_gifts_the_kiosk_cannot_apply(): void
    {
        $other = Store::factory()->create();
        $elsewhere = $this->product(40);
        $elsewhere->stores()->attach($other->id, ['is_available' => true]);

        $this->redeemItem(['is_active' => false]);
        $this->redeemItem(['product_id' => null]);
        $this->redeemItem(['product_id' => $this->product(40, ['app_only' => true])->id]);
        $this->redeemItem(['product_id' => $this->product(40, ['is_active' => false])->id]);
        $this->redeemItem(['product_id' => $elsewhere->id]);
        $this->redeemItem()->stores()->attach($other->id);
        $capped = $this->redeemItem(['max_per_customer_lifetime' => 1]);
        $this->gift(['source' => 'redeem', 'redeem_item_id' => $capped->id, 'status' => 'applied']);
        $this->gift(['reward_type' => 'counter']);
        $this->gift(['expires_at' => now()->subDay()]);
        $this->gift(['reward_config' => ['product_ids' => [$elsewhere->id]]]);

        $this->scan()->assertOk()->assertJsonPath('data.gifts', []);
    }

    public function test_unknown_qr_is_404_everywhere(): void
    {
        $this->assertRefused($this->send('member/scan', ['qr' => 'nope']), 404, 'WALLET_NOT_FOUND');
        $this->assertRefused($this->quote(['qr' => 'nope']), 404, 'WALLET_NOT_FOUND');
        $this->assertRefused($this->checkout(['qr' => 'nope']), 404, 'WALLET_NOT_FOUND');
    }

    public function test_scan_is_throttled_and_needs_the_kiosk_key(): void
    {
        $this->postJson('/api/v1/kiosk/member/scan', ['qr' => $this->wallet->qr_token])->assertStatus(401);

        for ($i = 0; $i < 30; $i++) {
            $this->scan()->assertOk();
        }
        $this->scan()->assertStatus(429)->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');
        // Its own allowance: a busy scanner does not stop the cart.
        $this->quote()->assertOk();
    }

    // ---- quote ----------------------------------------------------------

    public function test_quote_applies_gift_then_promo_then_points_and_writes_nothing(): void
    {
        $item = $this->redeemItem();
        PromoCode::factory()->create(['code' => 'TENPCT', 'discount_type' => 'percentage', 'discount_value' => 10, 'minimum_order_amount' => 0]);
        $items = [$this->line(quantity: 2), $this->line($this->product(20))];
        $writes = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$writes) {
            if (! preg_match('/^\s*(select|savepoint|release)/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });

        $data = $this->quote([
            'items' => $items,
            'promo_code' => 'tenpct',
            'points' => 100,
            'gift' => ['kind' => 'redeem_item', 'id' => $item->id],
        ])->assertOk()->json('data');

        $this->assertEquals([
            'subtotal' => 100, 'gift_discount' => 40, 'promo_discount' => 6,
            'points_used' => 100, 'points_discount' => 10, 'points_cost' => 300,
            'discount' => 56, 'total' => 44, 'max_points' => 540, 'points_to_earn' => $data['points_to_earn'],
        ], $data);
        $this->assertSame([], $writes);
    }

    public function test_quote_clamps_points_to_balance_cap_and_bill(): void
    {
        // The bill: 40 EGP = 400 points.
        $this->quote(['points' => 9999])->assertJsonPath('data.points_used', 400)
            ->assertJsonPath('data.max_points', 400);
        $this->assertEquals(0, $this->quote(['points' => 9999])->json('data.total'));

        // The cap, in whole EGP steps.
        $this->setting('max_points_per_order', 105);
        $this->quote(['points' => 9999])->assertJsonPath('data.points_used', 100)->assertJsonPath('data.max_points', 100);
        $this->setting('max_points_per_order', 0);

        // The balance less the gift.
        $item = $this->redeemItem(['points_cost' => 950]);
        $this->quote([
            'items' => [$this->line(quantity: 2)],
            'points' => 9999,
            'gift' => ['kind' => 'redeem_item', 'id' => $item->id],
        ])->assertJsonPath('data.points_used', 50)->assertJsonPath('data.max_points', 50);

        $this->setting('redemption_enabled', false, 'boolean');
        $this->quote(['points' => 100])->assertJsonPath('data.points_used', 0)->assertJsonPath('data.max_points', 0);
    }

    public function test_piaster_totals_reach_zero_and_a_quote_can_be_resent(): void
    {
        $this->drink->update(['base_price' => 39.95]);

        $quote = $this->quote(['points' => 9999])->json('data');
        $this->assertEquals(0, $quote['total']);

        $this->checkout(['points' => $quote['points_used'], 'expected_total' => 0])->assertStatus(201);
        $this->assertSame(1000 - $quote['points_used'], $this->points());
    }

    // ---- checkout -------------------------------------------------------

    public function test_checkout_with_points_and_a_bought_gift(): void
    {
        $item = $this->redeemItem();

        $res = $this->checkout([
            'points' => 100,
            'gift' => ['kind' => 'redeem_item', 'id' => $item->id],
            'expected_total' => 30,
        ], ['items' => [$this->line(quantity: 2)]])->assertStatus(201)
            ->assertJsonPath('data.member', ['points_used' => 100, 'gift_points' => 300, 'points_balance' => 600]);
        $this->assertNoPersonalData($res->getContent());

        $order = Order::sole();
        $entry = CustomerRedeemWallet::sole();
        $this->assertSame($this->customer->id, $order->customer_id);
        $this->assertSame('kiosk', $order->platform);
        $this->assertEquals(80, $order->subtotal);
        $this->assertEquals(50, $order->discount);
        $this->assertEquals(30, $order->total);
        $this->assertEquals(40, $order->wallet_discount);
        $this->assertSame($entry->id, $order->wallet_item_id);
        $this->assertSame('applied', $entry->status);
        $this->assertSame($order->id, $entry->used_order_id);
        $this->assertSame(600, $this->points());
    }

    public function test_checkout_with_a_gift_from_the_wallet_costs_no_points(): void
    {
        $gift = $this->gift(['points_spent' => 300]);

        $this->checkout(['gift' => ['kind' => 'wallet', 'id' => $gift->id], 'expected_total' => 0])
            ->assertStatus(201)
            ->assertJsonPath('data.member', ['points_used' => 0, 'gift_points' => 0, 'points_balance' => 1000]);
        $this->assertSame('applied', $gift->fresh()->status);

        // Single use.
        $this->checkout(['gift' => ['kind' => 'wallet', 'id' => $gift->id], 'expected_total' => 0])
            ->assertStatus(422)->assertJsonPath('error.code', 'GIFT_UNAVAILABLE');
    }

    public function test_member_order_earns_points_when_completed(): void
    {
        $quote = $this->quote()->json('data');
        $this->checkout()->assertStatus(201)->assertJsonPath('data.member.points_used', 0);

        Order::sole()->update(['status' => 'completed']);

        $this->assertGreaterThan(0, $quote['points_to_earn']);
        $this->assertSame($quote['points_to_earn'], (int) LoyaltyTransaction::where('reference_type', 'order')->sum('points'));
        $this->scan()->assertJsonPath('data.has_last_order', true)->assertJsonPath('data.last_order_id', Order::sole()->id);
    }

    public function test_free_item_takes_the_dearest_matching_line_up_to_max_value(): void
    {
        $category = Category::factory()->create();
        $small = $this->product(30, ['category_id' => $category->id]);
        $large = $this->product(60, ['category_id' => $category->id]);
        $gift = $this->gift(['reward_config' => ['category_ids' => [$category->id]]]);
        $body = [
            'items' => [$this->line($small), $this->line($large), $this->line($this->product(90))],
            'gift' => ['kind' => 'wallet', 'id' => $gift->id],
        ];

        $this->assertEquals(60, $this->quote($body)->json('data.gift_discount'));

        $gift->update(['reward_config' => ['category_ids' => [$category->id], 'max_value' => 45]]);
        $this->assertEquals(45, $this->quote($body)->json('data.gift_discount'));
    }

    public function test_refusals_write_nothing(): void
    {
        $item = $this->redeemItem();
        $gift = fn (int $id, string $kind = 'redeem_item') => ['gift' => ['kind' => $kind, 'id' => $id]];

        $this->assertRefused($this->checkout(['points' => 2000, 'expected_total' => 0]), 422, 'INSUFFICIENT_POINTS');
        // 800 left after the gift.
        $this->assertRefused($this->checkout(['points' => 800, 'expected_total' => 0] + $gift($item->id)), 422, 'INSUFFICIENT_POINTS');
        $this->assertRefused($this->checkout(['expected_total' => 0] + $gift($this->redeemItem(['points_cost' => 1001])->id)), 422, 'INSUFFICIENT_POINTS');
        $this->assertRefused($this->checkout(['points' => 100, 'expected_total' => 40]), 409, 'MEMBER_TOTAL_CHANGED');
        $this->assertRefused($this->checkout(['expected_total' => 40] + $gift($item->id)), 409, 'MEMBER_TOTAL_CHANGED');
        $this->assertRefused($this->checkout($gift(999999)), 422, 'GIFT_UNAVAILABLE');
        $this->assertRefused($this->checkout($gift($this->redeemItem(['product_id' => $this->product(40)->id])->id)), 422, 'GIFT_NOT_IN_ORDER');

        $strangers = $this->gift(['customer_id' => Customer::factory()->create()->id]);
        $this->assertRefused($this->checkout($gift($strangers->id, 'wallet')), 422, 'GIFT_UNAVAILABLE');
        $elsewhere = $this->gift(['reward_config' => ['product_ids' => [$this->product(10)->id]]]);
        $this->assertRefused($this->checkout($gift($elsewhere->id, 'wallet')), 422, 'GIFT_NOT_IN_ORDER');

        $this->setting('max_points_per_order', 100);
        $this->assertRefused($this->checkout(['points' => 200, 'expected_total' => 20]), 422, 'POINTS_CAP_EXCEEDED');
        $this->setting('redemption_enabled', false, 'boolean');
        $this->assertRefused($this->checkout(['points' => 100, 'expected_total' => 30]), 422, 'REDEMPTION_DISABLED');
        $this->assertRefused($this->checkout(['expected_total' => 0] + $gift($item->id)), 422, 'REDEMPTION_DISABLED');
    }

    public function test_a_failure_after_the_points_were_taken_rolls_everything_back(): void
    {
        $item = $this->redeemItem();
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message . json_encode($e->context);
        });
        Order::creating(fn () => throw new \RuntimeException('secret ' . $this->wallet->qr_token));

        $res = $this->checkout(['points' => 100, 'gift' => ['kind' => 'redeem_item', 'id' => $item->id], 'expected_total' => 30], [
            'items' => [$this->line(quantity: 2)],
        ]);

        $this->assertRefused($res, 500, 'ERROR');
        $this->assertStringNotContainsString($this->wallet->qr_token, $res->getContent());
        $this->assertStringContainsString('KIOSK_MEMBER_CHECKOUT_FAILED', implode($logged));
        $this->assertStringNotContainsString($this->wallet->qr_token, implode($logged));
    }

    public function test_the_total_is_priced_from_the_locked_balance(): void
    {
        // Another till spends the points between our lookup and our lock.
        $spent = false;
        Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$spent) {
            if (! $spent) {
                $spent = true;
                DB::table('loyalty_wallets')->where('id', $this->wallet->id)->update(['points' => 50]);
            }
        });

        $this->checkout(['points' => 100, 'expected_total' => 30])
            ->assertStatus(422)->assertJsonPath('error.code', 'INSUFFICIENT_POINTS');
        $this->assertTrue($spent);
        $this->assertSame(0, Order::count());
    }

    public function test_replay_returns_the_first_order_and_deducts_once(): void
    {
        $item = $this->redeemItem(['max_per_customer_lifetime' => 1]);
        $member = ['points' => 100, 'gift' => ['kind' => 'redeem_item', 'id' => $item->id], 'expected_total' => 30];
        $body = ['items' => [$this->line(quantity: 2)]];

        $first = $this->checkout($member, $body, 'key-1')->assertStatus(201);
        $again = $this->checkout($member, $body, 'key-1')->assertStatus(201)->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json('data'), $again->json('data'));
        $this->assertSame(1, Order::count());
        $this->assertSame(600, $this->points());
    }

    public function test_a_duplicate_that_waited_on_the_lock_gets_the_first_order(): void
    {
        // The first request commits after our replay check but before our lock.
        $first = null;
        Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$first) {
            if (! $first) {
                $first = Order::factory()->make([
                    'store_id' => $this->store->id, 'customer_id' => $this->customer->id, 'total' => 0,
                    'points_used' => 400, 'idempotency_key' => 'key-1', 'status' => 'received', 'platform' => 'kiosk',
                ]);
                $first->saveQuietly();
                DB::table('loyalty_wallets')->where('id', $this->wallet->id)->update(['points' => 0]);
            }
        });

        // Its points are gone, yet this is a replay, not INSUFFICIENT_POINTS.
        $this->checkout(['points' => 400, 'expected_total' => 0], [], 'key-1')
            ->assertStatus(201)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.order_id', $first->id)
            ->assertJsonPath('data.member.points_used', 400);
        $this->assertSame(1, Order::count());
    }

    public function test_order_created_fires_only_after_commit(): void
    {
        $levels = [];
        $base = DB::transactionLevel();
        Event::listen(OrderCreated::class, function () use (&$levels) {
            $levels[] = DB::transactionLevel();
        });

        $this->checkout()->assertStatus(201);
        $this->assertSame([$base], $levels);

        Order::creating(fn () => throw new \RuntimeException('boom'));
        $this->checkout()->assertStatus(500);
        $this->assertCount(1, $levels);
    }

    public function test_promo_counts_for_the_member_and_respects_the_per_user_limit(): void
    {
        $promo = PromoCode::factory()->create([
            'code' => 'ONCE', 'discount_type' => 'fixed', 'discount_value' => 10,
            'minimum_order_amount' => 0, 'usage_per_user_limit' => 1, 'used_count' => 0,
        ]);

        $this->checkout(['expected_total' => 30], ['promo_code' => 'ONCE'])->assertStatus(201);
        $this->assertSame(1, PromoCodeUsage::where('customer_id', $this->customer->id)->count());
        $this->assertSame(1, (int) $promo->fresh()->used_count);

        $this->assertEquals(0, $this->quote(['promo_code' => 'ONCE'])->json('data.promo_discount'));
        $this->checkout(['expected_total' => 30], ['promo_code' => 'ONCE'])
            ->assertStatus(409)->assertJsonPath('error.code', 'MEMBER_TOTAL_CHANGED');
    }

    public function test_secret_menu_product_is_refused(): void
    {
        $secret = $this->product(40, ['app_only' => true]);

        $this->quote(['items' => [$this->line($secret)]])->assertStatus(422)->assertJsonPath('error.code', 'APP_ONLY_PRODUCT');
        $this->assertRefused($this->checkout([], ['items' => [$this->line($secret)]]), 422, 'APP_ONLY_PRODUCT');
    }

    public function test_a_mix_line_cannot_pass_as_the_gift_product(): void
    {
        $mix = $this->product(15);
        $option = \App\Core\Models\FoodicsModifierOption::query()->value('id') ?? 1;
        config(['mix.foodics_product_id' => $mix->id]);
        $item = $this->redeemItem();

        // product_id on a mix line is only what the client claims.
        $this->quote([
            'items' => [[
                'product_id' => $this->drink->id, 'item_type' => 'mix', 'name' => 'Mix', 'quantity' => 1,
                'configuration' => ['foodics_option_ids' => [$option]],
            ]],
            'gift' => ['kind' => 'redeem_item', 'id' => $item->id],
        ])->assertStatus(422)->assertJsonPath('error.code', 'GIFT_NOT_IN_ORDER');
    }

    // ---- after the order ------------------------------------------------

    public function test_cancel_returns_points_and_keeps_the_bought_gift_in_the_wallet(): void
    {
        $item = $this->redeemItem();
        $this->checkout([
            'points' => 100, 'gift' => ['kind' => 'redeem_item', 'id' => $item->id], 'expected_total' => 30,
        ], ['items' => [$this->line(quantity: 2)]])->assertStatus(201);

        Order::sole()->update(['status' => 'cancelled']);

        $this->assertSame(700, $this->points());
        $this->assertSame('available', CustomerRedeemWallet::sole()->status);

        // It is now a wallet gift, free to use on the next order.
        $this->checkout(['gift' => ['kind' => 'wallet', 'id' => CustomerRedeemWallet::sole()->id], 'expected_total' => 0])
            ->assertStatus(201)
            ->assertJsonPath('data.member', ['points_used' => 0, 'gift_points' => 0, 'points_balance' => 700]);
    }

    public function test_kiosk_order_does_not_use_up_the_first_app_order_offer(): void
    {
        Setting::set('app_offer.enabled', true, 'boolean', 'app_offer');
        Setting::set('app_offer.first_order_only', true, 'boolean', 'app_offer');
        $this->checkout()->assertStatus(201);

        $this->assertTrue(app(AppOffer::class)->openTo($this->customer->id));
        // The "first order" promotion rule keeps counting every order.
        $this->assertTrue(Order::customerHasOrdered($this->customer->id));

        Order::factory()->create(['customer_id' => $this->customer->id, 'status' => 'received', 'platform' => null]);
        $this->assertFalse(app(AppOffer::class)->openTo($this->customer->id));
    }

    public function test_app_claim_still_enforces_caps_and_balance(): void
    {
        $service = app(RedeemService::class);
        $item = $this->redeemItem(['max_per_customer_lifetime' => 1]);
        $this->assertSame('available', $service->claim($this->customer, $item, $this->store->id)->status);
        $this->assertSame(700, $this->points());

        $this->expectException(\DomainException::class);
        $service->claim($this->customer, $item, $this->store->id);
    }

    // ---- guest checkout and Foodics --------------------------------------

    public function test_guest_checkout_is_unchanged(): void
    {
        $res = $this->send('orders/checkout', ['payment_method' => 'card', 'items' => [$this->line()]])->assertStatus(201);

        $this->assertSame(['order_id', 'pickup_code', 'total', 'foodics_reference', 'foodics_order_id'], array_keys($res->json('data')));
        $order = Order::sole();
        $this->assertNull($order->customer_id);
        $this->assertSame(0, (int) $order->points_used);
        $this->assertSame(1000, $this->points());
        Http::assertSentCount(1);
    }

    public function test_an_empty_member_is_refused_not_turned_into_a_guest_order(): void
    {
        $this->assertRefused(
            $this->send('orders/checkout', ['payment_method' => 'card', 'items' => [$this->line()], 'member' => []]),
            422, 'VALIDATION_ERROR'
        );
    }

    /** @return array<string, mixed> the order body sent to Foodics */
    private function pushedOrder(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'orders'))->sole()[0]->data();
    }

    public function test_zero_total_order_pushes_a_payload_that_adds_up(): void
    {
        foreach (['card', 'cash'] as $method) {
            $this->checkout(['points' => 400, 'expected_total' => 0], ['payment_method' => $method])->assertStatus(201);
            $order = Order::latest('id')->first();
            $this->assertStringContainsString('NOTHING TO COLLECT', PushOrderToFoodics::paymentLabel($order));
        }

        $payload = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'orders'))->first()[0]->data();
        $lines = collect($payload['products'])->sum(fn ($p) => $p['quantity'] * $p['unit_price']);
        $this->assertEquals(40, $lines);
        $this->assertEquals(40, $payload['total']);
        $this->assertEquals(40, $payload['discount_amount']);
        $this->assertSame(1, $payload['discount_type']);
        $this->assertEmpty($payload['payments'] ?? []);
        $this->assertSame('fd-customer-1', $payload['customer_id']);
    }

    public function test_failed_customer_sync_does_not_block_the_order(): void
    {
        $this->swap(\Illuminate\Http\Client\Factory::class, new \Illuminate\Http\Client\Factory);
        Http::clearResolvedInstances();
        Http::fake([
            '*customers*' => fn () => throw new \RuntimeException('sync broke'),
            '*' => Http::response(['data' => ['id' => 'fd-order-1', 'check_number' => 4242]], 200),
        ]);

        $this->checkout()->assertStatus(201)->assertJsonPath('data.foodics_order_id', 'fd-order-1');

        $payload = $this->pushedOrder();
        $this->assertArrayNotHasKey('customer', $payload);
        $this->assertArrayNotHasKey('customer_id', $payload);
    }

    public function test_customer_sync_gets_only_part_of_the_inline_budget(): void
    {
        $left = fn (FoodicsClient $c) => (fn () => $this->deadline === null ? null : $this->deadline - microtime(true))->call($c);
        $client = app(FoodicsClient::class);

        $this->assertNull($left($client->withShareOfDeadline(3)));
        $this->assertEqualsWithDelta(3, $left($client->withDeadline(8)->withShareOfDeadline(3)), 0.1);
        $this->assertEqualsWithDelta(1, $left($client->withDeadline(1)->withShareOfDeadline(3)), 0.1);
    }

    public function test_member_can_still_reorder(): void
    {
        $this->checkout()->assertStatus(201);
        Order::sole()->update(['status' => 'completed']);

        $this->getJson('/api/v1/kiosk/reorder/scan?qr_data=' . $this->wallet->qr_token, [
            'X-Store-ID' => (string) $this->store->id,
            'X-Kiosk-API-Key' => 'test-kiosk-key',
        ])->assertOk();
    }
}
