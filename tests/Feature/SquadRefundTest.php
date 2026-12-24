<?php

namespace Tests\Feature;

use App\Core\Models\Admin;
use App\Core\Models\Order;
use App\Core\Models\SquadPayment;
use App\Services\RefundService;
use Tests\Support\SquadTestCase;

/** KIP-42 S12: undoing a squad order gives every member their own money back. */
class SquadRefundTest extends SquadTestCase
{
    private function paidOrder(): Order
    {
        $this->checkout();
        $this->pay($this->host);
        $this->pay($this->guest);
        $this->assertSame(80.5, $this->gateway->balance());

        return $this->onlyOrder();
    }

    public function test_s12_admin_void_refunds_every_member(): void
    {
        $order  = $this->paidOrder();
        $refund = app(RefundService::class)->void($order, Admin::factory()->create(), 'mistake');

        $this->assertSame('completed', $refund->status);
        $this->assertSame('voided', $order->fresh()->status);
        $this->assertSame(['30.50', '50.00'], collect($this->gateway->callsTo('REFUND'))->pluck('body.transaction.amount')->sort()->values()->all());
        $this->assertSame(0.0, $this->gateway->balance());
        $this->assertSame(2, SquadPayment::where('status', 'refunded')->count());
    }

    public function test_s12_admin_full_refund_and_refused_partial(): void
    {
        $order = $this->paidOrder();
        $order->update(['status' => 'completed']);
        $admin = Admin::factory()->create();

        try {
            app(RefundService::class)->refundPartial($order, $admin, 1000, 'one drink');
            $this->fail('A partial refund of a squad order must be refused.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('only be refunded in full', $e->getMessage());
        }
        $this->assertSame(80.5, $this->gateway->balance());

        app(RefundService::class)->refundFull($order, $admin, 'bad');
        $this->assertSame('full', $order->fresh()->refund_status);
        $this->assertSame(8050, $order->fresh()->refunded_amount);
        $this->assertSame(0.0, $this->gateway->balance());
    }

    public function test_s12_half_failed_void_says_so_and_can_be_repeated(): void
    {
        $order = $this->paidOrder();
        $admin = Admin::factory()->create();
        $this->gateway->refund = ['ok', 'decline'];

        $refund = app(RefundService::class)->void($order, $admin, 'mistake');
        $this->assertSame('failed', $refund->status);
        $this->assertCount(1, $refund->gateway_response['failed_payment_ids']);
        $this->assertSame('received', $order->fresh()->status);

        // Not retried behind the admin's back while the order is still valid.
        $this->travel(11)->minutes();
        $this->artisan('squad:settle-payments');
        $this->assertSame(2, $this->gateway->count('REFUND'));

        $this->assertSame('completed', app(RefundService::class)->void($order->fresh(), $admin, 'again')->status);
        $this->assertSame(3, $this->gateway->count('REFUND'));
        $this->assertSame(0.0, $this->gateway->balance());
    }

    public function test_s12_cancelled_by_the_branch_or_admin_refunds_everyone_once(): void
    {
        $order = $this->paidOrder();
        $this->gateway->refund = ['ok', 'decline'];
        $order->update(['status' => 'cancelled']);
        $this->assertSame('none', $order->fresh()->refund_status);

        $this->travel(11)->minutes();
        $this->artisan('squad:settle-payments');
        $this->artisan('squad:settle-payments');

        $this->assertSame(0.0, $this->gateway->balance());
        $this->assertSame('full', $order->fresh()->refund_status);
        $this->assertSame(8050, $order->fresh()->refunded_amount);
        $this->assertSame(3, $this->gateway->count('REFUND'));
        $this->assertDatabaseCount('payment_transactions', 1);
    }
}
