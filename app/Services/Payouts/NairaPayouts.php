<?php

namespace App\Services\Payouts;

use App\Mail\Generic\GenericAppNotification;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Creators\CreatorAlerts;
use App\Services\Paystack\PaystackTransferService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Sends an author's naira withdrawal through Paystack.
 *
 * A withdrawal never fails because SBA Reads' own Paystack balance is short: it waits in line
 * ("held"), the team is alerted, and payouts:send-waiting sends it as soon as the money is there.
 * Only a refusal about the author's own bank account fails it (and the wallet gets the money back,
 * because failed payouts don't count as paid out).
 *
 * Outcomes: sent (Paystack accepted it; its webhook confirms), held (waiting for funds),
 * awaiting_otp (Paystack wants a one-time code: transfer approval is switched on),
 * unconfirmed (no answer from Paystack; the webhook settles it), failed.
 */
class NairaPayouts
{
    public const SENT = 'sent';
    public const HELD = 'held';
    public const AWAITING_OTP = 'awaiting_otp';
    public const UNCONFIRMED = 'unconfirmed';
    public const FAILED = 'failed';

    public function __construct(private PaystackTransferService $paystack)
    {
    }

    /** Paystack's naira transfer fee, which also comes out of the balance. */
    public static function fee(float $amount): float
    {
        return $amount <= 5000 ? 10 : ($amount <= 50000 ? 25 : 50);
    }

    /** The Paystack balance, or null if Paystack can't be asked right now. */
    public function balance(): ?float
    {
        try {
            return $this->paystack->nairaBalance();
        } catch (\Throwable $e) {
            Log::warning('Could not read the Paystack balance: ' . $e->getMessage());

            return null;
        }
    }

    /** Whether the balance can pay this amount (true when the balance can't be read: Paystack still checks). */
    public function canPay(float $amount): bool
    {
        $balance = $this->balance();

        return $balance === null || $balance >= $amount + self::fee($amount);
    }

    /**
     * Records a withdrawal BEFORE sending money, so the balance always goes down by what was sent and a
     * withdrawal can never be paid twice. (purpose_id is required by the transactions table.)
     */
    public static function record(User $author, float $amount, string $description, array $meta = []): Transaction
    {
        return Transaction::create([
            'id' => (string) Str::uuid(),
            'user_id' => $author->id,
            'reference' => 'sbawd_' . Str::lower(Str::random(24)),
            'status' => 'pending',
            'currency' => 'NGN',
            'amount' => $amount,
            'type' => 'payout',
            'direction' => 'debit',
            'payment_provider' => 'paystack',
            'purpose_type' => 'paystack_payout',
            'purpose_id' => (string) $author->id,
            'description' => $description,
            'meta_data' => $meta ?: null,
        ]);
    }

