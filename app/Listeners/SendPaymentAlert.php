<?php

namespace App\Listeners;

use App\Jobs\SendPaymentAlertMail;
use App\Services\Alerts\PaymentAlerts;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;

/**
 * Turns the log lines listed in PaymentAlerts into a queued mail, so the
 * payment code only has to log. It must never break the caller.
 *
 * A line logged inside a transaction is held until the transaction ends,
 * commit or rollback: a queue row written inside it would be rolled back too.
 * A singleton, so the held alerts survive between events.
 */
class SendPaymentAlert
{
    /** @var list<array{string, array<string, string>, string, string}> */
    private array $held = [];

    public function handle(MessageLogged $event): void
    {
        $code = $event->message;
        if (! isset(PaymentAlerts::CODES[$code])) {
            return;
        }

        $this->safely($code, function () use ($code, $event) {
            if (PaymentAlerts::recipients() === []) {
                return;
            }

            $this->held[] = [
                $code,
                PaymentAlerts::details($event->context),
                PaymentAlerts::repeatKey($code, $event->context),
                now(config('core.business_timezone', 'Africa/Cairo'))->format('Y-m-d H:i'),
            ];
            $this->release();
        });
    }

    /** Also runs on every commit and rollback (see AppServiceProvider). */
    public function release(): void
    {
        // The manager, not DB::transactionLevel(): it ignores the
        // transaction that wraps each test.
        if ($this->held === [] || app('db.transactions')->callbackApplicableTransactions()->isNotEmpty()) {
            return;
        }

        [$jobs, $this->held] = [$this->held, []];
        foreach ($jobs as $job) {
            $this->safely($job[0], function () use ($job) {
                SendPaymentAlertMail::dispatch(...$job);
            });
        }
    }

    private function safely(string $code, \Closure $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            // Not an alert code, so this cannot loop.
            Log::warning('ALERT_MAIL_FAILED', ['alert' => $code, 'error' => $e->getMessage()]);
        }
    }
}
