<?php

namespace App\Http\Controllers\Bookstore;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\BookstoreFormat;
use App\Models\Order;
use App\Services\Bookstore\BookstoreException;
use App\Services\Bookstore\BookstoreService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Staff management of the SBA Reads Bookstore: its books, editions, prices, stock and covers. */
class AdminBookstoreController extends Controller
{
    public function __construct(private BookstoreService $bookstore)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = Book::bookstore()->with('bookstoreFormats');

        if ($request->filled('search')) {
            $term = '%' . mb_strtolower(trim((string) $request->input('search'))) . '%';
            $query->where(fn ($q) => $q->whereRaw('LOWER(books.title) LIKE ?', [$term])->orWhereRaw('LOWER(books.display_author) LIKE ?', [$term]));
        }
        match ($request->input('filter')) {
            'hidden' => $query->where('books.archived', true),
            'visible' => $query->where('books.archived', false),
            'no_cover' => $query->where(fn ($q) => $q->whereNull('books.cover_image')->orWhereRaw("(books.cover_image::jsonb ->> 'public_url') IS NULL")),
            'out_of_stock' => $query->whereDoesntHave('bookstoreFormats', fn ($f) => $f->whereColumn('stock_quantity', '>', 'stock_reserved')),
            'low_stock' => $query->whereHas('bookstoreFormats', fn ($f) => $f->whereRaw('stock_quantity - stock_reserved between 1 and 3')),
            default => null,
        };
        $page = $query->orderBy('books.title')->paginate(min(100, max(1, $request->integer('items_per_page', 50))));

        $stats = Book::bookstore()->selectRaw('count(*) as books, count(*) filter (where books.archived) as hidden')->first();

        return $this->success([
            'books' => $page->getCollection()->map(fn (Book $b) => $this->bookstore->present($b, true))->values(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'stats' => [
                'books' => (int) $stats->books,
                'hidden' => (int) $stats->hidden,
                'copies' => (int) BookstoreFormat::sum('stock_quantity'),
                'awaiting_payment' => (int) BookstoreFormat::sum('stock_reserved'),
            ],
            'categories' => $this->bookstore->categories(),
            'pickup' => [
                'ng' => $this->bookstore->pickupAddress(BookstoreService::NIGERIA),
                'intl' => $this->bookstore->pickupAddress(BookstoreService::INTERNATIONAL),
            ],
        ]);
    }

