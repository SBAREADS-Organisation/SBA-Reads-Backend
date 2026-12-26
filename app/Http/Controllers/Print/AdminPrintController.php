<?php

namespace App\Http\Controllers\Print;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\Book;
use App\Models\Order;
use App\Models\PrintEdition;
use App\Models\PrintIsbn;
use App\Services\Print\CoverTemplate;
use App\Services\Print\PrintOrders;
use App\Services\Print\PrintPricing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/** Staff side of print-on-demand: the hub's costs and the profit split, and downloading an author's book file. */
class AdminPrintController extends Controller
{
    private const LINK_MINUTES = 10;

    public function __construct(private PrintPricing $pricing)
    {
    }

    public function settings(): JsonResponse
    {
        return $this->success(['settings' => $this->pricing->settings() + $this->pricing->deliveryFees() + ['isbn_service' => $this->isbnService()], 'ready' => $this->pricing->configured(), 'selling' => $this->pricing->canSell(), 'enabled' => (bool) config('print.enabled')]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'cost_per_page' => 'sometimes|nullable|numeric|min:0|max:10000',
            'cover_cost' => 'sometimes|nullable|numeric|min:0|max:1000000',
            'binding_cost' => 'sometimes|nullable|numeric|min:0|max:1000000',
            'packaging_cost' => 'sometimes|nullable|numeric|min:0|max:1000000',
            'paper_thickness_mm' => 'sometimes|numeric|min:0.03|max:0.3',
            'min_markup_percent' => 'sometimes|numeric|min:0|max:500',
            'sba_share_percent' => 'sometimes|numeric|min:0|max:100',
            'price_step' => 'sometimes|integer|min:1|max:10000',
            'delivery_lagos' => 'sometimes|nullable|numeric|min:0|max:1000000',
            'delivery_elsewhere' => 'sometimes|nullable|numeric|min:0|max:1000000',
            'isbn_service' => 'sometimes|boolean',
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }

        foreach ($v->validated() as $key => $value) {
            AppSetting::set("print.$key", $key === 'isbn_service' ? ($value ? '1' : '0') : $value);
        }
        Log::info('Print-on-demand settings changed', ['by' => $request->user()?->id, 'changes' => $v->validated()]);

        return $this->success(['settings' => $this->pricing->settings() + $this->pricing->deliveryFees() + ['isbn_service' => $this->isbnService()], 'ready' => $this->pricing->configured(), 'selling' => $this->pricing->canSell()], 'Print settings saved.');
    }

