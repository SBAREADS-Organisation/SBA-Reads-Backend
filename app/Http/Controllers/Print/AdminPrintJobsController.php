<?php

namespace App\Http\Controllers\Print;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Print\PrintOrders;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The printing hub's list of paperback orders: what to print, what's printing, what's been checked and packed,
 * what's on its way, what's done, and pre-orders waiting for their release date. Every order passes a quality
 * check (checklist and photo) before it can ship. Each step tells the reader; delivered pays the author;
 * cancelling a paid order refunds it.
 */
class AdminPrintJobsController extends Controller
{
    private const LINK_MINUTES = 30;

    /** The stages the hub works through, and how each is found. */
    private const STAGES = ['to_print', 'printing', 'packed', 'shipped', 'delivered', 'preorders', 'late', 'cancelled', 'unpaid'];

    public function __construct(private PrintOrders $orders)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $stage = in_array($request->query('stage'), self::STAGES, true) ? $request->query('stage') : 'to_print';
        $query = $this->stage(Order::query()->where('channel', PrintOrders::CHANNEL), $stage)
            ->with(['items.book:id,title', 'items.author:id,name', 'user:id,name,email', 'deliveryAddress'])
            ->orderBy($stage === 'to_print' ? 'updated_at' : 'id', $stage === 'to_print' ? 'asc' : 'desc');
        if ($search = trim((string) $request->query('search'))) {
            $query->where(fn (Builder $q) => $q->where('tracking_number', 'ilike', "%{$search}%")->orWhere('contact_name', 'ilike', "%{$search}%")
                ->orWhereHas('items.book', fn (Builder $b) => $b->where('title', 'ilike', "%{$search}%")));
        }
        $page = $query->paginate(30);

        $counts = [];
        foreach (self::STAGES as $s) {
            $counts[$s] = $this->stage(Order::query()->where('channel', PrintOrders::CHANNEL), $s)->count();
        }

