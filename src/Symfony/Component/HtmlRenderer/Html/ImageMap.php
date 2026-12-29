<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Html;

use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;

/**
 * Tests the regions of the areas of an image map, the "regions" of an image-map operation of the display list.
 *
 * @psalm-import-type Region from DisplayList
 *
 * @experimental
 */
final class ImageMap
{
    /** @internal */
    public static function areas(\Dom\Element $image): array
    {
        if (Namespaces::HTML !== $image->namespaceURI || 'img' !== $image->localName || !str_starts_with($reference = $image->getAttribute('usemap') ?? '', '#') || '' === $name = substr($reference, 1)) {
            return [];
        }
        $root = TreeScope::root($image);
        if (!$root instanceof \Dom\Document && !$root instanceof \Dom\Element && !$root instanceof \Dom\DocumentFragment) {
            return [];
        }
        foreach ($root->querySelectorAll('map[name]') as $map) {
            if (Namespaces::HTML === $map->namespaceURI && $name === $map->getAttribute('name')) {
                return array_values(array_filter(iterator_to_array($map->querySelectorAll('area')), static fn (\Dom\Element $area) => Namespaces::HTML === $area->namespaceURI));
            }
        }

        return [];
    }

    /** @internal */
    public static function at(\Dom\Element $image, float $x, float $y, ?LayoutMetricsInterface $metrics = null): ?\Dom\Element
    {
        foreach (self::areas($image) as $area) {
            $region = self::region($area, $metrics);
            $contains = null !== $region && self::contains($region, $x, $y);
            if ($contains) {
                return $area;
            }
        }

        return null;
    }

    /** @internal */
    public static function region(\Dom\Element $area, ?LayoutMetricsInterface $metrics = null): ?array
    {
        $shape = strtolower(trim($area->getAttribute('shape') ?? 'rect'));
        if ('default' === $shape) {
            return ['shape' => $shape, 'coords' => []];
        }
        $coordinates = preg_split('/[\s,]+/', trim($area->getAttribute('coords') ?? ''), -1, \PREG_SPLIT_NO_EMPTY);
        if (array_filter($coordinates, static fn (string $value) => !is_numeric($value) || !is_finite((float) $value))) {
            return null;
        }

        $coords = \array_map('floatval', $coordinates);
        foreach ($coords as $index => $coordinate) {
            $vertical = \in_array($shape, ['circle', 'circ'], true) ? 1 === $index : 1 === $index % 2;
            $coords[$index] = $metrics?->resolveUnit($coordinate, 'px', $vertical, $coordinate) ?? $coordinate;
            if (!is_finite($coords[$index])) {
                return null;
            }
        }

        return ['shape' => $shape, 'coords' => $coords];
    }

    /**
     * Whether a point lies in the region of an area, in the coordinates of the region.
     *
     * @param Region $region
     */
    public static function contains(array $region, float $x, float $y): bool
    {
        $coords = $region['coords'];

        return match ($region['shape']) {
            'default' => true,
            'circle', 'circ' => \count($coords) >= 3 && $coords[2] > 0 && hypot($x - $coords[0], $y - $coords[1]) <= $coords[2],
            'poly', 'polygon' => self::inPolygon($coords, $x, $y),
            default => \count($coords) >= 4 && $coords[0] !== $coords[2] && $coords[1] !== $coords[3] && $x >= min($coords[0], $coords[2]) && $x <= max($coords[0], $coords[2]) && $y >= min($coords[1], $coords[3]) && $y <= max($coords[1], $coords[3]),
        };
    }

    /** @internal */
    public static function image(\Dom\Element $area): ?\Dom\Element
    {
        $root = TreeScope::root($area);
        if (!$root instanceof \Dom\Document && !$root instanceof \Dom\Element && !$root instanceof \Dom\DocumentFragment) {
            return null;
        }
        foreach ($root->querySelectorAll('img[usemap]') as $image) {
            if (\in_array($area, self::areas($image), true)) {
                return $image;
            }
        }

        return null;
    }

    private static function inPolygon(array $coords, float $x, float $y): bool
    {
        $points = intdiv(\count($coords), 2);
        if ($points < 3) {
            return false;
        }
        $in = $noncollinear = false;
        $boundary = 0;
        $scale = max(1.0, abs($x), abs($y), ...\array_map('abs', $coords));
        $px = $x / $scale;
        $py = $y / $scale;
        for ($i = 0, $j = $points - 1; $i < $points; $j = $i++) {
            [$xi, $yi, $xj, $yj] = [$coords[2 * $i] / $scale, $coords[2 * $i + 1] / $scale, $coords[2 * $j] / $scale, $coords[2 * $j + 1] / $scale];
            $cross = ($px - $xi) * ($yj - $yi) - ($py - $yi) * ($xj - $xi);
            if (($xi !== $xj || $yi !== $yj) && 0.0 === $cross && $px >= min($xi, $xj) && $px <= max($xi, $xj) && $py >= min($yi, $yj) && $py <= max($yi, $yj)) {
                $boundary += $px === $xi && $py === $yi || $px === $xj && $py === $yj ? 1 : 2;
            }
            $k = ($i + 1) % $points;
            $noncollinear = $noncollinear || 0.0 !== ($xj - $xi) * ($coords[2 * $k + 1] / $scale - $yi) - ($yj - $yi) * ($coords[2 * $k] / $scale - $xi);
            if ($yi > $py !== $yj > $py && $px < ($xj - $xi) * ($py - $yi) / ($yj - $yi) + $xi) {
                $in = !$in;
            }
        }

        return $noncollinear && ($boundary > 0 ? 2 === $boundary % 4 : $in);
    }
}
