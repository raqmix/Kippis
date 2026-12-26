<?php

namespace App\Console\Commands;

use App\Mail\PaymentAlertMail;
use App\Services\Alerts\PaymentAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class SendTestAlert extends Command
{
    protected $signature = 'alerts:test';

    protected $description = 'Send one test alert mail to the recipients set in the admin settings';

    public function handle(): int
    {
        $recipients = PaymentAlerts::recipients();
        if ($recipients === []) {
            $this->error('No alert recipients. Add them in the admin panel under Settings.');

            return self::FAILURE;
        }

        // Sent now, not queued, so a broken mail setup shows here.
        try {
            Mail::to($recipients)->send(new PaymentAlertMail(
                'Test alert',
                'Nothing. This only checks that alert emails arrive.',
                now(config('core.business_timezone', 'Africa/Cairo'))->format('Y-m-d H:i'),
            ));
        } catch (\Throwable $e) {
            $this->error('Sending failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info('Test alert handed to the mailer for ' . count($recipients) . ' recipient(s). Check the inbox.');

        return self::SUCCESS;
    }
}
