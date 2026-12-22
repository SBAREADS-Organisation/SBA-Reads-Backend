<?php

namespace App\Http\Controllers\Print;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\Book;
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
        return $this->success(['settings' => $this->pricing->settings() + $this->pricing->deliveryFees(), 'ready' => $this->pricing->configured(), 'selling' => $this->pricing->canSell(), 'enabled' => (bool) config('print.enabled')]);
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
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }

        foreach ($v->validated() as $key => $value) {
            AppSetting::set("print.$key", $value);
        }
        Log::info('Print-on-demand settings changed', ['by' => $request->user()?->id, 'changes' => $v->validated()]);

        return $this->success(['settings' => $this->pricing->settings() + $this->pricing->deliveryFees(), 'ready' => $this->pricing->configured(), 'selling' => $this->pricing->canSell()], 'Print settings saved.');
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
}
