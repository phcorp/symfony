<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\BrowserReference;

use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\RoundedRectangle;

final class SolidPaintSampler
{
    public static function sample(DisplayList $display, float $x, float $y): array
    {
        $layers = [[255.0, 255.0, 255.0, 1.0]];
        $clips = [];
        $opacities = [];
        foreach ($display as $operation) {
            $type = $operation['type'];
            if ('push-clip' === $type) {
                if ($operation['radii'] ?? []) {
                    if (false === ($operation['clip-x'] ?? true) || false === ($operation['clip-y'] ?? true) || false === ($operation['clip-left'] ?? true) || false === ($operation['clip-right'] ?? true)) {
                        throw new \LogicException('Rounded reference clips require both complete axes.');
                    }
                    if (!array_is_list($operation['radii']) || 4 !== \count($operation['radii'])) {
                        throw new \LogicException('Rounded reference clips require four finite radius pairs.');
                    }
                    foreach ($operation['radii'] as $pair) {
                        if (!\is_array($pair) || !array_is_list($pair) || 2 !== \count($pair) || !\is_int($pair[0]) && !\is_float($pair[0]) || !\is_int($pair[1]) && !\is_float($pair[1]) || !is_finite($pair[0]) || !is_finite($pair[1]) || $pair[0] < 0 || $pair[1] < 0) {
                            throw new \LogicException('Rounded reference clips require four finite radius pairs.');
                        }
                    }
                }
                $clips[] = $operation;
                continue;
            }
            if ('pop-clip' === $type) {
                if (!$clips) {
                    throw new \LogicException('Unbalanced recording clip.');
                }
                array_pop($clips);
                continue;
            }
            if ('push-opacity' === $type) {
                $opacities[] = $operation['opacity'];
                $layers[] = [0.0, 0.0, 0.0, 0.0];
                continue;
            }
            if ('pop-opacity' === $type) {
                if (!$opacities) {
                    throw new \LogicException('Unbalanced recording opacity.');
                }
                $opacity = array_pop($opacities);
                $source = array_pop($layers);
                $index = array_key_last($layers);
                $layers[$index] = self::over($layers[$index], [$source[0] * $opacity, $source[1] * $opacity, $source[2] * $opacity, $source[3] * $opacity]);
                continue;
            }
            if ('box-shadow' === $type) {
                if (!isset($operation['layers']) || !\is_array($operation['layers'])) {
                    throw new \LogicException('A reference shadow requires explicit layers.');
                }
                foreach ($operation['layers'] as $layer) {
                    $color = isset($layer['color']) && \is_string($layer['color']) ? ColorValue::parse($layer['color']) : null;
                    if (!\is_array($color) || 0.0 !== (float) $color[1]) {
                        throw new \LogicException('The reference sampler only accepts provably transparent shadow layers.');
                    }
                }
                continue;
            }
            if ('line' === $type) {
                foreach (['x1', 'y1', 'x2', 'y2', 'width'] as $coordinate) {
                    if (!isset($operation[$coordinate]) || !is_finite($operation[$coordinate])) {
                        throw new \LogicException('A reference line requires finite geometry.');
                    }
                }
                if ($operation['x1'] !== $operation['x2'] && $operation['y1'] !== $operation['y2'] || $operation['width'] < 0) {
                    throw new \LogicException('The reference sampler only accepts axis-aligned stroke bounds.');
                }
                $radius = $operation['width'] / 2;
                $envelope = ['x' => min($operation['x1'], $operation['x2']) - $radius, 'y' => min($operation['y1'], $operation['y2']) - $radius, 'width' => abs($operation['x2'] - $operation['x1']) + 2 * $radius, 'height' => abs($operation['y2'] - $operation['y1']) + 2 * $radius];
                if (self::inside($envelope, $x, $y)) {
                    throw new \LogicException('A solid-paint probe intersects a line; stroke rasterization is outside this fixture profile.');
                }
                continue;
            }
            if (!\in_array($type, ['rectangle', 'text', 'border'], true)) {
                throw new \LogicException(\sprintf('The solid-paint reference sampler does not support "%s".', $type));
            }
            $clipped = false;
            foreach ($clips as $clip) {
                if (($clip['radii'] ?? []) && !RoundedRectangle::contains(new Rect($clip['x'], $clip['y'], $clip['width'], $clip['height']), $clip['radii'], $x, $y)) {
                    $clipped = true;
                }
                if (($clip['clip-left'] ?? $clip['clip-x'] ?? true) && $x < $clip['x'] || ($clip['clip-right'] ?? $clip['clip-x'] ?? true) && $x >= $clip['x'] + $clip['width'] || ($clip['clip-y'] ?? true) && ($y < $clip['y'] || $y >= $clip['y'] + $clip['height'])) {
                    $clipped = true;
                }
            }
            if ($clipped || !self::inside($operation, $x, $y)) {
                continue;
            }
            if ('text' === $type) {
                throw new \LogicException('A solid-paint probe intersects text; typography rasterization is outside this fixture profile.');
            }
            if ('border' === $type) {
                $thickness = $operation['thickness'];
                $inner = ['x' => $operation['x'] + $thickness, 'y' => $operation['y'] + $thickness, 'width' => max(0, $operation['width'] - 2 * $thickness), 'height' => max(0, $operation['height'] - 2 * $thickness)];
                if (self::inside($inner, $x, $y)) {
                    continue;
                }
                throw new \LogicException('A solid-paint probe intersects a stroke; stroke rasterization is outside this fixture profile.');
            }
            $color = \is_string($operation['color']) ? ColorValue::parse($operation['color']) : $operation['color'];
            if (!\is_array($color) || !isset($color[0][0],$color[0][1],$color[0][2],$color[1])) {
                throw new \LogicException('The reference sampler requires a normalized numeric color.');
            }
            $alpha = $color[1];
            $index = array_key_last($layers);
            $layers[$index] = self::over($layers[$index], [$color[0][0] * 255 * $alpha, $color[0][1] * 255 * $alpha, $color[0][2] * 255 * $alpha, $alpha]);
        }
        if ($clips || $opacities || 1 !== \count($layers)) {
            throw new \LogicException('Unbalanced recording paint scopes.');
        }

        return [...\array_map(static fn (float $channel): int => (int) round($channel), \array_slice($layers[0], 0, 3)), 255];
    }

    private static function over(array $destination, array $source): array
    {
        $inverse = 1 - $source[3];

        return [$source[0] + $destination[0] * $inverse, $source[1] + $destination[1] * $inverse, $source[2] + $destination[2] * $inverse, $source[3] + $destination[3] * $inverse];
    }

    private static function inside(array $rectangle, float $x, float $y): bool
    {
        return $x >= $rectangle['x'] && $x < $rectangle['x'] + $rectangle['width'] && $y >= $rectangle['y'] && $y < $rectangle['y'] + $rectangle['height'];
    }
}
