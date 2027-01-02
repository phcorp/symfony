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

use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Geometry\Rect;

/**
 * @internal
 */
final class FlowGeometry
{
    /**
     * A disabled quota remains null; an active quota remains an integer, including -1 after exhaustion.
     *
     * @template T of int|null
     *
     * @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $floats
     * @param T                                                                                                                                                      $work
     *
     * @param-out (T is int ? int : null) $work
     *
     * @return array{float, float}
     */
    public static function interval(array $floats, float $x, float $y, float $width, float $height, bool $shapes = false, ?int &$work = null): array
    {
        $left = $x;
        $start = 0.0;
        $end = $width;
        foreach ($floats as $float) {
            if (null !== $work && --$work < 0) {
                return [$x, 0.0];
            }
            $bounds = $float['bounds'];
            if ($bounds->y >= $y + $height || $bounds->y + $bounds->height <= $y) {
                continue;
            }
            $from = 0.0;
            $to = $bounds->width;
            if ($shapes && isset($float['shape'])) {
                $span = $float['shape']->interval($y - $bounds->y, $y + $height - $bounds->y, $work);
                if (null !== $work && $work < 0) {
                    return [$x, 0.0];
                }
                if (null === $span) {
                    continue;
                }
                $shapeWidth = $bounds->width - $float['shape-gap'];
                if ($span[1] < 0.0 || $span[0] > $shapeWidth) {
                    continue;
                }
                $distance = 'left' === $float['side'] ? $span[1] : $shapeWidth - $span[0];
                $distance = max(0.0, min($shapeWidth, ($float['shape-quantize'])($distance)));
                $from = $shapeWidth - $distance;
                $to = $distance + $float['shape-gap'];
                if (!is_finite($from) || !is_finite($to)) {
                    $from = 0.0;
                    $to = $bounds->width;
                }
            }
            if ('left' === $float['side']) {
                $left = max($left, $bounds->x + $to);
                $start = max($start, ($bounds->x - $x) + $to);
            } else {
                $end = min($end, ($bounds->x - $x) + $from);
            }
        }

        return [$left, max(0.0, $end - $start)];
    }

    /**
     * Where Chrome puts a line that takes no room at an offset beside floats that leave it none: there, unless its
     * exclusion space closed the band off. Its shelves narrow with the floats placed below them too, and one is dropped
     * when a float below leaves it a negative width and keeps no closed-off area above it: a right float wholly left of
     * the band, or a left float wholly right of it. The line then goes down to the next shelf.
     *
     * @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $floats The floats in their order of placement
     */
    public static function emptyLineTop(array $floats, float $x, float $y, float $width, float $height): float
    {
        // Only a band with a negative room can be closed off; floats with shapes keep the rectangular placement
        if (\count($floats) > 64) {
            return $y;
        }
        $left = $x;
        $right = $x + $width;
        foreach ($floats as $float) {
            $bounds = $float['bounds'];
            if (isset($float['shape'])) {
                return $y;
            }
            if ($bounds->y < $y + $height && $bounds->y + $bounds->height > $y && $bounds->width > 0) {
                'left' === $float['side'] ? $left = max($left, $bounds->x + $bounds->width) : $right = min($right, $bounds->x);
            }
        }
        if ($left <= $right) {
            return $y;
        }
        // The shelves (top, left, right, the bottoms of the floats at each edge) and closed-off areas (top, bottom) of
        // the exclusion space, the edges of the container left to the query
        $shelves = [[-\INF, -\INF, \INF, [], []]];
        $areas = [];
        foreach ($floats as $float) {
            $bounds = $float['bounds'];
            [$start, $end, $top, $bottom] = [$bounds->x, $bounds->x + $bounds->width, $bounds->y, $bounds->y + $bounds->height];
            if ($end <= $start) {
                continue;
            }
            $isLeft = 'left' === $float['side'];
            for ($index = 0; $index < \count($shelves); ++$index) {
                $shelf = $shelves[$index];
                $between = $bottom >= $shelf[0] && (!isset($shelves[$index + 1]) || $bottom < $shelves[$index + 1][0]);
                $copy = $shelf;
                $below = $top > $shelf[0];
                if ($below && ($isLeft ? $start <= $shelf[2] && $end > $shelf[1] : $start < $shelf[2] && $end >= $shelf[1])) {
                    $areas[] = [$shelf[0], $top, $shelf[1], $shelf[2]];
                }
                if ($below || $bottom > $shelf[0]) {
                    if ($isLeft && $end >= $shelf[1]) {
                        $shelf[3] = $end > $shelf[1] ? [$bottom] : [...$shelf[3], $bottom];
                        $shelf[1] = $end;
                    } elseif (!$isLeft && $start <= $shelf[2]) {
                        $shelf[4] = $start < $shelf[2] ? [$bottom] : [...$shelf[4], $bottom];
                        $shelf[2] = $start;
                    }
                    $shelves[$index] = $shelf;
                    if ($shelf[1] > $shelf[2] || $index > 0 && $shelf[1] === $shelves[$index - 1][1] && $shelf[2] === $shelves[$index - 1][2]) {
                        array_splice($shelves, $index, 1);
                        --$index;
                    }
                }
                if ($between) {
                    if ($bottom !== $copy[0]) {
                        $leftEdges = array_values(array_filter($copy[3], static fn (float $edge): bool => $edge > $bottom));
                        $rightEdges = array_values(array_filter($copy[4], static fn (float $edge): bool => $edge > $bottom));
                        array_splice($shelves, $index + 1, 0, [[$bottom, $leftEdges ? $copy[1] : -\INF, $rightEdges ? $copy[2] : \INF, $leftEdges, $rightEdges]]);
                    }
                    break;
                }
            }
        }
        // The first opportunity at the offset or below it, as the line takes the first it fits: a closed-off area that
        // reaches past the offset and holds the line, or a shelf
        $first = \INF;
        foreach ($areas as [$areaTop, $areaBottom, $areaLeft, $areaRight]) {
            $from = max($areaTop, $y);
            if ($areaBottom > $y && min($areaRight, $x + $width) >= max($areaLeft, $x) && $areaBottom - $from >= $height) {
                $first = min($first, $from);
            }
        }
        foreach ($shelves as $shelf) {
            $first = min($first, max($shelf[0], $y));
        }

        return is_finite($first) ? $first : $y;
    }

