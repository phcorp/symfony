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

use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Vector\SvgDocument;
use Symfony\Component\HtmlRenderer\Vector\SvgStyle;

/**
 * @experimental
 *
 * @internal
 */
final class VectorPaint
{
    /** The CSS named colors that are ANSI colors for text */
    private const CSS_NAMES = ['black' => '#000000', 'red' => '#ff0000', 'green' => '#008000', 'yellow' => '#ffff00', 'blue' => '#0000ff', 'magenta' => '#ff00ff', 'cyan' => '#00ffff', 'white' => '#ffffff', 'gray' => '#808080', 'grey' => '#808080'];

    /**
     * A paint: a color with its alpha, 'current' for currentColor, null for none; a paint server, like a gradient, is
     * its fallback color, else none.
     *
     * @param array{int, int, int, float}|'current'|null $color The color property, for currentColor
     *
     * @return array{int, int, int, float}|'current'|null
     */
    public static function paint(string $value, array|string|null $color): array|string|null
    {
        $value = strtolower(trim($value));
        if (str_starts_with($value, 'url(')) {
            $value = trim((string) preg_replace('/^url\([^)]*\)/', '', $value));
            if ('' === $value) {
                return null;
            }
        }
        if ('none' === $value || 'transparent' === $value) {
            return null;
        }
        if ('currentcolor' === $value) {
            return $color ?? 'current';
        }
        // The CSS colors of the names that are ANSI ones for text: an image has no terminal theme
        $value = self::CSS_NAMES[$value] ?? $value;
        $rgba = ColorValue::parse($value);
        if (!\is_array($rgba)) {
            return null;
        }
        $rgb = TerminalColor::fromSrgb($rgba[0])->toRgb();

        return [$rgb['r'], $rgb['g'], $rgb['b'], $rgba[1]];
    }

    /**
     * The average color of the stops of a gradient, for a stroke; null for another paint.
     *
     * @param array{'gradient', string, list<array{float, int, int, int, float}>, list<float>}|null $gradient
     *
     * @return array{int, int, int, float}|null
     */
    public static function averageColor(?array $gradient): ?array
    {
        if (null === $gradient) {
            return null;
        }
        $stops = $gradient[2];
        $count = \count($stops);

        return [(int) round(array_sum(array_column($stops, 1)) / $count), (int) round(array_sum(array_column($stops, 2)) / $count), (int) round(array_sum(array_column($stops, 3)) / $count), array_sum(array_column($stops, 4)) / $count];
    }

    /**
     * The color of a gradient at each point of the canvas, its user space mapped like the shapes; it pads past its
     * ends, like spreadMethod="pad".
     *
     * @param array{'gradient', 'linear'|'radial', list<array{float, int, int, int, float}>, list<float>} $gradient
     *
     * @return \Closure(float, float): int
     */
    public static function gradientColors(\GdImage $canvas, array $gradient, float $opacity, float $sx, float $sy, float $tx, float $ty): \Closure
    {
        [, $type, $stops, $geometry] = $gradient;
        $colors = [];
        $color = static function (float $t) use ($canvas, $stops, $opacity, &$colors): int {
            // 64 shades are enough for the cells they become
            $key = (int) round(max(0.0, min(1.0, $t)) * 64);
            if (isset($colors[$key])) {
                return $colors[$key];
            }
            $t = $key / 64;
            $before = $stops[0];
            $after = $stops[\count($stops) - 1];
            foreach ($stops as $stop) {
                if ($stop[0] <= $t) {
                    $before = $stop;
                }
                if ($stop[0] >= $t) {
                    $after = $stop;
                    break;
                }
            }
            $mix = $after[0] > $before[0] ? ($t - $before[0]) / ($after[0] - $before[0]) : 0.0;
            $channel = static fn (int $i): float => $before[$i] + ($after[$i] - $before[$i]) * $mix;
            $alpha = max(0.0, min(1.0, $channel(4) * $opacity));

            return $colors[$key] = (int) imagecolorallocatealpha($canvas, (int) round($channel(1)), (int) round($channel(2)), (int) round($channel(3)), (int) round(127 * (1 - $alpha)));
        };
        if ('linear' === $type) {
            [$x1, $y1, $x2, $y2] = [$geometry[0] * $sx + $tx, $geometry[1] * $sy + $ty, $geometry[2] * $sx + $tx, $geometry[3] * $sy + $ty];
            $dx = $x2 - $x1;
            $dy = $y2 - $y1;
            $length = max(1.0E-9, $dx * $dx + $dy * $dy);

            return static fn (float $x, float $y): int => $color((($x - $x1) * $dx + ($y - $y1) * $dy) / $length);
        }
        [$cx, $cy, $rx, $ry] = [$geometry[0] * $sx + $tx, $geometry[1] * $sy + $ty, max(1.0E-9, $geometry[2] * abs($sx)), max(1.0E-9, $geometry[3] * abs($sy))];

        return static fn (float $x, float $y): int => $color(sqrt((($x - $cx) / $rx) ** 2 + (($y - $cy) / $ry) ** 2));
    }

