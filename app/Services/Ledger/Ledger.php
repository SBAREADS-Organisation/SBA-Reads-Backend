<?php

namespace App\Services\Ledger;

use App\Models\LedgerEntry;
use App\Models\PayoutRequest;
use App\Models\Transaction;
use App\Services\Wallet\NairaWallet;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The authors' money ledger, in SHADOW MODE: it follows the transactions and dollar requests the
 * existing code writes, adding a row for every change, and nothing reads it to pay anyone yet.
 * ledger:check compares it with today's wallet every night; once they have matched for long enough,
 * balances can be switched over to it.
 *
 * The rules below are the same ones NairaWallet and the dollar-request balance use today, so the
 * two can be compared to the kobo. Each row is never edited: when a transaction changes (a refund,
 * a failed withdrawal), the difference is added as a new row.
 *
 * Wallets: ngn (the naira wallet) and usd (dollar earnings an author asks to be paid).
 * Categories: earning (adds to the balance) and payout (takes away). A row that undoes part of
 * one is earning_reversal or payout_reversal.
 */
class Ledger
{
    public const NGN = 'ngn';
    public const USD = 'usd';

    public static function enabled(): bool
    {
        return (bool) config('ledger.shadow', true);
    }

    /**
     * What one transaction or dollar request should add to the ledger right now.
     *
     * @return array<int, array{wallet: string, category: string, minor: int, occurred_at: Carbon}>
     */
    public static function targets(Model $source, mixed $createdAt = null): array
    {
        // Always UTC: the database can hand dates back in Lagos time, and the same moment must compare equal.
        $at = Carbon::parse($createdAt ?? $source->created_at ?? now())->utc();
        $minor = self::minor($source->amount);

        if ($source instanceof PayoutRequest) {
            // Dollar earnings already asked for (waiting, being sent or sent) come off the dollar balance.
            return in_array($source->status, ['pending', 'processing', 'completed'], true)
                ? [['wallet' => self::USD, 'category' => 'payout', 'minor' => -$minor, 'occurred_at' => $at]]
                : [];
        }

        if (! $source instanceof Transaction) {
            return [];
        }

        $out = [];
        $provider = $source->payment_provider;

        if (strtoupper((string) $source->currency) === 'NGN') {
            if (self::isNairaEarning($source)) {
                $out[] = ['wallet' => self::NGN, 'category' => 'earning', 'minor' => $minor, 'occurred_at' => $at];
            } elseif (self::isNairaPayout($source)) {
                $out[] = ['wallet' => self::NGN, 'category' => 'payout', 'minor' => -$minor, 'occurred_at' => $at];
            }
        }

        // Dollar earnings that can be asked for: card sales in dollars (in-app purchases are paid separately).
        if (in_array($source->currency, ['USD', 'usd'], true) && $source->direction === 'credit' && $source->status === 'succeeded'
            && $provider !== null && ! in_array($provider, ['apple', 'google_play'], true)) {
            $out[] = ['wallet' => self::USD, 'category' => 'earning', 'minor' => $minor, 'occurred_at' => $at];
        }

        return $out;
    }

