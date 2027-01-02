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

use Symfony\Component\HtmlRenderer\Css\ColorSpace;
use Symfony\Component\HtmlRenderer\Css\ColorValue;

/**
 * Interpolates numeric component values and delegates color interpretation when supplied.
 *
 * @internal
 */
final class Interpolation
{
    private const LENGTH_UNITS = ['%', 'px', 'ch', 'lh', 'rlh', 'em', 'rem', 'ex', 'ic', 'cap', 'in', 'cm', 'mm', 'q', 'pt', 'pc', 'vw', 'vh', 'vi', 'vb', 'vmin', 'vmax', 'svw', 'svh', 'lvw', 'lvh', 'dvw', 'dvh', 'cqw', 'cqh', 'cqi', 'cqb', 'cqmin', 'cqmax'];
    /** The properties whose values are not interpolated component by component */
    private const TYPED = ['transform' => true, 'filter' => true, 'backdrop-filter' => true, 'box-shadow' => true, 'text-shadow' => true, 'clip-path' => true, 'shape-outside' => true, 'translate' => true, 'rotate' => true, 'scale' => true, 'z-index' => true, 'order' => true, 'column-count' => true, 'orphans' => true, 'widows' => true];
    /** The scheme that both parsing and the legacy check pick light-dark() branches by: the light one, like ColorValue::parse() */
    private const SCHEME = 'light';
    private const COLOR_FUNCTIONS = ['rgb', 'rgba', 'hsl', 'hsla', 'hwb', 'lab', 'lch', 'oklab', 'oklch', 'color', 'color-mix', 'light-dark'];

    public static function between(string $from, string $to, float $t, ?string $property = null): string
    {
        if ('background-image' === $property) {
            return $t < 0.5 ? $from : $to;
        }
        // A color that interpolates in OKLab is an interpolated color at either end too, like Chrome's
        if ((0.0 === $t || 1.0 === $t || $from === $to) && !self::isModernColor($from) && !self::isModernColor($to)) {
            return 1.0 === $t ? $to : $from;
        }
        if (\is_array($a = ColorValue::parse($from, self::SCHEME)) && \is_array($b = ColorValue::parse($to, self::SCHEME))) {
            return self::color($from, $to, $a, $b, $t);
        }
        if (0.0 === $t || $from === $to) {
            return $from;
        }
        if (1.0 === $t) {
            return $to;
        }
        if (\in_array([strtolower(trim($from)), strtolower(trim($to))], [['visible', 'hidden'], ['hidden', 'visible'], ['visible', 'collapse'], ['collapse', 'visible']], true)) {
            return $t > 0.0 && $t < 1.0 ? 'visible' : ($t <= 0.0 ? $from : $to);
        }
        // Like visibility, display is not none for the whole interval between none and another value
        if ('display' === $property && 1 === \count(array_intersect([strtolower(trim($from)), strtolower(trim($to))], ['none']))) {
            return $t > 0.0 && $t < 1.0 ? ('none' === strtolower(trim($from)) ? $to : $from) : ($t <= 0.0 ? $from : $to);
        }
        if (null !== $property && isset(self::TYPED[$property])) {
            return match ($property) {
                'transform' => TypedInterpolation::transform($from, $to, $t),
                'filter', 'backdrop-filter' => TypedInterpolation::filter($from, $to, $t),
                'box-shadow', 'text-shadow' => TypedInterpolation::shadow($from, $to, $t, 'text-shadow' === $property),
                'clip-path', 'shape-outside' => self::numeric(TypedInterpolation::basicShape($from), TypedInterpolation::basicShape($to), $t),
                // Integers round to the nearest, halves up
                'z-index', 'order', 'column-count', 'orphans', 'widows' => is_numeric($from) && is_numeric($to) ? (string) (int) floor((float) $from + ((float) $to - (float) $from) * $t + 0.5) : self::numeric($from, $to, $t),
                default => TypedInterpolation::individual($property, $from, $to, $t),
            } ?? ($t < 0.5 ? $from : $to);
        }

        return self::numeric($from, $to, $t) ?? ($t < 0.5 ? $from : $to);
    }

    /**
     * The value between two values whose numbers, lengths and colors interpolate one by one, null when they do not.
     */
    public static function numeric(string $from, string $to, float $t): ?string
    {
        $value = self::combine(
            $from,
            $to,
            static fn (float $a, float $b, string $unit): string => self::format($a + ($b - $a) * $t).$unit,
            static fn (float $a, string $unitA, float $b, string $unitB): string => 'calc('.self::format($a).$unitA.' * '.self::format(1 - $t).' + '.self::format($b).$unitB.' * '.self::format($t).')',
            static fn (array $a, array $b, string $colorA, string $colorB): string => self::color($colorA, $colorB, $a, $b, $t),
            static fn (string $value): ?array => \is_array($color = ColorValue::parse($value, self::SCHEME)) ? $color : null,
        );
        // A calculation and a length: a calculation weighting both
        if (null === $value && (self::isLengthCalculation($from) && (self::isLengthCalculation($to) || self::isLength($to)) || self::isLength($from) && self::isLengthCalculation($to))) {
            return 'calc('.$from.' * '.self::format(1 - $t).' + '.$to.' * '.self::format($t).')';
        }

        return $value;
    }

