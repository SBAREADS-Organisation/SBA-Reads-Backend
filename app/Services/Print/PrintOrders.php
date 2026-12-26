<?php

namespace App\Services\Print;

use App\Mail\Generic\GenericAppNotification;
use App\Mail\Order\OrderPlaced;
use App\Mail\Order\OrderPlacedAdmin;
use App\Models\Address;
use App\Models\Book;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintAffiliate;
use App\Models\PrintDiscount;
use App\Models\PrintEdition;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Creators\CreatorAlerts;
use App\Services\Paystack\PaystackService;
use App\Services\Payments\PaymentService;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Readers buying printed paperbacks.
 *
 *  checkout    the order (channel "print") remembers the price, print cost, the author's share per copy and
 *              the files to print at that moment, then the reader pays with Paystack
 *  paid        the payment is confirmed; the reader, the author and the team are told and it waits at the hub
 *              (a pre-order waits until its release date)
 *  processing  the hub is printing it; every order passes a quality check (checklist and photo) and is packed
 *              before it can ship; once handed to the courier, shipped_at and the courier details are recorded
 *  completed   delivered: the author's share (and any affiliate's) goes into their naira wallet
 *  cancelled   with a paid order, the reader is refunded through Paystack and any credits are taken back
 *
 * Orders use the shared statuses: pending (awaiting payment), paid, processing, completed and cancelled. The
 * apps list orders by these, so "packed", "shipped" and "refunded" are recorded as dates rather than new statuses.
 *
 * Authors can also buy copies of their own paperback at print cost (print_kind "author"), including a single
 * proof copy before it goes on sale. Those go through the same hub steps and earn nobody a share.
 */
class PrintOrders
{
    public const CHANNEL = 'print';

    public const KIND_AUTHOR = 'author';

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
            'bulk_max_copies' => (int) config('print.bulk_max_copies'),
            'copies_per_parcel' => (int) config('print.copies_per_parcel'),
            'preorder' => $edition->isPreorder(),
            'ships_from' => $edition->isPreorder() ? $edition->release_at->toDateString() : null,
            'isbn' => $edition->isbn,
            'affiliate_percent' => (int) $edition->affiliate_percent,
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
     * What a discount code does to one copy's price, or why it can't be used.
     *
     * @return array{code: PrintDiscount, price: float, saving: float}|string
     */
    public function applyDiscount(PrintEdition $edition, string $code): array|string
    {
        $discount = PrintDiscount::where('code', strtoupper(trim($code)))->where('print_edition_id', $edition->id)->first();
        if (! $discount) {
            return 'That discount code is not for this paperback.';
        }
        if ($problem = $discount->problem()) {
            return $problem;
        }
        $price = (float) $edition->price;
        // Never below what pays for printing and the card fee.
        $discounted = min($price, max($this->pricing->breakEven($edition->pages), round($price * (100 - $discount->percent) / 100, 2)));

        return ['code' => $discount, 'price' => $discounted, 'saving' => round($price - $discounted, 2)];
    }

