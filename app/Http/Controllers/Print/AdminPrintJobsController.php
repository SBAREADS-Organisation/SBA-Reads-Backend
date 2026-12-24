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

/**
 * The printing hub's list of paperback orders: what to print, what's printing, what's on its way, what's done.
 * Each step emails the reader; delivered pays the author; cancelling a paid order refunds it.
 */
class AdminPrintJobsController extends Controller
{
    private const LINK_MINUTES = 30;

    /** The stages the hub works through, and how each is found. */
    private const STAGES = ['to_print', 'printing', 'shipped', 'delivered', 'cancelled', 'unpaid'];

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

    public function ship(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), ['note' => 'nullable|string|max:255'], ['note.max' => 'Keep the delivery note under 255 characters.']);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }

        return $this->act($request, $id, fn (Order $o) => $this->orders->shipped($o, trim((string) $request->input('note')) ?: null), 'Marked as shipped. The reader has been emailed.');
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
        return match ($stage) {
            'to_print' => $q->where('status', 'paid'),
            'printing' => $q->where('status', 'processing')->whereNull('shipped_at'),
            'shipped' => $q->where('status', 'processing')->whereNotNull('shipped_at'),
            'delivered' => $q->where('status', 'completed'),
            'cancelled' => $q->where('status', 'cancelled'),
            'unpaid' => $q->where('status', 'pending'),
        };
    }

    private function job(Order $o): array
    {
        $a = $o->deliveryAddress;

        return [
            'id' => $o->id,
            'tracking_number' => $o->tracking_number,
            'status' => $o->status,
            'placed_at' => $o->created_at?->toIso8601String(),
            'shipped_at' => $o->shipped_at?->toIso8601String(),
            'shipping_note' => $o->shipping_note,
            'delivered_at' => $o->delivered_at?->toIso8601String(),
            'refunded_at' => $o->refunded_at?->toIso8601String(),
            'cancel_reason' => $o->cancel_reason,
            'total' => (float) $o->total_amount,
            'delivery_fee' => (float) $o->shipping_cost,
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