    /** Pickup addresses: Lagos for naira orders, and the US location for dollar orders (empty = no pickup there). */
    public function settings(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'pickup_ng' => 'required|string|min:10|max:300',
            'pickup_intl' => 'nullable|string|max:300',
        ], ['pickup_ng.required' => 'Enter the Lagos pickup address.', 'pickup_ng.min' => 'Enter the full Lagos pickup address.']);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        \App\Models\AppSetting::set('bookstore_pickup_ng', trim($request->input('pickup_ng')));
        \App\Models\AppSetting::set('bookstore_pickup_intl', trim((string) $request->input('pickup_intl')) ?: null);

        return $this->success(['pickup' => [
            'ng' => $this->bookstore->pickupAddress(BookstoreService::NIGERIA),
            'intl' => $this->bookstore->pickupAddress(BookstoreService::INTERNATIONAL),
        ]], 'Pickup addresses saved.');
    }

    public function show(int $id): JsonResponse
    {
        $book = Book::bookstore()->with('bookstoreFormats')->find($id);

        return $book ? $this->success(['book' => $this->bookstore->present($book, true)]) : $this->error('Bookstore book not found.', 404);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->saveFrom($request, null);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $book = Book::bookstore()->find($id);

        return $book ? $this->saveFrom($request, $book) : $this->error('Bookstore book not found.', 404);
    }

    /** Removes a book from the bookstore. Books that have been ordered are hidden instead, so orders keep them. */
    public function destroy(int $id): JsonResponse
    {
        $book = Book::bookstore()->find($id);
        if (! $book) {
            return $this->error('Bookstore book not found.', 404);
        }
        if (\App\Models\OrderItem::where('book_id', $book->id)->exists()) {
            $book->update(['archived' => true]);

            return $this->success(['hidden' => true], 'This book has orders, so it was hidden instead of deleted.');
        }
        $book->delete();

        return $this->success(['deleted' => true], 'Book removed from the bookstore.');
    }

    /** Quick changes from the list: visibility, or one edition's stock. */
    public function quick(Request $request, int $id): JsonResponse
    {
        $book = Book::bookstore()->with('bookstoreFormats')->find($id);
        if (! $book) {
            return $this->error('Bookstore book not found.', 404);
        }
        $v = Validator::make($request->all(), [
            'visible' => 'sometimes|boolean',
            'format_id' => 'required_with:stock_quantity|integer',
            'stock_quantity' => 'sometimes|integer|min:0|max:100000',
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        if ($request->has('visible')) {
            $book->update(['archived' => ! $request->boolean('visible')]);
        }
        if ($request->has('stock_quantity')) {
            $format = $book->bookstoreFormats->firstWhere('id', $request->integer('format_id'));
            if (! $format) {
                return $this->error('That edition is not on this book.', 422);
            }
            $format->update(['stock_quantity' => $request->integer('stock_quantity')]);
        }

        return $this->success(['book' => $this->bookstore->present($book->fresh('bookstoreFormats'), true)], 'Saved');
    }

    /** Imports the bookstore sheet (CSV). preview=1 shows what would happen without saving. */
    public function import(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'file' => 'required|file|max:10240',
            'default_stock' => 'nullable|integer|min:0|max:10000',
            'preview' => 'nullable|boolean',
            'offset' => 'nullable|integer|min:0',
            'limit' => 'nullable|integer|min:1|max:200',
        ], ['file.required' => 'Choose the bookstore CSV file.']);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }

        $rows = $this->readCsv($request->file('file')->getRealPath());
        if ($rows === null) {
            return $this->error('That file is not a CSV with a header row. Save the sheet as CSV (UTF-8) and try again.', 422);
        }
        $missing = array_diff(['title', 'price_ngn'], array_keys(array_change_key_case($rows[0] ?? [], CASE_LOWER)));
        if ($missing) {
            return $this->error('The sheet needs these columns: ' . implode(', ', $missing) . '.', 422);
        }

        // The admin page sends big sheets in batches (offset/limit); allow extra time in case a batch is slow.
        @set_time_limit(180);
        $report = $this->bookstore->import(
            $rows,
            $request->integer('default_stock', 0),
            $request->boolean('preview'),
            $request->integer('offset', 0),
            $request->filled('limit') ? $request->integer('limit') : null,
        );
        $done = $report['next_offset'] === null;

        return $this->success($report, $request->boolean('preview')
            ? ($done ? 'Preview ready. Nothing has been saved yet.' : 'Previewing…')
            : ($done ? 'Import finished.' : 'Importing…'));
    }

    /** Uploads cover images; each goes on the book whose sheet named that file. */
    public function covers(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'covers' => 'required|array|min:1|max:20',
            'covers.*' => 'file|mimes:jpg,jpeg,png,webp,avif|max:8192',
        ], ['covers.*.mimes' => 'Covers must be JPG, PNG, WebP or AVIF images.', 'covers.*.max' => 'Each cover must be under 8 MB.']);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        try {
            return $this->success($this->bookstore->attachCovers($request->file('covers')));
        } catch (BookstoreException $e) {
            return $this->error($e->getMessage(), 502);
        }
    }

    /** Recent bookstore orders, for the shop team. */
    public function orders(Request $request): JsonResponse
    {
        $orders = Order::where('channel', 'bookstore')->with(['items.book:id,title', 'user:id,name,email', 'deliveryAddress:id,address'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->latest()->paginate(min(100, $request->integer('items_per_page', 30)));

        return $this->success([
            'orders' => $orders->getCollection()->map(fn (Order $o) => [
                'id' => $o->id, 'tracking_number' => $o->tracking_number, 'status' => $o->status, 'created_at' => $o->created_at,
                'total' => (float) $o->total_amount, 'currency' => $o->currency, 'delivery_type' => $o->delivery_type,
                'address' => $o->deliveryAddress?->address, 'state' => $o->delivery_state, 'country' => $o->delivery_country,
                'contact_name' => $o->contact_name, 'contact_phone' => $o->contact_phone,
                'buyer' => $o->user ? ['name' => $o->user->name, 'email' => $o->user->email] : null,
                'items' => $o->items->map(fn ($i) => ['title' => $i->book?->title, 'format' => $i->format_name, 'quantity' => $i->quantity, 'total' => (float) $i->total_price])->values(),
            ])->values(),
            'current_page' => $orders->currentPage(),
            'last_page' => $orders->lastPage(),
        ]);
    }

    private function saveFrom(Request $request, ?Book $book): JsonResponse
    {
        // Forms send formats as JSON (with a cover file alongside), or as a normal array.
        $input = $request->all();
        if (is_string($input['formats'] ?? null)) {
            $input['formats'] = json_decode($input['formats'], true) ?: [];
        }
        if (is_string($input['categories'] ?? null)) {
            $input['categories'] = array_map('trim', explode(',', $input['categories']));
        }
        $v = Validator::make($input, [
            'title' => 'required|string|max:255',
            'author' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:20000',
            'categories' => 'nullable|array|max:10',
            'categories.*' => 'string|max:50',
            'visible' => 'nullable|boolean',
            'cover' => 'nullable|file|mimes:jpg,jpeg,png,webp,avif|max:8192',
            'formats' => 'required|array|min:1|max:6',
            'formats.*.id' => 'nullable|integer',
            'formats.*.name' => 'required|string|max:40|distinct',
            'formats.*.price_ngn' => 'required|numeric|min:100|max:10000000',
            'formats.*.price_usd' => 'nullable|numeric|min:1|max:100000',
            'formats.*.stock_quantity' => 'required|integer|min:0|max:100000',
        ], [
            'formats.required' => 'Add at least one edition (e.g. Paperback) with a price.',
            'formats.*.name.distinct' => 'Each edition needs a different name.',
            'formats.*.price_ngn.min' => 'The naira price must be at least ₦100.',
            'formats.*.price_ngn.required' => 'Every edition needs a naira price.',
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }

        try {
            $saved = $this->bookstore->save($book, $v->validated() + ['visible' => filter_var($input['visible'] ?? true, FILTER_VALIDATE_BOOLEAN)], $request->file('cover'));
        } catch (BookstoreException $e) {
            return $this->error($e->getMessage(), 502);
        }

        return $this->success(['book' => $this->bookstore->present($saved, true)], $book ? 'Book saved.' : 'Book added to the bookstore.', $book ? 200 : 201);
    }

    /** @return array<int, array<string, string>>|null */
    private function readCsv(string $path): ?array
    {
        return BookstoreService::readCsv($path);
    }
}
