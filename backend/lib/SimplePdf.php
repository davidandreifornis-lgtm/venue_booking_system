<?php
/**
 * Minimal PDF writer (PDF 1.4) with text, JPEG, tables, and simple charts.
 * No external dependencies.
 */
class SimplePdf
{
    private array $pages = [];
    private array $objects = [];
    private int $objCount = 0;
    private ?array $image = null;
    private float $pageW = 595.28; // A4
    private float $pageH = 841.89;
    private float $y;
    private float $margin = 48;
    private string $current = '';
    private float $contentW;

    public function __construct()
    {
        $this->y = $this->pageH - $this->margin;
        $this->contentW = $this->pageW - 2 * $this->margin;
        $this->current = "BT /F1 11 Tf 0 0 0 rg\n";
    }

    public function addJpeg(string $path, float $x, float $yTop, float $w): void
    {
        if (!is_file($path)) {
            return;
        }
        $data = file_get_contents($path);
        $size = @getimagesize($path);
        if (!$size || empty($size[0]) || empty($size[1])) {
            return;
        }
        $h = $w * ($size[1] / $size[0]);
        $y = $yTop - $h;
        $this->image = [
            'data' => $data,
            'w' => $size[0],
            'h' => $size[1],
            'drawW' => $w,
            'drawH' => $h,
            'x' => $x,
            'y' => $y,
        ];
        $this->y = min($this->y, $y - 12);
    }

    public function title(string $text): void
    {
        $this->ensureSpace(28);
        $this->current .= "BT /F1 16 Tf 0 0 0 rg\n";
        $this->current .= sprintf("1 0 0 1 %.2F %.2F Tm (%s) Tj\n", $this->margin, $this->y, $this->esc($text));
        $this->current .= "ET\n";
        $this->y -= 22;
        $this->current .= "BT /F1 11 Tf 0 0 0 rg\n";
    }

    public function subtitle(string $text): void
    {
        $this->ensureSpace(18);
        $this->current .= "BT /F1 10 Tf 0.35 0.35 0.35 rg\n";
        $this->current .= sprintf("1 0 0 1 %.2F %.2F Tm (%s) Tj\n", $this->margin, $this->y, $this->esc($text));
        $this->current .= "ET\nBT /F1 11 Tf 0 0 0 rg\n";
        $this->y -= 16;
    }

    public function heading(string $text): void
    {
        $this->ensureSpace(22);
        $this->current .= "BT /F1 12 Tf 0 0 0 rg\n";
        $this->current .= sprintf("1 0 0 1 %.2F %.2F Tm (%s) Tj\n", $this->margin, $this->y, $this->esc($text));
        $this->current .= "ET\nBT /F1 11 Tf 0 0 0 rg\n";
        $this->y -= 18;
    }

    /** Short grey description under a section heading. */
    public function description(string $text): void
    {
        $this->ensureSpace(16);
        $this->current .= "BT /F1 9 Tf 0.4 0.4 0.4 rg\n";
        $this->current .= sprintf("1 0 0 1 %.2F %.2F Tm (%s) Tj\n", $this->margin, $this->y, $this->esc($text));
        $this->current .= "ET\nBT /F1 11 Tf 0 0 0 rg\n";
        $this->y -= 14;
    }

    public function line(string $text): void
    {
        $this->ensureSpace(16);
        $this->current .= "BT /F1 10 Tf 0 0 0 rg\n";
        $this->current .= sprintf("1 0 0 1 %.2F %.2F Tm (%s) Tj\n", $this->margin, $this->y, $this->esc($text));
        $this->current .= "ET\n";
        $this->y -= 14;
    }

    public function blank(float $pts = 10): void
    {
        $this->y -= $pts;
    }

