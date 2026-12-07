<?php

namespace Tests\Feature;

use App\Core\Models\Cart;
use App\Core\Models\CartItem;
use App\Core\Models\Order;
use App\Core\Models\PaymentMethod;
use App\Core\Models\Product;
use App\Http\Resources\Api\V1\CartItemResource;
use App\Jobs\PushOrderToFoodics;
use App\Services\CartService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * End-to-end scenario for "extras disappear / order stays at 130", run in
 * three steps across the backend and the Flutter app:
 *
 *   1. step1: server adds Cafe latte (130) + Caramel (35) + Protein (15)
 *      + Single shot (0) to the cart and writes the /cart/sync response
 *      line to E2E_DIR/server_line.json.
 *   2. Dart test (kippis_app/test/cart/e2e_cart_sync_test.dart) parses that
 *      line exactly like the app does, stores it, and writes the next
 *      /cart/sync payload to E2E_DIR/app_sync_payload.json.
 *   3. step2: server rebuilds the cart from that payload (checkout sync),
 *      snapshots the order and builds the Foodics payload.
 *
 * Skipped unless E2E_DIR is set.
 */
class CartOptionsEndToEndTest extends TestCase
{
    private const LATTE = 1;
    private const SINGLE_SHOT = 11;
    private const CARAMEL = 21;
    private const PROTEIN = 22;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = (string) getenv('E2E_DIR');
        if ($this->dir === '') {
            $this->markTestSkipped('E2E_DIR not set');
        }

        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->json('name_json')->nullable();
            $t->decimal('base_price', 10, 2)->default(0);
            $t->boolean('is_active')->default(true);
            $t->boolean('app_only')->default(false);
            $t->string('foodics_id')->nullable();
            $t->string('image')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('foodics_modifiers', function (Blueprint $t) {
            $t->id();
            $t->string('foodics_id')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('foodics_modifier_options', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('foodics_modifier_id');
            $t->string('foodics_id')->nullable();
            $t->decimal('price', 10, 2)->default(0);
            $t->boolean('is_active')->default(true);
            $t->integer('sort_order')->default(0);
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('product_foodics_modifiers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('foodics_modifier_id');
            $t->integer('minimum_options')->nullable();
            $t->integer('maximum_options')->nullable();
            $t->integer('free_options')->nullable();
            $t->text('default_option_ids')->nullable();
            $t->text('excluded_option_ids')->nullable();
            $t->boolean('unique_options')->default(false);
            $t->boolean('is_splittable_in_half')->default(false);
            $t->integer('sort_order')->default(0);
            $t->timestamps();
        });
        Schema::create('carts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('store_id')->nullable();
            $t->unsignedBigInteger('promo_code_id')->nullable();
            $t->decimal('subtotal', 10, 2)->default(0);
            $t->decimal('discount', 10, 2)->default(0);
            $t->decimal('total', 10, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('cart_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('cart_id');
            $t->unsignedBigInteger('product_id')->nullable();
            $t->integer('quantity')->default(1);
            $t->decimal('price', 10, 2)->default(0);
            $t->json('modifiers_snapshot')->nullable();
            $t->string('item_type')->default('product');
            $t->unsignedBigInteger('ref_id')->nullable();
            $t->string('name')->nullable();
            $t->json('configuration')->nullable();
            $t->text('note')->nullable();
            $t->timestamps();
        });

        $now = now();
        DB::table('products')->insert([
            'id' => self::LATTE, 'name_json' => json_encode(['en' => 'Cafe latte']),
            'base_price' => 130, 'foodics_id' => 'fd-latte', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('foodics_modifiers')->insert([
            ['id' => 1, 'foodics_id' => 'fd-intensity', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'foodics_id' => 'fd-extras', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('foodics_modifier_options')->insert([
            ['id' => self::SINGLE_SHOT, 'foodics_modifier_id' => 1, 'foodics_id' => 'fd-single', 'price' => 0, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 12, 'foodics_modifier_id' => 1, 'foodics_id' => 'fd-double', 'price' => 35, 'created_at' => $now, 'updated_at' => $now],
            ['id' => self::CARAMEL, 'foodics_modifier_id' => 2, 'foodics_id' => 'fd-caramel', 'price' => 35, 'created_at' => $now, 'updated_at' => $now],
            ['id' => self::PROTEIN, 'foodics_modifier_id' => 2, 'foodics_id' => 'fd-protein', 'price' => 15, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('product_foodics_modifiers')->insert([
            // Coffee Intensity is required, like in the customer's video.
            ['product_id' => self::LATTE, 'foodics_modifier_id' => 1, 'minimum_options' => 1, 'maximum_options' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['product_id' => self::LATTE, 'foodics_modifier_id' => 2, 'minimum_options' => 0, 'maximum_options' => 5, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    private function cart(): Cart
    {
        return Cart::query()->forceCreate(['customer_id' => 1, 'store_id' => 1]);
    }

    public function test_step1_server_adds_latte_with_extras(): void
    {
        $cart = $this->cart();
        $item = app(CartService::class)->addProductToCart(
            $cart, Product::find(self::LATTE), 1, [], null,
            [self::SINGLE_SHOT, self::CARAMEL, self::PROTEIN],
        );

        $this->assertEquals(180.0, (float) $item->price, '130 + 0 + 35 + 15');

        $line = (new CartItemResource(CartItem::with('product')->find($item->id)))
            ->toArray(request());
        $line = json_decode(json_encode($line), true);

        file_put_contents($this->dir . '/server_line.json', json_encode($line, JSON_PRETTY_PRINT));
        $this->assertFileExists($this->dir . '/server_line.json');
    }

    public function test_step2_checkout_sync_and_foodics_payload(): void
    {
        $file = $this->dir . '/app_sync_payload.json';
        $this->assertFileExists($file, 'run the Dart step first');
        $payload = json_decode(file_get_contents($file), true);
        $line = $payload['items'][0];

        // Same call CartController::sync makes for a product line.
        $cart = $this->cart();
        $item = app(CartService::class)->addProductToCart(
            $cart, Product::find($line['product_id']), $line['quantity'],
            $line['addons'] ?? [], $line['note'] ?? null,
            $line['foodics_option_ids'] ?? [],
        );

        $this->assertEqualsCanonicalizing(
            [self::SINGLE_SHOT, self::CARAMEL, self::PROTEIN],
            $item->configuration['foodics_option_ids'] ?? [],
            'extras must survive the checkout sync',
        );
        $this->assertEquals(180.0, (float) $item->price, 'checkout must charge 180, not 130');

        // Order snapshot, as OrderRepository::createFromCart builds it.
        $order = new Order();
        $order->forceFill([
            'id' => 158, 'subtotal' => 180, 'discount' => 0, 'total' => 180,
            'pickup_code' => '8992', 'payment_method' => 'card',
            'items_snapshot' => [[
                'product_id' => $item->product_id, 'item_type' => 'product',
                'quantity' => $item->quantity, 'price' => (float) $item->price,
                'modifiers' => null, 'configuration' => $item->configuration,
            ]],
        ]);
        $order->setRelation('paymentMethod', new PaymentMethod([
            'code' => 'card', 'name' => 'Card',
            'configuration' => ['foodics_payment_method_id' => 'fd-pm-card'],
        ]));

        config(['foodics.send_payments' => true]);
        $job = new PushOrderToFoodics(158);
        $method = (new \ReflectionClass($job))->getMethod('mapToFoodicsPayload');
        $method->setAccessible(true);
        $foodics = $method->invoke($job, $order, 'branch-test');

        $product = $foodics['products'][0];
        $options = collect($product['options'])->pluck('unit_price', 'modifier_option_id')->all();

        $this->assertSame('fd-latte', $product['product_id']);
        $this->assertEquals(['fd-single' => 0.0, 'fd-caramel' => 35.0, 'fd-protein' => 15.0], $options,
            'every extra reaches Foodics with its price (protein not 0)');
        $this->assertEquals(130.0, $product['unit_price'], 'base price, options priced separately');
        $this->assertEquals(180.0, $product['unit_price'] + array_sum($options));
        $this->assertSame(180.0, $foodics['total']);
        $this->assertStringContainsString('Payment: PAID ONLINE - Card', $foodics['customer_notes']);
        $this->assertSame([[
            'payment_method_id' => 'fd-pm-card', 'amount' => 180.0, 'tendered' => 180.0, 'tips' => 0,
        ]], $foodics['payments']);

        file_put_contents($this->dir . '/foodics_payload.json', json_encode($foodics, JSON_PRETTY_PRINT));
    }
}
