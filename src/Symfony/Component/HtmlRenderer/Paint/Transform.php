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

use Symfony\Component\HtmlRenderer\Animation\TransformMatrix;
use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Vector\Geometry;

/**
 * @internal
 */
final class Transform
{
    private const IDENTITY = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];

    /**
     * @param \Closure(string, bool): ?float $length
     *
     * @return array{float, float, float, float, float, float}|null
     */
    public static function resolve(array $style, Rect $bounds, \Closure $length): ?array
    {
        $source = trim($style['transform'] ?? 'none');
        $individual = [];
        foreach (['translate', 'rotate', 'scale'] as $property) {
            $value = trim($style[$property] ?? 'none');
            if ('none' !== $value && '' !== $value) {
                $arguments = ValueTokenizer::split($value);
                $name = 3 === \count($arguments) && 'rotate' !== $property ? $property.'3d' : $property;
                // A rotation about an axis: x, y, z or three numbers, before or after the angle, which has a unit
                if ('rotate' === $property && 1 < \count($arguments)) {
                    $angle = !is_numeric($arguments[0]) && null !== self::angle($arguments[0]) ? array_shift($arguments) : array_pop($arguments);
                    $axis = ['x' => ['1', '0', '0'], 'y' => ['0', '1', '0'], 'z' => ['0', '0', '1']][strtolower($arguments[0])] ?? $arguments;
                    [$name, $arguments] = ['rotate3d', [...$axis, $angle]];
                }
                $individual[] = $name.'('.implode(',', $arguments).')';
            }
        }
        if ($individual) {
            $source = implode(' ', $individual).('none' === $source || '' === $source ? '' : ' '.$source);
        }
        if ('none' === $source || '' === $source) {
            return null;
        }
        if (\strlen($source) > 65536) {
            return null;
        }
        // A list with 3D functions multiplies their 4x4 matrices (translate3d() alone is the 2D translation)
        $flat = !preg_match('/(?:^|[\s)])(?:translatez|scalez|scale3d|rotatex|rotatey|rotate3d|perspective|matrix3d)\(/i', $source);
        $matrix = self::IDENTITY;
        $functions = [];
        $position = 0;
        $count = 0;
        while ($position < \strlen($source)) {
            if (++$count > 128 || !preg_match('/\G\s*([a-z][a-z0-9]*)\(/i', $source, $match, 0, $position)) {
                return null;
            }
            $start = $position += \strlen($match[0]);
            $depth = 1;
            while ($position < \strlen($source) && $depth > 0) {
                $character = $source[$position++];
                if ('(' === $character) {
                    ++$depth;
                } elseif (')' === $character) {
                    --$depth;
                }
                if ($depth > 64) {
                    return null;
                }
            }
            if (0 !== $depth) {
                return null;
            }
            $arguments = Selector::splitTopLevel(substr($source, $start, $position - $start - 1));
            if (1 === \count($arguments)) {
                $arguments = ValueTokenizer::split($arguments[0]);
            }
            if (!$flat) {
                if (null === $function = self::function3d(strtolower($match[1]), $arguments, $length)) {
                    return null;
                }
                $functions[] = $function;
            } elseif (null === $step = self::function(strtolower($match[1]), $arguments, $length)) {
                return null;
            } elseif (!array_all($matrix = Geometry::multiply($matrix, $step), static fn (float $value): bool => is_finite($value))) {
                return null;
            }
            while ($position < \strlen($source) && ctype_space($source[$position])) {
                ++$position;
            }
        }
        if (!$flat) {
            // Like the flattened rendering of Chrome, the plane of the box keeps the affine part of the matrix. Chrome draws a
            // perspective as a homography: its projective terms are left out, an approximation
            if (null === $m = TransformMatrix::of($functions)) {
                return null;
            }
            $matrix = [$m[0], $m[1], $m[4], $m[5], $m[12], $m[13]];
        }
        $origin = ValueTokenizer::split($style['transform-origin'] ?? '50% 50%');
        if (1 === \count($origin)) {
            $origin = \in_array($origin[0], ['top', 'bottom'], true) ? ['50%', $origin[0]] : [$origin[0], '50%'];
        }
        if (\in_array($origin[0] ?? '', ['top', 'bottom'], true) || \in_array($origin[1] ?? '', ['left', 'right'], true)) {
            [$origin[0], $origin[1]] = [$origin[1], $origin[0]];
        }
        $x = self::origin($origin[0] ?? '50%', false, $length);
        $y = self::origin($origin[1] ?? '50%', true, $length);
        if (null === $x || null === $y) {
            return null;
        }
        $x += $bounds->x;
        $y += $bounds->y;

        $matrix = Geometry::multiply(Geometry::multiply([1.0, 0.0, 0.0, 1.0, $x, $y], $matrix), [1.0, 0.0, 0.0, 1.0, -$x, -$y]);

        return array_all($matrix, static fn (float $value): bool => is_finite($value)) ? $matrix : null;
    }

    /**
     * @return array{float, float}|null
     */
    public static function inversePoint(array $matrix, float $x, float $y): ?array
    {
        $determinant = $matrix[0] * $matrix[3] - $matrix[1] * $matrix[2];
        if (0.0 === $determinant || !is_finite($determinant)) {
            return null;
        }
        $x -= $matrix[4];
        $y -= $matrix[5];
        $point = [($matrix[3] * $x - $matrix[2] * $y) / $determinant, ($matrix[0] * $y - $matrix[1] * $x) / $determinant];

        return array_all($point, static fn (float $value): bool => is_finite($value)) ? $point : null;
    }

    public static function moved(array $matrix, float $x, float $y): array
    {
        $matrix[4] += $x - $matrix[0] * $x - $matrix[2] * $y;
        $matrix[5] += $y - $matrix[1] * $x - $matrix[3] * $y;

        return $matrix;
    }

    private static function function(string $name, array $arguments, \Closure $length): ?array
    {
        $count = \count($arguments);
        if (\in_array($name, ['translate', 'translatex', 'translatey', 'translate3d'], true)) {
            if ('translate3d' === $name ? 3 !== $count : ($count < 1 || $count > ('translate' === $name ? 2 : 1))) {
                return null;
            }
            if ('translate3d' === $name && null === $length($arguments[2], false)) {
                return null;
            }
            $x = 'translatey' === $name ? 0.0 : $length($arguments[0], false);
            $y = 'translatey' === $name ? $length($arguments[0], true) : (isset($arguments[1]) ? $length($arguments[1], true) : 0.0);

            return null === $x || null === $y ? null : Geometry::transform(\sprintf('translate(%.17h,%.17h)', $x, $y));
        }
        if (\in_array($name, ['scale', 'scalex', 'scaley'], true)) {
            if ($count < 1 || $count > ('scale' === $name ? 2 : 1)) {
                return null;
            }
            $x = 'scaley' === $name ? 1.0 : self::number($arguments[0]);
            $y = 'scaley' === $name ? self::number($arguments[0]) : (isset($arguments[1]) ? self::number($arguments[1]) : ('scalex' === $name ? 1.0 : $x));

            return null === $x || null === $y ? null : Geometry::transform(\sprintf('scale(%.17h,%.17h)', $x, $y));
        }
        if (\in_array($name, ['rotate', 'rotatez', 'skewx', 'skewy'], true) && 1 === $count) {
            $angle = self::angle($arguments[0]);

            return null === $angle ? null : Geometry::transform(\sprintf('%s(%.17h)', 'rotatez' === $name ? 'rotate' : $name, $angle));
        }
        if ('skew' === $name && $count >= 1 && $count <= 2) {
            $x = self::angle($arguments[0]);
            $y = isset($arguments[1]) ? self::angle($arguments[1]) : 0.0;

            return null === $x || null === $y ? null : [1.0, tan(deg2rad($y)), tan(deg2rad($x)), 1.0, 0.0, 0.0];
        }
        if ('matrix' === $name && 6 === $count) {
            $numbers = \array_map(self::number(...), $arguments);
            if (!\in_array(null, $numbers, true)) {
                $numbers[4] = $length(\sprintf('%.17hpx', $numbers[4]), false);
                $numbers[5] = $length(\sprintf('%.17hpx', $numbers[5]), true);
            }

            return \in_array(null, $numbers, true) ? null : Geometry::transform('matrix('.implode(',', $numbers).')');
        }

        return null;
    }

    /**
     * A transform function as a primitive of TransformMatrix, its lengths in pixels and its angles in degrees.
     *
     * @return array{string, list<float>}|null
     */
    private static function function3d(string $name, array $arguments, \Closure $length): ?array
    {
        $count = \count($arguments);
        $numbers = static fn (\Closure ...$types): ?array => \count($types) === $count && !\in_array(null, $values = \array_map(static fn (\Closure $type, string $argument): ?float => $type($argument), $types, $arguments), true) ? $values : null;
        $x = static fn (string $value): ?float => $length($value, false);
        $y = static fn (string $value): ?float => $length($value, true);
        // A depth is not a percentage
        $z = static fn (string $value): ?float => str_contains($value, '%') ? null : $length($value, false);
        $number = self::number(...);
        $angle = self::angle(...);
        // The translation of a matrix is in pixels, which the length resolves like the 2D path
        $pixels = static fn (bool $vertical): \Closure => static fn (string $value): ?float => null === ($n = self::number($value)) ? null : $length(\sprintf('%.17hpx', $n), $vertical);
        [$primitive, $values] = match ($name) {
            'translate' => ['translate', 1 === $count ? $numbers($x) : $numbers($x, $y)],
            'translatex' => ['translate', $numbers($x)],
            'translatey' => ['translate', null === ($v = $numbers($y)) ? null : [0.0, ...$v]],
            'translatez' => ['translate', null === ($v = $numbers($z)) ? null : [0.0, 0.0, ...$v]],
            'translate3d' => ['translate', $numbers($x, $y, $z)],
            'scale' => ['scale', 1 === $count ? $numbers($number) : $numbers($number, $number)],
            'scalex' => ['scale', null === ($v = $numbers($number)) ? null : [$v[0], 1.0]],
            'scaley' => ['scale', null === ($v = $numbers($number)) ? null : [1.0, $v[0]]],
            'scalez' => ['scale', null === ($v = $numbers($number)) ? null : [1.0, 1.0, $v[0]]],
            'scale3d' => ['scale', $numbers($number, $number, $number)],
            'rotate', 'rotatez' => ['rotate', $numbers($angle)],
            'rotatex' => ['rotate3d', null === ($v = $numbers($angle)) ? null : [1.0, 0.0, 0.0, $v[0]]],
            'rotatey' => ['rotate3d', null === ($v = $numbers($angle)) ? null : [0.0, 1.0, 0.0, $v[0]]],
            'rotate3d' => ['rotate3d', $numbers($number, $number, $number, $angle)],
            'skew' => ['skew', 1 === $count ? (null === ($v = $numbers($angle)) ? null : [$v[0], 0.0]) : $numbers($angle, $angle)],
            'skewx' => ['skew', null === ($v = $numbers($angle)) ? null : [$v[0], 0.0]],
            'skewy' => ['skew', null === ($v = $numbers($angle)) ? null : [0.0, $v[0]]],
            'perspective' => ['perspective', 1 !== $count || str_starts_with(ltrim($arguments[0]), '-') ? null : ('none' === strtolower(trim($arguments[0])) ? [\INF] : $numbers($z))],
            'matrix' => ['matrix', $numbers(...array_fill(0, 4, $number), ...[$pixels(false), $pixels(true)])],
            'matrix3d' => ['matrix3d', $numbers(...array_fill(0, 12, $number), ...[$pixels(false), $pixels(true), $pixels(false), $number])],
            default => [null, null],
        };
        if (null === $values) {
            return null;
        }
        if ('translate' === $primitive || 'scale' === $primitive) {
            $values = 1 === \count($values) ? ('scale' === $primitive ? [$values[0], $values[0]] : [$values[0], 0.0]) : $values;
        }

        return [$primitive, $values];
    }

    private static function number(string $value): ?float
    {
        $number = Length::evaluate($value, static fn (string $token): ?float => is_numeric($token) ? (float) $token : (preg_match('/^([+-]?(?:\d*\.)?\d+)%$/', $token, $match) ? (float) $match[1] / 100 : null));

        return null !== $number && is_finite($number) ? $number : null;
    }

    private static function angle(string $value): ?float
    {
        return Length::evaluate($value, static fn (string $token): ?float => is_numeric($token) && 0.0 === (float) $token ? 0.0 : null, 'deg');
    }

    private static function origin(string $value, bool $vertical, \Closure $length): ?float
    {
        $value = match ($value) {
            'left', 'top' => '0%',
            'center' => '50%',
            'right', 'bottom' => '100%',
            default => $value,
        };

        return $length($value, $vertical);
    }
}