    /** Brings the ledger in line with one transaction or dollar request, adding rows only for what changed. */
    public static function sync(Model $source): void
    {
        $type = $source instanceof PayoutRequest ? 'payout_request' : 'transaction';
        $id = (string) $source->getKey();
        if ($id === '' || ! $source->user_id) {
            return;
        }

        DB::transaction(function () use ($source, $type, $id) {
            if (DB::getDriverName() === 'pgsql') {
                // One change at a time per source, so two updates can't both add the same difference.
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ["ledger:$type:$id"]);
            }

            $key = fn (string $wallet, string $category, Carbon $at) => $wallet . '|' . $category . '|' . $at->getTimestamp();

            // The date as the database keeps it, so a change recorded straight away and one filled in later
            // by ledger:sync always agree, whatever time zone the database session uses.
            // A source that no longer exists (deleted) should add nothing, so its rows are cancelled out.
            $createdAt = $source->newQueryWithoutScopes()->whereKey($id)->value('created_at');

            $want = [];
            foreach ($createdAt === null ? [] : self::targets($source, $createdAt) as $t) {
                $k = $key($t['wallet'], $t['category'], $t['occurred_at']);
                $want[$k] = ['minor' => ($want[$k]['minor'] ?? 0) + $t['minor']] + $t;
            }

            $have = [];
            $seq = [];
            foreach (LedgerEntry::where('source_type', $type)->where('source_id', $id)->get() as $e) {
                $category = str_replace('_reversal', '', $e->kind);
                $at = $e->occurred_at->utc();
                $k = $key($e->wallet, $category, $at);
                $have[$k] = ['minor' => ($have[$k]['minor'] ?? 0) + $e->amount_minor, 'wallet' => $e->wallet, 'category' => $category, 'occurred_at' => $at];
                $seq[$e->wallet] = max($seq[$e->wallet] ?? 0, $e->seq);
            }

            foreach (array_unique(array_merge(array_keys($want), array_keys($have))) as $k) {
                $row = $want[$k] ?? $have[$k];
                $diff = ($want[$k]['minor'] ?? 0) - ($have[$k]['minor'] ?? 0);
                if ($diff === 0) {
                    continue;
                }
                $natural = $row['category'] === 'earning' ? $diff > 0 : $diff < 0;
                $seq[$row['wallet']] = ($seq[$row['wallet']] ?? 0) + 1;

                LedgerEntry::create([
                    'user_id' => $source->user_id,
                    'wallet' => $row['wallet'],
                    'amount_minor' => $diff,
                    'kind' => $natural ? $row['category'] : $row['category'] . '_reversal',
                    'source_type' => $type,
                    'source_id' => $id,
                    'seq' => $seq[$row['wallet']],
                    'occurred_at' => $row['occurred_at'],
                    'note' => $createdAt === null ? 'deleted' : ($source->status ? 'status: ' . $source->status : null),
                ]);
            }
        });
    }

    /**
     * An author's balances from the ledger, in kobo/cents, worked out the same way as today's wallet.
     *
     * @return array{earned: int, pending: int, paid_out: int, available: int}
     */
    public static function balance(int $userId, string $wallet = self::NGN): array
    {
        $rows = LedgerEntry::where('user_id', $userId)->where('wallet', $wallet);
        $earned = (int) (clone $rows)->whereIn('kind', ['earning', 'earning_reversal'])->sum('amount_minor');
        $paidOut = -(int) (clone $rows)->whereIn('kind', ['payout', 'payout_reversal'])->sum('amount_minor');

        // Naira earnings wait the hold period before they can be withdrawn; dollar earnings don't.
        $cleared = $wallet === self::NGN
            ? (int) (clone $rows)->whereIn('kind', ['earning', 'earning_reversal'])
                ->where('occurred_at', '<=', now()->subDays((int) config('payments.wallet_hold_days', 7)))->sum('amount_minor')
            : $earned;

        return [
            'earned' => $earned,
            'pending' => max(0, $earned - $cleared),
            'paid_out' => $paidOut,
            'available' => max(0, $cleared - $paidOut),
        ];
    }

    public static function minor(mixed $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private static function isNairaEarning(Transaction $t): bool
    {
        return $t->direction === 'credit' && $t->status === 'succeeded'
            && in_array($t->purpose_type, NairaWallet::EARNING_PURPOSES, true)
            && ! in_array($t->payment_provider, ['paystack', 'stripe'], true);
    }

    /** Naira already sent to the author's bank (same rule as NairaWallet::paidOut). */
    private static function isNairaPayout(Transaction $t): bool
    {
        if (! in_array($t->status, ['succeeded', 'pending'], true)) {
            return false;
        }
        $meta = (array) ($t->meta_data ?? []);
        $withdrawal = $t->direction === 'debit' && $t->purpose_type === 'paystack_payout'
            && (string) ($meta['usd_request_id'] ?? '') === '';
        $automatic = $t->direction === 'credit' && in_array($t->payment_provider, ['paystack', 'stripe'], true)
            && in_array($t->purpose_type, ['order', 'digital_book_purchase'], true);

        return $withdrawal || $automatic;
    }
}
