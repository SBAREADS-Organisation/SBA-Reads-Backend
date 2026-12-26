<?php

namespace App\Http\Controllers\Print;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\PrintEdition;
use App\Services\Print\PrintFileCheck;
use App\Services\Print\PrintPricing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * "Create paperback": an author makes a printed edition of one of their approved books.
 *
 *  1. choose the book and size          POST editions
 *  2. upload the inside pages (PDF)     POST editions/{id}/upload-url, then POST editions/{id}/files
 *  3. upload the cover (PDF)            the same, with kind=cover (checked against the spine for the page count)
 *  4. set the price (≥ the lowest)      POST editions/{id}/price
 *  5. accept the print terms and go on sale   POST editions/{id}/publish
 *
 * No approval step: the book itself was already approved on SBA Reads, and the hub checks every copy
 * before it ships. Hidden from authors until print-on-demand is switched on.
 */
class AuthorPrintController extends Controller
{
    private const MAX_UPLOAD_MB = 150;

    public function __construct(private PrintPricing $pricing, private PrintFileCheck $checker)
    {
    }

    private function closed(Request $request): ?JsonResponse
    {
        return config('print.enabled') || PrintController::isStaff($request->user())
            ? null
            : $this->error('Printed books are coming soon.', 404);
    }

    private function mine(Request $request, int $id): ?PrintEdition
    {
        return PrintEdition::with('book')->where('user_id', $request->user()->id)->find($id);
    }

    /** Books this author owns: as the main author, or linked as an author (the way My Books finds them). */
    private function ownBooks(Request $request)
    {
        $userId = $request->user()->id;

        return Book::where(fn ($q) => $q->where('author_id', $userId)
            ->orWhereHas('authors', fn ($a) => $a->where('users.id', $userId)));
    }

    /** The author's own books that can have a paperback: approved, not already printed. */
    private function eligibleBooks(Request $request)
    {
        return $this->ownBooks($request)
            ->whereIn('status', ['approved', 'published'])
            ->where('archived', false)
            ->whereNotIn('id', PrintEdition::select('book_id'))
            ->orderBy('title')
            ->get(['id', 'title', 'cover_image']);
    }

    public function index(Request $request): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $editions = PrintEdition::with('book')->where('user_id', $request->user()->id)->latest()->get();

