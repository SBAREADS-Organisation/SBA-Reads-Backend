<?php

namespace App\Http\Controllers\Order;

use App\Http\Controllers\Controller;
use App\Services\Orders\OrderService;
use App\Services\Stripe\StripeConnectService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use App\Http\Resources\Order\OrderResource;
use App\Models\Order;
use App\Mail\Order\OrderPlaced;
use App\Mail\Order\OrderPlacedAdmin;
use App\Mail\Order\OrderStatusUpdated;
use Illuminate\Support\Facades\Mail;

class OrderController extends Controller
{
    //
    use ApiResponse;

    protected OrderService $service;

    protected StripeConnectService $stripe;

    public function __construct(OrderService $service, StripeConnectService $stripe)
    {
        $this->service = $service;
        $this->stripe = $stripe;
    }

    public function index(Request $request)
    {
        try {
            $query = \App\Models\Order::query()
                ->with([
                    'items.book:id,title,cover_image,actual_price,discounted_price',
                    'user:id,name,email',
                    'deliveryAddress:id,address'
                ]);

            // Filter by status
            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            // Filter by date range
            if ($request->filled('from_date')) {
                $query->whereDate('created_at', '>=', $request->from_date);
            }
            if ($request->filled('to_date')) {
                $query->whereDate('created_at', '<=', $request->to_date);
            }

            // Search by book title or order number
            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('order_number', 'like', "%$search%")
                        ->orWhereHas('items.book', function ($b) use ($search) {
                            $b->where('title', 'like', "%$search%");
                        });
                });
            }

            // Sort
            if ($request->filled('sort_by')) {
                $query->orderBy($request->sort_by, $request->get('order', 'desc'));
            } else {
                $query->orderBy('created_at', 'desc');
            }

            $orders = $query->paginate($request->get('per_page', 15));

            if ($orders->isEmpty()) {
                return $this->success([], 'No orders found for the specified criteria');
            }

            return $this->success(OrderResource::collection($orders), 'All orders retrieved');
        } catch (\Throwable $th) {
            return $this->error('An error occurred while fetching all orders. Try again!', 500, null);
        }
    }

    /**
     * Get all orders for the logged-in user with advanced search and filter options.
     */
    public function userOrders(Request $request)
    {
        try {
            $query = $request->user()->orders()->with(['items.book:id,title,cover_image,actual_price,discounted_price', 'deliveryAddress:id,address', 'items.book.author:id,name,profile_picture']);

            // Filter by status
            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            // Filter by date range
            if ($request->filled('from_date')) {
                $query->whereDate('created_at', '>=', $request->from_date);
            }
            if ($request->filled('to_date')) {
                $query->whereDate('created_at', '<=', $request->to_date);
            }

            // Search by book title or order number
            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('order_number', 'like', "%$search%")
                        ->orWhereHas('items.book', function ($b) use ($search) {
                            $b->where('title', 'like', "%$search%");
                        });
                });
            }

            // Sort
            if ($request->filled('sort_by')) {
                $query->orderBy($request->sort_by, $request->get('order', 'desc'));
            } else {
                $query->orderBy('created_at', 'desc');
            }

            // Pagination
            $orders = $query->paginate($request->get('per_page', 15));

            if ($orders->isEmpty()) {
                return $this->success([], 'No orders found for the specified criteria');
            }

            return $this->success(OrderResource::collection($orders), 'User orders retrieved successfully');
        } catch (\Throwable $th) {
            return $this->error('An error occurred while fetching user orders. Try again!' . $th->getMessage(), 500, null);
        }
    }

    public function store(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'books'              => 'required|array|min:1',
                'books.*.book_id'    => 'required|exists:books,id',
                'books.*.quantity'   => 'required|integer|min:1',
                'delivery_type'      => 'sometimes|string|in:delivery,pickup',
                'delivery_address'   => 'required_if:delivery_type,delivery|nullable|string|max:500',
                'delivery_state'     => 'required_if:delivery_type,delivery|nullable|string|max:100',
                'delivery_country'   => 'required_if:delivery_type,delivery|nullable|string|max:100',
                'contact_name'       => 'required|string|max:255',
                'contact_phone'      => 'required|string|max:20',
                'currency'           => 'required|string|size:3|in:USD,EUR,GBP,CAD,AUD,NGN,GHS,KES,ZAR',
            ], [
                'books.required'                   => 'Please add at least one book to your order.',
                'books.min'                        => 'Please add at least one book to your order.',
                'books.*.book_id.required'         => 'One or more books in your order are invalid.',
                'books.*.book_id.exists'           => 'One or more books in your order could not be found.',
                'books.*.quantity.required'        => 'Please specify a quantity for each book.',
                'books.*.quantity.integer'         => 'The quantity must be a whole number.',
                'books.*.quantity.min'             => 'The quantity must be at least 1.',
                'delivery_type.in'                 => 'Delivery type must be either "delivery" or "pickup".',
                'delivery_address.required_if'     => 'Please enter your delivery address.',
                'delivery_address.max'             => 'Delivery address is too long (max 500 characters).',
                'delivery_state.required_if'       => 'Please enter your delivery state.',
                'delivery_country.required_if'     => 'Please enter your delivery country.',
                'contact_name.required'            => 'Please enter a contact name.',
                'contact_phone.required'           => 'Please enter a contact phone number.',
                'currency.required'                => 'Please select a currency.',
                'currency.size'                    => 'Currency must be a 3-letter code (e.g. NGN, USD).',
                'currency.in'                      => 'The selected currency is not supported.',
            ]);

            if ($validator->fails()) {
                return $this->error(
                    'Please review your order details and try again.',
                    400,
                    $validator->errors()
                );
            }

            $response = $this->service->create($request->user(), $request);

            // Send order confirmation emails to buyer and admin
            try {
                $responseData = json_decode($response->getContent(), true);
                if (isset($responseData['data']['order'])) {
                    $order = Order::with(['items.book', 'user'])->find($responseData['data']['order']['id']);
                    if ($order) {
                        Mail::to($request->user()->email)
                            ->send(new OrderPlaced($order, $request->user()->name ?? 'Customer'));

                        Mail::to('admin@sbareads.com')
                            ->send(new OrderPlacedAdmin($order));
                    }
                }
            } catch (\Throwable $e) {
                Log::error('Order confirmation email failed: ' . $e->getMessage());
            }

            return $response;
        } catch (\Throwable $th) {
            $message = $th->getMessage() ?? 'An error occurred while placing order.';
            return $this->error($message, 500, null);
        }
    }

    public function show(Request $request, $id)
    {
        try {
            // dd($request->user()->orders());
            $order = $request->user()->orders()->with(['items.book' => fn ($q) => $q->without(['author', 'authors']), 'transaction', 'deliveryAddress'])->find($id);
            if (! $order) {
                return $this->error('Not Found', 404);
            }

            if (in_array($order->status, ['pending', 'processing'])) {
                if ($order->transaction->payment_provider === 'paystack') {
                    // For Paystack, the authorization URL is stored in payment_client_secret
                    $order->authorization_url = $order->transaction->payment_client_secret;
                } else {
                    // For Stripe, retrieve the client secret
                    $paymentIntent = $this->stripe->retrievePaymentIntent($order->transaction->payment_intent_id);
                    $order->client_secret = $paymentIntent->client_secret ?? null;
                }
            }

            return $this->success($order, 'Order detail');
        } catch (\Throwable $th) {
            // throw $th;
            $message = $th->getMessage() ?? 'An error occured while retrieving orders';

            return $this->error($message, 500, null);
        }
    }

    public function track(Request $request, $tracking_number)
    {
        try {
            $order = $this->service->trackOrder($request->user(), $tracking_number);

            if (! $order /* || $order->isEmpty() */) {
                return $this->error('Resource not found.', 404);
            }

            return $this->success($order, 'Tracking information retrieved successfully.');
        } catch (\Throwable $th) {
            $message = $th->getMessage() ?: 'An error occurred while tracking your order. Please try again.';

            return $this->error($message, 500, null);
        }
    }

    /**
     * Update the status of an order.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateStatus(Request $request, $id)
    {
        $isAdmin = $request->user()->hasRole(['admin', 'superadmin']);

        $allowedStatuses = $isAdmin
            ? 'required|string|in:pending,processing,paid,delivered,completed,declined,cancelled'
            : 'required|string|in:completed,declined,cancelled,processing';

        $validator = Validator::make($request->all(), [
            'status' => $allowedStatuses,
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', 400, $validator->errors());
        }

        // Orders only store pending, paid, processing, completed and cancelled: "delivered" is completed and
        // "declined" is cancelled (saving them as they are breaks the database's check).
        $request->merge(['status' => ['delivered' => 'completed', 'declined' => 'cancelled'][$request->status] ?? $request->status]);

        try {
            $order = $isAdmin
                ? Order::where('tracking_number', $id)->first()
                : $request->user()->orders()->where('tracking_number', $id)->first();

            if (! $order) {
                return $this->error('Order not found', 404);
            }

            // Non-admins can only update their own orders
            if (! $isAdmin && $order->user_id !== $request->user()->id) {
                return $this->error('You do not have permission to update this order status.', 403);
            }

            // prevent status reupdates for orders already in the requested status
            if ($order->status === $request->status) {
                return $this->error('Order is already in the requested status.', 400);
            }

            // Non-admins: prevent updates on completed/cancelled orders and enforce 'completed' flow
            if (! $isAdmin) {
                if (in_array($order->status, ['completed', 'cancelled'])) {
                    return $this->error('Order status cannot be updated as it has been completed or cancelled.', 400);
                }
                if ($request->status === 'completed' && $order->status !== 'processing') {
                    return $this->error('Order can only be marked as completed if it is in processing status.', 400);
                }
            }

            // Bookstore orders keep stock per edition, and payment already turned held copies into sales.
            if ($order->isBookstore()) {
                app(\App\Services\Bookstore\BookstoreService::class)->statusChanged($order, $order->status, $request->status);
            }

            // A reader can cancel a paperback order before paying, or confirm it arrived; the hub does the rest.
            if ($order->isPrint() && ! $isAdmin) {
                $allowed = ($order->status === 'pending' && $request->status === 'cancelled')
                    || ($order->status === 'processing' && $request->status === 'completed');
                if (! $allowed) {
                    return $this->error($order->status === 'pending'
                        ? 'You can cancel this order, or pay for it.'
                        : 'This order is with the printing team. Please contact support to change it.', 400);
                }
            }

            // Paperbacks are printed to order (no stock). Delivered pays the author. Cancelling a paid order refunds the
            // reader through Paystack (and takes back any author credit); if Paystack refuses, nothing changes.
            if ($order->isPrint()) {
                $prints = app(\App\Services\Print\PrintOrders::class);
                if ($request->status === 'cancelled' && in_array($order->status, ['paid', 'processing', 'completed'], true)) {
                    if ($problem = $prints->cancel($order, $request->input('reason') ?: 'Cancelled by SBA Reads')) {
                        return $this->error($problem, 422);
                    }

                    return $this->success($order->fresh(), 'Order cancelled and refunded through Paystack.');
                }
                if ($request->status === 'completed') {
                    $prints->delivered($order);
                    $order->delivered_at = $order->delivered_at ?? now();
                }
            }

            // Release reserved stock on cancellation
            if ($request->status === 'cancelled' && ! $order->isBookstore() && ! $order->isPrint()) {
                $order->items->each(function ($item) {
                    if ($item->book) {
                        $release = min($item->quantity, $item->book->stock_reserved ?? 0);
                        if ($release > 0) {
                            $item->book->decrement('stock_reserved', $release);
                        }
                    }
                });
            }

            // On completion: deduct from stock permanently (reserved â†’ sold)
            if (($request->status === 'completed' || $request->status === 'delivered') && ! $order->isBookstore() && ! $order->isPrint()) {
                $order->items->each(function ($item) {
                    if ($item->book) {
                        $qty = $item->quantity;
                        $item->book->decrement('stock_reserved', min($qty, $item->book->stock_reserved ?? 0));
                        $item->book->decrement('stock_quantity', min($qty, $item->book->stock_quantity ?? 0));
                    }
                });
            }

            if ($request->status === 'completed') {
                // set the analytics for the book
                $order->items->each(function ($item) {
                    // $item->book->increment('purchases');
                    // $item->book->increment('reads');
                    // Update the purchase count for the book in the analytics
                    $bookAnalytics = \App\Models\BookMetaDataAnalytics::firstOrCreate(
                        ['book_id' => $item->book->id],
                        ['purchases' => 0, 'views' => 0, 'downloads' => 0, 'favourites' => 0, 'bookmarks' => 0, 'reads' => 0, 'shares' => 0, 'likes' => 0]
                    );
                    $bookAnalytics->increment('purchases', 1);
                    $bookAnalytics->save();
                    $bookAnalytics->refresh(); // Refresh the model to get the updated values
                });

                // Update the transaction of type 'purchase' and purpose_id '$order->id', purpose_type 'order', status to 'succeeded'
                $transaction = \App\Models\Transaction::where('purpose_id', $order->id)
                    ->where('purpose_type', 'order')
                    ->where('type', 'purchase')
                    ->first();
                if ($transaction) {
                    $transaction->update(['status' => 'succeeded']);
                    // Optionally, you can also set the available_at date to now or added days for payout to be available
                    // $transaction->available_at = now();
                    $transaction->save();
                }
                // Update all the transactions of type 'earning' and purpose_id '$order->id', purpose_type 'order', status to 'available'
                $earnings = \App\Models\Transaction::where('purpose_id', $order->id)
                    ->where('purpose_type', 'order')
                    ->where('type', 'earning')
                    ->get();
                foreach ($earnings as $earning) {
                    $earning->update(['status' => 'available']);
                    // Optionally, you can also set the available_at date to now or added days for payout to be available
                    // $earning->available_at = now();
                    $earning->save();
                }
            }

            $order->status = $request->status;
            $order->save();

            // Send status update email to customer
            try {
                $customer = $order->user;
                if ($customer) {
                    Mail::to($customer->email)
                        ->send(new OrderStatusUpdated($order, $customer->name ?? 'Customer', $request->status));
                }
            } catch (\Throwable $e) {
                Log::error('Order status email failed: ' . $e->getMessage());
            }

            return $this->success($order, 'Order status updated successfully');
        } catch (\Throwable $th) {
            return $this->error('An error occurred while updating order status.', 500, null);
        }
    }
}
