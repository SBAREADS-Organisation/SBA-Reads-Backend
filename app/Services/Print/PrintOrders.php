<?php

namespace App\Services\Print;

use App\Mail\Order\OrderPlaced;
use App\Mail\Order\OrderPlacedAdmin;
use App\Models\Address;
use App\Models\Book;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintEdition;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Readers buying printed paperbacks.
 *
 *  checkout    the order (channel "print") remembers the price, print cost and the author's share per copy
 *              at that moment, then the reader pays with Paystack
 *  paid        the payment is confirmed; the reader and the team are emailed and the hub prints it
 *  completed   delivered: the author's share goes into their naira wallet (then the usual wallet hold)
 *  cancelled   after delivery, the author's credit is taken back
 *
 * Orders use the shared statuses: pending (awaiting payment), paid, processing (printing and on its way),
 * completed (delivered) and cancelled.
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
            if (! $order || ! in_array($order->status, ['pending', 'cancelled'], true)) {
                return false;
            }
            // Paystack must report at least what the order costs (a difference under ₦1 is rounding).
            if ($amountPaid !== null && $amountPaid < (float) $order->total_amount - 1) {
                \App\Services\Creators\CreatorAlerts::send('A paperback payment came in for less than the order total, so it was not accepted', [
                    'order' => $order->tracking_number, 'expected' => 'NGN ' . $order->total_amount, 'received' => 'NGN ' . $amountPaid,
                ]);

                return false;
            }
            if ($order->status === 'cancelled') {
                Log::warning('Paperback order paid after it was cancelled; it goes ahead', ['order' => $order->id]);
            }
            $order->update(['status' => 'paid']);

            return true;
        });

        if ($first) {
            $this->email($order->fresh(['items.book', 'user', 'deliveryAddress']));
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
