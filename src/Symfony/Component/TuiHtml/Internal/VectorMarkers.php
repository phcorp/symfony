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

/**
 * @experimental
 *
 * @internal
 */
final class VectorMarkers
{
    /** The most vertices of a shape that take markers */
    private const MAX_MARKERS = 2000;

    /**
     * The parts of a paint-order, those it leaves out after the others, in the order of normal.
     *
     * @return list<'fill'|'stroke'|'markers'>
     */
    public static function paintOrder(string $value): array
    {
        $parts = preg_split('/\s+/', strtolower(trim($value)), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        if (\count($parts) > 3 || \count($parts) !== \count(array_unique($parts)) || array_diff($parts, ['fill', 'stroke', 'markers'])) {
            $parts = [];
        }

        return array_values(array_unique([...$parts, 'fill', 'stroke', 'markers']));
    }

    /**
     * The markers of a shape at its vertices: the <marker> each takes, the vertex, the direction there in degrees, and
     * whether it is the first one.
     *
     * @param non-empty-array<'start'|'mid'|'end', \Dom\Element>           $found
     * @param list<array{points: list<array{float, float}>, closed: bool}> $subpaths
     * @param list<list<int>>|null                                         $vertices
     *
     * @return list<array{\Dom\Element, array{float, float}, float, bool}>
     */
    public static function place(array $found, array $subpaths, ?array $vertices): array
    {
        // Each vertex with the directions of the segments in and out of it; a closed subpath ends where it starts
        $total = 0;
        foreach ($subpaths as $s => $subpath) {
            $total += \count($vertices[$s] ?? $subpath['points']) + ($subpath['closed'] ? 1 : 0);
        }
        if ($total > self::MAX_MARKERS) {
            return [];
        }
        $list = [];
        foreach ($subpaths as $s => $subpath) {
            // The points at the same place as the one before merged, so that the segments around each have a length
            $unique = [];
            $map = [];
            foreach ($subpath['points'] as $i => $point) {
                if (!$unique || hypot($point[0] - $unique[\count($unique) - 1][0], $point[1] - $unique[\count($unique) - 1][1]) > 1.0E-9) {
                    $unique[] = $point;
                }
                $map[$i] = \count($unique) - 1;
            }
            $closed = $subpath['closed'];
            $n = \count($unique);
            if ($closed && $n > 1 && hypot($unique[0][0] - $unique[$n - 1][0], $unique[0][1] - $unique[$n - 1][1]) <= 1.0E-9) {
                array_pop($unique);
                --$n;
                $map = array_map(static fn (int $u) => $u === $n ? 0 : $u, $map);
            }
            $unit = static function (array $from, array $to): array {
                $length = hypot($to[0] - $from[0], $to[1] - $from[1]);

                return [($to[0] - $from[0]) / $length, ($to[1] - $from[1]) / $length];
            };
            foreach ([...$vertices[$s] ?? array_keys($subpath['points']), ...$closed ? [0] : []] as $i) {
                $u = $map[$i];
                $in = $u > 0 ? $unit($unique[$u - 1], $unique[$u]) : ($closed && $n > 1 ? $unit($unique[$n - 1], $unique[$u]) : null);
                $out = $u < $n - 1 ? $unit($unique[$u], $unique[$u + 1]) : ($closed && $n > 1 ? $unit($unique[$u], $unique[0]) : null);
                $list[] = [$subpath['points'][$i], $in, $out];
            }
        }
        $markers = [];
        $last = \count($list) - 1;
        foreach ($list as $k => [$at, $in, $out]) {
            $marker = $found[0 === $k ? 'start' : ($k === $last ? 'end' : 'mid')] ?? null;
            if (null === $marker) {
                continue;
            }
            // The bisector of the two directions, or the one there is
            [$dx, $dy] = null !== $in && null !== $out ? [$in[0] + $out[0], $in[1] + $out[1]] : $in ?? $out ?? [1.0, 0.0];
            if (abs($dx) < 1.0E-9 && abs($dy) < 1.0E-9) {
                [$dx, $dy] = $in ?? [1.0, 0.0];
            }
            $markers[] = [$marker, $at, rad2deg(atan2($dy, $dx)), 0 === $k];
        }

        return $markers;
    }

    /**
     * The transform of the content of a <marker> at a vertex: its refX and refY there, turned by its orient, as large as
     * its markerWidth and markerHeight in widths of the stroke (or user units), its viewBox fit into them; null when it
     * has no area.
     *
     * @param array{float, float}                             $at
     * @param array{float, float, float, float, float, float} $matrix
     * @param array{float, float, float, float}               $viewBox
     *
     * @return array{float, float, float, float, float, float}|null
     */
    public static function transform(\Dom\Element $marker, array $at, float $angle, bool $start, array $matrix, string $strokeWidth, array $viewBox): ?array
    {
        $diagonal = sqrt(($viewBox[2] ** 2 + $viewBox[3] ** 2) / 2);
        $units = 'userspaceonuse' === strtolower(trim($marker->getAttribute('markerUnits') ?? '')) ? 1.0 : SvgDocument::length($strokeWidth, $diagonal);
        $width = null !== ($w = $marker->getAttribute('markerWidth')) ? SvgDocument::length($w, $viewBox[2]) : 3.0;
        $height = null !== ($h = $marker->getAttribute('markerHeight')) ? SvgDocument::length($h, $viewBox[3]) : 3.0;
        if ($width <= 0 || $height <= 0 || $units <= 0) {
            return null;
        }
        $box = Geometry::numbers($marker->getAttribute('viewBox') ?? '');
        [$sx, $sy, $box] = 4 === \count($box) && $box[2] > 0 && $box[3] > 0 ? [$width / $box[2], $height / $box[3], $box] : [1.0, 1.0, [0.0, 0.0, $width, $height]];
        [$fit] = VectorShapes::aspectRatio($marker->getAttribute('preserveAspectRatio') ?? '');
        if ('none' !== $fit) {
            $sx = $sy = 'slice' === $fit ? max($sx, $sy) : min($sx, $sy);
        }
        $reference = static fn (?string $value, array $keywords, float $from, float $size): float => match (strtolower(trim($value ?? ''))) {
            $keywords[0] => $from,
            'center' => $from + $size / 2,
            $keywords[1] => $from + $size,
            default => SvgDocument::length($value, $size),
        };
        $refX = $reference($marker->getAttribute('refX'), ['left', 'right'], $box[0], $box[2]);
        $refY = $reference($marker->getAttribute('refY'), ['top', 'bottom'], $box[1], $box[3]);
        $orient = strtolower(trim($marker->getAttribute('orient') ?? ''));
        $rotation = match ($orient) {
            'auto' => $angle,
            'auto-start-reverse' => $start ? $angle + 180 : $angle,
            default => VectorShapes::angle($orient),
        };

        return Geometry::multiply($matrix, Geometry::transform(\sprintf('translate(%F %F) rotate(%F) scale(%F %F) translate(%F %F)', $at[0], $at[1], $rotation, $units * $sx, $units * $sy, -$refX, -$refY)));
    }
}
