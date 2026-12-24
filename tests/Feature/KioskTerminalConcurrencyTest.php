<?php

namespace Tests\Feature;

use App\Core\Models\KioskTerminalPayment;
use App\Core\Models\Order;
use App\Core\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** KIP-43: two real PHP processes answer for the same order at the same moment. */
class KioskTerminalConcurrencyTest extends TestCase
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
            // statuses of the recorded attempts, the two requests (attempt index or action)
            'the same approval twice' => [['started'], [0, 0]],
            'two attempts approved' => [['timed_out', 'started'], [0, 1]],
            'late approval and cancel' => [['timed_out'], [0, 'cancel']],
            'late approval and pay at cashier' => [['timed_out'], [0, 'pay-at-cashier']],
            'two new attempts' => [[], ['start', 'start']],
        ];
    }

    #[DataProvider('races')]
    public function test_money_is_kept_and_the_order_is_pushed_at_most_once(array $attempts, array $requests): void
    {
        $key = 'test-kiosk-key-' . Str::random(8);
        $store = Store::factory()->create(['is_active' => true, 'kiosk_api_key' => hash('sha256', $key), 'foodics_branch_id' => 'br-1']);
        $product = \App\Core\Models\Product::factory()->foodics()->create(['base_price' => 40]);
        $order = Order::factory()->create([
            'customer_id' => null, 'store_id' => $store->id, 'status' => 'pending_payment', 'payment_method' => 'card',
            'payment_channel' => 'terminal', 'total' => 40, 'subtotal' => 40, 'discount' => 0,
            'items_snapshot' => [['product_id' => $product->id, 'item_type' => 'product', 'name' => 'Drink', 'quantity' => 1, 'price' => 40]],
        ]);
        $ids = array_map(fn ($status) => KioskTerminalPayment::create([
            'order_id' => $order->id, 'store_id' => $store->id, 'attempt_id' => (string) Str::uuid(), 'driver' => 'usb', 'amount_expected' => 4000, 'status' => $status,
        ])->attempt_id, $attempts);

        $log = tempnam(sys_get_temp_dir(), 'terminal');
        $startAt = sprintf('%.3F', microtime(true) + 3);
        $children = array_map(function ($what) use ($order, $ids, $store, $key, $startAt, $log) {
            [$path, $body] = match (true) {
                is_int($what) => ["terminal-attempts/{$ids[$what]}/result", ['outcome' => 'approved', 'source' => 'terminal', 'amount' => 4000]],
                $what === 'start' => ['terminal-attempts', ['attempt_id' => (string) Str::uuid(), 'driver' => 'usb']],
                default => ["payment/{$what}", []],
            };
            $child = new Process(
                [PHP_BINARY, base_path('tests/Support/terminal_child.php'), "/orders/{$order->id}/{$path}", json_encode($body), (string) $store->id, $key, $startAt, $log],
                base_path(),
                ['APP_ENV' => 'testing', 'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database',
                    'BROADCAST_CONNECTION' => 'null', 'KIOSK_TERMINAL_STORE_IDS' => (string) $store->id,
                    'DB_DATABASE' => config('database.connections.' . config('database.default') . '.database'), 'APP_KEY' => config('app.key')],
                null,
                60
            );
            $child->start();

            return $child;
        }, $requests);
        $answers = array_map(function (Process $child) {
            $child->wait();

            return substr($child->getOutput() . $child->getErrorOutput(), 0, 600);
        }, $children);
        $lines = array_count_values(file($log, FILE_IGNORE_NEW_LINES));
        unlink($log);

        $seen = implode("\n", $answers);
        $codes = array_map(fn ($a) => substr($a, 0, 3), $answers);
        sort($codes);
        $order->refresh();
        $approved = KioskTerminalPayment::where('status', 'approved')->get();
        $captures = DB::table('payment_transactions')->where('type', 'capture')->count();

        if ($requests[0] === 'start') {
            $this->assertSame(['201', '409'], $codes, $seen);
            $this->assertSame(1, KioskTerminalPayment::count(), $seen);
            $this->assertSame([], $lines);

            return;
        }

        // Every approved attempt is on record; the order took at most one.
        $results = array_unique(array_filter($requests, 'is_int'));
        $this->assertCount(count($results), $approved, $seen);
        $paid = $approved->where('needs_refund', false)->count();
        $this->assertSame($paid, $captures, $seen);
        $this->assertLessThanOrEqual(1, $paid, $seen);
        if (count(array_filter($requests, 'is_int')) === 2) {
            $this->assertSame(['200', '200'], $codes, $seen);
            $this->assertSame(1, $paid, $seen);
        }
        $released = $order->status === 'received' ? 1 : 0;
        $this->assertSame($paid === 1 ? 'received' : ($requests[1] === 'cancel' ? 'cancelled' : 'received'), $order->status, $seen);
        $this->assertSame($paid === 1 ? 'card' : ($requests[1] === 'cancel' ? 'card' : 'cash'), $order->payment_method, $seen);
        $this->assertSame([$released, $released], [$lines['created'] ?? 0, $lines['push'] ?? 0], $seen);
        $this->assertSame($released, DB::table('jobs')->where('payload', 'like', '%PushOrderToFoodics%')->count(), $seen);
    }
}
