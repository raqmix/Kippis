<?php

namespace App\Console\Commands;

use App\Services\SquadOrderService;
use Illuminate\Console\Command;

class SettleSquadPaymentsCommand extends Command
{
    protected $signature = 'squad:settle-payments';

    protected $description = 'Check unclear squad payments at the gateway, retry squad refunds and close squads past their payment deadline';

    public function handle(SquadOrderService $service): int
    {
        $service->settleOpenPayments();

        return self::SUCCESS;
    }
}
