<?php

namespace App\Http\Controllers\Print;

use App\Http\Controllers\Controller;
use App\Services\Print\PrintPricing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Print-on-demand for authors: the approved sizes and file rules, and a price quote that shows the
 * print cost, the lowest allowed price and how a sale is shared. Hidden until the feature is switched on.
 */
class PrintController extends Controller
{
    public function __construct(private PrintPricing $pricing)
    {
    }

    public static function isStaff($user): bool
    {
        return $user && (in_array($user->account_type, ['admin', 'superadmin', 'manager'], true)
            || (method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['admin', 'superadmin', 'manager'])));
    }

    private function closed(Request $request): ?JsonResponse
    {
        return config('print.enabled') || self::isStaff($request->user())
            ? null
            : $this->error('Printed books are coming soon.', 404);
    }

    public function options(Request $request): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }

        return $this->success([
            'sizes' => collect(config('print.sizes'))->map(fn ($s, $key) => ['key' => $key] + $s)->values(),
            'min_pages' => (int) config('print.min_pages'),
            'max_pages' => (int) config('print.max_pages'),
            'rules' => [
                'manuscript' => 'One PDF at the exact book size, single pages (not spreads), margins of at least '
                    . config('print.margin') . ' mm, all fonts embedded, pictures at ' . config('print.dpi') . ' dpi, black and white inside.',
                'cover' => 'One wraparound PDF (back, spine and front) with ' . config('print.bleed') . ' mm extra on every edge, text at least '
                    . config('print.safe_zone') . ' mm from the edges, ' . config('print.dpi') . ' dpi. Spine text only from '
                    . config('print.spine_text_min_pages') . ' pages. Leave the bottom right of the back cover clear for the barcode.',
            ],
            'delivery' => 'Nigeria only for now. Lagos within 72 hours; elsewhere 5–7 business days.',
            'ready' => $this->pricing->configured(),
        ]);
    }

    public function quote(Request $request): JsonResponse
    {
        if ($closed = $this->closed($request)) {
            return $closed;
        }

        $v = Validator::make($request->all(), [
            'size' => 'required|in:' . implode(',', array_keys(config('print.sizes'))),
            'pages' => 'required|integer|min:' . config('print.min_pages') . '|max:' . config('print.max_pages'),
            'price' => 'nullable|numeric|min:0|max:10000000',
        ], [
            'size.in' => 'Choose one of the approved book sizes.',
            'pages.min' => 'A printed book needs at least :min pages.',
            'pages.max' => 'A printed book can have at most :max pages.',
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first(), 422, $v->errors());
        }
        if (! $this->pricing->configured()) {
            return $this->error('Printing prices are not set up yet. Please try again soon.', 503);
        }

        $pages = (int) $request->input('pages');
        $minimum = $this->pricing->minimumPrice($pages);
        $price = $request->filled('price') ? (float) $request->input('price') : $minimum;

        if ($price < $minimum) {
            return $this->error('The lowest price for this book is ₦' . number_format($minimum, 2)
                . ', so every copy covers printing and earns you something.', 422, ['minimum_price' => $minimum]);
        }

        return $this->success([
            'print_cost' => $this->pricing->printCost($pages),
            'minimum_price' => $minimum,
            'split' => $this->pricing->split($pages, $price),
            'dimensions' => $this->pricing->dimensions((string) $request->input('size'), $pages),
        ]);
    }
}
