<?php
/**
 * Генератор PDF-досье с оформлением, близким к ГОСТ 7.32:
 * А4, поля 30/15/20/20 мм, Times-подобный шрифт, нумерация страниц,
 * титульный лист, содержание, разделы, таблицы и приложение.
 *
 * Реализация автономная: не требует Composer, mPDF, TCPDF или внешних сервисов.
 */
declare(strict_types=1);

require_once __DIR__ . '/dossier_engine.php';

/* -------------------------------------------------------------------------
 * Шрифт TrueType: метрики, cmap, встраивание
 * ---------------------------------------------------------------------- */

final class DossierPdfFont {
    public string $file;
    public string $data;
    private int $unitsPerEm = 1000;
    private int $numGlyphs = 0;
    private int $numHMetrics = 0;
    private array $advances = [];
    private array $cmap = [];
    private array $tables = [];
    private int $defaultAdvance = 600;
    private array $bbox = [0, -200, 1000, 900];
    private int $ascent = 800;
    private int $descent = -200;
    private int $capHeight = 700;

    /** @var array<int,bool> */
    public array $usedGids = [];
    /** @var array<int,int> */
    public array $gidToChar = [];

    public function __construct(string $file) {
        $data = @file_get_contents($file);
        if (!is_string($data) || strlen($data) < 100) {
            throw new RuntimeException('Не удалось прочитать шрифт: ' . $file);
        }
        $this->file = $file;
        $this->data = $data;
        $this->parse();
    }

    private static function u16(string $d, int $o): int {
        if ($o < 0 || $o + 1 >= strlen($d)) return 0;
        return (ord($d[$o]) << 8) | ord($d[$o + 1]);
    }

    private static function s16(string $d, int $o): int {
        $v = self::u16($d, $o);
        return $v >= 0x8000 ? $v - 0x10000 : $v;
    }

    private static function u32(string $d, int $o): int {
        if ($o < 0 || $o + 3 >= strlen($d)) return 0;
        return (ord($d[$o]) << 24) | (ord($d[$o + 1]) << 16) | (ord($d[$o + 2]) << 8) | ord($d[$o + 3]);
    }

    private static function s32(string $d, int $o): int {
        $v = self::u32($d, $o);
        return $v >= 0x80000000 ? $v - 0x100000000 : $v;
    }

    private function parse(): void {
        $d = $this->data;
        $offset = 0;
        if (substr($d, 0, 4) === 'ttcf') {
            $offset = self::u32($d, 12);
        }
        $numTables = self::u16($d, $offset + 4);
        for ($i = 0; $i < $numTables; $i++) {
            $base = $offset + 12 + $i * 16;
            $tag = substr($d, $base, 4);
            if (strlen($tag) !== 4) continue;
            $this->tables[$tag] = [
                'offset' => self::u32($d, $base + 8),
                'length' => self::u32($d, $base + 12),
            ];
        }
        if (isset($this->tables['head'])) {
            $o = $this->tables['head']['offset'];
            $this->unitsPerEm = max(1, self::u16($d, $o + 18));
            $this->bbox = [
                self::s16($d, $o + 36), self::s16($d, $o + 38),
                self::s16($d, $o + 40), self::s16($d, $o + 42),
            ];
        }
        if (isset($this->tables['hhea'])) {
            $o = $this->tables['hhea']['offset'];
            $this->ascent = self::s16($d, $o + 4);
            $this->descent = self::s16($d, $o + 6);
            $this->numHMetrics = self::u16($d, $o + 34);
        }
        if (isset($this->tables['maxp'])) {
            $this->numGlyphs = self::u16($d, $this->tables['maxp']['offset'] + 4);
        }
        if (isset($this->tables['OS/2'])) {
            $o = $this->tables['OS/2']['offset'];
            $version = self::u16($d, $o);
            if ($version >= 2) {
                $cap = self::s16($d, $o + 88);
                if ($cap > 0) $this->capHeight = $cap;
            }
        }
        $this->parseHmtx();
        $this->parseCmap();
        if (!$this->advances) $this->defaultAdvance = 600;
    }

    private function parseHmtx(): void {
        if (!isset($this->tables['hmtx'], $this->tables['hhea'])) return;
        $o = $this->tables['hmtx']['offset'];
        $count = max(1, $this->numHMetrics);
        $last = 0;
        for ($gid = 0; $gid < $count; $gid++) {
            $adv = self::u16($this->data, $o + $gid * 4);
            $this->advances[$gid] = $adv;
            $last = $adv;
        }
        for ($gid = $count; $gid < $this->numGlyphs; $gid++) {
            $this->advances[$gid] = $last;
        }
        $this->defaultAdvance = $this->advances[0] ?? 600;
    }

    private function parseCmap(): void {
        if (!isset($this->tables['cmap'])) return;
        $base = $this->tables['cmap']['offset'];
        $count = self::u16($this->data, $base + 2);
        $candidates = [];
        for ($i = 0; $i < $count; $i++) {
            $rec = $base + 4 + $i * 8;
            $platform = self::u16($this->data, $rec);
            $encoding = self::u16($this->data, $rec + 2);
            $sub = self::u32($this->data, $rec + 4);
            $score = 0;
            if ($platform === 3 && $encoding === 10) $score = 100;
            elseif ($platform === 0 && $encoding === 6) $score = 95;
            elseif ($platform === 0 && $encoding === 4) $score = 90;
            elseif ($platform === 3 && $encoding === 1) $score = 80;
            elseif ($platform === 0 && $encoding === 3) $score = 70;
            elseif ($platform === 0 && $encoding === 0) $score = 60;
            if ($score > 0) $candidates[] = [$score, $base + $sub];
        }
        usort($candidates, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($candidates as $candidate) {
            if ($this->parseCmapSubtable($candidate[1])) return;
        }
    }

    private function parseCmapSubtable(int $o): bool {
        $format = self::u16($this->data, $o);
        if ($format === 4) {
            $segCount = (int)(self::u16($this->data, $o + 6) / 2);
            $endBase = $o + 14;
            $startBase = $endBase + $segCount * 2 + 2;
            $deltaBase = $startBase + $segCount * 2;
            $rangeBase = $deltaBase + $segCount * 2;
            for ($i = 0; $i < $segCount; $i++) {
                $end = self::u16($this->data, $endBase + $i * 2);
                $start = self::u16($this->data, $startBase + $i * 2);
                $delta = self::s16($this->data, $deltaBase + $i * 2);
                $rangeOffsetPos = $rangeBase + $i * 2;
                $rangeOffset = self::u16($this->data, $rangeOffsetPos);
                if ($start > $end) continue;
                $limit = min($end, 0xFFFF);
                for ($cp = $start; $cp <= $limit; $cp++) {
                    if ($cp === 0xFFFF) continue;
                    if ($rangeOffset === 0) {
                        $gid = ($cp + $delta) & 0xFFFF;
                    } else {
                        $pos = $rangeOffsetPos + $rangeOffset + ($cp - $start) * 2;
                        $gid = self::u16($this->data, $pos);
                        if ($gid !== 0) $gid = ($gid + $delta) & 0xFFFF;
                    }
                    if ($gid > 0) $this->cmap[$cp] = $gid;
                }
            }
            return (bool)$this->cmap;
        }
        if ($format === 12) {
            $groups = self::u32($this->data, $o + 12);
            $total = 0;
            for ($i = 0; $i < $groups && $total < 200000; $i++) {
                $g = $o + 16 + $i * 12;
                $start = self::u32($this->data, $g);
                $end = self::u32($this->data, $g + 4);
                $startGid = self::u32($this->data, $g + 8);
                if ($start > $end || $end > 0x10FFFF) continue;
                for ($cp = $start; $cp <= $end && $total < 200000; $cp++, $total++) {
                    $this->cmap[$cp] = $startGid + ($cp - $start);
                }
            }
            return (bool)$this->cmap;
        }
        if ($format === 6) {
            $first = self::u16($this->data, $o + 6);
            $entries = self::u16($this->data, $o + 8);
            for ($i = 0; $i < $entries; $i++) {
                $gid = self::u16($this->data, $o + 10 + $i * 2);
                if ($gid > 0) $this->cmap[$first + $i] = $gid;
            }
            return (bool)$this->cmap;
        }
        return false;
    }

    public function resetUsage(): void {
        $this->usedGids = [];
        $this->gidToChar = [];
    }

    private static function codepoint(string $char): int {
        $bytes = array_values(unpack('C*', $char) ?: []);
        $n = count($bytes);
        if ($n === 1) return $bytes[0];
        if ($n === 2) return (($bytes[0] & 0x1F) << 6) | ($bytes[1] & 0x3F);
        if ($n === 3) return (($bytes[0] & 0x0F) << 12) | (($bytes[1] & 0x3F) << 6) | ($bytes[2] & 0x3F);
        if ($n === 4) return (($bytes[0] & 0x07) << 18) | (($bytes[1] & 0x3F) << 12) | (($bytes[2] & 0x3F) << 6) | ($bytes[3] & 0x3F);
        return 63;
    }

    public function gidForChar(string $char): int {
        $cp = self::codepoint($char);
        $gid = $this->cmap[$cp] ?? $this->cmap[63] ?? 0;
        $this->usedGids[$gid] = true;
        if (!isset($this->gidToChar[$gid])) $this->gidToChar[$gid] = $cp;
        return $gid;
    }

    public function encode(string $text): string {
        $text = str_replace(["\r", "\n", "\t"], ' ', $text);
        $text = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text) ?? $text;
        $out = '';
        foreach (dossier_chars($text) as $char) {
            $gid = $this->gidForChar($char);
            $out .= str_pad(dechex($gid), 4, '0', STR_PAD_LEFT);
        }
        return $out;
    }