    /**
     * Render a symmetrical table.
     * @param string[] $headers
     * @param array<int, string[]> $rows
     * @param float[]|null $colWidths  relative weights (sum does not need to be 1)
     */
    public function table(array $headers, array $rows, ?array $colWidths = null): void
    {
        $cols = count($headers);
        if ($cols === 0) {
            return;
        }
        if ($colWidths === null || count($colWidths) !== $cols) {
            $colWidths = array_fill(0, $cols, 1.0);
        }
        $sum = array_sum($colWidths) ?: 1.0;
        $widths = array_map(fn($w) => ($w / $sum) * $this->contentW, $colWidths);

        $rowH = 16;
        $headerH = 18;
        $need = $headerH + count($rows) * $rowH + 8;
        $this->ensureSpace(min($need, 200));

        // header background
        $this->drawRect($this->margin, $this->y - $headerH + 4, $this->contentW, $headerH, 0.92, 0.92, 0.90);
        $this->drawHLine($this->margin, $this->y + 4, $this->contentW, 0.6);

        $x = $this->margin;
        $this->current .= "BT /F1 9 Tf 0 0 0 rg\n";
        for ($i = 0; $i < $cols; $i++) {
            $this->current .= sprintf(
                "1 0 0 1 %.2F %.2F Tm (%s) Tj\n",
                $x + 4,
                $this->y - 8,
                $this->esc($headers[$i])
            );
            $x += $widths[$i];
        }
        $this->current .= "ET\n";
        $this->y -= $headerH;
        $this->drawHLine($this->margin, $this->y + 2, $this->contentW, 0.55);

        foreach ($rows as $row) {
            $this->ensureSpace($rowH + 4);
            $x = $this->margin;
            $this->current .= "BT /F1 9 Tf 0 0 0 rg\n";
            for ($i = 0; $i < $cols; $i++) {
                $cell = $row[$i] ?? '';
                $this->current .= sprintf(
                    "1 0 0 1 %.2F %.2F Tm (%s) Tj\n",
                    $x + 4,
                    $this->y - 6,
                    $this->esc((string)$cell)
                );
                $x += $widths[$i];
            }
            $this->current .= "ET\n";
            $this->y -= $rowH;
            $this->drawHLine($this->margin, $this->y + 2, $this->contentW, 0.85);
        }
        $this->y -= 6;
        $this->current .= "BT /F1 11 Tf 0 0 0 rg\n";
    }

