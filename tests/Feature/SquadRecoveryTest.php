<?php

namespace Tests\Feature;

use App\Console\Commands\SettleSquadPaymentsCommand;
use App\Core\Models\Admin;
use App\Core\Models\Customer;
use App\Core\Models\Order;
use App\Core\Models\SquadPayment;
use App\Core\Models\SquadReplacedCharge;
use App\Events\OrderStatusUpdated;
use App\Jobs\PushOrderToFoodics;
use App\Services\RefundService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\SquadTestCase;

/** What the sweep may and may not do with what it finds, and what must survive. */
class SquadRecoveryTest extends SquadTestCase
{
    /** @var string[] messages logged as critical */
    private array $critical = [];

    protected function setUp(): void
    {
        parent::setUp();
        Log::listen(function ($m) {
            if ($m->level === 'critical') {
                $this->critical[] = $m->message;
            }
        });
    }

    private function sweep(): void
    {
        $this->artisan(SettleSquadPaymentsCommand::class)->assertSuccessful();
    }

    private function logged(string $message): int
    {
        return count(array_keys($this->critical, $message, true));
    }

    private function paidOrder(): Order
    {
        $this->checkout();
        $this->pay($this->host);
        $this->pay($this->guest);

        return $this->onlyOrder();
    }

    // --- Old squads ------------------------------------------------------

    public function test_a_squad_just_past_its_deadline_still_becomes_an_order(): void
    {
        $this->checkout();
        $this->pay($this->host);
        $this->travel(39)->minutes(); // 10 minutes to pay, then 29 of outage
        $this->sweep();

        $this->assertSame('50.00', (string) $this->onlyOrder()->total);
        $this->assertSame(0, $this->logged('SQUAD_TOO_OLD_TO_ORDER'));
    }

    public function test_an_old_paid_squad_is_reported_once_and_left_alone(): void
    {
        $this->checkout();
        $this->pay($this->host);
        // As written by the code before KIP-42.
        SquadPayment::query()->update(['gateway_stage' => null]);
        $this->travel(20)->days();
        Queue::fake();

        $this->sweep();
        $this->sweep();
        (new \App\Jobs\FinalizeSquadOrderJob($this->squad->id))->handle($this->service());

        $this->assertSame(1, $this->logged('SQUAD_TOO_OLD_TO_ORDER'));
        $this->assertSame(0, Order::count());
        Queue::assertNotPushed(PushOrderToFoodics::class);
        $this->assertSame(0, $this->gateway->count('REFUND'));
        $this->assertSame('paid', $this->share($this->host)->status);
        $this->assertSame('partially_paid', $this->squadStatus());

        // The host cannot order it any more either, but can cancel and refund it.
        $this->api($this->host, 'POST', '/push-now')->assertStatus(422)->assertJsonPath('error.code', 'SQUAD_TOO_OLD');
        $this->assertSame(0, Order::count());
        $this->api($this->host, 'DELETE')->assertOk();
        $this->assertSame(0.0, $this->gateway->balance());
    }

    public function test_an_old_squad_without_a_deadline_is_not_ordered(): void
    {
        $this->checkout();
        $this->pay($this->host);
        $this->squad->fresh()->update(['payment_deadline_at' => null]);
        $this->travel(2)->days();
        $this->sweep();

        $this->assertSame(1, $this->logged('SQUAD_TOO_OLD_TO_ORDER'));
        $this->assertSame(0, Order::count());
    }

    public function test_an_old_attempt_from_before_kip_42_is_reported_not_closed(): void
    {
        $this->checkout();
        $this->startPay($this->host);
        SquadPayment::query()->update(['gateway_stage' => null]);
        $this->travel(2)->days();
        $this->sweep();

        $this->assertSame(1, $this->logged('SQUAD_TOO_OLD_TO_ORDER'));
        $this->assertSame('awaiting_payments', $this->squadStatus());
    }

    public function test_an_old_squad_nobody_paid_is_just_closed(): void
    {
        $this->checkout();
        $this->travel(2)->days();
        $this->sweep();

        $this->assertSame('cancelled', $this->squadStatus());
        $this->assertSame([], $this->critical);
    }

    // --- Deleted accounts --------------------------------------------------

