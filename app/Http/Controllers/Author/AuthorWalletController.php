<?php

namespace App\Http\Controllers\Author;

use App\Http\Controllers\Controller;
use App\Models\PayoutRequest;
use App\Models\StripePayout;
use App\Models\Transaction;
use App\Services\Paystack\CurrencyConversionService;
use App\Services\Paystack\PaystackTransferService;
use App\Services\Payouts\NairaPayouts;
use App\Services\Stripe\StripeConnectService;
use App\Services\Wallet\NairaWallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AuthorWalletController extends Controller
{
    public function __construct(
        protected StripeConnectService      $stripe,
        protected CurrencyConversionService $fx,
        protected PaystackTransferService   $paystack,
    ) {}

    /**
     * Unified wallet balance endpoint.
     *
     * Returns a consistent shape regardless of payout method so the mobile
     * wallet screen never needs to call different endpoints per author type.
     *
     * Shape:
     * {
     *   payout_method: "stripe"|"paystack"|null,
     *   available: { amount, currency },   // spendable / already-in-bank
     *   pending_iap: { amount, currency }, // Apple IAP earnings awaiting Apple remittance
     *   lifetime_earned: { amount, currency },
     *   stripe_account_id: string|null,
     *   can_withdraw: bool,
     *   withdraw_note: string|null,
     * }
     */
    public function balance(Request $request): JsonResponse
    {
        $author       = $request->user();
        $payoutMethod = $author->payout_method
            ?? ($author->paystack_recipient_code ? 'paystack' : ($author->kyc_account_id ? 'stripe' : null));

        // ── IAP pending — both App Store and Google Play ────────────────────
        $iapPending = (float) Transaction::where('user_id', $author->id)
            ->where('direction', 'credit')
            ->where('status', 'iap_pending')
            ->whereIn('payment_provider', ['apple', 'google_play'])
            ->sum('amount');

        $iapCurrency = 'USD'; // Apple always remits in USD

        // ── Stripe authors: ask Stripe for the live connected-account balance ─
        if ($payoutMethod === 'stripe' && $author->kyc_account_id) {
            $balanceCurrency = 'USD'; // default if Stripe API is unreachable
            try {
                $stripeResp = $this->stripe->retrieveAccountBalance($author->kyc_account_id);
                $body       = json_decode($stripeResp->getContent(), true);

                // retrieveAccountBalance returns { data: { available: [{currency,amount},...], pending: [...] } }
                // Prefer USD; fall back to the first non-zero entry for non-USD accounts (GB, AU, EU, etc.)
                $pickBalance = function (array $list): array {
                    $col = collect($list);
                    $usd = $col->firstWhere('currency', 'usd');
                    if ($usd) return ['amount' => (float) $usd['amount'], 'currency' => 'USD'];
                    $first = $col->first();
                    return $first
                        ? ['amount' => (float) $first['amount'], 'currency' => strtoupper($first['currency'])]
                        : ['amount' => 0.0, 'currency' => 'USD'];
                };

                $availableMap = $body['data']['available'] ?? [];
                $pendingMap   = $body['data']['pending']   ?? [];

                $availableBalance = $pickBalance($availableMap);
                $pendingBalance   = $pickBalance($pendingMap);
                $availableAmount  = $availableBalance['amount'];
                $balanceCurrency  = $availableBalance['currency'];
                $pendingAmount    = $pendingBalance['amount'];
            } catch (\Throwable $e) {
                Log::warning('Wallet: Stripe balance fetch failed for ' . $author->id . ': ' . $e->getMessage());
                $availableAmount = 0.0;
                $pendingAmount   = 0.0;
            }

            $symbol = $balanceCurrency === 'USD' ? '$' : $balanceCurrency . ' ';
            $withdrawNote = $pendingAmount > 0 && $availableAmount === 0.0
                ? 'Your earnings of ' . $symbol . number_format($pendingAmount, 2) . ' are still pending settlement by Stripe (usually 2–7 days after a sale).'
                : ($pendingAmount > 0
                    ? $symbol . number_format($pendingAmount, 2) . ' more is pending settlement and will be available soon.'
                    : null);

            return $this->success([
                'payout_method'    => 'stripe',
                'available'        => ['amount' => round($availableAmount, 2), 'currency' => $balanceCurrency],
                'pending_stripe'   => ['amount' => round($pendingAmount, 2),   'currency' => $balanceCurrency],
                'pending_iap'      => ['amount' => $iapPending, 'currency' => $iapCurrency],
                'lifetime_earned'  => $this->lifetimeEarned($author->id, $balanceCurrency),
                'withdrawn'        => $this->withdrawn($author->id, $balanceCurrency),
                'stripe_account_id'=> $author->kyc_account_id,
                'can_withdraw'     => $availableAmount > 0,
                'withdraw_note'    => $withdrawNote,
                'weekly_payout'    => $this->weeklyPayoutInfo($author),
            ], 'Wallet balance retrieved.');
        }

        // ── Paystack authors ────────────────────────────────────────────────────
        if ($payoutMethod === 'paystack') {
            $rate = $this->safeRate('USD', 'NGN');

            // NGN earnings — withdrawable via Paystack once past the hold period (see NairaWallet).
            $wallet      = NairaWallet::for($author->id);
            $lifetimeNGN = $wallet['earned'];

            // USD earnings from Stripe card purchases only — IAP earnings are excluded because
            // they are processed separately via IAPPayoutController and converted to NGN via Paystack.
            // Including them here would allow an author to request the same money twice.
            $lifetimeUSD = (float) Transaction::where('user_id', $author->id)
                ->where('direction', 'credit')->where('status', 'succeeded')
                ->whereIn('currency', ['USD', 'usd'])
                ->whereNotIn('payment_provider', ['apple', 'google_play'])
                ->sum('amount');

            $lifetimeUSDinNGN = round($lifetimeUSD * $rate, 2);

            // Only NGN is withdrawable via Paystack — USD sits in the Stripe connected account.
            // Earnings wait the hold period first; automatic payouts and withdrawals are taken off.
            $available = $wallet['available'];

            $hasRecipient = ! empty($author->paystack_recipient_code);
            $bankHold     = $this->bankChangeHold($author);
            $canWithdraw  = $available >= 100 && $hasRecipient && ! $bankHold;

            $withdrawNote = ! $hasRecipient
                ? 'Add a Nigerian bank account to withdraw your NGN earnings.'
                : ($bankHold
                    ? 'Your bank account was just changed, so withdrawals open on ' . $bankHold->format('j M, g:i a') . '. This keeps your money safe.'
                    : ($available < 100
                        ? ($wallet['pending'] > 0
                            ? $this->pendingNote($wallet)
                            : 'Minimum withdrawal is ₦100. Keep selling to build up your balance!')
                        : null));

            // USD earnings available for a manual payout request (for authors with no Stripe account).
            // Subtract amounts already covered by pending/processing/completed requests.
            $handledUSD     = (float) PayoutRequest::where('user_id', $author->id)
                ->whereIn('status', ['pending', 'processing', 'completed'])
                ->sum('amount');
            $usdAvailableForRequest = max(0.0, $lifetimeUSD - $handledUSD);
            $pendingRequestUSD      = (float) PayoutRequest::where('user_id', $author->id)
                ->whereIn('status', ['pending', 'processing'])
                ->sum('amount');

            // When the author also has a Stripe connected account, fetch its live USD balance
            // so the frontend can show a second USD wallet card with a direct withdraw option.
            $stripeWallet = null;
            if (! empty($author->kyc_account_id)) {
                try {
                    $stripeResp  = $this->stripe->retrieveAccountBalance($author->kyc_account_id);
                    $stripeBody  = json_decode($stripeResp->getContent(), true);
                    $stripeAvail = collect($stripeBody['data']['available'] ?? []);
                    $stripePend  = collect($stripeBody['data']['pending']   ?? []);
                    $usdAvail    = (float) ($stripeAvail->firstWhere('currency', 'usd')['amount'] ?? 0);
                    $usdPend     = (float) ($stripePend->firstWhere('currency', 'usd')['amount']  ?? 0);

                    // Only surface the card when there is something to show
                    if ($usdAvail > 0 || $usdPend > 0) {
                        $stripeWallet = [
                            'available'    => ['amount' => round($usdAvail, 2), 'currency' => 'USD'],
                            'pending'      => ['amount' => round($usdPend, 2),  'currency' => 'USD'],
                            'can_withdraw' => $usdAvail > 0,
                            'account_id'   => $author->kyc_account_id,
                        ];
                    }
                } catch (\Throwable $e) {
                    Log::warning('Wallet: Stripe dual-wallet balance fetch failed for user ' . $author->id . ': ' . $e->getMessage());
                }
            }

            return $this->success([
                'payout_method'        => 'paystack',
                'available'            => ['amount' => round($available, 2), 'currency' => 'NGN'],
                'pending'              => ['amount' => $wallet['pending'], 'currency' => 'NGN'],
                'next_release_at'      => $wallet['next_release_at']?->toISOString(),
                'hold_days'            => $wallet['hold_days'],
                'withdrawals_open_at'  => $bankHold?->toISOString(),
                'pending_iap'          => ['amount' => round($iapPending * $rate, 2), 'currency' => 'NGN'],
                'lifetime_earned'      => ['amount' => round($lifetimeNGN + $lifetimeUSDinNGN, 2), 'currency' => 'NGN'],
                'withdrawn'            => $this->withdrawn($author->id, 'NGN'),
                'pending_usd_in_ngn'   => $lifetimeUSDinNGN,
                'stripe_account_id'    => null,
                'stripe_wallet'        => $stripeWallet,
                'can_withdraw'         => $canWithdraw,
                'withdraw_note'        => $withdrawNote,
                'weekly_payout'        => $this->weeklyPayoutInfo($author),
                // USD earnings summary for authors without a Stripe connected account,
                // enabling them to submit a manual payout request via the app.
                'usd_earnings'         => $lifetimeUSD > 0 ? [
                    'lifetime'        => round($lifetimeUSD, 2),
                    'available'       => round($usdAvailableForRequest, 2),
                    'pending_request' => round($pendingRequestUSD, 2),
                    'currency'        => 'USD',
                ] : null,
            ], 'Wallet balance retrieved.');
        }

        // ── No payout method set yet ─────────────────────────────────────────
        // Naira and dollar earnings are counted separately so each is shown in its own currency
        // (naira sales such as SBA Creators were previously labelled as dollars here).
        $wallet      = NairaWallet::for($author->id);
        $lifetimeNGN = $wallet['earned'];
        $lifetimeUSD = (float) Transaction::where('user_id', $author->id)
            ->where('direction', 'credit')
            ->where('status', 'succeeded')
            ->whereIn('currency', ['USD', 'usd'])
            ->sum('amount');
        $currency    = $lifetimeNGN > 0 || $lifetimeUSD <= 0 ? 'NGN' : 'USD';
        $amount      = $currency === 'NGN' ? $wallet['available'] : $lifetimeUSD;

        return $this->success([
            'payout_method'    => null,
            'available'        => ['amount' => round($amount, 2), 'currency' => $currency],
            'pending'          => ['amount' => $currency === 'NGN' ? $wallet['pending'] : 0, 'currency' => $currency],
            'next_release_at'  => $currency === 'NGN' ? $wallet['next_release_at']?->toISOString() : null,
            'hold_days'        => $wallet['hold_days'],
            'pending_iap'      => ['amount' => $iapPending, 'currency' => 'USD'],
            'lifetime_earned'  => ['amount' => round($currency === 'NGN' ? $lifetimeNGN : $lifetimeUSD, 2), 'currency' => $currency],
            'withdrawn'        => $this->withdrawn($author->id, $currency),
            'stripe_account_id'=> null,
            'can_withdraw'     => false,
            'withdraw_note'    => 'Add your bank account to withdraw your earnings.',
        ], 'Wallet balance retrieved.');
    }

    public function paystackWithdraw(Request $request): JsonResponse
    {
        $author = $request->user();

        if (empty($author->paystack_recipient_code)) {
            return $this->error('Please add a Nigerian bank account before withdrawing.', 422);
        }

        $validated = $request->validate([
            'amount' => 'required|numeric|min:100',
        ]);

        $amountNGN = (float) $validated['amount'];

        return DB::transaction(function () use ($author, $amountNGN) {
        // Lock the author row for the duration of this transaction so concurrent
        // withdrawal requests cannot both pass the balance check simultaneously.
        $author = \App\Models\User::lockForUpdate()->findOrFail($author->id);

        // A newly changed bank account waits before money can be sent to it.
        if ($until = $this->bankChangeHold($author)) {
            return $this->error('Your bank account was just changed, so withdrawals open on ' . $until->format('j M, g:i a')
                . '. If you did not make this change, contact support@sbareads.com straight away.', 423);
        }

        // Only cleared NGN earnings are withdrawable via Paystack (USD from Stripe is not in the Paystack account).
        $wallet    = NairaWallet::for($author->id);
        $available = $wallet['available'];

        if ($amountNGN > $available && $wallet['pending'] > 0 && $amountNGN <= $available + $wallet['pending']) {
            return $this->error('You can withdraw ₦' . number_format($available, 2) . ' now. ' . $this->pendingNote($wallet), 422);
        }

        if ($amountNGN > $available) {
            // Check if the gap is due to USD earnings pending admin processing
            // Exclude IAP earnings — those are already handled separately.
            $rate        = $this->safeRate('USD', 'NGN');
            $lifetimeUSD = (float) Transaction::where('user_id', $author->id)
                ->where('direction', 'credit')->where('status', 'succeeded')
                ->whereIn('currency', ['USD', 'usd'])
                ->whereNotIn('payment_provider', ['apple', 'google_play'])
                ->sum('amount');

            if ($lifetimeUSD > 0 && $available < $amountNGN) {
                return $this->error(
                    'Your NGN withdrawable balance is ₦' . number_format($available, 2) . '. ' .
                    'You also have international (USD) earnings that are still being converted — ' .
                    'email support@sbareads.com to request early access.',
                    422
                );
            }

            return $this->error(
                'Amount exceeds your available balance of ₦' . number_format($available, 2) . '. Please enter a lower amount.',
                422
            );
        }

        $payout = NairaPayouts::record($author, $amountNGN, 'Withdrawal to ' . ($author->bank_name ?: 'your bank account'));

        $outcome = app(NairaPayouts::class)->send($payout, $author->paystack_recipient_code);
        $payout->refresh();
        $data = [
            'amount'        => $amountNGN,
            'currency'      => 'NGN',
            'reference'     => $payout->reference,
            'transfer_code' => $payout->meta_data['transfer']['transfer_code'] ?? null,
            'status'        => match ($outcome) {
                NairaPayouts::FAILED => 'failed',
                NairaPayouts::SENT, NairaPayouts::UNCONFIRMED => 'pending',
                default => 'queued',
            },
        ];

        return match ($outcome) {
            NairaPayouts::SENT => $this->success($data, 'Withdrawal sent. It usually reaches your bank within minutes, and at most 1–3 business days.'),
            NairaPayouts::FAILED => $this->error('This withdrawal could not be sent, so your balance has not changed. Our team has been alerted '
                . 'and will be in touch. Please also check your bank account details in Wallet → Payout method.', 422),
            NairaPayouts::UNCONFIRMED => $this->success($data, 'Your withdrawal is being confirmed with the bank. If it does not go through, the money returns to your wallet automatically.'),
            // Held for funds or awaiting approval: the author has nothing more to do.
            default => $this->success($data, 'Your withdrawal of ₦' . number_format($amountNGN, 2) . ' is confirmed and will be sent to your bank shortly, '
                . 'usually within 1 business day. We\'ll email you when it\'s on its way. You don\'t need to do anything.'),
        };
        }); // end DB::transaction
    }

    /** Switches the author's weekly automatic payout on or off. */
    public function setWeeklyPayout(Request $request): JsonResponse
    {
        $validated = $request->validate(['enabled' => 'required|boolean']);
        $author = $request->user();
        $author->forceFill(['weekly_payout' => (bool) $validated['enabled']])->save();

        return $this->success(['weekly_payout' => $this->weeklyPayoutInfo($author->fresh())],
            $validated['enabled'] ? 'Weekly payouts are on. Your available balance will be sent to your bank every Monday.'
                : 'Weekly payouts are off. You can withdraw whenever you like.');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** What the wallet shows about the weekly automatic payout. */
    private function weeklyPayoutInfo($author): array
    {
        $on = config('payments.weekly_payout.enabled') && ($author->weekly_payout ?? true);
        $lagos = now()->setTimezone('Africa/Lagos');
        $next = $lagos->isMonday() && $lagos->hour < 9 ? $lagos->copy()->setTime(9, 0) : $lagos->copy()->next('Monday')->setTime(9, 0);

        return [
            'available'    => (bool) config('payments.weekly_payout.enabled'),
            'enabled'      => (bool) $on,
            'next_at'      => $on ? $next->toIso8601String() : null,
            'minimum_ngn'  => (float) config('payments.weekly_payout.min_ngn'),
            'minimum_usd'  => (float) config('payments.weekly_payout.min_usd'),
            'note'         => $on
                ? 'Your available balance is sent to your bank automatically every Monday (minimum ₦'
                    . number_format((float) config('payments.weekly_payout.min_ngn')) . ' / $' . number_format((float) config('payments.weekly_payout.min_usd')) . ').'
                : 'Weekly payouts are off. Withdraw whenever you like.',
        ];
    }

    /** When withdrawals reopen after a bank account change, or null if they're open. */
    private function bankChangeHold($author): ?\Illuminate\Support\Carbon
    {
        $until = $author->payout_hold_until ? \Illuminate\Support\Carbon::parse($author->payout_hold_until) : null;

        return $until && $until->isFuture() ? $until : null;
    }

    private function pendingNote(array $wallet): string
    {
        return '₦' . number_format($wallet['pending'], 2) . ' from recent sales becomes available '
            . ($wallet['next_release_at'] ? 'from ' . $wallet['next_release_at']->format('j M') : 'soon')
            . ' (earnings wait ' . $wallet['hold_days'] . ' days in case of refunds).';
    }

    private function lifetimeEarned(int $userId, string $currency): array
    {
        $amount = (float) Transaction::where('user_id', $userId)
            ->where('direction', 'credit')
            ->where('status', 'succeeded')
            ->sum('amount');

        return ['amount' => $amount, 'currency' => $currency];
    }

    /** Money already sent to the author's bank (or on its way), in the wallet's currency. */
    private function withdrawn(int $userId, string $currency): array
    {
        $amount = $currency === 'NGN'
            ? (float) Transaction::where('user_id', $userId)
                ->where('purpose_type', 'paystack_payout')
                ->whereIn('status', ['succeeded', 'pending'])
                ->sum('amount')
            : (float) StripePayout::where('user_id', $userId)
                ->whereRaw('upper(currency) = ?', [$currency])
                ->whereIn('status', ['paid', 'in_transit', 'pending'])
                ->sum('amount');

        return ['amount' => round($amount, 2), 'currency' => $currency];
    }

    private function safeRate(string $from, string $to): float
    {
        try {
            return $this->fx->getExchangeRate($from, $to);
        } catch (\Throwable) {
            return (float) config('services.currency.ngn_usd_fallback', 1600);
        }
    }
}
