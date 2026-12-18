<?php

namespace App\Services\Paystack;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PaystackTransferService
{
    protected string $secretKey;
    protected string $baseUrl;

    public function __construct()
    {
        $this->secretKey = (string) (config('services.paystack.secret') ?? '');
        $this->baseUrl = rtrim((string) (config('services.paystack.base_url') ?: 'https://api.paystack.co'), '/');
    }

    /**
     * For lookups that are safe to repeat: one more try if Paystack or the bank is slow or busy. Both tries
     * together stay under the 30 seconds the app waits.
     */
    private function lookup(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withToken($this->secretKey)->connectTimeout(5)->timeout(12)
            ->retry(2, 500, fn ($e) => $e instanceof \Illuminate\Http\Client\ConnectionException
                || ($e instanceof \Illuminate\Http\Client\RequestException && ($e->response->serverError() || $e->response->status() === 429)), throw: false);
    }

    /**
     * Create a Paystack Transfer Recipient for a Nigerian bank account.
     * Store the returned recipient_code on the author's user record.
     *
     * @return string  The recipient code (e.g. "RCP_xxx")
     * @throws \RuntimeException on API failure
     */
    public function createRecipient(
        string $accountName,
        string $accountNumber,
        string $bankCode,
        string $currency = 'NGN'
    ): string {
        $response = Http::withToken($this->secretKey)
            ->post("{$this->baseUrl}/transferrecipient", [
                'type'           => 'nuban',
                'name'           => $accountName,
                'account_number' => $accountNumber,
                'bank_code'      => $bankCode,
                'currency'       => $currency,
            ]);

        if (! $response->successful() || ! $response->json('status')) {
            $message = $response->json('message') ?? 'Unknown Paystack error';
            Log::error("PaystackTransferService::createRecipient failed: {$message}", [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);
            throw new \RuntimeException("Failed to create Paystack recipient: {$message}");
        }

        return $response->json('data.recipient_code');
    }

    /**
     * Initiate a Paystack transfer to an existing recipient.
     *
     * @param  int    $amountKobo    Amount in the smallest currency unit (kobo for NGN)
     * @param  string $recipientCode Paystack recipient code (RCP_xxx)
     * @param  string $reason        Human-readable transfer reason
     * @return array  Paystack transfer data including transfer_code and status
     * @throws \RuntimeException on API failure
     */
    public function initiateTransfer(
        int    $amountKobo,
        string $recipientCode,
        string $reason = 'Author royalty payout',
        ?string $reference = null
    ): array {
        // Our own reference lets the payout be recorded before the money moves, and matched by the webhook.
        $response = Http::withToken($this->secretKey)
            ->post("{$this->baseUrl}/transfer", array_filter([
                'source'    => 'balance',
                'amount'    => $amountKobo,
                'recipient' => $recipientCode,
                'reason'    => $reason,
                'reference' => $reference,
            ]));

        if (! $response->successful() || ! $response->json('status')) {
            $message = $response->json('message') ?? 'Unknown Paystack error';
            Log::error("PaystackTransferService::initiateTransfer failed: {$message}", [
                'recipient' => $recipientCode,
                'amount'    => $amountKobo,
                'body'      => $response->body(),
            ]);
            throw new \RuntimeException("Paystack transfer failed: {$message}");
        }

        return $response->json('data');
    }

    /**
     * Verify a transfer status by transfer code.
     */
    public function verifyTransfer(string $transferCode): array
    {
        $response = Http::withToken($this->secretKey)
            ->get("{$this->baseUrl}/transfer/{$transferCode}");

        if (! $response->successful()) {
            throw new \RuntimeException('Failed to verify Paystack transfer: ' . $response->json('message'));
        }

        return $response->json('data');
    }

    /**
     * A transfer's current state, found by our own reference. Returns null when Paystack has no transfer
     * with that reference (it was never created).
     */
    public function transferByReference(string $reference): ?array
    {
        $response = Http::withToken($this->secretKey)->get("{$this->baseUrl}/transfer/verify/" . rawurlencode($reference));
        if ($response->status() === 404 || ($response->clientError() && str_contains(strtolower((string) $response->json('message')), 'not found'))) {
            return null;
        }
        if (! $response->successful() || ! $response->json('status')) {
            throw new \RuntimeException('Could not check the Paystack transfer: ' . ($response->json('message') ?? $response->status()));
        }

        return $response->json('data');
    }

    /**
     * Resolve the account name for a Nigerian bank account number.
     * Calls Paystack's /bank/resolve endpoint — used to auto-fill the account
     * name on the registration form so authors don't type it manually.
     *
     * @throws \RuntimeException when Paystack cannot resolve the account
     */
    /** The naira balance in the SBA Reads Paystack account (what payouts are paid from). */
    public function nairaBalance(): float
    {
        $response = Http::withToken($this->secretKey)->get("{$this->baseUrl}/balance");
        if (! $response->successful() || ! $response->json('status')) {
            throw new \RuntimeException('Could not read the Paystack balance: ' . ($response->json('message') ?? $response->status()));
        }
        $ngn = collect($response->json('data') ?? [])->firstWhere('currency', 'NGN');

        return round(((float) ($ngn['balance'] ?? 0)) / 100, 2);
    }

    public function resolveAccount(string $accountNumber, string $bankCode): string
    {
        // A name found a moment ago is reused, so saving the account doesn't depend on the bank answering twice.
        $key = "paystack_resolve_{$bankCode}_{$accountNumber}";
        if ($cached = \Illuminate\Support\Facades\Cache::get($key)) {
            return $cached;
        }

        try {
            $response = $this->lookup()->get("{$this->baseUrl}/bank/resolve", [
                'account_number' => $accountNumber,
                'bank_code'      => $bankCode,
            ]);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            Log::warning('PaystackTransferService::resolveAccount could not connect: ' . $e->getMessage());
            throw new \RuntimeException("We couldn't reach the bank just now. Please try again in a minute.");
        }

        if (! $response->successful() || ! $response->json('status')) {
            Log::warning('PaystackTransferService::resolveAccount failed: ' . ($response->json('message') ?? ''), [
                'account_number' => '****' . substr($accountNumber, -4),
                'bank_code'      => $bankCode,
                'status'         => $response->status(),
            ]);
            throw new \RuntimeException($response->serverError() || $response->status() === 429
                ? "The bank didn't answer just now. Please try again in a minute."
                : "We couldn't find account {$accountNumber} at this bank. Check the 10 digits, and that you picked the bank the account is with.");
        }

        $name = trim((string) $response->json('data.account_name'));
        if ($name !== '') {
            \Illuminate\Support\Facades\Cache::put($key, $name, now()->addMinutes(30));
        }

        return $name;
    }

    /**
     * List available Nigerian banks for account registration UI.
     */
    public function listBanks(): array
    {
        // Every Nigerian bank (Paystack pages the list), kept for 12 hours. A failed fetch isn't cached.
        $banks = \Illuminate\Support\Facades\Cache::get('paystack_ngn_banks');
        if (is_array($banks) && $banks) {
            return $banks;
        }

        $banks = [];
        $next = null;
        for ($page = 0; $page < 10; $page++) {
            try {
                $response = $this->lookup()->get("{$this->baseUrl}/bank", array_filter([
                    'currency' => 'NGN', 'perPage' => 100, 'use_cursor' => 'true', 'next' => $next,
                ]));
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                break;
            }
            if (! $response->successful()) {
                break;
            }
            $banks = array_merge($banks, $response->json('data') ?? []);
            $next = $response->json('meta.next');
            if (! $next) {
                break;
            }
        }

        $banks = collect($banks)->unique('code')->sortBy(fn ($b) => strtolower($b['name'] ?? ''))->values()->all();
        if ($banks) {
            \Illuminate\Support\Facades\Cache::put('paystack_ngn_banks', $banks, now()->addHours(12));
        }

        return $banks;
    }
}
