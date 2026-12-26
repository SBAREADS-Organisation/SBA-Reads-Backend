<?php

namespace App\Services\Print;

/**
 * A downloadable cover template for a paperback: one PDF page at the full wraparound size (back, spine and
 * front, with bleed) showing the trim line, the spine folds, the safe zone for text and the barcode area.
 * Authors open it in Canva, Photoshop, Illustrator, Affinity or InDesign and design over it.
 *
 * With an ISBN, the barcode (EAN-13 "Bookland") is drawn in place, and can also be downloaded on its own as SVG.
 *
 * Written by hand (a single page of lines, boxes and Helvetica text) so no PDF library is needed.
 */
class CoverTemplate
{
    /** The barcode area on the back cover, in millimetres (2 × 1.2 inches). */
    public const BARCODE_W = 50.8;

    public const BARCODE_H = 30.5;

    private const MODULE = 0.33; // mm, an EAN-13 at 100% size

    private const BAR_H = 22.85; // mm

    private array $ops = [];

    public function __construct(private PrintPricing $pricing)
    {
    }

    /** The 13-digit ISBN (an ISBN-10 is converted), or null when it isn't a valid ISBN. */
    public static function isbn13(string $isbn): ?string
    {
        $d = strtoupper(preg_replace('/[^0-9Xx]/', '', $isbn));
        if (strlen($d) === 10) {
            if (! \App\Http\Controllers\Print\AuthorPrintController::validIsbn($d)) {
                return null;
            }
            $d = '978' . substr($d, 0, 9);

            return $d . self::checkDigit($d);
        }
        if (strlen($d) !== 13 || ! ctype_digit($d) || self::checkDigit(substr($d, 0, 12)) !== (int) $d[12]) {
            return null;
        }

        return $d;
    }

    private static function checkDigit(string $twelve): int
    {
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $twelve[$i] * ($i % 2 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10;
    }

    /** The 95 bar modules of an EAN-13 ("1" = black). */
    public static function ean13(string $code): string
    {
        $L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'];
        $G = ['0100111', '0110011', '0011011', '0100001', '0011101', '0111001', '0000101', '0010001', '0001001', '0010111'];
        $R = ['1110010', '1100110', '1101100', '1000010', '1011100', '1001110', '1010000', '1000100', '1001000', '1110100'];
        $parity = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];
        $p = $parity[(int) $code[0]];
        $bits = '101';
        for ($i = 1; $i <= 6; $i++) {
            $bits .= $p[$i - 1] === 'L' ? $L[(int) $code[$i]] : $G[(int) $code[$i]];
        }
        $bits .= '01010';
        for ($i = 7; $i <= 12; $i++) {
            $bits .= $R[(int) $code[$i]];
        }

        return $bits . '101';
    }

    /** Printed above the bars. (Correct hyphens depend on the publisher's range, so the plain 13 digits are used.) */
    public static function hyphenated(string $isbn13): string
    {
        return $isbn13;
    }

    /** The barcode on its own, as an SVG drawn at its real size (millimetres), on white. */
    public function barcodeSvg(string $isbn13): string
    {
        $bits = self::ean13($isbn13);
        $quiet = 11 * self::MODULE;
        $w = 95 * self::MODULE + 2 * $quiet;
        $h = self::BAR_H + 9;
        $rects = '';
        foreach ($this->runs($bits) as [$start, $len]) {
            $guard = $start < 3 || ($start >= 45 && $start < 50) || $start >= 92;
            $rects .= sprintf('<rect x="%.3f" y="5" width="%.3f" height="%.3f"/>', $quiet + $start * self::MODULE, $len * self::MODULE, self::BAR_H - ($guard ? 0 : 2));
        }
        $digits = sprintf('<text x="%.2f" y="%.2f" font-size="2.6">%s</text>', 1.0, 5 + self::BAR_H + 1, $isbn13[0])
            . sprintf('<text x="%.2f" y="%.2f" font-size="2.6" text-anchor="middle">%s</text>', $quiet + 24 * self::MODULE, 5 + self::BAR_H + 1, substr($isbn13, 1, 6))
            . sprintf('<text x="%.2f" y="%.2f" font-size="2.6" text-anchor="middle">%s</text>', $quiet + 71 * self::MODULE, 5 + self::BAR_H + 1, substr($isbn13, 7, 6));

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%.2fmm" height="%.2fmm" viewBox="0 0 %.3f %.3f">', $w, $h, $w, $h)
            . sprintf('<rect width="%.3f" height="%.3f" fill="#fff"/>', $w, $h)
            . sprintf('<text x="%.3f" y="3.6" font-family="Helvetica, Arial, sans-serif" font-size="2.4" text-anchor="middle">ISBN %s</text>', $w / 2, self::hyphenated($isbn13))
            . '<g fill="#000">' . $rects . '</g>'
            . '<g font-family="Helvetica, Arial, sans-serif" fill="#000">' . $digits . '</g></svg>';
    }

