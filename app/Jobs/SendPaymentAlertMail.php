<?php

namespace App\Jobs;

use App\Mail\PaymentAlertMail;
use App\Services\Alerts\PaymentAlerts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

class SendPaymentAlertMail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const REPEAT_HOURS = 6;

    /** Mails per hour; the last one only says the rest are not sent. */
    private const PER_HOUR = 20;

    public int $tries = 1;

    public int $timeout = 30;

    /** @param array<string, string> $details */
    public function __construct(
        public string $code,
        public array $details,
        public string $repeatKey,
        public string $happenedAt,
    ) {
    }

    public function handle(): void
    {
        try {
            $recipients = PaymentAlerts::recipients();
            $key = 'payment_alert:' . $this->repeatKey;
            if ($recipients === [] || ! Cache::add($key, true, now()->addHours(self::REPEAT_HOURS))) {
                return;
            }

            $count = RateLimiter::hit('payment_alerts_per_hour', 3600);
            if ($count >= self::PER_HOUR) {
                // Not mailed, so a repeat next hour may still be.
                Cache::forget($key);
                if ($count === self::PER_HOUR) {
                    Mail::to($recipients)->send(new PaymentAlertMail(
                        'More alerts suppressed',
                        'Too many alerts this hour. No more are emailed for now: check the server log (laravel.log).',
                        $this->happenedAt,
                    ));
                }

                return;
            }

            [$title, $action] = PaymentAlerts::CODES[$this->code];

            Mail::to($recipients)->send(new PaymentAlertMail($title, $action, $this->happenedAt, $this->details, $this->code));
        } catch (\Throwable $e) {
            // Not an alert code, so this cannot loop.
            Log::warning('ALERT_MAIL_FAILED', ['alert' => $this->code, 'error' => $e->getMessage()]);
        }
    }
}
