<?php

namespace Tests\Feature;

use App\Core\Models\Setting;
use App\Jobs\SendPaymentAlertMail;
use App\Mail\PaymentAlertMail;
use App\Services\Alerts\PaymentAlerts;
use App\Services\CartPaymentClaim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Payment problems that are logged must also reach the team by mail. */
class PaymentAlertTest extends TestCase
{
    use RefreshDatabase;

    private function recipients(string $value = 'ops@example.com, lead@example.com'): void
    {
        Setting::set(PaymentAlerts::RECIPIENTS_SETTING, $value, 'string', 'alerts');
    }

    public function test_nothing_is_queued_or_sent_without_recipients(): void
    {
        Mail::fake();
        Queue::fake();

        Log::critical('CART_PAYMENT_UNRESOLVED', ['cart_id' => 1]);
        $this->recipients(' , not-an-address');
        Log::critical('CART_PAYMENT_UNRESOLVED', ['cart_id' => 2]);

        Queue::assertNothingPushed();
        Mail::assertNothingOutgoing();
        $this->artisan('alerts:test')->assertFailed();
    }

    public static function codes(): array
    {
        return array_map(fn (string $code) => [$code], array_combine(
            array_keys(PaymentAlerts::CODES),
            array_keys(PaymentAlerts::CODES)
        ));
    }

    #[DataProvider('codes')]
    public function test_each_code_is_mailed(string $code): void
    {
        Mail::fake();
        $this->recipients();

        Log::error($code, ['order_id' => 7]);

        Mail::assertSent(PaymentAlertMail::class, fn (PaymentAlertMail $mail) => $mail->code === $code
            && $mail->hasTo('ops@example.com') && $mail->hasTo('lead@example.com'));
        Mail::assertSentCount(1);
    }

    public function test_other_log_lines_are_not_mailed(): void
    {
        Mail::fake();
        $this->recipients();

        Log::critical('SOMETHING_ELSE', ['order_id' => 7]);

        Mail::assertNothingOutgoing();
    }

    public function test_the_mail_has_only_the_allowed_fields(): void
    {
        config(['mail.default' => 'array']);
        $this->recipients();
        $this->travelTo('2026-01-10 10:00:00 UTC');

        Log::critical('3DS_RETURN_CART_GONE_AFTER_PAY', [
            'gateway_order_id' => 'ord_1', 'customer_id' => 5, 'amount' => '75.50',
            'error' => 'SECRET-ERROR', 'token' => 'SECRET-TOKEN', 'session_id' => 'SECRET-SESSION',
            'payload' => ['card' => 'SECRET-CARD'], 'action_required' => 'SECRET-TEXT',
        ]);

        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $raw = $sent[0]->getOriginalMessage()->toString();
        $text = $sent[0]->getOriginalMessage()->getTextBody();
        $this->assertStringNotContainsString('SECRET', $raw);
        foreach (['2026-01-10 12:00 (Cairo)', 'Payment reference: ord_1', 'Customer id: 5', 'Amount: 75.50 EGP', 'What to do: Refund'] as $line) {
            $this->assertStringContainsString($line, $text);
        }
    }

    public function test_a_repeat_is_mailed_once_in_six_hours(): void
    {
        Mail::fake();
        $this->recipients();
        $log = fn (int $id) => Log::critical('SQUAD_PAYMENT_STILL_UNKNOWN', ['squad_payment_id' => $id]);

        $log(1);
        $log(1);
        $log(2);
        Mail::assertSentCount(2);

        $this->travel(7)->hours();
        $log(1);
        Mail::assertSentCount(3);
    }

    public function test_one_incident_with_two_codes_is_mailed_once(): void
    {
        Mail::fake();
        $this->recipients();

        Log::critical('3DS_RETURN_AMOUNT_MISMATCH', ['gateway_order_id' => 'ord_1']);
        Log::critical('ORDER_FAILED_AFTER_CHARGE', ['gateway_order_id' => 'ord_1']);

        Mail::assertSentCount(1);
    }