    /**
     * Simple line chart (values over labels).
     * @param array<int, array{label:string,value:float|int}> $points
     */
    public function lineChart(array $points, string $yLabel = '', float $height = 100): void
    {
        if (count($points) < 2) {
            $this->line('(not enough data for chart)');
            return;
        }
        $this->ensureSpace($height + 36);

        $chartX = $this->margin + 28;
        $chartW = $this->contentW - 36;
        $chartY = $this->y - $height;
        $chartH = $height - 20;

        $values = array_map(fn($p) => (float)$p['value'], $points);
        $maxV = max($values);
        $minV = min(0, min($values));
        $range = max(1.0, $maxV - $minV);

        // axes
        $this->drawVLine($chartX, $chartY, $chartH, 0.5);
        $this->drawHLine($chartX, $chartY, $chartW, 0.5);

        // grid + y labels
        $steps = 4;
        for ($s = 0; $s <= $steps; $s++) {
            $frac = $s / $steps;
            $yy = $chartY + $frac * $chartH;
            $val = $minV + $frac * $range;
            $this->drawHLine($chartX, $yy, $chartW, 0.88);
            $this->current .= "BT /F1 7 Tf 0.4 0.4 0.4 rg\n";
            $this->current .= sprintf(
                "1 0 0 1 %.2F %.2F Tm (%s) Tj\n",
                $this->margin,
                $yy - 2,
                $this->esc((string)round($val, 1))
            );
            $this->current .= "ET\n";
        }

        // polyline
        $n = count($points);
        $path = "0.24 0.42 0.40 RG 1.5 w\n";
        for ($i = 0; $i < $n; $i++) {
            $px = $chartX + ($i / max(1, $n - 1)) * $chartW;
            $py = $chartY + (((float)$points[$i]['value'] - $minV) / $range) * $chartH;
            $path .= sprintf($i === 0 ? "%.2F %.2F m\n" : "%.2F %.2F l\n", $px, $py);
        }
        $path .= "S\n";
        $this->current .= $path;

        // dots (small filled squares – reliable without bezier circles)
        for ($i = 0; $i < $n; $i++) {
            $px = $chartX + ($i / max(1, $n - 1)) * $chartW;
            $py = $chartY + (((float)$points[$i]['value'] - $minV) / $range) * $chartH;
            $this->current .= sprintf(
                "0.24 0.42 0.40 rg %.2F %.2F 3.5 3.5 re f\n",
                $px - 1.75,
                $py - 1.75
            );
        }

        // x labels (sparse if many)
        $step = max(1, (int)floor(($n - 1) / 6));
        $this->current .= "BT /F1 7 Tf 0.35 0.35 0.35 rg\n";
        for ($i = 0; $i < $n; $i += $step) {
            $px = $chartX + ($i / max(1, $n - 1)) * $chartW;
            $label = $points[$i]['label'];
            if (strlen($label) > 8) {
                $label = substr($label, 0, 7) . '…';
            }
            $this->current .= sprintf(
                "1 0 0 1 %.2F %.2F Tm (%s) Tj\n",
                $px - 10,
                $chartY - 12,
                $this->esc($label)
            );
        }
        $this->current .= "ET\n";

        if ($yLabel !== '') {
            $this->current .= "BT /F1 8 Tf 0.35 0.35 0.35 rg\n";
            $this->current .= sprintf(
                "1 0 0 1 %.2F %.2F Tm (%s) Tj\n",
                $this->margin,
                $this->y + 4,
                $this->esc($yLabel)
            );
            $this->current .= "ET\n";
        }

        $this->y = $chartY - 28;
        $this->current .= "BT /F1 11 Tf 0 0 0 rg\n";
    }

    /**
     * Horizontal bar chart (good for ranked lists).
     * @param array<int, array{label:string,value:float|int}> $items
     */
    public function barChart(array $items, float $heightPer = 14, int $maxItems = 8): void
    {
        $items = array_slice($items, 0, $maxItems);
        if (!$items) {
            $this->line('(no data)');
            return;
        }
        $maxV = max(array_map(fn($i) => (float)$i['value'], $items)) ?: 1;
        $labelCol = 115; // pt reserved for labels
        $barMaxW = max(40, $this->contentW - $labelCol - 36);
        $need = count($items) * $heightPer + 6;
        $this->ensureSpace($need);

        foreach ($items as $item) {
            $this->ensureSpace($heightPer + 2);
            $v = (float)$item['value'];
            $w = ($v / $maxV) * $barMaxW;
            $label = $item['label'];
            if (strlen($label) > 18) {
                $label = substr($label, 0, 17) . '...';
            }
            $this->current .= "BT /F1 8 Tf 0 0 0 rg\n";
            $this->current .= sprintf(
                "1 0 0 1 %.2F %.2F Tm (%s) Tj\n",
                $this->margin,
                $this->y - 3,
                $this->esc($label)
            );
            $this->current .= "ET\n";
            // bar
            $this->drawRect($this->margin + $labelCol, $this->y - 7, max(2, $w), 9, 0.24, 0.42, 0.40);
            // value to the right of bar
            $this->current .= "BT /F1 8 Tf 0.3 0.3 0.3 rg\n";
            $this->current .= sprintf(
                "1 0 0 1 %.2F %.2F Tm (%s) Tj\n",
                $this->margin + $labelCol + max(2, $w) + 4,
                $this->y - 3,
                $this->esc((string)$item['value'])
            );
            $this->current .= "ET\n";
            $this->y -= $heightPer;
        }
        $this->y -= 4;
        $this->current .= "BT /F1 11 Tf 0 0 0 rg\n";
    }

    // ── drawing primitives ──────────────────────────────────────────