    public function advance(int $gid): int {
        return (int)($this->advances[$gid] ?? $this->defaultAdvance);
    }

    public function width(string $text, float $size): float {
        $total = 0;
        $text = str_replace(["\r", "\n", "\t"], ' ', $text);
        foreach (dossier_chars($text) as $char) {
            $cp = self::codepoint($char);
            $gid = $this->cmap[$cp] ?? $this->cmap[63] ?? 0;
            $total += $this->advance($gid);
        }
        return $total * $size / max(1, $this->unitsPerEm);
    }

    public function scale(int $value): float {
        return $value * 1000 / max(1, $this->unitsPerEm);
    }

    public function ascent(): float { return $this->scale($this->ascent); }
    public function descent(): float { return $this->scale($this->descent); }
    public function capHeight(): float { return $this->scale($this->capHeight); }
    public function bbox(): array {
        return array_map(fn(int $v): float => $this->scale($v), $this->bbox);
    }

    public function widthsArray(): string {
        $gids = array_keys($this->usedGids);
        sort($gids);
        $parts = [];
        foreach ($gids as $gid) {
            $parts[] = $gid . ' [' . (int)round($this->scale($this->advance($gid))) . ']';
        }
        return '[' . implode(' ', $parts) . ']';
    }

    private static function utf16be(int $cp): string {
        if ($cp <= 0xFFFF) return str_pad(dechex($cp), 4, '0', STR_PAD_LEFT);
        $cp -= 0x10000;
        $hi = 0xD800 + ($cp >> 10);
        $lo = 0xDC00 + ($cp & 0x3FF);
        return str_pad(dechex($hi), 4, '0', STR_PAD_LEFT) . str_pad(dechex($lo), 4, '0', STR_PAD_LEFT);
    }

    public function toUnicodeCMap(): string {
        $entries = [];
        foreach (array_keys($this->usedGids) as $gid) {
            $cp = $this->gidToChar[$gid] ?? 0x003F;
            if ($gid <= 0) continue;
            $entries[] = '<' . str_pad(dechex($gid), 4, '0', STR_PAD_LEFT) . '> <' . self::utf16be($cp) . '>';
        }
        $out = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
            . "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            . "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n"
            . "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
        foreach (array_chunk($entries, 100) as $chunk) {
            $out .= count($chunk) . " beginbfchar\n" . implode("\n", $chunk) . "\nendbfchar\n";
        }
        $out .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
        return $out;
    }
}

function dossier_pdf_font_files(): ?array {
    $dir = __DIR__ . '/../assets/fonts';
    $candidates = [
        'regular' => [
            $dir . '/DejaVuSerif.ttf',
            'C:/Windows/Fonts/DejaVuSerif.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSerif.ttf',
            '/usr/share/fonts/dejavu/DejaVuSerif.ttf',
        ],
        'bold' => [
            $dir . '/DejaVuSerif-Bold.ttf',
            'C:/Windows/Fonts/DejaVuSerif-Bold.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSerif-Bold.ttf',
            '/usr/share/fonts/dejavu/DejaVuSerif-Bold.ttf',
        ],
    ];
    $out = [];
    foreach ($candidates as $key => $files) {
        $found = '';
        foreach ($files as $file) {
            if (is_file($file) && is_readable($file)) { $found = $file; break; }
        }
        if ($found === '') return null;
        $out[$key] = $found;
    }
    return $out;
}

/* -------------------------------------------------------------------------
 * PDF-документ
 * ---------------------------------------------------------------------- */

final class DossierPdf {
    private const PAGE_W = 595.28;
    private const PAGE_H = 841.89;
    private const ML = 85.04; // 30 мм
    private const MR = 42.52; // 15 мм
    private const MT = 56.69; // 20 мм
    private const MB = 56.69; // 20 мм

    private array $dossier;
    /** @var array<string,DossierPdfFont> */
    private array $fonts = [];
    /** @var array<int,array{content:string,annots:array<int,string>}> */
    private array $pages = [];
    private int $current = -1;
    private float $y = 0;
    private float $contentW;
    private array $tocEntries = [];
    private array $tocPlan = [];

    public function __construct(array $dossier) {
        $this->dossier = $dossier;
        $files = dossier_pdf_font_files();
        if ($files === null) throw new RuntimeException('Шрифты PDF не найдены.');
        $this->fonts = [
            'F1' => new DossierPdfFont($files['regular']),
            'F2' => new DossierPdfFont($files['bold']),
        ];
        $this->contentW = self::PAGE_W - self::ML - self::MR;
        $this->tocPlan = $this->makeTocPlan();
    }

    private function makeTocPlan(): array {
        $kind = (string)($this->dossier['kind'] ?? 'username');
        if ($kind === 'domain') {
            return [
                [1, '1 Общие сведения'], [1, '2 Методика проверки'],
                [1, '3 Результаты DNS'], [1, '4 Источники и время проверки'],
                [1, '5 Ограничения и примечания'], [1, 'Приложение А. Матрица проверки'],
            ];
        }
        if ($kind === 'hunter') {
            return [
                [1, '1 Общие сведения'], [1, '2 Методика проверки'],
                [1, '3 Деловые контакты'], [1, '4 Источники и время проверки'],
                [1, '5 Ограничения и примечания'], [1, 'Приложение А. Матрица проверки'],
            ];
        }
        return [
            [1, '1 Общие сведения'], [1, '2 Методика и классификация'],
            [1, '3 Результаты поиска'],
            [2, '3.1 Подтверждено'], [2, '3.2 Вероятно'],
            [2, '3.3 Не найдено'], [2, '3.4 Не удалось проверить'],
            [1, '4 Похожие профили'], [1, '5 Сравнение найденных публичных профилей'],
            [1, '6 Источники, ссылки и время проверки'],
            [1, '7 Ограничения и правовые примечания'],
            [1, 'Приложение А. Матрица проверки платформ'],
        ];
    }

    private function fmt(float $n): string {
        $s = number_format($n, 3, '.', '');
        $s = rtrim(rtrim($s, '0'), '.');
        return $s === '' || $s === '-' ? '0' : $s;
    }

    private function raw(string $command): void {
        if ($this->current < 0) $this->addPage();
        $this->pages[$this->current]['content'] .= $command . "\n";
    }

    private function addPage(): void {
        $this->pages[] = ['content' => '', 'annots' => []];
        $this->current = count($this->pages) - 1;
        $this->y = self::MT;
    }

    private function color(array $rgb): string {
        return $this->fmt((float)$rgb[0]) . ' ' . $this->fmt((float)$rgb[1]) . ' ' . $this->fmt((float)$rgb[2]);
    }

    private function rect(float $x, float $yTop, float $w, float $h, ?array $fill = null, ?array $stroke = null, float $lw = 0.5): void {
        $y = self::PAGE_H - $yTop - $h;
        if ($fill !== null) $this->raw($this->color($fill) . ' rg');
        if ($stroke !== null) $this->raw($this->color($stroke) . ' RG ' . $this->fmt($lw) . ' w');
        $op = $fill !== null && $stroke !== null ? 'B' : ($fill !== null ? 'f' : 'S');
        $this->raw($this->fmt($x) . ' ' . $this->fmt($y) . ' ' . $this->fmt($w) . ' ' . $this->fmt($h) . ' re ' . $op);
    }

