<?php
/**
 * Small dependency-free PDF writer (PDF 1.4) used for the Reviewing Officer / Administrator report.
 *
 * Flow layout (cursor moves down the page): headings, paragraphs, bullet lists, KPI cards, call-out boxes,
 * highlighted comment boxes, tables whose cells wrap and whose header repeats on every page, and two small charts.
 * Every page gets a running header, a footer and "Page n of N". Text is Helvetica / Helvetica-Bold / Helvetica-Oblique in
 * WinAnsi encoding, so accented Latin letters (names) print correctly.
 *
 * Colours are [r,g,b] arrays with values 0..255.
 */
class SimplePdf
{
    public const BLUE = [37, 99, 235];
    public const NAVY = [30, 58, 138];
    public const INK = [30, 41, 59];
    public const MUTED = [100, 116, 139];
    public const RULE = [226, 232, 240];
    public const SOFT = [248, 250, 252];
    public const GREEN = [22, 163, 74];
    public const AMBER = [217, 119, 6];
    public const RED = [220, 38, 38];

    /** Tone => [background, accent/foreground]. */
    public const TONES = [
        'info'  => [[239, 246, 255], [37, 99, 235]],
        'good'  => [[220, 252, 231], [22, 128, 61]],
        'warn'  => [[254, 243, 199], [180, 83, 9]],
        'bad'   => [[254, 226, 226], [185, 28, 28]],
        'gray'  => [[241, 245, 249], [71, 85, 105]],
    ];

    private const F_REG = 1;
    private const F_BOLD = 2;
    private const F_ITAL = 3;

    private array $pages = [];
    private string $cur = '';
    private array $objects = [];
    private int $objCount = 0;

    private float $pageW = 595.28;
    private float $pageH = 841.89;
    private float $margin = 44;
    private float $bottom = 58;      // space kept free for the footer
    private float $y;
    private float $contentW;

    private ?array $logo = null;
    private string $runLeft = '';
    private string $runRight = '';
    private string $footer = '';
    private string $org = '';
    private string $title = 'Venue Booking Report';

    /** @var array<int,int[]> */
    private static array $W = [];

    public function __construct()
    {
        $this->contentW = $this->pageW - 2 * $this->margin;
        $this->y = $this->pageH - $this->margin;
        if (!self::$W) {
            self::$W[self::F_REG] = [0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,0,556,0,222,556,333,1000,556,556,333,1000,667,333,1000,0,611,0,0,222,222,333,333,350,556,1000,333,1000,500,333,944,0,500,667,278,333,556,556,556,556,260,556,333,737,370,556,584,333,737,333,400,584,333,333,333,556,537,278,333,333,365,556,834,834,834,611,667,667,667,667,667,667,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,500,556,556,556,556,278,278,278,278,556,556,556,556,556,556,556,584,611,556,556,556,556,500,556,500];
            self::$W[self::F_BOLD] = [0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584,0,556,0,278,556,500,1000,556,556,333,1000,667,333,1000,0,611,0,0,278,278,500,500,350,556,1000,333,1000,556,333,944,0,500,667,278,333,556,556,556,556,280,556,333,737,370,556,584,333,737,333,400,584,333,333,333,611,556,278,333,333,365,556,834,834,834,611,722,722,722,722,722,722,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,556,556,556,556,556,278,278,278,278,611,611,611,611,611,611,611,584,611,611,611,611,611,556,611,556];
            self::$W[self::F_ITAL] = [0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,0,556,0,222,556,333,1000,556,556,333,1000,667,333,1000,0,611,0,0,222,222,333,333,350,556,1000,333,1000,500,333,944,0,500,667,278,333,556,556,556,556,260,556,333,737,370,556,584,333,737,333,400,584,333,333,333,556,537,278,333,333,365,556,834,834,834,611,667,667,667,667,667,667,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,500,556,556,556,556,278,278,278,278,556,556,556,556,556,556,556,584,611,556,556,556,556,500,556,500];
        }
    }

    // ------------------------------------------------------------------ setup

    /** Logo from a file path (JPEG or PNG). Returns false when it cannot be embedded. */
    public function setLogo(string $path): bool
    {
        return is_file($path) ? $this->setLogoBytes((string)file_get_contents($path)) : false;
    }

