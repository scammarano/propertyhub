<?php
declare(strict_types=1);

/**
 * Generador de códigos QR sin dependencias (ISO/IEC 18004), nivel de corrección M,
 * versiones 1 a 10, modos numérico y byte. Suficiente para credenciales de acceso
 * (números de tarjeta, tokens cortos) que deben leer lectores de distintas marcas.
 */
final class QrCode
{
    /** [datos por bloque..., ec por bloque] para nivel M, versiones 1-10. */
    private const BLOCKS = [
        1 => [[16], 10], 2 => [[28], 16], 3 => [[44], 26], 4 => [[32, 32], 18], 5 => [[43, 43], 24],
        6 => [[27, 27, 27, 27], 16], 7 => [[31, 31, 31, 31], 18], 8 => [[38, 38, 39, 39], 22],
        9 => [[36, 36, 36, 37, 37], 22], 10 => [[43, 43, 43, 43, 44], 26],
    ];
    private const ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];

    private static array $exp = [];
    private static array $log = [];

    /** @return list<list<bool>> matriz (true = módulo oscuro) */
    public static function matrix(string $data): array
    {
        $numeric = $data !== '' && ctype_digit($data);
        $bits = [];
        $version = 0;
        foreach (self::BLOCKS as $v => [$blocks]) {
            $capacity = array_sum($blocks) * 8;
            $countBits = $numeric ? ($v < 10 ? 10 : 12) : ($v < 10 ? 8 : 16);
            $need = 4 + $countBits + ($numeric ? self::numericBits(strlen($data)) : strlen($data) * 8);
            if ($need <= $capacity) { $version = $v; break; }
        }
        if ($version === 0) throw new InvalidArgumentException('El contenido es demasiado largo para el código QR.');
        [$blocks, $ecLen] = self::BLOCKS[$version];
        $capacity = array_sum($blocks) * 8;
        $push = static function (int $value, int $len) use (&$bits): void { for ($i = $len - 1; $i >= 0; $i--) $bits[] = ($value >> $i) & 1; };
        if ($numeric) {
            $push(0b0001, 4);
            $push(strlen($data), $version < 10 ? 10 : 12);
            foreach (str_split($data, 3) as $chunk) $push((int) $chunk, [1 => 4, 2 => 7, 3 => 10][strlen($chunk)]);
        } else {
            $push(0b0100, 4);
            $push(strlen($data), $version < 10 ? 8 : 16);
            foreach (str_split($data) as $ch) $push(ord($ch), 8);
        }
        for ($i = 0; $i < 4 && count($bits) < $capacity; $i++) $bits[] = 0;
        while (count($bits) % 8) $bits[] = 0;
        $codewords = [];
        foreach (array_chunk($bits, 8) as $byte) $codewords[] = bindec(implode('', $byte));
        for ($pad = 0; count($codewords) < $capacity / 8; $pad++) $codewords[] = $pad % 2 ? 0x11 : 0xEC;

        // Bloques, corrección de errores e intercalado.
        $dataBlocks = [];
        $ecBlocks = [];
        $offset = 0;
        foreach ($blocks as $len) {
            $chunk = array_slice($codewords, $offset, $len);
            $offset += $len;
            $dataBlocks[] = $chunk;
            $ecBlocks[] = self::reedSolomon($chunk, $ecLen);
        }
        $final = [];
        for ($i = 0, $max = max($blocks); $i < $max; $i++) foreach ($dataBlocks as $b) if (isset($b[$i])) $final[] = $b[$i];
        for ($i = 0; $i < $ecLen; $i++) foreach ($ecBlocks as $b) $final[] = $b[$i];

        $size = 17 + 4 * $version;
        $m = array_fill(0, $size, array_fill(0, $size, null)); // null = libre
        self::functionPatterns($m, $version, $size);
        $stream = [];
        foreach ($final as $cw) for ($i = 7; $i >= 0; $i--) $stream[] = ($cw >> $i) & 1;
        $reserved = $m;
        self::placeData($m, $stream, $size);

        $best = null;
        $bestScore = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = self::applyMask($m, $reserved, $mask, $size);
            self::formatInfo($candidate, $mask, $size);
            $score = self::penalty($candidate, $size);
            if ($score < $bestScore) { $bestScore = $score; $best = $candidate; }
        }
        return array_map(static fn(array $row) => array_map(static fn($v) => (bool) $v, $row), $best);
    }

    private static function numericBits(int $len): int
    {
        return intdiv($len, 3) * 10 + [0 => 0, 1 => 4, 2 => 7][$len % 3];
    }

    private static function gf(): void
    {
        if (self::$exp) return;
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            self::$exp[$i] = $x;
            self::$log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) $x ^= 0x11D;
        }
        for ($i = 255; $i < 512; $i++) self::$exp[$i] = self::$exp[$i - 255];
    }

    private static function mul(int $a, int $b): int
    {
        return ($a === 0 || $b === 0) ? 0 : self::$exp[self::$log[$a] + self::$log[$b]];
    }

    private static function reedSolomon(array $data, int $ecLen): array
    {
        self::gf();
        $gen = [1];
        for ($i = 0; $i < $ecLen; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            foreach ($gen as $j => $c) {
                $next[$j] ^= $c;
                $next[$j + 1] ^= self::mul($c, self::$exp[$i]);
            }
            $gen = $next;
        }
        $res = array_merge($data, array_fill(0, $ecLen, 0));
        for ($i = 0; $i < count($data); $i++) {
            $coef = $res[$i];
            if ($coef === 0) continue;
            for ($j = 0; $j < count($gen); $j++) $res[$i + $j] ^= self::mul($gen[$j], $coef);
        }
        return array_slice($res, count($data));
    }

    private static function functionPatterns(array &$m, int $version, int $size): void
    {
        foreach ([[0, 0], [$size - 7, 0], [0, $size - 7]] as [$r, $c]) {
            for ($i = -1; $i <= 7; $i++) for ($j = -1; $j <= 7; $j++) {
                $rr = $r + $i; $cc = $c + $j;
                if ($rr < 0 || $cc < 0 || $rr >= $size || $cc >= $size) continue;
                $inner = $i >= 0 && $i <= 6 && $j >= 0 && $j <= 6;
                $m[$rr][$cc] = $inner && ($i === 0 || $i === 6 || $j === 0 || $j === 6 || ($i >= 2 && $i <= 4 && $j >= 2 && $j <= 4)) ? 1 : 0;
            }
        }
        for ($i = 8; $i < $size - 8; $i++) { $m[6][$i] = $i % 2 === 0 ? 1 : 0; $m[$i][6] = $i % 2 === 0 ? 1 : 0; }
        $pos = self::ALIGN[$version];
        $last = $pos ? $pos[count($pos) - 1] : 0;
        foreach ($pos as $r) foreach ($pos as $c) {
            if (($r === 6 && $c === 6) || ($r === 6 && $c === $last) || ($r === $last && $c === 6)) continue; // esquinas de los buscadores
            for ($i = -2; $i <= 2; $i++) for ($j = -2; $j <= 2; $j++) $m[$r + $i][$c + $j] = (max(abs($i), abs($j)) !== 1) ? 1 : 0;
        }
        // Zonas reservadas de formato y módulo oscuro.
        for ($i = 0; $i < 9; $i++) { if ($m[8][$i] === null) $m[8][$i] = 0; if ($m[$i][8] === null) $m[$i][8] = 0; }
        for ($i = 0; $i < 8; $i++) { $m[8][$size - 1 - $i] = 0; $m[$size - 1 - $i][8] = 0; }
        $m[$size - 8][8] = 1;
        if ($version >= 7) {
            $info = $version << 12;
            $rem = $info;
            for ($i = 17; $i >= 12; $i--) if ($rem & (1 << $i)) $rem ^= 0x1F25 << ($i - 12);
            $info |= $rem;
            for ($i = 0; $i < 18; $i++) {
                $bit = ($info >> $i) & 1;
                $a = intdiv($i, 3); $b = $i % 3 + $size - 11;
                $m[$a][$b] = $bit;
                $m[$b][$a] = $bit;
            }
        }
    }

    private static function placeData(array &$m, array $stream, int $size): void
    {
        $idx = 0;
        $upward = true;
        for ($col = $size - 1; $col > 0; $col -= 2) {
            if ($col === 6) $col--;
            for ($k = 0; $k < $size; $k++) {
                $row = $upward ? $size - 1 - $k : $k;
                for ($c = 0; $c < 2; $c++) {
                    $cc = $col - $c;
                    if ($m[$row][$cc] !== null) continue;
                    $m[$row][$cc] = $stream[$idx++] ?? 0;
                }
            }
            $upward = !$upward;
        }
    }

    private static function applyMask(array $m, array $reserved, int $mask, int $size): array
    {
        for ($r = 0; $r < $size; $r++) for ($c = 0; $c < $size; $c++) {
            if ($reserved[$r][$c] !== null) continue;
            $flip = match ($mask) {
                0 => ($r + $c) % 2 === 0, 1 => $r % 2 === 0, 2 => $c % 3 === 0, 3 => ($r + $c) % 3 === 0,
                4 => (intdiv($r, 2) + intdiv($c, 3)) % 2 === 0, 5 => ($r * $c) % 2 + ($r * $c) % 3 === 0,
                6 => (($r * $c) % 2 + ($r * $c) % 3) % 2 === 0, 7 => (($r + $c) % 2 + ($r * $c) % 3) % 2 === 0,
            };
            if ($flip) $m[$r][$c] ^= 1;
        }
        return $m;
    }

    private static function formatInfo(array &$m, int $mask, int $size): void
    {
        $data = (0b00 << 3) | $mask; // nivel M = 00
        $rem = $data << 10;
        for ($i = 14; $i >= 10; $i--) if ($rem & (1 << $i)) $rem ^= 0x537 << ($i - 10);
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = static fn(int $i): int => ($bits >> $i) & 1;
        // Primera copia, alrededor del buscador superior izquierdo.
        for ($i = 0; $i <= 5; $i++) $m[$i][8] = $bit($i);
        $m[7][8] = $bit(6);
        $m[8][8] = $bit(7);
        $m[8][7] = $bit(8);
        for ($i = 9; $i < 15; $i++) $m[8][14 - $i] = $bit($i);
        // Segunda copia, junto a los otros dos buscadores.
        for ($i = 0; $i < 8; $i++) $m[8][$size - 1 - $i] = $bit($i);
        for ($i = 8; $i < 15; $i++) $m[$size - 15 + $i][8] = $bit($i);
        $m[$size - 8][8] = 1;
    }

    private static function penalty(array $m, int $size): int
    {
        $score = 0;
        for ($pass = 0; $pass < 2; $pass++) {
            for ($i = 0; $i < $size; $i++) {
                $run = 1;
                $line = [];
                for ($j = 0; $j < $size; $j++) $line[] = $pass === 0 ? $m[$i][$j] : $m[$j][$i];
                for ($j = 1; $j < $size; $j++) {
                    if ($line[$j] === $line[$j - 1]) { $run++; } else { if ($run >= 5) $score += $run - 2; $run = 1; }
                }
                if ($run >= 5) $score += $run - 2;
                $s = implode('', $line);
                $score += 40 * (substr_count($s, '10111010000') + substr_count($s, '00001011101'));
            }
        }
        for ($i = 0; $i < $size - 1; $i++) for ($j = 0; $j < $size - 1; $j++) {
            $v = $m[$i][$j];
            if ($v === $m[$i + 1][$j] && $v === $m[$i][$j + 1] && $v === $m[$i + 1][$j + 1]) $score += 3;
        }
        $dark = 0;
        foreach ($m as $row) $dark += array_sum($row);
        $score += (int) floor(abs($dark * 100 / ($size * $size) - 50) / 5) * 10;
        return $score;
    }

    public static function svg(string $data, int $module = 8, int $quiet = 4): string
    {
        $m = self::matrix($data);
        $n = count($m) + 2 * $quiet;
        $path = '';
        foreach ($m as $r => $row) foreach ($row as $c => $on) if ($on) $path .= 'M'.($c + $quiet).' '.($r + $quiet).'h1v1h-1z';
        $px = $n * $module;
        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$px.'" height="'.$px.'" viewBox="0 0 '.$n.' '.$n.'" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><path d="'.$path.'" fill="#000"/></svg>';
    }

    public static function png(string $data, int $module = 10, int $quiet = 4): string
    {
        if (!function_exists('imagecreate')) throw new RuntimeException('La extensión GD no está disponible para generar PNG.');
        $m = self::matrix($data);
        $n = (count($m) + 2 * $quiet) * $module;
        $img = imagecreate($n, $n);
        $white = imagecolorallocate($img, 255, 255, 255);
        $black = imagecolorallocate($img, 0, 0, 0);
        imagefill($img, 0, 0, $white);
        foreach ($m as $r => $row) foreach ($row as $c => $on) if ($on) imagefilledrectangle($img, ($c + $quiet) * $module, ($r + $quiet) * $module, ($c + $quiet + 1) * $module - 1, ($r + $quiet + 1) * $module - 1, $black);
        ob_start();
        imagepng($img);
        imagedestroy($img);
        return (string) ob_get_clean();
    }
}
