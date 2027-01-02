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

/**
 * @internal
 */
final class TableGeometry
{
    /**
     * The width Chrome gives an automatic table whose percentages add up to 100 beside other columns (kTableMaxInlineSize).
     */
    private const MAX_WIDTH = 1000000.0;

    /**
     * Moves the first header/footer within the first and last row slots, preserving other source positions.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, 'row'|'header'|'footer'|'both'|null> $roles
     *
     * @return list<TKey>|null Source keys in display order, or null when there is no header/footer
     */
    public static function groupOrder(array $roles): ?array
    {
        $header = $footer = $first = $last = null;
        foreach ($roles as $index => $role) {
            if (null === $role) {
                continue;
            }
            if (null === $header && \in_array($role, ['header', 'both'], true)) {
                $header = $index;
            } elseif (null === $footer && \in_array($role, ['footer', 'both'], true)) {
                $footer = $index;
            }
            $first ??= $index;
            $last = $index;
        }
        if (null === $header && null === $footer) {
            return null;
        }
        $ordered = [];
        foreach ($roles as $index => $role) {
            if ($index === $first && null !== $header) {
                $ordered[] = $header;
            }
            if ($index !== $header && $index !== $footer) {
                $ordered[] = $index;
            }
            if ($index === $last && null !== $footer) {
                $ordered[] = $footer;
            }
        }

        return $ordered;
    }

    /**
     * Specified columns keep their sizes; unspecified columns share the remaining space.
     *
     * @param array<int, float|int> $given
     *
     * @return list<float>
     */
    public static function fixedColumns(int $count, float $budget, array $given): array
    {
        $free = $count - \count($given);
        $left = max(0.0, $budget - array_sum($given));
        $total = array_sum($given);
        $widths = [];
        for ($column = 0; $column < $count; ++$column) {
            if (isset($given[$column])) {
                $widths[] = (float) $given[$column] + (0 === $free ? ($total > 0 ? $left * $given[$column] / $total : $left / $count) : 0.0);
            } else {
                $widths[] = $left / $free;
            }
        }

        return $widths;
    }