    /**
     * Places a paperback order and starts its payment.
     *
     * @param array{edition_id:int, quantity:int, contact_name:string, contact_phone:string, address:string, city:string, state:string,
     *              organisation?:string|null, discount_code?:string|null, ref?:string|null} $data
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

            $price = (float) $edition->price;
            $unit = $price;
            $discount = null;
            if (! empty($data['discount_code'])) {
                $applied = $this->applyDiscount($edition, $data['discount_code']);
                if (is_string($applied)) {
                    throw new PrintOrderException($applied);
                }
                ['code' => $discount, 'price' => $unit] = $applied;
            }
            $split = $this->pricing->split($edition->pages, $unit);

            // An affiliate's cut comes out of the author's share, as the author chose.
            $affiliate = $this->affiliate($data['ref'] ?? null, $user, $edition);
            $affiliatePerCopy = $affiliate ? intdiv((int) round($split['author'] * 100) * $edition->affiliate_percent, 100) / 100 : 0.0;

            $organisation = trim((string) ($data['organisation'] ?? '')) ?: null;

            return $this->place($user, $edition, $data, [
                'unit_price' => $unit,
                'print_cost' => $split['print_cost'],
                'author_per_copy' => round($split['author'] - $affiliatePerCopy, 2),
                'affiliate' => $affiliate,
                'affiliate_per_copy' => $affiliatePerCopy,
                'discount_per_copy' => round($price - $unit, 2),
                'format' => 'Paperback',
                'kind' => null,
                'card_fee' => 0.0,
                'ships_from' => $edition->isPreorder() ? $edition->release_at->toDateString() : null,
                'meta' => array_filter([
                    'organisation' => $organisation,
                    'discount' => $discount ? ['code' => $discount->code, 'percent' => $discount->percent] : null,
                    'affiliate_code' => $affiliate?->code,
                ]),
            ]);
        });
    }

    /**
     * An author buys copies of their own paperback at print cost, plus delivery and the card fee. Before it goes on
     * sale this is a proof copy: the files must have passed the checks.
     */
    public function authorCopies(User $author, PrintEdition $edition, array $data): array
    {
        return DB::transaction(function () use ($author, $edition, $data) {
            $edition = PrintEdition::with('book')->whereKey($edition->id)->lockForUpdate()->first();
            if (! $edition->interiorPassed() || ! $edition->coverPassed()) {
                throw new PrintOrderException('Upload inside pages and a cover that pass the checks before ordering copies.');
            }
            if (! $this->pricing->canSell()) {
                throw new PrintOrderException('Printing and delivery prices are not set up yet. Please try again soon.');
            }
            $cost = $this->pricing->printCost($edition->pages);
            $delivery = $this->pricing->deliveryFor($data['state'], (int) $data['quantity']);
            if (! $delivery) {
                throw new PrintOrderException('Choose the state in Nigeria where the books should be delivered.');
            }
            $proof = $edition->status !== PrintEdition::LIVE;

            return $this->place($author, $edition, $data, [
                'unit_price' => $cost,
                'print_cost' => $cost,
                'author_per_copy' => 0.0,
                'affiliate' => null,
                'affiliate_per_copy' => 0.0,
                'discount_per_copy' => 0.0,
                'format' => $proof ? 'Proof copy' : 'Author copy',
                'kind' => self::KIND_AUTHOR,
                'card_fee' => $this->pricing->paymentFee(round($cost * (int) $data['quantity'] + $delivery['fee'], 2)),
                'ships_from' => null,
                'meta' => ['proof' => $proof],
            ]);
        });
    }

    /** Creates the order, its line, the delivery address and the Paystack payment. */
    private function place(User $user, PrintEdition $edition, array $data, array $line): array
    {
        $delivery = $this->pricing->deliveryFor($data['state'], (int) $data['quantity']);
        if (! $delivery) {
            throw new PrintOrderException('Choose the state in Nigeria where the book should be delivered.');
        }

        $quantity = (int) $data['quantity'];
        $subtotal = round($line['unit_price'] * $quantity, 2);
        $authorTotal = round($line['author_per_copy'] * $quantity, 2);
        $affiliateTotal = round($line['affiliate_per_copy'] * $quantity, 2);
        $total = round($subtotal + $delivery['fee'] + $line['card_fee'], 2);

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

        $meta = $line['meta'] + ($line['card_fee'] > 0 ? ['card_fee' => $line['card_fee']] : []) + ['parcels' => $delivery['parcels']];
        $order = Order::create([
            'user_id' => $user->id,
            'channel' => self::CHANNEL,
            'print_kind' => $line['kind'],
            'delivery_address_id' => $address->id,
            'delivery_type' => 'delivery',
            'contact_name' => trim($data['contact_name']),
            'contact_phone' => trim($data['contact_phone']),
            'delivery_state' => $data['state'],
            'delivery_country' => 'Nigeria',
            'total_amount' => $total,
            'platform_fee_amount' => round($total - $authorTotal - $affiliateTotal, 2),
            'shipping_cost' => $delivery['fee'],
            'shipping_cost_usd' => 0,
            'status' => 'pending',
            'payout_status' => 'pending',
            'tracking_number' => Order::generateTrackingNumber(),
            'currency' => 'NGN',
            'ships_from' => $line['ships_from'],
            'print_meta' => $meta,
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'book_id' => $edition->book_id,
            'author_id' => $edition->user_id,
            'print_edition_id' => $edition->id,
            'unit_print_cost' => $line['print_cost'],
            'format_name' => $line['format'],
            'quantity' => $quantity,
            'unit_price' => $line['unit_price'],
            'total_price' => $subtotal,
            'author_payout_amount' => $authorTotal,
            'platform_fee_amount' => round($subtotal - $authorTotal - $affiliateTotal, 2),
            'payout_status' => 'pending',
            'discount_amount' => round($line['discount_per_copy'] * $quantity, 2),
            'affiliate_user_id' => $line['affiliate']?->user_id,
            'affiliate_amount' => $affiliateTotal,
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
    }

    /** A valid affiliate for this sale: not the buyer, not the author, and the author offers a cut. */
    private function affiliate(?string $code, User $buyer, PrintEdition $edition): ?PrintAffiliate
    {
        if (! $code || $edition->affiliate_percent <= 0) {
            return null;
        }
        $affiliate = PrintAffiliate::where('code', strtoupper(trim($code)))->first();

        return $affiliate && $affiliate->user_id !== $buyer->id && $affiliate->user_id !== $edition->user_id ? $affiliate : null;
    }

    /** The payment is confirmed. Safe to call more than once; messages go out the first time only. */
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
            $order->update(['status' => 'paid', 'paid_at' => now()]);
            if ($code = $order->print_meta['discount']['code'] ?? null) {
                PrintDiscount::where('code', $code)->increment('used_count');
            }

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
            $order = $order->fresh(['items.book', 'user', 'deliveryAddress']);
            $this->email($order);
            $this->push($order->user, 'Paperback order confirmed', 'We\'ve received your payment for order ' . $order->tracking_number . '. '
                . ($order->ships_from && $order->ships_from->isFuture() ? 'It will be printed when the book is released on ' . $order->ships_from->format('j M Y') . '.' : 'It\'s now waiting at our printing hub.'), $order);
            if (! $order->print_kind) {
                foreach ($order->items as $item) {
                    $this->push($item->author, 'You sold a paperback', 'Someone ordered ' . $item->quantity . ' ' . ($item->quantity === 1 ? 'copy' : 'copies') . ' of "'
                        . ($item->book?->title ?? 'your book') . '". Your share of ' . $this->money($item->author_payout_amount) . ' reaches your wallet once it is delivered.', $order);
                }
            }
        }
    }