    public function test_every_squad_answer_works_after_the_host_deleted_their_account(): void
    {
        $this->checkout();
        $this->host->delete();

        $this->api($this->guest, 'GET')->assertOk()
            ->assertJsonPath('data.session.host', ['id' => $this->host->id, 'name' => $this->host->name]);
        $this->actingAs($this->guest, 'api')->getJson('/api/v1/squad')->assertOk()->assertJsonCount(1, 'data.squads');
        $this->pay($this->guest)->assertOk()->assertJsonPath('data.payment.status', 'paid');

        $this->travel(11)->minutes();
        $this->sweep();
        $this->assertSame('30.50', (string) $this->onlyOrder()->total);
        $this->api($this->guest, 'GET')->assertOk();
    }

    public function test_pruning_deleted_customers_keeps_the_payment_records(): void
    {
        $this->checkout();
        $this->pay($this->host);
        $this->pay($this->guest);
        $hostMember  = $this->member($this->host);
        $guestMember = $this->member($this->guest);

        $this->host->delete();
        $this->travel(91)->days();
        $this->artisan('data:prune')->assertSuccessful();

        $this->assertNull(Customer::withTrashed()->find($this->host->id));
        $this->assertSame(2, SquadPayment::where('status', 'paid')->count());
        $this->assertNull($this->squad->fresh()->host_id);
        $this->assertNull($hostMember->fresh()->customer_id);
        $this->assertNull($hostMember->fresh()->nickname);
        $this->assertSame($this->guest->name, $guestMember->fresh()->nickname);
        $this->api($this->guest, 'GET')->assertOk()->assertJsonPath('data.session.host', null);

        $this->guest->delete();
        $this->travel(91)->days();
        $this->artisan('data:prune')->assertSuccessful();
        $this->assertSame(2, SquadPayment::whereNotNull('gateway_order_id')->count());
    }

    // --- Refunds that were cut off -------------------------------------------

    public function test_an_interrupted_admin_refund_is_finished_with_the_same_id(): void
    {
        $order = $this->paidOrder();
        // The request died after the first refund reached the gateway.
        $this->share($this->host)->update(['gateway_stage' => 'refunding', 'failed_reason' => 'admin_refund', 'refund_transaction_id' => 'refund_1', 'refund_started_at' => now()]);
        $this->share($this->guest)->update(['gateway_stage' => 'refund_due', 'failed_reason' => 'admin_refund']);

        $this->sweep();
        $this->assertSame(0, $this->gateway->count('REFUND')); // may still be running

        $this->travel(11)->minutes();
        $this->sweep();
        $this->assertSame(['refund_1', 'refund_1'], array_column($this->gateway->callsTo('REFUND'), 'tx'));
        $this->assertSame(0.0, $this->gateway->balance());
        $this->assertSame(1, $this->logged('SQUAD_ADMIN_REFUND_FINISHED'));

        // The admin repeats it to record it: no money moves again.
        $refund = app(RefundService::class)->void($order->fresh(), Admin::factory()->create(), 'again');
        $this->assertSame('completed', $refund->status);
        $this->assertSame('voided', $order->fresh()->status);
        $this->assertSame(2, $this->gateway->count('REFUND'));
    }

    public function test_a_throwing_listener_does_not_stop_the_refund_of_a_cancelled_order(): void
    {
        $order = $this->paidOrder();
        Event::listen(OrderStatusUpdated::class, fn () => throw new \RuntimeException('socket server down'));

        try {
            $order->update(['status' => 'cancelled']);
        } catch (\RuntimeException) {
        }

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(0.0, $this->gateway->balance());
    }

    public function test_the_sweep_refunds_a_cancelled_order_that_was_missed(): void
    {
        $order = $this->paidOrder();
        DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled']); // no observer

        $this->sweep();
        $this->travel(2)->minutes();
        $this->sweep();

        $this->assertSame(0.0, $this->gateway->balance());
        $this->assertSame('full', $order->fresh()->refund_status);
        $this->assertSame(2, $this->gateway->count('REFUND'));
    }

    public function test_a_cancelled_order_from_before_kip_42_is_not_refunded_by_the_sweep(): void
    {
        $order = $this->paidOrder();
        SquadPayment::query()->update(['gateway_stage' => null]);
        DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled']);

        $this->sweep();
        $this->travel(2)->minutes();
        $this->sweep();
        $this->assertSame(0, $this->gateway->count('REFUND'));
    }

