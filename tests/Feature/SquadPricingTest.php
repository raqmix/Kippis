<?php

namespace Tests\Feature;

use App\Core\Models\Cart;
use App\Core\Models\FoodicsModifier;
use App\Core\Models\FoodicsModifierOption;
use App\Core\Models\Modifier;
use App\Core\Repositories\OrderRepository;
use App\Services\CartService;
use Tests\Support\SquadTestCase;

/** KIP-42 S7 (server prices) and S8 (snapshot like a normal order). */
class SquadPricingTest extends SquadTestCase
{
    private Modifier $shot;
    private FoodicsModifierOption $oat;
    private FoodicsModifierOption $mango;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shot = Modifier::factory()->create(['price' => 7.25, 'max_level' => 3, 'name_json' => ['en' => 'Extra shot', 'ar' => 'شوت']]);
        $this->latte->addonModifiers()->attach($this->shot->id, ['is_required' => false, 'min_select' => 0, 'max_select' => 3]);
        $group = FoodicsModifier::create(['foodics_id' => 'fm-1', 'name_json' => ['en' => 'Milk', 'ar' => 'حليب'], 'is_active' => true]);
        [$this->oat, $this->mango] = array_map(fn ($n) => FoodicsModifierOption::create([
            'foodics_id' => "opt-{$n[0]}", 'foodics_modifier_id' => $group->id,
            'name_json' => ['en' => $n[0], 'ar' => $n[0]], 'price' => $n[1], 'is_active' => true,
        ]), [['Oat', 12.10], ['Mango', 30.00]]);
    }

    /** The body the app's drink screen posts. */
    private function drink(array $extra = []): array
    {
        return $extra + [
            'product_id'    => $this->latte->id,
            'quantity'      => 2,
            'addons'        => [['modifier_id' => $this->shot->id, 'level' => 2]],
            'configuration' => ['foodics_option_ids' => [$this->oat->id]],
            'note'          => 'less ice',
            'unit_price'    => 1, // ignored
            'price'         => 1,
        ];
    }

    public function test_s7_extras_are_priced_on_the_server_and_shown_to_members(): void
    {
        // 50.00 + 2 x 7.25 + 12.10
        $this->api($this->guest, 'POST', '/items', $this->drink())->assertOk()->assertJsonPath('data.item.unit_price', 7660);

        foreach (['' => 'data.session.cart.items.2', '/cart' => 'data.cart.items.2'] as $path => $at) {
            $line = $this->api($this->host, 'GET', $path)->assertOk()->json($at);
            $this->assertSame(15320, $line['line_total']);
            $this->assertSame([$this->oat->id], $line['configuration']['foodics_option_ids']);
            $this->assertSame([
                ['type' => 'addon', 'id' => $this->shot->id, 'name_en' => 'Extra shot', 'name_ar' => 'شوت', 'level' => 2, 'price' => 1450],
                ['type' => 'option', 'id' => $this->oat->id, 'name_en' => 'Oat', 'name_ar' => 'Oat', 'level' => 1, 'price' => 1210],
            ], $line['extras']);
        }
    }

    public function test_s7_old_app_modifier_shapes_are_priced_and_unknown_ones_refused(): void
    {
        $post = fn (array $body) => $this->api($this->host, 'POST', '/items', ['product_id' => $this->latte->id] + $body);

        $post(['modifiers' => ['addons' => [['id' => $this->shot->id]], 'foodics_option_ids' => [$this->oat->id]]])
            ->assertOk()->assertJsonPath('data.item.unit_price', 6935);
        $post(['modifiers' => ['anything' => 'free extra']])->assertStatus(422);
        $post(['addons' => [['modifier_id' => $this->shot->id, 'level' => -5]]])->assertStatus(422);
        $post(['addons' => [['modifier_id' => $this->shot->id, 'level' => 9]]])->assertStatus(422);
        $post(['addons' => [['modifier_id' => 999999]]])->assertStatus(422);
        $post(['foodics_option_ids' => [999999]])->assertStatus(422);
        $this->oat->update(['is_active' => false]);
        $post(['foodics_option_ids' => [$this->oat->id]])->assertStatus(422);
    }

    public function test_s7_price_is_taken_again_at_checkout(): void
    {
        $this->latte->update(['base_price' => 65.00]);
        $this->checkout()->assertOk();
        $this->assertSame(6500, $this->share($this->host)->share_piasters);
        // A change after that no longer matters.
        $this->latte->update(['base_price' => 99.00]);
        $this->pay($this->host);
        $this->pay($this->guest);
        $this->assertSame('95.50', (string) $this->onlyOrder()->total);
    }

    public function test_s7_editing_an_item_prices_it_again(): void
    {
        $id = $this->api($this->guest, 'POST', '/items', $this->drink())->json('data.item.id');
        $this->api($this->guest, 'PUT', "/items/{$id}", ['quantity' => 3])->assertOk()
            ->assertJsonPath('data.item.unit_price', 7660)->assertJsonPath('data.item.note', 'less ice');
        $this->api($this->guest, 'PUT', "/items/{$id}", ['addons' => [], 'configuration' => ['foodics_option_ids' => [$this->mango->id]]])
            ->assertOk()->assertJsonPath('data.item.unit_price', 8000);
        $this->api($this->host, 'PUT', "/items/{$id}", ['quantity' => 1])->assertStatus(422); // not theirs
    }

    public function test_s7_foodics_mix_and_built_mix(): void
    {
        $bym = $this->product(150.00);
        config(['mix.foodics_product_id' => $bym->id]);
        $this->api($this->host, 'POST', '/items', [
            'product_id' => $bym->id, 'item_type' => 'mix', 'name' => 'My mix',
            'configuration' => ['foodics_option_ids' => [$this->mango->id, $this->oat->id, $this->mango->id], 'base_price' => 0.01],
        ])->assertOk()->assertJsonPath('data.item.unit_price', 19210)->assertJsonPath('data.item.name', 'My mix');

        $base = $this->product(40.00, ['product_kind' => 'mix_base']);
        $this->api($this->guest, 'POST', '/items', [
            'product_id' => $base->id, 'product_kind' => 'mix',
            'configuration' => ['base_id' => $base->id, 'base_price' => 0.01, 'modifiers' => [['id' => $this->shot->id, 'level' => 1]]],
        ])->assertOk()->assertJsonPath('data.item.unit_price', 4725);

        $this->checkout()->assertOk();
        $this->pay($this->host);
        $this->pay($this->guest);
        $this->assertSame('319.85', (string) $this->onlyOrder()->total); // 80.50 + 192.10 + 47.25
    }

    /** Same rule as the normal cart: only a branch that switched the mix off refuses it. */
    public function test_s9_mix_availability_matches_the_normal_cart(): void
    {
        $bym = $this->product(150.00);
        config(['mix.foodics_product_id' => $bym->id]);
        $this->api($this->host, 'POST', '/items', [
            'product_id' => $bym->id, 'item_type' => 'mix', 'name' => 'My mix',
            'configuration' => ['foodics_option_ids' => [$this->mango->id]],
        ])->assertOk();

        $bym->stores()->updateExistingPivot($this->store->id, ['is_available' => false]);
        $this->checkout()->assertStatus(422)->assertSee('My mix');

        $bym->stores()->detach($this->store->id); // the branch has no row for it
        $this->checkout()->assertOk();
    }

    public function test_s8_snapshot_and_order_match_a_normal_order(): void
    {
        // The same drink through the normal cart.
        $cart = Cart::factory()->create(['customer_id' => $this->guest->id, 'store_id' => $this->store->id]);
        app(CartService::class)->addProductToCart($cart, $this->latte, 2, [['modifier_id' => $this->shot->id, 'level' => 2]], 'less ice', [$this->oat->id]);
        $normal = app(OrderRepository::class)->createFromCart($cart->fresh(), \App\Core\Models\PaymentMethod::value('id'), $this->store->id);

        $this->squad->cartItems()->where('squad_member_id', $this->member($this->guest)->id)->delete();
        $this->api($this->guest, 'POST', '/items', $this->drink())->assertOk();
        $this->checkout()->assertOk();
        $this->pay($this->host);
        $this->pay($this->guest);
        $squad = \App\Core\Models\Order::where('platform', 'squad')->firstOrFail();

        $expected = $normal->fresh()->items_snapshot[0];
        $line = collect($squad->items_snapshot)->firstWhere('squad_member_id', $this->member($this->guest)->id);
        $this->assertSame([], array_diff(array_keys($expected), array_keys($line)));
        foreach (array_keys($expected) as $key) {
            $this->assertEquals($expected[$key], $line[$key], $key);
        }
        $this->assertSame('less ice', $line['note']);

        foreach (['status', 'payment_method', 'payment_method_id', 'store_id'] as $field) {
            $this->assertSame($normal->fresh()->{$field}, $squad->{$field}, $field);
        }
        $this->assertNotEmpty($squad->pickup_code);
        $this->assertSame((string) $squad->subtotal, (string) $squad->total);

        $this->actingAs($this->host, 'api')->getJson("/api/v1/orders/{$squad->id}")->assertOk();
    }
}