        return $this->success([
            'stage' => $stage,
            'counts' => $counts,
            'checks' => collect(PrintOrders::checks())->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'jobs' => collect($page->items())->map(fn (Order $o) => $this->job($o))->all(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }

    /** Short-lived links to the inside pages and cover of each paperback in the order. */
    public function files(Request $request, int $id): JsonResponse
    {
        $order = $this->find($id);
        if (! $order) {
            return $this->error('Order not found.', 404);
        }
        $expires = now()->addMinutes(self::LINK_MINUTES);
        try {
            $files = [];
            foreach ($order->items as $item) {
                $keys = $item->print_files ?? [];
                $edition = $item->printEdition;
                $title = trim(preg_replace('/[^A-Za-z0-9 ._-]+/', '', (string) $item->book?->title)) ?: 'book-' . $item->book_id;
                foreach (['interior' => 'inside pages', 'cover' => 'cover'] as $kind => $label) {
                    $key = $keys["{$kind}_key"] ?? $edition?->{"{$kind}_key"};
                    if (! $key) {
                        continue;
                    }
                    $name = "{$title} - {$label}.pdf";
                    $files[] = ['item_id' => $item->id, 'kind' => $kind, 'name' => $name, 'url' => Storage::disk('s3')->temporaryUrl($key, $expires, [
                        'ResponseContentDisposition' => 'attachment; filename="' . $name . '"',
                    ])];
                }
            }
        } catch (\Throwable $e) {
            Log::error('Could not make print file links', ['order' => $order->id, 'error' => $e->getMessage()]);

            return $this->error('The files could not be opened just now. Please try again.', 502);
        }
        if (! $files) {
            return $this->error('This order has no files to print. Contact the author.', 404);
        }
        Log::info('Print files opened for an order', ['order' => $order->id, 'by' => $request->user()?->id]);

        return $this->success(['files' => $files, 'expires_at' => $expires->toIso8601String()]);
    }

    public function start(Request $request, int $id): JsonResponse
    {
        return $this->act($request, $id, fn (Order $o) => $this->orders->startPrinting($o), 'Printing started. The reader has been emailed.');
    }

    /**
     * The quality check: every box ticked and a photo of the checked copies, packed and labelled, to pass.
     * Failing records what was wrong; the copies are reprinted and checked again.
     */
    public function check(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'result' => 'required|in:pass,fail',
            'checks' => 'sometimes|array',
            'photo' => 'nullable|file|mimes:jpg,jpeg,png,webp,heic|max:12288',
            'note' => 'nullable|string|max:500',
        ], [
            'photo.mimes' => 'The photo must be a JPG, PNG, WEBP or HEIC picture.',
            'photo.max' => 'The photo is too large. The most we accept is 12 MB.',
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        $order = $this->find($id);
        if (! $order) {
            return $this->error('Order not found.', 404);
        }
        $passed = $request->input('result') === 'pass';
        $ticked = collect((array) $request->input('checks', []))->map(fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN))->all();

        $photoKey = null;
        if ($passed && $request->hasFile('photo')) {
            try {
                $file = $request->file('photo');
                $photoKey = Storage::disk('s3')->putFileAs("print/qc/{$order->id}", $file, Str::uuid() . '.' . strtolower($file->getClientOriginalExtension() ?: 'jpg'));
            } catch (\Throwable $e) {
                Log::error('Could not save the quality check photo', ['order' => $order->id, 'error' => $e->getMessage()]);

                return $this->error('The photo could not be saved just now. Please try again.', 502);
            }
        }

        return $this->act($request, $id, fn (Order $o) => $this->orders->qualityCheck($o, $passed, $ticked, $photoKey, trim((string) $request->input('note')) ?: null, $request->user()?->id),
            $passed ? 'Checked and packed. It can be shipped now.' : 'Recorded. Reprint the copies and check them again.');
    }

    /** A short-lived link to the quality check photo. */
    public function photo(int $id): JsonResponse
    {
        $order = $this->find($id);
        $key = $order?->print_meta['qc']['photo_key'] ?? null;
        if (! $key) {
            return $this->error('This order has no quality check photo.', 404);
        }
        try {
            return $this->success(['url' => Storage::disk('s3')->temporaryUrl($key, now()->addMinutes(self::LINK_MINUTES))]);
        } catch (\Throwable $e) {
            return $this->error('The photo could not be opened just now. Please try again.', 502);
        }
    }

    public function ship(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'courier' => 'nullable|string|max:80',
            'tracking' => 'nullable|string|max:80',
            'tracking_url' => 'nullable|url:https,http|max:500',
            'note' => 'nullable|string|max:150',
        ], [
            'note.max' => 'Keep the delivery note under 150 characters.',
            'tracking_url.url' => 'The tracking link must be a full web address, starting with https://',
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }

        return $this->act($request, $id, fn (Order $o) => $this->orders->shipped($o, $request->only(['courier', 'tracking', 'tracking_url', 'note'])), 'Marked as shipped. The reader has been told.');
    }

    public function deliver(Request $request, int $id): JsonResponse
    {
        return $this->act($request, $id, fn (Order $o) => $this->orders->complete($o), 'Marked as delivered. The author has been credited.');
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), ['reason' => 'required|string|max:500', 'refund' => 'sometimes|boolean'], [
            'reason.required' => 'Say why the order is being cancelled. The reader will see it.',
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        $refund = $request->boolean('refund', true);

        return $this->act($request, $id, fn (Order $o) => $this->orders->cancel($o, trim((string) $request->input('reason')), $refund),
            $refund ? 'Cancelled. Paid orders were refunded through Paystack and the reader has been emailed.' : 'Cancelled without a Paystack refund. The reader has been emailed.');
    }

    private function act(Request $request, int $id, callable $step, string $done): JsonResponse
    {
        $order = $this->find($id);
        if (! $order) {
            return $this->error('Order not found.', 404);
        }
        if ($problem = $step($order)) {
            return $this->error($problem, 422);
        }
        Log::info('Print order step', ['order' => $order->id, 'by' => $request->user()?->id, 'path' => $request->path()]);

        return $this->success(['job' => $this->job($this->find($id))], $done);
    }

