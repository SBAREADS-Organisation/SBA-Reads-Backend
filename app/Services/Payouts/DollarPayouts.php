<?php

namespace App\Services\Payouts;

use App\Mail\Generic\GenericAppNotification;
use App\Models\PayoutRequest;
use App\Services\Creators\CreatorAlerts;
use App\Services\Paystack\CurrencyConversionService;
use App\Services\Stripe\PlatformStripe;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Sends an author's dollar withdrawal through Stripe Connect: a transfer from SBA Reads' Stripe balance
 * to the author's Stripe account, which Stripe then pays to their bank on its usual schedule.
 *
 * Outcomes: sent; held (SBA Reads' available Stripe balance is short: sent automatically once it isn't);
 * review (the team decides: automatic sending is off, the amount is above the limit, or the author's
 * Stripe account can't receive payouts yet).
 */
class DollarPayouts
{
    public const SENT = 'sent';
    public const HELD = 'held';
    public const REVIEW = 'review';
    public const NAIRA = 'naira';   // paid to the author's Nigerian bank in naira
    public const FAILED = 'failed'; // the naira payout was refused; nothing was paid
    public const BANK_CHANGE = 'bank_change'; // the bank account just changed: sent when the security pause ends

    private bool $alertTeam = true;

    public function __construct(private PlatformStripe $stripe)
    {
    }

    /** $alertTeam false: the caller tells the team itself (a new request already emails them). */
    public function send(PayoutRequest $request, bool $alertTeam = true): string
    {
        $this->alertTeam = $alertTeam;
        $author = $request->user;
        $amount = (float) $request->amount;

        if (! config('payments.usd_auto_payout.enabled')) {
            return $this->review($request, 'Dollar withdrawals are reviewed by the team.', alert: false);
        }
        if ($amount > (float) config('payments.usd_auto_payout.max_amount')) {
            return $this->review($request, 'Above the automatic limit of $' . number_format((float) config('payments.usd_auto_payout.max_amount'), 2) . '.');
        }
        if (empty($author?->kyc_account_id)) {
            return $this->payInNaira($request) ?? $this->review($request, 'The author has no Stripe account to pay into.');
        }

        try {
            if (! $this->stripe->canReceivePayouts($author->kyc_account_id)) {
                return $this->payInNaira($request)
                    ?? $this->review($request, 'The author\'s Stripe account can\'t receive payouts yet (verification not finished).');
            }
            $cents = (int) round($amount * 100);
            if ($this->stripe->availableUsdCents() < $cents) {
                return $this->hold($request);
            }
            $transferId = $this->stripe->transfer($cents, $author->kyc_account_id, [
                'type' => 'author_withdrawal', 'payout_request_id' => $request->id, 'author_id' => $author->id,
            ], 'usd_withdrawal_' . $request->id);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            if (str_contains(strtolower($e->getMessage()), 'insufficient')) {
                return $this->hold($request);
            }
            Log::error('Dollar withdrawal could not be sent', ['request' => $request->id, 'error' => $e->getMessage()]);

            return $this->review($request, 'Stripe refused the transfer: ' . $e->getMessage());
        }

        $request->update([
            'status' => 'completed',
            'transfer_id' => $transferId,
            'hold_reason' => null,
            'processed_at' => now(),
            'admin_note' => 'Sent automatically to the author\'s Stripe account (' . $transferId . ').',
        ]);
        $this->email($request, 'Your SBA Reads withdrawal is on its way',
            'Your withdrawal of $' . number_format($amount, 2) . ' has been sent to your Stripe account. Stripe pays it to your bank '
            . 'on your usual payout schedule, normally within 2–7 business days depending on your country.');

        return self::SENT;
    }

    /**
     * Pays dollar earnings to the author's Nigerian bank in naira, at today's rate (as Selar does, and as
     * App Store earnings are paid). Returns null when the author has no naira bank account, or the rate
     * can't be fetched, so the team reviews it instead.
     *
     * The naira payout goes through NairaPayouts, so a short Paystack balance makes it wait, not fail.
     * It is marked usd_request_id: it comes out of the dollar balance, not the naira wallet.
     */
    private function payInNaira(PayoutRequest $request): ?string
    {
        $author = $request->user;
        if (! config('payments.usd_auto_payout.naira_conversion') || empty($author?->paystack_recipient_code)) {
            return null;
        }
        // Like naira withdrawals: nothing goes to a bank account changed in the last 48 hours.
        $pause = $author->payout_hold_until ? \Illuminate\Support\Carbon::parse($author->payout_hold_until) : null;
        if ($pause?->isFuture()) {
            $this->pausedUntil = $pause;
            $request->update(['status' => 'pending', 'hold_reason' => self::BANK_CHANGE,
                'admin_note' => 'Waiting for the security pause after a bank account change, until ' . $pause->format('j M Y, g:i a') . '. Sent automatically after that.']);

            return self::BANK_CHANGE;
        }
        try {
            $rate = (float) app(CurrencyConversionService::class)->getExchangeRate('USD', 'NGN');
        } catch (\Throwable $e) {
            Log::warning('Dollar withdrawal: no exchange rate, so the team reviews it: ' . $e->getMessage());

            return null;
        }
        if ($rate <= 0) {
            return null;
        }

        $usd = (float) $request->amount;
        $naira = round($usd * $rate, 2);
        $payout = NairaPayouts::record($author, $naira,
            'Dollar earnings ($' . number_format($usd, 2) . ') to ' . ($author->bank_name ?: 'your bank account'),
            ['usd_request_id' => $request->id, 'usd_amount' => $usd, 'rate' => $rate]);
        $request->update([
            'status' => 'processing', 'hold_reason' => null,
            'admin_note' => 'Paid in naira automatically: ₦' . number_format($naira, 2) . ' at ₦' . number_format($rate, 2) . ' per $1 (' . $payout->reference . ').',
        ]);

        $outcome = app(NairaPayouts::class)->send($payout, $author->paystack_recipient_code);
        if ($outcome === NairaPayouts::FAILED) {
            $request->update(['status' => 'rejected', 'processed_at' => now(),
                'admin_note' => 'Paystack refused the naira payout, so the dollars are back in the author\'s balance.']);

            return self::FAILED;
        }
        $this->lastNaira = ['naira' => $naira, 'rate' => $rate, 'sent' => in_array($outcome, [NairaPayouts::SENT, NairaPayouts::UNCONFIRMED], true)];

        return self::NAIRA;
    }

    /** What the last naira payout was, for the author's message. */
    public ?array $lastNaira = null;

    /** When the bank-change pause ends, if that is why the last request is waiting. */
    public ?\Illuminate\Support\Carbon $pausedUntil = null;

    private function hold(PayoutRequest $request): string
    {
        $firstTime = $request->hold_reason !== 'awaiting_funds';
        $request->update(['status' => 'pending', 'hold_reason' => 'awaiting_funds']);
        if ($firstTime) {
            CreatorAlerts::send('A dollar withdrawal is waiting for the Stripe balance', [
                'author_id' => $request->user_id,
                'amount' => '$' . number_format((float) $request->amount, 2),
                'what_to_do' => 'SBA Reads\' available Stripe balance is too low. It is sent automatically as soon as it is enough. '
                    . 'To avoid this, set Stripe payouts to SBA Reads\' bank to manual or weekly (Stripe → Settings → Payouts).',
            ]);
        }

        return self::HELD;
    }

    private function review(PayoutRequest $request, string $reason, bool $alert = true): string
    {
        $request->update(['status' => 'pending', 'hold_reason' => 'review', 'admin_note' => $reason]);
        if ($alert && $this->alertTeam) {
            CreatorAlerts::send('A dollar withdrawal needs the team', [
                'author_id' => $request->user_id, 'amount' => '$' . number_format((float) $request->amount, 2), 'reason' => $reason,
                'what_to_do' => 'Review it in the admin panel: USD payout requests.',
            ]);
        }

        return self::REVIEW;
    }

    private function email(PayoutRequest $request, string $subject, string $body): void
    {
        $author = $request->user;
        if (! $author?->email) {
            return;
        }
        try {
            Mail::to($author->email)->queue(new GenericAppNotification($subject, 'Hi ' . ($author->first_name ?? $author->name ?? 'there') . ",\n\n{$body}\n\n— The SBA Reads Team"));
        } catch (\Throwable $e) {
            Log::warning('Could not email the author about their dollar withdrawal: ' . $e->getMessage());
        }
    }
}
