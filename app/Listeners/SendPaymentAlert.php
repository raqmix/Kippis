<?php

namespace App\Listeners;

use App\Jobs\SendPaymentAlertMail;
use App\Services\Alerts\PaymentAlerts;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns the log lines listed in PaymentAlerts into a queued mail, so the
 * payment code only has to log. It must never break the caller.
 */
class SendPaymentAlert
{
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

            $job = [
                $code,
                PaymentAlerts::details($event->context),
                PaymentAlerts::repeatKey($code, $event->context),
                now(config('core.business_timezone', 'Africa/Cairo'))->format('Y-m-d H:i'),
            ];

            // Not ->afterCommit(): a queue error would then surface at the
            // caller's commit, outside any catch.
            DB::afterCommit(fn () => $this->safely($code, fn () => SendPaymentAlertMail::dispatch(...$job)));
        });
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
