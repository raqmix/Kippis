<?php

namespace Tests\Feature;

use App\Core\Models\Order;
use App\Core\Models\SquadPayment;
use App\Events\SquadCheckoutInitiated;
use App\Events\OrderCreated;
use App\Jobs\FinalizeSquadOrderJob;
use App\Jobs\PushOrderToFoodics;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\SquadTestCase;

/** Squad split payment, safety rules S1-S13 of KIP-42 (S7/S8/S12 have their own files). */
class SquadPaymentTest extends SquadTestCase
{
    public function test_happy_path_one_frictionless_and_one_challenge(): void
    {
        $checkout = $this->checkout()->assertOk();
        $checkout->assertJsonPath('data.session.status', 'awaiting_payments')->assertJsonPath('data.session.order_id', null);
        $this->assertSame(now()->addMinutes(10)->toIso8601String(), $checkout->json('data.session.payment_deadline_at'));

        $start = $this->api($this->host, 'POST', '/pay')->assertOk();
        $start->assertJsonPath('data.gateway.webview_base_url', 'https://gateway.test/')
            ->assertJsonPath('data.gateway.amount_egp', '50.00');
        $this->assertStringStartsWith('https://gateway.test/form/version/100/', $start->json('data.gateway.session_js_url'));

        $this->verify($this->host, $start->json('data.payment.idempotency_key'))->assertOk()
            ->assertJsonPath('data.requires_3ds', false)
            ->assertJsonPath('data.payment.status', 'paid')
            ->assertJsonPath('data.session.status', 'partially_paid');

        $this->gateway->auth = ['challenge'];
        $this->pay($this->guest)->assertOk()
            ->assertJsonPath('data.requires_3ds', true)
            ->assertJsonPath('data.callback_url_prefix', 'https://front.test')
            ->assertJsonPath('data.payment.status', 'paying')
            ->assertJsonPath('data.redirect_html', '<form>challenge ' . $this->share($this->guest)->gateway_order_id . '</form>');
        $this->assertSame(0, Order::count());

        $this->bankReturn($this->guest)->assertOk()
            ->assertSee('https://front.test/squad/' . $this->squad->id . '?payment=success', false);

        $order = $this->onlyOrder();
        $this->api($this->guest, 'GET')->assertOk()
            ->assertJsonPath('data.session.status', 'checked_out')
            ->assertJsonPath('data.session.order_id', $order->id);
        $this->assertSame('80.50', (string) $order->total);
        $this->assertSame('received', $order->status);
        $this->assertSame(80.5, $this->gateway->balance());
    }

    // S1 -----------------------------------------------------------------

    public function test_s1_pay_carries_the_authentication_and_never_runs_before_the_challenge(): void
    {
        $this->checkout();
        $this->gateway->auth = ['challenge', 'not_supported'];
        $this->pay($this->host);
        $this->assertSame(0, $this->gateway->count('PAY'));

        $this->bankReturn($this->host);
        $pay = $this->gateway->callsTo('PAY')[0];
        $this->assertSame('auth_1', $pay['body']['authentication']['transactionId']);
        $authenticate = $this->gateway->callsTo('AUTHENTICATE_PAYER')[0]['body'];
        $this->assertSame('50.00', $authenticate['order']['amount']);
        $this->assertSame('ar-EG', $authenticate['device']['browserDetails']['language']);
        $this->assertSame(
            'https://api.test/api/v1/payment/mastercard/squad-3ds-return/' . $pay['order'],
            $authenticate['authentication']['redirectResponseUrl']
        );

        // A card whose bank has no 3DS pays without a reference to one.
        $this->pay($this->guest)->assertJsonPath('data.payment.status', 'paid');
        $this->assertArrayNotHasKey('authentication', $this->gateway->callsTo('PAY')[1]['body']);
    }

    public function test_s1_failed_authentication_is_never_charged(): void
    {
        $this->checkout();
        foreach (['rejected' => 'authentication_failed', 'resubmit' => 'card_not_supported_use_another', 'lost' => 'payment_gateway_error'] as $mode => $reason) {
            $this->gateway->auth = [$mode];
            $this->pay($this->host)->assertOk()
                ->assertJsonPath('data.payment.status', 'failed')
                ->assertJsonPath('data.payment.failed_reason', $reason);
        }

        $this->gateway->auth = ['challenge'];
        $this->pay($this->host);
        $this->bankReturn($this->host, 'DO_NOT_PROCEED')->assertSee('payment_error=authentication_failed', false);
        $this->assertSame('failed', $this->share($this->host)->status);
        $this->assertSame(0, $this->gateway->count('PAY'));
    }

