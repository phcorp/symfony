<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Internal;

use Symfony\Component\String\UnicodeString;

/**
 * @experimental
 *
 * @internal
 */
final class VectorRaster
{
    /** The most work drawing an image, in edges crossed by rows and pixels of strokes: the shapes past it are left out */
    public const MAX_WORK = 2000000;
    /** The most dashes drawn on a shape: a pattern that would make more is drawn solid, like a line too fine to see dashed */
    private const MAX_DASHES = 4096;

    /**
     * Draws a text in the largest bitmap font of GD, scaled to its size: as tall as it, its baseline at its point.
     *
     * @param array{float, float} $at
     * @param bool                $middle Whether its point is its middle, not its baseline
     */
    public static function drawText(\GdImage $canvas, string $text, array $at, float $size, string $anchor, int $color, int &$work, bool $middle = false): bool
    {
        $font = 5;
        [$glyphWidth, $glyphHeight] = [imagefontwidth($font), imagefontheight($font)];
        // A size past any canvas, even infinite under a huge scale, is not drawn
        $size = min($size, 1000000.0);
        $height = (int) round($size);
        $width = (int) round(\strlen($text) * $glyphWidth * $size / $glyphHeight);
        if ($height < 1 || $width < 1 || $height > 4 * imagesy($canvas) || $width > 8 * imagesx($canvas)) {
            return true;
        }
        $work += $width * $height;
        if ($work > self::MAX_WORK) {
            return false;
        }
        if (false === $glyphs = imagecreatetruecolor(\strlen($text) * $glyphWidth, $glyphHeight)) {
            return true;
        }
        imagealphablending($glyphs, false);
        imagefill($glyphs, 0, 0, imagecolorallocatealpha($glyphs, 0, 0, 0, 127));
        $rgba = imagecolorsforindex($canvas, $color);
        imagestring($glyphs, $font, 0, 0, $text, imagecolorallocatealpha($glyphs, $rgba['red'], $rgba['green'], $rgba['blue'], $rgba['alpha']));
        imagesavealpha($glyphs, true);
        $left = (int) round($at[0] - match ($anchor) {
            'middle' => $width / 2,
            'end' => $width,
            default => 0,
        });
        // The baseline is about four fifths down the glyphs; the point their middle with dominant-baseline: central
        $top = (int) round($at[1] - $height * ($middle ? 0.5 : 0.8));
        imagecopyresampled($canvas, $glyphs, $left, $top, 0, 0, $width, $height, imagesx($glyphs), $glyphHeight);

        return true;
    }

    /**
     * The text as the font of GD draws it: ASCII, the accents dropped (é is e), the other characters as question marks.
     */
    public static function ascii(string $text): string
    {
        // Created once: creating it from its id takes far longer than transliterating a label
        static $transliterator;
        $transliterator ??= class_exists(\Transliterator::class) ? \Transliterator::create('Latin-ASCII') : false;
        $converted = $transliterator ? $transliterator->transliterate($text) : (new UnicodeString($text))->ascii()->toString();

        // A character, not each of its bytes
        return (string) preg_replace('/[^\x20-\x7E]/u', '?', false !== $converted ? $converted : $text);
    }

    public static function transparent(int $width, int $height): ?\GdImage
    {
        if (false === $image = imagecreatetruecolor($width, $height)) {
            return null;
        }
        imagealphablending($image, false);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagealphablending($image, true);

        return $image;
    }

