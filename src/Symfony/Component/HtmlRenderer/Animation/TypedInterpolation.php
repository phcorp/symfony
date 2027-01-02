<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Animation;

use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Paint\Transform;
use Symfony\Component\HtmlRenderer\Vector\Geometry;

/**
 * Interpolates the values whose type is a list of functions: transform lists and the individual transform properties.
 *
 * @internal
 */
final class TypedInterpolation
{
    private const FILTER_IDENTITY = ['blur' => '0px', 'brightness' => '1', 'contrast' => '1', 'grayscale' => '0', 'hue-rotate' => '0deg', 'invert' => '0', 'opacity' => '1', 'saturate' => '1', 'sepia' => '0', 'drop-shadow' => '0px 0px 0px transparent'];
    private const IDENTITY = ['translate' => ['0px', '0px'], 'scale' => ['1', '1'], 'rotate' => ['0deg'], 'skew' => ['0deg', '0deg'], 'matrix' => ['1', '0', '0', '1', '0', '0'], 'perspective' => ['none'], 'matrix3d' => ['1', '0', '0', '0', '0', '1', '0', '0', '0', '0', '1', '0', '0', '0', '0', '1']];
    /** The third argument of the 3D form of a function */
    private const DEPTH = ['translate' => '0px', 'scale' => '1'];

    /**
     * The value between two transform lists, null when they do not interpolate (a discrete change).
     */
    public static function transform(string $from, string $to, float $t): ?string
    {
        if (null === ($a = self::functions($from)) || null === ($b = self::functions($to))) {
            return null;
        }
        // none is the identity functions of the other list, and a shorter list is padded with them
        for ($i = \count($a), $n = \count($b); $i < $n; ++$i) {
            $a[] = self::identity($b[$i]);
        }
        for ($i = \count($b), $n = \count($a); $i < $n; ++$i) {
            $b[] = self::identity($a[$i]);
        }
        $result = [];
        foreach ($a as $i => $function) {
            [$name, $arguments] = $function = self::primitive($function, $b[$i]);
            $other = self::primitive($b[$i], $function);
            if ($name !== $other[0] || str_starts_with($name, 'matrix')) {
                // The rest interpolates as decomposed matrices, in 3D when one of them is
                [$a, $b] = [\array_slice($a, $i), \array_slice($b, $i)];
                if (self::isFlat($a) && self::isFlat($b)) {
                    if (null === ($start = self::matrix($a)) || null === ($end = self::matrix($b)) || null === $matrix = self::interpolateMatrices($start, $end, $t)) {
                        return null;
                    }
                    $result[] = 'matrix('.implode(', ', \array_map(Interpolation::format(...), $matrix)).')';
                } elseif (null !== ($start = self::matrix3d($a)) && null !== ($end = self::matrix3d($b)) && null !== $matrix = TransformMatrix::interpolate($start, $end, $t)) {
                    $result[] = 'matrix3d('.implode(', ', \array_map(Interpolation::format(...), $matrix)).')';
                } else {
                    return null;
                }
                break;
            }
            if ('rotate3d' === $name || 'perspective' === $name) {
                if (null === $value = 'rotate3d' === $name ? self::rotation($arguments, $other[1], $t) : self::perspective($arguments[0], $other[1][0], $t)) {
                    return null;
                }
                $result[] = 'perspective' === $name ? $value : $name.'('.$value.')';
                continue;
            }
            $values = [];
            foreach ($arguments as $j => $argument) {
                if (null === $value = self::argument($argument, $other[1][$j], $t)) {
                    return null;
                }
                $values[] = $value;
            }
            $result[] = $name.(3 === \count($values) ? '3d(' : '(').implode(', ', $values).')';
        }

        return $result ? implode(' ', $result) : 'none';
    }

    /**
     * The 4x4 matrix of a transform list whose lengths are pixels, in the order of matrix3d(), null when it has none.
     *
     * @return list<float>|null
     */
    public static function matrixOf(string $value): ?array
    {
        return null === ($functions = self::functions($value)) ? null : self::matrix3d($functions);
    }

