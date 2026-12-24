<?php

namespace App\Services\Paystack;

use App\Mail\Books\BookPurchaseConfirmation;
use App\Mail\Books\BookSaleNotification;
use App\Mail\Generic\GenericAppNotification;
use App\Models\PaystackTransaction;
use App\Models\Transaction;
use App\Models\PaymentAudit;
use App\Models\WebhookEvent;
use App\Services\Notification\NotificationService;
use App\Services\Payments\PaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class PaystackWebhookService
{
    protected $paymentService;

    public function __construct(PaymentService $paymentService)
    {
        $this->paymentService = $paymentService;
    }

    /**
     * Handle Paystack webhook events
     */
    public function handleWebhook(array $payload): bool
    {
        $event = $payload['event'] ?? '';
        $data = $payload['data'] ?? [];

        try {
            switch ($event) {
                case 'charge.success':
                    return $this->handleChargeSuccess($data);
                case 'transfer.success':
                    return $this->handleTransferSuccess($data);
                case 'transfer.failed':
                case 'transfer.reversed':
                    // A reversed transfer bounced back from the bank: treat it like a failure so the
                    // author's wallet gets the money back.
                    return $this->handleTransferFailed($data);
                case 'subscription.create':
                    return $this->handleSubscriptionCreate($data);
                case 'subscription.disable':
                    return $this->handleSubscriptionDisable($data);
                case 'refund.failed':
                    // Paystack accepted a refund but couldn't complete it: someone has to return the money by hand.
                    \App\Services\Creators\CreatorAlerts::send('A Paystack refund failed. Please return the money to the customer another way', [
                        'payment reference' => $data['transaction_reference'] ?? ($data['transaction']['reference'] ?? 'unknown'),
                        'amount' => isset($data['amount']) ? (($data['currency'] ?? 'NGN') . ' ' . number_format($data['amount'] / 100, 2)) : 'unknown',
                    ]);

                    return true;
                case 'refund.processed':
                case 'refund.pending':
                case 'refund.processing':
                    Log::info("Paystack {$event}", ['reference' => $data['transaction_reference'] ?? null]);

                    return true;
                default:
                    Log::info("Unhandled Paystack event: {$event}");
                    return false;
            }
        } catch (\Exception $e) {
            Log::error('Paystack webhook error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Handle successful charge
     */
    protected function handleChargeSuccess(array $data): bool
    {
        Log::info('Paystack charge success handled', ['reference' => $data['reference'] ?? null]);

        // Find the transaction for this reference
        $transaction = Transaction::where('payment_provider', 'paystack')
            ->where(function ($q) use ($data) {
                $q->where('reference', 'LIKE', '%' . $data['reference'] . '%')
                  ->orWhere('payment_intent_id', $data['reference']);
            })->first();

        // Idempotency: skip only if the transaction succeeded AND the underlying purchase is fulfilled.
        // We cannot rely on transaction.status=succeeded alone because handleCallback() marks the
        // transaction succeeded *before* calling handleWebhook, causing fulfillment to be skipped.
        if ($transaction && $transaction->status === 'succeeded') {
            if ($this->isPurchaseFulfilled($transaction)) {
                Log::info('Paystack webhook duplicate — already processed', ['reference' => $data['reference']]);
                return true;
            }
            Log::info('Paystack: transaction succeeded but purchase not fulfilled, reprocessing', [
                'reference' => $data['reference'],
                'purpose_type' => $transaction->purpose_type,
                'purpose_id' => $transaction->purpose_id,
            ]);
        }

        return DB::transaction(function () use ($data, $transaction) {
            // Create or update Paystack transaction
            $paystackTransaction = PaystackTransaction::updateOrCreate(
                ['paystack_reference' => $data['reference']],
                [
                    'transaction_id' => $transaction->id,
                    'user_id' => $transaction->user_id ?? null,
                    'paystack_transaction_id' => isset($data['id']) ? (string) $data['id'] : null,
                    'amount_kobo' => $data['amount'] ?? 0,
                    'amount_naira' => isset($data['amount']) ? ($data['amount'] / 100) : 0, // Convert from kobo
                    'currency' => $data['currency'] ?? 'NGN',
                    'status' => 'success',
                    'paid_at' => $data['paid_at'] ?? now(),
                    'channel' => $data['channel'] ?? null,
                    'gateway_response' => $data['gateway_response'] ?? null,
                    'paystack_customer_code' => $data['customer']['customer_code'] ?? null,
                    'customer_email' => $data['customer']['email'] ?? null,
                    'fees_kobo' => $data['fees'] ?? 0,
                    'ip_address' => $data['ip_address'] ?? null,
                    'metadata' => $data,
                    'paystack_response' => $data,
                ]
            );

            // Update related transaction if exists
            $transaction = Transaction::where('reference', 'LIKE', '%' . $data['reference'] . '%')
                ->orWhere('payment_intent_id', $data['reference'])
                ->first();

            if ($transaction) {
                $transaction->update([
                    'status' => 'succeeded',
                ]);

                // Process the successful transaction based on purpose
                $this->processSuccessfulTransaction($transaction, $data);
            }

            // Create payment audit
            PaymentAudit::create([
                'transaction_id' => $paystackTransaction->transaction_id,
                'transaction_reference' => $paystackTransaction->paystack_reference,
                'total_amount' => $paystackTransaction->amount_naira,
                'authors_pay' => 0,
                'company_pay' => 0,
                'vat_amount' => 0,
                'currency' => $paystackTransaction->currency,
                'payment_status' => 'succeeded',
                'audit_metadata' => (array) $data,
            ]);

            // Create webhook event
            WebhookEvent::create([
                'stripe_event_id' => $data['id'],
                'type' => 'Paystack charge.success',
                'payload' => $data,
                'status' => 'success',
            ]);

            return true;
        });
    }

    /**
     * Handle successful transfer
     */
    protected function handleTransferSuccess(array $data): bool
    {
        return DB::transaction(function () use ($data) {
            Log::info('Paystack transfer success handled', $data);

            $transferReference = $data['reference'] ?? null;
            if ($transferReference) {
                // (The withdrawals table has no provider_reference/completed_at columns: matching on them made
                // every transfer webhook error, so Paystack's confirmations were never applied.)
                $withdrawal = \App\Models\Withdrawal::where('reference', $transferReference)->first();

                if ($withdrawal) {
                    $withdrawal->update([
                        'status' => 'succeeded',
                        'processed_at' => now(),
                        'payout_data' => $data,
                    ]);

                    $transaction = \App\Models\Transaction::where('reference', $withdrawal->reference)->first();
                    if ($transaction) {
                        $transaction->update(['status' => 'succeeded']);
                    }
                } else {
                    // Fallback: direct paystack_payout Transaction (no Withdrawal record)
                    $payoutTxn = \App\Models\Transaction::where('reference', $transferReference)
                        ->where('purpose_type', 'paystack_payout')
                        ->first();
                    if ($payoutTxn) {
                        $payoutTxn->update(['status' => 'succeeded']);
                        $this->settleDollarRequest($payoutTxn, true);
                    }
                }
            }

            $this->recordEvent('transfer.success', $data);

            return true;
        });
    }

    /**
     * Handle failed transfer
     */
    protected function handleTransferFailed(array $data): bool
    {
        return DB::transaction(function () use ($data) {
            Log::warning('Paystack transfer failed', $data);

            // Find and update related withdrawal transaction
            $transferReference = $data['reference'] ?? null;
            if ($transferReference) {
                $withdrawal = \App\Models\Withdrawal::where('reference', $transferReference)->first();

                if ($withdrawal) {
                    $withdrawal->update([
                        'status' => 'failed',
                        'processed_at' => now(),
                        'failure_reason' => $data['message'] ?? $data['reason'] ?? 'Transfer failed',
                        'payout_data' => $data,
                    ]);

                    // Update related transaction if exists
                    $transaction = \App\Models\Transaction::where('reference', $withdrawal->reference)->first();
                    if ($transaction) {
                        $transaction->update(['status' => 'failed']);
                    }

                    // Optionally refund user wallet if this was a withdrawal
                    if ($withdrawal->user_id) {
                        $user = \App\Models\User::find($withdrawal->user_id);
                        if ($user) {
                            $user->increment('wallet_balance', $withdrawal->amount);
                        }
                    }
                } else {
                    // Fallback: direct paystack_payout Transaction (no Withdrawal record)
                    $payoutTxn = \App\Models\Transaction::where('reference', $transferReference)
                        ->where('purpose_type', 'paystack_payout')
                        ->first();
                    if ($payoutTxn) {
                        $payoutTxn->update(['status' => 'failed', 'meta_data' => array_merge((array) ($payoutTxn->meta_data ?? []), [
                            'held' => null, 'error' => $data['message'] ?? $data['reason'] ?? $data['status'] ?? 'Transfer failed',
                        ])]);
                        $this->settleDollarRequest($payoutTxn, false);

                        // Notify the author — their balance self-restores via the ledger
                        // model (failed transactions are excluded from alreadyPaidOut),
                        // but they need to know to retry the withdrawal.
                        $author = \App\Models\User::find($payoutTxn->user_id);
                        if ($author && $author->email) {
                            $amount     = '₦' . number_format($payoutTxn->amount, 2);
                            $authorName = $author->first_name ?? $author->name ?? 'Author';
                            try {
                                Mail::to($author->email)->queue(new GenericAppNotification(
                                    'SBA Reads — Withdrawal Failed',
                                    "Hi {$authorName},\n\n"
                                    . "Your withdrawal of {$amount} could not be completed by Paystack.\n\n"
                                    . "Your balance has been automatically restored — you can try withdrawing again from the Wallet screen.\n\n"
                                    . "If the problem persists, contact support@sbareads.com.\n\n"
                                    . "— The SBA Reads Team"
                                ));
                            } catch (\Throwable $e) {
                                Log::warning("Could not send withdrawal failure email to user {$payoutTxn->user_id}: " . $e->getMessage());
                            }
                        }
                    }
                }
            }

            $this->recordEvent('transfer.failed', $data);

            return true;
        });
    }

    /**
     * Handle subscription creation
     */
    protected function handleSubscriptionCreate(array $data): bool
    {
        return DB::transaction(function () use ($data) {
            Log::info('Paystack subscription created', $data);

            $subscriptionCode = $data['subscription_code'] ?? null;
            $customerEmail = $data['customer']['email'] ?? null;

            if ($subscriptionCode && $customerEmail) {
                // Find user by email
                $user = \App\Models\User::where('email', $customerEmail)->first();

                if ($user) {
                    // Update or create user subscription
                    $userSubscription = \App\Models\UserSubscription::where('user_id', $user->id)
                        ->where('provider', 'paystack')
                        ->first();

                    if ($userSubscription) {
                        $userSubscription->update([
                            'status' => 'active',
                            'provider_subscription_id' => $subscriptionCode,
                            'provider_response' => json_encode($data)
                        ]);
                    }
                }
            }

            $this->recordEvent('subscription.create', $data);

            return true;
        });
    }

    /**
     * Handle subscription disable
     */
    protected function handleSubscriptionDisable(array $data): bool
    {
        return DB::transaction(function () use ($data) {
            Log::info('Paystack subscription disabled', $data);

            $subscriptionCode = $data['subscription_code'] ?? null;

            if ($subscriptionCode) {
                // Find and disable the subscription
                $userSubscription = \App\Models\UserSubscription::where('provider_subscription_id', $subscriptionCode)
                    ->where('provider', 'paystack')
                    ->first();

                if ($userSubscription) {
                    $userSubscription->update([
                        'status' => 'cancelled',
                        'cancelled_at' => now(),
                        'provider_response' => json_encode($data)
                    ]);
                }
            }

            $this->recordEvent('subscription.disable', $data);

            return true;
        });
    }

    /**
     * Verify webhook signature
     */
    public function verifySignature(string $payload, string $signature): bool
    {
        $secret = config('services.paystack.webhook_secret');
        $computedSignature = hash_hmac('sha512', $payload, $secret);

        return hash_equals($computedSignature, $signature);
    }

    /**
     * Check whether the purchase/order tied to a transaction has already been fulfilled.
     * A Transaction with status=succeeded does NOT guarantee fulfillment because
     * handleCallback() sets that status before the fulfillment step runs.
     */
    protected function isPurchaseFulfilled(Transaction $transaction): bool
    {
        switch ($transaction->purpose_type) {
            case 'digital_book_purchase':
                $purchase = \App\Models\DigitalBookPurchase::find($transaction->purpose_id);
                return $purchase && in_array($purchase->status, ['paid', 'preordered'], true);
            case 'audio_book_purchase':
                $purchase = \App\Models\AudioBookPurchase::find($transaction->purpose_id);
                return $purchase && $purchase->status === 'paid';
            case 'order':
                $order = \App\Models\Order::find($transaction->purpose_id);
                return $order && $order->status === 'paid';
            case 'creator_purchase':
                return \App\Models\CreatorPurchase::whereKey($transaction->purpose_id)->where('status', 'paid')->exists();
            case 'creator_plan':
                return (bool) ($transaction->meta_data['plan_applied'] ?? false);
            case 'creator_instalment':
                return (bool) ($transaction->meta_data['instalment_applied'] ?? false);
            default:
                return true;
        }
    }

    /**
     * SBA Creators: Paystack must report at least the amount we asked for, in the same currency.
     * (Amounts come in kobo; a difference under ₦1 is rounding.) If not, nothing is granted and the team is told.
     */
    protected function creatorAmountMatches(Transaction $transaction, array $data): bool
    {
        if (! isset($data['amount'])) {
            return true; // replays that carry no amount were already verified when first received
        }
        $paid = ((float) $data['amount']) / 100;
        $currencyOk = ! isset($data['currency']) || strtoupper((string) $data['currency']) === strtoupper((string) $transaction->currency);
        if ($currencyOk && $paid >= (float) $transaction->amount - 1) {
            return true;
        }
        \App\Services\Creators\CreatorAlerts::send('A payment came in for less than the price, so nothing was granted', [
            'reference' => $transaction->reference, 'expected' => $transaction->currency . ' ' . $transaction->amount,
            'received' => ($data['currency'] ?? '?') . ' ' . $paid, 'purpose' => $transaction->purpose_type, 'purpose_id' => $transaction->purpose_id,
        ]);

        return false;
    }

    /**
     * Process successful transaction based on its purpose
     */
    protected function processSuccessfulTransaction(Transaction $transaction, array $data): void
    {
        try {
            $user = $transaction->user;

            switch ($transaction->purpose_type) {
                case 'digital_book_purchase':
                    $this->processSuccessfulDigitalBookPurchase($transaction, $user);
                    break;

                case 'audio_book_purchase':
                    $this->processSuccessfulAudioBookPurchase($transaction, $user);
                    break;

                case 'order':
                    $order = \App\Models\Order::find($transaction->purpose_id);
                    if ($order?->isPrint()) {
                        app(\App\Services\Print\PrintOrders::class)->markPaid($order, isset($data['amount']) ? ((float) $data['amount']) / 100 : null);
                        break;
                    }
                    $this->processSuccessfulOrder($transaction, $user);
                    break;

                case 'creator_purchase':
                case 'creator_instalment':
                    if (! $this->creatorAmountMatches($transaction, $data)) {
                        break;
                    }
                    if ($transaction->purpose_type === 'creator_instalment') {
                        app(\App\Services\Creators\CreatorService::class)->fulfilInstalment($transaction);
                        break;
                    }
                    if ($purchase = \App\Models\CreatorPurchase::find($transaction->purpose_id)) {
                        // The charge data carries the card, kept for automatic renewals and instalments.
                        app(\App\Services\Creators\CreatorService::class)->fulfilPurchase($purchase, $data);
                    }
                    break;

                case 'creator_plan':
                    $store = \App\Models\CreatorStore::find($transaction->purpose_id);
                    $plan = $transaction->meta_data['plan'] ?? null;
                    if ($store && isset(config('creators.plans')[$plan])) {
                        app(\App\Services\Creators\CreatorService::class)->fulfilPlan($store, $plan, $transaction->reference);
                    }
                    break;

                default:
                    Log::info("Unhandled transaction purpose: {$transaction->purpose_type}");
                    break;
            }
        } catch (\Exception $e) {
            Log::error('Error processing successful Paystack transaction: ' . $e->getMessage());
            if (str_starts_with((string) $transaction->purpose_type, 'creator_')) {
                \App\Services\Creators\CreatorAlerts::send('A payment was received but could not be applied', [
                    'reference' => $transaction->reference, 'purpose' => $transaction->purpose_type,
                    'purpose_id' => $transaction->purpose_id, 'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Process successful audio book purchase — marks paid, credits author 30%.
     */
    protected function processSuccessfulAudioBookPurchase(Transaction $transaction, $user): void
    {
        try {
            $purchase = \App\Models\AudioBookPurchase::with('book.author')
                ->where('user_id', $user->id)
                ->findOrFail($transaction->purpose_id);

            $wasAlreadyPaid = $purchase->status === 'paid';

            if (!$wasAlreadyPaid) {
                $purchase->update(['status' => 'paid']);
            }

            app(\App\Services\Book\BookPurchaseService::class)
                ->addBooksToUserLibrary($user, [$purchase->book_id]);

            $author = $purchase->book->author;
            if ($author) {
                // Wallet credit and payout record must succeed or fail together
                DB::transaction(function () use ($author, $purchase) {
                    $author->increment('wallet_balance', $purchase->author_payout_amount);

                    \App\Models\Transaction::create([
                        'id'               => \Illuminate\Support\Str::uuid(),
                        'user_id'          => $author->id,
                        'reference'        => uniqid('audio_pay_'),
                        'status'           => 'succeeded',
                        'currency'         => $purchase->currency ?? 'NGN',
                        'amount'           => $purchase->author_payout_amount,
                        'payment_provider' => 'app',
                        'description'      => "Audio book payout for AudioBookPurchase ID: {$purchase->id}",
                        'type'             => 'payout',
                        'direction'        => 'credit',
                        'purpose_type'     => 'audio_book_purchase',
                        'purpose_id'       => $purchase->id,
                    ]);
                });

                if (!$wasAlreadyPaid) {
                    try {
                        $formattedPayout = $this->formatAmount($purchase->author_payout_amount, $purchase->currency ?? 'NGN');
                        app(NotificationService::class)->send(
                            $author,
                            'New Audio Book Sale',
                            "Your audio book '{$purchase->book->title}' was purchased. {$formattedPayout} has been added to your wallet.",
                            ['in-app', 'push', 'email'],
                            $purchase,
                            new BookSaleNotification(
                                authorName: $author->first_name ?? $author->name ?? 'Author',
                                bookTitle:  $purchase->book->title ?? 'your book',
                                buyerName:  $user->username ?? $user->name ?? 'A reader',
                                amount:     $formattedPayout,
                                bookType:   'audio',
                            )
                        );
                    } catch (\Exception $e) {
                        Log::warning('Failed to send author audio sale notification (Paystack)', [
                            'author_id' => $author->id,
                            'error'     => $e->getMessage(),
                        ]);
                    }
                }
            }

            \App\Models\BookMetaDataAnalytics::firstOrCreate(
                ['book_id' => $purchase->book_id],
                ['purchases' => 0, 'views' => 0, 'downloads' => 0, 'favourites' => 0, 'bookmarks' => 0, 'reads' => 0, 'shares' => 0, 'likes' => 0]
            )->increment('purchases');

            if (!$wasAlreadyPaid) {
                try {
                    app(NotificationService::class)->send(
                        $user,
                        'Purchase Confirmed',
                        "'{$purchase->book->title}' audio book is now in your library. Enjoy listening!",
                        ['in-app', 'push', 'email'],
                        $purchase,
                        new BookPurchaseConfirmation(
                            readerName: $user->first_name ?? $user->name ?? 'Reader',
                            bookTitles: [$purchase->book->title ?? 'your audio book'],
                            amount:     $this->formatAmount($purchase->price, $purchase->currency ?? 'NGN'),
                            bookType:   'audio',
                        )
                    );
                } catch (\Exception $e) {
                    Log::warning('Failed to send reader audio purchase notification (Paystack)', [
                        'user_id' => $user->id,
                        'error'   => $e->getMessage(),
                    ]);
                }
            }
        } catch (\Exception $e) {
            Log::error('Error processing successful audio book purchase: ' . $e->getMessage(), [
                'transaction_id' => $transaction->id,
                'user_id'        => $user->id,
            ]);
            throw $e;
        }
    }

    /**
     * Process successful digital book purchase (mirrors Stripe webhook functionality)
     */
    protected function processSuccessfulDigitalBookPurchase(Transaction $transaction, $user): void
    {
        try {
            $purchaseId = $transaction->purpose_id;
            $purchase = \App\Models\DigitalBookPurchase::with(['items.book.author'])
                ->where('user_id', $user->id)
                ->findOrFail($purchaseId);

            $wasAlreadyPaid = in_array($purchase->status, ['paid', 'preordered'], true);

            // Pre-ordered books unlock on their release date (books:release-preorders), not now.
            $unreleasedIds = $purchase->items
                ->filter(fn ($item) => $item->book?->isUnreleasedPreorder())
                ->pluck('book_id')
                ->all();

            if (!$wasAlreadyPaid) {
                $purchase->update(['status' => $unreleasedIds ? 'preordered' : 'paid']);
            }

            foreach ($purchase->items as $item) {
                app(\App\Services\Book\BookPurchaseService::class)
                    ->addBooksToUserLibrary($user, array_diff([$item->book_id], $unreleasedIds));

                $author = $item->book->author;
                if ($author) {
                    // Wallet credit and payout record must succeed or fail together
                    DB::transaction(function () use ($author, $item, $purchase) {
                        $author->increment('wallet_balance', $item->author_payout_amount_usd);

                        \App\Models\Transaction::create([
                            'id'               => \Illuminate\Support\Str::uuid(),
                            'user_id'          => $author->id,
                            'reference'        => uniqid('pay_immediate_'),
                            'status'           => 'succeeded',
                            'currency'         => $purchase->currency ?? 'NGN',
                            'amount'           => $item->author_payout_amount,
                            'payment_provider' => 'app',
                            'description'      => "Author payout for DigitalBookPurchase ID: {$purchase->id}",
                            'type'             => 'payout',
                            'direction'        => 'credit',
                            'purpose_type'     => 'digital_book_purchase',
                            'purpose_id'       => $purchase->id,
                        ]);
                    });

                    if (!$wasAlreadyPaid) {
                        try {
                            $formattedPayout = $this->formatAmount($item->author_payout_amount, $purchase->currency ?? 'NGN');
                            app(NotificationService::class)->send(
                                $author,
                                'New Book Sale',
                                "Your book '{$item->book->title}' was purchased. {$formattedPayout} has been added to your wallet.",
                                ['in-app', 'push', 'email'],
                                $purchase,
                                new BookSaleNotification(
                                    authorName: $author->first_name ?? $author->name ?? 'Author',
                                    bookTitle:  $item->book->title ?? 'your book',
                                    buyerName:  $user->username ?? $user->name ?? 'A reader',
                                    amount:     $formattedPayout,
                                    bookType:   'digital',
                                )
                            );
                        } catch (\Exception $e) {
                            Log::warning('Failed to send author digital sale notification (Paystack)', [
                                'author_id' => $author->id,
                                'error'     => $e->getMessage(),
                            ]);
                        }
                    }
                }

                \App\Models\BookMetaDataAnalytics::firstOrCreate(
                    ['book_id' => $item->book_id],
                    ['purchases' => 0, 'views' => 0, 'downloads' => 0, 'favourites' => 0, 'bookmarks' => 0, 'reads' => 0, 'shares' => 0, 'likes' => 0]
                )->increment('purchases');
            }

            // Notify reader once for the entire purchase (only on first processing)
            if (!$wasAlreadyPaid) {
                try {
                    $bookTitles = $purchase->items->pluck('book.title')->filter()->values()->toArray();
                    $titleCount = count($bookTitles);
                    $message    = $unreleasedIds
                        ? 'Your pre-order is confirmed. We will add it to your library on its release date.'
                        : ($titleCount === 1
                        ? "'{$bookTitles[0]}' is now in your library. Enjoy your read!"
                        : "{$titleCount} books are now in your library. Enjoy your reads!");
                    app(NotificationService::class)->send(
                        $user,
                        'Purchase Confirmed',
                        $message,
                        ['in-app', 'push', 'email'],
                        $purchase,
                        new BookPurchaseConfirmation(
                            readerName: $user->first_name ?? $user->name ?? 'Reader',
                            bookTitles: $bookTitles ?: ['your book'],
                            amount:     $this->formatAmount($purchase->total_amount, $purchase->currency ?? 'NGN'),
                            bookType:   'digital',
                        )
                    );
                } catch (\Exception $e) {
                    Log::warning('Failed to send reader digital purchase notification (Paystack)', [
                        'user_id' => $user->id,
                        'error'   => $e->getMessage(),
                    ]);
                }
            }
        } catch (\Exception $e) {
            Log::error('Error processing successful digital book purchase: ' . $e->getMessage(), [
                'transaction_id' => $transaction->id,
                'user_id'        => $user->id,
            ]);
            throw $e;
        }
    }

    private function formatAmount(float $amount, string $currency): string
    {
        $symbol = strtoupper($currency) === 'NGN' ? '₦' : '$';
        return $symbol . number_format($amount, 2);
    }

    /**
     * Process successful order (mirrors Stripe webhook functionality)
     */
    protected function processSuccessfulOrder(Transaction $transaction, $user): void
    {
        try {
            $orderId = $transaction->purpose_id;
            if (!is_numeric($orderId)) {
                throw new \InvalidArgumentException('Purpose ID is missing or invalid for book order.');
            }
            $orderId = (int)$orderId;
            $order = $user->orders()->with('items.book.author')->findOrFail($orderId);

            // Bookstore orders: SBA Reads' own stock, so copies are marked sold and no author is paid.
            if ($order->isBookstore()) {
                app(\App\Services\Bookstore\BookstoreService::class)->markPaid($order);
                return;
            }

            if ($order->status === 'pending') {
                $order->update(['status' => 'paid']);

                foreach ($order->items as $item) {
                    // Update analytics
                    $bookAnalytics = \App\Models\BookMetaDataAnalytics::firstOrCreate(
                        ['book_id' => $item->book_id],
                        ['purchases' => 0, 'views' => 0, 'downloads' => 0, 'favourites' => 0, 'bookmarks' => 0, 'reads' => 0, 'shares' => 0, 'likes' => 0]
                    );
                    $bookAnalytics->increment('purchases', (int) $item->quantity);
                    $bookAnalytics->save();

                    // Immediately update author wallet balance
                    $author = $item->book->author;
                    if ($author && isset($item->author_payout_amount_usd)) {
                        $author->increment('wallet_balance', $item->author_payout_amount_usd);;

                        // Create immediate payout transaction record
                        \App\Models\Transaction::create([
                            'id' => \Illuminate\Support\Str::uuid(),
                            'user_id' => $author->id,
                            'reference' => uniqid('pay_immediate_'),
                            'status' => 'succeeded',
                            'currency' => $order->currency ?? 'NGN',
                            'amount' => $item->author_payout_amount,
                            'payment_provider' => 'app',
                            'description' => "Immediate author payout for Order ID: {$order->id}",
                            'type' => 'payout',
                            'direction' => 'credit',
                            'purpose_type' => 'order',
                            'purpose_id' => $order->id,
                        ]);
                    }
                }
            }

            // Schedule delayed payout if needed
            if ($order->payout_status === 'pending') {
                $delayDays = 7;
                \App\Jobs\ProcessAuthorPayout::dispatch(purpose: 'order', purposeId: $order->id)
                    ->delay(now()->addDays($delayDays));
            }
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            Log::error('Order record not found: ' . $e->getMessage());
            throw new \Exception('Order record not found: ' . $e->getMessage(), 404, $e);
        } catch (\Exception $e) {
            Log::error('Error processing successful order: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Keeps a record of a Paystack event in webhook_events. That table was built for Stripe (its key is
     * stripe_event_id); writing columns it doesn't have failed and undid the whole event, so Paystack's
     * transfer confirmations were never applied. The key is unique per event, so a resent event is fine.
     */
    /** Dollar earnings paid in naira: mark the author's dollar request paid, or give the dollars back. */
    private function settleDollarRequest(Transaction $payout, bool $succeeded): void
    {
        $requestId = ((array) ($payout->meta_data ?? []))['usd_request_id'] ?? null;
        $request = $requestId ? \App\Models\PayoutRequest::find($requestId) : null;
        if (! $request || in_array($request->status, ['completed', 'rejected'], true)) {
            return;
        }
        $request->update($succeeded
            ? ['status' => 'completed', 'processed_at' => now()]
            : ['status' => 'rejected', 'processed_at' => now(), 'admin_note' => trim(($request->admin_note ?? '') . ' The bank returned it, so the dollars are back in the author\'s balance.')]);
    }

    private function recordEvent(string $event, array $data): void
    {
        $key = 'paystack:' . $event . ':' . ($data['id'] ?? $data['reference'] ?? $data['transfer_code'] ?? md5(json_encode($data)));
        WebhookEvent::updateOrCreate(['stripe_event_id' => $key], ['type' => 'Paystack ' . $event, 'payload' => $data, 'status' => 'processed']);
    }
}