    /**
     * Runs of pixels sorted and joined where they touch or overlap.
     *
     * @param list<array{int, int}> $runs
     *
     * @return list<array{int, int}>
     */
    public static function merge(array $runs): array
    {
        usort($runs, static fn (array $a, array $b) => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($runs as [$from, $to]) {
            $last = \count($merged) - 1;
            if ($last >= 0 && $from <= $merged[$last][1] + 1) {
                $merged[$last][1] = max($merged[$last][1], $to);
            } else {
                $merged[] = [$from, $to];
            }
        }

        return $merged;
    }

    /**
     * Fades the pixels of the layer in a box by those of a mask drawn on a canvas of the same size: by their luminance
     * times their alpha, or by their alpha alone; pixel by pixel, counted as work before.
     *
     * @param array{int, int, int, int} $box
     */
    public static function fade(\GdImage $layer, ?\GdImage $mask, bool $luminance, array $box, int &$work): bool
    {
        [$left, $top, $right, $bottom] = $box;
        if ($right < $left || $bottom < $top) {
            return true;
        }
        $work += ($right - $left + 1) * ($bottom - $top + 1);
        if ($work > self::MAX_WORK) {
            return false;
        }
        imagealphablending($layer, false);
        for ($y = $top; $y <= $bottom; ++$y) {
            for ($x = $left; $x <= $right; ++$x) {
                $pixel = imagecolorat($layer, $x, $y);
                $alpha = $pixel >> 24 & 0x7F;
                if (127 === $alpha) {
                    continue;
                }
                $value = null !== $mask ? imagecolorat($mask, $x, $y) : 0x7F000000;
                $coverage = (127 - ($value >> 24 & 0x7F)) / 127;
                if ($luminance) {
                    $coverage *= (0.2125 * ($value >> 16 & 0xFF) + 0.7154 * ($value >> 8 & 0xFF) + 0.0721 * ($value & 0xFF)) / 255;
                }
                $faded = 127 - (int) round((127 - $alpha) * $coverage);
                imagesetpixel($layer, $x, $y, $pixel & 0xFFFFFF | $faded << 24);
            }
        }
        imagealphablending($layer, true);

        return true;
    }

    /**
     * Clears the layer outside every mask in a box, copies that box onto the canvas, then clears it.
     *
     * @param list<array<int, list<array{int, int}>>> $masks
     * @param array{int, int, int, int}               $box   Left, top, right and bottom, in the canvas
     */
    public static function composite(\GdImage $canvas, \GdImage $layer, array $masks, array $box, int &$work): bool
    {
        [$left, $top, $right, $bottom] = $box;
        if ($right < $left || $bottom < $top) {
            return true;
        }
        // Copying and clearing a pixel is less work than drawing it, but not none
        $work += (int) (($right - $left + 1) * ($bottom - $top + 1) / 16);
        if ($work > self::MAX_WORK) {
            return false;
        }
        imagealphablending($layer, false);
        $clear = imagecolorallocatealpha($layer, 0, 0, 0, 127);
        for ($row = $top; $row <= $bottom; ++$row) {
            // The runs inside all the masks
            $inside = [[$left, $right]];
            foreach ($masks as $mask) {
                $kept = [];
                foreach ($mask[$row] ?? [] as [$from, $to]) {
                    foreach ($inside as [$a, $b]) {
                        if (max($a, $from) <= min($b, $to)) {
                            $kept[] = [max($a, $from), min($b, $to)];
                        }
                    }
                }
                $inside = self::merge($kept);
            }
            $x = $left;
            foreach ($inside as [$from, $to]) {
                if ($from > $x) {
                    imageline($layer, $x, $row, $from - 1, $row, $clear);
                }
                $x = $to + 1;
            }
            if ($x <= $right) {
                imageline($layer, $x, $row, $right, $row, $clear);
            }
        }
        imagecopy($canvas, $layer, $left, $top, $left, $top, $right - $left + 1, $bottom - $top + 1);
        imagefilledrectangle($layer, $left, $top, $right, $bottom, $clear);
        imagealphablending($layer, true);

        return true;
    }

    /**
     * Fills the subpaths row by row, with the nonzero or the evenodd rule, like SVG.
     *
     * @param list<array{points: list<array{float, float}>, closed: bool}> $subpaths
     * @param int|\Closure(float, float): int                              $color    A color, or that of each point, like a gradient
     */
    public static function fill(\GdImage $canvas, array $subpaths, bool $evenOdd, int|\Closure $color, int $height, int &$work): bool
    {
        if (null === $rows = self::spans($subpaths, $evenOdd, $height, $work)) {
            return false;
        }
        if (\is_int($color)) {
            // The rows with the same runs as the ones above them drawn with them, like the rows of a rectangle
            $start = 0;
            $last = -2;
            $previous = null;
            foreach ($rows as $row => $spans) {
                if (null !== $previous && $spans === $previous && $row === $last + 1) {
                    $last = $row;
                    continue;
                }
                foreach ($previous ?? [] as [$from, $to]) {
                    imagefilledrectangle($canvas, $from, $start, $to, $last, $color);
                }
                [$start, $last, $previous] = [$row, $row, $spans];
            }
            foreach ($previous ?? [] as [$from, $to]) {
                imagefilledrectangle($canvas, $from, $start, $to, $last, $color);
            }

            return true;
        }
        foreach ($rows as $row => $spans) {
            foreach ($spans as [$from, $to]) {
                // Two pixels at a time in the color of the gradient there
                $from = max(-1, $from);
                $to = min(\PHP_INT_MAX >> 1, $to);
                $work += intdiv($to - $from, 2);
                for ($x = $from; $x <= $to; $x += 2) {
                    imageline($canvas, $x, $row, min($x + 1, $to), $row, $color($x + 1.0, $row + 0.5));
                }
            }
        }

        return true;
    }

    /**
     * The pixels inside the subpaths, by row: the first and the last of each run; null past the most work.
     *
     * @param list<array{points: list<array{float, float}>, closed: bool}> $subpaths
     *
     * @return array<int, list<array{int, int}>>|null
     */
    public static function spans(array $subpaths, bool $evenOdd, int $height, int &$work): ?array
    {
        $edges = [];
        $top = \PHP_FLOAT_MAX;
        $bottom = -\PHP_FLOAT_MAX;
        foreach ($subpaths as $subpath) {
            $points = $subpath['points'];
            // A fill closes every subpath
            $points[] = $points[0];
            for ($i = 1, $count = \count($points); $i < $count; ++$i) {
                [$x1, $y1] = $points[$i - 1];
                [$x2, $y2] = $points[$i];
                if ($y1 === $y2) {
                    continue;
                }
                $edges[] = $y1 < $y2 ? [$x1, $y1, $x2, $y2, 1] : [$x2, $y2, $x1, $y1, -1];
                $top = min($top, $y1, $y2);
                $bottom = max($bottom, $y1, $y2);
            }
        }
        $rows = [];
        if (!$edges) {
            return $rows;
        }
        $work += \count($edges);
        // The edges by their top, those a row crosses taken from them as the rows go down
        usort($edges, static fn (array $a, array $b) => $a[1] <=> $b[1]);
        $next = 0;
        $active = [];
        for ($row = max(0, (int) floor($top)); $row <= min($height - 1, (int) ceil($bottom)); ++$row) {
            $y = $row + 0.5;
            while (isset($edges[$next]) && $edges[$next][1] <= $y) {
                $active[] = $edges[$next++];
            }
            $crossings = [];
            foreach ($active as $k => [$x1, $y1, $x2, $y2, $direction]) {
                if ($y2 <= $y) {
                    unset($active[$k]);
                    continue;
                }
                $crossings[] = [$x1 + ($y - $y1) * ($x2 - $x1) / ($y2 - $y1), $direction];
            }
            $work += \count($crossings);
            if ($work > self::MAX_WORK) {
                return null;
            }
            if (\count($crossings) > 2) {
                usort($crossings, static fn (array $a, array $b) => $a[0] <=> $b[0]);
            } elseif (2 === \count($crossings) && $crossings[0][0] > $crossings[1][0]) {
                $crossings = [$crossings[1], $crossings[0]];
            }
            // Inside past a crossing: an odd number of them for evenodd, a winding not zero for nonzero
            $winding = 0;
            foreach ($crossings as $i => [$x, $direction]) {
                $winding += $direction;
                if (($evenOdd ? 0 === $i % 2 : 0 !== $winding) && isset($crossings[$i + 1])) {
                    $from = (int) round($x);
                    $to = (int) round($crossings[$i + 1][0]) - 1;
                    if ($to >= $from) {
                        $rows[$row][] = [$from, $to];
                        // Blending the pixels is work too, most of it for large shapes
                        $work += $to - $from >> 4;
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * Draws the outline of the subpaths, each segment as a band of the width, with their caps and joins.
     *
     * @param list<array{points: list<array{float, float}>, closed: bool}> $subpaths
     * @param 'butt'|'round'|'square'                                      $cap
     * @param 'miter'|'round'|'bevel'                                      $join
     */
    public static function stroke(\GdImage $canvas, array $subpaths, float $width, int $color, int $canvasWidth, int $canvasHeight, int &$work, string $cap = 'butt', string $join = 'miter', float $miterLimit = 4.0): bool
    {
        $half = $width / 2;
        $diagonal = hypot($canvasWidth, $canvasHeight);
        $near = static fn (float $x, float $y): bool => $x > -$width && $y > -$width && $x < $canvasWidth + $width && $y < $canvasHeight + $width;
        // A dot, a cap or a join covers about a square of the width, a miter up to the limit
        $dot = 1 + (int) ($width * $width / 4);
        $corner = 1 + (int) ($width * $width * min($miterLimit, 16.0) / 4);
        foreach ($subpaths as $subpath) {
            // The segments, each with its unit direction, those without length left out
            $segments = [];
            $points = $subpath['points'];
            if ($subpath['closed']) {
                $points[] = $points[0];
            }
            for ($i = 1, $count = \count($points); $i < $count; ++$i) {
                [$x1, $y1] = $points[$i - 1];
                [$x2, $y2] = $points[$i];
                if (($length = hypot($x2 - $x1, $y2 - $y1)) > 0.0) {
                    $segments[] = [$x1, $y1, $x2, $y2, ($x2 - $x1) / $length, ($y2 - $y1) / $length, $length];
                }
            }
            if (!$segments) {
                // A dash of no length: a dot with round caps, a square with square ones
                [$x, $y] = $points[0];
                if (!$subpath['closed'] && 'butt' !== $cap && $near($x, $y)) {
                    if (($work += $dot) > self::MAX_WORK) {
                        return false;
                    }
                    if ('round' === $cap) {
                        imagefilledellipse($canvas, (int) round($x), (int) round($y), (int) round($width), (int) round($width), $color);
                    } else {
                        imagefilledrectangle($canvas, (int) round($x - $half), (int) round($y - $half), (int) round($x + $half), (int) round($y + $half), $color);
                    }
                }
                continue;
            }
            // Square caps go on past the ends by half the width
            $last = \count($segments) - 1;
            if (!$subpath['closed'] && 'square' === $cap) {
                $segments[0][0] -= $segments[0][4] * $half;
                $segments[0][1] -= $segments[0][5] * $half;
                $segments[$last][2] += $segments[$last][4] * $half;
                $segments[$last][3] += $segments[$last][5] * $half;
            }
            foreach ($segments as $i => [$x1, $y1, $x2, $y2, $dx, $dy, $length]) {
                // The pixels the band covers, at most those of the canvas
                $work += 1 + (int) (min($length, $diagonal) * $width / 8);
                if ($work > self::MAX_WORK) {
                    return false;
                }
                // The normal of the segment, half the width long
                $nx = -$dy * $half;
                $ny = $dx * $half;
                imagefilledpolygon($canvas, [(int) round($x1 + $nx), (int) round($y1 + $ny), (int) round($x2 + $nx), (int) round($y2 + $ny), (int) round($x2 - $nx), (int) round($y2 - $ny), (int) round($x1 - $nx), (int) round($y1 - $ny)], $color);
                // The join with the next segment, on the outer side of the turn
                $next = $segments[$i + 1] ?? ($subpath['closed'] ? $segments[0] : null);
                if (null === $next || $width < 2 || !$near($x2, $y2) || $next === $segments[$i]) {
                    continue;
                }
                $turn = $dx * $next[5] - $dy * $next[4];
                if (abs($turn) < 0.001 && $dx * $next[4] + $dy * $next[5] > 0) {
                    continue;
                }
                if (($work += 'round' === $join ? $dot : $corner) > self::MAX_WORK) {
                    return false;
                }
                [$px, $py] = [$next[0], $next[1]];
                if ('round' === $join) {
                    imagefilledellipse($canvas, (int) round($px), (int) round($py), (int) round($width), (int) round($width), $color);
                    continue;
                }
                $side = $turn > 0 ? -1 : 1;
                $ax = $px + $side * $nx;
                $ay = $py + $side * $ny;
                $bx = $px + $side * -$next[5] * $half;
                $by = $py + $side * $next[4] * $half;
                // The miter is where the outer edges meet, unless it is too long for the limit: then bevelled
                $mx = $ax + $bx - 2 * $px;
                $my = $ay + $by - 2 * $py;
                $cosine = ($m = hypot($mx, $my)) > 0 ? $m / 2 / $half : 0.0;
                if ('miter' === $join && $cosine > 0 && 1 / $cosine <= $miterLimit) {
                    $tip = $half / $cosine / $m;
                    imagefilledpolygon($canvas, [(int) round($px), (int) round($py), (int) round($ax), (int) round($ay), (int) round($px + $mx * $tip), (int) round($py + $my * $tip), (int) round($bx), (int) round($by)], $color);
                } else {
                    imagefilledpolygon($canvas, [(int) round($px), (int) round($py), (int) round($ax), (int) round($ay), (int) round($bx), (int) round($by)], $color);
                }
            }
            if (!$subpath['closed'] && 'round' === $cap && $width >= 2) {
                foreach ([[$segments[0][0], $segments[0][1]], [$segments[$last][2], $segments[$last][3]]] as [$x, $y]) {
                    if ($near($x, $y)) {
                        if (($work += $dot) > self::MAX_WORK) {
                            return false;
                        }
                        imagefilledellipse($canvas, (int) round($x), (int) round($y), (int) round($width), (int) round($width), $color);
                    }
                }
            }
        }

        return true;
    }

    /**
     * The dashes of a stroke, as open subpaths: the pattern runs along each subpath from its start, shifted by the
     * offset; drawn solid when it would make too many.
     *
     * @param list<array{points: list<array{float, float}>, closed: bool}> $subpaths
     * @param list<float>                                                  $pattern  An even number of lengths, dashes then gaps, their sum above 0
     *
     * @return list<array{points: list<array{float, float}>, closed: bool}>
     */
    public static function dash(array $subpaths, array $pattern, float $offset): array
    {
        $period = array_sum($pattern);
        $total = 0.0;
        foreach ($subpaths as $subpath) {
            $points = $subpath['points'];
            if ($subpath['closed']) {
                $points[] = $points[0];
            }
            for ($i = 1, $count = \count($points); $i < $count; ++$i) {
                $total += hypot($points[$i][0] - $points[$i - 1][0], $points[$i][1] - $points[$i - 1][1]);
            }
        }
        if ($period <= 0 || $total / $period * \count($pattern) / 2 > self::MAX_DASHES) {
            return $subpaths;
        }
        $dashes = [];
        foreach ($subpaths as $subpath) {
            $points = $subpath['points'];
            if ($subpath['closed']) {
                $points[] = $points[0];
            }
            // Where the pattern starts: the offset into it, the index of the dash or gap, and what is left of it
            $into = fmod($offset, $period);
            if ($into < 0) {
                $into += $period;
            }
            $index = 0;
            while ($into >= $pattern[$index]) {
                $into -= $pattern[$index];
                $index = ($index + 1) % \count($pattern);
            }
            $left = $pattern[$index] - $into;
            $current = 0 === $index % 2 ? [$points[0]] : null;
            for ($i = 1, $count = \count($points); $i < $count; ++$i) {
                [$x1, $y1] = $points[$i - 1];
                [$x2, $y2] = $points[$i];
                $length = hypot($x2 - $x1, $y2 - $y1);
                $at = 0.0;
                while ($length - $at > $left) {
                    $at += $left;
                    $point = [$x1 + ($x2 - $x1) * $at / $length, $y1 + ($y2 - $y1) * $at / $length];
                    if (null !== $current) {
                        $current[] = $point;
                        $dashes[] = ['points' => $current, 'closed' => false];
                        $current = null;
                    } else {
                        $current = [$point];
                    }
                    $index = ($index + 1) % \count($pattern);
                    $left = $pattern[$index];
                }
                $left -= $length - $at;
                if (null !== $current) {
                    $current[] = [$x2, $y2];
                }
            }
            if (null !== $current && \count($current) > 1) {
                $dashes[] = ['points' => $current, 'closed' => false];
            }
        }

        return $dashes;
    }
}