    public static function clear(array $floats, float $y, string $side): float
    {
        if (!\in_array($side, ['left', 'right', 'both'], true)) {
            return $y;
        }
        foreach ($floats as $float) {
            if ('both' === $side || $side === $float['side']) {
                $y = max($y, $float['bounds']->y + $float['bounds']->height);
            }
        }

        return $y;
    }

    public static function nextEnd(array $floats, float $y, float $height = 0.0): ?float
    {
        $next = null;
        foreach ($floats as $float) {
            $bottom = $float['bounds']->y + $float['bounds']->height;
            if (($float['bounds']->y <= $y || $height > 0 && $float['bounds']->y < $y + $height) && $bottom > $y) {
                $next = null === $next ? $bottom : min($next, $bottom);
            }
        }

        return $next;
    }

    public static function nextFit(array $floats, float $x, float $y, float $width, float $height, float $required, int &$work, ?LayoutMetricsInterface $metrics = null, ?FontStyle $font = null): ?float
    {
        $end = self::nextEnd($floats, $y, $height);
        if (null === $end || $work < 0 || $height <= 0) {
            return $end;
        }
        $limit = $end;
        $shaped = false;
        foreach ($floats as $float) {
            $bounds = $float['bounds'];
            if ($bounds->y > $y) {
                $limit = min($limit, $bounds->y);
            }
            $shaped = $shaped || isset($float['shape']) && $bounds->y < $y + $height && $bounds->y + $bounds->height > $y;
        }
        if (!$shaped) {
            return $end;
        }
        $step = $metrics?->constrainLength(1.0, 'shape-fit-step', true, $font) ?? 1.0;
        if (!is_finite($step) || $step <= 0) {
            return $end;
        }
        for ($index = 1;; ++$index) {
            $top = $y + $index * $step;
            if ($top >= $limit) {
                return $limit;
            }
            if (!is_finite($top) || $top <= $y) {
                return $end;
            }
            [, $room] = self::interval($floats, $x, $top, $width, $height, true, $work);
            if ($work < 0) {
                return $end;
            }
            if ($required <= $room) {
                return $top;
            }
        }
    }

    public static function floatGap(Box $box, FontStyle $font, ?LayoutMetricsInterface $metrics): float
    {
        return null === $box->node && null !== $box->image ? 0.0 : max(0.0, $metrics?->constrainLength(0.0, 'float-exclusion-gap', false, $font) ?? 0.0);
    }

    /** @return array{float, float} */
    public static function indentInterval(float $start, float $width, float $indent, string $direction): array
    {
        return [$start + ('rtl' === $direction ? 0.0 : $indent), max(0.0, $width - $indent)];
    }
}