    // S2 -----------------------------------------------------------------

    public function test_s2_duplicate_verify_and_duplicate_return_charge_once(): void
    {
        $this->checkout();
        $key = $this->startPay($this->host);
        // The same request again while the first one is at the gateway.
        $this->gateway->duringPay = fn () => $this->verify($this->host, $key)->assertOk()->assertJsonPath('data.payment.status', 'paying');
        $this->verify($this->host, $key)->assertJsonPath('data.payment.status', 'paid');
        $this->verify($this->host, $key)->assertJsonPath('data.payment.status', 'paid');

        $this->gateway->auth = ['challenge'];
        $key = $this->startPay($this->guest);
        $this->verify($this->guest, $key);
        // Verify again shows the same challenge, without a new authentication.
        $this->verify($this->guest, $key)->assertJsonPath('data.requires_3ds', true);
        $this->assertSame(2, $this->gateway->count('AUTHENTICATE_PAYER'));

        $this->gateway->duringPay = function () use ($key) {
            $this->bankReturn($this->guest)->assertSee('payment_error=payment_processing', false);
            $this->verify($this->guest, $key)->assertJsonPath('data.payment.status', 'paying');
        };
        $this->bankReturn($this->guest)->assertSee('payment=success', false);
        $this->bankReturn($this->guest)->assertSee('payment=success', false);

        $this->assertSame(2, $this->gateway->count('PAY'));
        $this->assertSame(80.5, $this->gateway->balance());
        $this->onlyOrder();
    }

    public function test_s2_return_url_cannot_charge_before_or_without_a_challenge(): void
    {
        $this->checkout();
        $this->startPay($this->host);
        $this->bankReturn($this->host)->assertSee('payment_error=payment_processing', false);
        $this->get('/api/v1/payment/mastercard/squad-3ds-return/KIP-SQ-NOPE')->assertOk()
            ->assertSee('https://front.test/squad?payment_error=session_expired', false);
        $this->assertSame(0, $this->gateway->count('PAY'));
    }

    // S3 -----------------------------------------------------------------

    public function test_s3_timeout_then_lookup_says_paid(): void
    {
        $this->checkout();
        $this->gateway->pay = ['lost_after'];
        $this->pay($this->host)->assertOk()->assertJsonPath('data.payment.status', 'paid');

        $this->assertSame(1, $this->gateway->count('PAY'));
        $this->assertSame(50.0, $this->gateway->balance());
    }

    public function test_s3_no_new_attempt_until_the_gateway_says_not_paid(): void
    {
        foreach (['lost_before', 'error_500'] as $i => $mode) {
            $customer = [$this->host, $this->guest][$i];
            if ($i === 0) {
                $this->checkout();
            }
            $this->gateway->pay = [$mode];
            $this->pay($customer)->assertOk()->assertJsonPath('data.payment.status', 'paying');

            // Too early to believe "not paid": the PAY may still arrive.
            $this->api($customer, 'POST', '/pay')->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_BEING_CHECKED');
            $row = collect($this->api($customer, 'GET')->json('data.session.payments'))->firstWhere('member_id', $this->member($customer)->id);
            $this->assertTrue($row['being_checked']);

            $this->travel(61)->seconds();
            $first = $this->share($customer)->gateway_order_id;
            $this->pay($customer)->assertJsonPath('data.payment.status', 'paid');
            $this->assertNotSame($first, $this->share($customer)->gateway_order_id);
        }

        $this->assertSame(80.5, $this->gateway->balance());
        $this->onlyOrder();
    }

    public function test_s3_unreachable_gateway_keeps_the_payment_blocked_and_the_sweep_settles_it(): void
    {
        $this->checkout();
        $this->gateway->pay = ['lost_after'];
        $this->gateway->lookupDown = true;
        $this->pay($this->host)->assertJsonPath('data.payment.status', 'paying');
        $this->travel(2)->minutes();
        $this->api($this->host, 'POST', '/pay')->assertStatus(409);

        $this->gateway->lookupDown = false;
        $this->artisan('squad:settle-payments')->assertSuccessful();
        $this->assertSame('paid', $this->share($this->host)->status);
        $this->assertSame(1, $this->gateway->count('PAY'));
    }

