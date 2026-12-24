<?php

namespace Tests\Feature;

use App\Core\Models\CartItem;
use App\Core\Models\Customer;
use App\Core\Models\FoodicsModifier;
use App\Core\Models\FoodicsModifierOption;
use App\Core\Models\Order;
use App\Core\Models\Product;
use App\Core\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Reordering a drink keeps its paid Foodics extras, and their price. */
class ReorderExtrasTest extends TestCase
{
    use RefreshDatabase;

    private function reorder(bool $secondActive): CartItem
    {
        $customer = Customer::factory()->create();
        $product = Product::factory()->create(['base_price' => 100]);
        $group = FoodicsModifier::create(['foodics_id' => 'g', 'name_json' => ['en' => 'G'], 'is_active' => true]);
        [$a, $b] = array_map(fn ($o) => FoodicsModifierOption::create([
            'foodics_id' => $o[0], 'foodics_modifier_id' => $group->id, 'name_json' => ['en' => $o[0]], 'price' => $o[1], 'is_active' => $o[2],
        ]), [['a', 15, true], ['b', 7, $secondActive]]);
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'store_id' => Store::factory()->create()->id,
            'status' => 'completed',
            'items_snapshot' => [[
                'product_id' => $product->id, 'item_type' => 'product', 'name' => 'Latte', 'quantity' => 1, 'price' => 122,
                'modifiers' => null, 'configuration' => ['addons' => null, 'foodics_option_ids' => [$a->id, $b->id]], 'note' => 'Less ice',
            ]],
        ]);

        $this->actingAs($customer, 'api')->withHeaders(['X-Kippis-Platform' => 'ios'])
            ->postJson("/api/v1/orders/{$order->id}/reorder")->assertStatus(201);
        $item = CartItem::sole();
        $this->assertSame($secondActive ? [$a->id, $b->id] : [$a->id], $item->configuration['foodics_option_ids']);
        $this->assertSame('Less ice', $item->note);

        return $item;
    }

    public function test_reorder_keeps_extras_and_price(): void
    {
        $this->assertEquals(122.0, (float) $this->reorder(true)->price);
    }

    public function test_reorder_drops_extras_that_were_switched_off(): void
    {
        $this->assertEquals(115.0, (float) $this->reorder(false)->price);
    }
}