    public function test_the_refund_of_a_replaced_attempt_is_retried(): void
    {
        $this->checkout();
        $key = $this->startPay($this->guest);
        $this->gateway->refund = ['lost_after'];
        $this->gateway->duringPay = function () {
            $this->travel(2)->minutes();
            $this->sweep();
            $this->startPay($this->guest);
        };
        $this->verify($this->guest, $key)->assertOk();

        $charge = SquadReplacedCharge::sole();
        $this->assertSame('refund_failed', $charge->gateway_stage);
        $this->assertNotSame($this->share($this->guest)->gateway_order_id, $charge->gateway_order_id);

        $this->travel(11)->minutes();
        $this->sweep();
        $this->assertSame('refunded', $charge->fresh()->gateway_stage);
        $this->assertSame(1, $this->gateway->count('REFUND')); // the lookup showed it had gone through
        $this->assertSame(0.0, $this->gateway->balance());

        // A refusal is tried again under a new id.
        $charge->update(['gateway_stage' => 'refund_due', 'refund_transaction_id' => null]);
        $this->gateway->orders[$charge->gateway_order_id] = ['captured' => 30.5, 'refunded' => 0.0, 'status' => 'CAPTURED', 'tx' => []];
        $this->gateway->refund = ['decline'];
        $this->travel(2)->minutes();
        $this->sweep();
        $this->assertSame('refund_failed', $charge->fresh()->gateway_stage);
        $this->travel(11)->minutes();
        $this->sweep();
        $this->assertSame('refunded', $charge->fresh()->gateway_stage);
        $this->assertSame(['refund_1', 'refund_1', 'refund_2'], array_column($this->gateway->callsTo('REFUND'), 'tx'));
        $this->assertSame(0.0, $this->gateway->balance());
    }

    // --- What the app sees -----------------------------------------------------

    public function test_refund_failed_is_sent_to_the_app(): void
    {
        $this->checkout();
        $this->pay($this->host);
        $this->api($this->host, 'GET')->assertJsonPath('data.session.payments.0.refund_failed', false);

        $this->gateway->refund = ['decline'];
        $this->api($this->host, 'DELETE')->assertOk();
        $this->api($this->host, 'GET')
            ->assertJsonPath('data.session.payments.0.refund_failed', true)
            ->assertJsonPath('data.session.payments.0.refund_pending', true);

        $this->travel(11)->minutes();
        $this->sweep();
        $this->api($this->host, 'GET')
            ->assertJsonPath('data.session.payments.0.status', 'refunded')
            ->assertJsonPath('data.session.payments.0.refund_failed', false);
    }

    public function test_being_checked_stays_on_after_the_share_timed_out(): void
    {
        $this->checkout();
        $this->pay($this->guest);
        $this->gateway->pay = ['lost_after'];
        $this->gateway->lookupDown = true;
        $this->pay($this->host)->assertJsonPath('data.session.payments.0.being_checked', true);

        $this->travel(21)->minutes();
        $this->sweep();
        $this->assertSame('checked_out', $this->squadStatus());
        $this->api($this->host, 'GET')
            ->assertJsonPath('data.session.payments.0.status', 'timed_out')
            ->assertJsonPath('data.session.payments.0.being_checked', true);

        $this->gateway->lookupDown = false;
        $this->travel(1)->minutes();
        $this->sweep();
        $this->api($this->host, 'GET')
            ->assertJsonPath('data.session.payments.0.status', 'refunded')
            ->assertJsonPath('data.session.payments.0.being_checked', false);
    }

    public function test_items_have_their_arabic_name(): void
    {
        $this->latte->update(['name_json' => ['en' => 'Latte', 'ar' => 'لاتيه']]);
        $this->api($this->host, 'GET')
            ->assertJsonPath('data.session.cart.items.0.name_en', 'Latte')
            ->assertJsonPath('data.session.cart.items.0.name_ar', 'لاتيه');
    }

    // --- The sweep itself ----------------------------------------------------------

    public function test_the_sweep_stops_when_its_time_is_used_and_continues_next_time(): void
    {
        $this->checkout();
        $this->pay($this->host);
        $this->pay($this->guest);
        $this->squad->fresh()->update(['status' => 'cancelled']);
        SquadPayment::query()->update(['gateway_stage' => 'refund_due', 'failed_reason' => 'session_cancelled', 'updated_at' => now()->subMinutes(5)]);

        $this->service()->settleOpenPayments(budgetSeconds: 0);
        $this->assertSame(1, $this->gateway->count('REFUND'));
        $this->service()->settleOpenPayments(budgetSeconds: 0);
        $this->assertSame(2, $this->gateway->count('REFUND'));
        $this->assertSame(0.0, $this->gateway->balance());
    }

    public function test_the_sweep_runs_in_the_background_without_overlap(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'squad:settle-payments'));

        $this->assertNotNull($event);
        $this->assertTrue($event->runInBackground);
        $this->assertTrue($event->withoutOverlapping);
    }
}