    public function test_s3_a_request_that_died_while_charging_is_looked_up(): void
    {
        $this->checkout();
        $this->startPay($this->host);
        $share = $this->share($this->host);
        // Killed after the gateway took the money: nothing recorded.
        $share->update(['gateway_stage' => 'charging', 'charge_started_at' => now()]);
        $this->gateway->orders[$share->gateway_order_id] = ['captured' => 50.0, 'refunded' => 0.0, 'status' => 'CAPTURED', 'tx' => []];

        $this->artisan('squad:settle-payments');
        $this->assertSame('charging', $share->fresh()->gateway_stage);
        $this->travel(95)->seconds();
        $this->artisan('squad:settle-payments');
        $this->assertSame('paid', $share->fresh()->status);
    }

    public function test_s3_success_that_arrives_after_the_attempt_was_written_off(): void
    {
        $this->checkout();
        $key = $this->startPay($this->host);
        // The PAY hangs so long that the sweep gives it up as not paid.
        $giveUp = function () {
            $this->travel(2)->minutes();
            $this->artisan('squad:settle-payments');
            $this->assertSame('failed', $this->share($this->host)->status);
        };
        $this->gateway->duringPay = $giveUp;
        $this->verify($this->host, $key)->assertJsonPath('data.payment.status', 'paid');
        $this->assertSame(50.0, $this->gateway->balance());

        // Same, but the member already started again: the old charge goes back.
        $key = $this->startPay($this->guest);
        $this->gateway->duringPay = function () {
            $this->travel(2)->minutes();
            $this->artisan('squad:settle-payments');
            $this->startPay($this->guest);
        };
        $this->verify($this->guest, $key)->assertJsonPath('data.payment.status', 'paying');
        $this->assertSame(50.0, $this->gateway->balance());
        $this->assertSame(1, $this->gateway->count('REFUND'));
    }

    public function test_decline_then_retry_uses_a_new_gateway_order(): void
    {
        $this->checkout();
        $this->gateway->pay = ['decline', 'blocked', 'ok'];
        $first = $this->startPay($this->host);
        $this->verify($this->host, $first)->assertOk()
            ->assertJsonPath('data.requires_3ds', false)
            ->assertJsonPath('data.payment.status', 'failed')
            ->assertJsonPath('data.payment.failed_reason', 'payment_declined');
        $this->pay($this->host)->assertJsonPath('data.payment.status', 'failed');
        $this->pay($this->host)->assertJsonPath('data.payment.status', 'paid')->assertJsonPath('data.payment.failed_reason', null);

        $this->assertCount(3, array_unique(array_column($this->gateway->callsTo('PAY'), 'order')));
        $this->assertSame(50.0, $this->gateway->balance());
        $this->verify($this->host, $first)->assertStatus(422); // replaced attempt
        $this->api($this->host, 'POST', '/pay')->assertStatus(422); // already paid
    }

    public function test_a_captured_amount_that_differs_is_never_accepted(): void
    {
        $this->checkout();
        $this->startPay($this->host);
        $share = $this->share($this->host);
        $share->update(['gateway_stage' => 'unknown', 'charge_started_at' => now()->subMinutes(5)]);
        $this->gateway->orders[$share->gateway_order_id] = ['captured' => 5.0, 'refunded' => 0.0, 'status' => 'CAPTURED', 'tx' => []];
        Log::spy();

        $this->artisan('squad:settle-payments');

        $this->assertSame('paying', $share->fresh()->status);
        Log::shouldHaveReceived('critical')->withArgs(fn ($m) => $m === 'SQUAD_CAPTURED_AMOUNT_MISMATCH');
    }

    // S4 -----------------------------------------------------------------

