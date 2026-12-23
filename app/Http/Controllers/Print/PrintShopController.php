<?php

namespace App\Http\Controllers\Print;

use App\Http\Controllers\Controller;
use App\Models\Book;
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
        $v = Validator::make($request->all(), [
            'edition_id' => 'required|integer',
            'quantity' => 'required|integer|min:1|max:' . config('print.max_copies'),
            'contact_name' => 'required|string|max:255',
            'contact_phone' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 ()-]{7,20}$/'],
            'address' => 'required|string|max:500',
            'city' => 'required|string|max:100',
            'state' => 'required|string|in:' . implode(',', config('print.delivery.states')),
        ], [
            'quantity.max' => 'You can order up to ' . config('print.max_copies') . ' copies at a time.',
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
}
