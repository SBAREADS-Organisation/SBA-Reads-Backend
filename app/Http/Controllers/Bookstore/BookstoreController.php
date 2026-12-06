<?php

namespace App\Http\Controllers\Bookstore;

use App\Http\Controllers\Controller;
use App\Mail\Order\OrderPlaced;
use App\Mail\Order\OrderPlacedAdmin;
use App\Models\Book;
use App\Models\Order;
use App\Services\Bookstore\BookstoreException;
use App\Services\Bookstore\BookstoreService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

/** The SBA Reads Bookstore on the website: printed books to browse and order. */
class BookstoreController extends Controller
{
    public function __construct(private BookstoreService $bookstore)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $region = BookstoreService::region($request->input('region'));
        $query = $this->bookstore->shelf($region);

        if ($request->filled('search')) {
            $term = '%' . mb_strtolower(trim((string) $request->input('search'))) . '%';
            $query->where(fn ($q) => $q->whereRaw('LOWER(books.title) LIKE ?', [$term])->orWhereRaw('LOWER(books.display_author) LIKE ?', [$term]));
        }
        if ($request->filled('category')) {
            $query->whereJsonContains('books.genres', (string) $request->input('category'));
        }
        match ($request->input('sort')) {
            'price_low' => $query->orderBy(\App\Models\BookstoreFormat::selectRaw($region === BookstoreService::INTERNATIONAL ? 'min(price_usd)' : 'min(price_ngn)')->whereColumn('book_id', 'books.id')),
            'price_high' => $query->orderByDesc(\App\Models\BookstoreFormat::selectRaw($region === BookstoreService::INTERNATIONAL ? 'min(price_usd)' : 'min(price_ngn)')->whereColumn('book_id', 'books.id')),
            'title' => $query->orderBy('books.title'),
            default => $query->orderByDesc('books.created_at')->orderBy('books.title'),
        };

        $page = $query->paginate(min(60, max(1, $request->integer('items_per_page', 24))));

        return $this->success([
            'books' => $page->getCollection()->map(fn (Book $b) => $this->bookstore->present($b, false, $region))->values(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }

    public function show(Request $request, string $book): JsonResponse
    {
        $region = BookstoreService::region($request->input('region'));
        $found = $this->bookstore->shelf($region)->where(fn ($q) => ctype_digit($book) ? $q->where('books.id', (int) $book) : $q->where('books.slug', $book))->first();
        if (! $found) {
            return $this->error('This book is not in the bookstore.', 404);
        }
        $more = $this->bookstore->shelf($region)->where('books.id', '!=', $found->id)
            ->where(fn ($q) => $found->display_author ? $q->where('books.display_author', $found->display_author) : $q->whereRaw('1 = 0'))
            ->limit(8)->get();

        return $this->success([
            'book' => $this->bookstore->present($found, false, $region),
            'more_by_author' => $more->map(fn (Book $b) => $this->bookstore->present($b, false, $region))->values(),
        ]);
    }

    /** Categories for the filters, and how pickup works. */
    public function info(Request $request): JsonResponse
    {
        $region = BookstoreService::region($request->input('region'));

        return $this->success([
            'region' => $region,
            'categories' => $this->bookstore->categories($region),
            'pickup_address' => $this->bookstore->pickupAddress($region),
        ]);
    }

    public function checkout(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'items' => 'required|array|min:1|max:50',
            'items.*.format_id' => 'required|integer',
            'items.*.quantity' => 'required|integer|min:1|max:' . config('bookstore.max_per_item'),
            'delivery_type' => 'required|in:delivery,pickup',
            'currency' => 'required|in:NGN,USD',
            'contact_name' => 'required|string|max:255',
            'contact_phone' => 'required|string|min:7|max:20',
            'delivery_address' => 'required_if:delivery_type,delivery|nullable|string|max:500',
            'delivery_state' => 'required_if:delivery_type,delivery|nullable|string|max:100',
            'delivery_country' => 'required_if:delivery_type,delivery|nullable|string|max:100',
        ], [
            'items.required' => 'Your cart is empty.',
            'contact_name.required' => 'Please enter the name for this order.',
            'contact_phone.required' => 'Please enter a phone number we can reach you on.',
            'delivery_address.required_if' => 'Please enter the delivery address.',
            'delivery_state.required_if' => 'Please enter the state or region.',
            'delivery_country.required_if' => 'Please enter the country.',
        ]);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422, $validator->errors());
        }

        try {
            $result = $this->bookstore->checkout($request->user(), $validator->validated());
        } catch (BookstoreException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $this->emailOrder($result['order'], $request->user());

        return $this->success([
            'order' => ['id' => $result['order']->id, 'tracking_number' => $result['order']->tracking_number, 'total' => (float) $result['order']->total_amount, 'currency' => $result['order']->currency],
            'authorization_url' => $result['authorization_url'],
        ], 'Order placed. Taking you to payment.', 201);
    }

    private function emailOrder(Order $order, $user): void
    {
        try {
            $order->load(['items.book', 'user']);
            Mail::to($user->email)->send(new OrderPlaced($order, $user->name ?? 'Customer'));
            Mail::to(config('services.admin_requests.notify_email', 'admin@sbareads.com'))->send(new OrderPlacedAdmin($order));
        } catch (\Throwable $e) {
            Log::warning('Bookstore order email failed: ' . $e->getMessage(), ['order' => $order->id]);
        }
    }
}