    /** [start module, length] of each black bar. */
    private function runs(string $bits): array
    {
        $runs = [];
        $n = strlen($bits);
        for ($i = 0; $i < $n; $i++) {
            if ($bits[$i] === '1') {
                $start = $i;
                while ($i + 1 < $n && $bits[$i + 1] === '1') {
                    $i++;
                }
                $runs[] = [$start, $i - $start + 1];
            }
        }

        return $runs;
    }

    /** The cover template PDF for a book of this size and page count. */
    public function pdf(string $size, int $pages, ?string $isbn13 = null, ?string $title = null): string
    {
        $d = $this->pricing->dimensions($size, $pages)['cover'];
        $trimW = (float) config("print.sizes.$size.width");
        $trimH = (float) config("print.sizes.$size.height");
        $bleed = $d['bleed_mm'];
        $spine = $d['spine_mm'];
        $safe = $d['safe_zone_mm'];
        $W = $d['width_mm'];
        $H = $d['height_mm'];
        $this->ops = [];

        // Bleed (trimmed off) in pale red, the book itself in white, the spine in pale blue.
        $this->fill([1, 0.88, 0.88], 0, 0, $W, $H);
        $this->fill([1, 1, 1], $bleed, $bleed, $W - 2 * $bleed, $trimH);
        $spineX = $bleed + $trimW;
        $this->fill([0.86, 0.92, 1], $spineX, $bleed, $spine, $trimH);

        // Trim line, spine folds, and the safe zones for text.
        $this->stroke([0, 0, 0], 0.25, null, $bleed, $bleed, $W - 2 * $bleed, $trimH);
        $this->line([0.1, 0.3, 0.8], 0.25, [2, 1.5], $spineX, 0, $spineX, $H);
        $this->line([0.1, 0.3, 0.8], 0.25, [2, 1.5], $spineX + $spine, 0, $spineX + $spine, $H);
        $green = [0, 0.55, 0.25];
        $this->stroke($green, 0.25, [1.5, 1], $bleed + $safe, $bleed + $safe, $trimW - 2 * $safe, $trimH - 2 * $safe);
        $this->stroke($green, 0.25, [1.5, 1], $spineX + $spine + $safe, $bleed + $safe, $trimW - 2 * $safe, $trimH - 2 * $safe);

        // The barcode area: bottom right of the back cover, inside the safe zone.
        $bx = $spineX - $safe - self::BARCODE_W;
        $by = $bleed + $safe;
        $this->fill([1, 1, 1], $bx, $by, self::BARCODE_W, self::BARCODE_H);
        $this->stroke([0.85, 0.45, 0], 0.3, null, $bx, $by, self::BARCODE_W, self::BARCODE_H);
        if ($isbn13) {
            $this->barcode($isbn13, $bx, $by);
        } else {
            $this->text('Keep this area clear: barcode', $bx + 3, $by + self::BARCODE_H / 2 + 1, 6.5, [0.85, 0.45, 0]);
            $this->text('(ISBN) goes here', $bx + 3, $by + self::BARCODE_H / 2 - 3, 6.5, [0.85, 0.45, 0]);
        }

        // Labels and the measurements.
        $grey = [0.35, 0.35, 0.35];
        $this->text('BACK COVER', $bleed + $safe + 2, $bleed + $trimH - $safe - 6, 11, $grey);
        $frontX = $spineX + $spine + $safe + 2;
        $this->text('FRONT COVER', $frontX, $bleed + $trimH - $safe - 6, 11, $grey);
        $info = [
            ($title ? $this->ascii($title) . ' - ' : '') . 'SBA Reads paperback cover template',
            'Book size: ' . $this->ascii(config("print.sizes.$size.label")) . ', ' . $pages . ' pages',
            sprintf('Full cover with bleed: %.1f x %.1f mm (at 300 dpi: %d x %d pixels)', $W, $H, round($W / 25.4 * 300), round($H / 25.4 * 300)),
            sprintf('Spine: %.1f mm wide%s', $spine, $d['spine_text_allowed'] ? '' : ' - too thin for text (spine text from ' . config('print.spine_text_min_pages') . ' pages)'),
            sprintf('Pale red: %.0f mm bleed, trimmed off. Extend background colours and pictures into it.', $bleed),
            sprintf('Green dashed: keep text and faces inside (%.0f mm from the edges and spine).', $safe),
            'Blue dashed: spine folds. Orange box: leave clear for the barcode.',
            'Hide or delete this guide before you export your cover as a PDF.',
        ];
        $y = $bleed + $trimH / 2 + 18;
        foreach ($info as $i => $line) {
            $this->text($line, $frontX, $y - $i * 4.6, $i === 0 ? 7.5 : 6.2, $i === 0 ? [0, 0, 0] : $grey);
        }
        if ($spine >= 6) {
            $this->text('SPINE', $spineX + $spine / 2 + 1.2, $bleed + $trimH / 2 - 6, 8, [0.1, 0.3, 0.8], true);
        }

        return $this->document($W, $H, implode("\n", $this->ops));
    }

