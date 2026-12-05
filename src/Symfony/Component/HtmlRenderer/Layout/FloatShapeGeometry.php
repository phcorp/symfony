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

use Symfony\Component\HtmlRenderer\Css\GradientParser;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Resource\ImageAlpha;

/** @internal */
final class FloatShapeGeometry
{
    private function __construct(private readonly \Closure $span)
    {
    }

    public static function resolve(array $shape, Rect $reference, \Closure $length, float $grow): ?self
    {
        $values = [];
        $radii = [];
        $kind = $shape['kind'];
        foreach ($shape['values'] as $index => $value) {
            if (\in_array($kind, ['circle', 'ellipse'], true) && \in_array($value, ['closest-side', 'farthest-side'], true)) {
                $values[] = $value;
                continue;
            }
            $vertical = 'inset' === $kind ? 0 === $index % 2 : 1 === $index % 2;
            $base = 'circle' === $kind ? hypot($reference->width, $reference->height) / sqrt(2) : ($vertical ? $reference->height : $reference->width);
            $number = $length($value, $base, $vertical);
            if (null === $number || !is_finite($number) || \in_array($kind, ['circle', 'ellipse'], true) && $number < 0 && !\Symfony\Component\HtmlRenderer\Css\Length::isMath($value)) {
                return null;
            }
            $values[] = \in_array($kind, ['circle', 'ellipse'], true) ? max(0.0, $number) : $number;
        }
        foreach ($shape['radii'] as $index => $value) {
            $vertical = 1 === $index % 2;
            $number = $length($value, $vertical ? $reference->height : $reference->width, $vertical);
            if (null === $number || !is_finite($number) || $number < 0 && !\Symfony\Component\HtmlRenderer\Css\Length::isMath($value)) {
                return null;
            }
            $radii[] = max(0.0, $number);
        }
        $at = null;
        if ($shape['at']) {
            $position = GradientParser::position($shape['at'], static fn (string $value, bool $vertical): ?float => $length($value, $vertical ? $reference->height : $reference->width, $vertical));
            if (null === $position) {
                return null;
            }
            $at = [$position[0]['percent'] / 100, $position[1]['percent'] / 100, $position[0]['offset'] * ($position[0]['fromEnd'] ? -1 : 1), $position[1]['offset'] * ($position[1]['fromEnd'] ? -1 : 1)];
        }

        return new self(self::extent($kind, $values, $at, $radii, $reference->x, $reference->y, $reference->width, $reference->height, $grow));
    }

    public static function image(ImageAlpha $alpha, Rect $image, float $grow, ?array $padding = null, ?Rect $clip = null): self
    {
        return new self(static function (float $from, float $to, ?int &$work = null) use ($alpha, $image, $grow, $padding, $clip): ?array {
            $horizontal = $padding[0] ?? $grow;
            $vertical = $padding[1] ?? $grow;
            $first = (int) max(0.0, min((float) $alpha->height, floor(($from - $vertical - $image->y) / $image->height * $alpha->height)));
            $last = (int) max(0.0, min((float) $alpha->height, ceil(($to + $vertical - $image->y) / $image->height * $alpha->height)));
            if (!self::reserveWork($work, $last - $first)) {
                return null;
            }
            $result = null;
            for ($row = $first; $row < $last; ++$row) {
                if (null === $span = $alpha->span($row)) {
                    continue;
                }
                $top = $image->y + $row / $alpha->height * $image->height;
                $bottom = $image->y + ($row + 1) / $alpha->height * $image->height;
                $left = $image->x + $span[0] / $alpha->width * $image->width;
                $right = $image->x + $span[1] / $alpha->width * $image->width;
                if (null !== $clip) {
                    $top = max($top, $clip->y);
                    $bottom = min($bottom, $clip->y + $clip->height);
                    $left = max($left, $clip->x);
                    $right = min($right, $clip->x + $clip->width);
                }
                if ($top >= $bottom || $left >= $right || $top >= $to + $vertical || $bottom <= $from - $vertical) {
                    continue;
                }
                $distance = max(0.0, $top - $to, $from - $bottom);
                $reach = null === $padding ? ($grow > sqrt(\PHP_FLOAT_MAX) ? $grow * sqrt(max(0.0, 1 - ($distance / $grow) ** 2)) : sqrt(max(0.0, $grow * $grow - $distance * $distance))) : $horizontal;
                $result = [min($result[0] ?? \INF, $left - $reach), max($result[1] ?? -\INF, $right + $reach)];
            }

            return $result;
        });
    }

