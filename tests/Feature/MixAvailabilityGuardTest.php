<?php

namespace Tests\Feature;

use App\Core\Models\Customer;
use App\Core\Models\FoodicsModifier;
use App\Core\Models\FoodicsModifierOption;
use App\Core\Models\PaymentMethod;
use App\Core\Models\Product;
use App\Core\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A mix whose product the branch switched off must not be sold there. */
class MixAvailabilityGuardTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Product $mix;

    private FoodicsModifierOption $option;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::factory()->create([
            'open_time' => null, 'close_time' => null, 'is_active' => true,
            'receive_online_orders' => true, 'kiosk_api_key' => hash('sha256', 'k'),
        ]);
        $this->mix = Product::factory()->create(['foodics_id' => 'fd-mix']);
        config(['mix.foodics_product_id' => $this->mix->id]);
        $group = FoodicsModifier::create(['foodics_id' => 'g', 'name_json' => ['en' => 'G'], 'is_active' => true]);
        $this->option = FoodicsModifierOption::create(['foodics_id' => 'o', 'foodics_modifier_id' => $group->id, 'name_json' => ['en' => 'O'], 'price' => 5, 'is_active' => true]);
        PaymentMethod::create(['name' => 'Cash', 'code' => 'cash', 'is_active' => true]);
        PaymentMethod::create(['name' => 'Card', 'code' => 'card', 'is_active' => true]);
    }

    private function app(?array $configuration = null, ?callable $beforePay = null)
    {
        $this->actingAs(Customer::factory()->create(), 'api')->withHeaders(['X-Kippis-Platform' => 'ios']);
        $this->postJson('/api/v1/cart/items', [
            'item_type' => 'mix', 'quantity' => 1, 'store_id' => $this->store->id, 'name' => 'My Mix',
            'configuration' => $configuration ?? ['foodics_option_ids' => [$this->option->id]],
        ])->assertStatus(201);
        $beforePay && $beforePay();

        return $this->postJson('/api/v1/orders/checkout', [
            'payment_method_id' => PaymentMethod::where('code', 'cash')->value('id'), 'store_id' => $this->store->id,
        ]);
    }

    private function kiosk()
    {
        return $this->withHeaders(['X-Store-ID' => (string) $this->store->id, 'X-Kiosk-API-Key' => 'k'])
            ->postJson('/api/v1/kiosk/orders/checkout', ['payment_method' => 'card', 'items' => [[
                'item_type' => 'mix', 'name' => 'My Mix', 'quantity' => 1,
                'configuration' => ['foodics_option_ids' => [$this->option->id]],
            ]]]);
    }

    public function test_mix_switched_off_at_branch_is_rejected(): void
    {
        $this->mix->stores()->attach($this->store->id, ['is_available' => false]);

        foreach ([$this->app(), $this->kiosk()] as $response) {
            $response->assertStatus(422)
                ->assertJsonPath('error.code', 'ITEMS_UNAVAILABLE')
                ->assertJsonPath('error.product_ids', [$this->mix->id]);
            $this->assertStringContainsString('My Mix', $response->json('error.message'));
        }
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_available_mix_is_accepted(): void
    {
        $this->mix->stores()->attach($this->store->id, ['is_available' => true]);

        $this->app()->assertStatus(201);
        $this->kiosk()->assertStatus(201);
    }

    public function test_mix_shared_from_another_branch_is_still_accepted(): void
    {
        $this->mix->stores()->attach(Store::factory()->create()->id, ['is_available' => true]);

        $this->app()->assertStatus(201);
        $this->kiosk()->assertStatus(201);
    }

    public function test_branch_with_its_own_mix_row_uses_that_row(): void
    {
        $this->mix->stores()->attach($this->store->id, ['is_available' => false]);
        Product::factory()->create(['foodics_id' => 'fd-mix'])
            ->stores()->attach($this->store->id, ['is_available' => true]);

        $this->app()->assertStatus(201);
    }

    public function test_draft_mix_product_is_still_accepted(): void
    {
        $this->mix->forceFill(['is_draft' => true])->save();

        $this->app()->assertStatus(201);
    }

    public function test_mix_with_base_switched_off_is_rejected(): void
    {
        $base = Product::factory()->create(['product_kind' => 'mix_base']);
        $base->stores()->attach($this->store->id, ['is_available' => true]);

        $this->app(['base_id' => $base->id], fn () => $base->stores()->updateExistingPivot($this->store->id, ['is_available' => false]))
            ->assertStatus(422)->assertJsonPath('error.product_ids', [$base->id]);
    }

    public function test_mix_made_inactive_after_adding_is_rejected(): void
    {
        $this->app(null, fn () => $this->mix->update(['is_active' => false]))
            ->assertStatus(422)->assertJsonPath('error.code', 'ITEMS_UNAVAILABLE');
    }
}
