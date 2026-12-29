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

use Symfony\Component\HtmlRenderer\Font\FontStyle;

/**
 * @internal
 */
final class FlexGeometry
{
    /**
     * Sorts flex or grid items by their order property, keeping the document order of equal ones.
     *
     * @param list<Box> $boxes
     *
     * @return list<Box>
     */
    public static function ordered(array $boxes): array
    {
        usort($boxes, static fn (Box $first, Box $second): int => (int) ($first->style['order'] ?? 0) <=> (int) ($second->style['order'] ?? 0));

        return $boxes;
    }

    /**
     * Like Chrome, the percentage heights, minimum and maximum heights of the items of a flex or grid container of an
     * automatic height behave as auto while the container is sized: the items with one are copied without them, keyed
     * by their index.
     * Each item has one such copy in a pass, so that the placements of nested containers are shared.
     *
     * @param list<Box>             $boxes
     * @param array<string, string> $style
     *
     * @return array<int, Box>
     */
    public static function autoPercentageHeights(FormattingContextHostInterface $host, PlacementMemo $placements, array $boxes, array $style, ?float $definiteHeight): array
    {
        $copies = [];
        if (null !== $definiteHeight || 'horizontal-tb' !== ($style['writing-mode'] ?? 'horizontal-tb')) {
            return $copies;
        }
        foreach ($boxes as $index => $box) {
            if (!Box::isAbsolutelyPositioned($box->style) && (str_contains($box->style['height'] ?? '', '%') || str_contains($box->style['min-height'] ?? '', '%') || str_contains($box->style['max-height'] ?? '', '%'))) {
                // A percentage height is no automatic height, which stretches the item, unlike a percentage minimum or maximum
                $auto = ['height' => 'auto', 'min-height' => 'auto', 'max-height' => 'none', '-renderer-percentage-height' => '1'];
                $copies[$index] = $placements->autoHeight($box, static fn (): Box => $host->copiedBox($box, $box->with(array_filter($auto, static fn (string $property): bool => str_contains($box->style[str_starts_with($property, '-') ? 'height' : $property] ?? '', '%'), \ARRAY_FILTER_USE_KEY) + $box->style)));
            }
        }

        return $copies;
    }

    /**
     * The box to measure the intrinsic widths of an item stretched to a definite height: like Chrome, the percentage heights
     * in it resolve against that height. It is a copy of that height, one per height in a pass, when it holds any.
     */
    public static function stretchedMeasure(FormattingContextHostInterface $host, PlacementMemo $placements, Box $box, float $borderHeight, float $verticalChrome): Box
    {
        if (!$placements->percentageContent($box)) {
            return $box;
        }
        $height = max(0.0, LayoutUnits::includesChrome($box->style, 'height') ? $borderHeight : $borderHeight - $verticalChrome);

        return $placements->copy($box, 'stretched height '.$height, static fn (): Box => $host->copiedBox($box, $box->with(['height' => $height.'px'] + $box->style)));
    }

    /**
     * The gap between the columns, or the rows, of a flex or grid container.
     *
     * @param array<string, string> $style
     */
    public static function gap(LayoutUnits $units, array $style, bool $column, float $base, FontStyle $font, bool $vertical): float
    {
        $value = $style[$column ? 'column-gap' : 'row-gap'] ?? '0';

        return max(0.0, $units->length($value, $base, $font, $column ? 'column-gap' : 'row-gap', $vertical) ?? 0.0);
    }

    /**
     * The definite content height of a flex or grid container, if it has one.
     *
     * @param array<string, string> $style
     */
    public static function definiteHeight(LayoutUnits $units, array $style, float $height, FontStyle $font, float $verticalChrome, float $gutterBlock, ?float $usedContentHeight): ?float
    {
        if (null !== $usedContentHeight) {
            return $usedContentHeight;
        }
        $definiteHeight = $units->length($style['height'] ?? 'auto', $height, $font, 'height', true);

        return null === $definiteHeight ? null : max(0.0, $definiteHeight - ('border-box' === ($style['box-sizing'] ?? '') ? $verticalChrome : $gutterBlock));
    }

