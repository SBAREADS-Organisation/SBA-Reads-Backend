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
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }
        $edition = $this->mine($request, $id);

        return $edition ? $this->success(['edition' => $this->present($edition)]) : $this->error('Paperback not found.', 404);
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
            'isbn' => $request->filled('isbn') ? preg_replace('/[^0-9Xx]/', '', $request->input('isbn')) : $edition->isbn,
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
