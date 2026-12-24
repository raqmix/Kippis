<?php

namespace Tests\Feature;

use App\Core\Models\Cart;
use App\Core\Models\CartItem;
use App\Core\Repositories\CartRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Same drink, different note: two lines. Same note: one line. */
class CartNoteMergeTest extends TestCase
{
    use RefreshDatabase;

    public static function lines(): array
    {
        return [
            'plain product' => ['product', null],
            'product with extras' => ['product', ['addons' => null, 'foodics_option_ids' => [1, 2]]],
            'mix' => ['mix', ['foodics_option_ids' => [1, 2]]],
        ];
    }

    #[DataProvider('lines')]
    public function test_lines_merge_only_when_notes_match(string $type, ?array $configuration): void
    {
        $cart = Cart::factory()->create();
        $product = \App\Core\Models\Product::factory()->create();
        foreach (['No sugar', null, 'Extra hot', '', ' No sugar ', null] as $note) {
            app(CartRepository::class)->addItemUnified($cart, [
                'product_id' => $product->id, 'item_type' => $type, 'name' => 'X', 'price' => 10,
                'quantity' => 1, 'configuration' => $configuration, 'note' => $note,
            ]);
        }

        $this->assertSame(
            [['No sugar', 2], [null, 3], ['Extra hot', 1]],
            CartItem::orderBy('id')->get()->map(fn ($i) => [$i->note, (int) $i->quantity])->all()
        );
    }
}
