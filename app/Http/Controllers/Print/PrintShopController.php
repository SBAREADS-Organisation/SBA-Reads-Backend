<?php

namespace App\Http\Controllers\Print;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintAffiliate;
use App\Models\PrintEdition;
use App\Services\Print\PrintOrderException;
use App\Services\Print\PrintOrders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Readers: the paperback offered for a book, and ordering it. Hidden until print-on-demand is switched on. */
class PrintShopController extends Controller
{
    public function __construct(private PrintOrders $orders)
    {
    }

    private function closed(Request $request): ?JsonResponse
    {
        return config('print.enabled') || PrintController::isStaff($request->user('sanctum'))
            ? null
            : $this->error('Printed books are coming soon.', 404);
    }

    /** Public: book pages ask this to show a "Buy the paperback" option. */
    public function offer(Request $request, int $bookId): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $book = Book::find($bookId);
        $offer = $book ? $this->orders->offer($book) : null;

        return $offer ? $this->success(['paperback' => $offer]) : $this->error('This book has no paperback yet.', 404);
    }

    public function checkout(Request $request): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        // Schools, churches and other groups can order more copies, with an invoice in their name.
        $group = trim((string) $request->input('organisation')) !== '';
        $max = (int) config($group ? 'print.bulk_max_copies' : 'print.max_copies');
        $v = Validator::make($request->all(), [
            'edition_id' => 'required|integer',
            'quantity' => 'required|integer|min:1|max:' . $max,
            'organisation' => 'nullable|string|max:150',
            'discount_code' => 'nullable|string|max:40',
            'ref' => 'nullable|string|max:20',
            'contact_name' => 'required|string|max:255',
            'contact_phone' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 ()-]{7,20}$/'],
            'address' => 'required|string|max:500',
            'city' => 'required|string|max:100',
            'state' => 'required|string|in:' . implode(',', config('print.delivery.states')),
        ], [
            'quantity.max' => $group ? 'A group order can have up to ' . $max . ' copies. For more, contact SBA Reads.'
                : 'You can order up to ' . $max . ' copies at a time. Ordering for a school, church or other group? Add its name to order more.',
            'contact_name.required' => 'Please enter the name for this order.',
            'contact_phone.required' => 'Please enter a phone number the delivery rider can call.',
            'contact_phone.regex' => 'Please enter a valid phone number, for example 0801 234 5678.',
            'address.required' => 'Please enter the delivery address.',
            'city.required' => 'Please enter the town or city.',
            'state.required' => 'Choose the state for delivery.',
            'state.in' => 'Choose the state in Nigeria where the book should be delivered.',
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }

        try {
            $result = $this->orders->checkout($request->user(), $v->validated());
        } catch (PrintOrderException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success([
            'order' => ['id' => $result['order']->id, 'tracking_number' => $result['order']->tracking_number, 'total' => (float) $result['order']->total_amount, 'currency' => 'NGN'],
            'authorization_url' => $result['authorization_url'],
            'reference' => $result['reference'],
        ], 'Order placed. Taking you to payment.', 201);
    }

    /** Checks a discount code for a paperback and shows the new price of one copy. */
    public function discount(Request $request): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $v = Validator::make($request->all(), ['edition_id' => 'required|integer', 'code' => 'required|string|max:40'], ['code.required' => 'Enter a discount code.']);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        $edition = PrintEdition::where('status', PrintEdition::LIVE)->find($request->integer('edition_id'));
        if (! $edition || $edition->price === null) {
            return $this->error('This paperback is not on sale right now.', 404);
        }
        $applied = $this->orders->applyDiscount($edition, (string) $request->input('code'));
        if (is_string($applied)) {
            return $this->error($applied, 422);
        }

        return $this->success([
            'code' => $applied['code']->code,
            'percent' => $applied['code']->percent,
            'price' => $applied['price'],
            'saving' => $applied['saving'],
        ], 'Discount applied: you save ₦' . number_format($applied['saving'], 2) . ' on each copy.');
    }

    /** The signed-in person's affiliate code, for sharing paperback links that earn them part of the author's share. */
    public function affiliate(Request $request): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $affiliate = PrintAffiliate::for($request->user());
        $items = OrderItem::where('affiliate_user_id', $request->user()->id)->whereHas('order', fn ($q) => $q->whereIn('status', ['paid', 'processing', 'completed']))->with('order:id,status');

        return $this->success([
            'code' => $affiliate->code,
            'copies' => (int) (clone $items)->sum('quantity'),
            'earned' => round((float) (clone $items)->whereHas('order', fn ($q) => $q->where('status', 'completed'))->sum('affiliate_amount'), 2),
            'pending' => round((float) (clone $items)->whereHas('order', fn ($q) => $q->whereIn('status', ['paid', 'processing']))->sum('affiliate_amount'), 2),
        ]);
    }

    /**
     * An invoice (before payment) or receipt (after) for a paperback order: for schools, churches and companies
     * that need one for their records. Only the person who placed the order can see it.
     */
    public function invoice(Request $request, int $id): JsonResponse
    {
        $order = Order::where('channel', PrintOrders::CHANNEL)->where('user_id', $request->user()->id)
            ->with(['items.book:id,title', 'deliveryAddress', 'user:id,name,email', 'transaction'])->find($id);
        if (! $order) {
            return $this->error('Order not found.', 404);
        }
        $meta = $order->print_meta ?? [];
        $paid = in_array($order->status, ['paid', 'processing', 'completed'], true) || $order->refunded_at;
        $a = $order->deliveryAddress;

        return $this->success(['invoice' => [
            'kind' => $paid ? 'receipt' : 'invoice',
            'number' => $order->tracking_number,
            'date' => ($order->paid_at ?? $order->created_at)->toDateString(),
            'status' => $order->refunded_at ? 'refunded' : ($paid ? 'paid' : ($order->status === 'cancelled' ? 'cancelled' : 'unpaid')),
            'seller' => ['name' => 'SBA Reads', 'website' => 'www.sbareads.com', 'email' => 'support@sbareads.com'],
            'bill_to' => [
                'organisation' => $meta['organisation'] ?? null,
                'name' => $order->contact_name ?? $order->user?->name,
                'email' => $order->user?->email,
                'phone' => $order->contact_phone,
                'address' => trim(implode(', ', array_filter([$a?->address, $a?->city, $order->delivery_state, 'Nigeria']))),
            ],
            'lines' => $order->items->map(fn ($i) => [
                'description' => ($i->book?->title ?? 'Book') . ' (' . ($i->format_name ?: 'Paperback') . ')',
                'quantity' => (int) $i->quantity,
                'unit_price' => round((float) $i->unit_price + ($i->quantity ? (float) $i->discount_amount / $i->quantity : 0), 2),
                'discount' => (float) $i->discount_amount,
                'amount' => (float) $i->total_price,
            ])->values(),
            'discount_code' => $meta['discount']['code'] ?? null,
            'delivery' => ['fee' => (float) $order->shipping_cost, 'parcels' => (int) ($meta['parcels'] ?? 1), 'state' => $order->delivery_state],
            'card_fee' => (float) ($meta['card_fee'] ?? 0),
            'total' => (float) $order->total_amount,
            'currency' => 'NGN',
            'payment_reference' => $paid ? ($order->transaction?->payment_intent_id ?: $order->transaction?->reference) : null,
        ]]);
    }
}