    public function test_twenty_mails_an_hour_the_last_saying_the_rest_are_not_sent(): void
    {
        Mail::fake();
        $this->recipients();

        foreach (range(1, 30) as $id) {
            Log::error('FOODICS_PUSH_FAILED', ['order_id' => $id]);
        }
        Mail::assertSentCount(20);
        $this->assertCount(1, Mail::sent(PaymentAlertMail::class, fn ($mail) => $mail->title === 'More alerts suppressed'));

        // A suppressed one is not remembered as mailed.
        $this->travel(61)->minutes();
        Log::error('FOODICS_PUSH_FAILED', ['order_id' => 30]);
        Mail::assertSentCount(21);
    }

    public function test_a_broken_mailer_does_not_reach_the_caller_and_is_logged_once(): void
    {
        $this->recipients();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('no mail host'));
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message;
        });

        Log::critical('CART_PAYMENT_UNRESOLVED', ['cart_id' => 1]);

        $this->assertEqualsCanonicalizing(['CART_PAYMENT_UNRESOLVED', 'ALERT_MAIL_FAILED'], $logged);
    }

    public function test_a_broken_queue_does_not_reach_the_caller(): void
    {
        $this->recipients();
        config(['queue.default' => 'missing-connection']);

        Log::critical('CART_PAYMENT_UNRESOLVED', ['cart_id' => 1]);

        $this->assertTrue(true);
    }

    public function test_the_alert_is_queued_not_sent_in_the_request(): void
    {
        Mail::fake();
        Queue::fake();
        $this->recipients();

        Log::critical('CART_PAYMENT_UNRESOLVED', ['cart_id' => 1]);

        Queue::assertPushed(SendPaymentAlertMail::class, 1);
        Mail::assertNothingOutgoing();
    }

    public static function transactionEnds(): array
    {
        return ['commit' => [false], 'rollback' => [true]];
    }

    /** A real queue table: a row written inside the transaction would go with it. */
    #[DataProvider('transactionEnds')]
    public function test_a_code_logged_in_a_transaction_is_queued_once_when_it_ends(bool $fails): void
    {
        config(['queue.default' => 'database']);
        $this->recipients();

        try {
            DB::transaction(function () use ($fails) {
                // Committed savepoint inside a transaction that may still fail.
                DB::transaction(fn () => Log::critical('SQUAD_TOTAL_MISMATCH', ['squad_session_id' => 1]));
                $this->assertDatabaseCount('jobs', 0);
                if ($fails) {
                    throw new \RuntimeException('rolled back');
                }
            });
        } catch (\RuntimeException) {
        }

        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_the_claim_says_whether_the_charge_went_through(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message;
        });

        $claim = CartPaymentClaim::take(1);
        $claim->chargeStarted('ord_1');
        $claim->close();

        $claim = CartPaymentClaim::take(2);
        $claim->chargeStarted('ord_2');
        $claim->charged();
        $claim->close();

        $this->assertSame(['CART_PAYMENT_UNRESOLVED', 'ORDER_FAILED_AFTER_CHARGE'], $logged);
    }

    public function test_the_test_command_sends_one_mail(): void
    {
        Mail::fake();
        $this->recipients();

        $this->artisan('alerts:test')->assertSuccessful();

        Mail::assertSentCount(1);
    }

    public function test_recipients_are_not_served_by_the_public_settings_api(): void
    {
        $this->recipients();
        Setting::set('phone', '1', 'string', 'contact');

        foreach (['/api/v1/settings', '/api/v1/settings/list?q=example', '/api/v1/settings/group/contact'] as $url) {
            $this->getJson($url)->assertOk()->assertDontSee('example.com');
        }
        $this->getJson('/api/v1/settings/group/alerts')->assertNotFound();
        $this->getJson('/api/v1/settings/key/alert_emails')->assertNotFound();
        $this->postJson('/api/v1/settings/keys', ['keys' => ['alert_emails']])->assertOk()->assertDontSee('example.com');
    }
}
