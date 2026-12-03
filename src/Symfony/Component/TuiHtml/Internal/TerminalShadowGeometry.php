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

use Symfony\Component\TuiHtml\Style\Shadow;

/** @internal Whole-cell approximation shared by native chrome and display-list painting. */
final class TerminalShadowGeometry
{
    public static function outset(int $width, int $height, Shadow $shadow, ?int $extentX = null): array
    {
        [$x,$y] = $shadow->extents();
        $x = $extentX ?? $x;
        $blur = $shadow->blur > 0 && $x > 0 && $y > 0 ? 1 : 0;
        $top = max(0, $shadow->y - $shadow->spread);
        $start = min(max(0, $shadow->x - $shadow->spread), $width);
        $below = $width - $start + $x - $blur;

        return ['top' => $top, 'start' => $start, 'blur' => $blur, 'extent' => [$x, $y], 'bands' => [
            ['x' => $width, 'y' => $top, 'width' => $x - $blur, 'height' => max(0, $height - $top), 'glyph' => ' '],
            ['x' => $width + $x - $blur, 'y' => $top, 'width' => $blur, 'height' => max(0, $height - $top), 'glyph' => '▌'],
            ['x' => $start, 'y' => $height, 'width' => $below, 'height' => max(0, $y - $blur), 'glyph' => ' '],
            ['x' => $start, 'y' => $height + $y - $blur, 'width' => $below, 'height' => $blur, 'glyph' => '▀'],
            ['x' => $width + $x - $blur, 'y' => $height, 'width' => $blur, 'height' => max(0, $y - $blur), 'glyph' => '▌'],
            ['x' => $width + $x - $blur, 'y' => $height + $y - $blur, 'width' => $blur, 'height' => $blur, 'glyph' => '▘'],
        ]];
    }

    public static function isRing(float $x, float $y, float $blur, float $spread, bool $inset): bool
    {
        return 0.0 === $x && 0.0 === $y && 0.0 === $blur && $spread > 0 && (!$inset || $spread * 8 <= 4);
    }

    public static function ringPattern(float $spread, bool $inset): string
    {
        return $inset ? \Symfony\Component\TuiHtml\Style\BorderPattern::RING_INSET : ($spread * 8 <= 2.0 ? \Symfony\Component\TuiHtml\Style\BorderPattern::RING : \Symfony\Component\TuiHtml\Style\BorderPattern::RING_THICK);
    }

    public static function fillsBox(float $x, float $y, float $blur, float $spread): bool
    {
        return 0.0 === $x && 0.0 === $y && 0.0 === $blur && $spread >= 100;
    }

    public static function ringBands(int $width, int $height, string $pattern): array
    {
        if ($width < 1 || $height < 1) {
            return [];
        }
        $chars = \Symfony\Component\TuiHtml\Style\BorderPattern::fromName($pattern)->getChars();
        $bands = [['x' => 0, 'y' => 0, 'width' => 1, 'height' => 1, 'glyph' => $chars[0][0]]];
        if ($width > 1) {
            $bands[] = ['x' => 1, 'y' => 0, 'width' => max(0, $width - 2), 'height' => 1, 'glyph' => $chars[0][1]];
            $bands[] = ['x' => $width - 1, 'y' => 0, 'width' => 1, 'height' => 1, 'glyph' => $chars[0][2]];
        }
        if ($height > 1) {
            $bands[] = ['x' => 0, 'y' => 1, 'width' => 1, 'height' => max(0, $height - 2), 'glyph' => $chars[1][0]];
            $bands[] = ['x' => 0, 'y' => $height - 1, 'width' => 1, 'height' => 1, 'glyph' => $chars[2][0]];
            if ($width > 1) {
                $bands[] = ['x' => $width - 1, 'y' => 1, 'width' => 1, 'height' => max(0, $height - 2), 'glyph' => $chars[1][2]];
                $bands[] = ['x' => 1, 'y' => $height - 1, 'width' => max(0, $width - 2), 'height' => 1, 'glyph' => $chars[2][1]];
                $bands[] = ['x' => $width - 1, 'y' => $height - 1, 'width' => 1, 'height' => 1, 'glyph' => $chars[2][2]];
            }
        }

        return $bands;
    }

    public static function inset(int $width, int $height, Shadow $shadow): array
    {
        $x = min(abs($shadow->x), $width);
        $y = min(abs($shadow->y), $height);

        return [
            ['x' => 0, 'y' => $shadow->y > 0 ? 0 : $height - $y, 'width' => $width, 'height' => $y],
            ['x' => $shadow->x > 0 ? 0 : $width - $x, 'y' => $shadow->y > 0 ? $y : 0, 'width' => $x, 'height' => $height - $y],
        ];
    }
}
