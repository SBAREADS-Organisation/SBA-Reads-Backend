<?php

namespace App\Console\Commands;

use App\Models\LedgerEntry;
use App\Models\PayoutRequest;
use App\Models\Transaction;
use App\Services\Creators\CreatorAlerts;
use App\Services\Ledger\Ledger;
use App\Services\Wallet\NairaWallet;
use Illuminate\Console\Command;

/**
 * Shadow ledger: brings ledger_entries up to date with every transaction and dollar request (the first
 * run fills in all past history), and with --check compares each author's ledger balance with today's
 * wallet, alerting the team about any difference. Safe to run any time: it only adds what is missing.
 */
class LedgerSync extends Command
{
    protected $signature = 'ledger:sync {--check : Compare every author\'s ledger balance with today\'s wallet} {--user= : Only this author}';

    protected $description = 'Fill in the shadow money ledger and compare it with the wallets';

    public function handle(): int
    {
        $user = $this->option('user');
        $added = LedgerEntry::count();

        $recorded = LedgerEntry::where('source_type', 'transaction')->when($user, fn ($q) => $q->where('user_id', $user))
            ->distinct()->pluck('source_id')->flip();

        Transaction::query()
            ->select(['id', 'user_id', 'status', 'currency', 'amount', 'direction', 'payment_provider', 'purpose_type', 'meta_data', 'created_at'])
            ->whereNotNull('user_id')
            ->whereRaw("upper(currency) in ('NGN', 'USD')")
            ->when($user, fn ($q) => $q->where('user_id', $user))
            ->lazyById(500, 'id')
            ->each(function (Transaction $t) use ($recorded) {
                if (Ledger::targets($t) || isset($recorded[(string) $t->id])) {
                    Ledger::sync($t);
                }
            });

        PayoutRequest::query()->when($user, fn ($q) => $q->where('user_id', $user))
            ->lazyById(500, 'id')->each(fn (PayoutRequest $r) => Ledger::sync($r));

        $this->cancelDeleted('transaction', new Transaction, $user);
        $this->cancelDeleted('payout_request', new PayoutRequest, $user);

        $this->info('Ledger: ' . (LedgerEntry::count() - $added) . ' row(s) added.');

        return $this->option('check') ? $this->check($user) : self::SUCCESS;
    }

    /** Rows whose transaction or request was deleted (including bulk deletes that skip model events) are cancelled out. */
    private function cancelDeleted(string $type, \Illuminate\Database\Eloquent\Model $model, ?string $user): void
    {
        LedgerEntry::where('source_type', $type)->when($user, fn ($q) => $q->where('user_id', $user))
            ->select('source_id', 'user_id')->distinct()->get()
            ->chunk(500)->each(function ($chunk) use ($model) {
                $existing = $model->newQueryWithoutScopes()->whereIn($model->getKeyName(), $chunk->pluck('source_id'))
                    ->pluck($model->getKeyName())->map(fn ($id) => (string) $id)->flip();
                foreach ($chunk as $row) {
                    if (! isset($existing[$row->source_id])) {
                        $gone = $model->newInstance();
                        $gone->forceFill([$model->getKeyName() => $row->source_id, 'user_id' => $row->user_id]);
                        Ledger::sync($gone);
                    }
                }
            });
    }

    private function check(?string $user): int
    {
        $authors = LedgerEntry::query()->when($user, fn ($q) => $q->where('user_id', $user))->distinct()->pluck('user_id');
        $mismatches = [];

        foreach ($authors as $id) {
            $wallet = NairaWallet::for((int) $id);
            $ledger = Ledger::balance((int) $id, Ledger::NGN);
            foreach (['earned', 'pending', 'paid_out', 'available'] as $field) {
                if (Ledger::minor($wallet[$field]) !== $ledger[$field]) {
                    $mismatches[] = "author $id naira $field: wallet ₦" . number_format($wallet[$field], 2)
                        . ', ledger ₦' . number_format($ledger[$field] / 100, 2);
                }
            }

            $usdWallet = $this->dollarsToAskFor((int) $id);
            $usdLedger = Ledger::balance((int) $id, Ledger::USD)['available'];
            if (Ledger::minor($usdWallet) !== $usdLedger) {
                $mismatches[] = "author $id dollars available: wallet \$" . number_format($usdWallet, 2)
                    . ', ledger $' . number_format($usdLedger / 100, 2);
            }
        }

        if ($mismatches) {
            foreach (array_slice($mismatches, 0, 50) as $line) {
                $this->warn($line);
            }
            CreatorAlerts::send('The money ledger does not match the wallets', [
                'differences' => count($mismatches),
                'first' => array_slice($mismatches, 0, 10),
                'what_to_do' => 'Nothing is paid from the ledger yet, so authors are not affected. Ask the developer to look into it.',
            ]);
            $this->warn('Ledger check: ' . count($mismatches) . ' difference(s) across ' . $authors->count() . ' author(s).');
        } else {
            $this->info('Ledger check: all ' . $authors->count() . ' author(s) match to the kobo.');
        }

        return self::SUCCESS;
    }

    /** Dollar earnings an author can still ask for, worked out exactly as the wallet does today. */
    private function dollarsToAskFor(int $userId): float
    {
        $lifetime = (float) Transaction::where('user_id', $userId)
            ->where('direction', 'credit')->where('status', 'succeeded')
            ->whereIn('currency', ['USD', 'usd'])
            ->whereNotIn('payment_provider', ['apple', 'google_play'])
            ->sum('amount');
        $handled = (float) PayoutRequest::where('user_id', $userId)
            ->whereIn('status', ['pending', 'processing', 'completed'])
            ->sum('amount');

        return round(max(0.0, $lifetime - $handled), 2);
    }
}
