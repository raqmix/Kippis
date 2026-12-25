<?php

namespace Tests\Unit;

use App\Core\Models\CartItem;
use App\Http\Resources\Api\V1\CartItemResource;
use Tests\TestCase;

/**
 * App versions up to 1.0.8 keep a product line's choices only when the server
 * sends them under `configuration`.
 */
class CartItemResourceChoicesTest extends TestCase
{
    private function line(string $type, ?array $configuration): array
    {
        $item = (new CartItem())->forceFill([
            'id' => 1, 'item_type' => $type, 'name' => 'Bussin', 'quantity' => 1,
            'price' => 185, 'configuration' => $configuration,
        ]);

        // Options already looked up, so this test needs no database.
        request()->attributes->set('foodics_option_list', [20 => null, 7 => null, 5 => null]);

        return json_decode(json_encode((new CartItemResource($item))->toArray(request())), true);
    }

    public function test_product_line_repeats_its_choices_under_configuration(): void
    {
        $line = $this->line('product', [
            'foodics_option_ids' => ['20', 7],
            'addons' => [['modifier_id' => 3, 'level' => 2]],
        ]);

        $this->assertSame([
            'base_id' => null,
            'extras' => [],
            'modifiers' => [['id' => 3, 'level' => 2]],
            'foodics_option_ids' => [20, 7],
        ], $line['configuration']);
        $this->assertEquals([20, 7], $line['foodics_option_ids']);
        $this->assertCount(1, $line['addons']);
    }

    public function test_plain_product_line_has_no_configuration(): void
    {
        $this->assertArrayNotHasKey('configuration', $this->line('product', null));
    }

    public function test_mix_line_keeps_its_own_configuration(): void
    {
        $this->assertSame(['foodics_option_ids' => [5]], $this->line('mix', ['foodics_option_ids' => [5]])['configuration']);
    }
}