    private function line(float $x1, float $y1Top, float $x2, float $y2Top, array $stroke = [0.6, 0.6, 0.6], float $lw = 0.5): void {
        $this->raw($this->color($stroke) . ' RG ' . $this->fmt($lw) . ' w');
        $this->raw($this->fmt($x1) . ' ' . $this->fmt(self::PAGE_H - $y1Top) . ' m ' . $this->fmt($x2) . ' ' . $this->fmt(self::PAGE_H - $y2Top) . ' l S');
    }

    private function drawLine(float $x, float $yTop, string $line, float $size, string $font, array $color, bool $justify = false, float $targetWidth = 0): void {
        if ($line === '') return;
        $fontObj = $this->fonts[$font];
        $baseline = self::PAGE_H - $yTop - $size * ($fontObj->ascent() / 1000);
        $words = $justify ? explode(' ', $line) : [];
        $this->raw('BT /' . $font . ' ' . $this->fmt($size) . ' Tf ' . $this->color($color) . ' rg 1 0 0 1 ' . $this->fmt($x) . ' ' . $this->fmt($baseline) . ' Tm');
        if ($justify && count($words) > 1 && $targetWidth > 0) {
            $actual = $fontObj->width($line, $size);
            $gaps = count($words) - 1;
            $extra = ($targetWidth - $actual) / max(1, $gaps);
            $adjust = -$extra * 1000 / $size;
            $parts = [];
            foreach ($words as $word) {
                $parts[] = '<' . $fontObj->encode($word) . '>';
            }
            $this->raw('[' . implode(' ' . $this->fmt($adjust) . ' ', $parts) . '] TJ ET');
        } else {
            $this->raw('<' . $fontObj->encode($line) . '> Tj ET');
        }
    }

    private function text(float $x, float $yTop, string $text, float $size, string $font = 'F1', array $color = [0, 0, 0], string $align = 'left', float $width = 0): void {
        if ($text === '') return;
        $fontObj = $this->fonts[$font];
        $w = $fontObj->width($text, $size);
        if ($align === 'center' && $width > 0) $x += ($width - $w) / 2;
        if ($align === 'right' && $width > 0) $x += $width - $w;
        $this->drawLine($x, $yTop, $text, $size, $font, $color);
    }

    private function wrap(string $text, float $size, string $font, float $width, ?float $firstWidth = null): array {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $paragraphs = explode("\n", $text);
        $lines = [];
        foreach ($paragraphs as $paragraph) {
            $paragraph = preg_replace('/[ \t]+/u', ' ', $paragraph) ?? $paragraph;
            $paragraph = trim($paragraph);
            if ($paragraph === '') { $lines[] = ''; continue; }
            $words = explode(' ', $paragraph);
            $line = '';
            $firstLine = true;
            foreach ($words as $word) {
                $limit = ($firstLine && $firstWidth !== null && $firstWidth > 0) ? $firstWidth : $width;
                $candidate = $line === '' ? $word : $line . ' ' . $word;
                if ($this->fonts[$font]->width($candidate, $size) <= $limit) {
                    $line = $candidate;
                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                    $firstLine = false;
                    $line = '';
                }
                $limit = $firstLine ? ($firstWidth ?? $width) : $width;
                if ($this->fonts[$font]->width($word, $size) <= $limit) {
                    $line = $word;
                    continue;
                }
                $chunk = '';
                foreach (dossier_chars($word) as $char) {
                    $test = $chunk . $char;
                    if ($chunk !== '' && $this->fonts[$font]->width($test, $size) > $limit) {
                        $lines[] = $chunk;
                        $firstLine = false;
                        $chunk = $char;
                        $limit = $width;
                    } else {
                        $chunk = $test;
                    }
                }
                $line = $chunk;
            }
            if ($line !== '') $lines[] = $line;
        }
        return $lines;
    }

    private function ensure(float $height): bool {
        if ($this->y + $height > self::PAGE_H - self::MB) {
            $this->addPage();
            return true;
        }
        return false;
    }

    private function write(string $text, float $size = 12, float $lineHeight = 17, float $indent = 0, string $align = 'justify', bool $bold = false, array $color = [0.08, 0.08, 0.09], float $spaceAfter = 4, float $firstIndent = 0): void {
        $font = $bold ? 'F2' : 'F1';
        $width = $this->contentW - $indent;
        $lines = $this->wrap($text, $size, $font, $width, $firstIndent > 0 ? $width - $firstIndent : null);
        foreach ($lines as $i => $line) {
            $this->ensure($lineHeight);
            $lineWidth = $width - ($i === 0 ? $firstIndent : 0);
            $x = self::ML + $indent + ($i === 0 ? $firstIndent : 0);
            if ($align === 'center') {
                $x = self::ML + $indent + max(0, ($lineWidth - $this->fonts[$font]->width($line, $size)) / 2);
            } elseif ($align === 'right') {
                $x = self::ML + $indent + max(0, $lineWidth - $this->fonts[$font]->width($line, $size));
            }
            $justify = $align === 'justify' && $i < count($lines) - 1;
            $this->drawLine($x, $this->y, $line, $size, $font, $color, $justify, $lineWidth);
            $this->y += $lineHeight;
        }
        $this->y += $spaceAfter;
    }

    private function heading(string $number, string $title, int $level = 1): void {
        $text = trim($number . ' ' . $title);
        if ($level === 1 && $this->y > self::MT + 6) $this->addPage();
        $size = $level === 1 ? 14 : 12;
        $lh = $level === 1 ? 20 : 17;
        $this->ensure($lh + 24);
        if ($level === 1) $text = dossier_upper($text);
        $this->write($text, $size, $lh, 0, 'left', true, [0.06, 0.06, 0.07], $level === 1 ? 9 : 6);
        $this->tocEntries[] = ['level' => $level, 'text' => $text, 'page' => count($this->pages)];
    }

    private function appendixHeading(string $letter, string $title): void {
        if ($this->y > self::MT + 6) $this->addPage();
        $text = 'Приложение ' . $letter . '. ' . $title;
        $this->write(dossier_upper($text), 13, 19, 0, 'center', true, [0.06, 0.06, 0.07], 10);
        $this->tocEntries[] = ['level' => 1, 'text' => $text, 'page' => count($this->pages)];
    }

    private function table(array $headers, array $rows, array $widths, float $size = 8.5, array $options = []): void {
        if (!$headers || !$rows) return;
        $pad = (float)($options['padding'] ?? 3.2);
        $lineH = $size * 1.28;
        $maxLines = (int)($options['max_lines'] ?? 12);
        $linkCols = array_map('intval', (array)($options['link_cols'] ?? []));
        $sum = array_sum($widths) ?: 1;
        $colWidths = [];
        foreach ($widths as $w) $colWidths[] = $this->contentW * ((float)$w / $sum);

        $cellLines = function (string $text, int $col) use ($size, $colWidths, $pad, $maxLines): array {
            $lines = $this->wrap($text, $size, 'F1', max(8, $colWidths[$col] - $pad * 2));
            if (count($lines) > $maxLines) {
                $lines = array_slice($lines, 0, $maxLines);
                $lines[$maxLines - 1] = dossier_cut($lines[$maxLines - 1], 120) . '…';
            }
            return $lines ?: [''];
        };
        $headerLines = [];
        $headerHeight = 0;
        foreach ($headers as $i => $header) {
            $lines = $this->wrap($header, $size, 'F2', max(8, $colWidths[$i] - $pad * 2));
            $headerLines[$i] = $lines;
            $headerHeight = max($headerHeight, count($lines) * $lineH + $pad * 2);
        }

        $drawHeader = function () use ($headers, $headerLines, $colWidths, $headerHeight, $pad, $lineH, $size): void {
            $x = self::ML;
            foreach ($headers as $i => $header) {
                $this->rect($x, $this->y, $colWidths[$i], $headerHeight, [0.90, 0.92, 0.95], [0.55, 0.58, 0.62], 0.4);
                $ty = $this->y + $pad;
                foreach ($headerLines[$i] as $line) {
                    $this->text($x + $pad, $ty, $line, $size, 'F2', [0.10, 0.12, 0.15]);
                    $ty += $lineH;
                }
                $x += $colWidths[$i];
            }
            $this->y += $headerHeight;
        };

        $this->ensure($headerHeight + $lineH + $pad * 2);
        $drawHeader();
        $rowIndex = 0;
        foreach ($rows as $row) {
            $cells = [];
            $rowHeight = 0;
            foreach ($colWidths as $i => $width) {
                $text = (string)($row[$i] ?? '');
                $lines = $cellLines($text, $i);
                $cells[$i] = $lines;
                $rowHeight = max($rowHeight, count($lines) * $lineH + $pad * 2);
            }
            if ($this->y + $rowHeight > self::PAGE_H - self::MB) {
                $this->addPage();
                $drawHeader();
            }
            $x = self::ML;
            $fill = $rowIndex % 2 === 1 ? [0.972, 0.976, 0.985] : null;
            foreach ($colWidths as $i => $width) {
                $this->rect($x, $this->y, $width, $rowHeight, $fill, [0.62, 0.65, 0.69], 0.35);
                $ty = $this->y + $pad;
                foreach ($cells[$i] as $line) {
                    $this->text($x + $pad, $ty, $line, $size, 'F1', [0.10, 0.10, 0.12]);
                    $ty += $lineH;
                }
                $raw = (string)($row[$i] ?? '');
                if (in_array($i, $linkCols, true) && preg_match('~^https?://~i', $raw)) {
                    $this->addLink($x + $pad, $this->y + $pad, $width - $pad * 2, $rowHeight - $pad, $raw);
                }
                $x += $width;
            }
            $this->y += $rowHeight;
            $rowIndex++;
        }
        $this->y += 6;
    }

