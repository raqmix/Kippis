<?php

namespace Tests\Feature;

use App\Core\Models\Cart;
use App\Core\Models\CartItem;
use App\Core\Models\Customer;
use App\Core\Models\Order;
use App\Core\Models\PaymentMethod;
use App\Core\Models\Product;
use App\Core\Models\Store;
use App\Core\Repositories\OrderRepository;
use App\Services\MastercardPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** One cart = at most one charge and one order, whichever flows race for it. */
class CartPaymentOnceTest extends TestCase
{
    use RefreshDatabase;

    private const DECLINED = ['success' => false, 'outcome' => 'declined', 'error' => 'PAY_FAILED', 'message' => 'Declined', 'status' => 402];

    private const RETURN_URL = '/api/v1/payment/mastercard/3ds-return/ord_old';

    private Customer $customer;

    private Store $store;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mastercard.frontend_url' => 'https://front.test']);
        foreach (['card', 'apple_pay', 'cash'] as $code) {
            PaymentMethod::create(['name' => $code, 'code' => $code, 'is_active' => true]);
        }
        $this->store = Store::factory()->create(['open_time' => null, 'close_time' => null]);
        $this->product = Product::factory()->create(['base_price' => 50]);
        $this->customer = Customer::factory()->create();
        $this->actingAs($this->customer, 'api');
        $this->newCart();
    }

    private function newCart(): Cart
    {
        $cart = Cart::factory()->create(['customer_id' => $this->customer->id, 'store_id' => $this->store->id]);
        CartItem::create([
            'cart_id' => $cart->id, 'product_id' => $this->product->id,
            'item_type' => 'product', 'name' => 'Latte', 'quantity' => 1, 'price' => 50,
        ]);

        return $cart;
    }

    private function checkout(string $method, ?string $key = null): TestResponse
    {
        return $this->postJson('/api/v1/orders/checkout', [
            'payment_method_id' => PaymentMethod::where('code', $method)->value('id'),
            'store_id' => $this->store->id,
            'mastercard_session_id' => 'SESSION1',
        ], $key ? ['Idempotency-Key' => $key] : []);
    }

    private function gateway(): MockInterface
    {
        return $this->mock(MastercardPaymentService::class);
    }

    /** A challenge the customer started for this cart and has not finished. */
    private function pendingChallenge(array $extra = []): void
    {
        Cache::put('mpgs_pending_ord_old', $extra + [
            'customer_id' => $this->customer->id,
            'payment_method_id' => PaymentMethod::where('code', 'card')->value('id'),
            'store_id' => $this->store->id, 'session_id' => 'S', 'gateway_order_id' => 'ord_old',
            'amount' => '50.00', 'currency' => 'EGP', 'idempotency_key' => null,
        ], now()->addMinutes(30));
    }

    /** Run $second while the first checkout is waiting for the gateway. */
    private function duringCharge(callable $second, array $result = ['success' => true], ?string $key = null): array
    {
        $charges = 0;
        $answer = null;
        $this->gateway()->shouldReceive('pay')->andReturnUsing(function () use (&$charges, &$answer, $second, $result) {
            if (++$charges === 1) {
                $answer = $second();
            }

            return $result;
        });

        return [$this->checkout('apple_pay', $key), $answer, &$charges];
    }

    #[TestWith(['apple_pay'])]
    #[TestWith(['cash'])]
    public function test_second_payment_during_a_charge_is_refused(string $method): void
    {
        [$first, $second, $charges] = $this->duringCharge(fn () => $this->checkout($method));

        $first->assertStatus(201);
        $second->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_IN_PROGRESS');
        $this->assertStringContainsString('already being processed', $second->json('error.message'));
        $this->assertSame(1, $charges);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_bank_check_returning_during_another_charge_is_not_charged(): void
    {
        $this->pendingChallenge();
        [$first, $second, $charges] = $this->duringCharge(fn () => $this->post(self::RETURN_URL));

        $first->assertStatus(201);
        $second->assertSee('payment_error=payment_in_progress', false);
        $this->assertSame(1, $charges);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_same_key_during_a_charge_is_told_to_ask_again_then_gets_the_order(): void
    {
        // 503 is what the app reads as "no answer yet": it keeps the key.
        [$first, $second, $charges] = $this->duringCharge(fn () => $this->checkout('apple_pay', 'k1'), key: 'k1');

        $second->assertStatus(503)->assertJsonPath('error.code', 'PAYMENT_IN_PROGRESS');
        $this->checkout('apple_pay', 'k1')->assertStatus(201)
            ->assertJsonPath('data.order_id', $first->json('data.order_id'));
        $this->assertSame(1, $charges);
    }

    public function test_declined_payment_can_be_retried_at_once(): void
    {
        $this->gateway()->shouldReceive('pay')->twice()->andReturn(self::DECLINED, ['success' => true]);

        $this->checkout('apple_pay')->assertStatus(402)->assertJsonPath('error.code', 'PAY_FAILED');
        $this->checkout('apple_pay')->assertStatus(201);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_abandoned_bank_check_does_not_block_a_retry_and_is_never_charged_later(): void
    {
        $gateway = $this->gateway();
        $gateway->shouldReceive('initiateAuthentication')->andReturn(['success' => true, 'authentication_required' => true]);
        $gateway->shouldReceive('authenticatePayer')->once()->andReturnUsing(function (string $ref) use (&$oldRef) {
            $oldRef = $ref;

            return ['success' => true, 'requires_redirect' => true, 'redirect_html' => 'x'];
        });
        $gateway->shouldReceive('pay')->once()->andReturn(['success' => true]);

        $this->checkout('card')->assertOk()->assertJsonPath('data.requires_3ds', true);
        $this->checkout('apple_pay')->assertStatus(201);
        // Same items, same price, but a different purchase.
        $this->newCart();

        $this->post('/api/v1/payment/mastercard/3ds-return/' . $oldRef)->assertSee('payment_error=price_changed', false);
        $this->assertDatabaseCount('orders', 1);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_unanswered_charge_is_not_repeated(bool $timeout): void
    {
        $this->gateway()->shouldReceive('pay')->once()->andReturnUsing(fn () => $timeout
            ? throw new \RuntimeException('cURL error 28: timed out')
            : ['success' => false, 'outcome' => 'unknown', 'message' => 'cURL error', 'status' => 500]);

        $first = $this->checkout('apple_pay')->assertStatus(502)->assertJsonPath('error.code', 'PAYMENT_UNCONFIRMED');
        $this->assertStringNotContainsString('cURL', $first->getContent());
        $this->checkout('apple_pay')->assertStatus(409);
        $this->checkout('cash')->assertStatus(409);
        $this->assertDatabaseCount('orders', 0);

        $this->travel(16)->minutes();
        $this->checkout('cash')->assertStatus(201);
    }

    public function test_unanswered_charge_after_the_bank_check_is_not_repeated(): void
    {
        $this->pendingChallenge();
        $this->gateway()->shouldReceive('pay')->once()->andThrow(new \RuntimeException('timed out'));

        $this->post(self::RETURN_URL)->assertOk()->assertSee('payment_error=payment_unconfirmed', false);
        $this->checkout('apple_pay')->assertStatus(409);
    }

    public function test_charged_cart_whose_order_failed_is_not_charged_again(): void
    {
        $this->gateway()->shouldReceive('pay')->once()->andReturn(['success' => true]);
        $this->partialMock(OrderRepository::class)->shouldReceive('createFromCart')->andThrow(new \RuntimeException('db'));

        $this->checkout('apple_pay')->assertStatus(500);
        $this->checkout('apple_pay')->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_IN_PROGRESS');
    }

    public function test_refused_checkout_does_not_hold_the_cart(): void
    {
        $this->travelTo(now()->setTime(12, 0));
        $this->store->update(['open_time' => '18:00', 'close_time' => '22:00']);
        $this->checkout('cash')->assertJsonPath('error.code', 'BRANCH_CLOSED');
        $this->store->update(['open_time' => '09:00']);
        $this->checkout('cash')->assertStatus(201);
    }

    public function test_order_and_closed_cart_are_saved_together(): void
    {
        $this->checkout('cash')->assertStatus(201);
        $this->assertNotNull(Cart::sole()->abandoned_at);
    }
}
