<?php

namespace App\Console\Commands;

use App\Models\PayoutRequest;
use App\Models\Transaction;
use App\Services\Payouts\DollarPayouts;
use App\Services\Payouts\NairaPayouts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sends author withdrawals that were waiting for SBA Reads' Paystack or Stripe balance, oldest first,
 * as soon as the balance can pay them. Stops at the first one that still can't be paid, so the
 * queue stays in order and Paystack/Stripe aren't asked over and over.
 */
class SendWaitingPayouts extends Command
{
    protected $signature = 'payouts:send-waiting {--include-review : Also retry dollar requests waiting for the team}';

    protected $description = 'Send author withdrawals that were waiting for the Paystack or Stripe balance.';

    public function handle(NairaPayouts $naira, DollarPayouts $dollars): int
    {
        $sentNaira = 0;
        $waiting = Transaction::where('purpose_type', 'paystack_payout')->where('status', 'pending')
            ->whereRaw("meta_data->>'held' = 'awaiting_funds'")->orderBy('created_at')->pluck('id');

        foreach ($waiting as $id) {
            $outcome = DB::transaction(function () use ($id, $naira) {
                $payout = Transaction::lockForUpdate()->find($id);
                if (! $payout || $payout->status !== 'pending' || ($payout->meta_data['held'] ?? null) !== 'awaiting_funds') {
                    return 'skip';
                }

                return $naira->retry($payout);
            });
            if ($outcome === NairaPayouts::HELD) {
                break;
            }
            if ($outcome === NairaPayouts::SENT) {
                $sentNaira++;
            }
        }

        $sentDollars = 0;
        foreach (PayoutRequest::where('status', 'pending')->where('hold_reason', 'awaiting_funds')->orderBy('created_at')->pluck('id') as $id) {
            $outcome = DB::transaction(function () use ($id, $dollars) {
                $request = PayoutRequest::lockForUpdate()->find($id);
                if (! $request || $request->status !== 'pending' || $request->hold_reason !== 'awaiting_funds') {
                    return 'skip';
                }

                return $dollars->send($request);
            });
            if ($outcome === DollarPayouts::HELD) {
                break;
            }
            if ($outcome === DollarPayouts::SENT) {
                $sentDollars++;
            }
        }

        // Dollar requests that waited out the pause after a bank account change.
        foreach (PayoutRequest::where('status', 'pending')->where('hold_reason', DollarPayouts::BANK_CHANGE)->orderBy('created_at')->pluck('id') as $id) {
            $outcome = DB::transaction(function () use ($id, $dollars) {
                $request = PayoutRequest::lockForUpdate()->find($id);

                return $request && $request->status === 'pending' && $request->hold_reason === DollarPayouts::BANK_CHANGE
                    ? $dollars->send($request) : 'skip';
            });
            if (in_array($outcome, [DollarPayouts::SENT, DollarPayouts::NAIRA], true)) {
                $sentDollars++;
            }
        }

        // Run once by hand after an upgrade: dollar requests waiting for the team are tried again, so those
        // that can now be paid automatically (for example in naira) are; the rest stay with the team.
        $reviewed = 0;
        if ($this->option('include-review')) {
            $open = PayoutRequest::where('status', 'pending')->where(fn ($q) => $q->whereNull('hold_reason')->orWhere('hold_reason', 'review'))
                ->orderBy('created_at')->pluck('id');
            foreach ($open as $id) {
                $outcome = DB::transaction(function () use ($id, $dollars) {
                    $request = PayoutRequest::lockForUpdate()->find($id);

                    return $request && $request->status === 'pending' && in_array($request->hold_reason, [null, 'review'], true)
                        ? $dollars->send($request, alertTeam: false) : 'skip';
                });
                if (in_array($outcome, [DollarPayouts::SENT, DollarPayouts::NAIRA], true)) {
                    $reviewed++;
                }
            }
        }

        $this->info("Sent {$sentNaira} naira and {$sentDollars} dollar withdrawal(s) that were waiting."
            . ($this->option('include-review') ? " Paid {$reviewed} dollar request(s) that were waiting for the team." : ''));

        return self::SUCCESS;
    }
}
