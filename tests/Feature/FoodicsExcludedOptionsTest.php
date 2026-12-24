<?php

namespace Tests\Feature;

use App\Core\Models\CartItem;
use App\Core\Models\Customer;
use App\Core\Models\FoodicsModifier;
use App\Core\Models\FoodicsModifierOption;
use App\Core\Models\Order;
use App\Core\Models\Product;
use App\Core\Models\Store;
use App\Http\Resources\Api\V1\ProductResource;
use App\Jobs\PushOrderToFoodics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Foodics can block an extra for one product, and refuses an order that contains it. */
class FoodicsExcludedOptionsTest extends TestCase
{
    use RefreshDatabase;

    private FoodicsModifierOption $small;

    private FoodicsModifierOption $large;

    private function drink(array $pivot): Product
    {
        $group = FoodicsModifier::firstOrCreate(['foodics_id' => 'can'], ['name_json' => ['en' => 'Plastic Can']]);
        [$this->small, $this->large] = array_map(fn ($o) => FoodicsModifierOption::firstOrCreate(['foodics_id' => $o[0]], [
            'foodics_modifier_id' => $group->id, 'name_json' => ['en' => $o[0]], 'price' => $o[1], 'sort_order' => $o[1], 'is_active' => true,
        ]), [['330', 15], ['500', 20]]);
        $product = Product::factory()->create(['base_price' => 165]);
        $product->foodicsModifiers()->attach($group->id, $pivot + ['minimum_options' => 0, 'maximum_options' => 1]);

        return $product;
    }

    private function menu(Product $product): array
    {
        $product->load('foodicsModifiers.activeOptions');
        $data = (new ProductResource($product))->resolve(request());

        return array_column(collect($data)->first(fn ($v) => is_array($v) && isset($v[0]['maximum_options']))[0]['options'], 'id');
    }

    public function test_blocked_extra_is_hidden_only_on_that_product(): void
    {
        $blocked = $this->drink(['excluded_option_ids' => json_encode(['330'])]);
        $free = $this->drink(['excluded_option_ids' => null]);

        $this->assertSame([$this->large->id], $this->menu($blocked));
        $this->assertSame([$this->small->id, $this->large->id], $this->menu($free));
    }

    public function test_mix_sections_hide_the_blocked_extra(): void
    {
        config(['mix.foodics_product_uuid' => null, 'mix.foodics_product_id' => $this->drink(['excluded_option_ids' => json_encode(['330'])])->id]);

        $body = $this->getJson('/api/v1/mix/options')->assertOk()->getContent();

        $this->assertStringContainsString('"name_en":"500"', $body);
        $this->assertStringNotContainsString('"name_en":"330"', $body);
    }

    public function test_required_default_is_never_a_blocked_extra(): void
    {
        $product = $this->drink(['minimum_options' => 1, 'default_option_ids' => json_encode(['330']), 'excluded_option_ids' => json_encode(['330'])]);
        $items = [['product_id' => $product->id, 'configuration' => null]];

        $job = (new \ReflectionClass(PushOrderToFoodics::class))->newInstanceWithoutConstructor();
        $fill = new \ReflectionMethod($job, 'fillRequiredModifierDefaults');
        $fill->invokeArgs($job, [&$items]);

        $this->assertSame([$this->large->id], $items[0]['configuration']['foodics_default_option_ids']);
    }

    public function test_reorder_drops_the_blocked_extra_and_its_price(): void
    {
        $product = $this->drink(['excluded_option_ids' => json_encode(['330'])]);
        $customer = Customer::factory()->create();
        $order = Order::factory()->create([
            'customer_id' => $customer->id, 'store_id' => Store::factory()->create()->id, 'status' => 'completed',
            'items_snapshot' => [[
                'product_id' => $product->id, 'item_type' => 'product', 'name' => 'Bussin', 'quantity' => 1, 'price' => 180,
                'modifiers' => null, 'configuration' => ['foodics_option_ids' => [$this->small->id]], 'note' => null,
            ]],
        ]);

        $this->actingAs($customer, 'api')->withHeaders(['X-Kippis-Platform' => 'ios'])
            ->postJson("/api/v1/orders/{$order->id}/reorder")->assertStatus(201);

        $item = CartItem::sole();
        $this->assertEquals(165.0, (float) $item->price);
        $this->assertEmpty($item->configuration['foodics_option_ids'] ?? []);
    }
}