    private function drawHLine(float $x, float $y, float $w, float $gray = 0.6): void
    {
        $this->current .= sprintf("%.2F %.2F %.2F RG 0.6 w %.2F %.2F m %.2F %.2F l S\n", $gray, $gray, $gray, $x, $y, $x + $w, $y);
    }

    private function drawVLine(float $x, float $y, float $h, float $gray = 0.6): void
    {
        $this->current .= sprintf("%.2F %.2F %.2F RG 0.6 w %.2F %.2F m %.2F %.2F l S\n", $gray, $gray, $gray, $x, $y, $x, $y + $h);
    }

    private function drawRect(float $x, float $y, float $w, float $h, float $r, float $g, float $b): void
    {
        $this->current .= sprintf("%.2F %.2F %.2F rg %.2F %.2F %.2F %.2F re f\n", $r, $g, $b, $x, $y, $w, $h);
    }

    private function ensureSpace(float $need): void
    {
        if ($this->y - $need < $this->margin) {
            $this->endPage();
            $this->y = $this->pageH - $this->margin;
            $this->current = "BT /F1 11 Tf 0 0 0 rg\n";
        }
    }

    private function endPage(): void
    {
        $content = $this->current;
        if ($this->image && count($this->pages) === 0) {
            $img = $this->image;
            $content = sprintf(
                "q\n%.2F 0 0 %.2F %.2F %.2F cm\n/Im1 Do\nQ\n",
                $img['drawW'],
                $img['drawH'],
                $img['x'],
                $img['y']
            ) . $content;
        }
        $this->pages[] = $content;
        $this->current = '';
    }

    private function esc(string $s): string
    {
        $s = preg_replace('/[^\x20-\x7E]/', '?', $s) ?? $s;
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
    }

    public function output(): string
    {
        if ($this->current !== '') {
            $this->endPage();
        }
        if (!$this->pages) {
            $this->pages[] = '';
        }

        $this->objects = [];
        $this->objCount = 0;

        $fontObj = $this->obj("<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>");

        $imageObj = null;
        $imageXObj = '';
        if ($this->image) {
            $img = $this->image;
            $imageObj = $this->obj(
                sprintf(
                    "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n",
                    $img['w'],
                    $img['h'],
                    strlen($img['data'])
                ) . $img['data'] . "\nendstream"
            );
            $imageXObj = " /Im1 $imageObj 0 R";
        }

        $pageObjs = [];
        foreach ($this->pages as $pageContent) {
            $contentObj = $this->obj("<< /Length " . strlen($pageContent) . " >>\nstream\n" . $pageContent . "\nendstream");
            $pageObjs[] = $this->obj(
                sprintf(
                    "<< /Type /Page /Parent __PAGES__ 0 R /MediaBox [0 0 %.2F %.2F] /Contents %d 0 R /Resources << /Font << /F1 %d 0 R >> /XObject <<%s >> >> >>",
                    $this->pageW,
                    $this->pageH,
                    $contentObj,
                    $fontObj,
                    $imageXObj
                )
            );
        }

        $kids = implode(' ', array_map(static fn($n) => "$n 0 R", $pageObjs));
        $pagesObj = $this->obj(sprintf("<< /Type /Pages /Count %d /Kids [%s] >>", count($pageObjs), $kids));

        foreach ($this->objects as $i => $body) {
            $this->objects[$i] = str_replace('__PAGES__', (string)$pagesObj, $body);
        }

        $catalog = $this->obj("<< /Type /Catalog /Pages $pagesObj 0 R >>");

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        for ($i = 1; $i <= $this->objCount; $i++) {
            $offsets[$i] = strlen($pdf);
            $pdf .= $i . " 0 obj\n" . $this->objects[$i] . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . ($this->objCount + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= $this->objCount; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size " . ($this->objCount + 1) . " /Root $catalog 0 R >>\n";
        $pdf .= "startxref\n$xref\n%%EOF";
        return $pdf;
    }

    private function obj(string $body): int
    {
        $this->objCount++;
        $this->objects[$this->objCount] = $body;
        return $this->objCount;
    }
}
