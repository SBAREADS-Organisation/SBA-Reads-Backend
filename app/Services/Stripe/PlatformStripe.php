<?php

namespace App\Services\Stripe;

use Stripe\StripeClient;

/** The few Stripe calls author payouts need, in one place so they can be checked in tests. */
class PlatformStripe
{
    private ?StripeClient $client = null;

    private function client(): StripeClient
    {
        return $this->client ??= new StripeClient(config('services.stripe.secret'));
    }

    /** Whether the author's connected account can receive transfers and pay them out to their bank. */
    public function canReceivePayouts(string $accountId): bool
    {
        $account = $this->client()->accounts->retrieve($accountId);

        return (bool) $account->payouts_enabled && ($account->capabilities->transfers ?? null) === 'active';
    }

    /** SBA Reads' available (not pending) US dollar balance on Stripe, in cents. */
    public function availableUsdCents(): int
    {
        $balance = $this->client()->balance->retrieve();

        return (int) collect($balance->available ?? [])->firstWhere('currency', 'usd')?->amount;
    }

    /** Moves dollars from SBA Reads' Stripe balance to the author's account; returns the transfer id. */
    public function transfer(int $cents, string $accountId, array $metadata, string $idempotencyKey): string
    {
        return $this->client()->transfers->create([
            'amount' => $cents,
            'currency' => 'usd',
            'destination' => $accountId,
            'metadata' => $metadata,
        ], ['idempotency_key' => $idempotencyKey])->id;
    }

    /** The available US dollar balance in an author's own Stripe account, in cents. */
    public function accountAvailableUsdCents(string $accountId): int
    {
        $balance = $this->client()->balance->retrieve([], ['stripe_account' => $accountId]);

        return (int) collect($balance->available ?? [])->firstWhere('currency', 'usd')?->amount;
    }

    /** Pays an author's Stripe balance out to their bank; returns the Stripe payout as an array. */
    public function payoutToBank(string $accountId, int $cents, string $idempotencyKey): array
    {
        return $this->client()->payouts->create([
            'amount' => $cents,
            'currency' => 'usd',
            'description' => 'SBA Reads weekly payout',
        ], ['stripe_account' => $accountId, 'idempotency_key' => $idempotencyKey])->toArray();
    }
}
