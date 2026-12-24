<?php

namespace Tests\Feature;

use App\Core\Models\Cart;
use App\Core\Models\CartItem;
use App\Core\Models\Customer;
use App\Core\Models\PaymentMethod;
use App\Core\Models\Product;
use App\Core\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Two real PHP processes pay for the same cart at the same moment. */
class CartPaymentConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    /** The other processes must see the rows, so nothing runs in a transaction. */
    protected $connectionsToTransact = [];

    protected function beforeRefreshingDatabase()
    {
        if (config('database.default') === 'sqlite') {
            $this->markTestSkipped('Needs a database that two processes can share.');
        }
        RefreshDatabaseState::$migrated = false;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        // Rows were committed: the next test class starts from a fresh database.
        RefreshDatabaseState::$migrated = false;
    }

    public static function races(): array
    {
        return [
            'two Apple Pay checkouts' => ['apple_pay', 'apple_pay'],
            'Apple Pay and cash' => ['apple_pay', 'cash'],
            'two cash checkouts' => ['cash', 'cash'],
            'bank check return and Apple Pay' => ['3ds', 'apple_pay'],
        ];
    }

    #[DataProvider('races')]
    public function test_one_charge_and_one_order(string $a, string $b): void
    {
        $customer = Customer::factory()->create();
        $store = Store::factory()->create(['open_time' => null, 'close_time' => null]);
        $cart = Cart::factory()->create(['customer_id' => $customer->id, 'store_id' => $store->id]);
        CartItem::create([
            'cart_id' => $cart->id, 'product_id' => Product::factory()->create(['base_price' => 50])->id,
            'item_type' => 'product', 'name' => 'Latte', 'quantity' => 1, 'price' => 50,
        ]);
        foreach (['card', 'apple_pay', 'cash'] as $code) {
            $methods[$code] = PaymentMethod::create(['name' => $code, 'code' => $code, 'is_active' => true])->id;
        }
        Cache::store('database')->put('mpgs_pending_ord_race', [
            'customer_id' => $customer->id, 'payment_method_id' => $methods['card'], 'store_id' => $store->id,
            'session_id' => 'S', 'gateway_order_id' => 'ord_race', 'amount' => '50.00', 'currency' => 'EGP',
            'idempotency_key' => null, 'cart_id' => $cart->id,
        ], 600);

        $log = tempnam(sys_get_temp_dir(), 'charges');
        $startAt = microtime(true) + 3;
        $connection = config('database.connections.' . config('database.default'));
        $children = array_map(function (string $flow) use ($customer, $startAt, $log, $connection) {
            $child = new Process(
                [PHP_BINARY, base_path('tests/Support/checkout_child.php'), $flow, (string) $customer->id, sprintf('%.3F', $startAt), $log],
                base_path(),
                ['APP_ENV' => 'testing', 'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database',
                    'BROADCAST_CONNECTION' => 'null', 'DB_DATABASE' => $connection['database'], 'APP_KEY' => config('app.key')],
                null,
                60
            );
            $child->start();

            return $child;
        }, [$a, $b]);
        $answers = array_map(function (Process $child) {
            $child->wait();

            return substr($child->getOutput() . $child->getErrorOutput(), 0, 600);
        }, $children);
        $charges = count(file($log));
        unlink($log);

        $seen = implode("\n", $answers);
        $this->assertSame(1, DB::table('orders')->count(), $seen);
        $this->assertLessThanOrEqual(1, $charges, $seen);
        $this->assertNotNull($cart->fresh()->abandoned_at, $seen);
        $this->assertCount(1, array_filter($answers, fn ($x) => str_starts_with($x, '201') || str_contains($x, 'success=true')), $seen);
    }
}