    private function barcode(string $isbn13, float $x, float $y): void
    {
        $quiet = 11 * self::MODULE;
        $width = 95 * self::MODULE + 2 * $quiet;
        $x0 = $x + (self::BARCODE_W - $width) / 2 + $quiet;
        $y0 = $y + 4.5;
        $ops = ['0 0 0 rg'];
        foreach ($this->runs(self::ean13($isbn13)) as [$start, $len]) {
            $guard = $start < 3 || ($start >= 45 && $start < 50) || $start >= 92;
            $ops[] = sprintf('%s %s %s %s re f', $this->pt($x0 + $start * self::MODULE), $this->pt($y0 + ($guard ? 0 : 2)), $this->pt($len * self::MODULE), $this->pt(self::BAR_H - ($guard ? 0 : 2)));
        }
        $this->ops[] = implode("\n", $ops);
        $this->text('ISBN ' . self::hyphenated($isbn13), $x0 + 95 * self::MODULE / 2 - 11, $y0 + self::BAR_H + 1, 6.5, [0, 0, 0]);
        $this->text($isbn13[0], $x0 - $quiet + 0.6, $y0 - 0.2, 7, [0, 0, 0]);
        $this->text(substr($isbn13, 1, 6), $x0 + 5 * self::MODULE, $y0 - 0.2, 7, [0, 0, 0]);
        $this->text(substr($isbn13, 7, 6), $x0 + 51 * self::MODULE, $y0 - 0.2, 7, [0, 0, 0]);
    }

    private function pt(float $mm): string
    {
        return number_format($mm * 72 / 25.4, 3, '.', '');
    }

    private function fill(array $rgb, float $x, float $y, float $w, float $h): void
    {
        $this->ops[] = sprintf('%.3f %.3f %.3f rg %s %s %s %s re f', ...[...$rgb, $this->pt($x), $this->pt($y), $this->pt($w), $this->pt($h)]);
    }

    private function stroke(array $rgb, float $width, ?array $dash, float $x, float $y, float $w, float $h): void
    {
        $this->ops[] = sprintf('q %.3f %.3f %.3f RG %s w %s %s %s %s %s re S Q', ...[...$rgb, $this->pt($width), $this->dash($dash), $this->pt($x), $this->pt($y), $this->pt($w), $this->pt($h)]);
    }

    private function line(array $rgb, float $width, ?array $dash, float $x1, float $y1, float $x2, float $y2): void
    {
        $this->ops[] = sprintf('q %.3f %.3f %.3f RG %s w %s %s %s m %s %s l S Q', ...[...$rgb, $this->pt($width), $this->dash($dash), $this->pt($x1), $this->pt($y1), $this->pt($x2), $this->pt($y2)]);
    }

    private function dash(?array $dash): string
    {
        return $dash ? '[' . $this->pt($dash[0]) . ' ' . $this->pt($dash[1]) . '] 0 d' : '[] 0 d';
    }

    private function text(string $s, float $x, float $y, float $size, array $rgb, bool $vertical = false): void
    {
        $s = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $this->ascii($s));
        $matrix = $vertical ? sprintf('0 1 -1 0 %s %s Tm', $this->pt($x), $this->pt($y)) : sprintf('1 0 0 1 %s %s Tm', $this->pt($x), $this->pt($y));
        $this->ops[] = sprintf('BT %.3f %.3f %.3f rg /F1 %.1f Tf %s (%s) Tj ET', $rgb[0], $rgb[1], $rgb[2], $size, $matrix, $s);
    }

    /** Helvetica in a PDF without an embedded font only knows plain characters. */
    private function ascii(string $s): string
    {
        $s = str_replace(['×', '–', '—', '’', '‘', '“', '”'], ['x', '-', '-', "'", "'", '"', '"'], $s);

        return preg_replace('/[^\x20-\x7E]/', '', $s);
    }

    private function document(float $wMm, float $hMm, string $content): string
    {
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %s %s] /TrimBox [0 0 %s %s] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>', $this->pt($wMm), $this->pt($hMm), $this->pt($wMm), $this->pt($hMm)),
            '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Title (SBA Reads cover template) /Producer (SBA Reads) >>',
        ];
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }
        $pdf .= 'trailer' . "\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R /Info 6 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";

        return $pdf;
    }
}