    private function addLink(float $x, float $yTop, float $w, float $h, string $url): void {
        if ($this->current < 0) return;
        $y1 = self::PAGE_H - $yTop - $h;
        $y2 = self::PAGE_H - $yTop;
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $url);
        $this->pages[$this->current]['annots'][] = '<< /Type /Annot /Subtype /Link /Rect [' . $this->fmt($x) . ' ' . $this->fmt($y1) . ' ' . $this->fmt($x + $w) . ' ' . $this->fmt($y2) . '] /Border [0 0 0] /A << /S /URI /URI (' . $escaped . ') >> >>';
    }

    private function kvTable(array $pairs, float $size = 10.5): void {
        $rows = [];
        foreach ($pairs as $label => $value) $rows[] = [(string)$label, (string)$value];
        $this->table(['Параметр', 'Значение'], $rows, [0.30, 0.70], $size, ['padding' => 4.0, 'max_lines' => 8]);
    }

    private function bullets(array $items, float $size = 11, float $lineH = 16.5): void {
        foreach ($items as $item) {
            $item = trim((string)$item);
            if ($item === '') continue;
            $lines = $this->wrap($item, $size, 'F1', $this->contentW - 16);
            $this->ensure(count($lines) * $lineH + 2);
            $this->drawLine(self::ML, $this->y, '—', $size, 'F1', [0.25, 0.25, 0.28]);
            foreach ($lines as $i => $line) {
                $this->ensure($lineH);
                $this->drawLine(self::ML + 16, $this->y, $line, $size, 'F1', [0.10, 0.10, 0.12], $i < count($lines) - 1, $this->contentW - 16);
                $this->y += $lineH;
            }
            $this->y += 2;
        }
        $this->y += 4;
    }

    private function callout(string $title, string $text, array $accent = [0.18, 0.36, 0.65]): void {
        $innerWidth = $this->contentW - 22;
        $titleLines = $this->wrap($title, 10.5, 'F2', $innerWidth);
        $textLines = $this->wrap($text, 10, 'F1', $innerWidth);
        $height = 12 + count($titleLines) * 15 + count($textLines) * 14.5;
        if ($this->y + $height + 8 > self::PAGE_H - self::MB) $this->addPage();
        $yTop = $this->y;
        $this->rect(self::ML, $yTop, $this->contentW, $height, [0.965, 0.972, 0.985], null);
        $this->rect(self::ML, $yTop, 3.2, $height, $accent, null);
        $ty = $yTop + 8;
        foreach ($titleLines as $line) {
            $this->text(self::ML + 14, $ty, $line, 10.5, 'F2', [0.12, 0.16, 0.22]);
            $ty += 15;
        }
        foreach ($textLines as $line) {
            $this->text(self::ML + 14, $ty, $line, 10, 'F1', [0.16, 0.17, 0.20]);
            $ty += 14.5;
        }
        $this->y = $yTop + $height + 10;
    }

    private function barChart(array $items): void {
        if (!$items) return;
        $max = 1;
        foreach ($items as $item) $max = max($max, (int)($item['count'] ?? 0));
        $rowH = 22;
        $height = count($items) * $rowH + 8;
        $this->ensure($height);
        $barX = self::ML + 150;
        $barW = $this->contentW - 220;
        foreach ($items as $item) {
            $label = (string)($item['label'] ?? '');
            $count = (int)($item['count'] ?? 0);
            $color = $this->hexColor((string)($item['color'] ?? '#6e7681'));
            $this->text(self::ML, $this->y + 4, $label, 9.5, 'F1', [0.15, 0.16, 0.19]);
            $this->rect($barX, $this->y + 3, $barW, 10, [0.93, 0.94, 0.96], null);
            $this->rect($barX, $this->y + 3, max(1, $barW * ($count / $max)), 10, $color, null);
            $this->text($barX + $barW + 10, $this->y + 4, (string)$count, 9.5, 'F2', [0.15, 0.16, 0.19]);
            $this->y += $rowH;
        }
        $this->y += 8;
    }

    private function hexColor(string $hex): array {
        $hex = ltrim(trim($hex), '#');
        if (strlen($hex) === 3) $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        if (!preg_match('/^[0-9a-f]{6}$/i', $hex)) return [0.4, 0.4, 0.4];
        return [hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255];
    }

    private function field(array $record, string $key, string $default = ''): string {
        $value = $record[$key] ?? $default;
        return is_scalar($value) ? (string)$value : $default;
    }

    private function profileSummary(array $record, int $limit = 150): string {
        $name = trim($this->field($record, 'display_name'));
        if ($name === '') $name = $this->field($record, 'username');
        $bio = trim($this->field($record, 'bio'));
        $extra = [];
        $followers = $record['followers'] ?? null;
        if ($followers !== null && $followers !== '' && (int)$followers > 0) $extra[] = 'аудитория: ' . (int)$followers;
        $created = $this->field($record, 'created_at');
        if ($created !== '') $extra[] = 'создан: ' . dossier_local($created);
        $text = $name;
        if ($bio !== '') $text .= '. ' . dossier_cut($bio, $limit);
        if ($extra) $text .= ' (' . implode(', ', $extra) . ')';
        return $text;
    }

    private function recordRows(array $records, bool $withReason): array {
        $rows = [];
        foreach ($records as $record) {
            $reason = $this->field($record, 'evidence');
            $note = $this->field($record, 'note');
            if ($note !== '' && $note !== $reason) $reason .= ' ' . $note;
            $rows[] = [
                $this->field($record, 'platform'),
                '@' . $this->field($record, 'username'),
                $withReason ? dossier_cut($reason, 190) : $this->profileSummary($record, 150),
                $this->field($record, 'url'),
                $this->field($record, 'checked_at_local'),
            ];
        }
        return $rows;
    }

    /* ----------------------------- Документ ----------------------------- */

    public function render(): string {
        $this->build(null, false);
        $pages = array_map(static fn(array $entry): int => (int)($entry['page'] ?? 0), $this->tocEntries);
        return $this->build($pages, true);
    }

    private function build(?array $tocPages, bool $assemble): string {
        $this->pages = [];
        $this->current = -1;
        $this->tocEntries = [];
        $this->y = self::MT;
        foreach ($this->fonts as $font) $font->resetUsage();

        $this->drawTitlePage();
        $this->drawToc($tocPages);
        $this->drawSections();
        $this->addPageNumbers();
        return $assemble ? $this->assemble() : '';
    }

    private function drawTitlePage(): void {
        $this->addPage();
        $d = $this->dossier;
        $this->text(self::ML, 76, 'KASPAROV OSINT · CASEBOOK', 10.5, 'F2', [0.22, 0.30, 0.42], 'left');
        $this->text(self::ML, 92, 'Автоматизированная система анализа открытых источников', 9.5, 'F1', [0.35, 0.38, 0.44]);
        $this->line(self::ML, 112, self::PAGE_W - self::MR, 112, [0.55, 0.60, 0.68], 0.7);

        $this->text(self::ML, 180, 'ОТЧЁТ', 26, 'F2', [0.07, 0.09, 0.13], 'center', $this->contentW);
        $this->text(self::ML, 214, 'О РЕЗУЛЬТАТАХ ПОИСКА', 17, 'F2', [0.10, 0.13, 0.18], 'center', $this->contentW);
        $this->text(self::ML, 238, 'В ОТКРЫТЫХ ИСТОЧНИКАХ', 17, 'F2', [0.10, 0.13, 0.18], 'center', $this->contentW);
        $this->text(self::ML, 282, 'ИНФОРМАЦИОННОЕ ДОСЬЕ', 19, 'F2', [0.13, 0.29, 0.52], 'center', $this->contentW);

        $boxTop = 330;
        $boxH = 150;
        $this->rect(self::ML, $boxTop, $this->contentW, $boxH, [0.965, 0.972, 0.985], [0.72, 0.76, 0.82], 0.6);
        $target = dossier_cut($this->field($d, 'target'), 70);
        $this->text(self::ML + 18, $boxTop + 18, 'Объект исследования', 9.5, 'F1', [0.35, 0.38, 0.44]);
        $this->text(self::ML + 18, $boxTop + 34, $target, 17, 'F2', [0.08, 0.10, 0.15]);
        $kindLabel = ['username' => 'Поиск по username и публичным профилям', 'domain' => 'Инфраструктура домена', 'hunter' => 'Деловые контакты (Hunter/PyHunter)'][(string)($d['kind'] ?? '')] ?? 'Открытые источники';
        $this->text(self::ML + 18, $boxTop + 66, 'Тип исследования: ' . $kindLabel, 10, 'F1', [0.18, 0.20, 0.24]);
        $this->text(self::ML + 18, $boxTop + 84, 'Идентификатор дела: ' . $this->field($d, 'id'), 9, 'F1', [0.30, 0.32, 0.36]);
        $this->text(self::ML + 18, $boxTop + 102, 'Дата формирования: ' . $this->field($d, 'generated_at_local') . ' (' . $this->field($d, 'timezone') . ')', 10, 'F1', [0.18, 0.20, 0.24]);
        $this->text(self::ML + 18, $boxTop + 120, 'Проверено платформ: ' . (int)($d['summary']['platforms_checked'] ?? 0) . ' · источников: ' . (int)($d['summary']['sources'] ?? 0), 10, 'F1', [0.18, 0.20, 0.24]);

        $meta = is_array($d['meta'] ?? null) ? $d['meta'] : [];
        $operator = trim((string)($meta['operator'] ?? ''));
        $this->text(self::ML, 530, 'Исполнитель: ' . ($operator !== '' ? $operator : '____________________________'), 10.5, 'F1', [0.16, 0.18, 0.22]);
        $this->text(self::ML, 550, 'Документ подготовлен по открытым источникам и требует проверки перед принятием решений.', 9, 'F1', [0.36, 0.38, 0.42]);

        $this->text(self::ML, 740, '2026', 11, 'F1', [0.20, 0.22, 0.26], 'center', $this->contentW);
        $this->text(self::ML, 758, 'Документ содержит только общедоступные сведения', 8, 'F1', [0.45, 0.47, 0.50], 'center', $this->contentW);
        $this->y = self::PAGE_H;
    }

    private function drawToc(?array $pages): void {
        $this->addPage();
        $this->text(self::ML, 70, 'СОДЕРЖАНИЕ', 15, 'F2', [0.07, 0.09, 0.13], 'center', $this->contentW);
        $this->y = 100;
        $lineH = 21;
        foreach ($this->tocPlan as $index => $entry) {
            [$level, $text] = $entry;
            $page = $pages[$index] ?? null;
            $pageText = $page !== null && $page > 0 ? (string)$page : '00';
            $indent = $level === 1 ? 0 : 22;
            $size = $level === 1 ? 10.5 : 10;
            $font = $level === 1 ? 'F2' : 'F1';
            $textWidth = $this->fonts[$font]->width($text, $size);
            $pageWidth = $this->fonts[$font]->width($pageText, $size);
            $available = $this->contentW - $indent - $textWidth - $pageWidth - 16;
            $dotWidth = max(1.0, $this->fonts['F1']->width('.', $size));
            $dots = str_repeat('.', max(3, (int)floor($available / $dotWidth)));
            $this->text(self::ML + $indent, $this->y, $text, $size, $font, [0.10, 0.11, 0.14]);
            $this->text(self::ML + $indent + $textWidth + 8, $this->y, $dots, $size, 'F1', [0.55, 0.57, 0.60]);
            $this->text(self::ML + $this->contentW - $pageWidth, $this->y, $pageText, $size, 'F1', [0.10, 0.11, 0.14]);
            $this->y += $lineH;
        }
        $this->y += 12;
        $this->text(self::ML, $this->y, 'Нумерация страниц соответствует PDF; титульный лист не нумеруется.', 8.5, 'F1', [0.42, 0.44, 0.48]);
        $this->y = self::PAGE_H;
    }

    private function drawSections(): void {
        $kind = (string)($this->dossier['kind'] ?? 'username');
        if ($kind === 'domain') {
            $this->drawDomainSections();
            return;
        }
        if ($kind === 'hunter') {
            $this->drawHunterSections();
            return;
        }
        $this->drawUsernameSections();
    }

    private function drawUsernameSections(): void {
        $d = $this->dossier;
        $kind = (string)($d['kind'] ?? 'username');
        $summary = is_array($d['summary'] ?? null) ? $d['summary'] : [];
        $categories = is_array($d['categories'] ?? null) ? $d['categories'] : [];
        $notes = is_array($d['notes'] ?? null) ? $d['notes'] : [];
        $limitations = is_array($d['limitations'] ?? null) ? $d['limitations'] : [];
        $sources = is_array($d['sources'] ?? null) ? $d['sources'] : [];
        $similar = is_array($d['similar_profiles'] ?? null) ? $d['similar_profiles'] : [];
        $comparison = is_array($d['comparison'] ?? null) ? $d['comparison'] : [];
        $records = is_array($d['records'] ?? null) ? $d['records'] : [];

        // 1. Общие сведения
        $this->heading('1', 'Общие сведения', 1);
        $this->write('Настоящее досье сформировано автоматизированной системой по общедоступным страницам и публичным API. Документ содержит структурированные сведения об объекте, перечень проверенных платформ, ссылки на источники и время проверки.', 12, 18, 0, 'justify', false, [0.10, 0.10, 0.12], 6, 35);
        $pairs = [
            'Объект исследования' => $this->field($d, 'target'),
            'Тип исследования' => $kind === 'username' ? 'Публичные профили и социальные платформы' : ($kind === 'domain' ? 'Инфраструктура домена' : 'Деловые контакты'),
            'Режим проверки' => (string)($d['mode'] ?? 'full') === 'exact' ? 'Только точное совпадение' : 'Точное совпадение и похожие username',
            'Дата и время (МСК)' => $this->field($d, 'generated_at_local'),
            'Часовой пояс' => $this->field($d, 'timezone'),
            'Идентификатор дела' => $this->field($d, 'id'),
            'Исполнитель' => (string)(($d['meta']['operator'] ?? '') ?: 'не указан'),
            'Проверено платформ' => (string)(int)($summary['platforms_checked'] ?? 0),
            'Источников в перечне' => (string)(int)($summary['sources'] ?? 0),
            'Стоимость формирования' => (int)(($d['meta']['quota_request_cost'] ?? 0)) > 0 ? (int)$d['meta']['quota_request_cost'] . ' запроса ежедневного лимита' : '—',
            'Длительность сбора' => number_format(((int)($summary['duration_ms'] ?? 0)) / 1000, 1, ',', ' ') . ' с',
        ];
        $this->kvTable($pairs, 10);
        $this->callout('Важно', 'Совпадение username не устанавливает личность. Записи категорий «Вероятно» и «Не удалось проверить» требуют ручной верификации. Документ не является юридическим доказательством тождества.', [0.65, 0.42, 0.12]);

        // 2. Методика
        $this->heading('2', 'Методика и классификация', 1);
        $this->write('Поиск выполняется по публичным страницам профилей и официальным открытым API. Для каждого источника фиксируются URL, метод проверки, HTTP-код и время. Автоматически проверяются точное написание username, варианты с разделителями и близкие имена, найденные поисковыми API.', 12, 18, 0, 'justify', false, [0.10, 0.10, 0.12], 6, 35);
        $this->write('Категории достоверности:', 11.5, 17, 0, 'left', true, [0.10, 0.10, 0.12], 4);
        $criteria = [
            ['Подтверждено', 'Официальный публичный API или авторитетная страница вернули точное совпадение username.', (string)(int)($summary['confirmed'] ?? 0)],
            ['Вероятно', 'Публичная страница существует и содержит признаки профиля, но точное совпадение не подтверждено API.', (string)(int)($summary['probable'] ?? 0)],
            ['Не найдено', 'Источник ответил 404/410 или явным сообщением об отсутствии профиля.', (string)(int)($summary['not_found'] ?? 0)],
            ['Не удалось проверить', 'Капча, вход, лимит запросов, ошибка сети или защита от автоматического доступа.', (string)(int)($summary['unchecked'] ?? 0)],
        ];
        $this->table(['Категория', 'Критерий', 'Кол-во'], $criteria, [0.20, 0.68, 0.12], 9.5, ['padding' => 4, 'max_lines' => 6]);
        $this->barChart(is_array($d['visualization']['categories'] ?? null) ? $d['visualization']['categories'] : []);
        $this->write('Платформы с антибот-защитой (X/Twitter, Facebook, Threads, LinkedIn и аналогичные) не обходятся. Они включаются в перечень с категорией «Не удалось проверить» и ссылкой для ручной проверки.', 11, 17, 0, 'justify', false, [0.10, 0.10, 0.12], 4, 35);

        // 3. Результаты
        $this->heading('3', 'Результаты поиска', 1);
        $this->write('Ниже приведены результаты по категориям. Для каждой записи указаны платформа, username, ссылка и время проверки. Полный перечень источников — в разделе 6.', 12, 18, 0, 'justify', false, [0.10, 0.10, 0.12], 6, 35);

        $categoryOrder = [
            ['confirmed', '3.1', 'Подтверждено', false],
            ['probable', '3.2', 'Вероятно', false],
            ['not_found', '3.3', 'Не найдено', true],
            ['unchecked', '3.4', 'Не удалось проверить', true],
        ];
        foreach ($categoryOrder as [$key, $num, $label, $withReason]) {
            $this->heading($num, $label, 2);
            $list = is_array($categories[$key] ?? null) ? $categories[$key] : [];
            if (!$list) {
                $this->write('Записи отсутствуют.', 11, 17, 0, 'left', false, [0.35, 0.37, 0.40], 4);
                continue;
            }
            $headers = ['Платформа', 'Username', $withReason ? 'Причина / статус' : 'Имя и описание', 'Ссылка', 'Проверено'];
            $this->table($headers, $this->recordRows($list, $withReason), [0.17, 0.16, 0.30, 0.27, 0.10], 8.2, ['padding' => 2.8, 'max_lines' => 9, 'link_cols' => [3]]);
        }

        // 4. Похожие профили
        $this->heading('4', 'Похожие профили', 1);
        $this->write('В раздел включены профили, найденные по вариантам написания username и через поисковые API. Процент показывает сходство написания с исходным запросом; он не является вероятностью принадлежности одному человеку.', 12, 18, 0, 'justify', false, [0.10, 0.10, 0.12], 6, 35);
        if (!$similar) {
            $this->write('Похожие публичные профили не обнаружены или режим поиска ограничен точным совпадением.', 11, 17, 0, 'left', false, [0.35, 0.37, 0.40], 4);
        } else {
            $rows = [];
            foreach ($similar as $item) {
                $rows[] = [
                    $this->field($item, 'platform'),
                    '@' . $this->field($item, 'username'),
                    (int)($item['similarity'] ?? 0) . '%',
                    $this->field($item, 'reason'),
                    $this->field($item, 'url'),
                ];
            }
            $this->table(['Платформа', 'Username', 'Сходство', 'Основание', 'Ссылка'], $rows, [0.15, 0.17, 0.09, 0.33, 0.26], 8.2, ['padding' => 2.8, 'max_lines' => 7, 'link_cols' => [4]]);
        }

        // 5. Сравнение
        $this->heading('5', 'Сравнение найденных публичных профилей', 1);
        $this->write((string)($comparison['conclusion'] ?? 'Недостаточно данных для сравнения.'), 12, 18, 0, 'justify', false, [0.10, 0.10, 0.12], 6, 35);
        $profiles = is_array($comparison['profiles'] ?? null) ? $comparison['profiles'] : [];
        if ($profiles) {
            $this->write('Оценка соответствия запросу:', 11, 17, 0, 'left', true, [0.10, 0.10, 0.12], 3);
            $rows = [];
            foreach (array_slice($profiles, 0, 25) as $profile) {
                $rows[] = [
                    $this->field($profile, 'display_name') . ' (' . $this->field($profile, 'username') . ')',
                    $this->field($profile, 'platform'),
                    (int)($profile['match_score'] ?? 0) . '%',
                    implode('; ', array_map('strval', (array)($profile['signals'] ?? []))),
                ];
            }
            $this->table(['Профиль', 'Платформа', 'Совпадение', 'Признаки'], $rows, [0.31, 0.15, 0.11, 0.43], 8.4, ['padding' => 3, 'max_lines' => 6]);
        }
        $pairs = is_array($comparison['pairs'] ?? null) ? $comparison['pairs'] : [];
        if ($pairs) {
            $this->write('Попарное сравнение профилей:', 11, 17, 0, 'left', true, [0.10, 0.10, 0.12], 3);
            $rows = [];
            foreach (array_slice($pairs, 0, 15) as $pair) {
                $rows[] = [
                    (string)($pair['a'] ?? ''),
                    (string)($pair['b'] ?? ''),
                    (int)($pair['score'] ?? 0) . '%',
                    implode('; ', array_map('strval', (array)($pair['matched'] ?? []))),
                ];
            }
            $this->table(['Профиль A', 'Профиль B', 'Балл', 'Совпавшие признаки'], $rows, [0.26, 0.26, 0.09, 0.39], 8.4, ['padding' => 3, 'max_lines' => 5]);
        }
        $clusters = is_array($comparison['clusters'] ?? null) ? $comparison['clusters'] : [];
        if ($clusters) {
            $this->write('Группы сходства:', 11, 17, 0, 'left', true, [0.10, 0.10, 0.12], 3);
            foreach ($clusters as $cluster) {
                $this->write('Группа ' . (string)($cluster['id'] ?? '') . ' · средний балл ' . (int)($cluster['score'] ?? 0) . '%', 10.5, 16, 0, 'left', true, [0.12, 0.14, 0.18], 2);
                $members = [];
                foreach ((array)($cluster['members'] ?? []) as $member) {
                    $members[] = (string)($member['platform'] ?? '') . ' · @' . (string)($member['username'] ?? '') . ' — ' . (string)($member['url'] ?? '');
                }
                $this->bullets($members, 10, 15);
                $this->write((string)($cluster['note'] ?? ''), 9.5, 14.5, 0, 'left', false, [0.38, 0.40, 0.44], 4);
            }
        }
        $this->callout('Вывод по сравнению', 'Совокупность признаков (username, имя, описание, аватар, взаимные ссылки) используется как ориентир для дальнейшей проверки. Для подтверждения тождества необходимы независимые юридически значимые данные.', [0.20, 0.42, 0.30]);

        // 6. Источники
        $this->heading('6', 'Источники, ссылки и время проверки', 1);
        $this->write('Перечень содержит уникальные источники, использованные при формировании досье. Время указано в часовом поясе ' . $this->field($d, 'timezone') . '. Ссылки кликабельны в PDF.', 12, 18, 0, 'justify', false, [0.10, 0.10, 0.12], 6, 35);
        if ($sources) {
            $rows = [];
            foreach ($sources as $source) {
                $rows[] = [
                    (string)($source['n'] ?? ''),
                    (string)($source['source'] ?? ''),
                    (string)($source['method'] ?? ''),
                    (string)($source['url'] ?? ''),
                    (string)($source['checked_at_local'] ?? ''),
                    (int)($source['http_code'] ?? 0) > 0 ? (string)(int)$source['http_code'] : '—',
                ];
            }
            $this->table(['№', 'Источник', 'Метод', 'Ссылка', 'Время (МСК)', 'HTTP'], $rows, [0.05, 0.19, 0.14, 0.42, 0.13, 0.07], 7.6, ['padding' => 2.4, 'max_lines' => 10, 'link_cols' => [3]]);
        } else {
            $this->write('Источники не зафиксированы.', 11, 17, 0, 'left');
        }

        // 7. Ограничения
        $this->heading('7', 'Ограничения и правовые примечания', 1);
        $this->bullets(array_merge($notes, $limitations), 10.5, 16);
        $this->write('Документ подготовлен для законной проверки публичной информации. Не используйте его для преследования, дискриминации, мошенничества или иного нарушения прав граждан. Обработка персональных данных должна соответствовать применимому законодательству.', 10.5, 16, 0, 'justify', false, [0.30, 0.31, 0.34], 10, 35);
        $this->y += 8;
        $this->write('Исполнитель: ______________________________ / ______________________________ /', 10.5, 20, 0, 'left', false, [0.12, 0.12, 0.15]);
        $this->write('Дата: «____» ________________ 20____ г.', 10.5, 20, 0, 'left', false, [0.12, 0.12, 0.15]);
        $this->write('Документ сформирован автоматически. Перед передачей заказчику проверьте выводы и подпишите документ.', 8.8, 14, 0, 'left', false, [0.40, 0.42, 0.46]);

        // Приложение А
        $this->appendixHeading('А', 'Матрица проверки платформ');
        $this->write('Полный перечень проверенных платформ и итоговый статус каждой проверки. HTTP-код «—» означает DNS-запрос, ручную проверку или отсутствие ответа.', 10.5, 16, 0, 'justify', false, [0.12, 0.13, 0.16], 5, 35);
        $matrix = [];
        foreach ($records as $record) {
            $matrix[] = [
                $this->field($record, 'platform'),
                $this->field($record, 'group'),
                dossier_category_label((string)($record['category'] ?? 'unchecked')),
                (int)($record['http_code'] ?? 0) > 0 ? (string)(int)$record['http_code'] : '—',
                $this->field($record, 'checked_at_local'),
            ];
        }
        if ($matrix) {
            $this->table(['Платформа', 'Группа', 'Категория', 'HTTP', 'Проверено'], $matrix, [0.24, 0.22, 0.24, 0.08, 0.22], 8.0, ['padding' => 2.6, 'max_lines' => 5]);
        }
        $this->y += 6;
        $this->write('Конец документа', 9, 14, 0, 'center', false, [0.45, 0.47, 0.50]);
    }

    private function drawSignature(): void {
        $this->y += 6;
        $this->write('Исполнитель: ______________________________ / ______________________________ /', 10.5, 20, 0, 'left', false, [0.12, 0.12, 0.15]);
        $this->write('Дата: «____» ________________ 20____ г.', 10.5, 20, 0, 'left', false, [0.12, 0.12, 0.15]);
        $this->write('Документ сформирован автоматически. Перед передачей заказчику проверьте выводы и подпишите документ.', 8.8, 14, 0, 'left', false, [0.40, 0.42, 0.46]);
    }

    private function drawDomainSections(): void {
        $d = $this->dossier;
        $summary = is_array($d['summary'] ?? null) ? $d['summary'] : [];
        $records = is_array($d['records'] ?? null) ? $d['records'] : [];
        $sources = is_array($d['sources'] ?? null) ? $d['sources'] : [];
        $notes = is_array($d['notes'] ?? null) ? $d['notes'] : [];
        $limitations = is_array($d['limitations'] ?? null) ? $d['limitations'] : [];

        $this->heading('1', 'Общие сведения', 1);
        $this->write('Досье содержит сводку публичных DNS-записей домена. Данные описывают техническую инфраструктуру и не являются сведениями о владельце домена.', 12, 18, 0, 'justify', false, [0.10, 0.10, 0.12], 6, 35);
        $this->kvTable([
            'Домен' => $this->field($d, 'target'),
            'Тип исследования' => 'Инфраструктура домена',
            'Дата и время (МСК)' => $this->field($d, 'generated_at_local'),
            'Идентификатор дела' => $this->field($d, 'id'),
            'Исполнитель' => (string)(($d['meta']['operator'] ?? '') ?: 'не указан'),
            'Проверено типов записей' => (string)(int)($summary['platforms_checked'] ?? 0),
            'Источников в перечне' => (string)(int)($summary['sources'] ?? 0),
        ], 10);
        $this->callout('Ограничение', 'DNS-записи могут меняться и не указывают на конкретное лицо. Для атрибуции домена требуются регистрационные и договорные данные.', [0.65, 0.42, 0.12]);

        $this->heading('2', 'Методика проверки', 1);
        $this->write('Выполняются публичные DNS-запросы типов A/AAAA, MX, TXT, NS и CNAME. Для каждой группы фиксируются значения, статус и время проверки. Дополнительные сведения доступны по ссылкам на публичный DNS-резолвер.', 12, 18, 0, 'justify', false, [0.10, 0.10, 0.12], 6, 35);

        $this->heading('3', 'Результаты DNS', 1);
        $rows = [];
        foreach ($records as $record) {
            $fields = is_array($record['fields'] ?? null) ? $record['fields'] : [];
            $parts = [];
            foreach ($fields as $label => $value) $parts[] = $label . ': ' . $value;
            $rows[] = [
                $this->field($record, 'display_name'),
                implode('; ', $parts),
                dossier_category_label((string)($record['category'] ?? 'unchecked')),
                $this->field($record, 'url'),
                $this->field($record, 'checked_at_local'),
            ];
        }
        if ($rows) {
            $this->table(['Запись', 'Значение', 'Статус', 'Ссылка', 'Проверено'], $rows, [0.20, 0.38, 0.12, 0.20, 0.10], 8.2, ['padding' => 3, 'max_lines' => 9, 'link_cols' => [3]]);
        } else {
            $this->write('Записи не обнаружены.', 11, 17, 0, 'left');
        }

        $this->heading('4', 'Источники и время проверки', 1);
        $this->drawSourcesTable($sources);

        $this->heading('5', 'Ограничения и примечания', 1);
        $this->bullets(array_merge($notes, $limitations), 10.5, 16);
        $this->write('Используйте сведения только для законной проверки инфраструктуры. Обработка персональных данных должна соответствовать применимому законодательству.', 10.5, 16, 0, 'justify', false, [0.30, 0.31, 0.34], 8, 35);
        $this->drawSignature();

        $this->appendixHeading('А', 'Матрица проверки');
        $this->write('Перечень проверенных типов DNS-записей и итоговые статусы.', 10.5, 16, 0, 'justify', false, [0.12, 0.13, 0.16], 5, 35);
        $matrix = [];
        foreach ($records as $record) {
            $matrix[] = [
                $this->field($record, 'display_name'),
                $this->field($record, 'group'),
                dossier_category_label((string)($record['category'] ?? 'unchecked')),
                $this->field($record, 'checked_at_local'),
            ];
        }
        if ($matrix) $this->table(['Запись', 'Группа', 'Категория', 'Проверено'], $matrix, [0.34, 0.24, 0.22, 0.20], 8.4, ['padding' => 3, 'max_lines' => 5]);
    }

    private function drawHunterSections(): void {
        $d = $this->dossier;
        $summary = is_array($d['summary'] ?? null) ? $d['summary'] : [];
        $records = is_array($d['records'] ?? null) ? $d['records'] : [];
        $sources = is_array($d['sources'] ?? null) ? $d['sources'] : [];
        $notes = is_array($d['notes'] ?? null) ? $d['notes'] : [];
        $limitations = is_array($d['limitations'] ?? null) ? $d['limitations'] : [];

        $this->heading('1', 'Общие сведения', 1);
        $this->write('Досье содержит публичные деловые контакты-кандидаты, полученные через Hunter.io (совместимо с PyHunter). Результаты являются предварительными и требуют перепроверки.', 12, 18, 0, 'justify', false, [0.10, 0.10, 0.12], 6, 35);
        $this->kvTable([
            'Домен' => $this->field($d, 'target'),
            'Тип исследования' => 'Деловые контакты',
            'Дата и время (МСК)' => $this->field($d, 'generated_at_local'),
            'Идентификатор дела' => $this->field($d, 'id'),
            'Исполнитель' => (string)(($d['meta']['operator'] ?? '') ?: 'не указан'),
            'Найдено контактов' => (string)(int)($summary['probable'] ?? 0),
        ], 10);
        $this->callout('Правовое примечание', 'Используйте контакты только для законной деловой коммуникации. Не допускайте массовых рассылок и обработки данных без правового основания.', [0.65, 0.42, 0.12]);

        $this->heading('2', 'Методика проверки', 1);
        $this->write('Запрос выполняется к официальному API Hunter.io. Указываются тип адреса, отдел, должность и заявленная уверенность провайдера. Система не отправляет письма и не проверяет существование ящика.', 12, 18, 0, 'justify', false, [0.10, 0.10, 0.12], 6, 35);

        $this->heading('3', 'Деловые контакты', 1);
        if ($records) {
            $rows = [];
            foreach ($records as $record) {
                $fields = is_array($record['fields'] ?? null) ? $record['fields'] : [];
                $rows[] = [
                    (string)($fields['Email'] ?? $this->field($record, 'display_name')),
                    (string)($fields['Тип'] ?? ''),
                    trim((string)($fields['Отдел'] ?? '') . ' ' . (string)($fields['Должность'] ?? '')),
                    (string)($fields['Уверенность'] ?? ''),
                    $this->field($record, 'url'),
                    $this->field($record, 'checked_at_local'),
                ];
            }
            $this->table(['Email', 'Тип', 'Отдел / должность', 'Уверенность', 'Ссылка', 'Проверено'], $rows, [0.24, 0.10, 0.22, 0.10, 0.22, 0.12], 8.2, ['padding' => 2.8, 'max_lines' => 6, 'link_cols' => [4]]);
        } else {
            $this->write('Контакты не найдены или провайдер не настроен.', 11, 17, 0, 'left', false, [0.35, 0.37, 0.40]);
        }

        $this->heading('4', 'Источники и время проверки', 1);
        $this->drawSourcesTable($sources);

        $this->heading('5', 'Ограничения и примечания', 1);
        $this->bullets(array_merge($notes, $limitations), 10.5, 16);
        $this->drawSignature();

        $this->appendixHeading('А', 'Матрица проверки');
        $this->write('Итоговые статусы источников, использованных для формирования досье.', 10.5, 16, 0, 'justify', false, [0.12, 0.13, 0.16], 5, 35);
        $matrix = [];
        foreach ($records as $record) {
            $matrix[] = [
                $this->field($record, 'display_name'),
                $this->field($record, 'group'),
                dossier_category_label((string)($record['category'] ?? 'unchecked')),
                $this->field($record, 'checked_at_local'),
            ];
        }
        if ($matrix) $this->table(['Контакт', 'Группа', 'Категория', 'Проверено'], $matrix, [0.34, 0.24, 0.22, 0.20], 8.4, ['padding' => 3, 'max_lines' => 5]);
    }

    private function drawSourcesTable(array $sources): void {
        if (!$sources) {
            $this->write('Источники не зафиксированы.', 11, 17, 0, 'left');
            return;
        }
        $rows = [];
        foreach ($sources as $source) {
            $rows[] = [
                (string)($source['n'] ?? ''),
                (string)($source['source'] ?? ''),
                (string)($source['method'] ?? ''),
                (string)($source['url'] ?? ''),
                (string)($source['checked_at_local'] ?? ''),
                (int)($source['http_code'] ?? 0) > 0 ? (string)(int)$source['http_code'] : '—',
            ];
        }
        $this->table(['№', 'Источник', 'Метод', 'Ссылка', 'Время (МСК)', 'HTTP'], $rows, [0.05, 0.19, 0.14, 0.42, 0.13, 0.07], 7.6, ['padding' => 2.4, 'max_lines' => 10, 'link_cols' => [3]]);
    }

    private function addPageNumbers(): void {
        $total = count($this->pages);
        if ($total < 2) return;
        $saved = $this->current;
        $savedY = $this->y;
        for ($i = 1; $i < $total; $i++) {
            $this->current = $i;
            $number = (string)($i + 1);
            $size = 9.5;
            $width = $this->fonts['F1']->width($number, $size);
            $this->drawLine((self::PAGE_W - $width) / 2, self::PAGE_H - 34, $number, $size, 'F1', [0.30, 0.32, 0.35]);
            $docId = substr((string)($this->dossier['id'] ?? ''), 0, 8);
            if ($docId !== '') {
                $this->drawLine(self::ML, self::PAGE_H - 34, 'Kasparov OSINT · ' . $docId, 7.5, 'F1', [0.55, 0.57, 0.60]);
            }
        }
        $this->current = $saved;
        $this->y = $savedY;
    }

    /* ----------------------------- Сборка PDF ----------------------------- */

    private function streamObject(string $data, bool $compress = true): string {
        if ($compress) {
            $z = gzcompress($data, 6);
            if (is_string($z)) {
                return '<< /Length ' . strlen($z) . ' /Filter /FlateDecode >>' . "\nstream\n" . $z . "\nendstream";
            }
        }
        return '<< /Length ' . strlen($data) . ' >>' . "\nstream\n" . $data . "\nendstream";
    }

    private function pdfString(string $value): string {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? $value;
        return '(' . str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $value) . ')';
    }

    private function assemble(): string {
        $objects = ['', '', '']; // 1 catalog, 2 pages, 3 info
        $add = static function (string $content) use (&$objects): int {
            $objects[] = $content;
            return count($objects);
        };

        $fontRefs = [];
        foreach (['F1' => 'DejaVuSerif', 'F2' => 'DejaVuSerif-Bold'] as $name => $baseFont) {
            $font = $this->fonts[$name];
            $toUnicode = $font->toUnicodeCMap();
            $toUnicodeId = $add($this->streamObject($toUnicode, true));
            $fileData = $font->data;
            $compressed = gzcompress($fileData, 6);
            if (is_string($compressed)) {
                $fileId = $add('<< /Length ' . strlen($compressed) . ' /Length1 ' . strlen($fileData) . ' /Filter /FlateDecode >>' . "\nstream\n" . $compressed . "\nendstream");
            } else {
                $fileId = $add('<< /Length ' . strlen($fileData) . ' /Length1 ' . strlen($fileData) . ' >>' . "\nstream\n" . $fileData . "\nendstream");
            }
            $bbox = $font->bbox();
            $bboxText = implode(' ', array_map(fn(float $v): string => $this->fmt($v), $bbox));
            $descriptor = '<< /Type /FontDescriptor /FontName /' . $baseFont . ' /Flags 34 /FontBBox [' . $bboxText . '] /ItalicAngle 0 /Ascent ' . $this->fmt($font->ascent()) . ' /Descent ' . $this->fmt($font->descent()) . ' /CapHeight ' . $this->fmt($font->capHeight()) . ' /StemV ' . ($name === 'F2' ? '120' : '80') . ' /FontFile2 ' . $fileId . ' 0 R >>';
            $descId = $add($descriptor);
            $cid = '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /' . $baseFont . ' /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor ' . $descId . ' 0 R /DW 1000 /W ' . $font->widthsArray() . ' /CIDToGIDMap /Identity >>';
            $cidId = $add($cid);
            $type0 = '<< /Type /Font /Subtype /Type0 /BaseFont /' . $baseFont . ' /Encoding /Identity-H /DescendantFonts [' . $cidId . ' 0 R] /ToUnicode ' . $toUnicodeId . ' 0 R >>';
            $fontRefs[$name] = $add($type0);
        }

        $pageIds = [];
        foreach ($this->pages as $page) {
            $contentId = $add($this->streamObject($page['content'], true));
            $annots = $page['annots'] ? ' /Annots [' . implode(' ', $page['annots']) . ']' : '';
            $pageIds[] = $add('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . $this->fmt(self::PAGE_W) . ' ' . $this->fmt(self::PAGE_H) . '] /Resources << /Font << /F1 ' . $fontRefs['F1'] . ' 0 R /F2 ' . $fontRefs['F2'] . ' 0 R >> /ProcSet [/PDF /Text] >>' . $annots . ' /Contents ' . $contentId . ' 0 R >>');
        }

        $objects[0] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[1] = '<< /Type /Pages /Kids [' . implode(' ', array_map(static fn(int $id): string => $id . ' 0 R', $pageIds)) . '] /Count ' . count($pageIds) . ' >>';
        $meta = is_array($this->dossier['meta'] ?? null) ? $this->dossier['meta'] : [];
        $title = 'OSINT-досье: ' . (string)($this->dossier['target'] ?? '');
        $author = (string)($meta['operator'] ?? 'Kasparov OSINT');
        $objects[2] = '<< /Title ' . $this->pdfString($title) . ' /Author ' . $this->pdfString($author) . ' /Subject ' . $this->pdfString('Досье по открытым источникам') . ' /Creator (Kasparov OSINT Casebook 2.0) /Producer (Kasparov OSINT PDF Engine) /CreationDate (D:' . gmdate('YmdHis') . 'Z) >>';

        $pdf = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[$index + 1] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 " . $count . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf('%010d 00000 n ', $offsets[$i]) . "\n";
        }
        $pdf .= "trailer\n<< /Size " . $count . " /Root 1 0 R /Info 3 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }
}

/** Сформировать PDF-досье. */
function dossier_render_pdf(array $dossier): string {
    $pdf = new DossierPdf($dossier);
    return $pdf->render();
}

function dossier_pdf_available(): bool {
    return dossier_pdf_font_files() !== null;
}
