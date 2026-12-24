<?php

namespace Tests\Feature;

use App\Core\Models\Customer;
use App\Core\Models\FoodicsModifier;
use App\Core\Models\FoodicsModifierOption;
use App\Core\Models\Order;
use App\Core\Models\PaymentMethod;
use App\Core\Models\Product;
use App\Core\Models\Store;
use App\Jobs\PushOrderToFoodics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The customer's item note must reach the order and the kitchen ticket. */
class OrderNotesTest extends TestCase
{
    use RefreshDatabase;

    private function foodicsLines(Order $order): array
    {
        $map = new \ReflectionMethod(PushOrderToFoodics::class, 'mapToFoodicsPayload');

        return $map->invoke(new PushOrderToFoodics($order->id), $order, 'branch-1')['products'];
    }

    private function appOrder(array $line): Order
    {
        $store = Store::factory()->create(['open_time' => null, 'close_time' => null]);
        $cash = PaymentMethod::create(['name' => 'Cash', 'code' => 'cash', 'is_active' => true]);
        $this->actingAs(Customer::factory()->create(), 'api')->withHeaders(['X-Kippis-Platform' => 'ios']);
        $this->postJson('/api/v1/cart/items', $line + ['quantity' => 1, 'store_id' => $store->id])->assertStatus(201);
        $id = $this->postJson('/api/v1/orders/checkout', ['payment_method_id' => $cash->id, 'store_id' => $store->id])
            ->assertStatus(201)->json('data.order_id');

        return Order::findOrFail($id);
    }

    public function test_product_note_reaches_order_and_kitchen(): void
    {
        $product = Product::factory()->create(['foodics_id' => 'fd-1']);
        $order = $this->appOrder(['item_type' => 'product', 'product_id' => $product->id, 'note' => 'Nut allergy']);

        $this->assertSame('Nut allergy', $order->items_snapshot[0]['note']);
        $line = $this->foodicsLines($order)[0];
        $this->assertSame('Nut allergy', $line['kitchen_notes']);
        $this->assertArrayNotHasKey('notes', $line);
    }

    public function test_mix_note_reaches_order_and_kitchen(): void
    {
        $mix = Product::factory()->create(['foodics_id' => 'fd-mix']);
        config(['mix.foodics_product_id' => $mix->id]);
        $group = FoodicsModifier::create(['foodics_id' => 'g', 'name_json' => ['en' => 'G'], 'is_active' => true]);
        $option = FoodicsModifierOption::create(['foodics_id' => 'o', 'foodics_modifier_id' => $group->id, 'name_json' => ['en' => 'O'], 'price' => 5, 'is_active' => true]);
        $order = $this->appOrder(['item_type' => 'mix', 'configuration' => ['foodics_option_ids' => [$option->id]], 'note' => 'No dairy']);

        $this->assertSame('No dairy', $this->foodicsLines($order)[0]['kitchen_notes']);
    }

    public function test_kiosk_note_reaches_kitchen(): void
    {
        PaymentMethod::create(['name' => 'Card', 'code' => 'card', 'is_active' => true]);
        $store = Store::factory()->create(['is_active' => true, 'receive_online_orders' => true, 'kiosk_api_key' => hash('sha256', 'k')]);
        $product = Product::factory()->create(['foodics_id' => 'fd-1']);
        $this->withHeaders(['X-Store-ID' => (string) $store->id, 'X-Kiosk-API-Key' => 'k'])
            ->postJson('/api/v1/kiosk/orders/checkout', ['payment_method' => 'card', 'items' => [
                ['product_id' => $product->id, 'item_type' => 'product', 'name' => 'Latte', 'quantity' => 1, 'note' => 'Less ice'],
            ]])->assertStatus(201);

        $this->assertSame('Less ice', $this->foodicsLines(Order::latest('id')->first())[0]['kitchen_notes']);
    }

    public function test_long_note_is_cut_visibly_for_the_kitchen_only(): void
    {
        $note = str_repeat('ح', 1000);
        $product = Product::factory()->create(['foodics_id' => 'fd-1']);
        $order = $this->appOrder(['item_type' => 'product', 'product_id' => $product->id, 'note' => $note]);

        $this->assertSame($note, $order->items_snapshot[0]['note']);
        $sent = $this->foodicsLines($order)[0]['kitchen_notes'];
        $this->assertLessThanOrEqual(255, mb_strlen($sent));
        $this->assertStringEndsWith('[NOTE CUT]', $sent);
    }

    public function test_no_note_is_sent_as_null(): void
    {
        $product = Product::factory()->create(['foodics_id' => 'fd-1']);
        $order = $this->appOrder(['item_type' => 'product', 'product_id' => $product->id]);

        $this->assertNull($this->foodicsLines($order)[0]['kitchen_notes']);
    }

    public function test_prune_removes_notes_from_old_orders(): void
    {
        $product = Product::factory()->create();
        $order = $this->appOrder(['item_type' => 'product', 'product_id' => $product->id, 'note' => 'Nut allergy']);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => now()->subYears(6)]);

        $this->artisan('data:prune')->assertSuccessful();

        $this->assertNotNull($order->fresh()->anonymized_at);
        $this->assertNull($order->fresh()->items_snapshot[0]['note']);
    }
}
