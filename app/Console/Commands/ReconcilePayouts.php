<?php

namespace App\Console\Commands;

use App\Models\Transaction;
use App\Services\Paystack\PaystackTransferService;
use App\Services\Paystack\PaystackWebhookService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Asks Paystack directly about naira withdrawals still marked as on their way, and settles them the same
 * way Paystack's own notification (webhook) would: sent, or failed with the money back in the wallet.
 * This catches any notification that never arrived or couldn't be applied.
 */
class ReconcilePayouts extends Command
{
    protected $signature = 'payouts:reconcile {--limit=100}';

    protected $description = 'Check withdrawals still on their way with Paystack and settle them (sent, or failed and returned to the wallet).';

    private const DONE = ['success'];
    private const FAILED = ['failed', 'reversed', 'abandoned', 'rejected', 'blocked'];

    public function handle(PaystackTransferService $paystack, PaystackWebhookService $webhooks): int
    {
        $settled = ['sent' => 0, 'failed' => 0, 'waiting' => 0];

        $payouts = Transaction::where('purpose_type', 'paystack_payout')->where('status', 'pending')
            ->where('created_at', '<=', now()->subMinutes(30))
            ->where(fn ($q) => $q->whereNull('meta_data')->orWhereRaw("coalesce(meta_data->>'held', '') <> 'awaiting_funds'"))
            ->orderBy('created_at')->limit((int) $this->option('limit'))->get();

        foreach ($payouts as $payout) {
            try {
                $transfer = $paystack->transferByReference($payout->reference);
            } catch (\Throwable $e) {
                Log::warning("Could not check withdrawal {$payout->reference} with Paystack: " . $e->getMessage());
                $settled['waiting']++;

                continue;
            }

            if ($transfer === null) {
                // Paystack never received it, so no money moved. After a day, give it back.
                if ($payout->created_at->lt(now()->subDay())) {
                    $webhooks->handleWebhook(['event' => 'transfer.failed', 'data' => ['reference' => $payout->reference, 'message' => 'Paystack has no record of this transfer']]);
                    $settled['failed']++;
                } else {
                    $settled['waiting']++;
                }

                continue;
            }

            $status = strtolower((string) ($transfer['status'] ?? ''));
            $data = array_merge($transfer, ['reference' => $payout->reference]);
            if (in_array($status, self::DONE, true)) {
                $webhooks->handleWebhook(['event' => 'transfer.success', 'data' => $data]);
                $settled['sent']++;
            } elseif (in_array($status, self::FAILED, true)) {
                $webhooks->handleWebhook(['event' => 'transfer.failed', 'data' => $data]);
                $settled['failed']++;
            } else {
                $settled['waiting']++;
            }
        }

        $this->info("Checked {$payouts->count()} withdrawal(s): {$settled['sent']} sent, {$settled['failed']} failed and returned, {$settled['waiting']} still on their way.");

        return self::SUCCESS;
    }
}
