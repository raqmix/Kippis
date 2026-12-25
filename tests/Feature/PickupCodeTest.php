<?php

namespace Tests\Feature;

use App\Core\Models\Order;
use App\Core\Repositories\OrderRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A reused pickup code made the order fail after the customer had paid. */
class PickupCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_codes_of_finished_and_deleted_orders_are_never_used_again(): void
    {
        $order = Order::factory()->create(['pickup_code' => '0000', 'status' => 'completed']);
        $row = collect((array) DB::table('orders')->find($order->id))->except('id')->all();

        // Every four-digit code is taken: half completed, half deleted.
        foreach (array_chunk(range(1, 9999), 500) as $codes) {
            DB::table('orders')->insert(array_map(fn (int $n) => [
                'pickup_code' => str_pad((string) $n, 4, '0', STR_PAD_LEFT),
                'deleted_at' => $n % 2 ? now() : null,
            ] + $row, $codes));
        }

        $codes = collect(range(1, 20))->map(fn () => app(OrderRepository::class)->generatePickupCode());

        $codes->each(fn (string $code) => $this->assertMatchesRegularExpression('/^\d{5,6}$/', $code));
    }

    public function test_a_fresh_code_has_four_digits(): void
    {
        $this->assertMatchesRegularExpression('/^\d{4}$/', app(OrderRepository::class)->generatePickupCode());
    }
}
