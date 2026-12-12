<?php

declare(strict_types=1);

function qr_gf_mul(int $a, int $b): int
{
    $res = 0;
    for ($i = 0; $i < 8; $i++) {
        if (($b & 1) !== 0) {
            $res ^= $a;
        }
        $hi = $a & 0x80;
        $a = ($a << 1) & 0xFF;
        if ($hi !== 0) {
            $a ^= 0x1D;
        }
        $b >>= 1;
    }
    return $res;
}

function qr_rs_divisor(int $degree): array
{
    $poly = [1];
    $root = 1;
    for ($i = 0; $i < $degree; $i++) {
        $next = array_fill(0, count($poly) + 1, 0);
        foreach ($poly as $idx => $coef) {
            $next[$idx] ^= $coef;
            $next[$idx + 1] ^= qr_gf_mul($coef, $root);
        }
        $poly = $next;
        $root = qr_gf_mul($root, 2);
    }
    return array_slice($poly, 1);
}

function qr_rs_remainder(array $data, int $ecCount): array
{
    $divisor = qr_rs_divisor($ecCount);
    $rem = array_fill(0, $ecCount, 0);
    foreach ($data as $byte) {
        $factor = $byte ^ array_shift($rem);
        $rem[] = 0;
        foreach ($divisor as $i => $coef) {
            $rem[$i] ^= qr_gf_mul($coef, $factor);
        }
    }
    return $rem;
}

function qr_format_bits(int $mask): int
{
    // ECC Level L = 01
    $data = (0b01 << 3) | ($mask & 0b111);
    $rem = $data;
    for ($i = 0; $i < 10; $i++) {
        $rem = ($rem << 1) ^ ((($rem >> 9) & 1) * 0x537);
    }
    return (($data << 10) | $rem) ^ 0x5412;
}

