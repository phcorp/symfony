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

/** @internal Encodes already allocated raster pixels as terminal half-block cells. */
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
                $line .= match (true) {
                    null === $top && null === $bottom => "\x1b[0m ",
                    null === $bottom => "\x1b[0m\x1b[38;2;{$top[0]};{$top[1]};{$top[2]}m▀",
                    null === $top => "\x1b[0m\x1b[38;2;{$bottom[0]};{$bottom[1]};{$bottom[2]}m▄",
                    default => "\x1b[38;2;{$top[0]};{$top[1]};{$top[2]};48;2;{$bottom[0]};{$bottom[1]};{$bottom[2]}m▀",
                };
            }
            $lines[] = $line."\x1b[0m";
        }

        return $lines;
    }
}
