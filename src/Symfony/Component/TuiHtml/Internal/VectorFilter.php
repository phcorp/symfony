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

use Symfony\Component\HtmlRenderer\Vector\Geometry;
use Symfony\Component\HtmlRenderer\Vector\SvgDocument;
use Symfony\Component\HtmlRenderer\Vector\SvgStyle;

/**
 * @internal
 */
final class VectorFilter
{
    /**
     * Applies a filter to the layer within its region, which the box grows to: the primitives one after the other on
     * images of the region, each counted as work, the last result put back.
     *
     * @param \Closure(array{float, float}): array{float, float} $map
     *
     * @param-out array{int, int, int, int} $box
     *
     * @param array{int, int, int, int} $box   Left, top, right and bottom, in the canvas
     * @param array{float, float}       $scale The pixels of the canvas per unit of the view box
     */
    public static function apply(\GdImage $layer, array $filter, \Closure $map, array &$box, array $scale, int $canvasWidth, int $canvasHeight, int &$work): bool
    {
        [$primitives, $corners] = $filter;
        if (null !== $corners) {
            $points = \array_map($map, $corners);
            [$left, $top, $right, $bottom] = [max(0, (int) floor(min(array_column($points, 0)))), max(0, (int) floor(min(array_column($points, 1)))), min($canvasWidth - 1, (int) ceil(max(array_column($points, 0)))), min($canvasHeight - 1, (int) ceil(max(array_column($points, 1))))];
        } else {
            [$left, $top, $right, $bottom] = [0, 0, $canvasWidth - 1, $canvasHeight - 1];
        }
        $width = $right - $left + 1;
        $height = $bottom - $top + 1;
        if ($width <= 0 || $height <= 0) {
            return true;
        }
        $work += $width * $height;
        if ($work > VectorRaster::MAX_WORK || null === $source = VectorRaster::transparent($width, $height)) {
            return false;
        }
        imagealphablending($source, false);
        imagecopy($source, $layer, 0, 0, $left, $top, $width, $height);
        $pixels = sqrt(abs($scale[0] * $scale[1]));
        $results = [];
        $last = $source;
        // The alpha of the source, made once
        $alpha = null;
        foreach ($primitives as $primitive) {
            $input = static function (?string $name) use (&$alpha, $source, &$last, &$results): ?\GdImage {
                return match ($name) {
                    null, '' => $last,
                    'SourceGraphic' => $source,
                    'SourceAlpha' => $alpha ??= self::alphaOf($source),
                    default => $results[$name] ?? $last,
                };
            };
            // Pixel by pixel for colors and composites, and an image for each input merged: counted as such
            $work += $width * $height * (\in_array($primitive['type'], ['matrix', 'shadow', 'composite'], true) ? 4 : 1 + \count($primitive['inputs'] ?? []));
            if ($work > VectorRaster::MAX_WORK) {
                return false;
            }
            $result = match ($primitive['type']) {
                'blur' => self::blur($input($primitive['in']), $primitive['std'] * $pixels),
                'offset' => self::offset($input($primitive['in']), (int) round($primitive['dx'] * $scale[0]), (int) round($primitive['dy'] * $scale[1])),
                'flood' => self::flood($width, $height, $primitive['color'], $primitive['opacity']),
                'matrix' => self::recolor($input($primitive['in']), $primitive['matrix']),
                'shadow' => self::shadow($input($primitive['in']), (int) round($primitive['dx'] * $scale[0]), (int) round($primitive['dy'] * $scale[1]), $primitive['std'] * $pixels, $primitive['color'], $primitive['opacity']),
                'merge' => self::layered(\array_map($input, $primitive['inputs'] ?: [null])),
                'composite' => self::compose($input($primitive['in']), $input($primitive['in2']), $primitive['operator']),
                default => $last,
            };
            if (null === $result) {
                return false;
            }
            if (null !== $primitive['result'] && '' !== $primitive['result']) {
                $results[$primitive['result']] = $result;
            }
            $last = $result;
        }
        // Back on the layer, in place of what was drawn in the region
        imagealphablending($layer, false);
        imagecopy($layer, $last, $left, $top, 0, 0, $width, $height);
        imagealphablending($layer, true);
        $box = [min($box[0], $left), min($box[1], $top), max($box[2], $right), max($box[3], $bottom)];

        return true;
    }