    /**
     * Two colors interpolate like Chrome's: in sRGB when both are legacy colors, in OKLab otherwise, premultiplied by their alpha.
     *
     * @param array{list<float>, float} $a
     * @param array{list<float>, float} $b
     */
    private static function color(string $from, string $to, array $a, array $b, float $t): string
    {
        $t = max(0.0, min(1.0, $t));
        if (ColorValue::isLegacy($from, self::SCHEME) && ColorValue::isLegacy($to, self::SCHEME)) {
            return ColorValue::stringify(ColorSpace::interpolate('srgb', 'shorter', $a, $b, $t));
        }

        return ColorValue::stringify(ColorSpace::interpolate('oklab', 'shorter', $a, $b, $t), false);
    }

    private static function isModernColor(string $value): bool
    {
        return 1 === preg_match('/^\s*(?:lab|lch|oklab|oklch|color|color-mix|light-dark|rgba?|hsla?|hwb)\(/i', $value) && !ColorValue::isLegacy($value, self::SCHEME);
    }

    private static function isLength(string $value): bool
    {
        return 1 === preg_match('/^\s*[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?(?:%|[a-z]+)?\s*$/i', $value) && (!preg_match('/[a-z%]\s*$/i', $value) ? 0.0 === (float) $value : \in_array(strtolower(preg_replace('/^\s*[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?/i', '', trim($value))), self::LENGTH_UNITS, true));
    }

    private static function isLengthCalculation(string $value): bool
    {
        return 1 === preg_match('/^\s*calc\([^;{}]*\)\s*$/i', $value) && 1 === preg_match('/\d(?:%|px|r?em|ch|ex|v[wh]|vmin|vmax|cq[whib])\b/i', $value) && 0 === preg_match('/\d(?:deg|rad|turn|grad|m?s)\b/i', $value) && substr_count($value, '(') === substr_count($value, ')');
    }

    public static function add(string $underlying, string $value, ?string $property = null, string $composition = 'add'): string
    {
        // Lists of functions: add appends the value to the underlying list, accumulate adds their matching functions
        if ('add' === $composition && \in_array($property, ['transform', 'filter', 'backdrop-filter'], true)) {
            $base = strtolower(trim($underlying));
            $added = strtolower(trim($value));

            return 'none' === $base || '' === $base ? $value : ('none' === $added || '' === $added ? $underlying : trim($underlying).' '.trim($value));
        }

        return self::combine($underlying, $value, static fn (float $a, float $b, string $unit): string => self::format($a + $b).$unit, static fn (float $a, string $unitA, float $b, string $unitB): string => 'calc('.self::format($a).$unitA.' + '.self::format($b).$unitB.')') ?? $value;
    }

    /**
     * The initial value of a property that interpolates from or to it when it is not set, null when there is none.
     *
     * @param array<string, string> $style The other values of the element, for a border width
     */
    public static function initialValue(string $property, array $style = []): ?string
    {
        return match ($property) {
            'opacity', 'fill-opacity', 'stroke-opacity', 'flood-opacity', 'stop-opacity', 'zoom', 'flex-shrink', 'border-image-width' => '1',
            'flex-grow', 'order', 'shape-image-threshold', 'border-image-outset' => '0',
            'background-color' => 'transparent',
            'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
            'margin-inline-start', 'margin-inline-end', 'margin-block-start', 'margin-block-end', 'padding-inline-start', 'padding-inline-end', 'padding-block-start', 'padding-block-end',
            'text-indent', 'letter-spacing', 'word-spacing', 'outline-offset', 'shape-margin', 'stroke-dashoffset', 'offset-distance', 'cx', 'cy', 'r', 'x', 'y',
            'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius' => '0px',
            'border-spacing' => '0px 0px',
            'stroke-width' => '1px',
            'stroke-miterlimit' => '4',
            'tab-size' => '8',
            'font-stretch' => '100%',
            'border-image-slice' => '100%',
            'visibility' => 'visible',
            'transform', 'translate', 'rotate', 'scale', 'filter', 'backdrop-filter', 'box-shadow', 'text-shadow' => 'none',
            'background-position', 'mask-position' => '0% 0%',
            'background-position-x', 'background-position-y' => '0%',
            'object-position', 'perspective-origin', 'transform-origin' => '50% 50%',
            // currentcolor, the color of the element
            'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color', 'border-inline-start-color', 'border-inline-end-color', 'border-block-start-color', 'border-block-end-color',
            'outline-color', 'text-decoration-color', 'column-rule-color', 'text-emphasis-color', '-webkit-text-stroke-color', '-webkit-text-fill-color' => $style['color'] ?? 'rgb(0, 0, 0)',
            'fill', 'flood-color', 'stop-color' => 'rgb(0, 0, 0)',
            'lighting-color' => 'rgb(255, 255, 255)',
            // medium, nothing when the border, outline or rule has no style
            'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width', 'outline-width', 'column-rule-width' => \in_array(strtolower($style[substr($property, 0, -5).'style'] ?? 'none'), ['none', 'hidden'], true) ? '0px' : '3px',
            default => null,
        };
    }