    public function test_s4_money_found_after_the_squad_closed_is_refunded(): void
    {
        $this->checkout();
        $this->pay($this->host);
        $this->gateway->pay = ['lost_after'];
        $this->gateway->lookupDown = true;
        $this->pay($this->guest)->assertJsonPath('data.payment.status', 'paying');

        // Past the deadline the unknown charge holds the squad for a while.
        $this->travel(11)->minutes();
        $this->artisan('squad:settle-payments');
        $this->assertSame('partially_paid', $this->squadStatus());
        $this->travel(10)->minutes();
        $this->artisan('squad:settle-payments');
        $this->assertSame('50.00', (string) $this->onlyOrder()->total);
        $this->assertSame('timed_out', $this->share($this->guest)->status);

        $this->gateway->lookupDown = false;
        $this->artisan('squad:settle-payments');
        $share = $this->share($this->guest);
        $this->assertSame('refunded', $share->status);
        $this->assertSame('paid_after_squad_closed', $share->failed_reason);
        $this->assertSame(50.0, $this->gateway->balance());
    }

    /** The row lock should make this impossible; the money must come back even so. */
    public function test_s4_pay_that_finishes_after_skip_cancel_or_close_is_refunded(): void
    {
        $this->checkout();
        $squad = $this->squad;
        $cases = [
            'skipped'   => fn () => $this->share($this->host)->update(['status' => 'skipped']),
            'cancelled' => fn () => $squad->fresh()->update(['status' => 'cancelled']),
        ];
        foreach ($cases as $close) {
            $squad->fresh()->update(['status' => 'awaiting_payments']);
            $this->share($this->host)->update(['status' => 'pending', 'gateway_stage' => 'ready', 'refund_attempts' => 0, 'refund_transaction_id' => null]);
            $key = $this->startPay($this->host);
            $this->gateway->duringPay = $close;
            $this->verify($this->host, $key)->assertJsonPath('data.payment.status', 'refunded');
            $this->assertSame(0.0, $this->gateway->balance());
        }
        $this->assertSame(2, $this->gateway->count('REFUND'));
    }

    public function test_s4_failed_refund_is_logged_visible_and_retried(): void
    {
        $this->checkout();
        $this->pay($this->host);
        $this->gateway->refund = ['decline'];
        Log::spy();
        $this->api($this->host, 'DELETE')->assertOk();

        Log::shouldHaveReceived('critical')->withArgs(fn ($m) => $m === 'SQUAD_REFUND_FAILED');
        $this->assertSame('paid', $this->share($this->host)->status); // never looks unpaid
        $this->assertTrue($this->api($this->host, 'GET')->json('data.session.payments.0.refund_pending'));

        $this->travel(11)->minutes();
        $this->artisan('squad:settle-payments');
        $this->assertSame('refunded', $this->share($this->host)->status);
        $this->assertSame(0.0, $this->gateway->balance());
    }

    public function test_s4_refund_with_a_lost_answer_is_not_sent_twice(): void
    {
        $this->checkout();
        $this->pay($this->host);
        $this->gateway->refund = ['lost_after'];
        $this->api($this->host, 'DELETE')->assertOk();
        $this->travel(11)->minutes();
        $this->artisan('squad:settle-payments');

        $this->assertSame('refunded', $this->share($this->host)->status);
        $this->assertSame(1, $this->gateway->count('REFUND'));
        $this->assertSame(0.0, $this->gateway->balance());
    }

    // S5 -----------------------------------------------------------------

    public function test_s5_nothing_closes_the_squad_while_a_charge_is_running(): void
    {
        $this->checkout();
        $this->pay($this->host);
        $key = $this->startPay($this->guest);
        $guest = $this->member($this->guest)->id;

        $this->gateway->duringPay = function () use ($guest) {
            $this->assertSame(1, DB::transactionLevel(), 'PAY must not run inside a transaction'); // 1 = RefreshDatabase
            $this->api($this->host, 'POST', '/push-now')->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_IN_PROGRESS');
            $this->api($this->host, 'POST', '/skip-member', ['member_id' => $guest])->assertStatus(409);
            $this->api($this->host, 'DELETE')->assertStatus(409);
            $this->squad->fresh()->update(['payment_deadline_at' => now()->subSeconds(5)]);
            FinalizeSquadOrderJob::dispatchSync($this->squad->id);
            $this->artisan('squad:settle-payments');
            $this->assertSame('partially_paid', $this->squadStatus());
        };
        $this->verify($this->guest, $key)->assertJsonPath('data.payment.status', 'paid');

        $this->assertSame('80.50', (string) $this->onlyOrder()->total);
        $this->assertSame(80.5, $this->gateway->balance());
    }

