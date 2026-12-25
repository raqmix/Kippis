<?php

namespace App\Console\Commands;

use App\Core\Models\Admin;
use App\Core\Models\Order;
use App\Core\Models\Setting;
use App\Services\RefundService;
use App\Support\Money;
use Illuminate\Console\Command;

/**
 * ONE-TIME manual refund from the terminal. After one successful real run
 * it locks itself (a Setting flag) and refuses to run again — a dry run
 * does not consume the single use. Sends the money to the same card
 * through the gateway (MPGS), so an Apple Pay / card charge goes back
 * where it came from. Written for the one case where a branch rejected a
 * paid order (status `cancelled`) and nothing refunded it automatically.
 *
 *   php artisan order:refund 1234 --dry-run                        # show what would happen
 *   php artisan order:refund 1234 --reason="Branch rejected, charged via Apple Pay"
 */
class RefundOrderCommand extends Command
{
    private const USED_FLAG = 'ops.one_time_refund_used';

    protected $signature = 'order:refund
        {order : The order id to refund}
        {--amount= : Partial amount in EGP (e.g. 581.00); omit for a full refund}
        {--reason= : Reason stored on the refund record (required for a real run)}
        {--dry-run : Print the order and what would be refunded, change nothing}';

    protected $description = 'ONE-TIME refund of an order back to the original payment card via the gateway. Locks itself after the first successful run.';

    public function handle(RefundService $refunds): int
    {
        if ($used = Setting::get(self::USED_FLAG)) {
            $this->error("This one-time command was already used ({$used}) and is locked. Refunds go through the admin panel.");

            return self::FAILURE;
        }

        $order = Order::with('customer:id,name')->find($this->argument('order'));
        if (! $order) {
            $this->error('Order not found.');

            return self::FAILURE;
        }

        $this->table(['field', 'value'], [
            ['order id', $order->id],
            ['status', $order->status],
            ['customer', $order->customer?->name ?? '-'],
            ['total (EGP)', $order->total],
            ['payment method', $order->payment_method],
            ['gateway order id', $order->gateway_order_id ?: '- (no captured card payment)'],
            ['refund status', $order->refund_status],
            ['already refunded (piasters)', $order->refunded_amount],
        ]);

        $amountOpt = $this->option('amount');
        $partial = $amountOpt !== null && $amountOpt !== '';
        $amountPiasters = $partial
            ? Money::toPiasters((float) $amountOpt)
            : Money::toPiasters((float) $order->total);

        if ($this->option('dry-run')) {
            $this->info(sprintf(
                'DRY RUN: would issue a %s refund of %s EGP via %s. Nothing was sent.',
                $partial ? 'partial' : 'full',
                Money::piastersToDecimalString($amountPiasters),
                $order->gateway_order_id && $order->payment_method !== 'cash' ? 'the gateway (same card)' : 'record only (cash/no gateway payment)',
            ));

            return self::SUCCESS;
        }

        $reason = (string) $this->option('reason');
        if ($reason === '') {
            $this->error('--reason is required for a real run.');

            return self::FAILURE;
        }

        // Recorded under the first active admin — no email needed for a
        // one-off run; the reason string says who/why.
        $admin = Admin::where('is_active', true)->orderBy('id')->first();
        if (! $admin) {
            $this->error('No active admin found to record the refund under.');

            return self::FAILURE;
        }

        if (! $this->confirm(sprintf(
            'Send a %s refund of %s EGP for order #%d back to the original payment?',
            $partial ? 'PARTIAL' : 'FULL',
            Money::piastersToDecimalString($amountPiasters),
            $order->id,
        ))) {
            $this->warn('Aborted. Nothing was sent.');

            return self::FAILURE;
        }

        try {
            $refund = $partial
                ? $refunds->refundPartial($order, $admin, $amountPiasters, $reason)
                : $refunds->refundFull($order, $admin, $reason);
        } catch (\DomainException $e) {
            $this->error('Refund refused: ' . $e->getMessage());

            return self::FAILURE;
        }

        // Lock the command the moment a real refund went through, even a
        // failed-at-gateway one left a record; only a clean gateway refusal
        // below leaves it usable for the retry.
        if ($refund->status === 'completed') {
            Setting::set(self::USED_FLAG, now()->toDateTimeString() . " order#{$order->id} refund#{$refund->id}", 'string', 'ops');
        }

        if ($refund->status !== 'completed') {
            $this->error("Refund record #{$refund->id} created but the GATEWAY REFUSED the refund (status: {$refund->status}). No money moved — check the gateway response on the refund record and retry.");

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Refund #%d completed: %s EGP sent back (gateway ref: %s). The card is credited within the bank\'s usual 3-7 business days.',
            $refund->id,
            Money::piastersToDecimalString($refund->amount),
            $refund->gateway_reference ?? '-',
        ));

        return self::SUCCESS;
    }
}
