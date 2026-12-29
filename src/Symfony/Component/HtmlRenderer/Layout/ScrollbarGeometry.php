<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Layout;

use Symfony\Component\HtmlRenderer\Geometry\Rect;

/** @internal */
final class ScrollbarGeometry
{
    /** @return array<string, Rect> Painted tracks and the non-activating corner between two bars. */
    public static function regions(Fragment $fragment): array
    {
        if (null === $scroll = $fragment->scroll) {
            return [];
        }
        $port = $scroll->port;
        $rtl = 'rtl' === ($fragment->style['direction'] ?? 'ltr');
        $regions = [];
        if ($scroll->horizontalBar && $port->width > 0 && $scroll->reserved[2] > 0) {
            $regions['x'] = new Rect($port->x, $port->y + $port->height, $port->width, $scroll->reserved[2]);
        }
        if ($scroll->verticalBar && $port->height > 0 && $scroll->reserved[$rtl ? 3 : 1] > 0) {
            $regions['y'] = new Rect($rtl ? $port->x - $scroll->reserved[3] : $port->x + $port->width, $port->y, $scroll->reserved[$rtl ? 3 : 1], $port->height);
        }
        if (isset($regions['x'], $regions['y'])) {
            $regions['corner'] = new Rect($regions['y']->x, $regions['x']->y, $regions['y']->width, $regions['x']->height);
        }

        return $regions;
    }

    /**
     * The thumb painted in a scrollbar track.
     *
     * @return array{Rect, float} The thumb, and the scroll offset one unit of thumb travel stands for
     */
    public static function thumb(Rect $track, ScrollGeometry $scroll, bool $vertical, ?LayoutMetricsInterface $metrics): array
    {
        $extent = $vertical ? $track->height : $track->width;
        $viewport = $vertical ? $scroll->port->height : $scroll->port->width;
        // The range a right-to-left box scrolls starts below zero
        $minimum = $vertical ? 0.0 : $scroll->minX;
        $maximum = ($vertical ? $scroll->maxY : $scroll->maxX) - $minimum;
        $length = self::thumbLength($extent, $viewport, $viewport + $maximum);
        $length = max(0.0, min($extent, $metrics?->constrainLength($length, 'scrollbar-thumb-length', $vertical) ?? $length));
        $offset = self::thumbOffset($extent, $length, $viewport, $viewport + $maximum, $vertical ? $scroll->offsetY : $scroll->offsetX - $minimum);
        $offset = max(0.0, min($extent - $length, $metrics?->constrainLength($offset, 'scrollbar-thumb-offset', $vertical) ?? $offset));
        $thumb = $vertical ? new Rect($track->x, $track->y + $offset, $track->width, $length) : new Rect($track->x + $offset, $track->y, $length, $track->height);

        return [$thumb, $extent > $length ? $maximum / ($extent - $length) : 0.0];
    }

    public static function thumbLength(float $track, float $viewport, float $content): float
    {
        if ($content <= $viewport) {
            return max(0.0, $track);
        }

        return max(0.0, min($track, $track * $viewport / $content));
    }

    public static function thumbOffset(float $track, float $thumb, float $viewport, float $content, float $offset): float
    {
        $maximum = $content - $viewport;
        if ($maximum <= 0) {
            return 0.0;
        }

        return max(0.0, $track - $thumb) * max(0.0, min($maximum, $offset)) / $maximum;
    }
}