    /**
     * @param list<array{column: int, span: int, width: float, minimum: float, fixed?: bool, percent?: float}> $cells
     * @param bool                                                                                             $layoutUnits Whether the width of the table is shared out in Chrome's layout units of 1/64 pixel
     *
     * @return list<float>
     */
    public static function columns(array $cells, int $count, float $budget, float $gap, bool $stretch, array $specified = [], bool $layoutUnits = false): array
    {
        $widths = $floors = array_fill(0, $count, 0.0);
        $fixed = $fixedWidths = $percents = [];
        $spanning = [];
        foreach ($cells as $cell) {
            $column = $cell['column'];
            if (1 !== $cell['span']) {
                $spanning[] = $cell;
            } elseif ($cell['fixed'] ?? false) {
                // Like Chrome, the cells of fixed width set the preferred width of their column
                $fixedWidths[$column] = max($fixedWidths[$column] ?? 0.0, $cell['width']);
                $floors[$column] = max($floors[$column], $cell['minimum']);
                $fixed[$column] = true;
            } else {
                $widths[$column] = max($widths[$column], $cell['width']);
                $floors[$column] = max($floors[$column], $cell['minimum']);
                if (isset($cell['percent'])) {
                    $percents[$column] = max($percents[$column] ?? 0.0, $cell['percent']);
                }
            }
        }
        foreach ($fixedWidths as $column => $width) {
            $widths[$column] = max($width, $floors[$column]);
        }
        // Like Chrome, the percentages of the columns add up to 100 at most, in column order
        ksort($percents);
        $left = 100.0;
        foreach ($percents as $column => $percent) {
            $left -= $percents[$column] = max(0.0, min($percent, $left));
        }
        // Like Chrome, a spanning percentage gives what the percentages of the columns it spans leave of it to the others
        foreach ($spanning as $cell) {
            if (!isset($cell['percent'])) {
                continue;
            }
            $columns = range($cell['column'], $cell['column'] + $cell['span'] - 1);
            $open = array_diff($columns, array_keys($percents));
            $excess = min($cell['percent'] - array_sum(array_intersect_key($percents, array_flip($columns))), $left);
            if ($excess <= 0 || !$open) {
                continue;
            }
            $total = array_sum(array_intersect_key($widths, array_flip($open)));
            foreach ($open as $index) {
                $left -= $percents[$index] = $total > 0 ? $excess * $widths[$index] / $total : $excess / \count($open);
            }
        }
        // Like Chrome, narrower spans first, then from the start, each distributing its minimum and then its preferred width
        usort($spanning, static fn (array $a, array $b): int => [$a['span'], $a['column']] <=> [$b['span'], $b['column']]);
        foreach ($spanning as $cell) {
            $columns = range($cell['column'], $cell['column'] + $cell['span'] - 1);
            $inner = $gap * ($cell['span'] - 1);
            foreach (self::distribute($cell['minimum'] - $inner, $columns, $floors, $widths, array_diff_key($fixed, $percents), true, $percents) as $index => $size) {
                $floors[$index] = max($floors[$index], $size);
                $widths[$index] = max($widths[$index], $floors[$index]);
            }
            foreach (self::distribute($cell['width'] - $inner, $columns, $floors, $widths, array_diff_key($fixed, $percents), false, $percents) as $index => $size) {
                $widths[$index] = max($widths[$index], $size);
            }
        }

        $budget = max(0.0, $budget - $gap * max(0, $count - 1));
        if ($percents) {
            // Like Chrome, a table of an automatic width is wide enough for each percent column to have its preferred
            // width, and for the other columns to have theirs in what the percentages leave
            $target = array_sum($widths);
            $others = array_sum(array_diff_key($widths, $percents));
            $percentSum = array_sum($percents);
            if ($others > 0) {
                $target = max($target, $percentSum >= 100 ? self::MAX_WIDTH : $others * 100 / (100 - $percentSum));
            }
            foreach ($percents as $column => $percent) {
                if ($percent > 0 && $widths[$column] > 0) {
                    $target = max($target, $widths[$column] * 100 / $percent);
                }
            }

            return array_values(self::distribute($stretch ? $budget : min($budget, $target), range(0, $count - 1), $floors, $widths, array_diff_key($fixed, $percents), true, $percents, $layoutUnits));
        }
        $total = array_sum($widths);
        if ($total > $budget) {
            $widths = self::distribute($budget, range(0, $count - 1), $floors, $widths, $fixed, true, [], $layoutUnits);
        } elseif ($stretch && $total < $budget) {
            $extra = $budget - $total;
            $growing = array_diff_key($widths, \count($specified) < $count ? $specified : []);
            $total = array_sum($growing);
            $shares = [];
            foreach ($growing as $index => $value) {
                $shares[$index] = $total > 0 ? $extra * $value / $total : $extra / \count($growing);
            }
            foreach ($layoutUnits ? self::truncatedShares($shares) : $shares as $index => $share) {
                $widths[$index] += $share;
            }
        }

        return $widths;
    }

