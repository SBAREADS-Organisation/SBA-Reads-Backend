<?php

namespace Tests\Support;

/** Builds tiny real PDFs with chosen page sizes (millimetres), for testing the print file checks. */
class MiniPdf
{
    /** @param array<int, array{0: float, 1: float}> $pagesMm one [width, height] per page */
    public static function make(array $pagesMm, bool $inheritSize = false): string
    {
        $pt = fn (float $mm) => round($mm * 72 / 25.4, 2);
        $count = count($pagesMm);
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = implode(' ', array_map(fn ($i) => (3 + $i) . ' 0 R', array_keys($pagesMm)));
        $first = $pagesMm[0] ?? [148, 210];
        $objects[2] = "<< /Type /Pages /Kids [$kids] /Count $count"
            . ($inheritSize ? ' /MediaBox [0 0 ' . $pt($first[0]) . ' ' . $pt($first[1]) . ']' : '') . ' >>';
        foreach ($pagesMm as $i => [$w, $h]) {
            $objects[3 + $i] = '<< /Type /Page /Parent 2 0 R' . ($inheritSize ? '' : ' /MediaBox [0 0 ' . $pt($w) . ' ' . $pt($h) . ']') . ' >>';
        }

        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $n => $body) {
            $offsets[$n] = strlen($out);
            $out .= "$n 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($out);
        $out .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $out .= sprintf("%010d 00000 n \n", $o);
        }

        return $out . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}