    /**
     * A disabled quota remains null; an active quota remains an integer, including -1 after exhaustion.
     *
     * @template T of int|null
     *
     * @param T $work
     *
     * @param-out (T is int ? int : null) $work
     */
    public function interval(float $from, float $to, ?int &$work = null): ?array
    {
        return self::reserveWork($work, 1) ? ($this->span)($from, $to, $work) : null;
    }

    private static function extent(string $kind, array $values, ?array $at, array $radii, float $left, float $top, float $width, float $height, float $grow): \Closure
    {
        $length = static fn (float|string $value, float $of): float => \is_string($value) ? (float) $value / 100 * $of : $value;
        if ('polygon' === $kind) {
            $points = [];
            for ($i = 0; $i + 1 < \count($values); $i += 2) {
                $points[] = [$left + $length($values[$i], $width), $top + $length($values[$i + 1], $height)];
            }

            $points = self::polygonRuns($points);
            if (\count($points) < 3) {
                return static fn (float $from, float $to, ?int &$work = null): ?array => null;
            }

            return $grow > 0.0 ? self::polygonMargin($points, $grow) : static function (float $from, float $to, ?int &$work = null) use ($points): ?array {
                $span = self::polygonInterval($points, $from, $to, $work);

                return null !== $span && $span[0] !== $span[1] ? $span : null;
            };
        }
        // The others are rectangles with round corners: the circle and the ellipse are all corners
        if ('circle' === $kind || 'ellipse' === $kind) {
            $cx = $left + ($at[0] ?? 0.5) * $width + ($at[2] ?? 0);
            $cy = $top + ($at[1] ?? 0.5) * $height + ($at[3] ?? 0) * 1.0;
            $radius = static fn (float|string $value, float $center, float $from, float $size, float $of): float => match ($value) {
                'closest-side' => max(0.0, min($center - $from, $from + $size - $center)),
                'farthest-side' => max(0.0, $center - $from, $from + $size - $center),
                default => max(0.0, $length($value, $of)),
            };
            if ('circle' === $kind) {
                $value = $values[0] ?? 'closest-side';
                $r = \in_array($value, ['closest-side', 'farthest-side'], true) ? 'closest-side' === $value ? min($radius($value, $cx, $left, $width, 0), $radius($value, $cy, $top, $height, 0)) : max($radius($value, $cx, $left, $width, 0), $radius($value, $cy, $top, $height, 0)) : $radius($value, 0, 0, 0, sqrt($width ** 2 + $height ** 2) / sqrt(2));
                $rx = $ry = $r;
            } else {
                $rx = $radius($values[0] ?? 'closest-side', $cx, $left, $width, $width);
                $ry = $radius($values[1] ?? 'closest-side', $cy, $top, $height, $height);
            }
            $rx += $grow;
            $ry += $grow;
            if ($rx <= 0 || $ry <= 0) {
                return static fn (float $from, float $to, ?int &$work = null): ?array => null;
            }

            return self::roundedRectangle($cx - $rx, $cy - $ry, $cx + $rx, $cy + $ry, array_fill(0, 4, [$rx, $ry]));
        }
        $insets = 'inset' === $kind ? $values : [0.0, 0.0, 0.0, 0.0];
        $x1 = $left + $length($insets[3] ?? 0.0, $width);
        $x2 = $left + $width - $length($insets[1] ?? 0.0, $width);
        $y1 = $top + $length($insets[0] ?? 0.0, $height);
        $y2 = $top + $height - $length($insets[2] ?? 0.0, $height);
        if ($x2 - $x1 <= 0 || $y2 - $y1 <= 0) {
            return static fn (float $from, float $to, ?int &$work = null): ?array => null;
        }
        $corners = [];
        for ($i = 0; $i < 4; ++$i) {
            $corners[] = [max(0.0, $length($radii[2 * $i] ?? 0.0, $width)), max(0.0, $length($radii[2 * $i + 1] ?? 0.0, $height))];
        }
        // Like border-radius: radii too large for a side are all made smaller alike
        $scale = 1.0;
        foreach ([[0, 1, 0, $x2 - $x1], [3, 2, 0, $x2 - $x1], [0, 3, 1, $y2 - $y1], [1, 2, 1, $y2 - $y1]] as [$a, $b, $axis, $side]) {
            $sum = $corners[$a][$axis] + $corners[$b][$axis];
            if ($sum > $side) {
                $scale = min($scale, $side / $sum);
            }
        }
        foreach ($corners as $i => [$rx, $ry]) {
            $corners[$i] = $rx * $scale > 0 && $ry * $scale > 0 ? [$rx * $scale + $grow, $ry * $scale + $grow] : [$grow, $grow];
        }

        return self::roundedRectangle($x1 - $grow, $y1 - $grow, $x2 + $grow, $y2 + $grow, $corners);
    }

