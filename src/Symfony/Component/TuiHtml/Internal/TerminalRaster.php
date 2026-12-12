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

use Symfony\Component\TuiHtml\Style\RasterImage;

/**
 * Encodes already allocated raster pixels as terminal half-block cells.
 *
 * @experimental
 *
 * @internal
 */
final class TerminalRaster
{
    /** @return list<string> */
    public static function draw(string $data, int $columns, int $rows, bool $fromImage = true, bool $pixelated = false): array
    {
        $image = new RasterImage($data)->withRendering($fromImage, $pixelated);
        if (!$image->isDrawable()) {
            return [];
        }
        $lines = [];
        foreach ($image->cellRows($columns, $rows) as $cells) {
            $line = '';
            foreach ($cells as [$top, $bottom]) {
                $line .= self::cell($top, $bottom);
            }
            $lines[] = $line."\x1b[0m";
        }

        return $lines;
    }

    /**
     * A half-block cell of two pixels, the top one and the bottom one, null for none: an upper half block in the color
     * of the top one over the bottom one, a lower half block, or a space.
     *
     * @param array{int, int, int}|null $top
     * @param array{int, int, int}|null $bottom
     * @param bool                      $clear  Whether the cell first resets the style before it, the background of a half block shown
     */
    public static function cell(?array $top, ?array $bottom, bool $clear = true): string
    {
        $reset = $clear ? "\x1b[0m" : '';

        return match (true) {
            null === $top && null === $bottom => $reset.' ',
            null === $bottom => $reset."\x1b[38;2;{$top[0]};{$top[1]};{$top[2]}m▀",
            null === $top => $reset."\x1b[38;2;{$bottom[0]};{$bottom[1]};{$bottom[2]}m▄",
            default => "\x1b[38;2;{$top[0]};{$top[1]};{$top[2]};48;2;{$bottom[0]};{$bottom[1]};{$bottom[2]}m▀",
        };
    }
}