    public static function isInterpolable(string $from, string $to, ?string $property = null): bool
    {
        if ('visibility' === $property) {
            return \in_array('visible', [strtolower(trim($from)), strtolower(trim($to))], true);
        }
        $half = self::between($from, $to, 0.5, $property);

        return $half !== $from && $half !== $to;
    }

    public static function combine(string $from, string $to, \Closure $numbers, ?\Closure $lengths, ?\Closure $colors = null, ?\Closure $resolveColor = null): ?string
    {
        if (null === ($a = self::parts($from, $resolveColor)) || null === ($b = self::parts($to, $resolveColor)) || \count($a) !== \count($b) || \count($a) > 256) {
            return null;
        }
        $value = '';
        foreach ($a as $i => [$type, $x, $unitX]) {
            [$otherType, $y, $unitY] = $b[$i];
            if ($type !== $otherType) {
                return null;
            }
            if ('color' === $type) {
                // Preserve an unchanged named color
                $value .= $unitX === $unitY ? $unitX : $colors($x, $y, $unitX, $unitY);
                continue;
            }
            if ('other' === $type) {
                if ($x !== $y) {
                    return null;
                }
                $value .= $x;
                continue;
            }
            // A 0 without a unit is a length of the other's unit
            if ($unitX !== $unitY && 0.0 === $x && '' === $unitX && \in_array($unitY, self::LENGTH_UNITS, true)) {
                $unitX = $unitY;
            } elseif ($unitX !== $unitY && 0.0 === $y && '' === $unitY && \in_array($unitX, self::LENGTH_UNITS, true)) {
                $unitY = $unitX;
            }
            if ($unitX === $unitY) {
                $value .= $numbers($x, $y, $unitX);
            } elseif (null !== $lengths && \in_array($unitX, self::LENGTH_UNITS, true) && \in_array($unitY, self::LENGTH_UNITS, true)) {
                $value .= $lengths($x, $unitX, $y, $unitY);
            } else {
                return null;
            }
        }

        return $value;
    }

    public static function format(float $number): string
    {
        return 0.0 === $number ? '0' : \sprintf('%.17H', $number);
    }

    private static function parts(string $value, ?\Closure $resolveColor): ?array
    {
        $value = trim($value);
        $length = \strlen($value);
        $parts = [];
        $offset = 0;
        while ($offset < $length) {
            if (!preg_match('/\G(?:(?<space>\s+)|(?<string>"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')|(?<url>url\([^)]*\))|(?<number>[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)(?<unit>%|[a-z]+)?|(?<hex>#[0-9a-f]+)|(?<function>-?[a-z_][\w-]*)\(|(?<word>-?[a-z_][\w-]*)|(?<char>.))/Ais', $value, $m, 0, $offset)) {
                return null;
            }
            $offset += \strlen($m[0]);
            if ('' !== ($m['space'] ?? '')) {
                $parts[] = ['other', ' ', ''];
            } elseif ('' !== ($m['number'] ?? '')) {
                $parts[] = ['number', (float) $m['number'], strtolower($m['unit'] ?? '')];
            } elseif ('' !== ($m['function'] ?? '')) {
                $name = strtolower($m['function']);
                if ('var' === $name || 'env' === $name || 'attr' === $name) {
                    return null;
                }
                if (null === $resolveColor || !\in_array($name, self::COLOR_FUNCTIONS, true)) {
                    $parts[] = ['other', $name.'(', ''];
                    continue;
                }
                // The whole color function, its parentheses balanced
                $start = $offset - \strlen($m[0]);
                for ($depth = 1; $offset < $length && $depth > 0; ++$offset) {
                    $depth += match ($value[$offset]) {
                        '(' => 1,
                        ')' => -1,
                        default => 0,
                    };
                }
                if (null === ($color = $resolveColor(substr($value, $start, $offset - $start)))) {
                    return null;
                }
                $parts[] = ['color', $color, strtolower(substr($value, $start, $offset - $start))];
            } elseif ('' !== ($word = $m['hex'] ?? '') || '' !== $word = $m['word'] ?? '') {
                $parts[] = null !== ($color = null !== $resolveColor ? $resolveColor($word) : null) ? ['color', $color, strtolower($word)] : ['other', strtolower($word), ''];
            } else {
                $parts[] = ['other', $m[0], ''];
            }
        }

        return $parts;
    }
}