    public function test_s5_closing_before_the_charge_stops_the_charge(): void
    {
        foreach (['push-now', 'skip', 'cancel'] as $how) {
            $this->refreshSquad();
            $this->checkout()->assertOk();
            $this->pay($this->host);
            $paysBefore = $this->gateway->count('PAY');
            $this->gateway->auth = ['challenge'];
            $this->pay($this->guest);

            match ($how) {
                'push-now' => $this->api($this->host, 'POST', '/push-now')->assertOk(),
                'skip'     => $this->api($this->host, 'POST', '/skip-member', ['member_id' => $this->member($this->guest)->id])->assertOk(),
                'cancel'   => $this->api($this->host, 'DELETE')->assertOk(),
            };

            $this->bankReturn($this->guest)->assertSee('payment_error=squad_closed', false);
            $this->assertSame($paysBefore, $this->gateway->count('PAY'), $how);
        }
        // Two orders of 50.00; the cancelled squad's 50.00 went back.
        $this->assertSame(2, Order::count());
        $this->assertSame(100.0, $this->gateway->balance());
    }

    public function test_s5_deadline_during_the_challenge_stops_the_charge(): void
    {
        $this->checkout();
        $this->gateway->auth = ['challenge'];
        $this->pay($this->host);
        $this->travel(11)->minutes();
        $this->bankReturn($this->host)->assertSee('payment_error=squad_closed', false);

        $this->assertSame(0, $this->gateway->count('PAY'));
        $this->assertSame('cancelled', $this->squadStatus());
    }

    public function test_s5_cancel_during_authentication_stops_the_charge(): void
    {
        $this->checkout();
        $this->gateway->duringAuth = fn () => $this->api($this->host, 'DELETE')->assertOk();
        $this->pay($this->guest)->assertJsonPath('data.payment.status', 'failed');
        $this->assertSame(0, $this->gateway->count('PAY'));
    }

    // S6 -----------------------------------------------------------------

    public function test_s6_one_member_never_pays(): void
    {
        $this->checkout();
        $this->pay($this->host);
        $this->travel(11)->minutes();
        FinalizeSquadOrderJob::dispatchSync($this->squad->id);
        FinalizeSquadOrderJob::dispatchSync($this->squad->id);
        $this->artisan('squad:settle-payments');

        $order = $this->onlyOrder();
        $this->assertSame('50.00', (string) $order->total);
        $this->assertSame([$this->latte->id], array_column($order->items_snapshot, 'product_id'));
        $this->assertSame('timed_out', $this->share($this->guest)->status);
        $this->api($this->guest, 'POST', '/pay')->assertStatus(422);
        $this->assertSame(50.0, $this->gateway->balance());
    }

    public function test_s6_push_now_and_skip_leave_only_paid_items(): void
    {
        $this->checkout();
        $this->api($this->host, 'POST', '/push-now')->assertStatus(422); // nothing paid yet
        $this->pay($this->guest);
        $res = $this->api($this->host, 'POST', '/push-now')->assertOk();
        $order = $this->onlyOrder();
        $this->assertSame($order->id, $res->json('data.order_id'));
        $this->assertSame('30.50', (string) $order->total);
        $this->api($this->host, 'POST', '/push-now')->assertOk()->assertJsonPath('data.order_id', $order->id);
        $this->onlyOrder();
    }

    public function test_s6_failed_member_does_not_close_the_squad(): void
    {
        $this->checkout();
        $this->pay($this->host);
        $this->gateway->pay = ['decline'];
        $this->pay($this->guest);
        $this->assertSame('partially_paid', $this->squadStatus());

        $this->api($this->host, 'POST', '/skip-member', ['member_id' => $this->member($this->guest)->id])->assertOk();
        $this->assertSame('50.00', (string) $this->onlyOrder()->total);
    }

    public function test_s6_amounts_add_up_in_piasters(): void
    {
        $odd = $this->product(19.99);
        $this->api($this->host, 'POST', '/items', ['product_id' => $odd->id, 'quantity' => 3])->assertOk();
        $this->checkout();
        $this->pay($this->host);
        $this->pay($this->guest);

        $order = $this->onlyOrder();
        $lines = collect($order->items_snapshot)->sum(fn ($l) => (int) round($l['price'] * 100) * $l['quantity']);
        $this->assertSame(5000 + 5997 + 3050, $lines);
        $this->assertSame($lines, (int) SquadPayment::sum('share_piasters'));
        $this->assertSame('140.47', (string) $order->total);
        $this->assertSame(140.47, $this->gateway->balance());
    }

