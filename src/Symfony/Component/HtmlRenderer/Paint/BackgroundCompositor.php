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

use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Geometry\Rect;

/**
 * Composites the layers of a background-group operation of the display list at a point.
 *
 * @experimental
 */
final class BackgroundCompositor
{
    /**
     * Samples one isolated element background. Image pixels are supplied by its device backend.
     * Text coverage is shared by all masked layers of this element and supplied at its glyph positions.
     *
     * @param list<array<string, mixed>>                                                                         $operations The layers of the group
     * @param \Closure(array<string, mixed>, array{float, float, float, float}, int): ?array{list<float>, float} $image      Samples a background-image layer: given the layer, its tile point as BackgroundGeometry::sample() returns it, and its index
     * @param bool                                                                                               $text       Whether the point is on a glyph, which the layers with a text-mask draw over
     * @param (\Closure(string): (array{list<float>, float}|false|null))|null                                    $color      Reads the colors of the rectangle layers
     *
     * @return array{array{float, float, float}, float} The sRGB channels and the alpha
     */
    public static function sample(array $operations, float $x, float $y, \Closure $image, bool $text = false, ?\Closure $color = null): array
    {
        if (\count($operations) > 128) {
            throw new LengthException('A background group exceeds its drawing operation budget.');
        }
        $backdrop = [[0.0, 0.0, 0.0], 0.0];
        $clips = [[-\INF, -\INF, \INF, \INF, true]];
        foreach ($operations as $index => $operation) {
            $clip = $clips[array_key_last($clips)];
            if ('push-clip' === $operation['type']) {
                // Horizontal edge flags override clip-x independently; absent flags preserve its axis default.
                // clip-y controls both vertical edges, so horizontal partitions can retain overflowing ink.
                $clips[] = [
                    ($operation['clip-left'] ?? $operation['clip-x'] ?? true) ? max($clip[0], $operation['x']) : $clip[0],
                    ($operation['clip-y'] ?? true) ? max($clip[1], $operation['y']) : $clip[1],
                    ($operation['clip-right'] ?? $operation['clip-x'] ?? true) ? min($clip[2], $operation['x'] + $operation['width']) : $clip[2],
                    ($operation['clip-y'] ?? true) ? min($clip[3], $operation['y'] + $operation['height']) : $clip[3],
                    $clip[4] && (!isset($operation['radii']) || RoundedRectangle::contains(
                        new Rect($operation['x'], $operation['y'], $operation['width'], $operation['height']),
                        $operation['radii'],
                        $x,
                        $y,
                    )),
                ];
                continue;
            }
            if ('pop-clip' === $operation['type']) {
                if (\count($clips) < 2) {
                    throw new InvalidArgumentException('A background group cannot restore outer clipping.');
                }
                array_pop($clips);
                continue;
            }
            if (!$clip[4] || $x < $clip[0] || $y < $clip[1] || $x >= $clip[2] || $y >= $clip[3] || $x < $operation['x'] || $y < $operation['y'] || $x >= $operation['x'] + $operation['width'] || $y >= $operation['y'] + $operation['height'] || (!$text && isset($operation['text-mask']))) {
                continue;
            }
            if ('rectangle' === $operation['type']) {
                $source = null !== $color ? $color($operation['color']) : ColorValue::parse($operation['color']);
            } else {
                $point = [$x - $operation['x'], $y - $operation['y']];
                if (isset($operation['pattern'])) {
                    $point = BackgroundGeometry::sample($operation['pattern'], ...$point);
                    if (null === $point) {
                        continue;
                    }
                }
                $source = match ($operation['type']) {
                    'gradient' => GradientGeometry::sample($operation['gradient'], $point[0], $point[1]),
                    'background-image' => $image($operation, $point, $index),
                    default => throw new InvalidArgumentException('Unsupported background group drawing operation.'),
                };
            }
            if (!\is_array($source) || $source[1] <= 0) {
                continue;
            }
            $mode = BlendMode::fromKeyword($operation['blend-mode'] ?? 'normal') ?? BlendMode::Normal;
            $backdrop = self::over($backdrop, $source, $mode);
        }
        if (\count($clips) > 1) {
            throw new InvalidArgumentException('Background group clipping must be balanced.');
        }

        return $backdrop;
    }

    /** Source-over compositing with blending, https://www.w3.org/TR/compositing-1/#blending */
    private static function over(array $backdrop, array $source, BlendMode $mode): array
    {
        [$cb, $ab] = $backdrop;
        [$cs, $as] = $source;
        $mixed = $mode->blendFloat($cb, $cs);
        $alpha = $as + $ab * (1 - $as);
        $out = [];
        for ($i = 0; $i < 3; ++$i) {
            $out[] = $alpha > 0 ? ($as * ((1 - $ab) * $cs[$i] + $ab * $mixed[$i]) + (1 - $as) * $ab * $cb[$i]) / $alpha : 0.0;
        }

        return [$out, $alpha];
    }
}
