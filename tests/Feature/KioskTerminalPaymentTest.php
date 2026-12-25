<?php

namespace Tests\Feature;

use App\Filament\Widgets\SalesStatsWidget;
use App\Core\Models\Admin;
use App\Core\Models\KioskTerminalPayment;
use App\Core\Models\Order;
use App\Core\Models\PaymentMethod;
use App\Core\Models\PaymentTransaction;
use App\Core\Models\Product;
use App\Core\Models\PromoCode;
use App\Core\Models\Refund;
use App\Core\Models\Store;
use App\Events\OrderCreated;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Integrations\Foodics\Services\FoodicsAuthService;
use App\Integrations\Foodics\Services\FoodicsClient;
use App\Jobs\PushOrderToFoodics;
use App\Services\RefundService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * KIP-43: card payments on the terminal next to the kiosk. An unpaid order
 * never reaches the branch, a paid one reaches it once, and approved money
 * is never lost, whatever order the answers arrive in.
 */
class KioskTerminalPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const NEEDS_REFUND = 'KIOSK_TERMINAL_PAYMENT_NEEDS_REFUND';
    private const UNRESOLVED = 'KIOSK_TERMINAL_PAYMENT_UNRESOLVED';

    private array $apiKeys = [];

    private Store $store;

    private Product $product;

    /** OrderCreated events, counted next to the real listeners. */
    private int $created = 0;

    /** @var array<int, array{0: string, 1: array}> critical log lines */
    private array $critical = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Queue::fake();
        config(['foodics.mode' => 'live']);

        PaymentMethod::create(['name' => 'Card', 'code' => 'card', 'is_active' => true]);
        PaymentMethod::create(['name' => 'Cash', 'code' => 'cash', 'is_active' => true]);
        $this->store = $this->makeStore();
        $this->product = Product::factory()->foodics()->create(['base_price' => 40.00, 'is_active' => true]);
        config(['kiosk.terminal_store_ids' => [$this->store->id]]);

        $auth = $this->createMock(FoodicsAuthService::class);
        $auth->method('getAccessToken')->willReturn('test-token');
        $this->app->instance(FoodicsAuthService::class, $auth);

        Event::listen(OrderCreated::class, function () {
            $this->created++;
        });
        Log::listen(function ($line) {
            if ($line->level === 'critical') {
                $this->critical[] = [$line->message, $line->context];
            }
        });
    }

    // ----- helpers --------------------------------------------------------

    private function makeStore(): Store
    {
        $apiKey = 'test-kiosk-key-' . Str::random(8);
        $store = Store::factory()->create([
            'is_active' => true,
            'receive_online_orders' => true,
            'kiosk_api_key' => hash('sha256', $apiKey),
            'foodics_branch_id' => 'br-' . Str::random(6),
        ]);
        $this->apiKeys[$store->id] = $apiKey;

        return $store;
    }

    private function fakeFoodics(int $status = 200): void
    {
        Http::fake(['*' => Http::response(['data' => ['id' => 'fd-order-1', 'check_number' => 4242]], $status)]);
    }

    private function kiosk(string $method, string $path, array $body = [], array $headers = [], ?Store $store = null)
    {
        $store ??= $this->store;

        return $this->json($method, '/api/v1/kiosk' . $path, $body, $headers + [
            'X-Store-ID' => (string) $store->id,
            'X-Kiosk-API-Key' => $this->apiKeys[$store->id],
        ]);
    }

    private function checkout(array $body = [], ?string $key = null)
    {
        return $this->kiosk('POST', '/orders/checkout', $body + [
            'payment_method' => 'card',
            'terminal' => true,
            'items' => [['product_id' => $this->product->id, 'item_type' => 'product', 'name' => 'Drink', 'quantity' => 1]],
        ], $key === '' ? [] : ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    private function order(array $body = []): Order
    {
        return Order::findOrFail($this->checkout($body)->assertCreated()->json('data.order_id'));
    }

    private function start(Order $order, ?string $attempt = null, string $driver = 'usb')
    {
        return $this->kiosk('POST', "/orders/{$order->id}/terminal-attempts", ['attempt_id' => $attempt ?? (string) Str::uuid(), 'driver' => $driver]);
    }

    private function attempt(Order $order): string
    {
        $id = (string) Str::uuid();
        $this->start($order, $id)->assertCreated();

        return $id;
    }

    private function answer(Order $order, string $attempt, string $outcome, array $extra = [])
    {
        return $this->kiosk('POST', "/orders/{$order->id}/terminal-attempts/{$attempt}/result", $extra + [
            'outcome' => $outcome,
            'source' => 'terminal',
        ] + ($outcome === 'approved' ? ['amount' => 4000] : []));
    }

    private function pay(Order $order, string $action)
    {
        return $this->kiosk('POST', "/orders/{$order->id}/payment/{$action}");
    }

    private function assertError($response, int $status, string $code): void
    {
        $response->assertStatus($status)->assertJsonPath('error.code', $code);
        $this->assertNotSame('', (string) $response->json('error.message'));
        $this->assertStringNotContainsString('_', $response->json('error.message'), 'message is translated');
    }

    private function assertReachedBranchOnce(): void
    {
        $this->assertSame(1, $this->created, 'OrderCreated once');
        $this->assertCount(1, Http::recorded(), 'one Foodics call');
        Queue::assertPushed(PushOrderToFoodics::class, 1);
    }

    private function assertNeverReachedBranch(): void
    {
        $this->assertSame(0, $this->created);
        $this->assertCount(0, Http::recorded());
        Queue::assertNotPushed(PushOrderToFoodics::class);
    }

    private function assertCritical(string $message, int $times = 1, ?string $reason = null): void
    {
        $lines = array_values(array_filter($this->critical, fn ($l) => $l[0] === $message));
        $this->assertCount($times, $lines, json_encode($this->critical));
        if ($reason !== null) {
            $this->assertSame($reason, $lines[0][1]['reason']);
        }
    }

    private function promo(): PromoCode
    {
        return PromoCode::create([
            'code' => 'KIOSK10', 'discount_type' => 'fixed', 'discount_value' => 10,
            'valid_from' => now()->subDay(), 'valid_to' => now()->addDay(), 'usage_limit' => 5, 'used_count' => 0, 'active' => true,
        ]);
    }

    private function settle(): void
    {
        $this->artisan('kiosk:settle-terminal-payments')->assertSuccessful();
    }

    // ----- switch and checkout --------------------------------------------

    public function test_switched_off_refuses_terminal_and_leaves_other_checkouts_alone(): void
    {
        $this->fakeFoodics();
        config(['kiosk.terminal_store_ids' => []]);

        $this->kiosk('GET', '/terminal')->assertOk()->assertJsonPath('data.enabled', false);
        $this->assertError($this->checkout(), 422, 'TERMINAL_DISABLED');
        $this->assertSame(0, Order::count());

        foreach (['card', 'cash'] as $i => $method) {
            $response = $this->checkout(['payment_method' => $method, 'terminal' => false])->assertCreated();
            $this->assertSame(
                ['order_id', 'pickup_code', 'total', 'foodics_reference', 'foodics_order_id'],
                array_keys($response->json('data'))
            );
            $order = Order::find($response->json('data.order_id'));
            $this->assertSame(['received', null, 'fd-order-1'], [$order->status, $order->payment_channel, $order->foodics_order_id]);
            $this->assertSame($i + 1, $this->created);
        }
        // The old cash hand-off keeps its own pending_payment, still pushed.
        $legacy = $this->checkout(['payment_method' => 'cash', 'terminal' => false, 'pos_code' => '1234'])->assertCreated();
        $legacy = Order::find($legacy->json('data.order_id'));
        $this->assertSame(['pending_payment', 'fd-order-1'], [$legacy->status, $legacy->foodics_order_id]);
    }

    public function test_config_reads_a_comma_list(): void
    {
        $this->assertSame([], (function () {
            putenv('KIOSK_TERMINAL_STORE_IDS');
            unset($_ENV['KIOSK_TERMINAL_STORE_IDS'], $_SERVER['KIOSK_TERMINAL_STORE_IDS']);

            return (require config_path('kiosk.php'))['terminal_store_ids'];
        })());
        $_ENV['KIOSK_TERMINAL_STORE_IDS'] = $_SERVER['KIOSK_TERMINAL_STORE_IDS'] = ' 3, 7,,x';
        try {
            $this->assertSame([3, 7], (require config_path('kiosk.php'))['terminal_store_ids']);
        } finally {
            unset($_ENV['KIOSK_TERMINAL_STORE_IDS'], $_SERVER['KIOSK_TERMINAL_STORE_IDS']);
        }
    }

    public function test_unpaid_order_waits_and_never_reaches_the_branch(): void
    {
        $this->fakeFoodics();
        $this->kiosk('GET', '/terminal')->assertJsonPath('data.enabled', true);

        $response = $this->checkout()->assertCreated();
        $order = Order::find($response->json('data.order_id'));
        $payment = $response->json('data.payment');
        $this->assertEquals([
            'order_id' => $order->id, 'pickup_code' => $order->pickup_code, 'total' => 40.0,
            'foodics_reference' => null, 'foodics_order_id' => null, 'amount' => 4000,
            'currency' => 'EGP', 'state' => 'awaiting', 'attempt' => null, 'card_blocked' => false,
        ], $payment);
        $this->assertSame(['pending_payment', 'terminal', 'card'], [$order->status, $order->payment_channel, $order->payment_method]);
        $this->kiosk('GET', "/orders/{$order->id}/payment")->assertOk()->assertExactJson(['success' => true, 'data' => $payment]);

        $this->attempt($order);
        $this->assertNeverReachedBranch();

        // Defence in depth: even a job somebody queued by hand does nothing.
        (new PushOrderToFoodics($order->id))->handle(app(FoodicsClient::class));
        $this->assertCount(0, Http::recorded());
    }

    public function test_terminal_checkout_needs_card_a_key_and_a_total(): void
    {
        $this->assertError($this->checkout(['payment_method' => 'cash']), 422, 'VALIDATION_ERROR');
        $this->assertError($this->checkout([], ''), 422, 'VALIDATION_ERROR');

        $promo = $this->promo();
        $promo->update(['discount_value' => 100]);
        $this->assertError($this->checkout(['promo_code' => 'KIOSK10']), 422, 'TERMINAL_ZERO_TOTAL');
        $this->assertSame(0, Order::count());
        $this->assertSame(0, $promo->fresh()->used_count);
    }

    public function test_checkout_replay_before_and_after_payment(): void
    {
        $this->fakeFoodics();
        $key = (string) Str::uuid();
        $first = $this->checkout([], $key)->assertCreated();
        $order = Order::find($first->json('data.order_id'));

        $this->checkout([], $key)->assertCreated()->assertHeader('Idempotent-Replayed', 'true')
            ->assertExactJson($first->json());
        $attempt = $this->attempt($order);
        $this->checkout([], $key)->assertCreated()->assertJsonPath('data.payment.state', 'unresolved');

        $this->answer($order, $attempt, 'approved')->assertOk();
        // The switch may be off by then; the customer still paid.
        config(['kiosk.terminal_store_ids' => []]);
        $this->checkout([], $key)->assertCreated()
            ->assertJsonPath('data.order_id', $order->id)
            ->assertJsonPath('data.foodics_reference', '4242')
            ->assertJsonPath('data.payment.state', 'paid')
            ->assertJsonPath('data.payment.attempt.status', 'approved');
        $this->assertSame(1, Order::count());
        $this->assertReachedBranchOnce();
    }

    public function test_replay_with_the_key_of_another_flow_returns_that_order(): void
    {
        $this->fakeFoodics();
        $key = (string) Str::uuid();
        $id = $this->checkout(['terminal' => false], $key)->assertCreated()->json('data.order_id');

        $response = $this->checkout([], $key)->assertCreated()->assertJsonPath('data.order_id', $id);
        $this->assertArrayNotHasKey('payment', $response->json('data'));
        // And it is not a terminal order.
        $this->assertError($this->start(Order::find($id)), 404, 'ORDER_NOT_FOUND');
    }

    // ----- approval -------------------------------------------------------

    public function test_approval_releases_the_order_once(): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $attempt = $this->attempt($order);

        $first = $this->answer($order, $attempt, 'approved', [
            'reference' => 'REF-1', 'rrn' => '123456789012', 'auth_code' => 'A1B2C3', 'card_brand' => 'Visa',
            'card_last4' => '4242', 'terminal_id' => 'T-1', 'message' => 'APPROVED 4111 1111 1111 4242',
        ])->assertOk()->assertJsonPath('data.state', 'paid')
            ->assertJsonPath('data.foodics_reference', '4242')
            ->assertJsonPath('data.attempt', ['attempt_id' => $attempt, 'status' => 'approved', 'needs_refund' => false]);

        $this->assertReachedBranchOnce();
        $this->assertStringContainsString('PAID AT KIOSK - Card', Http::recorded()[0][0]['customer_notes']);
        $this->assertSame('received', $order->fresh()->status);

        $row = KioskTerminalPayment::sole();
        $this->assertSame(['4242', '123456789012', 'APPROVED ****4242', 4000, 4000], [$row->card_last4, $row->rrn, $row->message, $row->amount_expected, $row->amount_reported]);
        $capture = PaymentTransaction::sole();
        $this->assertSame(['capture', 4000, 'other', 'REF-1'], [$capture->type, (int) $capture->amount, $capture->gateway, $capture->gateway_reference]);

        // The same answer again, and later answers that disagree.
        $this->answer($order, $attempt, 'approved')->assertOk()->assertExactJson($first->json());
        foreach (['declined', 'unknown', 'timed_out', 'cancelled'] as $later) {
            $this->answer($order, $attempt, $later)->assertOk()->assertExactJson($first->json());
        }
        $this->assertReachedBranchOnce();
        $this->assertSame(1, PaymentTransaction::count());
        $this->assertError($this->start($order), 409, 'ORDER_ALREADY_PAID');
        $this->start($order, $attempt)->assertOk();
        $this->assertSame([], $this->critical);
    }

    public function test_foodics_down_at_approval_still_answers_paid(): void
    {
        $this->fakeFoodics(503);
        $order = $this->order();

        $this->answer($order, $this->attempt($order), 'approved')->assertOk()
            ->assertJsonPath('data.state', 'paid')->assertJsonPath('data.foodics_reference', null);
        $this->assertSame(1, $this->created);
        // The listener's job plus the safety net after the failed inline push.
        Queue::assertPushed(PushOrderToFoodics::class, 2);
    }

    public function test_a_failing_listener_does_not_hide_the_payment(): void
    {
        $this->fakeFoodics();
        Event::listen(OrderCreated::class, fn () => throw new \RuntimeException('broadcast down'));
        $order = $this->order();

        $this->answer($order, $this->attempt($order), 'approved')->assertOk()
            ->assertJsonPath('data.state', 'paid')->assertJsonPath('data.foodics_reference', '4242');
    }

    public function test_staff_can_confirm_without_an_amount_but_the_terminal_cannot(): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $attempt = $this->attempt($order);

        $this->answer($order, $attempt, 'approved', ['amount' => null])->assertStatus(422);
        $this->answer($order, $attempt, 'unknown')->assertOk()->assertJsonPath('data.state', 'unresolved');
        $this->answer($order, $attempt, 'approved', ['source' => 'staff', 'amount' => null])->assertOk()->assertJsonPath('data.state', 'paid');

        // The terminal's own amount turns up later and is different.
        $this->answer($order, $attempt, 'approved', ['amount' => 400])->assertOk()->assertJsonPath('data.state', 'paid');
        $this->answer($order, $attempt, 'approved', ['amount' => 400])->assertOk();
        $this->assertCritical(self::NEEDS_REFUND, 1, 'late_amount_mismatch');
        $this->assertReachedBranchOnce();
    }

    public function test_result_works_after_the_switch_was_turned_off(): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $attempt = $this->attempt($order);
        config(['kiosk.terminal_store_ids' => []]);

        $this->start($order, $attempt)->assertOk(); // already recorded
        $this->answer($order, $attempt, 'declined')->assertOk()->assertJsonPath('data.state', 'awaiting');
        $this->assertError($this->start($order), 422, 'TERMINAL_DISABLED');
        $this->answer($order, $attempt, 'approved')->assertOk()->assertJsonPath('data.state', 'paid');
    }

    // ----- attempts -------------------------------------------------------

    public function test_one_unresolved_attempt_at_a_time(): void
    {
        $order = $this->order();
        $first = $this->attempt($order);
        $this->start($order, $first)->assertOk()->assertJsonPath('data.state', 'unresolved');

        foreach (['started', 'unknown'] as $status) {
            if ($status === 'unknown') {
                $this->answer($order, $first, 'unknown')->assertOk();
            }
            $this->assertSame($status, KioskTerminalPayment::sole()->status);
            $this->assertError($this->start($order), 409, 'PAYMENT_UNRESOLVED');
            $this->assertError($this->pay($order, 'pay-at-cashier'), 409, 'PAYMENT_UNRESOLVED');
            $this->assertError($this->pay($order, 'cancel'), 409, 'PAYMENT_UNRESOLVED');
        }

        $this->answer($order, $first, 'declined')->assertOk()->assertJsonPath('data.state', 'awaiting');
        // "We do not know" cannot reopen a clear answer.
        $this->answer($order, $first, 'unknown')->assertOk()->assertJsonPath('data.attempt.status', 'declined');
        $second = $this->attempt($order);
        $this->kiosk('GET', "/orders/{$order->id}/payment")->assertJsonPath('data.attempt.attempt_id', $second);
        $this->assertNeverReachedBranch();
    }

    public function test_bad_input_and_unknown_attempts(): void
    {
        $order = $this->order();
        $attempt = $this->attempt($order);

        $this->start($order, 'not-a-uuid')->assertStatus(422);
        $this->start($order, null, '4111111111111111')->assertStatus(422);
        $this->answer($order, $attempt, 'maybe')->assertStatus(422);
        $this->answer($order, $attempt, 'approved', ['source' => 'nobody'])->assertStatus(422);
        $this->answer($order, $attempt, 'approved', ['amount' => 'forty'])->assertStatus(422);
        $this->assertError($this->answer($order, (string) Str::uuid(), 'approved'), 404, 'ATTEMPT_NOT_FOUND');
        $this->assertError($this->start($this->order(), $attempt), 409, 'ATTEMPT_ID_IN_USE');

        $this->answer($order, $attempt, 'declined', [
            'reference' => '4111111111111111', 'rrn' => '4111-1111-1111-1-1-1-1', 'message' => str_repeat('x', 400),
        ])->assertOk();
        $row = KioskTerminalPayment::where('attempt_id', $attempt)->sole();
        $this->assertSame(['****1111', '****1111', 255], [$row->reference, $row->rrn, strlen($row->message)]);
    }

    public function test_another_stores_order_is_not_found(): void
    {
        $order = $this->order();
        $attempt = $this->attempt($order);
        $other = $this->makeStore();
        config(['kiosk.terminal_store_ids' => [$this->store->id, $other->id]]);

        foreach ([
            ['GET', 'payment', []],
            ['POST', 'payment/cancel', []],
            ['POST', 'payment/pay-at-cashier', []],
            ['POST', 'terminal-attempts', ['attempt_id' => (string) Str::uuid(), 'driver' => 'usb']],
            ['POST', "terminal-attempts/{$attempt}/result", ['outcome' => 'approved', 'source' => 'terminal', 'amount' => 4000]],
        ] as [$method, $path, $body]) {
            $this->assertError($this->kiosk($method, "/orders/{$order->id}/{$path}", $body, [], $other), 404, 'ORDER_NOT_FOUND');
        }
        $this->assertSame('started', KioskTerminalPayment::sole()->status);
    }

    // ----- late and conflicting answers -----------------------------------

    #[DataProvider('definiteNos')]
    public function test_late_approval_after_a_definite_no_pays_the_order(string $no): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $attempt = $this->attempt($order);
        $this->answer($order, $attempt, $no)->assertOk()->assertJsonPath('data.state', 'awaiting');

        $this->answer($order, $attempt, 'approved')->assertOk()->assertJsonPath('data.state', 'paid');
        $this->assertReachedBranchOnce();
        $this->assertSame([], $this->critical);
    }

    public static function definiteNos(): array
    {
        return ['declined' => ['declined'], 'timed out' => ['timed_out'], 'cancelled' => ['cancelled']];
    }

    #[DataProvider('closedOrders')]
    public function test_late_approval_on_a_closed_order_is_kept_for_refund(string $how, string $state, string $reason, int $pushes): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $attempt = $this->attempt($order);
        $this->answer($order, $attempt, 'timed_out')->assertOk();
        match ($how) {
            'void' => app(RefundService::class)->void($order->fresh(), Admin::factory()->create(), 'test'),
            'delete' => $order->delete(),
            default => $this->pay($order, $how)->assertOk(),
        };

        foreach ([1, 2] as $_) {
            $this->answer($order, $attempt, 'approved')->assertOk()
                ->assertJsonPath('data.state', $state)
                ->assertJsonPath('data.attempt', ['attempt_id' => $attempt, 'status' => 'approved', 'needs_refund' => true]);
        }
        $this->assertCritical(self::NEEDS_REFUND, 1, $reason);
        $this->assertSame($pushes, $this->created);
        $this->assertCount($pushes, Http::recorded());
        $this->assertSame(0, PaymentTransaction::where('type', 'capture')->count());
    }

    public static function closedOrders(): array
    {
        return [
            'paid at the cashier' => ['pay-at-cashier', 'cashier', 'order_moved_to_cash', 1],
            'cancelled' => ['cancel', 'cancelled', 'order_cancelled', 0],
            'voided by an admin' => ['void', 'cancelled', 'order_voided', 0],
            'deleted by an admin' => ['delete', 'awaiting', 'order_deleted', 0],
        ];
    }

    public function test_second_attempt_approved_and_the_first_arrives_late_approved(): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $first = $this->attempt($order);
        $this->answer($order, $first, 'timed_out')->assertOk();
        $second = $this->attempt($order);
        $this->answer($order, $second, 'approved')->assertOk();
        $this->answer($order, $first, 'approved')->assertOk()->assertJsonPath('data.state', 'paid');

        $this->assertEquals([$first => true, $second => false], KioskTerminalPayment::where('status', 'approved')->pluck('needs_refund', 'attempt_id')->all());
        $this->assertCritical(self::NEEDS_REFUND, 1, 'already_paid_by_another_attempt');
        $this->assertReachedBranchOnce();
        $this->assertSame(1, PaymentTransaction::count());
    }

    public function test_wrong_amount_is_recorded_and_does_not_pay_the_order(): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $attempt = $this->attempt($order);

        $this->answer($order, $attempt, 'approved', ['amount' => 400, 'card_last4' => '4242'])->assertOk()
            ->assertJsonPath('data.state', 'awaiting')->assertJsonPath('data.attempt.needs_refund', true);
        $this->assertCritical(self::NEEDS_REFUND, 1, 'amount_mismatch');
        $this->assertSame(400, KioskTerminalPayment::sole()->amount_reported);
        $this->assertSame('pending_payment', $order->fresh()->status);
        $this->assertNeverReachedBranch();
    }

    // ----- "not paid" from staff alone ------------------------------------

    public function test_after_a_staff_only_not_paid_the_card_is_not_offered_again(): void
    {
        $order = $this->order();
        $attempt = $this->attempt($order);
        $this->answer($order, $attempt, 'unknown')->assertOk()->assertJsonPath('data.card_blocked', false);

        $this->answer($order, $attempt, 'declined', ['source' => 'staff'])->assertOk()
            ->assertJsonPath('data.state', 'awaiting')->assertJsonPath('data.card_blocked', true);

        $this->assertError($this->start($order), 409, 'CARD_CHECK_AT_CASHIER');
        $this->start($order, $attempt)->assertOk()->assertJsonPath('data.card_blocked', true); // a repeat is not a new attempt
        // The terminal's own "no" afterwards changes nothing: the attempt is closed.
        $this->answer($order, $attempt, 'declined')->assertOk()->assertJsonPath('data.card_blocked', true);
        $this->assertSame(1, KioskTerminalPayment::count());
        $this->assertNeverReachedBranch();
    }

    public function test_a_no_from_the_terminal_leaves_the_card_open(): void
    {
        $order = $this->order();
        $this->answer($order, $this->attempt($order), 'declined')->assertOk()->assertJsonPath('data.card_blocked', false);

        $this->start($order)->assertCreated();
    }

    public function test_a_late_approval_wins_over_the_staff_answer(): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $attempt = $this->attempt($order);
        $this->answer($order, $attempt, 'declined', ['source' => 'staff'])->assertOk();

        $this->answer($order, $attempt, 'approved')->assertOk()
            ->assertJsonPath('data.state', 'paid')->assertJsonPath('data.card_blocked', false);
        $this->assertReachedBranchOnce();
        $this->assertStringContainsString('PAID AT KIOSK - Card', Http::recorded()[0][0]['customer_notes']);
    }

    public function test_the_cashier_is_told_to_check_the_terminal_after_a_staff_only_not_paid(): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $this->answer($order, $this->attempt($order), 'declined', ['source' => 'staff'])->assertOk();

        $this->pay($order, 'pay-at-cashier')->assertOk()->assertJsonPath('data.state', 'cashier');

        $this->assertReachedBranchOnce();
        $this->assertStringContainsString('CHECK THE CARD TERMINAL', Http::recorded()[0][0]['customer_notes']);
    }

    public function test_a_staff_only_not_paid_order_can_be_cancelled(): void
    {
        $order = $this->order();
        $this->answer($order, $this->attempt($order), 'declined', ['source' => 'staff'])->assertOk();

        $this->pay($order, 'cancel')->assertOk()->assertJsonPath('data.state', 'cancelled');
    }

    // ----- settle job and figures -----------------------------------------

    public function test_a_paid_order_is_pushed_again_twice_at_most(): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $this->answer($order, $this->attempt($order), 'approved')->assertOk();
        // As if Foodics took it and the answer was lost.
        $order->fresh()->forceFill(['foodics_order_id' => null, 'foodics_pushed_at' => null])->saveQuietly();
        Queue::fake();

        foreach (range(1, 6) as $_) {
            $this->travel(31)->minutes();
            Cache::flush();
            $this->settle();
        }

        Queue::assertPushed(PushOrderToFoodics::class, 2);
        $this->assertCritical('KIOSK_TERMINAL_PAID_ORDER_NOT_IN_FOODICS', 1);
    }

    public function test_a_deleted_unpaid_order_gives_the_promo_use_back_once(): void
    {
        $promo = $this->promo();
        $order = $this->order(['promo_code' => 'KIOSK10']);
        $promo->increment('used_count'); // another customer
        $order->delete();

        $this->settle();
        $this->settle();

        $this->assertSame(1, $promo->fresh()->used_count);
        $this->assertNeverReachedBranch();
    }

    public function test_the_total_orders_figure_leaves_unpaid_card_orders_out(): void
    {
        $this->order();
        $method = new \ReflectionMethod(SalesStatsWidget::class, 'getStats');

        $this->assertSame(0, $method->invoke(new SalesStatsWidget())[2]->getValue());
    }

    // ----- pay at the cashier and cancel ----------------------------------

    public function test_pay_at_cashier_makes_a_normal_cash_order(): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $this->answer($order, $this->attempt($order), 'declined')->assertOk();

        $first = $this->pay($order, 'pay-at-cashier')->assertOk()
            ->assertJsonPath('data.state', 'cashier')->assertJsonPath('data.foodics_reference', '4242');
        $this->pay($order, 'pay-at-cashier')->assertOk()->assertExactJson($first->json());

        $order->refresh();
        $this->assertSame(['received', 'cash', 'cash'], [$order->status, $order->payment_method, $order->paymentMethod->code]);
        $this->assertReachedBranchOnce();
        $this->assertStringContainsString('CASH - collect at counter', Http::recorded()[0][0]['customer_notes']);
        $this->assertError($this->start($order), 409, 'ORDER_NOT_PAYABLE');
        $this->assertError($this->pay($order, 'cancel'), 409, 'ORDER_NOT_PAYABLE');
    }

    public function test_cancel_gives_the_promo_use_back_once(): void
    {
        $promo = $this->promo();
        $order = $this->order(['promo_code' => 'KIOSK10']);
        $this->assertSame([1, 30.0], [$promo->fresh()->used_count, (float) $order->total]);
        $promo->increment('used_count'); // another customer

        $first = $this->pay($order, 'cancel')->assertOk()->assertJsonPath('data.state', 'cancelled');
        $this->pay($order, 'cancel')->assertOk()->assertExactJson($first->json());

        $this->assertSame(1, $promo->fresh()->used_count);
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertError($this->start($order), 409, 'ORDER_NOT_PAYABLE');
        $this->assertError($this->pay($order, 'pay-at-cashier'), 409, 'ORDER_NOT_PAYABLE');
        $this->assertNeverReachedBranch();
    }

    public function test_a_paid_order_cannot_be_cancelled_or_moved_to_cash(): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $this->answer($order, $this->attempt($order), 'approved')->assertOk();

        $this->assertError($this->pay($order, 'cancel'), 409, 'ORDER_ALREADY_PAID');
        $this->assertError($this->pay($order, 'pay-at-cashier'), 409, 'ORDER_ALREADY_PAID');
        $this->assertSame(['received', 'card'], [$order->fresh()->status, $order->fresh()->payment_method]);
    }

    // ----- pretend terminal -----------------------------------------------

    public function test_pretend_terminal_is_refused_in_production(): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $attempt = (string) Str::uuid();
        $this->start($order, $attempt, 'Pretend')->assertCreated();

        $this->app['env'] = 'production';
        try {
            $this->assertError($this->answer($order, $attempt, 'approved'), 422, 'TERMINAL_DISABLED');
            $this->assertError($this->start($order, null, 'pretend'), 422, 'TERMINAL_DISABLED');
            $this->assertError($this->start($order, null, 'PRETEND'), 422, 'TERMINAL_DISABLED');
        } finally {
            $this->app['env'] = 'testing';
        }
        $this->assertSame('pending_payment', $order->fresh()->status);
        $this->answer($order, $attempt, 'approved')->assertOk()->assertJsonPath('data.state', 'paid');
    }

    // ----- settle command -------------------------------------------------

    public function test_settle_pushes_a_paid_order_that_never_reached_foodics(): void
    {
        $this->fakeFoodics(503);
        $order = $this->order();
        $this->answer($order, $this->attempt($order), 'approved')->assertOk();
        $unpaid = $this->order();
        Queue::fake();

        $this->settle();
        Queue::assertNothingPushed(); // too soon, the normal push may be running

        $this->travel(3)->minutes();
        $this->settle();
        $this->travel(1)->minutes();
        $this->settle();
        Queue::assertPushed(PushOrderToFoodics::class, 1);
        Queue::assertPushed(fn (PushOrderToFoodics $job) => $job->orderId === $order->id);

        // Still refused: a job every half hour, and none after a day.
        $this->travel(31)->minutes();
        $this->settle();
        Queue::assertPushed(PushOrderToFoodics::class, 2);
        $this->travel(24)->hours();
        $this->settle();
        Queue::assertPushed(PushOrderToFoodics::class, 2);
        $this->assertSame('cancelled', $unpaid->fresh()->status);
    }

    public function test_settle_cancels_abandoned_orders_but_never_an_unresolved_one(): void
    {
        $this->fakeFoodics();
        $promo = $this->promo();
        $abandoned = $this->order(['promo_code' => 'KIOSK10']);
        $unclear = $this->order();
        $attempt = $this->attempt($unclear);
        $legacy = Order::find($this->checkout(['payment_method' => 'cash', 'terminal' => false, 'pos_code' => '1234'])->json('data.order_id'));

        $this->travel(29)->minutes();
        $this->settle();
        $this->assertSame('pending_payment', $abandoned->fresh()->status);

        $this->travel(2)->minutes();
        $this->settle();
        $this->settle();
        $this->assertSame('cancelled', $abandoned->fresh()->status);
        $this->assertSame(0, $promo->fresh()->used_count);
        $this->assertSame('pending_payment', $unclear->fresh()->status);
        $this->assertSame('pending_payment', $legacy->fresh()->status);
        $this->assertCritical(self::UNRESOLVED);

        // Staff read the terminal; the order is then cancelled like any other.
        $this->answer($unclear, $attempt, 'declined', ['source' => 'staff'])->assertOk();
        $this->settle();
        $this->assertSame('cancelled', $unclear->fresh()->status);
    }

    public function test_settle_reports_each_unresolved_attempt_once(): void
    {
        $started = $this->attempt($this->order());
        $order = $this->order();
        $this->answer($order, $this->attempt($order), 'unknown')->assertOk();
        $order = $this->order();
        $this->answer($order, $this->attempt($order), 'declined')->assertOk();

        $this->travel(4)->minutes();
        $this->settle();
        $this->assertCritical(self::UNRESOLVED, 0);
        $this->travel(2)->minutes();
        $this->settle();
        $this->settle();
        $this->assertCritical(self::UNRESOLVED, 2);
        $this->assertContains($started, array_column(array_column($this->critical, 1), 'attempt_id'));
    }

    // ----- admin ----------------------------------------------------------

    public function test_admin_cannot_void_or_refund_terminal_money(): void
    {
        $this->fakeFoodics();
        $admin = Admin::factory()->create();
        $service = app(RefundService::class);
        $order = $this->order();
        $attempt = $this->attempt($order);

        $this->assertRefused(fn () => $service->void($order->fresh(), $admin, 'x'), 'no clear answer');
        $stale = $order->fresh(); // the admin page was opened before the approval
        $this->answer($order, $attempt, 'approved')->assertOk();
        $this->assertRefused(fn () => $service->void($stale, $admin, 'x'), 'on the payment terminal');

        $order->fresh()->updateQuietly(['status' => 'completed']);
        $this->assertRefused(fn () => $service->refundFull($order->fresh(), $admin, 'x'), 'on the payment terminal');
        $this->assertRefused(fn () => $service->refundPartial($order->fresh(), $admin, 100, 'x'), 'on the payment terminal');

        $this->assertSame(0, Refund::count());
        $this->assertSame('none', $order->fresh()->refund_status);
        $this->assertSame(['capture'], PaymentTransaction::pluck('type')->all());
    }

    private function assertRefused(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('expected a refusal');
        } catch (\DomainException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function test_voiding_an_unpaid_order_records_no_money(): void
    {
        $promo = $this->promo();
        $order = $this->order(['promo_code' => 'KIOSK10']);
        $refund = app(RefundService::class)->void($order->fresh(), Admin::factory()->create(), 'left');

        $this->assertSame(['voided', 0], [$order->fresh()->status, (int) $refund->amount]);
        $this->assertSame(0, PaymentTransaction::count());
        $this->assertSame(0, $promo->fresh()->used_count);
        $this->kiosk('GET', "/orders/{$order->id}/payment")->assertJsonPath('data.state', 'cancelled');
    }

    public function test_voiding_after_pay_at_cashier_is_the_normal_cash_void(): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $this->pay($order, 'pay-at-cashier')->assertOk();
        app(RefundService::class)->void($order->fresh(), Admin::factory()->create(), 'left');

        $this->assertSame('voided', $order->fresh()->status);
        $this->assertSame(['void', 'cash'], [PaymentTransaction::sole()->type, PaymentTransaction::sole()->gateway]);
    }

    public function test_admin_page_shows_the_message_and_keeps_an_unpaid_order_unpaid(): void
    {
        $this->fakeFoodics();
        $admin = Admin::factory()->create();
        $admin->givePermissionTo(Permission::findOrCreate('manage_orders', 'admin'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $order = $this->order();
        $attempt = $this->attempt($order);
        $this->actingAs($admin, 'admin');

        $page = Livewire::test(ViewOrder::class, ['record' => $order->id])->assertOk();
        $page->callAction('update_status', ['status' => 'received'])->assertNotified(__('system.terminal_order_unpaid'));
        $page->callAction('void_order', ['reason' => 'x'])->assertNotified(__('system.refund_not_allowed'));
        $this->assertSame('pending_payment', $order->fresh()->status);

        $this->answer($order, $attempt, 'approved')->assertOk();
        Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->callAction('update_status', ['status' => 'completed'])->assertNotified(__('system.status_updated'));
        Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->callAction('refund_order', ['type' => 'full', 'reason' => 'x'])->assertNotified(__('system.refund_not_allowed'));
        $this->assertSame(['completed', 'none'], [$order->fresh()->status, $order->fresh()->refund_status]);
    }

    // ----- review findings ------------------------------------------------

    #[DataProvider('storeSwitches')]
    public function test_a_store_switched_off_mid_payment_can_still_finish_it(string $switch): void
    {
        $this->fakeFoodics();
        [$paid, $cash, $gone] = [$this->order(), $this->order(), $this->order()];
        $attempt = $this->attempt($paid);
        $this->store->update([$switch => false]);

        $this->kiosk('GET', "/orders/{$paid->id}/payment")->assertOk()->assertJsonPath('data.state', 'unresolved');
        $this->answer($paid, $attempt, 'approved')->assertOk()->assertJsonPath('data.state', 'paid');
        $this->pay($cash, 'pay-at-cashier')->assertOk()->assertJsonPath('data.state', 'cashier');
        $this->pay($gone, 'cancel')->assertOk()->assertJsonPath('data.state', 'cancelled');

        $this->checkout()->assertStatus(403);
        $this->start($paid)->assertStatus(403);
        $this->kiosk('GET', '/terminal')->assertStatus(403);
        // The key is still checked.
        $this->apiKeys[$this->store->id] = 'wrong';
        $this->kiosk('GET', "/orders/{$paid->id}/payment")->assertStatus(401);
        $this->answer($paid, $attempt, 'approved')->assertStatus(401);
    }

    public static function storeSwitches(): array
    {
        return ['no online orders' => ['receive_online_orders'], 'inactive' => ['is_active']];
    }

    #[DataProvider('closers')]
    public function test_cancelling_a_paid_order_flags_its_money_once(string $how, string $status): void
    {
        $order = $this->order();
        $attempt = $this->attempt($order);
        Http::fake([
            '*/orders/fd-order-1' => Http::response(['data' => ['id' => 'fd-order-1', 'status' => 7]]),
            '*' => Http::response(['data' => ['id' => 'fd-order-1', 'check_number' => 4242]]),
        ]);
        $this->answer($order, $attempt, 'approved')->assertOk();
        $order->refresh();

        match ($how) {
            'admin' => OrderResource::updateStatus($order, 'cancelled'),
            'sync' => $this->artisan('foodics:sync-order-status')->assertSuccessful(),
            'webhook' => $this->foodicsWebhook(['id' => 'fd-order-1', 'status' => 7]),
            'voided' => $order->update(['status' => 'voided']),
        };
        $this->assertSame($status, $order->fresh()->status);
        // Closed a second time: no second alert.
        $order->fresh()->updateQuietly(['status' => 'received']);
        $order->fresh()->update(['status' => $status]);

        $this->assertCritical(self::NEEDS_REFUND, 1, 'paid_order_' . $status);
        $this->answer($order, $attempt, 'approved')->assertOk()->assertJsonPath('data.state', 'cancelled')
            ->assertJsonPath('data.attempt', ['attempt_id' => $attempt, 'status' => 'approved', 'needs_refund' => true]);
        $this->assertCritical(self::NEEDS_REFUND);

        // Nobody can now book that money as refunded, whatever the status says.
        $admin = Admin::factory()->create();
        $service = app(RefundService::class);
        $this->assertRefused(fn () => $service->void($order->fresh(), $admin, 'x'), 'on the payment terminal');
        foreach (['received', 'completed'] as $reopened) {
            $order->fresh()->updateQuietly(['status' => $reopened]);
            $this->assertRefused(fn () => $service->void($order->fresh(), $admin, 'x'), $reopened === 'received' ? 'on the payment terminal' : 'terminal');
        }
        $this->assertRefused(fn () => $service->refundFull($order->fresh(), $admin, 'x'), 'on the payment terminal');
        $this->assertRefused(fn () => $service->refundPartial($order->fresh(), $admin, 100, 'x'), 'on the payment terminal');
        $this->assertSame([0, ['capture']], [Refund::count(), PaymentTransaction::pluck('type')->all()]);
    }

    public static function closers(): array
    {
        return [
            'admin status change' => ['admin', 'cancelled'],
            'Foodics poll' => ['sync', 'cancelled'],
            'Foodics webhook' => ['webhook', 'cancelled'],
            'voided' => ['voided', 'voided'],
        ];
    }

    #[DataProvider('closedStatuses')]
    public function test_a_late_job_does_not_push_a_closed_terminal_order(string $status): void
    {
        $this->fakeFoodics(503);
        $paid = $this->order();
        $this->answer($paid, $this->attempt($paid), 'approved')->assertOk();
        $cash = $this->order();
        $this->pay($cash, 'pay-at-cashier')->assertOk();
        $calls = Http::recorded()->count();
        Queue::fake();

        foreach ([$paid, $cash] as $order) {
            $order->fresh()->update(['status' => $status]);
            (new PushOrderToFoodics($order->id))->handle(app(FoodicsClient::class));
        }
        $this->assertCount($calls, Http::recorded());

        // And the settle command leaves them alone: no job, no second alert.
        Queue::fake();
        $this->travel(5)->minutes();
        $this->settle();
        Queue::assertNothingPushed();
        $this->assertSame([$status, $status], [$paid->fresh()->status, $cash->fresh()->status]);
        $this->assertCritical(self::NEEDS_REFUND, 1, 'paid_order_' . $status);
    }

    public static function closedStatuses(): array
    {
        return ['cancelled' => ['cancelled'], 'voided' => ['voided']];
    }

    public function test_settle_leaves_an_order_foodics_took_without_an_id(): void
    {
        Http::fake(['*' => Http::response(['data' => ['check_number' => 4242]])]);
        $order = $this->order();
        $this->answer($order, $this->attempt($order), 'approved')->assertOk();
        $this->assertNull($order->fresh()->foodics_order_id);
        $this->assertNotNull($order->fresh()->foodics_pushed_at);
        Queue::fake();

        $this->travel(5)->minutes();
        $this->settle();
        Queue::assertNothingPushed();
    }

    public function test_an_order_with_attempts_cannot_be_deleted_for_good(): void
    {
        $this->actingAsOrderAdmin();
        $kept = $this->order();
        $this->attempt($kept);
        $free = $this->order(); // no attempt: nothing to keep
        $kept->delete();
        $free->delete();
        $page = fn () => Livewire::test(ListOrders::class)->filterTable('trashed', false);

        $page()->callAction(TestAction::make('forceDelete')->table($kept))->assertNotified(__('system.terminal_order_kept'));
        $this->assertNotNull(Order::withTrashed()->find($kept->id));

        $page()->selectTableRecords([$kept->id, $free->id])->callAction(TestAction::make('forceDelete')->table()->bulk());
        $shown = collect(session('filament.notifications'))->pluck('body')->implode(' ');
        $this->assertStringContainsString(__('system.terminal_order_kept'), $shown);
        $this->assertSame([$kept->id], Order::withTrashed()->pluck('id')->all());
        $this->assertSame($kept->id, KioskTerminalPayment::sole()->order_id);
    }

    public function test_odd_receipt_details_never_cost_the_outcome(): void
    {
        $this->fakeFoodics();
        $order = $this->order();
        $this->answer($order, $this->attempt($order), 'approved', [
            'reference' => 987654, 'rrn' => 123456789012, 'auth_code' => ['a' => 1], 'card_brand' => null,
            'card_last4' => '4111111111114242', 'terminal_id' => 7, 'message' => ['x'],
        ])->assertOk()->assertJsonPath('data.state', 'paid');

        $row = KioskTerminalPayment::sole();
        $this->assertSame(
            ['987654', '123456789012', null, null, null, '7', null],
            [$row->reference, $row->rrn, $row->auth_code, $row->card_brand, $row->card_last4, $row->terminal_id, $row->message]
        );
        foreach (['424', 'abcd', ['4242'], 42] as $last4) {
            $other = $this->order();
            $this->answer($other, $this->attempt($other), 'declined', ['card_last4' => $last4])->assertOk();
            $this->assertNull($other->terminalPayments()->sole()->card_last4);
        }
        $other = $this->order();
        $this->answer($other, $this->attempt($other), 'declined', ['card_last4' => 4242])->assertOk();
        $this->assertSame('4242', $other->terminalPayments()->sole()->card_last4);
    }

    public function test_an_old_key_replays_while_the_card_was_or_may_be_charged(): void
    {
        $this->fakeFoodics();
        $keys = ['paid' => 'key-paid', 'unresolved' => 'key-unresolved', 'awaiting' => 'key-awaiting'];
        $ids = [];
        foreach ($keys as $state => $key) {
            $order = Order::find($this->checkout([], $key)->assertCreated()->json('data.order_id'));
            $ids[$state] = $order->id;
            if ($state !== 'awaiting') {
                $attempt = $this->attempt($order);
                $state === 'paid' && $this->answer($order, $attempt, 'approved')->assertOk();
            }
        }

        $this->travel(25)->hours();
        foreach (['paid', 'unresolved'] as $state) {
            $this->checkout([], $keys[$state])->assertCreated()->assertHeader('Idempotent-Replayed', 'true')
                ->assertJsonPath('data.order_id', $ids[$state])->assertJsonPath('data.payment.state', $state);
        }
        $this->assertNotSame($ids['awaiting'], $this->checkout([], $keys['awaiting'])->assertCreated()->json('data.order_id'));
    }

    private function foodicsWebhook(array $order): void
    {
        config(['foodics.webhook_secret' => 'test-secret']);
        $body = json_encode(['event' => 'order.updated', 'data' => $order]);
        $this->call('POST', '/api/v1/webhooks/foodics/order-status', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_FOODICS_SIGNATURE' => hash_hmac('sha256', $body, 'test-secret'),
        ], $body)->assertOk();
    }

    private function actingAsOrderAdmin(): void
    {
        $admin = Admin::factory()->create();
        $admin->givePermissionTo(Permission::findOrCreate('manage_orders', 'admin'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin, 'admin');
    }

    public function test_unpaid_terminal_orders_are_not_counted_as_sales(): void
    {
        $this->fakeFoodics();
        $this->order();
        $sales = fn () => Order::where('status', '!=', 'cancelled')->tap(Order::withoutUnpaidTerminal(...))->count();
        $this->assertSame(0, $sales());

        $paid = $this->order();
        $this->answer($paid, $this->attempt($paid), 'approved')->assertOk();
        $this->checkout(['payment_method' => 'cash', 'terminal' => false, 'pos_code' => '1234'])->assertCreated();
        $this->assertSame(2, $sales());

        foreach (['SalesStatsWidget', 'OrdersChartWidget', 'OrdersByDayChartWidget', 'StoreRevenueChartWidget', 'TopStoresWidget', 'TopProductsWidget', 'RecentOrdersWidget'] as $widget) {
            Livewire::test('App\\Filament\\Widgets\\' . $widget)->assertOk();
        }
    }
}