    /**
     * Sends a pending paystack_payout transaction. The recipient is the bank account the author had when
     * they asked, kept with the payout, so a later bank change can't redirect money already asked for.
     */
    public function send(Transaction $payout, string $recipientCode): string
    {
        $amount = (float) $payout->amount;
        $meta = array_merge((array) ($payout->meta_data ?? []), ['recipient' => $recipientCode]);

        if (! $this->canPay($amount)) {
            return $this->hold($payout, $meta);
        }

        try {
            $transfer = $this->paystack->initiateTransfer((int) round($amount * 100), $recipientCode, 'Author royalty withdrawal', $payout->reference);
        } catch (ConnectionException $e) {
            Log::error('Paystack withdrawal: no answer from Paystack', ['transaction' => $payout->id, 'error' => $e->getMessage()]);
            $payout->update(['meta_data' => array_merge($meta, ['held' => null, 'unconfirmed_at' => now()->toIso8601String()])]);

            return self::UNCONFIRMED;
        } catch (\Throwable $e) {
            if (self::isLowBalance($e->getMessage())) {
                return $this->hold($payout, $meta);
            }
            $payout->update(['status' => 'failed', 'meta_data' => array_merge($meta, ['held' => null, 'error' => $e->getMessage()])]);
            Log::error('Paystack withdrawal failed', ['transaction' => $payout->id, 'error' => $e->getMessage()]);
            CreatorAlerts::send('An author withdrawal was refused by Paystack', [
                'author_id' => $payout->user_id, 'amount' => '₦' . number_format($amount, 2), 'paystack_said' => $e->getMessage(),
                'what_to_do' => 'The money is back in the author\'s wallet. Check their bank details with them.',
            ]);

            return self::FAILED;
        }

        $meta = array_merge($meta, ['held' => null, 'transfer' => $transfer]);
        if (($transfer['status'] ?? null) === 'otp') {
            $payout->update(['meta_data' => array_merge($meta, ['awaiting_otp' => true])]);
            CreatorAlerts::send('A withdrawal is waiting for a Paystack one-time code', [
                'author_id' => $payout->user_id, 'amount' => '₦' . number_format($amount, 2),
                'transfer_code' => $transfer['transfer_code'] ?? null,
                'what_to_do' => 'Approve it in the Paystack dashboard (Transfers). To stop this happening, turn off '
                    . '"Confirm transfers before sending" in Paystack: Settings → Preferences.',
            ]);

            return self::AWAITING_OTP;
        }

        $payout->update(['meta_data' => $meta]);

        return self::SENT;
    }

    /** Retries a held payout with a fresh reference, so it can never clash with the refused attempt. */
    public function retry(Transaction $payout): string
    {
        $meta = (array) ($payout->meta_data ?? []);
        $recipient = $meta['recipient'] ?? User::find($payout->user_id)?->paystack_recipient_code;
        if (! $recipient) {
            return self::HELD;
        }
        $previous = $meta['previous_references'] ?? [];
        $previous[] = $payout->reference;
        $payout->update(['reference' => 'sbawd_' . Str::lower(Str::random(24)), 'meta_data' => array_merge($meta, ['previous_references' => $previous])]);

        $outcome = $this->send($payout->fresh(), $recipient);
        if ($outcome === self::SENT) {
            $this->tellAuthorItIsOnItsWay($payout);
        }

        return $outcome;
    }

    public static function isLowBalance(string $message): bool
    {
        $m = strtolower($message);

        return str_contains($m, 'balance') && (str_contains($m, 'not enough') || str_contains($m, 'insufficient'));
    }

    private function hold(Transaction $payout, array $meta): string
    {
        $firstTime = empty($meta['held']);
        $payout->update(['status' => 'pending', 'meta_data' => array_merge($meta, [
            'held' => 'awaiting_funds',
            'held_since' => $meta['held_since'] ?? now()->toIso8601String(),
        ])]);

        if ($firstTime) {
            $balance = $this->balance();
            CreatorAlerts::send('An author withdrawal is waiting for the Paystack balance', [
                'author_id' => $payout->user_id,
                'amount' => '₦' . number_format((float) $payout->amount, 2),
                'paystack_balance' => $balance === null ? 'unknown' : '₦' . number_format($balance, 2),
                'what_to_do' => 'Top up the Paystack balance (Paystack dashboard → Balance → Top up). '
                    . 'The withdrawal is sent automatically within 10 minutes of the money arriving.',
            ]);
        }

        return self::HELD;
    }

    private function tellAuthorItIsOnItsWay(Transaction $payout): void
    {
        $author = User::find($payout->user_id);
        if (! $author?->email) {
            return;
        }
        try {
            Mail::to($author->email)->queue(new GenericAppNotification(
                'Your SBA Reads withdrawal is on its way',
                'Hi ' . ($author->first_name ?? $author->name ?? 'there') . ",\n\nYour withdrawal of ₦" . number_format((float) $payout->amount, 2)
                . " has now been sent to your bank account. It usually arrives within minutes, and at most 1–3 business days.\n\n— The SBA Reads Team"
            ));
        } catch (\Throwable $e) {
            Log::warning('Could not email the author about their withdrawal: ' . $e->getMessage());
        }
    }
}