    /**
     * The value between two values of the translate, rotate or scale property, null when they do not interpolate.
     */
    public static function individual(string $property, string $from, string $to, float $t): ?string
    {
        if (false === ($a = self::components($property, $from)) || false === ($b = self::components($property, $to))) {
            return null;
        }
        $a ??= self::IDENTITY[$property];
        $b ??= self::IDENTITY[$property];
        if ('rotate' === $property && (4 === \count($a) || 4 === \count($b))) {
            return self::rotation(self::axisAngle($a), self::axisAngle($b), $t, true);
        }
        // A 2D value is the 3D one of no depth
        if (3 === max(\count($a), \count($b))) {
            $a = array_pad($a, 3, self::DEPTH[$property]);
            $b = array_pad($b, 3, self::DEPTH[$property]);
        }
        $values = [];
        foreach ($b as $i => $argument) {
            if (null === $value = self::argument($a[$i] ?? self::IDENTITY[$property][$i] ?? '0px', $argument, $t)) {
                return null;
            }
            $values[] = $value;
        }

        return implode(' ', $values);
    }

    /**
     * The value between two filter lists, null when they do not interpolate: none is the identity functions of the
     * other list, and a shorter list whose functions match the start of the other is padded with them.
     */
    public static function filter(string $from, string $to, float $t): ?string
    {
        if (null === ($a = self::filterFunctions($from)) || null === ($b = self::filterFunctions($to))) {
            return null;
        }
        for ($i = \count($a), $n = \count($b); $i < $n; ++$i) {
            $a[] = [$b[$i][0], self::FILTER_IDENTITY[$b[$i][0]]];
        }
        for ($i = \count($b), $n = \count($a); $i < $n; ++$i) {
            $b[] = [$a[$i][0], self::FILTER_IDENTITY[$a[$i][0]]];
        }
        $result = [];
        foreach ($a as $i => [$name, $argument]) {
            if ($name !== $b[$i][0]) {
                return null;
            }
            $value = 'drop-shadow' === $name ? Interpolation::numeric($argument, $b[$i][1], $t) : self::argument($argument, $b[$i][1], $t);
            if (null === $value) {
                return null;
            }
            $result[] = $name.'('.$value.')';
        }

        return $result ? implode(' ', $result) : 'none';
    }

    /**
     * The value between two shadow lists, null when they do not interpolate: a shorter list is padded with transparent
     * shadows of no offset.
     */
    public static function shadow(string $from, string $to, float $t, bool $text = false): ?string
    {
        if (null === ($a = self::shadows($from, $text)) || null === ($b = self::shadows($to, $text))) {
            return null;
        }
        $result = [];
        for ($i = 0, $n = max(\count($a), \count($b)); $i < $n; ++$i) {
            $none = ($text ? '0px 0px 0px' : '0px 0px 0px 0px').' transparent';
            $x = $a[$i] ?? [$b[$i][0], $none];
            $y = $b[$i] ?? [$x[0], $none];
            if ($x[0] !== $y[0] || null === $value = Interpolation::numeric($x[1], $y[1], $t)) {
                return null;
            }
            $result[] = ($x[0] ? 'inset ' : '').$value;
        }

        return $result ? implode(', ', $result) : 'none';
    }

