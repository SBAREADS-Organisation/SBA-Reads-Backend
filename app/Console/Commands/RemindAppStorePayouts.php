<?php

namespace App\Console\Commands;

use App\Models\Transaction;
use App\Services\Creators\CreatorAlerts;
use Illuminate\Console\Command;

/**
 * Apple and Google pay SBA Reads for in-app sales about a month after each of their fiscal months ends
 * (Apple: within 45 days of the end of its fiscal month, in practice about 33). Authors' share of those
 * sales waits until then. Each month, remind the team to check the payment arrived and pay authors.
 */
class RemindAppStorePayouts extends Command
{
    protected $signature = 'payouts:app-store-reminder';

    protected $description = 'Remind the team to pay authors their App Store and Google Play earnings once Apple and Google have paid.';

    public function handle(): int
    {
        $pending = Transaction::where('status', 'iap_pending')->where('direction', 'credit')
            ->whereIn('payment_provider', ['apple', 'google_play']);

        $count = (clone $pending)->count();
        if ($count === 0) {
            $this->info('No App Store or Google Play earnings are waiting.');

            return self::SUCCESS;
        }

        $total = (float) (clone $pending)->sum('amount');
        $authors = (clone $pending)->distinct('user_id')->count('user_id');
        $oldest = (clone $pending)->min('created_at');

        CreatorAlerts::send('App Store and Google Play earnings are waiting to be paid to authors', [
            'authors' => $authors,
            'sales' => $count,
            'total' => '$' . number_format($total, 2),
            'oldest_sale' => (string) $oldest,
            'what_to_do' => '1) In App Store Connect → Payments and Financial Reports (and Google Play Console → Payments), '
                . 'check this month\'s payment has reached the SBA Reads bank. 2) Make sure the Paystack and Stripe balances '
                . 'can cover the total. 3) In the admin panel, open App Store payouts and press Process.',
        ]);
        $this->info("Reminded the team: {$count} sales for {$authors} author(s), \${$total}.");

        return self::SUCCESS;
    }
}