        return $this->success([
            'editions' => $editions->map(fn ($e) => $this->present($e))->values(),
            'books' => $this->eligibleBooks($request)->map(fn ($b) => ['id' => $b->id, 'title' => $b->title, 'cover' => $b->cover_image['public_url'] ?? null])->values(),
            'ready' => $this->pricing->configured(),
        ] + $this->limits());
    }

    /** What the author's paperback pages need to know: ISBN service, limits and where we deliver. */
    private function limits(): array
    {
        return [
            'isbn_service' => self::isbnServiceOn(),
            'affiliate_max_percent' => (int) config('print.affiliate_max_percent'),
            'discount_max_percent' => (int) config('print.discount_max_percent'),
            'author_max_copies' => (int) config('print.author_max_copies'),
            'states' => config('print.delivery.states'),
        ];
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $edition = $this->mine($request, $id);

        return $edition ? $this->success(['edition' => $this->present($edition)] + $this->limits()) : $this->error('Paperback not found.', 404);
    }

    public function store(Request $request): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $v = Validator::make($request->all(), [
            'book_id' => 'required|integer',
            'size' => 'required|in:' . implode(',', array_keys(config('print.sizes'))),
        ], ['size.in' => 'Choose one of the approved book sizes.']);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }

        $book = $this->ownBooks($request)->find($request->integer('book_id'));
        if (! $book) {
            return $this->error('Book not found.', 404);
        }
        if (! in_array($book->status, ['approved', 'published'], true) || $book->archived) {
            return $this->error('Only books that are approved and on sale on SBA Reads can be printed.', 422);
        }
        if (PrintEdition::where('book_id', $book->id)->exists()) {
            return $this->error('This book already has a paperback. Open it from your list to continue.', 409);
        }

        $edition = PrintEdition::create(['book_id' => $book->id, 'user_id' => $request->user()->id, 'size' => $request->input('size'), 'status' => PrintEdition::DRAFT]);

        return $this->success(['edition' => $this->present($edition->load('book'))], 'Paperback started. Next, upload the inside pages as a PDF.', 201);
    }

    /** Changing the size means both files must be checked again. */
    public function update(Request $request, int $id): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $edition = $this->mine($request, $id);
        if (! $edition) {
            return $this->error('Paperback not found.', 404);
        }
        if ($edition->status === PrintEdition::LIVE) {
            return $this->error('Pause sales of this paperback before changing it.', 409);
        }
        $v = Validator::make($request->all(), ['size' => 'required|in:' . implode(',', array_keys(config('print.sizes')))]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        if ($edition->size !== $request->input('size')) {
            $edition->update(['size' => $request->input('size'), 'interior_check' => null, 'cover_check' => null, 'interior_key' => null, 'cover_key' => null, 'pages' => null]);
        }

        return $this->success(['edition' => $this->present($edition->fresh('book'))], 'Size changed. Upload files made for this size.');
    }

    public function uploadUrl(Request $request, int $id): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $edition = $this->mine($request, $id);
        if (! $edition) {
            return $this->error('Paperback not found.', 404);
        }
        if ($edition->status === PrintEdition::LIVE) {
            return $this->error('Pause sales of this paperback before changing its files.', 409);
        }
        $v = Validator::make($request->all(), [
            'kind' => 'required|in:interior,cover',
            'file_name' => 'required|string|max:200',
            'size' => 'required|integer|min:1',
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        if (strtolower(pathinfo($request->input('file_name'), PATHINFO_EXTENSION)) !== 'pdf') {
            return $this->error('Upload a PDF file.', 422);
        }
        if ($request->integer('size') > self::MAX_UPLOAD_MB * 1024 * 1024) {
            return $this->error('That file is too large. The most we accept is ' . self::MAX_UPLOAD_MB . ' MB; reduce the picture sizes and export the PDF again.', 422);
        }
        if ($request->input('kind') === 'cover' && ! $edition->interiorPassed()) {
            return $this->error('Upload the inside pages first: the cover size depends on the number of pages.', 422);
        }

        $key = $this->prefix($edition) . $request->input('kind') . '-' . Str::uuid() . '.pdf';
        try {
            $result = Storage::disk('s3')->temporaryUploadUrl($key, now()->addMinutes(60), ['ContentType' => 'application/pdf']);
        } catch (\Throwable $e) {
            Log::error('Print upload link failed: ' . $e->getMessage());

            return $this->error('We could not prepare your upload. Please try again.', 500);
        }

        return $this->success([
            'upload_url' => is_array($result) ? ($result['url'] ?? '') : (string) $result,
            'content_type' => 'application/pdf',
            'file_key' => $key,
        ], 'Upload link ready.');
    }

    /** After the upload: the file is checked straight away and the result is shown to the author. */
    public function attachFile(Request $request, int $id): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $edition = $this->mine($request, $id);
        if (! $edition) {
            return $this->error('Paperback not found.', 404);
        }
        if ($edition->status === PrintEdition::LIVE) {
            return $this->error('Pause sales of this paperback before changing its files.', 409);
        }
        $v = Validator::make($request->all(), ['kind' => 'required|in:interior,cover', 'file_key' => 'required|string|max:300']);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        $kind = $request->input('kind');
        $key = $request->input('file_key');
        if (! str_starts_with($key, $this->prefix($edition) . $kind . '-')) {
            return $this->error('That file does not belong to this paperback.', 422);
        }

        $bytes = $this->read($key);
        if ($bytes === null) {
            return $this->error('We could not find the uploaded file. Please upload it again.', 422);
        }

        if ($kind === 'interior') {
            $check = $this->checker->interior($bytes, $edition->size);
            $pages = $check['passed'] ? $check['measured']['pages'] : null;
            $changes = ['interior_key' => $key, 'interior_check' => $check, 'pages' => $pages];
            // A different page count changes the spine, so an existing cover is checked again.
            if ($edition->cover_key && $pages && $pages !== $edition->pages) {
                $cover = $this->read($edition->cover_key);
                $changes['cover_check'] = $cover === null ? null : $this->checker->cover($cover, $edition->size, $pages);
            }
        } else {
            if (! $edition->interiorPassed()) {
                return $this->error('Upload the inside pages first: the cover size depends on the number of pages.', 422);
            }
            $check = $this->checker->cover($bytes, $edition->size, (int) $edition->pages);
            $changes = ['cover_key' => $key, 'cover_check' => $check];
        }
        $edition->update($changes);

        $message = $check['passed']
            ? ($kind === 'interior' ? 'Inside pages checked: ' . $edition->pages . ' pages. Next, upload the cover.' : 'Cover checked. Next, set your price.')
            : 'This file needs changes before it can be printed: ' . $check['problems'][0];

        return $check['passed']
            ? $this->success(['edition' => $this->present($edition->fresh('book'))], $message)
            : $this->error($message, 422, ['edition' => $this->present($edition->fresh('book'))]);
    }

    public function price(Request $request, int $id): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $edition = $this->mine($request, $id);
        if (! $edition) {
            return $this->error('Paperback not found.', 404);
        }
        $v = Validator::make($request->all(), ['price' => 'required|numeric|min:0|max:10000000']);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        if (! $edition->interiorPassed()) {
            return $this->error('Upload the inside pages first: the price depends on the number of pages.', 422);
        }
        if (! $this->pricing->configured()) {
            return $this->error('Printing prices are not set up yet. Please try again soon.', 503);
        }
        $minimum = $this->pricing->minimumPrice($edition->pages);
        $price = round((float) $request->input('price'), 2);
        if ($price < $minimum) {
            return $this->error('The lowest price for this book is ₦' . number_format($minimum, 2) . ', so every copy covers printing and earns you something.', 422, ['minimum_price' => $minimum]);
        }
        $edition->update(['price' => $price]);

        $split = $this->pricing->split($edition->pages, $price);

        return $this->success(['edition' => $this->present($edition->fresh('book'))], 'Price saved. You earn ₦' . number_format($split['author'], 2) . ' on every copy sold.');
    }

    public function publish(Request $request, int $id): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $edition = $this->mine($request, $id);
        if (! $edition) {
            return $this->error('Paperback not found.', 404);
        }
        $v = Validator::make($request->all(), [
            'accept_terms' => 'accepted',
            'isbn' => ['nullable', 'string', 'max:20', function ($attr, $value, $fail) {
                if ($value !== null && $value !== '' && ! self::validIsbn($value)) {
                    $fail('That ISBN is not valid. Check the 10 or 13 digits, or leave it empty.');
                }
            }],
        ], ['accept_terms.accepted' => 'Please read and accept the print terms.']);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }

        $missing = $this->missing($edition);
        if ($missing) {
            return $this->error($missing, 422);
        }

        $edition->update([
            'status' => PrintEdition::LIVE,
            // An ISBN from SBA Reads stays with the book.
            'isbn' => $edition->isbn_source !== 'sba' && $request->filled('isbn') ? preg_replace('/[^0-9Xx]/', '', $request->input('isbn')) : $edition->isbn,
            'isbn_source' => $edition->isbn_source === 'sba' ? 'sba' : ($request->filled('isbn') ? 'author' : $edition->isbn_source),
            'terms_accepted_at' => now(),
            'published_at' => $edition->published_at ?? now(),
        ]);
        Log::info('Paperback put on sale', ['edition' => $edition->id, 'book' => $edition->book_id, 'author' => $edition->user_id]);

        return $this->success(['edition' => $this->present($edition->fresh('book'))], 'Your paperback is on sale. Readers in Nigeria can now order a printed copy.');
    }

    public function pause(Request $request, int $id): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $edition = $this->mine($request, $id);
        if (! $edition) {
            return $this->error('Paperback not found.', 404);
        }
        if ($edition->status === PrintEdition::LIVE) {
            $edition->update(['status' => PrintEdition::PAUSED]);
        }

        return $this->success(['edition' => $this->present($edition->fresh('book'))], 'Sales paused. Orders already placed are still printed and delivered.');
    }

    /** ISBN service: SBA Reads gives authors an ISBN from the ones it bought, when the team switches it on. */
    public static function isbnServiceOn(): bool
    {
        return filter_var(\App\Models\AppSetting::get('print.isbn_service', false), FILTER_VALIDATE_BOOLEAN)
            && \App\Models\PrintIsbn::whereNull('print_edition_id')->exists();
    }

    /**
     * Sets the paperback's ISBN before the cover is made (so its barcode can go on the cover): the author's own,
     * or one from SBA Reads. An SBA Reads ISBN can't be swapped for another once given.
     */
    public function isbn(Request $request, int $id): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $edition = $this->mine($request, $id);
        if (! $edition) {
            return $this->error('Paperback not found.', 404);
        }
        if ($edition->isbn_source === 'sba') {
            return $this->error('This paperback already has an ISBN from SBA Reads: ' . $edition->isbn . '.', 409);
        }
        if ($edition->status === PrintEdition::LIVE) {
            return $this->error('Pause sales of this paperback before changing its ISBN.', 409);
        }
        if ($request->boolean('from_sba')) {
            if (! self::isbnServiceOn()) {
                return $this->error('SBA Reads ISBNs are not available just now. You can use your own ISBN, or none.', 422);
            }
            $isbn = \Illuminate\Support\Facades\DB::transaction(function () use ($edition) {
                $free = \App\Models\PrintIsbn::whereNull('print_edition_id')->orderBy('id')->lockForUpdate()->first();
                if (! $free) {
                    return null;
                }
                $free->update(['print_edition_id' => $edition->id, 'assigned_at' => now()]);
                $edition->update(['isbn' => $free->isbn, 'isbn_source' => 'sba']);

                return $free->isbn;
            });
            if (! $isbn) {
                return $this->error('SBA Reads ISBNs have run out for now. You can use your own ISBN, or none.', 422);
            }
            Log::info('SBA Reads ISBN given to a paperback', ['edition' => $edition->id, 'isbn' => $isbn]);

            return $this->success(['edition' => $this->present($edition->fresh('book'))], 'Your ISBN is ' . $isbn . '. Download the cover template again: the barcode is now in place.');
        }
        $value = trim((string) $request->input('isbn'));
        if ($value !== '' && ! self::validIsbn($value)) {
            return $this->error('That ISBN is not valid. Check the 10 or 13 digits, or leave it empty.', 422);
        }
        $edition->update(['isbn' => $value === '' ? null : preg_replace('/[^0-9Xx]/', '', $value), 'isbn_source' => $value === '' ? null : 'author']);

        return $this->success(['edition' => $this->present($edition->fresh('book'))], $value === '' ? 'ISBN removed.' : 'ISBN saved.');
    }

    /** Pre-order release date and the affiliate share. Both can change while the paperback is on sale. */
    public function settings(Request $request, int $id): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $edition = $this->mine($request, $id);
        if (! $edition) {
            return $this->error('Paperback not found.', 404);
        }
        $max = (int) config('print.affiliate_max_percent');
        $v = Validator::make($request->all(), [
            'release_at' => 'sometimes|nullable|date|after:now|before:+1 year',
            'affiliate_percent' => 'sometimes|integer|min:0|max:' . $max,
        ], [
            'release_at.after' => 'The release date must be in the future. Clear it to sell straight away.',
            'release_at.before' => 'Pre-orders can open up to a year ahead.',
            'affiliate_percent.max' => 'Affiliates can get up to ' . $max . '% of your share.',
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        $edition->update($v->validated());

        return $this->success(['edition' => $this->present($edition->fresh('book'))], 'Saved.');
    }

    public function discounts(Request $request, int $id): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $edition = $this->mine($request, $id);
        if (! $edition) {
            return $this->error('Paperback not found.', 404);
        }

        return $this->success(['discounts' => $edition->discounts()->latest()->get()->map(fn ($d) => $this->discount($edition, $d))->values()]);
    }

    public function createDiscount(Request $request, int $id): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $edition = $this->mine($request, $id);
        if (! $edition) {
            return $this->error('Paperback not found.', 404);
        }
        $max = (int) config('print.discount_max_percent');
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);
        $v = Validator::make($request->all(), [
            'code' => ['required', 'string', 'min:3', 'max:40', 'regex:/^[A-Z0-9_-]+$/', 'unique:print_discounts,code'],
            'percent' => 'required|integer|min:1|max:' . $max,
            'max_uses' => 'nullable|integer|min:1|max:100000',
            'expires_at' => 'nullable|date|after:now',
        ], [
            'code.regex' => 'Use letters, numbers, dashes and underscores only.',
            'code.unique' => 'That code is taken. Try another.',
            'percent.max' => 'A paperback discount can be up to ' . $max . '%.',
            'expires_at.after' => 'The end date must be in the future.',
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        $d = $edition->discounts()->create($v->validated() + ['active' => true]);

        return $this->success(['discount' => $this->discount($edition, $d)], 'Discount code ' . $d->code . ' created.', 201);
    }

    public function updateDiscount(Request $request, int $discountId): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $d = \App\Models\PrintDiscount::with('edition')->find($discountId);
        if (! $d || $d->edition?->user_id !== $request->user()->id) {
            return $this->error('Discount code not found.', 404);
        }
        $v = Validator::make($request->all(), [
            'active' => 'sometimes|boolean',
            'max_uses' => 'sometimes|nullable|integer|min:1|max:100000',
            'expires_at' => 'sometimes|nullable|date',
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        $d->update($v->validated());

        return $this->success(['discount' => $this->discount($d->edition, $d->fresh())], 'Saved.');
    }

    public function deleteDiscount(Request $request, int $discountId): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $d = \App\Models\PrintDiscount::with('edition')->find($discountId);
        if (! $d || $d->edition?->user_id !== $request->user()->id) {
            return $this->error('Discount code not found.', 404);
        }
        $d->delete();

        return $this->success(null, 'Discount code deleted.');
    }

    private function discount(PrintEdition $edition, \App\Models\PrintDiscount $d): array
    {
        $price = $edition->price !== null && $edition->pages && $this->pricing->configured()
            ? app(\App\Services\Print\PrintOrders::class)->applyDiscount($edition, $d->code)
            : null;
        $breakEven = $edition->pages && $this->pricing->configured() ? $this->pricing->breakEven($edition->pages) : null;
        $wanted = $edition->price !== null ? round((float) $edition->price * (100 - $d->percent) / 100, 2) : null;

        return [
            'id' => $d->id, 'code' => $d->code, 'percent' => $d->percent, 'max_uses' => $d->max_uses, 'used' => $d->used_count,
            'expires_at' => $d->expires_at?->toIso8601String(), 'active' => $d->active, 'problem' => $d->problem(),
            'price' => is_array($price) ? $price['price'] : $wanted,
            // A deep discount stops at the price that still pays for printing; the author earns nothing on those copies.
            'capped' => $breakEven !== null && $wanted !== null && $wanted < $breakEven,
            'you_earn' => is_array($price) && $edition->pages ? $this->pricing->split($edition->pages, $price['price'])['author'] : null,
        ];
    }

    /** What author (or proof) copies would cost, delivered to a state. */
    public function copiesQuote(Request $request, int $id): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $edition = $this->mine($request, $id);
        if (! $edition) {
            return $this->error('Paperback not found.', 404);
        }
        $v = Validator::make($request->query(), [
            'quantity' => 'required|integer|min:1|max:' . config('print.author_max_copies'),
            'state' => 'required|string|in:' . implode(',', config('print.delivery.states')),
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        if (! $edition->pages || ! $this->pricing->canSell()) {
            return $this->error('Printing and delivery prices are not set up yet. Please try again soon.', 503);
        }
        $q = (int) $request->query('quantity');
        $unit = $this->pricing->printCost($edition->pages);
        $delivery = $this->pricing->deliveryFor($request->query('state'), $q);
        $subtotal = round($unit * $q, 2);
        $fee = $this->pricing->paymentFee(round($subtotal + $delivery['fee'], 2));

        return $this->success([
            'quantity' => $q, 'unit_price' => $unit, 'subtotal' => $subtotal, 'delivery' => $delivery['fee'], 'parcels' => $delivery['parcels'],
            'delivery_time' => $delivery['time'], 'card_fee' => $fee, 'total' => round($subtotal + $delivery['fee'] + $fee, 2),
            'proof' => $edition->status !== PrintEdition::LIVE,
        ]);
    }

    /** The author orders copies of their own paperback at print cost (a proof copy before it goes on sale). */
    public function orderCopies(Request $request, int $id): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $edition = $this->mine($request, $id);
        if (! $edition) {
            return $this->error('Paperback not found.', 404);
        }
        $v = Validator::make($request->all(), [
            'quantity' => 'required|integer|min:1|max:' . config('print.author_max_copies'),
            'contact_name' => 'required|string|max:255',
            'contact_phone' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 ()-]{7,20}$/'],
            'address' => 'required|string|max:500',
            'city' => 'required|string|max:100',
            'state' => 'required|string|in:' . implode(',', config('print.delivery.states')),
        ], [
            'quantity.max' => 'You can order up to ' . config('print.author_max_copies') . ' copies at a time.',
            'contact_phone.regex' => 'Please enter a valid phone number, for example 0801 234 5678.',
            'state.in' => 'Choose the state in Nigeria where the books should be delivered.',
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        try {
            $result = app(\App\Services\Print\PrintOrders::class)->authorCopies($request->user(), $edition, $v->validated());
        } catch (\App\Services\Print\PrintOrderException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success([
            'order' => ['id' => $result['order']->id, 'tracking_number' => $result['order']->tracking_number, 'total' => (float) $result['order']->total_amount, 'currency' => 'NGN'],
            'authorization_url' => $result['authorization_url'],
            'reference' => $result['reference'],
        ], 'Order placed. Taking you to payment.', 201);
    }

    /** Paperback sales for the author: each book, and month by month. */
    public function report(Request $request): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $editions = PrintEdition::with('book:id,title')->where('user_id', $request->user()->id)->get();
        $items = \App\Models\OrderItem::whereIn('print_edition_id', $editions->pluck('id'))
            ->whereHas('order', fn ($q) => $q->whereNull('print_kind')->where(fn ($w) => $w->whereIn('status', ['paid', 'processing', 'completed'])->orWhereNotNull('refunded_at')))
            ->with('order:id,status,paid_at,created_at,refunded_at')->get();

        $sum = function ($rows) {
            $live = $rows->filter(fn ($i) => $i->order->status !== 'cancelled');

            return [
                'orders' => $live->pluck('order_id')->unique()->count(),
                'copies' => (int) $live->sum('quantity'),
                'delivered' => (int) $live->filter(fn ($i) => $i->order->status === 'completed')->sum('quantity'),
                'on_the_way' => (int) $live->filter(fn ($i) => $i->order->status !== 'completed')->sum('quantity'),
                'refunded' => (int) $rows->filter(fn ($i) => $i->order->status === 'cancelled')->sum('quantity'),
                'sales' => round((float) $live->sum('total_price'), 2),
                'earned' => round((float) $live->filter(fn ($i) => $i->order->status === 'completed')->sum('author_payout_amount'), 2),
                'pending' => round((float) $live->filter(fn ($i) => $i->order->status !== 'completed')->sum('author_payout_amount'), 2),
                'via_affiliates' => (int) $live->whereNotNull('affiliate_user_id')->sum('quantity'),
                'with_discount' => (int) $live->filter(fn ($i) => $i->discount_amount > 0)->sum('quantity'),
            ];
        };

        return $this->success([
            'totals' => $sum($items),
            'books' => $editions->map(fn ($e) => ['edition_id' => $e->id, 'title' => $e->book?->title, 'status' => $e->status] + $sum($items->where('print_edition_id', $e->id)))->values(),
            'months' => $items->groupBy(fn ($i) => ($i->order->paid_at ?? $i->order->created_at)->format('Y-m'))->sortKeysDesc()->take(12)
                ->map(fn ($rows, $month) => ['month' => $month] + $sum($rows))->values(),
        ]);
    }

    public static function validIsbn(string $isbn): bool
    {
        $d = strtoupper(preg_replace('/[^0-9Xx]/', '', $isbn));
        if (strlen($d) === 13 && ctype_digit($d)) {
            $sum = 0;
            for ($i = 0; $i < 12; $i++) {
                $sum += (int) $d[$i] * ($i % 2 ? 3 : 1);
            }

            return (10 - $sum % 10) % 10 === (int) $d[12];
        }
        if (strlen($d) === 10 && ctype_digit(substr($d, 0, 9))) {
            $sum = 0;
            for ($i = 0; $i < 10; $i++) {
                $sum += ($d[$i] === 'X' ? 10 : (int) $d[$i]) * (10 - $i);
            }

            return $sum % 11 === 0; // only the last character may be X (the first nine are checked as digits above)
        }

        return false;
    }

    /** What is still needed before the paperback can go on sale, in plain words (null when nothing). */
    private function missing(PrintEdition $edition): ?string
    {
        if (! $edition->interiorPassed()) {
            return 'Upload inside pages that pass the check.';
        }
        if (! $edition->coverPassed()) {
            return 'Upload a cover that passes the check.';
        }
        if ($edition->price === null) {
            return 'Set your price.';
        }
        if (! $this->pricing->configured()) {
            return 'Printing prices are not set up yet. Please try again soon.';
        }
        $minimum = $this->pricing->minimumPrice($edition->pages);
        if ((float) $edition->price < $minimum) {
            return 'Printing costs have changed: the lowest price for this book is now ₦' . number_format($minimum, 2) . '. Update your price.';
        }

        return null;
    }

    private function present(PrintEdition $e): array
    {
        $configured = $this->pricing->configured();
        $minimum = $configured && $e->pages ? $this->pricing->minimumPrice($e->pages) : null;

        return [
            'id' => $e->id,
            'book' => ['id' => $e->book_id, 'title' => $e->book?->title, 'cover' => $e->book?->cover_image['public_url'] ?? null],
            'size' => $e->size,
            'size_label' => config("print.sizes.{$e->size}.label"),
            'pages' => $e->pages,
            'status' => $e->status,
            'interior' => ['uploaded' => (bool) $e->interior_key, 'check' => $e->interior_check],
            'cover' => ['uploaded' => (bool) $e->cover_key, 'check' => $e->cover_check],
            'dimensions' => $e->pages ? $this->pricing->dimensions($e->size, $e->pages) : null,
            'print_cost' => $configured && $e->pages ? $this->pricing->printCost($e->pages) : null,
            'minimum_price' => $minimum,
            'price' => $e->price !== null ? (float) $e->price : null,
            'split' => $configured && $e->pages && $e->price !== null ? $this->pricing->split($e->pages, (float) $e->price) : null,
            'isbn' => $e->isbn,
            'isbn_source' => $e->isbn_source,
            'release_at' => $e->release_at?->toIso8601String(),
            'preorder' => $e->isPreorder(),
            'affiliate_percent' => (int) $e->affiliate_percent,
            'can_order_copies' => $e->interiorPassed() && $e->coverPassed(),
            'next_step' => $e->status === PrintEdition::LIVE ? null : $this->missing($e),
            'published_at' => $e->published_at?->toIso8601String(),
        ];
    }

    private function prefix(PrintEdition $edition): string
    {
        return "print/{$edition->user_id}/{$edition->id}/";
    }

    private function read(string $key): ?string
    {
        try {
            return Storage::disk('s3')->exists($key) ? Storage::disk('s3')->get($key) : null;
        } catch (\Throwable $e) {
            Log::warning('Could not read a print file', ['key' => $key, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