    /**
     * A basic shape with its omitted parts written out, so that two shapes of a kind interpolate part by part.
     */
    public static function basicShape(string $value): string
    {
        if (!preg_match('/^\s*(inset|circle|ellipse)\((.*)\)\s*$/is', $value, $m)) {
            return $value;
        }
        $name = strtolower($m[1]);
        $parts = ValueTokenizer::split($m[2]);
        if ('inset' === $name) {
            $round = array_search('round', \array_map(strtolower(...), $parts), true);
            $sides = false === $round ? $parts : \array_slice($parts, 0, $round);
            $radii = false === $round ? ['0px'] : \array_slice($parts, $round + 1);
            if (!$sides || \count($sides) > 4 || \in_array('/', $radii, true) || !$radii || \count($radii) > 4) {
                return $value;
            }
            $four = static fn (array $values): array => [$values[0], $values[1] ?? $values[0], $values[2] ?? $values[0], $values[3] ?? $values[1] ?? $values[0]];

            return 'inset('.implode(' ', $four($sides)).' round '.implode(' ', $four($radii)).')';
        }
        $at = array_search('at', \array_map(strtolower(...), $parts), true);
        $radii = false === $at ? $parts : \array_slice($parts, 0, $at);
        $position = false === $at ? ['center'] : \array_slice($parts, $at + 1);
        if (\count($radii) > ('circle' === $name ? 1 : 2) || !$position || \count($position) > 2) {
            return $value;
        }
        if ([] === $radii) {
            $radii = 'circle' === $name ? ['closest-side'] : ['closest-side', 'closest-side'];
        }
        $position = \array_map(strtolower(...), $position);
        if (1 === \count($position)) {
            $position = \in_array($position[0], ['top', 'bottom'], true) ? ['center', $position[0]] : [$position[0], 'center'];
        }
        if (\in_array($position[0], ['top', 'bottom'], true) || \in_array($position[1], ['left', 'right'], true)) {
            $position = [$position[1], $position[0]];
        }
        $position = \array_map(static fn (string $edge): string => match ($edge) {
            'left', 'top' => '0%',
            'center' => '50%',
            'right', 'bottom' => '100%',
            default => $edge,
        }, $position);

        return $name.'('.implode(' ', $radii).' at '.implode(' ', $position).')';
    }

