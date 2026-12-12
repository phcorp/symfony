<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Paint;

use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Fragment;

/** @internal */
final class RoundedRectangle
{
    /**
     * Inner radii are clamped insets of the normalized outer curves, and may
     * exceed the clip rectangle. Consumers must not normalize them again.
     *
     * @return list<array{float, float}>
     */
    public static function radii(Fragment $fragment, Rect $box): array
    {
        if (!isset($fragment->style['border-top-left-radius']) && !isset($fragment->style['border-top-right-radius']) && !isset($fragment->style['border-bottom-right-radius']) && !isset($fragment->style['border-bottom-left-radius'])) {
            return [];
        }
        $outer = $fragment->bounds;
        $insets = [max(0.0, $box->x - $outer->x), max(0.0, $box->y - $outer->y), max(0.0, $outer->x + $outer->width - $box->x - $box->width), max(0.0, $outer->y + $outer->height - $box->y - $box->height)];
        $radii = [];
        foreach (['top-left', 'top-right', 'bottom-right', 'bottom-left'] as $index => $corner) {
            $pair = explode(' ', $fragment->style['border-'.$corner.'-radius'] ?? '0 0');
            $radii[] = [max(0.0, (float) $pair[0] - $insets[\in_array($index, [0, 3], true) ? 0 : 2]), max(0.0, (float) ($pair[1] ?? $pair[0]) - $insets[$index < 2 ? 1 : 3])];
        }
        // Layout has already normalized the outer corners. Inset curves may exceed
        // the inner box: fitting them again changes the CSS background/overflow shape.

        return array_any($radii, static fn (array $radius): bool => $radius[0] > 0 && $radius[1] > 0) ? $radii : [];
    }

    public static function contains(Rect $box, array $radii, float $x, float $y): bool
    {
        if ($x < $box->x || $x >= $box->x + $box->width || $y < $box->y || $y >= $box->y + $box->height) {
            return false;
        }
        foreach ($radii as $index => [$rx, $ry]) {
            if ($rx <= 0 || $ry <= 0) {
                continue;
            }
            $left = \in_array($index, [0, 3], true);
            $top = $index < 2;
            $cx = $left ? $box->x + $rx : $box->x + $box->width - $rx;
            $cy = $top ? $box->y + $ry : $box->y + $box->height - $ry;
            if (($left ? $x < $cx : $x > $cx) && ($top ? $y < $cy : $y > $cy) && (($x - $cx) / $rx) ** 2 + (($y - $cy) / $ry) ** 2 > 1) {
                return false;
            }
        }

        return true;
    }
}