    /**
     * @param list<array{float, float}> $corners The radii of the top left, top right, bottom right and bottom left corners
     *
     * @return \Closure(float, float): ?array{float, float}
     */
    private static function roundedRectangle(float $x1, float $y1, float $x2, float $y2, array $corners): \Closure
    {
        // How far in an edge is at a height, in a corner: where the band is closest to the straight part of the edge
        $inside = static function (float $from, float $to, array $top, array $bottom) use ($y1, $y2): float {
            if ($top[1] > 0 && $to < $y1 + $top[1]) {
                $d = ($y1 + $top[1] - $to) / $top[1];

                return $top[0] * (1 - sqrt(max(0.0, 1 - $d * $d)));
            }
            if ($bottom[1] > 0 && $from > $y2 - $bottom[1]) {
                $d = ($from - $y2 + $bottom[1]) / $bottom[1];

                return $bottom[0] * (1 - sqrt(max(0.0, 1 - $d * $d)));
            }

            return 0.0;
        };

        return static function (float $from, float $to, ?int &$work = null) use ($x1, $y1, $x2, $y2, $corners, $inside): ?array {
            if (!self::reserveWork($work, 1)) {
                return null;
            }
            $from = max($from, $y1);
            $to = min($to, $y2);
            if ($from > $to || $from === $to && ($from <= $y1 || $from >= $y2)) {
                return null;
            }

            return [$x1 + $inside($from, $to, $corners[0], $corners[3]), $x2 - $inside($from, $to, $corners[1], $corners[2])];
        };
    }

    private static function polygonInterval(array $points, float $from, float $to, ?int &$work = null): ?array
    {
        if (!self::reserveWork($work, \count($points))) {
            return null;
        }
        $xs = [];
        foreach ($points as $i => [$x1, $y1]) {
            [$x2, $y2] = $points[($i + 1) % \count($points)];
            if ($y2 === $y1 || max($y1, $y2) <= $from || min($y1, $y2) >= $to) {
                continue;
            }
            foreach ([max($from, min($y1, $y2)), min($to, max($y1, $y2))] as $y) {
                $xs[] = $x1 + ($x2 - $x1) * ($y - $y1) / ($y2 - $y1);
            }
        }

        return $xs ? [min($xs), max($xs)] : null;
    }

    private static function polygonMargin(array $points, float $grow): \Closure
    {
        $origin = $points[0];
        $direction = null;
        $area = false;
        foreach ($points as [$x, $y]) {
            if (!is_finite($x - $grow) || !is_finite($x + $grow) || !is_finite($y - $grow) || !is_finite($y + $grow)) {
                return static fn (float $from, float $to, ?int &$work = null): array => [-\INF, \INF];
            }
            $dx = $x - $origin[0];
            $dy = $y - $origin[1];
            $scale = max(abs($dx), abs($dy));
            if (!is_finite($scale)) {
                return static fn (float $from, float $to, ?int &$work = null): array => [-\INF, \INF];
            }
            if ($scale > 0) {
                $vector = [$dx / $scale, $dy / $scale];
                if (null === $direction) {
                    $direction = $vector;
                } elseif ($direction[0] * $vector[1] !== $direction[1] * $vector[0]) {
                    $area = true;
                }
            }
        }
        if (!$area) {
            return static fn (float $from, float $to, ?int &$work = null): ?array => null;
        }
        $corners = array_fill(0, 4, [$grow, $grow]);

        return static function (float $from, float $to, ?int &$work = null) use ($points, $grow, $corners): ?array {
            if (!self::reserveWork($work, 6 * \count($points))) {
                return null;
            }
            $result = null;
            foreach ($points as $i => [$x1, $y1]) {
                [$x2, $y2] = $points[($i + 1) % \count($points)];
                $dx = $x2 - $x1;
                $dy = $y2 - $y1;
                $length = hypot($dx, $dy);
                if (!is_finite($length)) {
                    return [-\INF, \INF];
                }
                $body = null;
                if ($length > 0) {
                    $nx = -$dy / $length * $grow;
                    $ny = $dx / $length * $grow;
                    $body = self::polygonInterval([[$x1 + $nx, $y1 + $ny], [$x2 + $nx, $y2 + $ny], [$x2 - $nx, $y2 - $ny], [$x1 - $nx, $y1 - $ny]], $from, $to);
                }
                $cap = self::roundedRectangle($x1 - $grow, $y1 - $grow, $x1 + $grow, $y1 + $grow, $corners)($from, $to);
                foreach ([$body, $cap] as $span) {
                    if (null !== $span) {
                        $result = [min($result[0] ?? \INF, $span[0]), max($result[1] ?? -\INF, $span[1])];
                    }
                }
            }

            return $result;
        };
    }

