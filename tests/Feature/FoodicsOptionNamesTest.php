<?php

namespace Tests\Feature;

use App\Core\Models\Cart;
use App\Core\Models\Customer;
use App\Core\Models\FoodicsModifier;
use App\Core\Models\FoodicsModifierOption;
use App\Core\Models\Order;
use App\Core\Models\Product;
use App\Core\Models\Store;
use App\Http\Resources\Api\V1\CartResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Cart and order lines name the chosen Foodics options. */
class FoodicsOptionNamesTest extends TestCase
{
    use RefreshDatabase;

    private FoodicsModifierOption $milk;
    private FoodicsModifierOption $shot;

    protected function setUp(): void
    {
        parent::setUp();
        $group = FoodicsModifier::create(['foodics_id' => 'g', 'name_json' => ['en' => 'G'], 'is_active' => true]);
        $make = fn (string $id, string $en, string $ar, int $price, bool $active) => FoodicsModifierOption::create([
            'foodics_id' => $id, 'foodics_modifier_id' => $group->id,
            'name_json' => ['en' => $en, 'ar' => $ar], 'price' => $price, 'is_active' => $active,
        ]);
        $this->milk = $make('m', 'Full Cream Milk', 'لبن كامل الدسم', 0, true);
        $this->shot = $make('s', 'Double Espresso', 'دبل اسبريسو', 25, false);
    }

    private function order(Customer $customer, array $ids): Order
    {
        return Order::factory()->create([
            'customer_id' => $customer->id,
            'store_id' => Store::factory()->create()->id,
            'status' => 'completed',
            'items_snapshot' => [
                ['product_id' => null, 'item_type' => 'product', 'name' => 'Latte', 'quantity' => 1, 'price' => '100.00',
                    'configuration' => ['addons' => null, 'foodics_option_ids' => $ids]],
                ['product_id' => null, 'item_type' => 'product', 'name' => 'Water', 'quantity' => 1, 'price' => '10.00',
                    'configuration' => null],
            ],
        ]);
    }

    private function optionQueries(callable $call): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $call();
        DB::disableQueryLog();

        return count(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'foodics_modifier_options')));
    }

    public function test_order_items_name_the_options_and_skip_deleted_ones(): void
    {
        $customer = Customer::factory()->create();
        $order = $this->order($customer, [$this->shot->id, 999999, $this->milk->id]);

        $items = $this->actingAs($customer, 'api')->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()->json('data.items');

        $this->assertEquals([
            ['id' => $this->shot->id, 'name' => 'Double Espresso', 'price' => 25.0],
            ['id' => $this->milk->id, 'name' => 'Full Cream Milk', 'price' => 0.0],
        ], $items[0]['foodics_options']);
        $this->assertSame([], $items[1]['foodics_options']);
        // Existing fields are untouched.
        $this->assertSame([$this->shot->id, 999999, $this->milk->id], $items[0]['configuration']['foodics_option_ids']);
    }

    public function test_order_list_loads_all_option_names_in_one_query(): void
    {
        $customer = Customer::factory()->create();
        $this->order($customer, [$this->milk->id]);
        $this->order($customer, [$this->shot->id]);
        $this->order($customer, [999999]);

        $count = $this->optionQueries(function () use ($customer) {
            $this->actingAs($customer, 'api')->getJson('/api/v1/orders?status=past')
                ->assertOk()->assertJsonCount(3, 'data');
        });

        $this->assertSame(1, $count);
    }

    public function test_cart_items_name_the_options_in_the_request_language(): void
    {
        $product = Product::factory()->create();
        $cart = Cart::create([
            'customer_id' => Customer::factory()->create()->id,
            'store_id' => Store::factory()->create()->id,
        ]);
        foreach ([[$this->milk->id], [$this->shot->id, 999999]] as $ids) {
            $cart->items()->create([
                'product_id' => $product->id, 'item_type' => 'product', 'name' => 'Latte', 'quantity' => 1,
                'price' => 100, 'configuration' => ['foodics_option_ids' => $ids],
            ]);
        }
        app()->setLocale('ar');
        $cart->load('items');

        $data = [];
        $count = $this->optionQueries(function () use ($cart, &$data) {
            $data = json_decode(json_encode((new CartResource($cart))->resolve(request())), true);
        });

        $this->assertSame(1, $count);
        $this->assertSame('لبن كامل الدسم', $data['items'][0]['foodics_options'][0]['name']);
        $this->assertCount(1, $data['items'][1]['foodics_options']);
        $this->assertSame([$this->shot->id, 999999], $data['items'][1]['foodics_option_ids']);
    }
}
