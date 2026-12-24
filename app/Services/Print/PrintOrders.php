<?php

namespace App\Services\Print;

use App\Mail\Generic\GenericAppNotification;
use App\Mail\Order\OrderPlaced;
use App\Mail\Order\OrderPlacedAdmin;
use App\Models\Address;
use App\Models\Book;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintEdition;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Creators\CreatorAlerts;
use App\Services\Paystack\PaystackService;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Readers buying printed paperbacks.
 *
 *  checkout    the order (channel "print") remembers the price, print cost, the author's share per copy and
 *              the files to print at that moment, then the reader pays with Paystack
 *  paid        the payment is confirmed; the reader and the team are emailed and it waits at the hub
 *  processing  the hub is printing it; once handed to the courier, shipped_at and a note are recorded
 *  completed   delivered: the author's share goes into their naira wallet (then the usual wallet hold)
 *  cancelled   with a paid order, the reader is refunded through Paystack and any author credit is taken back
 *
 * Orders use the shared statuses: pending (awaiting payment), paid, processing, completed and cancelled. The
 * apps list orders by these, so "shipped" and "refunded" are recorded as dates rather than new statuses.
 */
class PrintOrders
{
    public const CHANNEL = 'print';

    public function __construct(private PrintPricing $pricing)
    {
    }

    /** The paperback a reader can buy for this book, or null when there isn't one on sale. */
    public function offer(Book $book): ?array
    {
        $edition = PrintEdition::where('book_id', $book->id)->where('status', PrintEdition::LIVE)->whereNotNull('price')->first();
        if (! $edition || ! $edition->pages) {
            return null;
        }
        $fees = $this->pricing->deliveryFees();
        $cover = is_array($book->cover_image) ? ($book->cover_image['public_url'] ?? null) : null;

        return [
            'edition_id' => $edition->id,
            'book_id' => $book->id,
            'title' => $book->title,
            'author' => $book->author?->name,
            'cover' => $cover,
            'size' => config("print.sizes.{$edition->size}.label"),
            'pages' => $edition->pages,
            'price' => (float) $edition->price,
            'currency' => 'NGN',
            'available' => $this->sellable($edition),
            'max_copies' => (int) config('print.max_copies'),
            'delivery' => [
                'lagos' => ['fee' => $fees['delivery_lagos'], 'time' => config('print.delivery.lagos_time')],
                'elsewhere' => ['fee' => $fees['delivery_elsewhere'], 'time' => config('print.delivery.elsewhere_time')],
                'states' => config('print.delivery.states'),
            ],
        ];
    }

    /** On sale, priced, and the price still covers printing if the hub's costs have gone up since. */
    private function sellable(PrintEdition $edition): bool
    {
        return $this->pricing->canSell() && $edition->status === PrintEdition::LIVE && $edition->price !== null && $edition->pages
            && (float) $edition->price >= $this->pricing->minimumPrice($edition->pages);
    }

