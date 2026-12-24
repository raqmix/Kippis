<?php

namespace App\Jobs;

use App\Core\Models\SquadSession;
use App\Services\Squad\SquadPaymentRefunder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Sends every member's share back after a squad order was cancelled. The
 * shares are already marked as due, so if this job is lost the
 * squad:settle-payments sweep does the same work.
 */
class RefundCancelledSquadOrder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $squadSessionId) {}

    public function handle(SquadPaymentRefunder $refunder): void
    {
        if ($session = SquadSession::find($this->squadSessionId)) {
            $refunder->refundDue($session);
        }
    }
}