    /**
     * The primitives of a <filter>; null when it has one this does not draw, like feTurbulence: then not applied.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function primitives(\Dom\Element $filter, float $scale, ?\Closure $cascade): ?array
    {
        $primitives = [];
        for ($element = $filter->firstElementChild; null !== $element; $element = $element->nextElementSibling) {
            $own = SvgStyle::properties($element, $cascade);
            $number = static fn (string $name, float $default): float => Geometry::numbers($element->getAttribute($name) ?? '')[0] ?? $default;
            $color = static fn () => VectorPaint::paint($own['flood-color'] ?? $element->getAttribute('flood-color') ?? 'black', null);
            $opacity = static fn (): float => SvgStyle::fraction($own['flood-opacity'] ?? $element->getAttribute('flood-opacity') ?? '1');
            $primitive = match (strtolower($element->localName)) {
                'fegaussianblur' => ['type' => 'blur', 'std' => max(0.0, $number('stdDeviation', 0.0)) * $scale],
                'feoffset' => ['type' => 'offset', 'dx' => $number('dx', 0.0) * $scale, 'dy' => $number('dy', 0.0) * $scale],
                'feflood' => ['type' => 'flood', 'color' => $color(), 'opacity' => $opacity()],
                'fedropshadow' => ['type' => 'shadow', 'dx' => $number('dx', 2.0) * $scale, 'dy' => $number('dy', 2.0) * $scale, 'std' => max(0.0, $number('stdDeviation', 2.0)) * $scale, 'color' => $color(), 'opacity' => $opacity()],
                'fecolormatrix' => ['type' => 'matrix', 'matrix' => self::colorMatrix(strtolower(trim($element->getAttribute('type') ?? 'matrix')), $element->getAttribute('values'))],
                'femerge' => [
                    'type' => 'merge',
                    'inputs' => \array_slice(
                        array_values(\array_map(
                            static fn (\Dom\Element $node) => $node->getAttribute('in'),
                            array_filter(
                                array_values(array_filter(
                                    iterator_to_array($element->childNodes, false),
                                    static fn (\Dom\Node $node): bool => $node instanceof \Dom\Element,
                                )),
                                static fn (\Dom\Element $node) => 'femergenode' === strtolower($node->localName),
                            ),
                        )),
                        0,
                        16,
                    ),
                ],
                'fecomposite' => ['type' => 'composite', 'operator' => \in_array($operator = strtolower(trim($element->getAttribute('operator') ?? 'over')), ['over', 'in', 'out', 'atop', 'xor'], true) ? $operator : 'over'],
                default => null,
            };
            if (null === $primitive || 'matrix' === $primitive['type'] && null === $primitive['matrix'] || \count($primitives) >= 32) {
                return null;
            }
            $primitives[] = $primitive + ['in' => $element->getAttribute('in'), 'in2' => $element->getAttribute('in2'), 'result' => $element->getAttribute('result')];
        }

        return $primitives;
    }

    /**
     * The primitives of CSS filter functions, one after the other; null when one is not valid.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function functions(string $value, float $scale): ?array
    {
        if (!preg_match_all('/([a-z-]+)\(((?:[^()]|\([^()]*\))*)\)/i', $value, $calls, \PREG_SET_ORDER) || \count($calls) > 16) {
            return null;
        }
        $primitives = [];
        foreach ($calls as [, $name, $argument]) {
            $argument = trim($argument);
            $amount = static fn (float $default): float => '' === $argument ? $default : (str_ends_with($argument, '%') ? (float) $argument / 100 : (float) $argument);
            $name = strtolower($name);
            $matrix = match ($name) {
                'grayscale' => self::saturation(1 - min(1.0, max(0.0, $amount(1.0)))),
                'saturate' => self::saturation(max(0.0, $amount(1.0))),
                'sepia' => self::sepia(min(1.0, max(0.0, $amount(1.0)))),
                'hue-rotate' => self::hueRotation(VectorShapes::angle(strtolower($argument ?: '0'))),
                'invert' => (static fn (float $a): array => [1 - 2 * $a, 0.0, 0.0, 0.0, $a, 0.0, 1 - 2 * $a, 0.0, 0.0, $a, 0.0, 0.0, 1 - 2 * $a, 0.0, $a, 0.0, 0.0, 0.0, 1.0, 0.0])(min(1.0, max(0.0, $amount(1.0)))),
                'brightness' => (static fn (float $b): array => [$b, 0.0, 0.0, 0.0, 0.0, 0.0, $b, 0.0, 0.0, 0.0, 0.0, 0.0, $b, 0.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0])(max(0.0, $amount(1.0))),
                'contrast' => (static fn (float $c): array => [$c, 0.0, 0.0, 0.0, 0.5 - 0.5 * $c, 0.0, $c, 0.0, 0.0, 0.5 - 0.5 * $c, 0.0, 0.0, $c, 0.0, 0.5 - 0.5 * $c, 0.0, 0.0, 0.0, 1.0, 0.0])(max(0.0, $amount(1.0))),
                'opacity' => (static fn (float $o): array => [1.0, 0.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 0.0, $o, 0.0])(min(1.0, max(0.0, $amount(1.0)))),
                default => null,
            };
            $none = ['in' => null, 'in2' => null, 'result' => null];
            if (null !== $matrix) {
                $primitives[] = ['type' => 'matrix', 'matrix' => $matrix] + $none;
            } elseif ('blur' === $name) {
                $primitives[] = ['type' => 'blur', 'std' => max(0.0, SvgDocument::length($argument ?: '0', 1.0)) * $scale] + $none;
            } elseif ('drop-shadow' === $name) {
                // Two or three lengths and a color, in any order
                $color = trim((string) preg_replace('/(?<![\w#(-])[+-]?(?:\d+\.?\d*|\.\d+)(?:px|em|rem)?(?![\w(%])/i', '', $argument));
                preg_match_all('/(?<![\w#(-])[+-]?(?:\d+\.?\d*|\.\d+)(?:px|em|rem)?(?![\w(%])/i', (string) preg_replace('/[a-z-]+\([^)]*\)/i', '', $argument), $lengths);
                [$dx, $dy, $std] = \array_map(static fn (string $length) => SvgDocument::length($length, 1.0), $lengths[0]) + [0.0, 0.0, 0.0];
                $primitives[] = ['type' => 'shadow', 'dx' => $dx * $scale, 'dy' => $dy * $scale, 'std' => max(0.0, $std / 2) * $scale, 'color' => VectorPaint::paint('' !== $color ? $color : 'black', null), 'opacity' => 1.0] + $none;
            } else {
                return null;
            }
        }

        return $primitives;
    }

    /**
     * The matrix of a feColorMatrix: 20 numbers, rows of red, green, blue and alpha; null when invalid.
     *
     * @return list<float>|null
     */
    private static function colorMatrix(string $type, ?string $values): ?array
    {
        $numbers = Geometry::numbers($values ?? '');

        return match ($type) {
            'matrix' => null === $values ? [1.0, 0.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0] : (20 === \count($numbers) ? $numbers : null),
            'saturate' => self::saturation($numbers[0] ?? 1.0),
            'huerotate' => self::hueRotation($numbers[0] ?? 0.0),
            'luminancetoalpha' => [0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, ...ColorFilter::LUMINANCE, 0.0, 0.0],
            default => null,
        };
    }