    /**
     * @param array{int, int, int, float}|'current'|null $paint
     * @param array{int, int, int}                       $currentColor
     */
    public static function allocate(\GdImage $canvas, array|string|null $paint, float $opacity, array $currentColor): ?int
    {
        if (null === $paint) {
            return null;
        }
        [$r, $g, $b, $alpha] = 'current' === $paint ? [...$currentColor, 1.0] : $paint;
        $alpha *= max(0.0, min(1.0, $opacity));
        if ($alpha <= 0.0) {
            return null;
        }
        $color = imagecolorallocatealpha($canvas, $r, $g, $b, (int) round(127 * (1 - $alpha)));

        return false === $color ? null : $color;
    }

    /**
     * The gradient a paint names, like url(#sky): its stops and where it runs, in the user space of the <svg>; null
     * for another paint, or a gradient without stops.
     *
     * @param list<array{points: list<array{float, float}>, closed: bool}> $subpaths The shape, for the units of its bounding box
     * @param array{float, float, float, float, float, float}              $matrix
     * @param array{float, float, float, float}                            $viewBox
     *
     * @return array{'gradient', 'linear'|'radial', list<array{float, int, int, int, float}>, list<float>}|null
     */
    public static function gradient(\Dom\Element $element, ?\Dom\Element $referenced, array $subpaths, array $matrix, array $viewBox, ?\Closure $cascade): ?array
    {
        $type = match (strtolower($element->localName)) {
            'lineargradient' => 'linear',
            'radialgradient' => 'radial',
            default => null,
        };
        if (null === $type) {
            return null;
        }
        // The stops, those of the gradient it refers to when it has none
        $stops = self::stops($element, $cascade);
        if (!$stops && null !== $referenced) {
            $stops = self::stops($referenced, $cascade);
        }
        if (!$stops) {
            return null;
        }
        $user = 'userspaceonuse' === strtolower(trim($element->getAttribute('gradientUnits') ?? ''));
        $points = array_merge(...array_column($subpaths, 'points'));
        [$left, $top] = [min(array_column($points, 0)), min(array_column($points, 1))];
        [$width, $height] = [max(1.0E-9, max(array_column($points, 0)) - $left), max(1.0E-9, max(array_column($points, 1)) - $top)];
        // A coordinate of the gradient, in the user space of the <svg>: of the bounding box of the shape by default
        $at = static function (string $name, string $default, bool $x) use ($element, $user, $left, $top, $width, $height, $viewBox): float {
            $value = $element->getAttribute($name) ?? $default;
            if ($user) {
                return SvgDocument::length($value, $x ? $viewBox[2] : $viewBox[3]);
            }
            // A fraction of the box, or a percentage of it
            $fraction = SvgDocument::length($value, 1.0);

            return $x ? $left + $fraction * $width : $top + $fraction * $height;
        };
        $place = static fn (float $x, float $y): array => $user ? [$matrix[0] * $x + $matrix[2] * $y + $matrix[4], $matrix[1] * $x + $matrix[3] * $y + $matrix[5]] : [$x, $y];
        if ('linear' === $type) {
            $from = $place($at('x1', '0%', true), $at('y1', '0%', false));
            $to = $place($at('x2', '100%', true), $at('y2', '0%', false));

            return ['gradient', 'linear', $stops, [...$from, ...$to]];
        }
        $center = $place($at('cx', '50%', true), $at('cy', '50%', false));
        $radius = $element->getAttribute('r') ?? '50%';
        $scale = $user ? sqrt(abs($matrix[0] * $matrix[3] - $matrix[1] * $matrix[2])) : 1.0;
        $rx = $user ? SvgDocument::length($radius, sqrt(($viewBox[2] ** 2 + $viewBox[3] ** 2) / 2)) * $scale : SvgDocument::length($radius, 1.0) * $width;
        $ry = $user ? $rx : SvgDocument::length($radius, 1.0) * $height;

        return ['gradient', 'radial', $stops, [...$center, max(1.0E-9, $rx), max(1.0E-9, $ry)]];
    }

    /**
     * The stops of a gradient: their offset from 0 to 1, in order, and their color.
     *
     * @return list<array{float, int, int, int, float}>
     */
    private static function stops(\Dom\Element $gradient, ?\Closure $cascade): array
    {
        $stops = [];
        $last = 0.0;
        for ($stop = $gradient->firstElementChild; null !== $stop; $stop = $stop->nextElementSibling) {
            if ('stop' !== strtolower($stop->localName) || \count($stops) >= 32) {
                continue;
            }
            $style = SvgStyle::declared($stop, ['stop-color', 'stop-opacity'], $cascade);
            $color = self::paint($style['stop-color'] ?? 'black', [0, 0, 0, 1.0]);
            $offset = trim($stop->getAttribute('offset') ?? '0');
            // Never before the one before, like SVG
            $last = max($last, min(1.0, max(0.0, str_ends_with($offset, '%') ? (float) $offset / 100 : (float) $offset)));
            [$r, $g, $b, $alpha] = \is_array($color) ? $color : [0, 0, 0, 0.0];
            $stops[] = [$last, $r, $g, $b, $alpha * SvgStyle::fraction($style['stop-opacity'] ?? '1')];
        }

        return $stops;
    }
}