    /**
     * Logo from raw image bytes. JPEG is embedded as is. PNG is embedded directly when it is plain 8-bit RGB or gray;
     * PNGs with transparency or a palette are flattened onto white through GD when the GD extension exists.
     * When none of that works the report simply prints without a logo (never an error).
     */
    public function setLogoBytes(string $bytes): bool
    {
        $this->logo = null;
        $info = $bytes !== '' ? @getimagesizefromstring($bytes) : false;
        if (!$info) {
            return false;
        }
        [$w, $h, $type] = $info;
        if ($type === IMAGETYPE_JPEG) {
            if (($info['channels'] ?? 3) === 3) {
                $this->logo = ['kind' => 'jpeg', 'data' => $bytes, 'w' => $w, 'h' => $h];
                return true;
            }
        } elseif ($type === IMAGETYPE_PNG) {
            $png = $this->parsePng($bytes);
            if ($png) {
                $this->logo = $png;
                return true;
            }
        }
        // Anything else (or a PNG with alpha/palette): flatten to JPEG with GD if it is available.
        if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
            $src = @imagecreatefromstring($bytes);
            if ($src) {
                $dst = imagecreatetruecolor($w, $h);
                imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
                imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
                ob_start();
                imagejpeg($dst, null, 92);
                $jpg = (string)ob_get_clean();
                if ($jpg !== '') {
                    $this->logo = ['kind' => 'jpeg', 'data' => $jpg, 'w' => $w, 'h' => $h];
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 8-bit RGBA / gray+alpha / palette PNG -> RGB flattened on white, without GD.
     * Keeps memory sane: very large images are left to GD (or printed without a logo).
     * @return array<string,mixed>|null
     */
    private function flattenPng(array $hdr, string $idat, string $plte, string $trns): ?array
    {
        $w = $hdr['w'];
        $h = $hdr['h'];
        $bpp = [6 => 4, 4 => 2, 3 => 1][$hdr['type']] ?? 0;
        if (!$bpp || $w * $h > 1500000 || !function_exists('gzuncompress')) {
            return null;
        }
        $raw = @gzuncompress($idat);
        $stride = $w * $bpp;
        if ($raw === false || strlen($raw) < ($stride + 1) * $h) {
            return null;
        }
        $prev = array_fill(0, $stride, 0);
        $rgb = '';
        $pos = 0;
        for ($y = 0; $y < $h; $y++) {
            $f = ord($raw[$pos++]);
            $row = array_values(unpack('C*', substr($raw, $pos, $stride)));
            $pos += $stride;
            for ($i = 0; $i < $stride; $i++) {
                $a = $i >= $bpp ? $row[$i - $bpp] : 0;
                $b = $prev[$i];
                $c = $i >= $bpp ? $prev[$i - $bpp] : 0;
                switch ($f) {
                    case 1: $row[$i] = ($row[$i] + $a) & 255; break;
                    case 2: $row[$i] = ($row[$i] + $b) & 255; break;
                    case 3: $row[$i] = ($row[$i] + (($a + $b) >> 1)) & 255; break;
                    case 4:
                        $p = $a + $b - $c;
                        $pa = abs($p - $a);
                        $pb = abs($p - $b);
                        $pc = abs($p - $c);
                        $row[$i] = ($row[$i] + ($pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $b : $c))) & 255;
                        break;
                }
            }
            $prev = $row;
            $line = '';
            for ($x = 0; $x < $w; $x++) {
                $o = $x * $bpp;
                if ($hdr['type'] === 6) {
                    [$r, $g, $bl, $al] = [$row[$o], $row[$o + 1], $row[$o + 2], $row[$o + 3]];
                } elseif ($hdr['type'] === 4) {
                    [$r, $g, $bl, $al] = [$row[$o], $row[$o], $row[$o], $row[$o + 1]];
                } else {
                    $idx = $row[$o];
                    $r = ord($plte[$idx * 3] ?? "\xFF");
                    $g = ord($plte[$idx * 3 + 1] ?? "\xFF");
                    $bl = ord($plte[$idx * 3 + 2] ?? "\xFF");
                    $al = $idx < strlen($trns) ? ord($trns[$idx]) : 255;
                }
                if ($al < 255) {
                    $r = intdiv($r * $al + 255 * (255 - $al), 255);
                    $g = intdiv($g * $al + 255 * (255 - $al), 255);
                    $bl = intdiv($bl * $al + 255 * (255 - $al), 255);
                }
                $line .= chr($r) . chr($g) . chr($bl);
            }
            $rgb .= $line;
        }
        return ['kind' => 'png', 'data' => gzcompress($rgb, 6), 'w' => $w, 'h' => $h, 'colors' => 3, 'predictor' => false];
    }

    /** @return array<string,mixed>|null a ready-to-embed PNG (8-bit, non-interlaced, RGB or gray, no alpha) */
    private function parsePng(string $b): ?array
    {
        if (strlen($b) < 33 || substr($b, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return null;
        }
        $pos = 8;
        $idat = '';
        $hdr = null;
        $plte = '';
        $trns = '';
        while ($pos + 8 <= strlen($b)) {
            $len = unpack('N', substr($b, $pos, 4))[1];
            $tag = substr($b, $pos + 4, 4);
            $data = substr($b, $pos + 8, $len);
            if ($tag === 'IHDR') {
                $hdr = unpack('Nw/Nh/Cdepth/Ctype/Ccomp/Cfilter/Cinterlace', $data);
            } elseif ($tag === 'PLTE') {
                $plte = $data;
            } elseif ($tag === 'tRNS') {
                $trns = $data;
            } elseif ($tag === 'IDAT') {
                $idat .= $data;
            } elseif ($tag === 'IEND') {
                break;
            }
            $pos += 12 + $len;
        }
        if (!$hdr || $hdr['depth'] !== 8 || $hdr['interlace'] !== 0 || $idat === '') {
            return null;
        }
        if (!in_array($hdr['type'], [0, 2], true)) {
            // transparency or palette: flatten onto white in plain PHP (no GD needed)
            return $this->flattenPng($hdr, $idat, $plte ?? '', $trns ?? '');
        }
        return ['kind' => 'png', 'data' => $idat, 'w' => $hdr['w'], 'h' => $hdr['h'], 'colors' => $hdr['type'] === 2 ? 3 : 1, 'predictor' => true];
    }

    public function setRunning(string $left, string $right): void
    {
        $this->runLeft = $left;
        $this->runRight = $right;
    }

    /** Printed in place of the logo when no logo can be used. */
    public function setOrganization(string $name): void
    {
        $this->org = $name;
    }

    /** Document title shown in the PDF viewer's tab / properties. */
    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function setFooter(string $text): void
    {
        $this->footer = $text;
    }

    public function contentWidth(): float
    {
        return $this->contentW;
    }

    // ------------------------------------------------------------------ text helpers

    /** UTF-8 -> WinAnsi (cp1252) bytes. */
    private function enc(string $s): string
    {
        $s = strtr($s, ['→' => '->', '←' => '<-', '✓' => 'OK', '✕' => 'x', '≥' => '>=', '≤' => '<=', "\u{00A0}" => ' ', '’' => "'", '‘' => "'"]);
        if (function_exists('mb_convert_encoding')) {
            $o = @mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
            if (is_string($o)) {
                return $o;
            }
        }
        if (function_exists('iconv')) {
            $o = @iconv('UTF-8', 'CP1252//TRANSLIT//IGNORE', $s);
            if (is_string($o)) {
                return $o;
            }
        }
        return preg_replace('/[^\x20-\x7E]/', '?', $s) ?? $s;
    }

    private function esc(string $bytes): string
    {
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $bytes);
    }

    private function wid(string $bytes, int $font, float $size): float
    {
        $t = self::$W[$font];
        $w = 0;
        $n = strlen($bytes);
        for ($i = 0; $i < $n; $i++) {
            $w += $t[ord($bytes[$i])] ?: 556;
        }
        return $w * $size / 1000;
    }

    /** @return string[] wrapped lines (WinAnsi bytes) */
    private function wrap(string $bytes, int $font, float $size, float $maxW): array
    {
        $out = [];
        foreach (preg_split('/\R/', $bytes) ?: [''] as $para) {
            $words = preg_split('/ +/', trim($para)) ?: [];
            $line = '';
            foreach ($words as $word) {
                if ($word === '') {
                    continue;
                }
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($this->wid($try, $font, $size) <= $maxW) {
                    $line = $try;
                    continue;
                }
                if ($line !== '') {
                    $out[] = $line;
                    $line = '';
                }
                // a single word wider than the column is broken by characters
                while ($this->wid($word, $font, $size) > $maxW && strlen($word) > 1) {
                    $cut = strlen($word) - 1;
                    while ($cut > 1 && $this->wid(substr($word, 0, $cut), $font, $size) > $maxW) {
                        $cut--;
                    }
                    $out[] = substr($word, 0, $cut);
                    $word = substr($word, $cut);
                }
                $line = $word;
            }
            $out[] = $line;
        }
        return $out ?: [''];
    }

    /** Cut to at most $maxLines lines, ending the last one with an ellipsis. */
    private function clampLines(array $lines, int $maxLines, int $font, float $size, float $maxW): array
    {
        if (count($lines) <= $maxLines) {
            return $lines;
        }
        $lines = array_slice($lines, 0, $maxLines);
        $last = rtrim($lines[$maxLines - 1]);
        while ($last !== '' && $this->wid($last . '...', $font, $size) > $maxW) {
            $last = substr($last, 0, -1);
        }
        $lines[$maxLines - 1] = $last . '...';
        return $lines;
    }

    private function col(array $c, bool $stroke = false): string
    {
        return sprintf('%.3F %.3F %.3F %s', $c[0] / 255, $c[1] / 255, $c[2] / 255, $stroke ? 'RG' : 'rg');
    }

    /** Draw one run of text with its baseline at $y. */
    private function put(float $x, float $y, string $bytes, int $font, float $size, array $color): void
    {
        $this->cur .= sprintf("BT /F%d %.2F Tf %s %.2F %.2F Td (%s) Tj ET\n", $font, $size, $this->col($color), $x, $y, $this->esc($bytes));
    }

    private function rect(float $x, float $y, float $w, float $h, array $fill): void
    {
        $this->cur .= sprintf("%s %.2F %.2F %.2F %.2F re f\n", $this->col($fill), $x, $y, $w, $h);
    }

    private function frame(float $x, float $y, float $w, float $h, array $stroke, float $lw = 0.6): void
    {
        $this->cur .= sprintf("%s %.2F w %.2F %.2F %.2F %.2F re S\n", $this->col($stroke, true), $lw, $x, $y, $w, $h);
    }

    private function hline(float $x, float $y, float $w, array $color, float $lw = 0.6): void
    {
        $this->cur .= sprintf("%s %.2F w %.2F %.2F m %.2F %.2F l S\n", $this->col($color, true), $lw, $x, $y, $x + $w, $y);
    }

    private function circle(float $cx, float $cy, float $r, array $fill): void
    {
        $k = 0.5523 * $r;
        $this->cur .= sprintf(
            "%s %.2F %.2F m %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c f\n",
            $this->col($fill), $cx + $r, $cy,
            $cx + $r, $cy + $k, $cx + $k, $cy + $r, $cx, $cy + $r,
            $cx - $k, $cy + $r, $cx - $r, $cy + $k, $cx - $r, $cy,
            $cx - $r, $cy - $k, $cx - $k, $cy - $r, $cx, $cy - $r,
            $cx + $k, $cy - $r, $cx + $r, $cy - $k, $cx + $r, $cy
        );
    }

    // ------------------------------------------------------------------ page flow

    private function top(): float
    {
        return $this->pageH - (count($this->pages) === 0 ? $this->margin : 62);
    }

    public function pageBreak(): void
    {
        $this->pages[] = $this->cur;
        $this->cur = '';
        $this->y = $this->top();
    }

    /** Pages used so far. 1 means everything still fits on the first page. */
    public function pageCount(): int
    {
        return count($this->pages) + ($this->cur !== '' ? 1 : 0);
    }

    /**
     * Lay blocks side by side. Each block is a callable that draws with the normal methods inside its own column.
     * The cursor ends below the tallest column.
     * @param callable[] $blocks
     */
    public function columns(array $blocks, float $gap = 18): void
    {
        $n = max(1, count($blocks));
        $w = ($this->contentW - $gap * ($n - 1)) / $n;
        $m0 = $this->margin;
        $w0 = $this->contentW;
        $y0 = $this->y;
        $low = $y0;
        foreach (array_values($blocks) as $i => $fn) {
            $this->margin = $m0 + $i * ($w + $gap);
            $this->contentW = $w;
            $this->y = $y0;
            $fn($this);
            $low = min($low, $this->y);
        }
        $this->margin = $m0;
        $this->contentW = $w0;
        $this->y = $low;
    }

    /** Small section title for dense one-page layouts. */
    public function sectionTitle(string $text): void
    {
        $this->space(40);
        $this->put($this->margin, $this->y - 9, $this->enc($text), self::F_BOLD, 10, self::NAVY);
        $this->y -= 13;
        $this->hline($this->margin, $this->y, $this->contentW, self::BLUE, 1);
        $this->y -= 6;
    }

    public function space(float $need): void
    {
        if ($this->y - $need < $this->bottom) {
            $this->pageBreak();
        }
    }

    public function blank(float $pts = 10): void
    {
        $this->y -= $pts;
    }

    // ------------------------------------------------------------------ blocks

    /** First-page banner: logo, title, and a key/value block. */
    public function cover(string $title, string $tag, array $meta): void
    {
        if ($this->logo) {
            $lw = 118;
            $lh = $lw * $this->logo['h'] / $this->logo['w'];
            if ($lh > 44) {              // keep tall logos inside a 118 x 44 box
                $lh = 44;
                $lw = $lh * $this->logo['w'] / $this->logo['h'];
            }
            $this->cur .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /Im1 Do Q\n", $lw, $lh, $this->margin, $this->y - $lh);
        } elseif ($this->org !== '') {
            $this->put($this->margin, $this->y - 16, $this->enc($this->org), self::F_BOLD, 12, self::NAVY);
        }
        $tb = $this->enc($title);
        $this->put($this->pageW - $this->margin - $this->wid($tb, self::F_BOLD, 20), $this->y - 16, $tb, self::F_BOLD, 20, self::NAVY);
        $gb = $this->enc($tag);
        $this->put($this->pageW - $this->margin - $this->wid($gb, self::F_REG, 9), $this->y - 30, $gb, self::F_REG, 9, self::MUTED);
        $this->y -= 46;
        $this->rect($this->margin, $this->y, $this->contentW, 2.2, self::BLUE);
        $this->y -= 10;

        $colW = $this->contentW / 2;
        $rows = array_chunk($meta, 2);
        foreach ($rows as $pair) {
            $h = 0;
            $cells = [];
            foreach ($pair as $i => [$k, $v]) {
                $lines = $this->wrap($this->enc($v), self::F_REG, 9, $colW - 82);
                $cells[$i] = [$this->enc($k), $lines];
                $h = max($h, count($lines) * 12);
            }
            foreach ($cells as $i => [$k, $lines]) {
                $x = $this->margin + $i * $colW;
                $this->put($x, $this->y - 9, $k, self::F_BOLD, 8, self::MUTED);
                foreach ($lines as $li => $ln) {
                    $this->put($x + 78, $this->y - 9 - $li * 12, $ln, self::F_REG, 9, self::INK);
                }
            }
            $this->y -= $h + 3;
        }
        $this->y -= 4;
        $this->hline($this->margin, $this->y, $this->contentW, self::RULE);
        $this->y -= 14;
    }

    /** @param float|null $keep points that must stay free below the heading, else it moves to the next page (default 150 / 60) */
    public function heading(string $text, int $level = 1, ?float $keep = null): void
    {
        $size = $level === 1 ? 13 : 10.5;
        $this->space(min($keep ?? ($level === 1 ? 150 : 60), $this->pageH - 62 - $this->bottom));
        if ($level === 1) {
            $this->y -= 6;
            $this->rect($this->margin, $this->y - 15, 3.5, 17, self::BLUE);
            $this->put($this->margin + 10, $this->y - 11, $this->enc($text), self::F_BOLD, $size, self::NAVY);
            $this->y -= 22;
            $this->hline($this->margin, $this->y, $this->contentW, self::RULE);
            $this->y -= 8;
        } else {
            $this->put($this->margin, $this->y - 9, $this->enc($text), self::F_BOLD, $size, self::INK);
            $this->y -= 16;
        }
    }

    /** Wrapped paragraph. $opts: size, color, font ('regular'|'bold'|'italic'), indent, gap. */
    public function paragraph(string $text, array $opts = []): void
    {
        $size = $opts['size'] ?? 9.5;
        $color = $opts['color'] ?? self::INK;
        $font = ['bold' => self::F_BOLD, 'italic' => self::F_ITAL][$opts['font'] ?? ''] ?? self::F_REG;
        $indent = $opts['indent'] ?? 0;
        $lh = $size * 1.38;
        $lines = $this->wrap($this->enc($text), $font, $size, $this->contentW - $indent);
        foreach ($lines as $ln) {
            $this->space($lh + 2);
            $this->put($this->margin + $indent, $this->y - $size, $ln, $font, $size, $color);
            $this->y -= $lh;
        }
        $this->y -= $opts['gap'] ?? 4;
    }

    public function description(string $text): void
    {
        $this->paragraph($text, ['size' => 9, 'color' => self::MUTED, 'gap' => 6]);
    }

    public function line(string $text): void
    {
        $this->paragraph($text, ['size' => 9.5]);
    }

    /** Row of KPI cards. Each: ['label'=>, 'value'=>, 'sub'=>?, 'tone'=>?]. */
    public function kpiCards(array $cards, int $perRow = 3): void
    {
        $gap = 8;
        $w = ($this->contentW - $gap * ($perRow - 1)) / $perRow;
        $h = 50;
        foreach (array_chunk($cards, $perRow) as $row) {
            $this->space($h + 8);
            foreach ($row as $i => $c) {
                $x = $this->margin + $i * ($w + $gap);
                [$bg, $fg] = self::TONES[$c['tone'] ?? 'gray'];
                $this->rect($x, $this->y - $h, $w, $h, $bg);
                $this->rect($x, $this->y - $h, 3, $h, $fg);
                $this->put($x + 11, $this->y - 14, $this->enc(strtoupper((string)$c['label'])), self::F_BOLD, 7, self::MUTED);
                $this->put($x + 11, $this->y - 36, $this->enc((string)$c['value']), self::F_BOLD, 19, $fg);
                if (!empty($c['sub'])) {
                    $sub = $this->clampLines($this->wrap($this->enc($c['sub']), self::F_REG, 7.5, $w - 20), 1, self::F_REG, 7.5, $w - 20);
                    $this->put($x + 11, $this->y - 46, $sub[0], self::F_REG, 7.5, self::MUTED);
                }
            }
            $this->y -= $h + 8;
        }
    }

    /** Boxed bullet list with a title. Splits across pages when long. */
    public function callout(string $title, array $items, string $tone = 'info'): void
    {
        [$bg, $fg] = self::TONES[$tone];
        $size = 9.3;
        $lh = $size * 1.4;
        $innerW = $this->contentW - 34;
        $blocks = [];
        foreach ($items as $it) {
            // an item is a string or ['text'=>, 'tone'=>] (tone colours the bullet)
            $txt = is_array($it) ? $it['text'] : $it;
            $t = is_array($it) ? ($it['tone'] ?? $tone) : $tone;
            $blocks[] = [$this->wrap($this->enc($txt), self::F_REG, $size, $innerW), self::TONES[$t][1]];
        }
        $first = true;
        $i = 0;
        $n = count($blocks);
        while ($i < $n) {
            $this->space(($first ? 30 : 0) + 40);
            $avail = $this->y - $this->bottom - 10;
            $head = $first ? 24 : 8;
            $used = $head;
            $start = $i;
            while ($i < $n) {
                $bh = count($blocks[$i][0]) * $lh + 5;
                if ($used + $bh > $avail && $i > $start) {
                    break;
                }
                $used += $bh;
                $i++;
            }
            $used += 6;
            $this->rect($this->margin, $this->y - $used, $this->contentW, $used, $bg);
            $this->rect($this->margin, $this->y - $used, 3.5, $used, $fg);
            $yy = $this->y - 6;
            if ($first) {
                $this->put($this->margin + 14, $yy - 11, $this->enc($title), self::F_BOLD, 10.5, $fg);
                $yy -= 24;
            } else {
                $yy -= 8;
            }
            for ($k = $start; $k < $i; $k++) {
                [$lines, $bc] = $blocks[$k];
                $this->circle($this->margin + 19, $yy - $size * 0.45, 2, $bc);
                foreach ($lines as $li => $ln) {
                    $this->put($this->margin + 29, $yy - $size - $li * $lh + 2, $ln, self::F_REG, $size, self::INK);
                }
                $yy -= count($lines) * $lh + 5;
            }
            $this->y -= $used + 8;
            $first = false;
        }
    }

    /** Small shaded explanation box ("How to read this chart" / "What it shows"). */
    public function note(string $label, string $text, string $tone = 'gray'): void
    {
        [$bg, $fg] = self::TONES[$tone];
        $size = 8.6;
        $lh = $size * 1.4;
        $lines = $this->wrap($this->enc($text), self::F_REG, $size, $this->contentW - 28);
        $h = count($lines) * $lh + 24;
        $this->space($h + 6);
        $this->rect($this->margin, $this->y - $h, $this->contentW, $h, $bg);
        $this->rect($this->margin, $this->y - $h, 3, $h, $fg);
        $this->put($this->margin + 12, $this->y - 13, $this->enc($label), self::F_BOLD, 8, $fg);
        foreach ($lines as $i => $ln) {
            $this->put($this->margin + 12, $this->y - 24 - $i * $lh - 2, $ln, self::F_REG, $size, self::INK);
        }
        $this->y -= $h + 8;
    }

    /** Highlighted quote of something a person wrote (reason, comment, note). */
    public function commentBox(string $label, string $text, string $tone = 'warn'): void
    {
        [$bg, $fg] = self::TONES[$tone];
        $size = 9;
        $lh = $size * 1.4;
        $lines = $this->wrap($this->enc($text), self::F_ITAL, $size, $this->contentW - 30);
        $lines = $this->clampLines($lines, 8, self::F_ITAL, $size, $this->contentW - 30);
        $h = count($lines) * $lh + 24;
        $this->space($h + 6);
        $this->rect($this->margin, $this->y - $h, $this->contentW, $h, $bg);
        $this->rect($this->margin, $this->y - $h, 3.5, $h, $fg);
        $this->put($this->margin + 12, $this->y - 13, $this->enc(strtoupper($label)), self::F_BOLD, 7.2, $fg);
        foreach ($lines as $i => $ln) {
            $this->put($this->margin + 12, $this->y - 25 - $i * $lh, $ln, self::F_ITAL, $size, self::INK);
        }
        $this->y -= $h + 6;
    }

    /** A strip of "label: value" facts on one or two lines (used in the record cards). */
    public function facts(array $pairs): void
    {
        $x = $this->margin;
        $this->space(26);
        $yy = $this->y - 9;
        foreach ($pairs as [$k, $v]) {
            $kb = $this->enc($k . ' ');
            $vb = $this->enc((string)$v);
            $w = $this->wid($kb, self::F_REG, 8.3) + $this->wid($vb, self::F_BOLD, 8.8) + 16;
            if ($x + $w > $this->margin + $this->contentW && $x > $this->margin) {
                $x = $this->margin;
                $yy -= 13;
            }
            $this->put($x, $yy, $kb, self::F_REG, 8.3, self::MUTED);
            $this->put($x + $this->wid($kb, self::F_REG, 8.3), $yy, $vb, self::F_BOLD, 8.8, self::INK);
            $x += $w;
        }
        $this->y = $yy - 8;
    }

    // ------------------------------------------------------------------ table

    /**
     * @param string[] $headers
     * @param array<int,array> $rows  cell = string | ['t'=>string,'bold'=>bool,'color'=>rgb,'pill'=>[bg,fg]]
     * @param float[]|null $weights   relative column widths
     * @param array $opts             align => ['L','R','C',...], maxLines => 3, size => 8.4
     */
    public function table(array $headers, array $rows, ?array $weights = null, array $opts = []): void
    {
        $cols = count($headers);
        if (!$cols) {
            return;
        }
        $weights = ($weights && count($weights) === $cols) ? $weights : array_fill(0, $cols, 1.0);
        $sum = array_sum($weights) ?: 1.0;
        $widths = array_map(fn($w) => $w / $sum * $this->contentW, $weights);
        $align = $opts['align'] ?? array_fill(0, $cols, 'L');
        $size = $opts['size'] ?? 8.4;
        $maxLines = $opts['maxLines'] ?? 3;
        $lh = $size * 1.32;
        $padX = 5;
        $padY = $opts['pad'] ?? 4;

        $drawHead = function () use ($headers, $widths, $align, $padX): void {
            $h = 19;
            $this->rect($this->margin, $this->y - $h, $this->contentW, $h, self::NAVY);
            $x = $this->margin;
            foreach ($headers as $i => $hd) {
                $b = $this->enc($hd);
                $tx = $x + $padX;
                if ($align[$i] === 'R') {
                    $tx = $x + $widths[$i] - $padX - $this->wid($b, self::F_BOLD, 8);
                } elseif ($align[$i] === 'C') {
                    $tx = $x + ($widths[$i] - $this->wid($b, self::F_BOLD, 8)) / 2;
                }
                $this->put($tx, $this->y - 13, $b, self::F_BOLD, 8, [255, 255, 255]);
                $x += $widths[$i];
            }
            $this->y -= $h;
        };

        if (!$rows) {
            $this->paragraph('Nothing to report for this period.', ['font' => 'italic', 'color' => self::MUTED, 'size' => 9]);
            return;
        }

        $this->space(19 + 30);
        $drawHead();
        foreach ($rows as $ri => $row) {
            $cells = [];
            $maxN = 1;
            foreach ($row as $i => $cell) {
                $c = is_array($cell) ? $cell : ['t' => (string)$cell];
                $font = !empty($c['bold']) ? self::F_BOLD : self::F_REG;
                $avail = $widths[$i] - 2 * $padX - (!empty($c['pill']) ? 8 : 0);
                $lines = $this->clampLines($this->wrap($this->enc((string)($c['t'] ?? '')), $font, $size, $avail), $maxLines, $font, $size, $avail);
                $cells[$i] = [$c, $lines, $font];
                $maxN = max($maxN, count($lines));
            }
            $rh = $maxN * $lh + 2 * $padY;
            // 'reserve' keeps room for a note that follows the table: the last row moves to the next page together with it
            $reserve = ($ri === count($rows) - 1) ? (float)($opts['reserve'] ?? 0) : 0.0;
            if ($this->y - $rh - $reserve < $this->bottom) {
                $this->pageBreak();
                $drawHead();
            }
            if ($ri % 2 === 1) {
                $this->rect($this->margin, $this->y - $rh, $this->contentW, $rh, self::SOFT);
            }
            $x = $this->margin;
            foreach ($cells as $i => [$c, $lines, $font]) {
                $color = $c['color'] ?? self::INK;
                foreach ($lines as $li => $ln) {
                    $tw = $this->wid($ln, $font, $size);
                    $tx = $x + $padX;
                    if (($align[$i] ?? 'L') === 'R') {
                        $tx = $x + $widths[$i] - $padX - $tw;
                    } elseif (($align[$i] ?? 'L') === 'C') {
                        $tx = $x + ($widths[$i] - $tw) / 2;
                    }
                    $by = $this->y - $padY - $size - $li * $lh + 1.5;
                    if (!empty($c['pill'])) {
                        $this->rect($tx - 4, $by - 3, $tw + 8, $size + 4.5, $c['pill'][0]);
                        $color = $c['pill'][1];
                        $font = self::F_BOLD;
                    }
                    $this->put($tx, $by, $ln, $font, $size, $color);
                }
                $x += $widths[$i];
            }
            $this->y -= $rh;
            $this->hline($this->margin, $this->y, $this->contentW, self::RULE, 0.4);
        }
        $this->y -= 8;
    }

    // ------------------------------------------------------------------ charts

    /**
     * Horizontal bars. items: [['label'=>, 'value'=>, 'color'=>rgb?, 'text'=>string?], ...]
     */
    public function barChart(array $items, array $opts = []): void
    {
        if (!$items) {
            $this->paragraph('No data for this chart.', ['font' => 'italic', 'color' => self::MUTED]);
            return;
        }
        $rowH = $opts['rowHeight'] ?? 19;
        $labelW = $opts['labelWidth'] ?? 150;
        $max = max(array_map(fn($i) => (float)$i['value'], $items)) ?: 1;
        $barMax = $this->contentW - $labelW - 70;
        $this->space(min(count($items) * $rowH + 12, 260) + ($opts['keep'] ?? 70));
        foreach ($items as $it) {
            $this->space($rowH + 2);
            $label = $this->clampLines($this->wrap($this->enc((string)$it['label']), self::F_REG, 8.6, $labelW - 8), 1, self::F_REG, 8.6, $labelW - 8)[0];
            $this->put($this->margin, $this->y - 12, $label, self::F_REG, 8.6, self::INK);
            $w = max(2, (float)$it['value'] / $max * $barMax);
            $this->rect($this->margin + $labelW, $this->y - 15, $barMax, 11, self::SOFT);
            $this->rect($this->margin + $labelW, $this->y - 15, $w, 11, $it['color'] ?? self::BLUE);
            $txt = $this->enc((string)($it['text'] ?? $it['value']));
            $this->put($this->margin + $labelW + $barMax + 6, $this->y - 12.5, $txt, self::F_BOLD, 8.6, self::INK);
            $this->y -= $rowH;
        }
        $this->y -= 6;
    }

    /** Line chart with a light area, grid, point markers and the highest point called out. */
    public function lineChart(array $points, string $yLabel = '', float $height = 120, float $keep = 70): void
    {
        if (count($points) < 2) {
            $this->paragraph('Not enough data for this chart.', ['font' => 'italic', 'color' => self::MUTED]);
            return;
        }
        $this->space($height + 34 + $keep);
        $cx = $this->margin + 30;
        $cw = $this->contentW - 40;
        $top = $this->y - 12;
        $ch = $height - 30;
        $base = $top - $ch;
        $vals = array_map(fn($p) => (float)$p['value'], $points);
        $maxV = max($vals);
        $step = max(1, (int)ceil($maxV / 4));
        $maxAxis = $step * 4;
        for ($g = 0; $g <= 4; $g++) {
            $gy = $base + $ch * $g / 4;
            $this->hline($cx, $gy, $cw, $g === 0 ? self::MUTED : self::RULE, $g === 0 ? 0.7 : 0.4);
            $lb = $this->enc((string)($step * $g));
            $this->put($cx - 6 - $this->wid($lb, self::F_REG, 7.5), $gy - 2.5, $lb, self::F_REG, 7.5, self::MUTED);
        }
        if ($yLabel !== '') {
            $this->put($this->margin, $top + 6, $this->enc($yLabel), self::F_ITAL, 7.5, self::MUTED);
        }
        $n = count($points);
        $xs = [];
        $ys = [];
        foreach ($points as $i => $p) {
            $xs[$i] = $cx + ($n > 1 ? $i / ($n - 1) : 0) * $cw;
            $ys[$i] = $base + ((float)$p['value'] / $maxAxis) * $ch;
        }
        // area
        $path = sprintf('%.2F %.2F m ', $xs[0], $base);
        foreach ($xs as $i => $x) {
            $path .= sprintf('%.2F %.2F l ', $x, $ys[$i]);
        }
        $path .= sprintf('%.2F %.2F l h', $xs[$n - 1], $base);
        $this->cur .= $this->col([219, 234, 254]) . ' ' . $path . " f\n";
        // line
        $path = '';
        foreach ($xs as $i => $x) {
            $path .= sprintf('%.2F %.2F %s ', $x, $ys[$i], $i === 0 ? 'm' : 'l');
        }
        $this->cur .= $this->col(self::BLUE, true) . ' 1.6 w ' . $path . "S\n";
        $peak = array_search($maxV, $vals, true);
        foreach ($xs as $i => $x) {
            $this->circle($x, $ys[$i], $i === $peak ? 4 : 2.2, $i === $peak ? self::RED : self::BLUE);
            $lb = $this->enc((string)$points[$i]['label']);
            $this->put($x - $this->wid($lb, self::F_REG, 7) / 2, $base - 10, $lb, self::F_REG, 7, self::MUTED);
        }
        if ($maxV > 0) {
            $tb = $this->enc('Peak: ' . $points[$peak]['label'] . ' (' . (int)$maxV . ')');
            $tx = min($xs[$peak] - $this->wid($tb, self::F_BOLD, 8) / 2, $cx + $cw - $this->wid($tb, self::F_BOLD, 8));
            $this->put(max($cx, $tx), $ys[$peak] + 8, $tb, self::F_BOLD, 8, self::RED);
        }
        $this->y = $base - 20;
    }

    // ------------------------------------------------------------------ output

    private function endPage(): void
    {
        $this->pages[] = $this->cur;
        $this->cur = '';
    }

    private function decor(int $i, int $n): string
    {
        $save = [$this->cur, $this->y];
        $this->cur = '';
        $m = $this->margin;
        if ($i > 0) {
            $this->put($m, $this->pageH - 34, $this->enc($this->runLeft), self::F_BOLD, 8, self::NAVY);
            $r = $this->enc($this->runRight);
            $this->put($this->pageW - $m - $this->wid($r, self::F_REG, 8), $this->pageH - 34, $r, self::F_REG, 8, self::MUTED);
            $this->hline($m, $this->pageH - 40, $this->contentW, self::RULE);
        }
        $this->hline($m, 40, $this->contentW, self::RULE);
        $this->put($m, 28, $this->enc($this->footer), self::F_REG, 7.5, self::MUTED);
        $pg = $this->enc('Page ' . ($i + 1) . ' of ' . $n);
        $this->put($this->pageW - $m - $this->wid($pg, self::F_BOLD, 8), 28, $pg, self::F_BOLD, 8, self::INK);
        $out = $this->cur;
        [$this->cur, $this->y] = $save;
        return $out;
    }

    /** @param bool $firstPageOnly drop everything after page 1 (the one-page report uses this as a safety net) */
    public function output(bool $firstPageOnly = false): string
    {
        if ($this->cur !== '' || !$this->pages) {
            $this->endPage();
        }
        if ($firstPageOnly) {
            $this->pages = array_slice($this->pages, 0, 1);
        }
        $this->objects = [];
        $this->objCount = 0;
        $fonts = [];
        foreach ([self::F_REG => 'Helvetica', self::F_BOLD => 'Helvetica-Bold', self::F_ITAL => 'Helvetica-Oblique'] as $k => $name) {
            $fonts[$k] = $this->obj("<< /Type /Font /Subtype /Type1 /BaseFont /{$name} /Encoding /WinAnsiEncoding >>");
        }
        $xobj = '';
        if ($this->logo) {
            if ($this->logo['kind'] === 'png') {
                $cs = $this->logo['colors'] === 3 ? '/DeviceRGB' : '/DeviceGray';
                $im = $this->obj(sprintf(
                    "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent 8 /Filter /FlateDecode %s /Length %d >>\nstream\n",
                    $this->logo['w'], $this->logo['h'], $cs,
                    $this->logo['predictor'] ? sprintf('/DecodeParms << /Predictor 15 /Colors %d /BitsPerComponent 8 /Columns %d >>', $this->logo['colors'], $this->logo['w']) : '',
                    strlen($this->logo['data'])
                ) . $this->logo['data'] . "\nendstream");
            } else {
                $im = $this->obj(sprintf(
                    "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n",
                    $this->logo['w'], $this->logo['h'], strlen($this->logo['data'])
                ) . $this->logo['data'] . "\nendstream");
            }
            $xobj = " /Im1 {$im} 0 R";
        }
        $n = count($this->pages);
        $pageObjs = [];
        foreach ($this->pages as $i => $content) {
            $content .= $this->decor($i, $n);
            $filter = '';
            if (function_exists('gzcompress')) {
                $content = gzcompress($content, 6);
                $filter = ' /Filter /FlateDecode';
            }
            $c = $this->obj('<< /Length ' . strlen($content) . $filter . " >>\nstream\n" . $content . "\nendstream");
            $pageObjs[] = $this->obj(sprintf(
                '<< /Type /Page /Parent __PAGES__ 0 R /MediaBox [0 0 %.2F %.2F] /Contents %d 0 R /Resources << /Font << /F1 %d 0 R /F2 %d 0 R /F3 %d 0 R >> /XObject <<%s >> >> >>',
                $this->pageW, $this->pageH, $c, $fonts[1], $fonts[2], $fonts[3], $xobj
            ));
        }
        $kids = implode(' ', array_map(static fn($o) => "$o 0 R", $pageObjs));
        $pagesObj = $this->obj(sprintf('<< /Type /Pages /Count %d /Kids [%s] >>', $n, $kids));
        foreach ($this->objects as $i => $body) {
            $this->objects[$i] = str_replace('__PAGES__', (string)$pagesObj, $body);
        }
        $info = $this->obj('<< /Title (' . $this->esc($this->enc($this->title)) . ') /Producer (Venue Booking System) /Creator (Venue Booking System) >>');
        $catalog = $this->obj("<< /Type /Catalog /Pages {$pagesObj} 0 R >>");

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $off = [];
        for ($i = 1; $i <= $this->objCount; $i++) {
            $off[$i] = strlen($pdf);
            $pdf .= $i . " 0 obj\n" . $this->objects[$i] . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . ($this->objCount + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $this->objCount; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $off[$i]);
        }
        $pdf .= 'trailer
<< /Size ' . ($this->objCount + 1) . " /Root {$catalog} 0 R /Info {$info} 0 R >>\nstartxref\n{$xref}\n%%EOF";
        return $pdf;
    }

    private function obj(string $body): int
    {
        $this->objCount++;
        $this->objects[$this->objCount] = $body;
        return $this->objCount;
    }
}
