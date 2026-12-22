<?php

namespace App\Services\Print;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

/**
 * Checks an author's print files against the approved sizes before anything reaches the hub.
 *
 *  inside pages: a PDF, 24–500 pages, every page the book size (or the book size plus bleed)
 *  cover:        a PDF of one page, exactly the wraparound size for this book's page count
 *
 * Each check returns passed, the problems in plain words, and what was measured. Fonts and picture
 * quality can't be measured reliably here, so they are listed as reminders, not failures.
 */
class PrintFileCheck
{
    private const PT_TO_MM = 25.4 / 72;
    private const TOLERANCE_MM = 1.5;

    public function __construct(private PrintPricing $pricing)
    {
    }

    public function interior(string $pdfBytes, string $size): array
    {
        $book = config("print.sizes.$size");
        $bleed = (float) config('print.bleed');
        $pages = $this->pages($pdfBytes);
        if ($pages === null) {
            return $this->result(false, ['This file could not be read as a PDF. Export it again as a PDF and upload it.'], []);
        }

        $problems = [];
        $count = count($pages);
        $min = (int) config('print.min_pages');
        $max = (int) config('print.max_pages');
        if ($count < $min) {
            $problems[] = "The book has $count pages; a printed book needs at least $min.";
        } elseif ($count > $max) {
            $problems[] = "The book has $count pages; a printed book can have at most $max.";
        }

        $allowed = [[$book['width'], $book['height']], [$book['width'] + $bleed, $book['height'] + 2 * $bleed]];
        $wrong = [];
        foreach ($pages as $i => $p) {
            if (! $p || ! $this->matchesAny($p, $allowed)) {
                $wrong[] = $i + 1;
            }
        }
        if ($wrong) {
            $first = $pages[$wrong[0] - 1];
            $found = $first ? round($first[0]) . ' × ' . round($first[1]) . ' mm' : 'an unknown size';
            $problems[] = (count($wrong) === $count ? 'The pages are ' : 'Page' . (count($wrong) > 1 ? 's ' . $this->list($wrong) . ' are ' : ' ' . $wrong[0] . ' is ')) . $found
                . ', but every page must be ' . $book['width'] . ' × ' . $book['height'] . ' mm'
                . ', or ' . ($book['width'] + $bleed) . ' × ' . ($book['height'] + 2 * $bleed) . ' mm if pictures run to the edge. Set the page size in your document and export the PDF again.';
        }

        return $this->result(! $problems, $problems, ['pages' => $count, 'page_size_mm' => $pages[0] ?? null], [
            'All fonts must be embedded in the PDF (most "Save as PDF" options do this).',
            'Pictures should be at least ' . config('print.dpi') . ' dpi, and inside pages are printed in black and white.',
        ]);
    }

    public function cover(string $pdfBytes, string $size, int $bookPages): array
    {
        $pages = $this->pages($pdfBytes);
        if ($pages === null) {
            return $this->result(false, ['This file could not be read as a PDF. Export the cover again as a PDF and upload it.'], []);
        }

        $want = $this->pricing->dimensions($size, $bookPages)['cover'];
        $problems = [];
        if (count($pages) !== 1) {
            $problems[] = 'The cover must be one page with the back, spine and front side by side; this file has ' . count($pages) . ' pages.';
        }
        $found = $pages[0] ?? null;
        if (! $found || ! $this->matchesAny($found, [[$want['width_mm'], $want['height_mm']]], 2.0)) {
            $problems[] = 'The cover is ' . ($found ? round($found[0], 1) . ' × ' . round($found[1], 1) . ' mm' : 'an unknown size')
                . ', but for this book it must be ' . $want['width_mm'] . ' × ' . $want['height_mm'] . ' mm (spine ' . $want['spine_mm']
                . ' mm for ' . $bookPages . ' pages, with ' . $want['bleed_mm'] . ' mm extra on every edge). Use the cover template.';
        }

        return $this->result(! $problems, $problems, ['size_mm' => $found, 'expected_mm' => [$want['width_mm'], $want['height_mm']], 'spine_mm' => $want['spine_mm']], [
            'Keep text at least ' . $want['safe_zone_mm'] . ' mm from every edge.',
            $want['spine_text_allowed'] ? 'Spine text is allowed for this page count.' : 'This book is too thin for spine text: leave the spine plain.',
            'Leave the bottom right of the back cover clear for the barcode.',
        ]);
    }

    /** Each page's size in millimetres (width, height), or null when the file isn't a readable PDF. */
    private function pages(string $bytes): ?array
    {
        if (! str_starts_with(ltrim(substr($bytes, 0, 1024)), '%PDF')) {
            return null;
        }
        try {
            // Only page sizes are needed: dropping picture data keeps memory near the file size.
            $config = new Config();
            $config->setRetainImageContent(false);
            $pdf = (new Parser([], $config))->parseContent($bytes);
            $out = [];
            foreach ($pdf->getPages() as $page) {
                $box = $page->getDetails()['MediaBox'] ?? $this->inheritedBox($page);
                $out[] = is_array($box) && count($box) === 4
                    ? [round(abs($box[2] - $box[0]) * self::PT_TO_MM, 1), round(abs($box[3] - $box[1]) * self::PT_TO_MM, 1)]
                    : null;
            }

            return $out;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Many PDF tools set the page size once on the page tree rather than on every page. */
    private function inheritedBox(\Smalot\PdfParser\PDFObject $page): ?array
    {
        $node = $page->getHeader()->get('Parent');
        for ($i = 0; $i < 20 && $node instanceof \Smalot\PdfParser\PDFObject; $i++) {
            $box = $node->getHeader()->get('MediaBox');
            if ($box instanceof \Smalot\PdfParser\Element\ElementArray) {
                $values = array_map(fn ($e) => (float) $e->getContent(), $box->getContent());

                return count($values) === 4 ? $values : null;
            }
            $node = $node->getHeader()->get('Parent');
        }

        return null;
    }

    private function matchesAny(array $found, array $allowed, float $tolerance = self::TOLERANCE_MM): bool
    {
        foreach ($allowed as [$w, $h]) {
            if (abs($found[0] - $w) <= $tolerance && abs($found[1] - $h) <= $tolerance) {
                return true;
            }
        }

        return false;
    }

    private function list(array $pages): string
    {
        return count($pages) > 5 ? implode(', ', array_slice($pages, 0, 5)) . ' and ' . (count($pages) - 5) . ' more' : implode(', ', $pages);
    }

    private function result(bool $passed, array $problems, array $measured, array $reminders = []): array
    {
        return ['passed' => $passed, 'problems' => $problems, 'measured' => $measured, 'reminders' => $reminders, 'checked_at' => now()->toIso8601String()];
    }
}