    /** The hub starts printing a paid order. A pre-order waits for its release date. */
    public function startPrinting(Order $order): ?string
    {
        $fresh = $order->fresh();
        if ($fresh && $fresh->status === 'paid' && $fresh->ships_from && $fresh->ships_from->isFuture()) {
            return 'This is a pre-order. It can be printed from ' . $fresh->ships_from->format('j M Y') . ', the book\'s release date.';
        }

        return $this->step($order, ['paid'], 'Only paid orders that are waiting at the hub can be started.', function (Order $order) {
            $order->update(['status' => 'processing']);
            $this->tell($order, 'processing');
            $this->push($order->user, 'Your paperback is being printed', 'Order ' . $order->tracking_number . ' is now at the printing press.', $order);
        });
    }

    /** What the hub checks before an order is packed, keyed by check. */
    public static function checks(): array
    {
        return config('print.qc_checks');
    }

    /**
     * The hub's quality check. Passing needs every check ticked and a photo of the packed copies, and marks the
     * order packed and ready to ship. Failing records what was wrong; the copies are reprinted and checked again.
     *
     * @param array<string, bool> $ticked
     */
    public function qualityCheck(Order $order, bool $passed, array $ticked, ?string $photoKey, ?string $note, ?int $by): ?string
    {
        $fresh = $order->fresh();
        if ($fresh && $fresh->shipped_at) {
            return 'This order has already shipped.';
        }
        $missing = array_keys(array_filter(self::checks(), fn ($label, $key) => empty($ticked[$key]), ARRAY_FILTER_USE_BOTH));
        if ($passed && $missing) {
            return 'Tick every check before passing this order. Still to check: ' . implode('; ', array_map(fn ($k) => self::checks()[$k], $missing)) . '.';
        }
        if ($passed && ! $photoKey) {
            return 'Add a photo of the checked copies, packed and labelled.';
        }
        if (! $passed && ! $note) {
            return 'Say what was wrong, so the reprint gets it right.';
        }

        return $this->step($order, ['processing'], 'Start printing this order before checking it.', function (Order $order) use ($passed, $ticked, $photoKey, $note, $by, $missing) {
            $meta = $order->print_meta ?? [];
            if ($passed) {
                $meta['qc'] = ['checks' => array_map(fn () => true, self::checks()), 'photo_key' => $photoKey, 'note' => $note, 'by' => $by, 'at' => now()->toIso8601String()];
                $order->update(['qc_passed_at' => now(), 'print_meta' => $meta]);

                return;
            }
            $meta['qc_log'] = array_merge($meta['qc_log'] ?? [], [['at' => now()->toIso8601String(), 'by' => $by, 'note' => $note, 'failed' => $missing]]);
            unset($meta['qc']);
            $order->update(['qc_passed_at' => null, 'print_meta' => $meta]);
        });
    }