    /**
     * Places a paperback order and starts its payment.
     *
     * @param array{edition_id:int, quantity:int, contact_name:string, contact_phone:string, address:string, city:string, state:string} $data
     * @return array{order: Order, authorization_url: string, reference: string}
     */
    public function checkout(User $user, array $data): array
    {
        return DB::transaction(function () use ($user, $data) {
            $edition = PrintEdition::with('book')->whereKey($data['edition_id'])->lockForUpdate()->first();
            if (! $edition || ! $edition->book || $edition->status !== PrintEdition::LIVE) {
                throw new PrintOrderException('This paperback is not on sale right now.');
            }
            if (! $this->sellable($edition)) {
                throw new PrintOrderException('This paperback can\'t be ordered just now. Please try again later.');
            }
            $delivery = $this->pricing->delivery($data['state']);
            if (! $delivery) {
                throw new PrintOrderException('Choose the state in Nigeria where the book should be delivered.');
            }

            $quantity = (int) $data['quantity'];
            $price = (float) $edition->price;
            $split = $this->pricing->split($edition->pages, $price);
            $subtotal = round($price * $quantity, 2);
            $authorTotal = round($split['author'] * $quantity, 2);
            $total = round($subtotal + $delivery['fee'], 2);

            $address = Address::create([
                'user_id' => $user->id,
                'full_name' => trim($data['contact_name']),
                'phone_number' => trim($data['contact_phone']),
                'address' => trim($data['address']),
                'city' => trim($data['city']),
                'region' => $data['state'],
                'country' => 'Nigeria',
                'postal_code' => '00000',
                'is_default' => false,
            ]);

            $order = Order::create([
                'user_id' => $user->id,
                'channel' => self::CHANNEL,
                'delivery_address_id' => $address->id,
                'delivery_type' => 'delivery',
                'contact_name' => trim($data['contact_name']),
                'contact_phone' => trim($data['contact_phone']),
                'delivery_state' => $data['state'],
                'delivery_country' => 'Nigeria',
                'total_amount' => $total,
                'platform_fee_amount' => round($total - $authorTotal, 2),
                'shipping_cost' => $delivery['fee'],
                'shipping_cost_usd' => 0,
                'status' => 'pending',
                'payout_status' => 'pending',
                'tracking_number' => Order::generateTrackingNumber(),
                'currency' => 'NGN',
            ]);

            OrderItem::create([
                'order_id' => $order->id,
                'book_id' => $edition->book_id,
                'author_id' => $edition->user_id,
                'print_edition_id' => $edition->id,
                'unit_print_cost' => $split['print_cost'],
                'format_name' => 'Paperback',
                'quantity' => $quantity,
                'unit_price' => $price,
                'total_price' => $subtotal,
                'author_payout_amount' => $authorTotal,
                'platform_fee_amount' => round($subtotal - $authorTotal, 2),
                'payout_status' => 'pending',
                // What the reader paid for, so a later upload by the author doesn't change this order.
                'print_files' => ['size' => $edition->size, 'pages' => $edition->pages, 'interior_key' => $edition->interior_key, 'cover_key' => $edition->cover_key],
            ]);

            $transaction = app(PaymentService::class)->createPayment([
                'amount' => $total,
                'currency' => 'NGN',
                'description' => 'SBA Reads paperback order ' . $order->tracking_number,
                'purpose' => 'order',
                'purpose_id' => $order->id,
                'payment_provider' => 'paystack',
                'meta_data' => ['order_id' => $order->id, 'user_id' => $user->id, 'channel' => self::CHANNEL, 'currency' => 'NGN'],
            ], $user);
            if ($transaction instanceof JsonResponse || ! $transaction->payment_client_secret) {
                Log::warning('Paperback payment could not start', ['order' => $order->id]);
                throw new PrintOrderException('We could not start your payment. Please try again in a moment.');
            }
            $order->update(['transaction_id' => $transaction->id]);

            // The app watches for Paystack sending the reader back with this reference.
            return ['order' => $order->fresh('items'), 'authorization_url' => $transaction->payment_client_secret, 'reference' => $transaction->payment_intent_id ?: $transaction->reference];
        });
    }

    /** The payment is confirmed. Safe to call more than once; emails go out the first time only. */
    public function markPaid(Order $order, ?float $amountPaid = null): void
    {
        $first = DB::transaction(function () use ($order, $amountPaid) {
            $order = Order::whereKey($order->id)->lockForUpdate()->first();
            // A refunded order stays refunded, even if Paystack sends the payment notice again.
            if (! $order || $order->refunded_at || ! in_array($order->status, ['pending', 'cancelled'], true)) {
                return false;
            }
            // Paystack must report at least what the order costs (a difference under ₦1 is rounding).
            if ($amountPaid !== null && $amountPaid < (float) $order->total_amount - 1) {
                return 'underpaid';
            }
            if ($order->status === 'cancelled') {
                Log::warning('Paperback order paid after it was cancelled; it goes ahead', ['order' => $order->id]);
            }
            $order->update(['status' => 'paid']);

            return true;
        });

        if ($first === 'underpaid') {
            // Not enough to print it, so the money goes back rather than sitting with us.
            $refund = $this->refundPayment($order->fresh('transaction'));
            CreatorAlerts::send('A paperback payment came in for less than the order total, so it was not accepted', [
                'order' => $order->tracking_number, 'expected' => 'NGN ' . $order->total_amount, 'received' => 'NGN ' . $amountPaid,
                'refund' => $refund === null ? 'refunded through Paystack' : 'NOT refunded: ' . $refund . ' Please refund it in Paystack.',
            ]);
        } elseif ($first) {
            $this->email($order->fresh(['items.book', 'user', 'deliveryAddress']));
        }
    }