function qr_svg(string $text, int $modulePx = 7, int $quiet = 4): string
{
    $bytes = array_values(unpack('C*', $text) ?: []);
    $len = count($bytes);

    // [version, size, dataCodewords, ecCodewords, alignmentCenters]
    $specs = [
        [1, 21, 19, 7, []],
        [2, 25, 34, 10, [6, 18]],
        [3, 29, 55, 15, [6, 22]],
    ];

    $chosen = null;
    foreach ($specs as $spec) {
        if ($len <= $spec[2] - 2) {
            $chosen = $spec;
            break;
        }
    }

    if ($chosen === null) {
        throw new InvalidArgumentException('URL terlalu panjang untuk QR v1-v3.');
    }

    [, $size, $dataCap, $ecCap, $align] = $chosen;

    $bits = [];
    $pushBits = static function (int $val, int $count) use (&$bits): void {
        for ($i = $count - 1; $i >= 0; $i--) {
            $bits[] = ($val >> $i) & 1;
        }
    };

    $pushBits(0b0100, 4); // Byte mode
    $pushBits($len, 8);
    foreach ($bytes as $b) {
        $pushBits($b, 8);
    }

    $maxBits = $dataCap * 8;
    $pushBits(0, min(4, $maxBits - count($bits)));
    while (count($bits) % 8 !== 0) {
        $bits[] = 0;
    }

    $dataCw = [];
    for ($i = 0; $i < count($bits); $i += 8) {
        $byte = 0;
        for ($j = 0; $j < 8; $j++) {
            $byte = ($byte << 1) | $bits[$i + $j];
        }
        $dataCw[] = $byte;
    }

    $pads = [0xEC, 0x11];
    $padIdx = 0;
    while (count($dataCw) < $dataCap) {
        $dataCw[] = $pads[$padIdx % 2];
        $padIdx++;
    }

    $allCw = array_merge($dataCw, qr_rs_remainder($dataCw, $ecCap));
    $stream = [];
    foreach ($allCw as $cw) {
        for ($i = 7; $i >= 0; $i--) {
            $stream[] = ($cw >> $i) & 1;
        }
    }

    $grid = array_fill(0, $size, array_fill(0, $size, false));
    $isFunc = array_fill(0, $size, array_fill(0, $size, false));

    $setFunc = static function (int $x, int $y, bool $dark) use (&$grid, &$isFunc, $size): void {
        if ($x >= 0 && $x < $size && $y >= 0 && $y < $size) {
            $grid[$y][$x] = $dark;
            $isFunc[$y][$x] = true;
        }
    };

    $drawFinder = static function (int $cx, int $cy) use ($setFunc): void {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $dist = max(abs($dx), abs($dy));
                $setFunc($cx + $dx, $cy + $dy, $dist !== 2 && $dist !== 4);
            }
        }
    };

    $drawFinder(3, 3);
    $drawFinder($size - 4, 3);
    $drawFinder(3, $size - 4);

    for ($i = 8; $i < $size - 8; $i++) {
        $dark = ($i % 2) === 0;
        $setFunc($i, 6, $dark);
        $setFunc(6, $i, $dark);
    }

    $numAlign = count($align);
    for ($i = 0; $i < $numAlign; $i++) {
        for ($j = 0; $j < $numAlign; $j++) {
            if (($i === 0 && $j === 0) || ($i === 0 && $j === $numAlign - 1) || ($i === $numAlign - 1 && $j === 0)) {
                continue;
            }
            $ax = $align[$i];
            $ay = $align[$j];
            for ($dy = -2; $dy <= 2; $dy++) {
                for ($dx = -2; $dx <= 2; $dx++) {
                    $setFunc($ax + $dx, $ay + $dy, max(abs($dx), abs($dy)) !== 1);
                }
            }
        }
    }

    // Reserve format info cells
    for ($i = 0; $i <= 8; $i++) {
        if ($i !== 6) {
            $setFunc(8, $i, false);
            $setFunc($i, 8, false);
        }
    }
    for ($i = 0; $i < 8; $i++) {
        $setFunc($size - 1 - $i, 8, false);
        if ($i < 7) {
            $setFunc(8, $size - 1 - $i, false);
        }
    }
    $setFunc(8, $size - 8, true); // Dark module

    // Zigzag data placement with mask 0: (x + y) % 2 === 0
    $bitPos = 0;
    $upward = true;
    for ($right = $size - 1; $right >= 1; $right -= 2) {
        if ($right === 6) {
            $right = 5;
        }
        for ($step = 0; $step < $size; $step++) {
            $y = $upward ? ($size - 1 - $step) : $step;
            for ($dx = 0; $dx < 2; $dx++) {
                $x = $right - $dx;
                if ($isFunc[$y][$x]) {
                    continue;
                }
                $bit = $stream[$bitPos] ?? 0;
                $bitPos++;
                if ((($x + $y) % 2) === 0) {
                    $bit ^= 1;
                }
                $grid[$y][$x] = ($bit === 1);
            }
        }
        $upward = !$upward;
    }

    $fmt = qr_format_bits(0);
    for ($i = 0; $i <= 5; $i++) {
        $grid[$i][8] = (($fmt >> $i) & 1) === 1;
    }
    $grid[7][8] = (($fmt >> 6) & 1) === 1;
    $grid[8][8] = (($fmt >> 7) & 1) === 1;
    $grid[8][7] = (($fmt >> 8) & 1) === 1;
    for ($i = 9; $i < 15; $i++) {
        $grid[8][14 - $i] = (($fmt >> $i) & 1) === 1;
    }
    for ($i = 0; $i < 8; $i++) {
        $grid[8][$size - 1 - $i] = (($fmt >> $i) & 1) === 1;
    }
    for ($i = 8; $i < 15; $i++) {
        $grid[$size - 15 + $i][8] = (($fmt >> $i) & 1) === 1;
    }

    $total = $size + $quiet * 2;
    $dim = $total * $modulePx;
    $rects = [];
    for ($y = 0; $y < $size; $y++) {
        for ($x = 0; $x < $size; $x++) {
            if ($grid[$y][$x]) {
                $rx = ($x + $quiet) * $modulePx;
                $ry = ($y + $quiet) * $modulePx;
                $rects[] = "<rect x=\"{$rx}\" y=\"{$ry}\" width=\"{$modulePx}\" height=\"{$modulePx}\"/>";
            }
        }
    }

    return sprintf(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %1$d %1$d" width="220" height="220" role="img" aria-label="QR Code Join"><rect width="%1$d" height="%1$d" fill="#ffffff"/><g fill="#111827">%2$s</g></svg>',
        $dim,
        implode('', $rects)
    );
}