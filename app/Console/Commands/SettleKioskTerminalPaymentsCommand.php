<?php

namespace App\Console\Commands;

use App\Services\Kiosk\TerminalPaymentService;
use Illuminate\Console\Command;

class SettleKioskTerminalPaymentsCommand extends Command
{
    protected $signature = 'kiosk:settle-terminal-payments';

    protected $description = 'Push paid kiosk terminal orders that never reached Foodics, cancel unpaid ones and report payments without a clear answer';

    public function handle(TerminalPaymentService $payments): int
    {
        $payments->settle();

        return self::SUCCESS;
    }
}