    /**
     * Handed to the courier. Only after the quality check. The courier, tracking number and link are shown to the
     * reader (with an optional note).
     *
     * @param array{courier?:string|null, tracking?:string|null, tracking_url?:string|null, note?:string|null} $details
     */
    public function shipped(Order $order, array|string|null $details): ?string
    {
        $details = is_array($details) ? $details : ['note' => $details];
        $fresh = $order->fresh();
        if ($fresh && $fresh->status === 'processing' && ! $fresh->qc_passed_at) {
            return 'Check and pack this order before shipping it.';
        }
        $courier = trim((string) ($details['courier'] ?? '')) ?: null;
        $tracking = trim((string) ($details['tracking'] ?? '')) ?: null;
        $url = trim((string) ($details['tracking_url'] ?? '')) ?: null;
        $note = trim((string) ($details['note'] ?? '')) ?: null;
        $summary = implode(' · ', array_filter([$courier, $tracking ? 'tracking number ' . $tracking : null, $note])) ?: null;

        return $this->step($order, ['processing'], 'Start printing this order before marking it as shipped.', function (Order $order) use ($courier, $tracking, $url, $summary) {
            $meta = array_merge($order->print_meta ?? [], array_filter(['courier' => $courier, 'courier_tracking' => $tracking, 'tracking_url' => $url]));
            if ($order->shipped_at) {
                $order->update(['shipping_note' => $summary, 'print_meta' => $meta]);

                return;
            }
            $order->update(['shipped_at' => now(), 'shipping_note' => $summary, 'print_meta' => $meta]);
            $this->notify($order, 'Your paperback is on its way',
                'Good news: your SBA Reads paperback order ' . $order->tracking_number . " has left the printing hub.\n\n"
                . ($summary ? "Delivery details: {$summary}\n\n" : '')
                . ($url ? "Track it here: {$url}\n\n" : '')
                . 'It should arrive ' . $this->arrival($order) . '. You can follow it in My Orders.');
            $this->push($order->user, 'Your paperback is on its way', 'Order ' . $order->tracking_number . ' has left the printing hub' . ($courier ? ' with ' . $courier : '') . '.', $order);
        });
    }

    /** Delivered: the order is completed and the authors (and affiliates) are paid. */
    public function complete(Order $order): ?string
    {
        $fresh = $order->fresh();
        if ($fresh && $fresh->status === 'processing' && ! $fresh->shipped_at) {
            return 'Mark this order as shipped before marking it delivered.';
        }

        return $this->step($order, ['processing'], 'Only orders on their way can be marked as delivered.', function (Order $order) {
            $this->delivered($order);
            $order->update(['status' => 'completed', 'delivered_at' => $order->delivered_at ?? now()]);
            $this->tell($order, 'completed');
            $this->push($order->user, 'Your paperback was delivered', 'Order ' . $order->tracking_number . ' has been delivered. Enjoy your book!', $order);
        });
    }

    /** When the order should reach the reader: from payment (or the release date of a pre-order). */
    public static function dueBy(Order $order): ?CarbonInterface
    {
        if (! in_array($order->status, ['paid', 'processing', 'completed'], true)) {
            return null;
        }
        $start = ($order->paid_at ?? $order->created_at)->copy();
        if ($order->ships_from && $order->ships_from->greaterThan($start)) {
            $start = $order->ships_from->copy()->startOfDay();
        }

        return $order->delivery_state === config('print.delivery.lagos') ? $start->addHours(72) : $start->addWeekdays(7);
    }

    /** Paid orders not yet delivered that have passed the promised delivery time. */
    public static function late(?CarbonInterface $now = null): \Illuminate\Support\Collection
    {
        $now ??= now();

        return Order::where('channel', self::CHANNEL)->whereIn('status', ['paid', 'processing'])->get()
            ->filter(fn (Order $o) => ($due = self::dueBy($o)) && $due->lessThan($now))->values();
    }

