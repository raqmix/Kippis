<?php

namespace Tests\Feature;

use App\Core\Models\Cart;
use App\Core\Models\CartItem;
use App\Core\Models\Customer;
use App\Core\Models\Order;
use App\Core\Models\PaymentMethod;
use App\Core\Models\Product;
use App\Core\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** /payment/apple-pay/process follows the same rules as /orders/checkout. */
class ApplePayProcessTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mastercard.merchant_id' => 'M', 'mastercard.api_username' => 'u', 'mastercard.api_password' => 'p',
            'mastercard.gateway' => 'https://gateway.test', 'mastercard.api_version' => '100',
        ]);
        Http::preventStrayRequests();
        $this->travelTo(now()->setTime(12, 0));
        PaymentMethod::create(['name' => 'Apple Pay', 'code' => 'apple_pay', 'is_active' => true]);
        $this->store = Store::factory()->create(['open_time' => '09:00', 'close_time' => '22:00']);
        $this->product = Product::factory()->create(['base_price' => 50]);
        $customer = Customer::factory()->create();
        $cart = Cart::factory()->create(['customer_id' => $customer->id, 'store_id' => $this->store->id]);
        CartItem::create([
            'cart_id' => $cart->id, 'product_id' => $this->product->id,
            'item_type' => 'product', 'name' => 'Latte', 'quantity' => 1, 'price' => 50,
        ]);
        $this->actingAs($customer, 'api');
    }

    private function process(): TestResponse
    {
        return $this->postJson('/api/v1/payment/apple-pay/process', [
            'payment_token' => ['paymentData' => ['data' => 'x']],
            'store_id' => $this->store->id,
        ]);
    }

    private function approve(): void
    {
        Http::fake(['gateway.test/*' => Http::response(['result' => 'SUCCESS'])]);
    }

    public function test_success_closes_the_cart_and_keeps_the_gateway_order_id_for_refunds(): void
    {
        $this->approve();

        $this->process()->assertOk()->assertJsonStructure(['data' => ['order_id', 'pickup_code', 'total']]);
        $this->assertNotNull(Cart::sole()->abandoned_at);
        $this->assertStringContainsString('/order/' . Order::sole()->gateway_order_id . '/', Http::recorded()[0][0]->url());

        $this->process()->assertStatus(422)->assertJsonPath('error.code', 'CART_EMPTY');
        Http::assertSentCount(1);
    }

    public function test_closed_branch_is_not_charged(): void
    {
        $this->approve();
        $this->store->update(['open_time' => '18:00']);

        $this->process()->assertStatus(422)->assertJsonPath('error.code', 'BRANCH_CLOSED');
        Http::assertNothingSent();
    }

    public function test_unavailable_item_is_not_charged(): void
    {
        $this->approve();
        DB::table('product_store')->insert([
            'product_id' => $this->product->id, 'store_id' => $this->store->id, 'is_available' => false,
        ]);

        $this->process()->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_declined_payment_can_be_retried_at_once(): void
    {
        Http::fakeSequence()
            ->push(['result' => 'FAILURE', 'response' => ['gatewayCode' => 'DECLINED']])
            ->push(['result' => 'SUCCESS']);

        $this->process()->assertStatus(402)->assertJsonPath('error.code', 'PAYMENT_FAILED');
        $this->process()->assertOk();
    }

    public function test_unanswered_charge_is_not_repeated(): void
    {
        $sent = 0;
        Http::fake(function () use (&$sent) {
            $sent++;
            throw new ConnectionException('cURL error 28');
        });

        $this->process()->assertStatus(502)->assertJsonPath('error.code', 'PAYMENT_UNCONFIRMED');
        $this->process()->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_IN_PROGRESS');
        $this->assertSame(1, $sent);
    }
}
