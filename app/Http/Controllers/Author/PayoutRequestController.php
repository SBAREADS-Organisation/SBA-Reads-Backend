<?php

namespace App\Http\Controllers\Author;

use App\Http\Controllers\Controller;
use App\Mail\Generic\GenericAppNotification;
use App\Models\PayoutRequest;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class PayoutRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $requests = PayoutRequest::where('user_id', $request->user()->id)
            ->latest()
            ->get(['id', 'amount', 'currency', 'status', 'admin_note', 'processed_at', 'created_at']);

        return $this->success(['requests' => $requests], 'Payout requests retrieved.');
    }

    public function store(Request $request): JsonResponse
    {
        $author = $request->user();

        $validated = $request->validate([
            'amount' => 'required|numeric|min:1',
        ]);

        $amount = (float) $validated['amount'];

        $errorMsg      = null;
        $payoutRequest = null;
        $available     = 0.0;

        DB::transaction(function () use ($author, $amount, &$errorMsg, &$payoutRequest, &$available) {
            // Lock the author row so two simultaneous requests cannot both pass the balance check.
            // (More than one request may be open: each one is already taken off the available balance.)
            \App\Models\User::lockForUpdate()->findOrFail($author->id);

            // Exclude IAP earnings — those are handled by IAPPayoutController and already
            // converted + paid via Paystack. Including them would allow double-payment.
            $lifetimeUSD = (float) Transaction::where('user_id', $author->id)
                ->where('direction', 'credit')
                ->where('status', 'succeeded')
                ->whereIn('currency', ['USD', 'usd'])
                ->whereNotIn('payment_provider', ['apple', 'google_play'])
                ->sum('amount');

            $alreadyHandled = (float) PayoutRequest::where('user_id', $author->id)
                ->whereIn('status', ['pending', 'processing', 'completed'])
                ->sum('amount');

            $available = max(0.0, $lifetimeUSD - $alreadyHandled);

            if ($amount > $available) {
                $errorMsg = 'Amount exceeds your available USD balance of $' . number_format($available, 2) . '.';
                return;
            }

            $payoutRequest = PayoutRequest::create([
                'user_id'  => $author->id,
                'amount'   => $amount,
                'currency' => 'USD',
                'status'   => 'pending',
            ]);
        });

        if ($errorMsg) {
            return $this->error($errorMsg, 422);
        }

        // Authors with a ready Stripe account are paid straight away; otherwise the team reviews it.
        $dollars = app(\App\Services\Payouts\DollarPayouts::class);
        $outcome = $dollars->send($payoutRequest, alertTeam: false);
        $payoutRequest->refresh();

        if ($outcome === \App\Services\Payouts\DollarPayouts::NAIRA) {
            $n = $dollars->lastNaira;
            $naira = '₦' . number_format($n['naira'], 2);
            $rate = '₦' . number_format($n['rate'], 2);

            return $this->success(['request' => $payoutRequest, 'naira' => $n], $n['sent']
                ? "Withdrawal sent: {$naira} (\$" . number_format($amount, 2) . " at {$rate} per \$1) is on its way to your bank. It usually arrives within minutes."
                : "Your withdrawal is confirmed: {$naira} (\$" . number_format($amount, 2) . " at {$rate} per \$1) will be sent to your bank shortly, "
                    . 'usually within 1 business day. We\'ll email you when it\'s on its way.');
        }
        if ($outcome === \App\Services\Payouts\DollarPayouts::BANK_CHANGE) {
            return $this->success(['request' => $payoutRequest],
                'Your withdrawal is confirmed. Because your bank account was changed recently, it will be sent automatically after '
                . $dollars->pausedUntil->format('j M, g:i a') . '. This pause keeps your money safe.');
        }
        if ($outcome === \App\Services\Payouts\DollarPayouts::FAILED) {
            return $this->error('This withdrawal could not be sent, so your balance has not changed. Our team has been alerted. '
                . 'Please also check your bank account details in Wallet → Payout method.', 422);
        }

        if ($outcome === \App\Services\Payouts\DollarPayouts::SENT) {
            return $this->success(['request' => $payoutRequest],
                'Withdrawal sent to your Stripe account. Stripe pays it to your bank on your usual schedule, normally within 2–7 business days.');
        }
        if ($outcome === \App\Services\Payouts\DollarPayouts::HELD) {
            return $this->success(['request' => $payoutRequest],
                'Your withdrawal is confirmed and will be sent to your Stripe account shortly. We\'ll email you when it\'s on its way.');
        }

        // Notify all admins by email
        try {
            $notice = new GenericAppNotification(
                'New USD Payout Request — ' . $author->name,
                "Author {$author->name} ({$author->email}) has requested a USD payout of \${$amount}.\n\n" .
                "Request ID: {$payoutRequest->id}\n" .
                "Available balance: \${$available}\n" .
                'Why it needs you: ' . ($payoutRequest->admin_note ?: 'review') . "\n\n" .
                "Log in to the admin panel to review and process this request."
            );
            $inbox = config('services.admin_requests.notify_email');
            Mail::to($inbox)->queue($notice);

            $admins = User::role(['admin', 'superadmin', 'manager'])->get(['id', 'email', 'name']);
            foreach ($admins as $admin) {
                if (strcasecmp($admin->email, $inbox) !== 0) {
                    Mail::to($admin->email)->queue($notice);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('PayoutRequest: admin email failed: ' . $e->getMessage());
        }

        Log::info('Payout request submitted', [
            'user_id'  => $author->id,
            'amount'   => $amount,
            'id'       => $payoutRequest->id,
        ]);

        return $this->success(
            ['request' => $payoutRequest],
            'Payout request submitted. The SBA Reads team will process it within 2–5 business days.'
        );
    }
}