    /** Short-lived links to the files an author uploaded for a book, for checking and printing at the hub. */
    public function manuscript(Request $request, int $id): JsonResponse
    {
        $book = Book::find($id);
        if (! $book) {
            return $this->error('Book not found.', 404);
        }

        $files = collect(is_array($book->files) ? $book->files : [])->filter(fn ($f) => is_array($f) && ! empty($f['public_id'] ?? $f['s3_key'] ?? null));
        if ($files->isEmpty()) {
            return $this->error('This book has no uploaded file to download.', 404);
        }

        $expires = now()->addMinutes(self::LINK_MINUTES);
        try {
            $links = $files->values()->map(function (array $f, int $i) use ($book, $expires) {
                $key = $f['public_id'] ?? $f['s3_key'];
                $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION) ?: 'pdf');
                $name = trim(preg_replace('/[^A-Za-z0-9 ._-]+/', '', (string) $book->title)) ?: 'book-' . $book->id;
                $name .= ($i ? ' (' . ($i + 1) . ')' : '') . '.' . $ext;

                return [
                    'name' => $name,
                    'type' => $ext,
                    'url' => Storage::disk('s3')->temporaryUrl($key, $expires, [
                        'ResponseContentDisposition' => 'attachment; filename="' . $name . '"',
                    ]),
                ];
            })->all();
        } catch (\Throwable $e) {
            Log::error('Could not make a download link for a book file', ['book' => $book->id, 'error' => $e->getMessage()]);

            return $this->error('The file could not be opened just now. Please try again.', 502);
        }

        Log::info('Book file downloaded for printing', ['book' => $book->id, 'by' => $request->user()?->id]);

        return $this->success(['book_id' => $book->id, 'title' => $book->title, 'files' => $links, 'expires_at' => $expires->toIso8601String()]);
    }

    private function isbnService(): bool
    {
        return filter_var(AppSetting::get('print.isbn_service', false), FILTER_VALIDATE_BOOLEAN);
    }

    /** ISBNs SBA Reads has bought: how many are left, and the latest given out. */
    public function isbns(): JsonResponse
    {
        $recent = PrintIsbn::whereNotNull('print_edition_id')->latest('assigned_at')->take(50)->get();
        $editions = PrintEdition::with('book:id,title')->whereIn('id', $recent->pluck('print_edition_id'))->get()->keyBy('id');

        return $this->success([
            'service' => $this->isbnService(),
            'free' => PrintIsbn::whereNull('print_edition_id')->count(),
            'used' => PrintIsbn::whereNotNull('print_edition_id')->count(),
            'next' => PrintIsbn::whereNull('print_edition_id')->orderBy('id')->take(5)->pluck('isbn'),
            'given' => $recent->map(fn ($i) => ['isbn' => $i->isbn, 'title' => $editions[$i->print_edition_id]?->book?->title, 'at' => $i->assigned_at?->toIso8601String()])->values(),
        ]);
    }

    /** Adds ISBNs (pasted, one per line or separated by commas). Invalid and repeated ones are skipped and listed. */
    public function addIsbns(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), ['isbns' => 'required|string|max:100000'], ['isbns.required' => 'Paste the ISBNs, one per line.']);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        $added = 0;
        $skipped = [];
        foreach (preg_split('/[\s,;]+/', (string) $request->input('isbns'), -1, PREG_SPLIT_NO_EMPTY) as $raw) {
            $isbn = CoverTemplate::isbn13($raw);
            if (! $isbn) {
                $skipped[] = $raw . ' (not a valid ISBN)';
            } elseif (PrintIsbn::where('isbn', $isbn)->exists()) {
                $skipped[] = $raw . ' (already added)';
            } else {
                PrintIsbn::create(['isbn' => $isbn]);
                $added++;
            }
        }
        Log::info('ISBNs added to the print pool', ['by' => $request->user()?->id, 'added' => $added]);

        return $this->success(['added' => $added, 'skipped' => $skipped], $added . ' ' . ($added === 1 ? 'ISBN' : 'ISBNs') . ' added' . ($skipped ? ', ' . count($skipped) . ' skipped.' : '.'));
    }

    public function deleteIsbn(string $isbn): JsonResponse
    {
        $row = PrintIsbn::where('isbn', $isbn)->first();
        if (! $row) {
            return $this->error('ISBN not found.', 404);
        }
        if ($row->print_edition_id) {
            return $this->error('This ISBN has been given to a book and can\'t be removed.', 409);
        }
        $row->delete();

        return $this->success(null, 'ISBN removed.');
    }

    /**
     * What paperbacks made, for the team: sales, print cost, card fees, delivery, authors' and affiliates' shares
     * and SBA Reads' profit, for each book and month by month. Refunded orders are left out; author and proof copies
     * are shown on their own (they are sold at cost).
     */
    public function report(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), ['from' => 'nullable|date', 'to' => 'nullable|date']);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        $from = $request->filled('from') ? \Carbon\Carbon::parse($request->query('from'))->startOfDay() : now()->subMonths(11)->startOfMonth();
        $to = $request->filled('to') ? \Carbon\Carbon::parse($request->query('to'))->endOfDay() : now()->endOfDay();

        $orders = Order::where('channel', PrintOrders::CHANNEL)->whereIn('status', ['paid', 'processing', 'completed'])
            ->whereBetween(\Illuminate\Support\Facades\DB::raw('COALESCE(paid_at, created_at)'), [$from, $to])
            ->with('items.book:id,title')->get();

        $row = function ($orders) {
            $items = $orders->flatMap->items;
            $sales = (float) $items->sum('total_price');
            $printCost = (float) $items->sum(fn ($i) => $i->unit_print_cost * $i->quantity);
            $delivery = (float) $orders->sum('shipping_cost');
            $cardFees = (float) $orders->sum(fn ($o) => $this->pricing->paymentFee((float) $o->total_amount));
            $author = (float) $items->sum('author_payout_amount');
            $affiliate = (float) $items->sum('affiliate_amount');

            return [
                'orders' => $orders->count(),
                'copies' => (int) $items->sum('quantity'),
                'sales' => round($sales, 2),
                'discounts' => round((float) $items->sum('discount_amount'), 2),
                'delivery_collected' => round($delivery, 2),
                'print_cost' => round($printCost, 2),
                'card_fees' => round($cardFees, 2),
                'authors' => round($author, 2),
                'affiliates' => round($affiliate, 2),
                // Delivery is passed on to the courier, so it isn't profit.
                'sba_profit' => round($sales + (float) $orders->sum(fn ($o) => $o->print_meta['card_fee'] ?? 0) - $printCost - $cardFees - $author - $affiliate, 2),
            ];
        };
        $readers = $orders->whereNull('print_kind');
        $books = $readers->flatMap(fn ($o) => $o->items->map(fn ($i) => [$i->book_id, $i->book?->title, $o]))
            ->groupBy(0)->map(fn ($rows) => ['book_id' => $rows[0][0], 'title' => $rows[0][1]] + $row(collect($rows)->pluck(2)->unique('id')))
            ->sortByDesc('sales')->values();

        return $this->success([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'totals' => $row($readers),
            'author_copies' => $row($orders->whereNotNull('print_kind')),
            'books' => $books,
            'months' => $readers->groupBy(fn ($o) => ($o->paid_at ?? $o->created_at)->format('Y-m'))->sortKeysDesc()
                ->map(fn ($rows, $month) => ['month' => $month] + $row($rows))->values(),
            'refunded' => Order::where('channel', PrintOrders::CHANNEL)->whereNotNull('refunded_at')->whereBetween('refunded_at', [$from, $to])->count(),
        ]);
    }
}