    private static function reserveWork(?int &$work, int $amount): bool
    {
        if (null === $work) {
            return true;
        }
        if ($work < $amount) {
            $work = -1;

            return false;
        }
        $work -= $amount;

        return true;
    }

    private static function polygonRuns(array $points): array
    {
        $count = \count($points);
        if ($count < 3) {
            return [];
        }
        $lowest = 0;
        foreach ($points as $i => [$x, $y]) {
            if (!is_finite($x) || !is_finite($y)) {
                return $points;
            }
            if ($y < $points[$lowest][1] || ($y === $points[$lowest][1] && $x < $points[$lowest][0])) {
                $lowest = $i;
            }
        }
        $direction = self::polygonTurn($points[($lowest + $count - 1) % $count], $points[$lowest], $points[($lowest + 1) % $count]);
        if (null === $direction) {
            return $points;
        }
        $step = $direction > 0 ? 1 : -1;
        $anchor = $points[0];
        $tail = $points[($step + $count) % $count];
        $runs = [];
        for ($read = 2; $read <= $count; ++$read) {
            $point = $points[($step * $read + $count) % $count];
            $turn = self::polygonTurn($anchor, $tail, $point);
            if (null === $turn) {
                return $points;
            }
            if (0.0 === $turn) {
                $tail = $point;
                continue;
            }
            $runs[] = $anchor;
            $anchor = $tail;
            $tail = $point;
        }
        $runs[] = $anchor;
        if (\count($runs) > 3) {
            $turn = self::polygonTurn($runs[\count($runs) - 1], $runs[0], $runs[1]);
            if (null === $turn) {
                return $points;
            }
            if (0.0 === $turn) {
                $runs[0] = array_pop($runs);
            }
        }

        return \count($runs) < 3 ? [] : (\count($runs) === $count ? $points : $runs);
    }

    private static function polygonTurn(array $a, array $b, array $c): ?float
    {
        if ($a === $b || $a === $c || $b === $c || ($a[0] === $b[0] && $b[0] === $c[0]) || ($a[1] === $b[1] && $b[1] === $c[1])) {
            return 0.0;
        }
        $ax = $b[0] - $a[0];
        $ay = $b[1] - $a[1];
        $bx = $c[0] - $a[0];
        $by = $c[1] - $a[1];
        foreach ([$ax, $ay, $bx, $by] as $delta) {
            if (!is_finite($delta)) {
                return null;
            }
        }
        $left = $ax * $by;
        $right = $ay * $bx;
        if (!is_finite($left) || !is_finite($right) || (0.0 === $left && 0.0 !== $ax && 0.0 !== $by) || (0.0 === $right && 0.0 !== $ay && 0.0 !== $bx)) {
            return null;
        }
        $cross = $left - $right;
        if (!is_finite($cross)) {
            return null;
        }
        if (0.0 === $cross) {
            // Products of these integral differences are exact in binary64.
            foreach ([$ax, $ay, $bx, $by] as $delta) {
                if (floor($delta) !== $delta || abs($delta) > 67108864) {
                    return null;
                }
            }

            return 0.0;
        }

        return abs($cross) <= 4 * \PHP_FLOAT_EPSILON * (abs($left) + abs($right)) ? null : $cross;
    }
}