    public function test_s6_nobody_paid_cancels_the_squad(): void
    {
        $this->checkout();
        $this->travel(11)->minutes();
        FinalizeSquadOrderJob::dispatchSync($this->squad->id);
        $this->assertSame('cancelled', $this->squadStatus());
        $this->assertSame(0, Order::count());
    }

    // S9 -----------------------------------------------------------------

    public function test_s9_closed_branch_or_inactive_item_blocks_checkout(): void
    {
        $this->travelTo(now()->setTime(23, 30));
        $this->squad->update(['expires_at' => now()->addHour()]);
        $this->checkout()->assertStatus(422)->assertJsonPath('error.code', 'BRANCH_CLOSED');
        $this->travelTo(now()->setTime(12, 0));

        $this->tea->stores()->updateExistingPivot($this->store->id, ['is_available' => false]);
        $this->checkout()->assertStatus(422)->assertJsonPath('error.code', 'ITEMS_UNAVAILABLE');
        $this->tea->stores()->updateExistingPivot($this->store->id, ['is_available' => true]);
        $this->tea->update(['is_active' => false]);
        $this->checkout()->assertStatus(422);

        $this->assertSame('open', $this->squadStatus());
        $this->assertSame(0, SquadPayment::count());
    }

    public function test_s9_only_members_see_and_only_the_host_controls(): void
    {
        $stranger = \App\Core\Models\Customer::factory()->create();
        $this->api($stranger, 'GET')->assertStatus(403);
        $this->api($stranger, 'GET', '/cart')->assertStatus(403);
        $this->checkout();
        $key = $this->startPay($this->host);
        $this->api($stranger, 'POST', '/pay')->assertStatus(422);
        $this->verify($stranger, $key)->assertStatus(422);
        $this->verify($this->guest, $key)->assertStatus(422);

        foreach ([$stranger, $this->guest] as $notHost) {
            $this->api($notHost, 'POST', '/lock')->assertStatus(422);
            $this->api($notHost, 'POST', '/checkout', ['store_id' => $this->store->id])->assertStatus(422);
            $this->api($notHost, 'POST', '/push-now')->assertStatus(422);
            $this->api($notHost, 'POST', '/skip-member', ['member_id' => $this->member($this->host)->id])->assertStatus(422);
            $this->api($notHost, 'DELETE')->assertStatus(422);
        }
        $this->assertSame('awaiting_payments', $this->squadStatus());
        $this->assertSame([], $this->gateway->calls);
    }

    public function test_s9_cart_is_frozen_once_checkout_started(): void
    {
        $this->checkout();
        $item = $this->squad->cartItems()->first();
        $this->api($this->host, 'POST', '/items', ['product_id' => $this->tea->id])->assertStatus(422);
        $this->api($this->host, 'PUT', "/items/{$item->id}", ['quantity' => 5])->assertStatus(422);
        $this->api($this->host, 'DELETE', "/items/{$item->id}")->assertStatus(422);
        $this->api($this->guest, 'POST', '/leave')->assertStatus(422);
        $this->api($this->host, 'POST', '/lock')->assertStatus(422);
        $this->checkout()->assertStatus(422);
        $this->assertSame(2, SquadPayment::count());
        $this->assertSame(1, $item->fresh()->quantity);
    }

    // S10 ----------------------------------------------------------------

    public function test_s10_broken_broadcast_push_and_listeners_do_not_break_payments(): void
    {
        config(['broadcasting.default' => 'broken', 'broadcasting.connections.broken' => ['driver' => 'does-not-exist']]);
        Event::listen(SquadCheckoutInitiated::class, fn () => throw new \RuntimeException('fcm down'));
        Event::listen(OrderCreated::class, fn () => throw new \RuntimeException('listener down'));
        Queue::fake([PushOrderToFoodics::class]);

        $this->checkout()->assertOk();
        $this->pay($this->host)->assertOk()->assertJsonPath('data.payment.status', 'paid');
        $this->pay($this->guest)->assertOk()->assertJsonPath('data.session.status', 'checked_out');

        $order = $this->onlyOrder();
        Queue::assertPushed(PushOrderToFoodics::class, fn ($job) => $job->orderId === $order->id);
    }