    /** The hub starts printing a paid order. */
    public function startPrinting(Order $order): ?string
    {
        return $this->step($order, ['paid'], 'Only paid orders that are waiting at the hub can be started.', function (Order $order) {
            $order->update(['status' => 'processing']);
            $this->tell($order, 'processing');
        });
    }

    /** Handed to the courier. The note (courier, tracking number) is shown to the reader. */
    public function shipped(Order $order, ?string $note): ?string
    {
        return $this->step($order, ['processing'], 'Start printing this order before marking it as shipped.', function (Order $order) use ($note) {
            if ($order->shipped_at) {
                $order->update(['shipping_note' => $note]);

                return;
            }
            $order->update(['shipped_at' => now(), 'shipping_note' => $note]);
            $this->notify($order, 'Your paperback is on its way',
                'Good news: your SBA Reads paperback order ' . $order->tracking_number . " has left the printing hub.\n\n"
                . ($note ? "Delivery details: {$note}\n\n" : '')
                . 'It should arrive ' . $this->arrival($order) . '. You can follow it in My Orders.');
        });
    }

    /** Delivered: the order is completed and the authors are paid. */
    public function complete(Order $order): ?string
    {
        return $this->step($order, ['processing'], 'Only orders being printed or on their way can be marked as delivered.', function (Order $order) {
            $this->delivered($order);
            $order->update(['status' => 'completed', 'delivered_at' => $order->delivered_at ?? now()]);
            $this->tell($order, 'completed');
        });
    }

    /**
     * Cancels an order. A paid one is refunded in full through Paystack first (unless $refund is false because
     * it was already refunded another way); if Paystack refuses, nothing changes. Authors' credits from a
     * delivered order are taken back.
     *
     * @return string|null why it couldn't be done, or null when done
     */
    public function cancel(Order $order, ?string $reason, bool $refund = true): ?string
    {
        $order = $order->fresh('transaction');
        if ($order->status === 'cancelled') {
            return 'This order is already cancelled.';
        }
        $paid = in_array($order->status, ['paid', 'processing', 'completed'], true);
        if ($paid && $refund && ($problem = $this->refundPayment($order))) {
            return $problem . ' Nothing was changed.';
        }

        $done = DB::transaction(function () use ($order, $reason, $paid) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if ($locked->status === 'cancelled') {
                return false;
            }
            if ($locked->status === 'completed') {
                $this->reverse($locked);
            }
            $locked->update(['status' => 'cancelled', 'cancel_reason' => $reason ?: null, 'refunded_at' => $paid ? now() : null]);

            return true;
        });
        if (! $done) {
            return 'This order is already cancelled.';
        }

        if ($paid) {
            $order = $order->fresh(['items.book', 'user']);
            $this->notify($order, 'Your paperback order was cancelled and refunded',
                'Your SBA Reads paperback order ' . $order->tracking_number . ' has been cancelled and ' . $this->money($order->total_amount) . " refunded.\n\n"
                . ($reason ? "Reason: {$reason}\n\n" : '')
                . ($refund ? 'If you paid by card, the money usually reaches your account within 5 to 10 working days.' : 'Our team has returned the money to you.'));
            $this->tellAuthors($order, $reason);
        }