    /**
     * @return list<array{string, string}>|null
     */
    private static function filterFunctions(string $value): ?array
    {
        $value = trim($value);
        if ('none' === strtolower($value) || '' === $value) {
            return [];
        }
        if (\strlen($value) > 4096 || !preg_match_all('/\G\s*([a-z-]+)\(([^()]*(?:\([^()]*\)[^()]*)*)\)\s*/i', $value, $matches, \PREG_SET_ORDER) || implode('', array_column($matches, 0)) !== $value) {
            return null;
        }
        $functions = [];
        foreach ($matches as [, $name, $argument]) {
            $name = strtolower($name);
            $argument = trim($argument);
            if (!isset(self::FILTER_IDENTITY[$name])) {
                return null;
            }
            if ('drop-shadow' === $name) {
                // The lengths, then the color
                $lengths = [];
                $color = 'currentcolor';
                foreach (ValueTokenizer::split($argument) as $part) {
                    if (preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?[a-z]*$/i', $part)) {
                        $lengths[] = $part;
                    } else {
                        $color = $part;
                    }
                }
                if (\count($lengths) < 2 || \count($lengths) > 3) {
                    return null;
                }
                $argument = implode(' ', array_pad($lengths, 3, '0px')).' '.$color;
            } elseif ('' === $argument) {
                $argument = 'blur' === $name ? '0px' : ('hue-rotate' === $name ? '0deg' : '1');
            } elseif (preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+))%$/', $argument, $m)) {
                $argument = Interpolation::format((float) $m[1] / 100);
            }
            $functions[] = [$name, $argument];
        }

        return $functions;
    }

    /**
     * @return list<array{bool, string}>|null Whether each shadow is inset, and its lengths then its color
     */
    private static function shadows(string $value, bool $text): ?array
    {
        $value = trim($value);
        if ('none' === strtolower($value) || '' === $value) {
            return [];
        }
        $shadows = [];
        foreach (Selector::splitTopLevel($value) as $layer) {
            $lengths = [];
            $color = 'currentcolor';
            $inset = false;
            foreach (ValueTokenizer::split($layer) as $part) {
                if ('inset' === strtolower($part)) {
                    $inset = true;
                } elseif (preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?[a-z]*$/i', $part)) {
                    $lengths[] = $part;
                } else {
                    $color = $part;
                }
            }
            if (\count($lengths) < 2 || \count($lengths) > ($text ? 3 : 4) || \count($shadows) >= 128) {
                return null;
            }
            $shadows[] = [$inset, implode(' ', array_pad($lengths, $text ? 3 : 4, '0px')).' '.$color];
        }

        return $shadows;
    }

    /**
     * @return list<array{string, list<string>}>|null The functions as their primitives, null when one is not known
     */
    private static function functions(string $value): ?array
    {
        $value = trim($value);
        if ('none' === strtolower($value) || '' === $value) {
            return [];
        }
        if (\strlen($value) > 4096 || !preg_match_all('/\G\s*([a-z][a-z0-9]*)\(([^()]*(?:\([^()]*\)[^()]*)*)\)\s*/i', $value, $matches, \PREG_SET_ORDER) || implode('', array_column($matches, 0)) !== $value) {
            return null;
        }
        $functions = [];
        foreach ($matches as [, $name, $arguments]) {
            $arguments = Selector::splitTopLevel($arguments);
            if (1 === \count($arguments)) {
                $arguments = ValueTokenizer::split($arguments[0]);
            }
            /** @var list<string> $arguments */
            $arguments = array_values(\array_map(\strval(...), $arguments));
            if (!$arguments || \count($functions) >= 64) {
                return null;
            }
            [$first, $second] = [$arguments[0], $arguments[1] ?? null];
            $single = 1 === \count($arguments);
            $pair = 2 >= \count($arguments);
            $triple = 3 === \count($arguments);
            $function = match (strtolower($name)) {
                'translate' => $pair ? ['translate', [$first, $second ?? '0px']] : null,
                'translatex' => $single ? ['translate', [$first, '0px']] : null,
                'translatey' => $single ? ['translate', ['0px', $first]] : null,
                'translatez' => $single ? ['translate', ['0px', '0px', $first]] : null,
                'translate3d' => $triple ? ['translate', $arguments] : null,
                'scale' => $pair ? ['scale', [$first, $second ?? $first]] : null,
                'scalex' => $single ? ['scale', [$first, '1']] : null,
                'scaley' => $single ? ['scale', ['1', $first]] : null,
                'scalez' => $single ? ['scale', ['1', '1', $first]] : null,
                'scale3d' => $triple ? ['scale', $arguments] : null,
                'rotate', 'rotatez' => $single ? ['rotate', [$first]] : null,
                'rotatex' => $single ? ['rotate3d', ['1', '0', '0', $first]] : null,
                'rotatey' => $single ? ['rotate3d', ['0', '1', '0', $first]] : null,
                'rotate3d' => 4 === \count($arguments) ? ['rotate3d', $arguments] : null,
                'perspective' => $single ? ['perspective', [$first]] : null,
                'skew' => $pair ? ['skew', [$first, $second ?? '0deg']] : null,
                'skewx' => $single ? ['skew', [$first, '0deg']] : null,
                'skewy' => $single ? ['skew', ['0deg', $first]] : null,
                'matrix' => 6 === \count($arguments) ? ['matrix', $arguments] : null,
                'matrix3d' => 16 === \count($arguments) ? ['matrix3d', $arguments] : null,
                default => null,
            };
            if (null === $function) {
                return null;
            }
            $functions[] = $function;
        }

        return $functions;
    }

    /**
     * @return list<string>|false|null The arguments of an individual transform property, null for none, false when unknown
     */
    private static function components(string $property, string $value): array|false|null
    {
        $parts = ValueTokenizer::split(trim($value));
        if (['none'] === \array_map(strtolower(...), $parts)) {
            return null;
        }

        return match ($property) {
            'translate' => 1 <= \count($parts) && \count($parts) <= 3 ? [$parts[0], $parts[1] ?? '0px', ...\array_slice($parts, 2)] : false,
            'scale' => 1 <= \count($parts) && \count($parts) <= 3 ? [$parts[0], $parts[1] ?? $parts[0], ...\array_slice($parts, 2)] : false,
            'rotate' => self::rotateComponents($parts),
            default => false,
        };
    }

    /**
     * The angle of a value of the rotate property, after its axis when it has one: x, y, z or three numbers.
     *
     * @param list<string> $parts
     *
     * @return list<string>|false
     */
    private static function rotateComponents(array $parts): array|false
    {
        $parts = \array_map(strtolower(...), $parts);
        if (!$parts) {
            return false;
        }
        if (1 === \count($parts)) {
            return $parts;
        }
        // The angle may come first
        $angle = null !== ($first = self::dimension($parts[0])) && 'deg' === $first[1] ? array_shift($parts) : array_pop($parts);
        $axis = match (true) {
            ['x'] === $parts => ['1', '0', '0'],
            ['y'] === $parts => ['0', '1', '0'],
            ['z'] === $parts => ['0', '0', '1'],
            3 === \count($parts) && array_all($parts, static fn (string $value): bool => is_numeric($value)) => $parts,
            default => null,
        };

        return null !== $axis && null !== self::dimension($angle) ? [...$axis, $angle] : false;
    }

    /**
     * @param list<string> $components A rotation of the rotate property
     *
     * @return list<string> Its axis, then its angle
     */
    private static function axisAngle(array $components): array
    {
        return 1 === \count($components) ? ['0', '0', '1', $components[0]] : $components;
    }

    /**
     * The rotation between two others given by an axis and an angle, as rotate3d() arguments or, for the rotate property,
     * like Chrome serializes it: its axis as x, y or a unit vector, then its angle, z being implied.
     *
     * @param list<string> $from
     * @param list<string> $to
     */
    private static function rotation(array $from, array $to, float $t, bool $property = false): ?string
    {
        $numbers = static function (array $rotation): ?array {
            $angle = self::dimension($rotation[3]);

            return null !== $angle && ('deg' === $angle[1] || 0.0 === $angle[0] && '' === $angle[1]) && array_all(\array_slice($rotation, 0, 3), static fn (string $value): bool => is_numeric($value)) ? [(float) $rotation[0], (float) $rotation[1], (float) $rotation[2], $angle[0]] : null;
        };
        if (null === ($a = $numbers($from)) || null === ($b = $numbers($to))) {
            return null;
        }
        [$x, $y, $z, $angle] = TransformMatrix::slerp($a, $b, $t);
        $angle = Interpolation::format($angle).'deg';
        if (!$property) {
            return implode(', ', \array_map(Interpolation::format(...), [$x, $y, $z])).', '.$angle;
        }

        return match ([$x, $y, $z]) {
            [0.0, 0.0, 1.0] => $angle,
            [1.0, 0.0, 0.0] => 'x '.$angle,
            [0.0, 1.0, 0.0] => 'y '.$angle,
            default => implode(' ', \array_map(Interpolation::format(...), [$x, $y, $z])).' '.$angle,
        };
    }

    /**
     * The perspective functions between two perspectives, which interpolate as their inverses like Chrome, none being an
     * infinite one.
     */
    private static function perspective(string $from, string $to, float $t): ?string
    {
        // The inverse of a depth and its unit: none is an infinite depth, a depth of 0 in any unit is 1px, a pixel depth is at
        // least 1px
        $inverse = static function (string $value): ?array {
            if ('none' === strtolower(trim($value))) {
                return [0.0, 'px'];
            }
            if (null === ($d = self::dimension($value)) || $d[0] < 0.0 || '' === $d[1] && 0.0 !== $d[0] || 'deg' === $d[1] || '%' === $d[1]) {
                return null;
            }

            return '' === $d[1] || 'px' === $d[1] || 0.0 === $d[0] ? [1 / max(1.0, $d[0]), 'px'] : [1 / $d[0], $d[1]];
        };
        if (null === ($a = $inverse($from)) || null === ($b = $inverse($to))) {
            return null;
        }
        // The inverses of perspectives add up, so depths in two units are two perspectives, exact without the pixels of the other
        $inverses = [$a[1] => (1 - $t) * $a[0]];
        $inverses[$b[1]] = ($inverses[$b[1]] ?? 0.0) + $t * $b[0];
        // Past an end of the interval, whether their sum is a perspective or none depends on the pixels of the other unit,
        // which Chrome knows: rather than keep one of the two, the change is discrete
        if (1 < \count($inverses) && min($inverses) < 0.0) {
            return null;
        }
        $functions = [];
        foreach ($inverses as $unit => $value) {
            if ($value > 0.0) {
                $functions[] = 'perspective('.Interpolation::format(1 / $value).$unit.')';
            }
        }

        return $functions ? implode(' ', $functions) : 'perspective(none)';
    }

    /**
     * The identity function of a function, which a shorter list is padded with: a rotation is about the other's axis.
     *
     * @param array{string, list<string>} $function
     *
     * @return array{string, list<string>}
     */
    private static function identity(array $function): array
    {
        return match ($function[0]) {
            'rotate3d' => ['rotate3d', [...\array_slice($function[1], 0, 3), '0deg']],
            'translate', 'scale' => [$function[0], \array_slice(['translate' => ['0px', '0px', '0px'], 'scale' => ['1', '1', '1']][$function[0]], 0, \count($function[1]))],
            default => [$function[0], self::IDENTITY[$function[0]]],
        };
    }

    /**
     * A function as the primitive it shares with another one: their 3D form when one of them is 3D.
     *
     * @param array{string, list<string>} $function
     * @param array{string, list<string>} $other
     *
     * @return array{string, list<string>}
     */
    private static function primitive(array $function, array $other): array
    {
        if ('rotate' === $function[0] && 'rotate3d' === $other[0]) {
            return ['rotate3d', ['0', '0', '1', $function[1][0]]];
        }
        if (isset(self::DEPTH[$function[0]]) && $function[0] === $other[0] && 2 === \count($function[1]) && 3 === \count($other[1])) {
            return [$function[0], [...$function[1], self::DEPTH[$function[0]]]];
        }

        return $function;
    }

    /**
     * @param list<array{string, list<string>}> $functions
     */
    private static function isFlat(array $functions): bool
    {
        return array_all($functions, static fn (array $function): bool => !\in_array($function[0], ['rotate3d', 'perspective', 'matrix3d'], true) && 3 !== \count($function[1]));
    }

    /**
     * One numeric argument between two others: lengths, angles, numbers or percentages.
     */
    private static function argument(string $from, string $to, float $t): ?string
    {
        if (null === ($a = self::dimension($from)) || null === ($b = self::dimension($to))) {
            return null;
        }
        [$x, $unitX] = $a;
        [$y, $unitY] = $b;
        // A 0 without a unit takes the other's unit
        if ('' === $unitX && 0.0 === $x) {
            $unitX = $unitY;
        } elseif ('' === $unitY && 0.0 === $y) {
            $unitY = $unitX;
        }
        if ($unitX === $unitY) {
            return Interpolation::format($x + ($y - $x) * $t).$unitX;
        }
        if ('' === $unitX || '' === $unitY || 'deg' === $unitX || 'deg' === $unitY) {
            return null;
        }

        return Interpolation::between($x.$unitX, $y.$unitY, $t);
    }

    /**
     * @return array{float, string}|null A number and its unit, angles in degrees
     */
    private static function dimension(string $value): ?array
    {
        if (!preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)([a-z%]*)$/i', trim($value), $m)) {
            return null;
        }
        $number = (float) $m[1];

        return match ($unit = strtolower($m[2])) {
            'deg' => [$number, 'deg'],
            'rad' => [rad2deg($number), 'deg'],
            'grad' => [$number * 0.9, 'deg'],
            'turn' => [$number * 360.0, 'deg'],
            default => [$number, $unit],
        };
    }

    /**
     * @param list<array{string, list<string>}> $functions
     *
     * @return array{float, float, float, float, float, float}|null The matrix of functions whose lengths are pixels
     */
    private static function matrix(array $functions): ?array
    {
        $source = implode(' ', \array_map(static fn (array $function): string => $function[0].'('.implode(',', $function[1]).')', $functions));
        $pixels = static fn (string $value): ?float => preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)(px)?$/i', trim($value), $m) && ('' !== ($m[2] ?? '') || 0.0 === (float) $m[1]) ? (float) $m[1] : null;

        return Transform::resolve(['transform' => $source, 'transform-origin' => '0px 0px'], new Rect(0.0, 0.0, 0.0, 0.0), $pixels);
    }

    /**
     * @param list<array{string, list<string>}> $functions
     *
     * @return list<float>|null The 4x4 matrix of functions whose lengths are pixels
     */
    private static function matrix3d(array $functions): ?array
    {
        foreach ($functions as $i => [$name, $arguments]) {
            foreach ($arguments as $j => $argument) {
                $number = 'none' === strtolower($argument) ? \INF : self::dimension($argument);
                if (null === $number || \is_array($number) && !\in_array($number[1], ['', 'px', 'deg'], true)) {
                    return null;
                }
                $functions[$i][1][$j] = \is_array($number) ? $number[0] : $number;
            }
        }

        return TransformMatrix::of($functions);
    }

    /**
     * Interpolates two 2D matrices decomposed into translation, scale, rotation and skew, like CSS.
     *
     * @return list<float>|null
     */
    private static function interpolateMatrices(array $start, array $end, float $t): ?array
    {
        if (null === ($a = self::decompose($start)) || null === ($b = self::decompose($end))) {
            return null;
        }
        // Flipped on both axes, the scale is a rotation of 180 degrees
        if (($a['scale'][0] < 0 && $b['scale'][1] < 0) || ($a['scale'][1] < 0 && $b['scale'][0] < 0)) {
            $a['scale'] = [-$a['scale'][0], -$a['scale'][1]];
            $a['angle'] += $a['angle'] < 0 ? 180.0 : -180.0;
        }
        // Rotate the short way around
        if (0.0 === $a['angle']) {
            $a['angle'] = 360.0;
        }
        if (0.0 === $b['angle']) {
            $b['angle'] = 360.0;
        }
        if (abs($a['angle'] - $b['angle']) > 180.0) {
            if ($a['angle'] > $b['angle']) {
                $a['angle'] -= 360.0;
            } else {
                $b['angle'] -= 360.0;
            }
        }
        $mix = static fn (float $x, float $y): float => $x + ($y - $x) * $t;
        $angle = deg2rad($mix($a['angle'], $b['angle']));
        $skew = [$mix($a['m'][0], $b['m'][0]), $mix($a['m'][1], $b['m'][1]), $mix($a['m'][2], $b['m'][2]), $mix($a['m'][3], $b['m'][3]), 0.0, 0.0];
        $matrix = Geometry::multiply([1.0, 0.0, 0.0, 1.0, $mix($a['translate'][0], $b['translate'][0]), $mix($a['translate'][1], $b['translate'][1])], [cos($angle), sin($angle), -sin($angle), cos($angle), 0.0, 0.0]);
        $matrix = Geometry::multiply(Geometry::multiply($matrix, $skew), [$mix($a['scale'][0], $b['scale'][0]), 0.0, 0.0, $mix($a['scale'][1], $b['scale'][1]), 0.0, 0.0]);

        return \array_map(static fn (float $value): float => abs($value) < 1e-12 ? 0.0 : $value, $matrix);
    }

    /**
     * @return array{translate: array{float, float}, scale: array{float, float}, angle: float, m: array{float, float, float, float}}|null
     */
    private static function decompose(array $matrix): ?array
    {
        [$r0x, $r0y, $r1x, $r1y, $tx, $ty] = $matrix;
        $scaleX = sqrt($r0x * $r0x + $r0y * $r0y);
        $scaleY = sqrt($r1x * $r1x + $r1y * $r1y);
        $determinant = $r0x * $r1y - $r0y * $r1x;
        if ($determinant < 0) {
            if ($r0x < $r1y) {
                $scaleX = -$scaleX;
            } else {
                $scaleY = -$scaleY;
            }
        }
        if (0.0 === $scaleX || 0.0 === $scaleY) {
            return null;
        }
        $r0x /= $scaleX;
        $r0y /= $scaleX;
        $r1x /= $scaleY;
        $r1y /= $scaleY;
        $angle = atan2($r0y, $r0x);
        if (0.0 !== $angle) {
            $sn = -$r0y;
            $cs = $r0x;
            [$m11, $m12, $m21, $m22] = [$r0x, $r0y, $r1x, $r1y];
            $r0x = $cs * $m11 + $sn * $m21;
            $r0y = $cs * $m12 + $sn * $m22;
            $r1x = -$sn * $m11 + $cs * $m21;
            $r1y = -$sn * $m12 + $cs * $m22;
        }

        return ['translate' => [$tx, $ty], 'scale' => [$scaleX, $scaleY], 'angle' => rad2deg($angle), 'm' => [$r0x, $r0y, $r1x, $r1y]];
    }
}