    public function test_s10_failing_order_creation_does_not_hide_a_payment(): void
    {
        $this->checkout();
        $this->pay($this->host);
        $fail = true;
        Order::creating(function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('db down');
            }
        });
        $this->pay($this->guest)->assertOk()->assertJsonPath('data.payment.status', 'paid');
        $this->assertSame(0, Order::count());

        $fail = false;
        $this->artisan('squad:settle-payments');
        $this->assertSame('80.50', (string) $this->onlyOrder()->total);
    }

    // S11 ----------------------------------------------------------------

    public function test_s11_sweep_enforces_the_deadline_without_the_job(): void
    {
        Queue::fake([FinalizeSquadOrderJob::class]);
        $this->checkout();
        Queue::assertPushed(FinalizeSquadOrderJob::class, fn ($job) => now()->addMinutes(10)->equalTo($job->delay));
        $this->pay($this->host);

        $this->travel(9)->minutes();
        $this->artisan('squad:settle-payments');
        $this->assertSame('partially_paid', $this->squadStatus());

        $this->travel(2)->minutes();
        $this->artisan('squad:settle-payments');
        $this->assertSame('checked_out', $this->squadStatus());

        $scheduled = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'squad:settle-payments'));
        $this->assertSame('* * * * *', $scheduled?->expression);
    }

    // S13 ----------------------------------------------------------------

    public function test_s13_response_keys_of_old_apps_stay(): void
    {
        $session = $this->checkout()->assertOk()->json('data.session');
        $this->assertSame([], array_diff([
            'id', 'invite_code', 'status', 'expires_at', 'payment_deadline_at', 'payment_method',
            'store', 'host', 'members', 'cart', 'payments', 'payment_summary',
        ], array_keys($session)));
        $this->assertSame([], array_diff(
            ['id', 'member_id', 'share_piasters', 'status', 'paid_at', 'failed_reason', 'idempotency_key'],
            array_keys($session['payments'][0])
        ));
        $this->assertSame([], array_diff(
            ['id', 'product_id', 'name_en', 'quantity', 'unit_price', 'line_total', 'note', 'member_id'],
            array_keys($session['cart']['items'][0])
        ));

        $pay = $this->api($this->host, 'POST', '/pay')->json('data');
        $this->assertSame(['id', 'idempotency_key', 'share_piasters', 'status'], array_keys($pay['payment']));
        $this->assertSame([], array_diff(
            ['session_id', 'session_js_url', 'gateway_order', 'transaction_id', 'amount_egp', 'currency'],
            array_keys($pay['gateway'])
        ));
        $this->assertArrayHasKey('deadline_at', $pay);

        // Old apps send no browser details.
        $verify = $this->api($this->host, 'POST', '/pay/verify', ['idempotency_key' => $pay['payment']['idempotency_key']])->assertOk()->json('data');
        $this->assertSame(['id', 'status', 'failed_reason', 'paid_at'], array_keys($verify['payment']));
        $this->assertArrayHasKey('session', $verify);
    }

    // Other --------------------------------------------------------------

    public function test_gateway_down_at_start_leaves_the_share_untouched(): void
    {
        $this->checkout();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response(['error' => []], 500)]);
        $this->api($this->host, 'POST', '/pay')->assertStatus(502);
        $this->assertSame('pending', $this->share($this->host)->status);
    }

    public function test_free_share_needs_no_card(): void
    {
        $free = $this->product(0);
        $this->squad->cartItems()->where('squad_member_id', $this->member($this->guest)->id)->delete();
        $this->api($this->guest, 'POST', '/items', ['product_id' => $free->id])->assertOk();
        $this->checkout()->assertOk();
        $this->assertSame('paid', $this->share($this->guest)->status);
        $this->pay($this->host);
        $this->assertCount(2, $this->onlyOrder()->items_snapshot);
    }

    private function refreshSquad(): void
    {
        $service = $this->service();
        $this->squad->fresh()->update(['status' => 'cancelled']);
        $this->squad = $service->createSession($this->host);
        $service->joinSession($this->guest, $this->squad->invite_code);
        $service->addItem($this->member($this->host), ['product_id' => $this->latte->id]);
        $service->addItem($this->member($this->guest), ['product_id' => $this->tea->id]);
    }
}