    /**
     * Distributes a width to columns like Chrome (CSS Tables 3 width distribution): up to their minimums, then percent
     * columns grow to their percentages of the width, then fixed columns to their preferred widths, then auto columns,
     * in proportion to what they grow by; beyond the preferred widths, auto columns grow in proportion to them, or else
     * fixed ones when $fixedGrow, or else percent ones in proportion to their percentages.
     *
     * @param list<int>         $columns
     * @param list<float|int>   $minimums
     * @param list<float|int>   $maximums
     * @param array<int, true>  $fixed
     * @param array<int, float> $percents    The percentages of the percent columns, which are not fixed
     * @param bool              $layoutUnits Whether each column grows by a whole number of Chrome's layout units of 1/64 pixel,
     *                                       truncated, the last one that grows taking what that leaves (LayoutUnit::MulDiv)
     *
     * @return array<int, float> The width of each column, keyed by column
     */
    public static function distribute(float $target, array $columns, array $minimums, array $maximums, array $fixed, bool $fixedGrow, array $percents = [], bool $layoutUnits = false): array
    {
        $minimum = $percentage = $specified = $maximum = $fixedIncrease = $autoIncrease = $fixedMaximum = $autoMaximum = $percentIncrease = $percentTotal = 0.0;
        $fixedCount = $autoCount = $percentCount = 0;
        $percentSizes = [];
        foreach ($columns as $index) {
            $min = (float) $minimums[$index];
            $max = max($min, (float) $maximums[$index]);
            $minimum += $min;
            if (isset($percents[$index])) {
                ++$percentCount;
                $percentSize = $target * $percents[$index] / 100;
                $max = $percentSizes[$index] = max($min, $layoutUnits ? LayoutUnits::truncatedUnit($percentSize) : $percentSize);
                $percentage += $max;
                $percentIncrease += $max - $min;
                $percentTotal += $percents[$index];
                $specified += $max;
                $maximum += $max;
                continue;
            }
            $percentage += $min;
            $maximum += $max;
            if (isset($fixed[$index])) {
                ++$fixedCount;
                $specified += $max;
                $fixedIncrease += $max - $min;
                $fixedMaximum += $max;
            } else {
                ++$autoCount;
                $specified += $min;
                $autoIncrease += $max - $min;
                $autoMaximum += $max;
            }
        }
        $sizes = [];
        foreach ($columns as $index) {
            $min = (float) $minimums[$index];
            if (isset($percentSizes[$index])) {
                $size = $percentSizes[$index];
                $sizes[$index] = match (true) {
                    $target <= $minimum => $min,
                    $target <= $percentage => $min + ($target - $minimum) * ($size - $min) / $percentIncrease,
                    $target <= $maximum || $autoCount > 0 || $fixedCount > 0 || !$fixedGrow => $size,
                    default => $size + ($percentTotal > 0 ? ($target - $maximum) * $percents[$index] / $percentTotal : ($target - $maximum) / $percentCount),
                };
                continue;
            }
            $max = max($min, (float) $maximums[$index]);
            $sizes[$index] = match (true) {
                $target <= $percentage => $min,
                $target <= $specified => isset($fixed[$index]) ? $min + ($fixedIncrease > 0 ? ($target - $percentage) * ($max - $min) / $fixedIncrease : ($target - $percentage) / $fixedCount) : $min,
                $target <= $maximum => isset($fixed[$index]) ? $max : $min + ($autoIncrease > 0 ? ($target - $specified) * ($max - $min) / $autoIncrease : ($target - $specified) / $autoCount),
                $autoCount > 0 => isset($fixed[$index]) ? $max : $max + ($autoMaximum > 0 ? ($target - $maximum) * $max / $autoMaximum : ($target - $maximum) / $autoCount),
                $fixedGrow => $max + ($fixedMaximum > 0 ? ($target - $maximum) * $max / $fixedMaximum : ($target - $maximum) / $fixedCount),
                default => $max,
            };
        }
        if (!$layoutUnits) {
            return $sizes;
        }
        // The columns that grow, from their minimums or, past the maximums, from those
        $growing = array_filter($columns, match (true) {
            $target <= $minimum => static fn (): bool => false,
            $target <= $percentage => static fn (int $index): bool => isset($percents[$index]),
            $target <= $specified => static fn (int $index): bool => isset($fixed[$index]) && !isset($percents[$index]),
            $target <= $maximum || $autoCount > 0 => static fn (int $index): bool => !isset($fixed[$index]) && !isset($percents[$index]),
            !$fixedGrow => static fn (): bool => false,
            $fixedCount > 0 => static fn (int $index): bool => isset($fixed[$index]) && !isset($percents[$index]),
            default => static fn (int $index): bool => isset($percents[$index]),
        });
        $shares = [];
        foreach ($growing as $index) {
            $base = $target <= $maximum ? (float) $minimums[$index] : ($percentSizes[$index] ?? max((float) $minimums[$index], (float) $maximums[$index]));
            $shares[$index] = $sizes[$index] - $base;
        }
        foreach (self::truncatedShares($shares) as $index => $share) {
            $sizes[$index] += $share - $shares[$index];
        }

        return $sizes;
    }

    /**
     * Shares of a length truncated to Chrome's layout units of 1/64 pixel, the last one taking what that leaves.
     *
     * @param array<int, float> $shares
     *
     * @return array<int, float>
     */
    private static function truncatedShares(array $shares): array
    {
        $left = array_sum($shares);
        $last = array_key_last($shares);
        foreach ($shares as $index => $share) {
            $left -= $shares[$index] = $index === $last ? $left : LayoutUnits::truncatedUnit($share);
        }

        return $shares;
    }

    /**
     * @param list<array{row: int, span: int, height: float}> $cells
     * @param array<int, true>|null                           $fixed The rows of a table with a height of their own, or of one
     *                                                               of their cells, which spreads what spanning cells need
     *
     * @return list<float>
     */
    public static function rows(array $cells, int $count, float $gap, ?array $fixed = null): array
    {
        $heights = array_fill(0, $count, 0.0);
        foreach ($cells as $cell) {
            if (1 === $cell['span']) {
                $heights[$cell['row']] = max($heights[$cell['row']], $cell['height']);
            }
        }

        return null === $fixed ? self::extendRows($heights, self::orderRowSpans($cells), $gap) : self::spreadRows($heights, self::orderRowSpans($cells), $gap, $fixed);
    }

