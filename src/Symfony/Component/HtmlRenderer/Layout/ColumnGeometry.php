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

/** @internal */
final class ColumnGeometry
{
    /** @return array{int, float} */
    public static function resolve(float $room, ?int $count, ?float $width, float $gap): array
    {
        $room = max(0.0, $room);
        $gap = max(0.0, $gap);
        $fit = null !== $width && $width + $gap > 0 ? max(1, (int) floor(($room + $gap) / ($width + $gap))) : null;
        $count = max(1, min(100, $fit ?? $count ?? 1, $count ?? $fit ?? 1));

        return [$count, max(0.0, ($room - $gap * ($count - 1)) / $count)];
    }

    /**
     * Column placement operates on legal break positions in document units.
     * Optional continuous intervals permit breaks within blank fragmentable areas.
     *
     * A forced break is either a position or an end and resume pair: the margins around it stay in the columns on both sides.
     * The next column after an unforced break starts where $resume says, so the margins at the break can be truncated.
     * The height of a column is what $extent says, so content repeated at its edges counts.
     * The soft breaks, like those widows forbid, end an overflowing column that no other break fits, like Chrome.
     * A break that $orphaned says leaves too few lines of its run in its column is soft too; the last soft break that fits
     * moves up to where $widowed says.
     *
     * @param list<float>                                  $breaks
     * @param list<float|array{float, float}>              $forced
     * @param list<array{float, float}>                    $continuous Closed intervals permitting a break, with restricted regions removed by the caller
     * @param (\Closure(float): float)|null                $resume
     * @param (\Closure(float, float): float)|null         $extent
     * @param list<float>                                  $soft
     * @param (\Closure(float, float): bool)|null          $orphaned   Whether a break leaves too few lines of its run after the start of its column
     * @param (\Closure(float, float, float): ?float)|null $widowed    Where a break that leaves too few lines of its run after it moves up to, in a column of a height
     *
     * @return list<array{float, float}>
     */
    public static function partition(float $total, int $count, array $breaks, array $forced = [], ?float $fill = null, bool $overflow = false, array $continuous = [], ?\Closure $resume = null, ?\Closure $extent = null, float &$height = 0.0, array $soft = [], ?\Closure $orphaned = null, ?\Closure $widowed = null): array
    {
        $height = 0.0;
        if ($total <= 0) {
            return [];
        }
        sort($breaks, \SORT_NUMERIC);
        $forced = array_map(static fn (float|array $at): array => \is_array($at) ? $at : [$at, $at], $forced);
        usort($forced, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $resume ??= static fn (float $at): float => $at;
        $extent ??= static fn (float $from, float $to): float => $to - $from;
        sort($soft, \SORT_NUMERIC);
        $fallback = $soft ? array_merge($breaks, $soft) : $breaks;
        sort($fallback, \SORT_NUMERIC);
        $place = static function (float $height) use ($total, $count, $breaks, $forced, $overflow, $continuous, $resume, $extent, $soft, $fallback, $orphaned, $widowed): ?array {
            $parts = [];
            $from = 0.0;
            for ($column = 0; $from < $total - 1e-9; ++$column) {
                if (!$overflow && $column >= $count) {
                    return null;
                }
                $fits = static fn (float $to): bool => $extent($from, $to) <= $height + 1e-9;
                $limit = min($total, $from + $height);
                $end = $next = null;
                if ($overflow || $column < $count - 1) {
                    foreach ($forced as [$at, $after]) {
                        if ($at > $from + 1e-9 && $after > $from + 1e-9 && $at < $total && $fits($at)) {
                            $end = $at;
                            $next = $after;
                            break;
                        }
                    }
                }
                if (null === $end) {
                    if ($fits($total)) {
                        $end = $total;
                    } elseif ($overflow || $column < $count - 1) {
                        foreach ($breaks as $at) {
                            if ($at <= $from + 1e-9) {
                                continue;
                            }
                            if (!$fits($at)) {
                                break;
                            }
                            if (null === $orphaned || !$orphaned($from, $at)) {
                                $end = $at;
                            }
                        }
                        foreach ($continuous as [$start, $stop]) {
                            $at = min($limit, $stop);
                            if ($at > $from + 1e-9 && $at >= $start && $at <= $stop && (null === $end || $at > $end)) {
                                $end = $at;
                            }
                        }
                    }
                }
                if (null === $end && $overflow) {
                    // the last soft break that fits, or else the first break of any kind
                    foreach (null === $orphaned ? $soft : $fallback as $at) {
                        if ($at > $from + 1e-9) {
                            if (!$fits($at)) {
                                break;
                            }
                            $end = $at;
                        }
                    }
                    if (null !== $end && null !== $widowed) {
                        $end = $widowed($from, $end, $height) ?? $end;
                    }
                }
                if (null === $end && $overflow) {
                    foreach ($fallback as $at) {
                        if ($at > $from + 1e-9) {
                            $end = $at;
                            break;
                        }
                    }
                }
                if (null === $end) {
                    return null;
                }
                $parts[] = [$from, $end];
                $from = $end >= $total - 1e-9 ? $total : max($next ?? $resume($end), $from + 1e-9);
            }

            return $parts;
        };
        $low = max(0.0, $fill ?? $total / $count);
        if (null !== $parts = $place($low)) {
            $height = $low;

            return $parts;
        }
        $high = max($total, $low);
        // At the full content height, only forced breaks can divide the upper bound.
        $parts = [];
        $from = 0.0;
        foreach ($forced as [$at, $after]) {
            if ($from >= $total - 1e-9 || (!$overflow && \count($parts) >= $count - 1)) {
                break;
            }
            if ($at > $from + 1e-9 && $at < $total) {
                $parts[] = [$from, $at];
                $from = $after;
            }
        }
        if ($from < $total - 1e-9) {
            $parts[] = [$from, $total];
        }
        for ($step = 0; $step < 48; ++$step) {
            $middle = ($low + $high) / 2;
            if (null !== $candidate = $place($middle)) {
                $high = $middle;
                $parts = $candidate;
            } else {
                $low = $middle;
            }
        }
        $height = max(array_map(static fn (array $part): float => $extent(...$part), $parts));

        return $parts;
    }

    /**
     * The ends of the line boxes of a run of lines, from the tops and bottoms of their items and of their forced breaks.
     *
     * @param list<array{float, float}> $lines
     * @param list<array{float, float}> $breakLines
     * @param int                       $reads      Counts the line boxes the forced breaks are matched against
     *
     * @return list<float>
     */
    public static function lineEnds(array $lines, array $breakLines, int &$reads = 0): array
    {
        usort($lines, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
        // Line boxes do not overlap: an item starting above the end of the line before it is on that line, which ends
        // with the lowest of its items
        $boxes = [];
        foreach ($lines as [$lineTop, $lineEnd]) {
            if ($boxes && $lineTop < $boxes[\count($boxes) - 1][1] - 1e-6) {
                $boxes[\count($boxes) - 1][1] = max($boxes[\count($boxes) - 1][1], $lineEnd);
            } else {
                $boxes[] = [$lineTop, $lineEnd];
            }
        }
        // The box of a forced break ends the line across its middle, or stands for a line that holds nothing else: one
        // sweep over the breaks by their middle and the line boxes, which are sorted and do not overlap
        usort($breakLines, static fn (array $a, array $b): int => $a[0] + $a[1] <=> $b[0] + $b[1]);
        $next = 0;
        $alone = [];
        foreach ($breakLines as [$breakTop, $breakEnd]) {
            $middle = ($breakTop + $breakEnd) / 2;
            ++$reads;
            for (; isset($boxes[$next]) && $boxes[$next][1] < $middle; ++$next) {
                ++$reads;
            }
            if (isset($boxes[$next]) && $boxes[$next][0] <= $middle) {
                $boxes[$next][1] = max($boxes[$next][1], $breakEnd);
            } elseif ($alone && $alone[\count($alone) - 1][0] <= $middle && $middle <= $alone[\count($alone) - 1][1]) {
                $alone[\count($alone) - 1][1] = max($alone[\count($alone) - 1][1], $breakEnd);
            } else {
                $alone[] = [$breakTop, $breakEnd];
            }
        }
        array_push($boxes, ...$alone);
        $ends = array_values(array_unique(array_column($boxes, 1)));
        sort($ends, \SORT_NUMERIC);

        return $ends;
    }
}