        return null;
    }

    /** Refunds the order's Paystack payment in full. Returns why it couldn't, or null when Paystack accepted it. */
    private function refundPayment(Order $order): ?string
    {
        $payment = $order->transaction;
        if (! $payment || $payment->payment_provider !== 'paystack') {
            return 'No Paystack payment was found for this order. Refund it in Paystack yourself, then cancel it without a refund.';
        }
        if ($payment->status === 'refunded') {
            return null;
        }
        $result = app(PaystackService::class)->refund($payment->payment_intent_id ?: $payment->reference);
        if (! ($result['status'] ?? false)) {
            Log::warning('Paperback refund refused by Paystack', ['order' => $order->id, 'message' => $result['message'] ?? null]);

            return 'Paystack did not accept the refund: ' . ($result['message'] ?? 'unknown error') . '.';
        }
        $payment->update(['status' => 'refunded']);
        Log::info('Paperback order refunded through Paystack', ['order' => $order->id]);

        return null;
    }

    /** Runs a hub step on the order if it's in one of the allowed statuses. */
    private function step(Order $order, array $from, string $refusal, callable $change): ?string
    {
        $locked = DB::transaction(function () use ($order, $from, $change) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if (! $locked || ! in_array($locked->status, $from, true)) {
                return null;
            }
            $change($locked);

            return $locked;
        });

        return $locked ? null : $refusal;
    }

    private function arrival(Order $order): string
    {
        return $order->delivery_state === 'Lagos' ? config('print.delivery.lagos_time') : config('print.delivery.elsewhere_time');
    }

    private function money($amount): string
    {
        return '₦' . number_format((float) $amount, 2);
    }

    /** The shared order-status email. */
    private function tell(Order $order, string $status): void
    {
        try {
            if ($order->user?->email) {
                Mail::to($order->user->email)->send(new \App\Mail\Order\OrderStatusUpdated($order, $order->user->name ?? 'Reader', $status));
            }
        } catch (\Throwable $e) {
            Log::warning('Paperback status email failed: ' . $e->getMessage(), ['order' => $order->id]);
        }
    }

    private function notify(Order $order, string $title, string $body): void
    {
        try {
            if ($order->user?->email) {
                Mail::to($order->user->email)->send(new GenericAppNotification($title, $body));
            }
        } catch (\Throwable $e) {
            Log::warning('Paperback email failed: ' . $e->getMessage(), ['order' => $order->id]);
        }
    }

    /** Lets each author know a sale of their paperback was refunded. */
    private function tellAuthors(Order $order, ?string $reason): void
    {
        foreach ($order->items()->whereNotNull('print_edition_id')->with(['book', 'author'])->get() as $item) {
            try {
                if ($item->author?->email) {
                    Mail::to($item->author->email)->send(new GenericAppNotification('A paperback sale was refunded',
                        'SBA Reads cancelled and refunded an order for ' . $item->quantity . ' ' . ($item->quantity === 1 ? 'copy' : 'copies') . ' of "' . ($item->book?->title ?? 'your book') . "\".\n\n"
                        . ($reason ? "Reason: {$reason}\n\n" : '')
                        . 'If you had already been credited for it, that amount has been taken back out of your wallet.'));
                }
            } catch (\Throwable $e) {
                Log::warning('Paperback refund email to author failed: ' . $e->getMessage(), ['order' => $order->id]);
            }
        }
    }

    /** Delivered: each author's share goes into their naira wallet, once. */
    public function delivered(Order $order): void
    {
        DB::transaction(function () use ($order) {
            foreach ($order->items()->whereNotNull('print_edition_id')->with('book')->lockForUpdate()->get() as $item) {
                $reference = 'pod_' . $item->id;
                if ($item->author_payout_amount > 0 && ! Transaction::where('reference', $reference)->exists()) {
                    Transaction::create([
                        'id' => (string) Str::uuid(),
                        'user_id' => $item->author_id,
                        'reference' => $reference,
                        'status' => 'succeeded',
                        'currency' => 'NGN',
                        'amount' => $item->author_payout_amount,
                        'payment_provider' => 'app',
                        'description' => 'Paperback sale: ' . ($item->book?->title ?? 'your book') . ($item->quantity > 1 ? " ({$item->quantity} copies)" : ''),
                        'type' => 'payout',
                        'direction' => 'credit',
                        'purpose_type' => 'order',
                        'purpose_id' => $order->id,
                        'meta_data' => ['channel' => self::CHANNEL, 'order_item_id' => $item->id],
                    ]);
                }
                $item->update(['payout_status' => 'completed']);
            }
            $order->update(['payout_status' => 'completed']);
        });
    }

    /** A delivered order was cancelled (for example refunded): the authors' credits are taken back. */
    public function reverse(Order $order): void
    {
        $ids = $order->items()->whereNotNull('print_edition_id')->pluck('id');
        Transaction::whereIn('reference', $ids->map(fn ($id) => 'pod_' . $id))->where('status', 'succeeded')
            ->get()->each(fn (Transaction $t) => $t->update(['status' => 'refunded']));
        Log::info('Paperback order cancelled after delivery; author credits taken back', ['order' => $order->id]);
    }

    private function email(Order $order): void
    {
        try {
            if ($order->user?->email) {
                Mail::to($order->user->email)->send(new OrderPlaced($order, $order->user->name ?? 'Reader'));
            }
            Mail::to(config('services.admin_requests.notify_email', 'admin@sbareads.com'))->send(new OrderPlacedAdmin($order));
        } catch (\Throwable $e) {
            Log::warning('Paperback order email failed: ' . $e->getMessage(), ['order' => $order->id]);
        }
    }
}