    /**
     * Grow the rows of each ordered span by its remaining deficit, like Chrome's tables: in proportion to their heights, the
     * rows with some height and none of their own take it, else the rows with some height, else the last row.
     *
     * @param list<float>                                           $heights
     * @param array<int, array{row: int, span: int, height: float}> $cells   Ordered shortest spans first
     * @param array<int, true>                                      $fixed   The rows with a height of their own, or of one of their cells
     *
     * @return list<float>
     */
    public static function spreadRows(array $heights, array $cells, float $gap, array $fixed): array
    {
        foreach ($cells as $cell) {
            $rows = range($cell['row'], $cell['row'] + $cell['span'] - 1);
            $deficit = $cell['height'] - array_sum(\array_slice($heights, $cell['row'], $cell['span'])) - $gap * ($cell['span'] - 1);
            if ($deficit <= 0) {
                continue;
            }
            $filled = array_filter($rows, static fn (int $row): bool => $heights[$row] > 0);
            $takers = array_filter($filled, static fn (int $row): bool => !isset($fixed[$row])) ?: $filled ?: [$rows[\count($rows) - 1]];
            $sum = array_sum(\array_map(static fn (int $row): float => $heights[$row], $takers));
            $shares = [];
            foreach ($takers as $row) {
                $shares[$row] = $sum > 0 ? $deficit * $heights[$row] / $sum : $deficit;
            }
            foreach (self::truncatedShares($shares) as $row => $share) {
                $heights[$row] += $share;
            }
        }

        return $heights;
    }

    /**
     * Keep cell identities and equal-span order stable, including when heights are measured afterwards.
     *
     * @param array<int, array{row: int, span: int, height: int|float}> $cells
     *
     * @return array<int, array{row: int, span: int, height: int|float}>
     */
    public static function orderRowSpans(array $cells): array
    {
        uasort($cells, static fn (array $first, array $second): int => $first['span'] <=> $second['span']);

        return $cells;
    }

    /**
     * Grow the last occupied row of each ordered span by its remaining deficit.
     * The minimum applies to occupied geometry, without raising empty rows unless they grow.
     *
     * @param list<int|float>                                           $heights
     * @param array<int, array{row: int, span: int, height: int|float}> $cells   Ordered shortest spans first
     *
     * @return list<int|float>
     */
    public static function extendRows(array $heights, array $cells, float $gap = 0.0, float $minimum = 0.0): array
    {
        foreach ($cells as $cell) {
            $occupied = \array_slice($heights, $cell['row'], $cell['span']);
            if ($minimum > 0) {
                $occupied = \array_map(static fn (int|float $height): int|float => max($minimum, $height), $occupied);
            }
            $spanned = array_sum($occupied) + $gap * ($cell['span'] - 1);
            if ($cell['height'] > $spanned) {
                $last = $cell['row'] + $cell['span'] - 1;
                $heights[$last] = max($minimum, $heights[$last]) + ($cell['height'] - $spanned);
            }
        }

        return $heights;
    }

    /**
     * Rows grown by the extra height of their table, like Chrome's: each group of rows takes a share of it in proportion to
     * its height, and in a group the rows without a height of their own share it in proportion to theirs, or all of them
     * when none has.
     *
     * @param list<float>      $heights
     * @param list<int>        $groups  The number of rows of each group, in order
     * @param array<int, true> $fixed   The rows with a height of their own, or of one of their cells
     *
     * @return list<float>
     */
    public static function grow(array $heights, array $groups, array $fixed, float $extra): array
    {
        if ($extra <= 1e-9 || !$heights) {
            return $heights;
        }
        $ranges = [];
        $start = 0;
        foreach ($groups as $count) {
            if ($count > 0) {
                $ranges[] = range($start, $start + $count - 1);
            }
            $start += $count;
        }
        $total = array_sum($heights);
        foreach ($ranges as $rows) {
            $share = $total > 0 ? $extra * array_sum(\array_map(static fn (int $row): float => $heights[$row], $rows)) / $total : $extra / \count($ranges);
            $auto = array_values(array_filter($rows, static fn (int $row): bool => !isset($fixed[$row])));
            $takers = $auto ?: $rows;
            $sum = array_sum(\array_map(static fn (int $row): float => $heights[$row], $takers));
            foreach ($takers as $row) {
                $grown[$row] = $sum > 0 ? $share * $heights[$row] / $sum : $share / \count($takers);
            }
        }
        foreach ($grown ?? [] as $row => $amount) {
            $heights[$row] += $amount;
        }

        return $heights;
    }
}
