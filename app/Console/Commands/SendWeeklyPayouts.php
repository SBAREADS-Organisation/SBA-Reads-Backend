<?php

namespace App\Console\Commands;

use App\Mail\Generic\GenericAppNotification;
use App\Models\StripePayout;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Payouts\NairaPayouts;
use App\Services\Stripe\PlatformStripe;
use App\Services\Wallet\NairaWallet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Every Monday: pays each author's available balance to their bank automatically, the way Selar does,
 * unless they switched weekly payouts off. Authors can still withdraw by hand at any time in between.
 *
 * Naira goes through the same path as a withdrawal (NairaPayouts), so a short Paystack balance makes it
 * wait and go out once topped up. Dollars already sit in the author's own Stripe account and are paid
 * out from there to their bank.
 */
class SendWeeklyPayouts extends Command
{
    protected $signature = 'payouts:weekly';

    protected $description = 'Pay every author\'s available balance to their bank (weekly automatic payout).';

    public function handle(NairaPayouts $naira, PlatformStripe $stripe): int
    {
        if (! config('payments.weekly_payout.enabled')) {
            $this->info('Weekly payouts are switched off.');

            return self::SUCCESS;
        }

        $nairaCount = 0;
        $nairaTotal = 0.0;
        User::where('weekly_payout', true)->whereNotNull('paystack_recipient_code')->where('paystack_recipient_code', '<>', '')
            ->orderBy('id')->chunkById(100, function ($authors) use ($naira, &$nairaCount, &$nairaTotal) {
                foreach ($authors as $author) {
                    try {
                        $amount = $this->payNaira($naira, $author);
                    } catch (\Throwable $e) {
                        Log::error("Weekly payout failed for author {$author->id}: " . $e->getMessage());
                        $amount = 0;
                    }
                    if ($amount > 0) {
                        $nairaCount++;
                        $nairaTotal += $amount;
                    }
                }
            });

        $dollarCount = 0;
        $dollarTotal = 0.0;
        User::where('weekly_payout', true)->whereNotNull('kyc_account_id')->where('kyc_account_id', '<>', '')
            ->orderBy('id')->chunkById(100, function ($authors) use ($stripe, &$dollarCount, &$dollarTotal) {
                foreach ($authors as $author) {
                    $amount = $this->payDollars($stripe, $author);
                    if ($amount > 0) {
                        $dollarCount++;
                        $dollarTotal += $amount;
                    }
                }
            });

        $this->info("Weekly payouts: {$nairaCount} naira (₦" . number_format($nairaTotal, 2) . "), {$dollarCount} dollar ($" . number_format($dollarTotal, 2) . ').');

        return self::SUCCESS;
    }

    /** Returns the amount paid (or queued), or 0 if nothing was due. */
    private function payNaira(NairaPayouts $naira, User $author): float
    {
        [$payout, $recipient] = DB::transaction(function () use ($author) {
            $author = User::lockForUpdate()->find($author->id);
            $hold = $author->payout_hold_until ? \Illuminate\Support\Carbon::parse($author->payout_hold_until) : null;
            if ($hold?->isFuture()) {
                return [null, null]; // bank account just changed: wait until next week
            }
            // One in flight at a time: a withdrawal still on its way or waiting for funds goes first.
            if (Transaction::where('user_id', $author->id)->where('purpose_type', 'paystack_payout')->where('status', 'pending')->exists()) {
                return [null, null];
            }
            $available = floor(NairaWallet::for($author->id)['available'] * 100) / 100;
            if ($available < (float) config('payments.weekly_payout.min_ngn')) {
                return [null, null];
            }

            return [NairaPayouts::record($author, $available, 'Weekly payout to ' . ($author->bank_name ?: 'your bank account'), ['weekly' => true]), $author->paystack_recipient_code];
        });
        if (! $payout) {
            return 0;
        }

        $outcome = $naira->send($payout, $recipient);
        if ($outcome === NairaPayouts::SENT) {
            $this->email($author, 'Your weekly SBA Reads payout is on its way', 'We\'ve sent your weekly payout of ₦' . number_format((float) $payout->amount, 2)
                . ' to ' . ($author->bank_name ?: 'your bank account') . '. It usually arrives within minutes, and at most 1–3 business days.');
        }

        return $outcome === NairaPayouts::FAILED ? 0 : (float) $payout->amount;
    }

    private function payDollars(PlatformStripe $stripe, User $author): float
    {
        try {
            if (! $stripe->canReceivePayouts($author->kyc_account_id)) {
                return 0;
            }
            $cents = $stripe->accountAvailableUsdCents($author->kyc_account_id);
            if ($cents < (int) round(config('payments.weekly_payout.min_usd') * 100)) {
                return 0;
            }
            // One payout per author per week, even if this runs twice.
            $payout = $stripe->payoutToBank($author->kyc_account_id, $cents, 'weekly_payout_' . $author->kyc_account_id . '_' . now()->format('o-W'));
        } catch (\Throwable $e) {
            // For example, an account Stripe already pays out automatically: nothing to do.
            Log::warning("Weekly dollar payout skipped for author {$author->id}: " . $e->getMessage());

            return 0;
        }

        try {
            if (! StripePayout::where('stripe_payout_id', $payout['id'])->exists()) {
                StripePayout::createFromStripeObject($author->id, $payout);
            }
        } catch (\Throwable $e) {
            Log::warning('Could not record the weekly Stripe payout: ' . $e->getMessage());
        }

        $amount = $cents / 100;
        $this->email($author, 'Your weekly SBA Reads payout is on its way', 'We\'ve sent your weekly payout of $' . number_format($amount, 2)
            . ' from your Stripe account to your bank. Stripe usually pays it within 2–7 business days.');

        return $amount;
    }

    private function email(User $author, string $title, string $line): void
    {
        if (! $author->email) {
            return;
        }
        try {
            Mail::to($author->email)->queue(new GenericAppNotification($title, 'Hi ' . ($author->first_name ?? $author->name ?? 'there')
                . ",\n\n{$line}\n\nYou can switch weekly payouts off, or withdraw at any time, in Wallet.\n\n— The SBA Reads Team"));
        } catch (\Throwable $e) {
            Log::warning('Could not email the author about their weekly payout: ' . $e->getMessage());
        }
    }
}
