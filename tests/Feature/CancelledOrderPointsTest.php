<?php

namespace Tests\Feature;

use App\Core\Models\Customer;
use App\Core\Models\CustomerRedeemWallet;
use App\Core\Models\LoyaltyTransaction;
use App\Core\Models\LoyaltyWallet;
use App\Core\Models\Order;
use App\Core\Models\Setting;
use App\Services\Loyalty\PointsExpiry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** KIP-51: points spent on an order come back, once, when it never goes through. */
class CancelledOrderPointsTest extends TestCase
{
    use RefreshDatabase;

    private LoyaltyWallet $wallet;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $customer = Customer::factory()->create();
        $this->wallet = LoyaltyWallet::create(['customer_id' => $customer->id, 'points' => 0]);
        $this->wallet->addPoints(500);
        $this->order = Order::factory()->create(['customer_id' => $customer->id, 'status' => 'received', 'points_used' => 200]);
        $this->wallet->deductPoints(200, 'redeemed', null, 'order_points_discount', $this->order->id);
    }

    private function returns()
    {
        return LoyaltyTransaction::where('reference_type', 'order_points_return')->where('reference_id', $this->order->id);
    }

    public function test_cancel_before_completion_returns_points_once(): void
    {
        $this->order->update(['status' => 'cancelled']);
        $this->assertSame(500, $this->wallet->fresh()->points);

        // Reopened and cancelled again, e.g. by a late POS status.
        $this->order->update(['status' => 'received']);
        $this->order->update(['status' => 'cancelled']);

        $this->assertSame(500, $this->wallet->fresh()->points);
        $this->assertSame(1, $this->returns()->count());
    }

    public function test_void_returns_points_and_gift(): void
    {
        $gift = CustomerRedeemWallet::create([
            'customer_id' => $this->order->customer_id,
            'reward_type' => 'free_item',
            'status' => 'applied',
            'used_order_id' => $this->order->id,
        ]);
        $this->order->update(['wallet_item_id' => $gift->id]);

        $this->order->update(['status' => 'voided', 'refund_status' => 'voided']);

        $this->assertSame(500, $this->wallet->fresh()->points);
        $this->assertSame('available', $gift->fresh()->status);
    }

    public function test_cancel_after_completion_keeps_the_points_spent(): void
    {
        $this->order->update(['status' => 'completed']);
        $before = $this->wallet->fresh()->points;
        $this->order->update(['status' => 'cancelled']);

        $this->assertSame($before, $this->wallet->fresh()->points);
        $this->assertSame(0, $this->returns()->count());
    }

    public function test_order_without_points_writes_nothing(): void
    {
        $plain = Order::factory()->create(['customer_id' => $this->order->customer_id, 'status' => 'received']);
        $plain->update(['status' => 'cancelled']);

        $this->assertSame(300, $this->wallet->fresh()->points);
        $this->assertSame(0, LoyaltyTransaction::where('reference_type', 'order_points_return')->count());
    }

    public function test_returned_points_do_not_expire_with_the_original_lot(): void
    {
        $this->order->update(['status' => 'cancelled']);

        // 500 earned, 200 spent and returned: only the 300 never spent expire.
        $this->assertSame(300, app(PointsExpiry::class)->expiringBy($this->wallet->fresh(), now()->addYears(2)));
    }

    public function test_points_spent_before_a_rescale_come_back_in_the_new_scale(): void
    {
        Setting::updateOrCreate(['key' => 'loyalty.rescaled_factor'], ['value' => 10, 'type' => 'number', 'group' => 'loyalty']);
        Setting::updateOrCreate(['key' => 'loyalty.ledger_epoch_tx_id'], ['value' => LoyaltyTransaction::max('id'), 'type' => 'number', 'group' => 'loyalty']);
        \Illuminate\Support\Facades\Cache::flush();

        $this->order->update(['status' => 'cancelled']);

        $this->assertSame(20, (int) $this->returns()->value('points'));
    }
}