    /**
     * @return list<float>
     */
    private static function saturation(float $s): array
    {
        [$r, $g, $b] = ColorFilter::LUMINANCE;

        return [$r + (1 - $r) * $s, $g - $g * $s, $b - $b * $s, 0.0, 0.0, $r - $r * $s, $g + (1 - $g) * $s, $b - $b * $s, 0.0, 0.0, $r - $r * $s, $g - $g * $s, $b + (1 - $b) * $s, 0.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0];
    }

    /**
     * @return list<float>
     */
    private static function hueRotation(float $degrees): array
    {
        return self::rows(ColorFilter::hueRotate($degrees));
    }

    /**
     * @return list<float>
     */
    private static function sepia(float $a): array
    {
        return self::rows(ColorFilter::sepia($a));
    }

    private static function copy(?\GdImage $image): ?\GdImage
    {
        if (null === $image || null === $copy = VectorRaster::transparent(imagesx($image), imagesy($image))) {
            return null;
        }
        imagealphablending($copy, false);
        imagecopy($copy, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

        return $copy;
    }

    /**
     * The alpha of an image, in black.
     */
    private static function alphaOf(\GdImage $image): ?\GdImage
    {
        if (null !== $copy = self::copy($image)) {
            imagefilter($copy, \IMG_FILTER_BRIGHTNESS, -255);
        }

        return $copy;
    }

    /**
     * Blurred by about that many pixels each way: scaled down, then up, which averages the colors and the alpha.
     */
    private static function blur(?\GdImage $image, float $deviation): ?\GdImage
    {
        if (null === $image || $deviation < 0.5) {
            return $image;
        }
        [$width, $height] = [imagesx($image), imagesy($image)];
        $factor = min(64.0, 1 + 2 * $deviation);
        $smallWidth = max(1, (int) round($width / $factor));
        $smallHeight = max(1, (int) round($height / $factor));
        if (null === ($small = VectorRaster::transparent($smallWidth, $smallHeight)) || null === $blurred = VectorRaster::transparent($width, $height)) {
            return null;
        }
        imagealphablending($small, false);
        imagealphablending($blurred, false);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $smallWidth, $smallHeight, $width, $height);
        imagecopyresampled($blurred, $small, 0, 0, 0, 0, $width, $height, $smallWidth, $smallHeight);

        return $blurred;
    }