    private function find(int $id): ?Order
    {
        return Order::where('channel', PrintOrders::CHANNEL)->with(['items.book:id,title', 'items.author:id,name', 'items.printEdition', 'user:id,name,email', 'deliveryAddress'])->find($id);
    }

    private function stage(Builder $q, string $stage): Builder
    {
        $today = now()->toDateString();

        return match ($stage) {
            'to_print' => $q->where('status', 'paid')->where(fn (Builder $w) => $w->whereNull('ships_from')->orWhere('ships_from', '<=', $today)),
            'preorders' => $q->where('status', 'paid')->where('ships_from', '>', $today),
            'printing' => $q->where('status', 'processing')->whereNull('shipped_at')->whereNull('qc_passed_at'),
            'packed' => $q->where('status', 'processing')->whereNull('shipped_at')->whereNotNull('qc_passed_at'),
            'late' => $q->whereIn('id', PrintOrders::late()->pluck('id')),
            'shipped' => $q->where('status', 'processing')->whereNotNull('shipped_at'),
            'delivered' => $q->where('status', 'completed'),
            'cancelled' => $q->where('status', 'cancelled'),
            'unpaid' => $q->where('status', 'pending'),
        };
    }

    private function job(Order $o): array
    {
        $a = $o->deliveryAddress;
        $meta = $o->print_meta ?? [];
        $due = PrintOrders::dueBy($o);

        return [
            'id' => $o->id,
            'tracking_number' => $o->tracking_number,
            'status' => $o->status,
            'kind' => $o->print_kind ? ($meta['proof'] ?? false ? 'proof' : 'author') : (($meta['organisation'] ?? null) ? 'group' : 'reader'),
            'organisation' => $meta['organisation'] ?? null,
            'placed_at' => $o->created_at?->toIso8601String(),
            'paid_at' => $o->paid_at?->toIso8601String(),
            'ships_from' => $o->ships_from?->toDateString(),
            'due_by' => $due?->toIso8601String(),
            'late' => $due !== null && in_array($o->status, ['paid', 'processing'], true) && $due->isPast(),
            'qc' => $o->qc_passed_at ? ['at' => $o->qc_passed_at->toIso8601String(), 'note' => $meta['qc']['note'] ?? null, 'has_photo' => ! empty($meta['qc']['photo_key'])] : null,
            'qc_failures' => collect($meta['qc_log'] ?? [])->map(fn ($f) => ['at' => $f['at'] ?? null, 'note' => $f['note'] ?? null])->values()->all(),
            'courier' => $meta['courier'] ?? null,
            'courier_tracking' => $meta['courier_tracking'] ?? null,
            'tracking_url' => $meta['tracking_url'] ?? null,
            'shipped_at' => $o->shipped_at?->toIso8601String(),
            'shipping_note' => $o->shipping_note,
            'delivered_at' => $o->delivered_at?->toIso8601String(),
            'refunded_at' => $o->refunded_at?->toIso8601String(),
            'cancel_reason' => $o->cancel_reason,
            'total' => (float) $o->total_amount,
            'delivery_fee' => (float) $o->shipping_cost,
            'parcels' => (int) ($meta['parcels'] ?? 1),
            'reader' => ['name' => $o->user?->name, 'email' => $o->user?->email],
            'deliver_to' => [
                'name' => $o->contact_name, 'phone' => $o->contact_phone,
                'address' => $a?->address, 'city' => $a?->city, 'state' => $o->delivery_state,
                'arrives' => $o->delivery_state === 'Lagos' ? config('print.delivery.lagos_time') : config('print.delivery.elsewhere_time'),
            ],
            'items' => $o->items->map(fn ($i) => [
                'id' => $i->id,
                'title' => $i->book?->title,
                'author' => $i->author?->name,
                'copies' => (int) $i->quantity,
                'size' => config('print.sizes.' . ($i->print_files['size'] ?? $i->printEdition?->size) . '.label'),
                'pages' => $i->print_files['pages'] ?? $i->printEdition?->pages,
                'print_cost' => (float) $i->unit_print_cost,
            ])->values()->all(),
        ];
    }
}
