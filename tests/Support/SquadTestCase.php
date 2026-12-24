<?php

namespace Tests\Support;

use App\Core\Models\Customer;
use App\Core\Models\Order;
use App\Core\Models\PaymentMethod;
use App\Core\Models\Product;
use App\Core\Models\SquadMember;
use App\Core\Models\SquadPayment;
use App\Core\Models\SquadSession;
use App\Core\Models\Store;
use App\Services\MastercardPaymentService;
use App\Services\SquadOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** A squad of a host (item 50.00) and a guest (item 30.50) on a fake MPGS. */
abstract class SquadTestCase extends TestCase
{
    use RefreshDatabase;

    protected FakeMpgs $gateway;
    protected Store $store;
    protected Customer $host;
    protected Customer $guest;
    protected Product $latte;
    protected Product $tea;
    protected SquadSession $squad;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(12, 0)); // branches are open at noon

        config([
            'mastercard.merchant_id'  => 'TESTMERCHANT',
            'mastercard.api_username' => null,
            'mastercard.api_password' => 'x',
            'mastercard.gateway'      => 'https://gateway.test',
            'mastercard.api_version'  => '100',
            'mastercard.currency'     => 'EGP',
            'mastercard.frontend_url' => 'https://front.test',
            'app.url'                 => 'https://api.test',
        ]);
        Http::preventStrayRequests();
        Http::fake(['gateway.test/*/session' => fn () => Http::response(['session' => ['id' => 'SESSION' . fake()->unique()->numerify('########')]])]);

        $this->gateway = new FakeMpgs();
        $this->app->instance(MastercardPaymentService::class, $this->gateway);

        PaymentMethod::create(['name' => 'Card', 'code' => 'card', 'is_active' => true]);
        $this->store = Store::factory()->create();
        $this->host  = Customer::factory()->create();
        $this->guest = Customer::factory()->create();
        $this->latte = $this->product(50.00);
        $this->tea   = $this->product(30.50);

        $service = $this->service();
        $this->squad = $service->createSession($this->host);
        $service->joinSession($this->guest, $this->squad->invite_code);
        $service->addItem($this->member($this->host), ['product_id' => $this->latte->id]);
        $service->addItem($this->member($this->guest), ['product_id' => $this->tea->id]);
    }

    protected function service(): SquadOrderService
    {
        return app(SquadOrderService::class);
    }

    protected function product(float $price, array $attributes = []): Product
    {
        $product = Product::factory()->create(['base_price' => $price] + $attributes);
        $product->stores()->attach($this->store->id, ['is_available' => true]);

        return $product;
    }

    protected function member(Customer $customer): SquadMember
    {
        return SquadMember::where('squad_session_id', $this->squad->id)->where('customer_id', $customer->id)->firstOrFail();
    }

    protected function share(Customer $customer): SquadPayment
    {
        return SquadPayment::where('squad_member_id', $this->member($customer)->id)->firstOrFail();
    }

    protected function api(Customer $as, string $method, string $path = '', array $body = []): TestResponse
    {
        return $this->actingAs($as, 'api')->json($method, "/api/v1/squad/{$this->squad->id}{$path}", $body);
    }

    protected function checkout(): TestResponse
    {
        return $this->api($this->host, 'POST', '/checkout', ['store_id' => $this->store->id]);
    }

    protected function startPay(Customer $as): string
    {
        return $this->api($as, 'POST', '/pay')->assertOk()->json('data.payment.idempotency_key');
    }

    protected function verify(Customer $as, string $key): TestResponse
    {
        return $this->api($as, 'POST', '/pay/verify', [
            'idempotency_key' => $key,
            'browser_details' => ['colorDepth' => 24, 'language' => 'ar-EG', 'screenHeight' => 800, 'screenWidth' => 400, 'timeZone' => -120],
        ]);
    }

    protected function pay(Customer $as): TestResponse
    {
        return $this->verify($as, $this->startPay($as));
    }

    /** Sent by the member's bank after the challenge. */
    protected function bankReturn(Customer $customer, string $recommendation = 'PROCEED'): TestResponse
    {
        return $this->post(
            '/api/v1/payment/mastercard/squad-3ds-return/' . $this->share($customer)->gateway_order_id,
            ['response_gatewayRecommendation' => $recommendation]
        );
    }

    protected function squadStatus(): string
    {
        return $this->squad->fresh()->status;
    }

    protected function onlyOrder(): Order
    {
        $this->assertSame(1, Order::count());

        return Order::firstOrFail();
    }
}