    private static function offset(?\GdImage $image, int $dx, int $dy): ?\GdImage
    {
        if (null === $image || null === $moved = VectorRaster::transparent(imagesx($image), imagesy($image))) {
            return null;
        }
        imagealphablending($moved, false);
        imagecopy($moved, $image, $dx, $dy, 0, 0, imagesx($image), imagesy($image));

        return $moved;
    }

    /**
     * @param array{int, int, int, float}|'current'|null $color
     */
    private static function flood(int $width, int $height, array|string|null $color, float $opacity): ?\GdImage
    {
        if (null === $image = VectorRaster::transparent($width, $height)) {
            return null;
        }
        [$r, $g, $b, $alpha] = \is_array($color) ? $color : [0, 0, 0, null === $color ? 0.0 : 1.0];
        if (($alpha *= $opacity) > 0) {
            imagealphablending($image, false);
            imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocatealpha($image, $r, $g, $b, (int) round(127 * (1 - min(1.0, $alpha)))));
        }

        return $image;
    }

    /**
     * Each pixel through a color matrix, on its colors from 0 to 1, unpremultiplied.
     *
     * @param list<float> $matrix
     */
    private static function recolor(?\GdImage $image, array $matrix): ?\GdImage
    {
        if (null === $out = self::copy($image)) {
            return null;
        }
        [$width, $height] = [imagesx($out), imagesy($out)];
        for ($y = 0; $y < $height; ++$y) {
            for ($x = 0; $x < $width; ++$x) {
                $pixel = imagecolorat($out, $x, $y);
                $c = [($pixel >> 16 & 0xFF) / 255, ($pixel >> 8 & 0xFF) / 255, ($pixel & 0xFF) / 255, (127 - ($pixel >> 24 & 0x7F)) / 127];
                if (0.0 === $c[3] && 0.0 === (float) $matrix[19]) {
                    continue;
                }
                $v = [];
                for ($row = 0; $row < 20; $row += 5) {
                    $v[] = max(0.0, min(1.0, $matrix[$row] * $c[0] + $matrix[$row + 1] * $c[1] + $matrix[$row + 2] * $c[2] + $matrix[$row + 3] * $c[3] + $matrix[$row + 4]));
                }
                imagesetpixel($out, $x, $y, 127 - (int) round($v[3] * 127) << 24 | (int) round($v[0] * 255) << 16 | (int) round($v[1] * 255) << 8 | (int) round($v[2] * 255));
            }
        }

        return $out;
    }

    /**
     * The image over its shadow: its alpha in the color, blurred and moved.
     *
     * @param array{int, int, int, float}|'current'|null $color
     */
    private static function shadow(?\GdImage $image, int $dx, int $dy, float $deviation, array|string|null $color, float $opacity): ?\GdImage
    {
        [$r, $g, $b, $alpha] = \is_array($color) ? [$color[0] / 255, $color[1] / 255, $color[2] / 255, $color[3]] : [0.0, 0.0, 0.0, 1.0];
        $shade = self::recolor($image, [0.0, 0.0, 0.0, 0.0, $r, 0.0, 0.0, 0.0, 0.0, $g, 0.0, 0.0, 0.0, 0.0, $b, 0.0, 0.0, 0.0, $alpha * $opacity, 0.0]);

        return null === $image ? null : self::layered([self::offset(self::blur($shade, $deviation), $dx, $dy), $image]);
    }

    /**
     * @param list<\GdImage|null> $images The first under the others
     */
    private static function layered(array $images): ?\GdImage
    {
        if (!$images || \in_array(null, $images, true) || null === $out = VectorRaster::transparent(imagesx($images[0]), imagesy($images[0]))) {
            return null;
        }
        foreach ($images as $image) {
            imagecopy($out, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        }

        return $out;
    }

    /**
     * Porter-Duff: the first image over the second, in it, out of it, atop it, or either but where both are.
     */
    private static function compose(?\GdImage $image, ?\GdImage $other, string $operator): ?\GdImage
    {
        if (null === $image || null === $other) {
            return null;
        }
        if ('over' === $operator) {
            return self::layered([$other, $image]);
        }
        if (null === $out = VectorRaster::transparent(imagesx($image), imagesy($image))) {
            return null;
        }
        imagealphablending($out, false);
        for ($y = 0, $height = imagesy($out); $y < $height; ++$y) {
            for ($x = 0, $width = imagesx($out); $x < $width; ++$x) {
                $p = imagecolorat($image, $x, $y);
                $q = imagecolorat($other, $x, $y);
                $a = (127 - ($p >> 24 & 0x7F)) / 127;
                $b = (127 - ($q >> 24 & 0x7F)) / 127;
                [$alpha, $color] = match ($operator) {
                    'in' => [$a * $b, $p],
                    'out' => [$a * (1 - $b), $p],
                    'atop' => [$b, $a >= 0.5 ? $p : $q],
                    default => [$a * (1 - $b) + $b * (1 - $a), $a >= $b ? $p : $q],
                };
                if ($alpha > 0) {
                    imagesetpixel($out, $x, $y, 127 - (int) round($alpha * 127) << 24 | $color & 0xFFFFFF);
                }
            }
        }

        return $out;
    }

    /**
     * @param list<list<float>> $matrix
     *
     * @return list<float>
     */
    private static function rows(array $matrix): array
    {
        return [...$matrix[0], 0.0, 0.0, ...$matrix[1], 0.0, 0.0, ...$matrix[2], 0.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0];
    }
}
