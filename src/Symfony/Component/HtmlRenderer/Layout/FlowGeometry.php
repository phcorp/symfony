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
