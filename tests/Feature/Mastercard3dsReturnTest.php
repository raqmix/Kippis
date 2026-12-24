<?php

namespace Tests\Feature;

use App\Core\Models\Cart;
use App\Core\Models\CartItem;
use App\Core\Models\Customer;
use App\Core\Models\Order;
use App\Core\Models\PaymentMethod;
use App\Core\Models\Product;
use App\Core\Models\Store;
use App\Services\MastercardPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** One 3DS challenge = one charge and one order, however often it returns. */
class Mastercard3dsReturnTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/payment/mastercard/3ds-return/ord_test_1';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mastercard.frontend_url' => 'https://front.test']);
        $customer = Customer::factory()->create();
        $cart = Cart::factory()->create(['customer_id' => $customer->id, 'store_id' => Store::factory()->create()->id]);
        CartItem::create([
            'cart_id' => $cart->id, 'product_id' => Product::factory()->create(['base_price' => 50])->id,
            'item_type' => 'product', 'name' => 'Latte', 'quantity' => 1, 'price' => 50,
        ]);
        Cache::put('mpgs_pending_ord_test_1', [
            'customer_id' => $customer->id,
            'payment_method_id' => PaymentMethod::create(['name' => 'Card', 'code' => 'card', 'is_active' => true])->id,
            'store_id' => $cart->store_id, 'session_id' => 'S', 'gateway_order_id' => 'ord_test_1',
            'amount' => '50.00', 'currency' => 'EGP', 'idempotency_key' => null,
        ], now()->addMinutes(30));
    }

    public function test_repeated_return_lands_on_the_same_order_without_a_new_charge(): void
    {
        $this->mock(MastercardPaymentService::class)->shouldReceive('pay')->once()->andReturn(['success' => true]);

        $first = $this->post(self::URL)->assertOk();
        $second = $this->post(self::URL)->assertOk();

        $order = Order::sole();
        // Compare the redirect, not the whole page: Livewire may add its assets to either one.
        $redirect = "window.top.location.href=\"https://front.test/orders/{$order->id}?success=true\"";
        $this->assertStringContainsString($redirect, $first->getContent());
        $this->assertStringContainsString($redirect, $second->getContent());
    }

    public function test_return_arriving_during_the_charge_does_not_charge_or_order_again(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $calls = 0;
        $during = null;
        $this->mock(MastercardPaymentService::class)->shouldReceive('pay')->andReturnUsing(function () use (&$calls, &$during) {
            if (++$calls === 1) {
                // The second return arrives while the first is at the gateway.
                // It can only wait here, so it runs into the lock timeout.
                $during = $this->post(self::URL)->getContent();
            }

            return ['success' => true];
        });

        $this->post(self::URL)->assertSee('success=true', false);

        $this->assertSame(1, $calls);
        $this->assertStringContainsString('payment_error=order_failed', $during);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_failed_authentication_is_not_charged(): void
    {
        $this->mock(MastercardPaymentService::class)->shouldNotReceive('pay');

        $this->post(self::URL, ['response_gatewayRecommendation' => 'DO_NOT_PROCEED'])
            ->assertSee('payment_error=authentication_failed', false);
        $this->post(self::URL)->assertSee('payment_error=session_expired', false);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_price_changed_during_the_challenge_is_not_charged(): void
    {
        $this->mock(MastercardPaymentService::class)->shouldNotReceive('pay');
        CartItem::sole()->update(['quantity' => 2]);

        $this->post(self::URL)->assertSee('payment_error=price_changed', false);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_first_order_offer_used_up_during_the_challenge_is_not_charged(): void
    {
        $cart = Cart::sole();
        $cart->update(['platform' => 'mobile']);
        $cart->recalculate();
        $agreed = number_format((float) $cart->fresh()->total, 2, '.', '');
        $this->assertSame('35.00', $agreed);
        Cache::put('mpgs_pending_ord_test_1', ['amount' => $agreed] + Cache::get('mpgs_pending_ord_test_1'), now()->addMinutes(30));
        $this->mock(MastercardPaymentService::class)->shouldNotReceive('pay');
        Order::factory()->create(['customer_id' => $cart->customer_id, 'store_id' => $cart->store_id, 'status' => 'received']);

        $this->post(self::URL)->assertSee('payment_error=price_changed', false);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_cart_emptied_during_the_challenge_is_not_charged(): void
    {
        $this->mock(MastercardPaymentService::class)->shouldNotReceive('pay');
        CartItem::query()->delete();

        $this->post(self::URL)->assertSee('payment_error=price_changed', false);
        $this->assertDatabaseCount('orders', 0);
    }
}