    /**
     * Cancels an order. A paid one is refunded in full through Paystack first (unless $refund is false because
     * it was already refunded another way); if Paystack refuses, nothing changes. Authors' and affiliates' credits
     * from a delivered order are taken back.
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
            $this->push($order->user, 'Paperback order refunded', 'Order ' . $order->tracking_number . ' was cancelled and ' . $this->money($order->total_amount) . ' refunded.', $order);
            if (! $order->print_kind) {
                $this->tellAuthors($order, $reason);
            }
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

    /**
     * An in-app notification, and a phone notification when the person has the app. Tapping it opens the order.
     * Never throws: a failed notification must not undo a hub step.
     */
    private function push(?User $user, string $title, string $body, Order $order): void
    {
        if (! $user) {
            return;
        }
        try {
            $data = ['type' => 'print_order', 'order_id' => $order->id, 'tracking_number' => $order->tracking_number];
            Notification::create([
                'id' => (string) Str::uuid(), 'user_id' => $user->id, 'title' => $title, 'message' => $body, 'channels' => ['in-app', 'push'],
                'notifiable_type' => 'order', 'notifiable_id' => $order->id, 'status' => 'sent', 'sent_at' => now(), 'type' => 'individual', 'data' => $data,
            ]);
            if ($user->device_token) {
                Http::timeout(10)->acceptJson()->post('https://exp.host/--/api/v2/push/send', [
                    'to' => $user->device_token, 'title' => $title, 'body' => $body, 'data' => $data, 'sound' => 'default',
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Paperback notification failed: ' . $e->getMessage(), ['order' => $order->id, 'user' => $user->id]);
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

    /** Delivered: each author's share (and any affiliate's cut) goes into their naira wallet, once. */
    public function delivered(Order $order): void
    {
        $credited = [];
        DB::transaction(function () use ($order, &$credited) {
            foreach ($order->items()->whereNotNull('print_edition_id')->with('book')->lockForUpdate()->get() as $item) {
                $title = $item->book?->title ?? 'your book';
                $copies = $item->quantity > 1 ? " ({$item->quantity} copies)" : '';
                if ($this->credit('pod_' . $item->id, $item->author_id, (float) $item->author_payout_amount, 'Paperback sale: ' . $title . $copies, $order, $item)) {
                    $credited[] = [$item->author_id, 'Paperback delivered: you\'ve been paid', $this->money($item->author_payout_amount) . ' for "' . $title . '"' . $copies . ' is in your wallet.'];
                }
                if ($item->affiliate_user_id && $this->credit('pod_aff_' . $item->id, $item->affiliate_user_id, (float) $item->affiliate_amount, 'Paperback affiliate: ' . $title . $copies, $order, $item)) {
                    $credited[] = [$item->affiliate_user_id, 'You earned an affiliate reward', $this->money($item->affiliate_amount) . ' for a paperback of "' . $title . '" you shared is in your wallet.'];
                }
                $item->update(['payout_status' => 'completed']);
            }
            $order->update(['payout_status' => 'completed']);
        });
        foreach ($credited as [$userId, $title, $body]) {
            $this->push(User::find($userId), $title, $body, $order);
        }
    }

    private function credit(string $reference, ?int $userId, float $amount, string $description, Order $order, OrderItem $item): bool
    {
        if (! $userId || $amount <= 0 || Transaction::where('reference', $reference)->exists()) {
            return false;
        }
        Transaction::create([
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'reference' => $reference,
            'status' => 'succeeded',
            'currency' => 'NGN',
            'amount' => $amount,
            'payment_provider' => 'app',
            'description' => $description,
            'type' => 'payout',
            'direction' => 'credit',
            'purpose_type' => 'order',
            'purpose_id' => $order->id,
            'meta_data' => ['channel' => self::CHANNEL, 'order_item_id' => $item->id],
        ]);

        return true;
    }

    /** A delivered order was cancelled (for example refunded): the authors' and affiliates' credits are taken back. */
    public function reverse(Order $order): void
    {
        $ids = $order->items()->whereNotNull('print_edition_id')->pluck('id');
        $refs = $ids->map(fn ($id) => 'pod_' . $id)->merge($ids->map(fn ($id) => 'pod_aff_' . $id));
        Transaction::whereIn('reference', $refs)->where('status', 'succeeded')
            ->get()->each(fn (Transaction $t) => $t->update(['status' => 'refunded']));
        Log::info('Paperback order cancelled after delivery; credits taken back', ['order' => $order->id]);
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