    /**
     * Outer sizes include margins and can be negative. The minimum preserves the content-box floor.
     *
     * @param list<array{basis: float, innerBasis?: float, minimum: float, maximum: ?float, grow: float, shrink: float}> $items
     *
     * @return list<float>
     */
    public static function resolve(array $items, float $room, float $gap): array
    {
        $room -= $gap * max(0, \count($items) - 1);
        $sizes = \array_map(static fn (array $item): float => max($item['minimum'], min($item['basis'], $item['maximum'] ?? \INF)), $items);
        $growing = array_sum($sizes) < $room;
        $remaining = [];
        $initialFree = $room;
        foreach ($items as $index => $item) {
            $flexible = ($growing ? $item['grow'] : $item['shrink']) > 0 && ($growing ? $item['basis'] <= $sizes[$index] : $item['basis'] >= $sizes[$index]);
            if ($flexible) {
                $remaining[] = $index;
            }
            $initialFree -= $flexible ? $item['basis'] : $sizes[$index];
        }
        while ($remaining) {
            foreach ($remaining as $index) {
                $sizes[$index] = $items[$index]['basis'];
            }
            $free = $room - array_sum($sizes);
            $weights = [];
            $factorSum = 0.0;
            foreach ($remaining as $index) {
                $factor = $items[$index][$growing ? 'grow' : 'shrink'];
                $factorSum += $factor;
                $weights[$index] = $growing ? $factor : $factor * ($items[$index]['innerBasis'] ?? $items[$index]['basis']);
            }
            $total = array_sum($weights);
            if ($total <= 0 || abs($free) < 1.0E-9) {
                break;
            }
            if ($factorSum < 1 && abs($initialFree * $factorSum) < abs($free)) {
                $free = $initialFree * $factorSum;
            }
            $frozen = [];
            foreach ($remaining as $index) {
                $share = $sizes[$index] + $free * ($weights[$index] / $total);
                $clamped = max($items[$index]['minimum'], min($share, $items[$index]['maximum'] ?? \INF));
                $sizes[$index] = $clamped;
                if ($share !== $clamped || 0.0 === $weights[$index]) {
                    $frozen[] = $index;
                }
            }
            if (!$frozen) {
                break;
            }
            $remaining = array_values(array_diff($remaining, $frozen));
        }

        return $sizes;
    }

    /**
     * @param list<array{bool, bool}> $autoMargins
     *
     * @return list<float>
     */
    public static function spaces(int $count, float $free, float $gap, string $justify, array $autoMargins = []): array
    {
        $spaces = array_fill(0, $count + 1, $gap);
        $spaces[0] = $spaces[$count] = 0.0;
        if ($count < 1) {
            return $spaces;
        }
        // Content larger than its container overflows it at the start too when centered or at the end, like Chrome
        if ($free < 0) {
            $spaces[0] = match ($justify) {
                'center' => $free / 2,
                'end', 'flex-end', 'right' => $free,
                default => 0.0,
            };
        }
        if ($free <= 0) {
            return $spaces;
        }
        $weights = array_fill(0, $count + 1, 0.0);
        foreach ($autoMargins as $index => [$before, $after]) {
            $weights[$index] += (int) $before;
            $weights[$index + 1] += (int) $after;
        }
        if (array_sum($weights) <= 0) {
            $weights = match ($justify) {
                'center' => [1.0, ...array_fill(0, $count - 1, 0.0), 1.0],
                'end', 'flex-end', 'right' => [1.0, ...array_fill(0, $count, 0.0)],
                'space-between' => $count < 2 ? $weights : [0.0, ...array_fill(0, $count - 1, 1.0), 0.0],
                'space-around' => [1.0, ...array_fill(0, $count - 1, 2.0), 1.0],
                'space-evenly' => array_fill(0, $count + 1, 1.0),
                default => $weights,
            };
        }
        $total = array_sum($weights);
        if ($total > 0) {
            foreach ($weights as $index => $weight) {
                $spaces[$index] += $free * $weight / $total;
            }
        }

        return $spaces;
    }

    /**
     * The spaces before, between and after flex items as Chrome places the items in layout units: each item at its
     * exact offset rounded to the nearest 1/64 pixel, halves up, after a first offset that justify-content truncates
     * (center, space-around and space-evenly divide the free space as LayoutUnits do). Item sizes are layout units.
     *
     * @param list<float> $spaces
     *
     * @return list<float>
     */
    public static function layoutUnitSpaces(array $spaces, bool $truncateFirst): array
    {
        $count = \count($spaces) - 1;
        if ($count < 1) {
            return $spaces;
        }
        $shift = $truncateFirst ? LayoutUnits::truncatedUnit($spaces[0]) - $spaces[0] : 0.0;
        $exact = $placed = 0.0;
        foreach ($spaces as $index => $space) {
            $exact += $space;
            if ($index < $count) {
                $at = LayoutUnits::roundedUnit($exact + $shift);
                $spaces[$index] = $at - $placed;
                $placed = $at;
            } else {
                $spaces[$index] = $exact - $placed;
            }
        }

        return $spaces;
    }
}
