<?php

namespace App\Support;

use DateTimeInterface;

/**
 * Pembuat PDF native bertema Clover — TANPA library tambahan (aman untuk InfinityFree).
 *
 * Kenapa ini menggantikan "window.print()":
 *  - Hasil cetak browser bergantung pada browser/HP (Android, iOS, Chrome, Edge, dll.) sehingga
 *    @page landscape yang dipaksakan sering menghasilkan halaman portrait dengan isi TERPUTAR 90°
 *    atau terpotong. PDF di sini dibuat di server dengan ukuran halaman (MediaBox) yang eksplisit
 *    dan TANPA /Rotate, jadi tampil sama di semua perangkat dan viewer.
 *
 * Fitur:
 *  - A4, orientasi otomatis (portrait bila kolom sedikit, landscape bila kolom banyak),
 *    bisa dipaksa lewat ?orientasi=portrait|landscape.
 *  - Profil perangkat (hp / tablet / desktop) mengatur ukuran huruf dan kepadatan.
 *  - Margin otomatis, lebar kolom dihitung dari isi sebenarnya (teks panjang dibungkus).
 *  - Tabel berlanjut ke halaman berikutnya, header tabel diulang, baris tidak terpotong.
 *  - "Halaman x / y" dan baris TOTAL selalu tampil.
 *  - Data, total, diskon, ongkir, status memakai sumber yang sama dengan laporan HTML/Excel.
 */
class PdfExport
{
    private const MM = 72 / 25.4;
    private const A4_W = 595.28;
    private const A4_H = 841.89;

    private const FOREST = '1C4630';
    private const FOREST_2 = '285C40';
    private const LINE = 'B9CBB5';
    private const ZEBRA = 'F3F8F0';
    private const SAGE_SOFT = 'DFE9DC';
    private const INK = '14251A';
    private const MUTED = '5B6A60';

