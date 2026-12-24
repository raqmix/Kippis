<?php

namespace Tests\Feature;

use App\Core\Models\Customer;
use App\Core\Models\Order;
use App\Core\Models\PaymentMethod;
use App\Core\Models\Product;
use App\Core\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Opening hours are those of the branch the order goes to, not the cart's. */
class CheckoutRequestedBranchTest extends TestCase
{
    use RefreshDatabase;

    private Store $open;

    private Store $closed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(12, 0));
        $this->open = Store::factory()->create(['open_time' => '09:00', 'close_time' => '22:00']);
        $this->closed = Store::factory()->create(['open_time' => '18:00', 'close_time' => '22:00']);
    }

    private function checkout(Store $cartStore, ?Store $requested)
    {
        $cash = PaymentMethod::create(['name' => 'Cash', 'code' => 'cash', 'is_active' => true]);
        $product = Product::factory()->create();
        $this->actingAs(Customer::factory()->create(), 'api')->withHeaders(['X-Kippis-Platform' => 'ios']);
        $this->postJson('/api/v1/cart/items', ['item_type' => 'product', 'product_id' => $product->id, 'quantity' => 1, 'store_id' => $cartStore->id])
            ->assertStatus(201);

        return $this->postJson('/api/v1/orders/checkout', array_filter([
            'payment_method_id' => $cash->id,
            'store_id' => $requested?->id,
        ]));
    }

    public function test_requested_branch_open_cart_branch_closed_is_accepted(): void
    {
        $this->checkout($this->closed, $this->open)->assertStatus(201);
        $this->assertSame($this->open->id, (int) Order::first()->store_id);
    }

    public function test_requested_branch_closed_cart_branch_open_is_rejected(): void
    {
        $this->checkout($this->open, $this->closed)
            ->assertStatus(422)->assertJsonPath('error.code', 'BRANCH_CLOSED');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_without_store_id_the_cart_branch_is_checked(): void
    {
        $this->checkout($this->closed, null)
            ->assertStatus(422)->assertJsonPath('error.code', 'BRANCH_CLOSED');
    }
}
