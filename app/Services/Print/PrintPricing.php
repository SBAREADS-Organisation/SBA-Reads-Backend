<?php

namespace App\Services\Print;

use App\Models\AppSetting;

/**
 * Print-on-demand pricing and sizes.
 *
 *  print cost     = cover + binding + packaging + pages × cost per page (the hub's costs, set by the team)
 *  lowest price   = print cost + the minimum markup, rounded up, and never below what covers the payment fee
 *  profit         = price − print cost − card payment fee
 *  split          = SBA Reads' share of the profit (55% to start); the author gets the rest
 *
 * Money is worked out in kobo so nothing is lost to rounding; the author's share is rounded down to
 * the kobo and SBA Reads keeps the remainder.
 */
class PrintPricing
{
    /** The hub's costs, in naira. All four must be set before anything can be priced. */
    public const COSTS = ['cost_per_page', 'cover_cost', 'binding_cost', 'packaging_cost'];

    /** Settings the team can change, with their current values. */
    public function settings(): array
    {
        $out = [];
        foreach (self::COSTS as $key) {
            $value = AppSetting::get("print.$key");
            $out[$key] = $value === null || $value === '' ? null : (float) $value;
        }
        foreach (config('print.defaults') as $key => $default) {
            $out[$key] = AppSetting::float("print.$key", (float) $default);
        }

        return $out;
    }

    /** Delivery fees in naira, set by the team: Lagos, and everywhere else in Nigeria. */
    public const DELIVERY = ['delivery_lagos', 'delivery_elsewhere'];

    public function deliveryFees(): array
    {
        $out = [];
        foreach (self::DELIVERY as $key) {
            $value = AppSetting::get("print.$key");
            $out[$key] = $value === null || $value === '' ? null : (float) $value;
        }

        return $out;
    }

    /** Readers can order once printing and delivery are both priced. */
    public function canSell(): bool
    {
        return $this->configured() && ! in_array(null, $this->deliveryFees(), true);
    }

    /** The delivery fee and time for a Nigerian state, or null if the state isn't one we deliver to or fees aren't set. */
    public function delivery(string $state): ?array
    {
        if (! in_array($state, config('print.delivery.states'), true)) {
            return null;
        }
        $lagos = $state === config('print.delivery.lagos');
        $fee = $this->deliveryFees()[$lagos ? 'delivery_lagos' : 'delivery_elsewhere'];

        return $fee === null ? null : [
            'state' => $state,
            'fee' => round($fee, 2),
            'time' => config($lagos ? 'print.delivery.lagos_time' : 'print.delivery.elsewhere_time'),
        ];
    }

    /** Delivery for a number of copies: the fee is charged per parcel (10 copies to a parcel by default). */
    public function deliveryFor(string $state, int $copies): ?array
    {
        $delivery = $this->delivery($state);
        if (! $delivery) {
            return null;
        }
        $parcels = max(1, (int) ceil($copies / max(1, (int) config('print.copies_per_parcel'))));

        return ['parcels' => $parcels, 'fee' => round($delivery['fee'] * $parcels, 2)] + $delivery;
    }

    /** The lowest price, to the naira, that still pays for printing and the card fee (where a discount stops). */
    public function breakEven(int $pages): float
    {
        $cost = $this->printCost($pages);
        $price = ceil($cost);
        while ($price - $cost - $this->paymentFee($price) < 0) {
            $price += 1;
        }

        return (float) $price;
    }

    public function configured(): bool
    {
        return ! in_array(null, array_intersect_key($this->settings(), array_flip(self::COSTS)), true);
    }

    /** Sizes, page limits and file rules for a book of this size and page count. */
    public function dimensions(string $size, int $pages): array
    {
        $s = config("print.sizes.$size");
        $bleed = (float) config('print.bleed');
        $spine = round($pages * $this->settings()['paper_thickness_mm'], 1);

        return [
            'size' => $size,
            'label' => $s['label'],
            'pages' => $pages,
            'manuscript' => [
                'page_width_mm' => $s['width'],
                'page_height_mm' => $s['height'],
                'with_bleed_mm' => ['width' => $s['width'] + $bleed, 'height' => $s['height'] + 2 * $bleed],
                'margin_mm' => (float) config('print.margin'),
                'inside_margin_mm' => (float) ($pages >= config('print.gutter_large_from') ? config('print.gutter_large') : config('print.gutter_small')),
                'dpi' => (int) config('print.dpi'),
            ],
            'cover' => [
                'width_mm' => round(2 * $s['width'] + $spine + 2 * $bleed, 1),
                'height_mm' => round($s['height'] + 2 * $bleed, 1),
                'spine_mm' => $spine,
                'bleed_mm' => $bleed,
                'safe_zone_mm' => (float) config('print.safe_zone'),
                'spine_text_allowed' => $pages >= config('print.spine_text_min_pages'),
                'dpi' => (int) config('print.dpi'),
            ],
        ];
    }

    /** What printing one copy costs the hub, in naira. */
    public function printCost(int $pages): float
    {
        $s = $this->settings();
        $kobo = $this->kobo($s['cover_cost']) + $this->kobo($s['binding_cost']) + $this->kobo($s['packaging_cost'])
            + $pages * $this->kobo($s['cost_per_page']);

        return $kobo / 100;
    }

    /** The card payment fee on a price, in naira. */
    public function paymentFee(float $price): float
    {
        $f = config('print.payment_fee');
        $fee = $price * $f['percent'] / 100 + ($price >= $f['flat_waived_below'] ? $f['flat'] : 0);

        return round(min($fee, $f['cap']), 2);
    }

    /** The lowest price an author may set, in naira. */
    public function minimumPrice(int $pages): float
    {
        $s = $this->settings();
        $cost = $this->printCost($pages);
        $step = max(1, (int) $s['price_step']);
        $price = ceil($cost * (1 + $s['min_markup_percent'] / 100) / $step) * $step;

        // Never so low that the payment fee eats into the print cost.
        while ($price - $cost - $this->paymentFee($price) < 0) {
            $price += $step;
        }

        return (float) $price;
    }

    /** How a sale at this price is shared, in naira. */
    public function split(int $pages, float $price): array
    {
        $cost = $this->printCost($pages);
        $fee = $this->paymentFee($price);
        $profit = max(0, $this->kobo($price) - $this->kobo($cost) - $this->kobo($fee));
        $sbaPercent = $this->settings()['sba_share_percent'];
        $author = intdiv($profit * (int) round((100 - $sbaPercent) * 100), 10000);

        return [
            'price' => round($price, 2),
            'print_cost' => $cost,
            'payment_fee' => $fee,
            'profit' => $profit / 100,
            'sba_share_percent' => $sbaPercent,
            'author_share_percent' => 100 - $sbaPercent,
            'sba_reads' => ($profit - $author) / 100,
            'author' => $author / 100,
        ];
    }

    private function kobo(?float $naira): int
    {
        return (int) round(((float) $naira) * 100);
    }
}