    /** Lebar glyph Helvetica (AFM) untuk karakter 32..126, satuan 1/1000 em. */
    private const HR = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];

    /** Lebar glyph Helvetica-Bold untuk karakter 32..126. */
    private const HB = [
        278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
        975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
        333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
        611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584,
    ];

    /** Karakter Windows-1252 di atas ASCII yang umum dipakai. */
    private const EXTRA = [0x91 => 222, 0x92 => 222, 0x93 => 333, 0x94 => 333, 0x95 => 350, 0x96 => 556, 0x97 => 1000, 0xA0 => 278, 0xB7 => 278];

    private float $W = self::A4_W;
    private float $H = self::A4_H;
    private float $mg = 28.0;
    private float $fs = 8.5;
    private float $padX = 4.5;
    private float $padY = 3.6;
    private array $widths = [];

    /** @var string[] */
    private array $pages = [];
    private string $cs = '';
    private array $hero = [];
    private ?array $logo = null;
    private ?array $fmtCache = null;

    /**
     * @param array<int, array{0:string,1:mixed,2?:string}> $summary
     * @param array<int, array{label:string,width?:int,type?:string,sum?:bool,badge?:array}> $columns
     * @param array<int, array<int, mixed>> $rows
     */
    public function __construct(
        private string $title,
        private string $meta,
        private array $summary,
        private array $columns,
        private array $rows,
        private bool $totals = true,
    ) {
        $this->logo = $this->loadLogo();
    }

    /* ================================================================== */
    /*  Deteksi perangkat & orientasi                                      */
    /* ================================================================== */

    /**
     * Menentukan profil perangkat: mobile | tablet | desktop.
     * Prioritas: ?perangkat=  >  ?layar= (lebar layar px dari JS)  >  User-Agent.
     */
    public static function detectDevice(?string $explicit, ?string $screenWidth, ?string $userAgent): string
    {
        $explicit = strtolower((string) $explicit);
        $map = ['hp' => 'mobile', 'mobile' => 'mobile', 'tablet' => 'tablet', 'desktop' => 'desktop', 'laptop' => 'desktop', 'pc' => 'desktop'];
        if (isset($map[$explicit])) {
            return $map[$explicit];
        }

        $w = (int) $screenWidth;
        if ($w > 0) {
            return $w < 600 ? 'mobile' : ($w < 1024 ? 'tablet' : 'desktop');
        }

        $ua = (string) $userAgent;
        if (preg_match('/iPad|Tablet|PlayBook|Silk/i', $ua) || (stripos($ua, 'Android') !== false && stripos($ua, 'Mobile') === false)) {
            return 'tablet';
        }
        if (preg_match('/Mobi|iPhone|iPod|Android|Windows Phone/i', $ua)) {
            return 'mobile';
        }

        return 'desktop';
    }

    /**
     * Rencana halaman: orientasi, ukuran huruf, margin, dan lebar kolom.
     *
     * @return array{orientation:string,fs:float,mg:float,w:float,h:float,widths:array<int,float>,device:string}
     */
    public function plan(string $orientation = 'auto', string $device = 'desktop'): array
    {
        $prof = match ($device) {
            'mobile' => ['fs' => 9.5, 'min' => 8.5],
            'tablet' => ['fs' => 9.0, 'min' => 8.0],
            default => ['fs' => 8.5, 'min' => 7.5],
        };

        $orientation = in_array($orientation, ['portrait', 'landscape'], true) ? $orientation : 'auto';
        $orients = $orientation === 'auto' ? ['portrait', 'landscape'] : [$orientation];

        // Utamakan ukuran huruf nyaman; di tiap ukuran, coba portrait lalu landscape.
        for ($fs = $prof['fs']; $fs >= $prof['min'] - 0.001; $fs -= 0.5) {
            foreach ($orients as $o) {
                $dim = $this->dims($o);
                $w = $this->solve($dim['w'] - 2 * $dim['mg'], $fs);
                if ($w !== null) {
                    return $this->result($o, $fs, $dim, $w, $device);
                }
            }
        }

        // Kolom sangat banyak: kecilkan huruf secara bertahap (maksimal sampai 5.5pt).
        $o = end($orients);
        $dim = $this->dims($o);
        for ($fs = $prof['min'] - 0.5; $fs >= 5.5 - 0.001; $fs -= 0.5) {
            $w = $this->solve($dim['w'] - 2 * $dim['mg'], $fs);
            if ($w !== null) {
                return $this->result($o, $fs, $dim, $w, $device);
            }
        }

        // Cadangan terakhir: paksa muat (teks dibungkus per karakter bila perlu).
        $fs = 5.5;
        $avail = $dim['w'] - 2 * $dim['mg'];
        $m = $this->measure($fs);
        $sum = max(1.0, array_sum(array_column($m, 'nat')));
        $w = array_map(fn ($c) => $c['nat'] * $avail / $sum, $m);

        return $this->result($o, $fs, $dim, $w, $device);
    }

    private function dims(string $o): array
    {
        $w = $o === 'landscape' ? self::A4_H : self::A4_W;
        $h = $o === 'landscape' ? self::A4_W : self::A4_H;
        // Margin ikut ukuran halaman: tidak terlalu sempit/lebar (± 9–13 mm).
        $mg = max(24.0, min(36.0, round($w * 0.045, 1)));

        return ['w' => $w, 'h' => $h, 'mg' => $mg];
    }

    private function result(string $o, float $fs, array $dim, array $widths, string $device): array
    {
        return ['orientation' => $o, 'fs' => $fs, 'mg' => $dim['mg'], 'w' => $dim['w'], 'h' => $dim['h'], 'widths' => array_values($widths), 'device' => $device];
    }

    /* ================================================================== */
    /*  Pengukuran kolom                                                   */
    /* ================================================================== */

    /** @return array<int, array{nat:float,min:float,type:string}> */
    private function measure(float $fs): array
    {
        $out = [];
        $pad = 2 * $this->padX;
        $cells = $this->formattedRows();
        $foot = $this->footRow();

        foreach ($this->columns as $c => $col) {
            $type = $col['type'] ?? 'text';
            $isBadge = isset($col['badge']);
            $label = $this->enc((string) $col['label']);
            $hdrWord = $this->longestWord($label, true, $fs);

            $cellMax = 0.0;
            $wordMax = 0.0;
            $list = array_column($cells, $c);
            if ($foot !== null) {
                $list[] = $foot[$c];
            }
            foreach ($list as $txt) {
                if ($txt === '') {
                    continue;
                }
                if ($isBadge) {
                    $cellMax = max($cellMax, $this->tw($txt, true, $fs - 0.5) + 10);
                    continue;
                }
                $bold = false;
                $cellMax = max($cellMax, $this->tw($txt, $bold, $fs));
                $wordMax = max($wordMax, $this->longestWord($txt, false, $fs));
            }

            if ($isBadge) {
                $nat = max($cellMax, $hdrWord) + $pad;
                $min = max($nat * 0.72, $hdrWord + $pad);
            } elseif ($type === 'text') {
                $capped = min($cellMax, 200.0);
                $nat = max($capped, $hdrWord) + $pad;
                $min = max($wordMax, $hdrWord, $capped * 0.45) + $pad;
                $min = min($min, $nat);
            } else {
                // angka / tanggal: jangan dipotong
                $nat = max($cellMax, $hdrWord) + $pad;
                $min = $nat;
            }
            $out[$c] = ['nat' => $nat, 'min' => $min, 'type' => $type];
        }

        return $out;
    }

    /** @return array<int,float>|null */
    private function solve(float $avail, float $fs): ?array
    {
        $m = $this->measure($fs);
        if (! $m) {
            return [];
        }
        $sumNat = array_sum(array_column($m, 'nat'));
        $sumMin = array_sum(array_column($m, 'min'));
        if ($sumMin > $avail) {
            return null;
        }

        $w = [];
        if ($sumNat <= $avail) {
            $f = $avail / $sumNat; // isi lebar halaman
            foreach ($m as $c => $x) {
                $w[$c] = $x['nat'] * $f;
            }
        } else {
            $slack = max(0.0001, $sumNat - $sumMin);
            $r = min(1.0, ($sumNat - $avail) / $slack);
            foreach ($m as $c => $x) {
                $w[$c] = $x['nat'] - ($x['nat'] - $x['min']) * $r;
            }
        }

        return $w;
    }

    /* ================================================================== */
    /*  Format data (identik dengan laporan HTML)                          */
    /* ================================================================== */

    private function fmt(mixed $v, string $type): string
    {
        if ($v === null || $v === '') {
            return '';
        }

        return $this->enc(match ($type) {
            'money' => 'Rp ' . number_format((float) $v, 0, ',', '.'),
            'int' => number_format((float) $v, 0, ',', '.'),
            'datetime' => $v instanceof DateTimeInterface ? $v->format('d/m/Y H:i') : (string) $v,
            default => (string) $v,
        });
    }

    /** @return array<int, array<int,string>> */
    private function formattedRows(): array
    {
        if ($this->fmtCache !== null) {
            return $this->fmtCache;
        }
        $cache = [];
        foreach ($this->rows as $row) {
            $line = [];
            foreach ($this->columns as $c => $col) {
                $line[$c] = $this->fmt($row[$c] ?? null, $col['type'] ?? 'text');
            }
            $cache[] = $line;
        }

        return $this->fmtCache = $cache;
    }

    /** Baris TOTAL (sama dengan perhitungan tfoot di laporan HTML), atau null. */
    private function footRow(): ?array
    {
        if (! $this->totals || ! $this->rows) {
            return null;
        }
        $sums = [];
        foreach ($this->rows as $row) {
            foreach ($this->columns as $c => $col) {
                if (in_array($col['type'] ?? 'text', ['money', 'int'], true)) {
                    $sums[$c] = ($sums[$c] ?? 0) + (float) ($row[$c] ?? 0);
                }
            }
        }
        $foot = [];
        foreach ($this->columns as $c => $col) {
            $type = $col['type'] ?? 'text';
            if (! empty($col['sum']) && in_array($type, ['money', 'int'], true)) {
                $foot[$c] = $this->fmt($sums[$c] ?? 0, $type);
            } else {
                $foot[$c] = $c === 0 ? 'TOTAL' : '';
            }
        }

        return $foot;
    }

    /* ================================================================== */
    /*  Render                                                             */
    /* ================================================================== */

    public function render(string $orientation = 'auto', string $device = 'desktop'): string
    {
        $plan = $this->plan($orientation, $device);
        $this->layout($plan, 0);
        $total = count($this->pages);
        $this->layout($plan, $total);

        return $this->assemble();
    }

    private function layout(array $plan, int $total): void
    {
        $this->W = $plan['w'];
        $this->H = $plan['h'];
        $this->mg = $plan['mg'];
        $this->fs = $plan['fs'];
        $this->widths = $plan['widths'];
        $this->padX = 4.5;
        $this->padY = max(2.8, $this->fs * 0.42);
        $this->pages = [];
        $this->hero = [];
        $this->cs = '';

        $mg = $this->mg;
        $cw = $this->W - 2 * $mg;
        $limit = $this->H - $mg - 18; // sisakan ruang footer
        $pageNo = 1;
        $y = $mg;

        $newPage = function () use (&$pageNo, &$y, $mg, $cw, $total) {
            $this->footer($pageNo, $total);
            $this->pages[] = $this->cs;
            $this->cs = '';
            $pageNo++;
            $y = $mg;
            // header ringkas halaman lanjutan
            $this->rrect($mg, $y, $cw, 20, 5, self::FOREST);
            $this->text($mg + 10, $y + 13.5, 'CLOVER', 'F4', 10.5, 'FFFFFF', 0.8);
            $t = $this->enc($this->title !== '' ? $this->title : 'Laporan');
            $this->text($mg + $cw - 10 - $this->tw($t, true, 8.5), $y + 13, $t, 'F2', 8.5, '9ADBA0');
            $y += 20 + 12;
        };

        // ---- Hero ----
        $y = $this->drawHero($mg, $y, $cw);
        $y += 16;

        // ---- Ringkasan ----
        if ($this->summary) {
            $this->h2($mg, $y, 'RINGKASAN');
            $y += 13;
            $count = count($this->summary);
            $gap = 8.0;
            $minCard = $plan['device'] === 'mobile' ? 118.0 : 128.0;
            $maxPer = max(1, min($count, (int) floor(($cw + $gap) / ($minCard + $gap))));
            $per = (int) ceil($count / (int) ceil($count / $maxPer)); // baris seimbang, tanpa kartu yatim
            $cardW = ($cw - $gap * ($per - 1)) / $per;

            $labels = [];
            $maxLines = 1;
            foreach ($this->summary as $i => $item) {
                $labels[$i] = $this->wrap($this->enc((string) $item[0]), false, 7.5, $cardW - 20);
                $maxLines = max($maxLines, min(2, count($labels[$i])));
            }
            $cardH = 12 + $maxLines * 9.5 + 4 + 15 + 10;

            foreach (array_chunk(array_keys($this->summary), $per) as $rowIdx) {
                if ($y + $cardH > $limit) {
                    $newPage();
                }
                foreach ($rowIdx as $k => $i) {
                    $item = $this->summary[$i];
                    $type = $item[2] ?? 'text';
                    $val = $type === 'text' ? $this->enc((string) $item[1]) : $this->fmt($item[1], $type);
                    $cx = $mg + $k * ($cardW + $gap);
                    $this->rrect($cx, $y, $cardW, $cardH, 7, self::ZEBRA, self::LINE);
                    $ly = $y + 12;
                    foreach (array_slice($labels[$i], 0, 2) as $line) {
                        $this->text($cx + 10, $ly, $line, 'F1', 7.5, self::MUTED);
                        $ly += 9.5;
                    }
                    $vf = 13.0;
                    while ($vf > 7.5 && $this->tw($val, true, $vf) > $cardW - 20) {
                        $vf -= 0.5;
                    }
                    $this->text($cx + 10, $y + $cardH - 11, $val, 'F2', $vf, self::FOREST);
                }
                $y += $cardH + $gap;
            }
            $y += 8;
        }

        // ---- Tabel ----
        if ($y + 40 > $limit) {
            $newPage();
        }
        $this->h2($mg, $y, 'RINCIAN DATA');
        $y += 13;

        $drawHeader = function () use (&$y, $mg) {
            $y += $this->headerRow($mg, $y);
        };

        // header + minimal satu baris data harus muat bersama
        $headerH = $this->headerHeight();
        $rows = $this->formattedRows();
        $firstH = $rows ? $this->rowHeight($rows[0], false) : 24;
        if ($y + $headerH + $firstH > $limit) {
            $newPage();
        }
        $drawHeader();

        if (! $rows) {
            $h = 30;
            $this->rect($mg, $y, $cw, $h, 'FFFFFF', self::LINE);
            $msg = 'Tidak ada data untuk ditampilkan.';
            $this->text($mg + ($cw - $this->tw($msg, false, $this->fs)) / 2, $y + $h / 2 + 3, $msg, 'F3', $this->fs, self::MUTED);
            $y += $h;
        }

        foreach ($rows as $i => $cells) {
            $h = $this->rowHeight($cells, false);
            if ($y + $h > $limit) {
                $newPage();
                $drawHeader();
            }
            $this->dataRow($mg, $y, $h, $cells, $i % 2 === 1, $i);
            $y += $h;
        }

        $foot = $this->footRow();
        if ($foot !== null) {
            $h = $this->rowHeight($foot, true);
            if ($y + $h > $limit) {
                $newPage();
                $drawHeader();
            }
            $this->footRowDraw($mg, $y, $h, $foot);
            $y += $h;
        }

        $this->footer($pageNo, $total, true);
        $this->pages[] = $this->cs;
        $this->cs = '';
    }

    /* ------------------------------------------------------------------ */

    private function drawHero(float $x, float $y, float $w): float
    {
        $pad = 15.0;
        $logo = $this->logo ? ($this->W < 600 ? 50.0 : 56.0) : 0.0;
        $tx = $x + $pad + ($logo ? $logo + 14 : 0);
        $tw = $x + $w - $pad - $tx;

        $title = $this->wrap($this->enc($this->title !== '' ? $this->title : 'Laporan'), true, 12.5, $tw);
        $meta = $this->meta !== '' ? $this->wrap($this->enc($this->meta), false, 7.8, $tw) : [];

        $textH = 21 + 9 + count($title) * 15 + (count($meta) ? 3 + count($meta) * 10.5 : 0);
        $h = max($logo + 2 * $pad, $textH + 2 * $pad - 4);

        // latar gradasi hijau (clip rounded)
        $this->hero = [$x, $this->H - $y, $x + $w, $this->H - ($y + $h)];
        $this->cs .= "q\n" . $this->rrPath($x, $y, $w, $h, 12) . "W n\n/Sh1 sh\nQ\n";

        if ($logo) {
            $ly = $y + ($h - $logo) / 2;
            $this->cs .= "q\n" . $this->rrPath($x + $pad, $ly, $logo, $logo, 11) . "W n\n"
                . $this->f($logo) . ' 0 0 ' . $this->f($logo) . ' ' . $this->f($x + $pad) . ' ' . $this->f($this->H - $ly - $logo) . " cm\n/Im1 Do\nQ\n";
        }

        $cy = $y + $pad + 15;
        $this->text($tx, $cy, 'CLOVER', 'F4', 21, 'FFFFFF', 1.0);
        $this->text($tx, $cy + 10, 'BOTANICAL LIVING', 'F2', 6, 'A3BBA0', 1.6);
        $cy += 10 + 14;
        foreach ($title as $line) {
            $this->text($tx, $cy, $line, 'F2', 12.5, '9ADBA0');
            $cy += 15;
        }
        $cy -= 3;
        foreach ($meta as $line) {
            $cy += 10.5;
            $this->text($tx, $cy, $line, 'F1', 7.8, self::SAGE_SOFT);
        }

        return $y + $h;
    }

    private function h2(float $x, float $y, string $t): void
    {
        $this->text($x, $y + 7, $t, 'F2', 7, '66743A', 1.2);
    }

    /* ---- tabel ---- */

    private function lh(): float
    {
        return $this->fs * 1.28;
    }

    private function headerLines(): array
    {
        $out = [];
        foreach ($this->columns as $c => $col) {
            $out[$c] = $this->wrap($this->enc((string) $col['label']), true, $this->fs, $this->widths[$c] - 2 * $this->padX);
        }

        return $out;
    }

    private function headerHeight(): float
    {
        $n = 1;
        foreach ($this->headerLines() as $l) {
            $n = max($n, count($l));
        }

        return $n * $this->lh() + 2 * $this->padY + 2;
    }

    private function headerRow(float $x, float $y): float
    {
        $h = $this->headerHeight();
        $lines = $this->headerLines();
        $lh = $this->lh();
        foreach ($this->columns as $c => $col) {
            $cw = $this->widths[$c];
            $this->rect($x, $y, $cw, $h, self::FOREST, self::FOREST);
            $top = $y + ($h - count($lines[$c]) * $lh) / 2;
            foreach ($lines[$c] as $k => $line) {
                $lx = $x + ($cw - $this->tw($line, true, $this->fs)) / 2;
                $this->text($lx, $top + $k * $lh + $lh / 2 + 0.34 * $this->fs, $line, 'F2', $this->fs, 'FFFFFF');
            }
            $x += $cw;
        }

        return $h;
    }

    /** @param array<int,string> $cells */
    private function cellLines(array $cells, bool $bold): array
    {
        $out = [];
        foreach ($this->columns as $c => $col) {
            $txt = $cells[$c] ?? '';
            if (isset($col['badge']) || $txt === '') {
                $out[$c] = $txt === '' ? [] : [$txt];
                continue;
            }
            $out[$c] = $this->wrap($txt, $bold, $this->fs, $this->widths[$c] - 2 * $this->padX);
        }

        return $out;
    }

    private function rowHeight(array $cells, bool $bold): float
    {
        $n = 1;
        foreach ($this->cellLines($cells, $bold) as $l) {
            $n = max($n, count($l));
        }

        return $n * $this->lh() + 2 * $this->padY + ($bold ? 2 : 0);
    }

    private function dataRow(float $x, float $y, float $h, array $cells, bool $zebra, int $rowIdx): void
    {
        $lines = $this->cellLines($cells, false);
        $lh = $this->lh();
        foreach ($this->columns as $c => $col) {
            $cw = $this->widths[$c];
            $type = $col['type'] ?? 'text';
            $this->rect($x, $y, $cw, $h, $zebra ? self::ZEBRA : 'FFFFFF', self::LINE);

            if (isset($col['badge']) && $cells[$c] !== '') {
                $raw = (string) ($this->rows[$rowIdx][$c] ?? '');
                $bd = $col['badge'][$raw] ?? ['fg' => self::INK, 'bg' => 'EEEEEE'];
                $bf = $this->fs - 0.5;
                while ($bf > 5.5 && $this->tw($cells[$c], true, $bf) + 10 > $cw - 6) {
                    $bf -= 0.5;
                }
                $pw = min($cw - 6, $this->tw($cells[$c], true, $bf) + 10);
                $ph = $bf * 1.28 + 3;
                $px = $x + ($cw - $pw) / 2;
                $py = $y + ($h - $ph) / 2;
                $this->rrect($px, $py, $pw, $ph, $ph / 2, $bd['bg']);
                $this->text($px + ($pw - $this->tw($cells[$c], true, $bf)) / 2, $py + $ph / 2 + 0.34 * $bf, $cells[$c], 'F2', $bf, $bd['fg']);
                $x += $cw;
                continue;
            }

            $top = $y + ($h - count($lines[$c]) * $lh) / 2;
            foreach ($lines[$c] as $k => $line) {
                $tw = $this->tw($line, false, $this->fs);
                $lx = match (true) {
                    in_array($type, ['money', 'int'], true) => $x + $cw - $this->padX - $tw,
                    in_array($type, ['datetime', 'badge'], true) => $x + ($cw - $tw) / 2,
                    default => $x + $this->padX,
                };
                $this->text($lx, $top + $k * $lh + $lh / 2 + 0.34 * $this->fs, $line, 'F1', $this->fs, self::INK);
            }
            $x += $cw;
        }
    }

    private function footRowDraw(float $x, float $y, float $h, array $cells): void
    {
        $x0 = $x;
        foreach ($this->columns as $c => $col) {
            $cw = $this->widths[$c];
            $type = $col['type'] ?? 'text';
            $this->rect($x, $y, $cw, $h, self::SAGE_SOFT, self::LINE);
            $txt = $cells[$c] ?? '';
            if ($txt !== '') {
                $tw = $this->tw($txt, true, $this->fs);
                $lx = in_array($type, ['money', 'int'], true) ? $x + $cw - $this->padX - $tw : $x + $this->padX;
                $this->text($lx, $y + $h / 2 + 0.34 * $this->fs, $txt, 'F2', $this->fs, self::FOREST);
            }
            $x += $cw;
        }
        $this->line($x0, $y, $x, $y, self::FOREST, 1.4);
        $this->line($x0, $y + $h, $x, $y + $h, self::FOREST, 1.4);
    }

    private function footer(int $page, int $total, bool $last = false): void
    {
        $mg = $this->mg;
        $y = $this->H - $mg - 10;
        $this->line($mg, $y, $this->W - $mg, $y, 'D5DFD1', 0.6);
        $left = $this->enc('Dibuat otomatis oleh Clover Dashboard · ' . now()->format('d/m/Y H:i'));
        $this->text($mg, $y + 9, $left, 'F1', 6.8, self::MUTED);
        $right = 'Halaman ' . $page . ' / ' . ($total > 0 ? $total : '?');
        $this->text($this->W - $mg - $this->tw($right, true, 6.8), $y + 9, $right, 'F2', 6.8, self::FOREST);
        if ($last) {
            $thx = 'Terima kasih telah bersama Clover';
            $this->text(($this->W - $this->tw($thx, false, 6.8)) / 2, $y + 9, $thx, 'F3', 6.8, self::MUTED);
        }
    }

    /* ================================================================== */
    /*  Teks: pengukuran & pembungkusan                                    */
    /* ================================================================== */

    private function enc(string $s): string
    {
        $s = str_replace(["\r", "\t", "\u{00A0}"], ['', ' ', ' '], $s);
        $o = function_exists('iconv') ? @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s) : false;
        if ($o === false || $o === '') {
            $o = function_exists('mb_convert_encoding') ? (string) @mb_convert_encoding($s, 'Windows-1252', 'UTF-8') : preg_replace('/[^\x20-\x7E\n]/', '', $s);
        }

        return (string) $o;
    }

    private function tw(string $s, bool $bold, float $fs): float
    {
        $t = $bold ? self::HB : self::HR;
        $w = 0;
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $c = ord($s[$i]);
            $w += ($c >= 32 && $c <= 126) ? $t[$c - 32] : (self::EXTRA[$c] ?? 556);
        }

        return $w * $fs / 1000;
    }

    private function longestWord(string $s, bool $bold, float $fs): float
    {
        $m = 0.0;
        foreach (preg_split('/\s+/', trim($s)) ?: [] as $w) {
            $m = max($m, $this->tw($w, $bold, $fs));
        }

        return $m;
    }

    /** @return string[] */
    private function wrap(string $s, bool $bold, float $fs, float $width): array
    {
        $out = [];
        foreach (explode("\n", $s) as $para) {
            $line = '';
            foreach (preg_split('/ +/', trim($para)) ?: [''] as $word) {
                // kata lebih lebar dari kolom → pecah per karakter
                while ($this->tw($word, $bold, $fs) > $width + 0.06 && strlen($word) > 1) {
                    $cut = '';
                    for ($i = 0, $n = strlen($word); $i < $n; $i++) {
                        if ($this->tw($cut . $word[$i], $bold, $fs) > $width && $cut !== '') {
                            break;
                        }
                        $cut .= $word[$i];
                    }
                    if ($line !== '') {
                        $out[] = $line;
                        $line = '';
                    }
                    $out[] = $cut;
                    $word = substr($word, strlen($cut));
                }
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($line !== '' && $this->tw($try, $bold, $fs) > $width) {
                    $out[] = $line;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $out[] = $line;
        }

        return $out ?: [''];
    }

    /* ================================================================== */
    /*  Primitif gambar PDF (koordinat atas-kiri, satuan pt)               */
    /* ================================================================== */

    private function f(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') ?: '0';
    }

    private function rgb(string $hex): string
    {
        return $this->f(hexdec(substr($hex, 0, 2)) / 255) . ' ' . $this->f(hexdec(substr($hex, 2, 2)) / 255) . ' ' . $this->f(hexdec(substr($hex, 4, 2)) / 255);
    }

    private function rect(float $x, float $y, float $w, float $h, ?string $fill, ?string $stroke = null, float $lw = 0.5): void
    {
        $op = $fill && $stroke ? 'B' : ($fill ? 'f' : 'S');
        $this->cs .= ($fill ? $this->rgb($fill) . " rg\n" : '') . ($stroke ? $this->rgb($stroke) . " RG\n" . $this->f($lw) . " w\n" : '')
            . $this->f($x) . ' ' . $this->f($this->H - $y - $h) . ' ' . $this->f($w) . ' ' . $this->f($h) . " re\n$op\n";
    }

    private function rrPath(float $x, float $y, float $w, float $h, float $r): string
    {
        $r = max(0, min($r, $w / 2, $h / 2));
        $k = 0.5523 * $r;
        $x1 = $x + $w;
        $yb = $this->H - $y - $h;
        $yt = $this->H - $y;
        $f = fn ($v) => $this->f($v);

        return $f($x + $r) . ' ' . $f($yb) . " m\n"
            . $f($x1 - $r) . ' ' . $f($yb) . " l\n"
            . $f($x1 - $r + $k) . ' ' . $f($yb) . ' ' . $f($x1) . ' ' . $f($yb + $r - $k) . ' ' . $f($x1) . ' ' . $f($yb + $r) . " c\n"
            . $f($x1) . ' ' . $f($yt - $r) . " l\n"
            . $f($x1) . ' ' . $f($yt - $r + $k) . ' ' . $f($x1 - $r + $k) . ' ' . $f($yt) . ' ' . $f($x1 - $r) . ' ' . $f($yt) . " c\n"
            . $f($x + $r) . ' ' . $f($yt) . " l\n"
            . $f($x + $r - $k) . ' ' . $f($yt) . ' ' . $f($x) . ' ' . $f($yt - $r + $k) . ' ' . $f($x) . ' ' . $f($yt - $r) . " c\n"
            . $f($x) . ' ' . $f($yb + $r) . " l\n"
            . $f($x) . ' ' . $f($yb + $r - $k) . ' ' . $f($x + $r - $k) . ' ' . $f($yb) . ' ' . $f($x + $r) . ' ' . $f($yb) . " c\nh\n";
    }

    private function rrect(float $x, float $y, float $w, float $h, float $r, ?string $fill, ?string $stroke = null): void
    {
        $op = $fill && $stroke ? 'B' : ($fill ? 'f' : 'S');
        $this->cs .= ($fill ? $this->rgb($fill) . " rg\n" : '') . ($stroke ? $this->rgb($stroke) . " RG\n0.6 w\n" : '')
            . $this->rrPath($x, $y, $w, $h, $r) . "$op\n";
    }

    private function line(float $x1, float $y1, float $x2, float $y2, string $color, float $lw): void
    {
        $this->cs .= $this->rgb($color) . " RG\n" . $this->f($lw) . " w\n"
            . $this->f($x1) . ' ' . $this->f($this->H - $y1) . " m\n" . $this->f($x2) . ' ' . $this->f($this->H - $y2) . " l\nS\n";
    }

    /** $y = garis dasar teks (dari atas halaman). */
    private function text(float $x, float $y, string $s, string $font, float $size, string $color, float $tracking = 0): void
    {
        if ($s === '') {
            return;
        }
        $esc = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
        $this->cs .= "BT\n/$font " . $this->f($size) . " Tf\n" . $this->rgb($color) . " rg\n"
            . ($tracking ? $this->f($tracking) . " Tc\n" : '')
            . $this->f($x) . ' ' . $this->f($this->H - $y) . " Td\n($esc) Tj\n" . ($tracking ? "0 Tc\n" : '') . "ET\n";
    }

    /* ================================================================== */
    /*  Logo                                                               */
    /* ================================================================== */

    private function loadLogo(): ?array
    {
        if (! function_exists('resource_path') || ! function_exists('imagecreatefrompng')) {
            return null;
        }
        $path = resource_path('export/clover-logo.png');
        if (! is_file($path)) {
            return null;
        }
        try {
            $src = @imagecreatefrompng($path);
            if (! $src) {
                return null;
            }
            $w = imagesx($src);
            $h = imagesy($src);
            $dst = imagecreatetruecolor($w, $h);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 0x1C, 0x46, 0x30)); // latar logo = hijau Clover
            imagealphablending($dst, true);
            imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
            ob_start();
            imagejpeg($dst, null, 92);
            $jpg = (string) ob_get_clean();
            imagedestroy($src);
            imagedestroy($dst);

            return $jpg !== '' ? ['data' => $jpg, 'w' => $w, 'h' => $h] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /* ================================================================== */
    /*  Perakitan berkas PDF                                               */
    /* ================================================================== */

    private function stream(string $data): string
    {
        if (function_exists('gzcompress')) {
            $z = gzcompress($data, 6);

            return '<< /Length ' . strlen($z) . " /Filter /FlateDecode >>\nstream\n" . $z . "\nendstream";
        }

        return '<< /Length ' . strlen($data) . " >>\nstream\n" . $data . "\nendstream";
    }

    private function assemble(): string
    {
        $objs = [];
        $add = function (string $body) use (&$objs): int {
            $objs[] = $body;

            return count($objs);
        };

        $catalog = $add('');
        $pagesId = $add('');
        $fonts = [];
        foreach (['F1' => 'Helvetica', 'F2' => 'Helvetica-Bold', 'F3' => 'Helvetica-Oblique', 'F4' => 'Times-Bold'] as $k => $name) {
            $fonts[$k] = $add("<< /Type /Font /Subtype /Type1 /BaseFont /$name /Encoding /WinAnsiEncoding >>");
        }
        $info = $add('<< /Title (' . str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $this->enc(($this->title ?: 'Laporan') . ' - Clover')) . ') /Creator (Clover Dashboard) /Producer (Clover PdfExport) >>');

        $imgId = null;
        if ($this->logo) {
            $imgId = $add('<< /Type /XObject /Subtype /Image /Width ' . $this->logo['w'] . ' /Height ' . $this->logo['h']
                . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($this->logo['data'])
                . " >>\nstream\n" . $this->logo['data'] . "\nendstream");
        }

        $fnId = $add('<< /FunctionType 2 /Domain [0 1] /C0 [' . $this->rgb(self::FOREST) . '] /C1 [' . $this->rgb(self::FOREST_2) . '] /N 1 >>');
        $shId = $add('<< /ShadingType 2 /ColorSpace /DeviceRGB /Coords [' . implode(' ', array_map(fn ($v) => $this->f($v), $this->hero ?: [0, 0, 1, 1]))
            . "] /Function $fnId 0 R /Extend [true true] >>");

        $fontRes = '';
        foreach ($fonts as $k => $id) {
            $fontRes .= "/$k $id 0 R ";
        }

        $kids = [];
        foreach ($this->pages as $i => $content) {
            $cid = $add($this->stream($content));
            $res = "<< /Font << $fontRes>>";
            if ($i === 0) {
                $res .= " /Shading << /Sh1 $shId 0 R >>" . ($imgId ? " /XObject << /Im1 $imgId 0 R >>" : '');
            }
            $res .= ' >>';
            // Tanpa /Rotate: halaman tidak pernah terputar di viewer mana pun.
            $kids[] = $add('<< /Type /Page /Parent ' . $pagesId . ' 0 R /MediaBox [0 0 ' . $this->f($this->W) . ' ' . $this->f($this->H) . "] /Resources $res /Contents $cid 0 R >>");
        }

        $objs[$catalog - 1] = "<< /Type /Catalog /Pages $pagesId 0 R /ViewerPreferences << /PrintScaling /None /DisplayDocTitle true >> >>";
        $objs[$pagesId - 1] = '<< /Type /Pages /Count ' . count($kids) . ' /Kids [' . implode(' ', array_map(fn ($k) => "$k 0 R", $kids)) . '] >>';

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $i => $body) {
            $offsets[$i + 1] = strlen($out);
            $out .= ($i + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $out .= sprintf("%010d 00000 n \n", $off);
        }
        $out .= "trailer\n<< /Size " . (count($objs) + 1) . " /Root $catalog 0 R /Info $info 0 R >>\nstartxref\n$xref\n%%EOF";

        return $out;
    }
}
