<?php

namespace Tests\Unit;

use App\Core\Models\Order;
use App\Core\Models\PaymentMethod;
use App\Integrations\Foodics\Support\FoodicsStatusMapper;
use App\Jobs\PushOrderToFoodics;
use Tests\TestCase;

class FoodicsPaymentMethodTest extends TestCase
{
    private function order(string $code, float $total = 25.0, array $config = []): Order
    {
        $order = new Order(['payment_method' => $code, 'total' => $total]);
        $order->setRelation('paymentMethod', new PaymentMethod([
            'code' => $code, 'name' => ucfirst($code), 'configuration' => $config,
        ]));
        return $order;
    }

    public function test_label_names_how_the_customer_paid(): void
    {
        $this->assertSame('CASH - collect at counter', PushOrderToFoodics::paymentLabel($this->order('cash')));
        $this->assertSame('PAID ONLINE - Card (Visa/Mastercard)', PushOrderToFoodics::paymentLabel($this->order('card')));
        $this->assertSame('PAID ONLINE - Apple Pay', PushOrderToFoodics::paymentLabel($this->order('apple_pay')));
    }

    public function test_no_payments_sent_while_flag_off(): void
    {
        config(['foodics.send_payments' => false]);
        $this->assertSame([], PushOrderToFoodics::foodicsPayments(
            $this->order('card', 25, ['foodics_payment_method_id' => 'pm-card'])
        ));
    }

    public function test_online_payment_sent_with_mapped_id(): void
    {
        config(['foodics.send_payments' => true]);
        $this->assertSame([[
            'payment_method_id' => 'pm-card', 'amount' => 25.0, 'tendered' => 25.0, 'tips' => 0,
        ]], PushOrderToFoodics::foodicsPayments(
            $this->order('card', 25, ['foodics_payment_method_id' => 'pm-card'])
        ));
    }

    public function test_cash_unmapped_and_zero_total_send_nothing(): void
    {
        config(['foodics.send_payments' => true]);
        $this->assertSame([], PushOrderToFoodics::foodicsPayments($this->order('cash', 25, ['foodics_payment_method_id' => 'pm-cash'])));
        $this->assertSame([], PushOrderToFoodics::foodicsPayments($this->order('card')));
        $this->assertSame([], PushOrderToFoodics::foodicsPayments($this->order('card', 0, ['foodics_payment_method_id' => 'pm-card'])));
    }

    public function test_prepaid_payments_do_not_close_the_order_when_flag_on(): void
    {
        config(['foodics.send_payments' => true]);
        $this->assertFalse(FoodicsStatusMapper::isSettled(['payments' => [['amount' => 25]], 'is_paid' => true]));
        $this->assertTrue(FoodicsStatusMapper::isSettled(['closed_at' => '2026-12-07 10:00:00']));
    }
}
