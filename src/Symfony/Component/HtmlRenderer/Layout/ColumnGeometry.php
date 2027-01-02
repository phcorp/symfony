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
 *
 * @psalm-type FloatCut = \Closure(float, list<array{float, float}>|null): array{0: float, 1?: float, 2?: list<float>, 3?: list<array{0: float, 1: float, 2?: true}>, 4?: list<float>}
 */
final class ColumnGeometry
{
    /**
     * How many times at most the floats that the columns break are cut again at one height, see cutPlacement().
     */
    private const CUT_ROUNDS = 3;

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
     * A break that $orphaned says leaves too few lines of its run in its column is soft too; the last break that fits moves
     * up to where $widowed says. Like Chrome, an overflowing column ends at a trailing break, between the last content of a
     * box and its end borders and paddings, only when no other soft break fits, if its lines or last block start in it, nor
     * a break inside a box that avoids breaks inside it.
     * Like Chrome, which cuts a float that the columns break at the end of each column, apart from where the flow beside it
     * breaks, $cut tells the content at a height with the floats cut where the columns of that height end them.
     *
     * @param list<float>                                  $breaks
     * @param list<float|array{float, float}>              $forced
     * @param list<array{0: float, 1: float, 2?: true}>    $continuous Closed intervals permitting a break, with restricted regions removed by the caller, open at an end flagged as no break
     * @param (\Closure(float): float)|null                $resume
     * @param (\Closure(float, float): float)|null         $extent
     * @param list<float>                                  $soft
     * @param (\Closure(float, float): bool)|null          $orphaned   Whether a break leaves too few lines of its run after the start of its column
     * @param (\Closure(float, float, float): ?float)|null $widowed    Where a break that leaves too few lines of its run after it moves up to, in a column of a height
     * @param (\Closure(float, float): ?float)|null        $overflowed Where a column breaks the run of lines whose line that ends at a break overflows it
     * @param list<array{float, float}>                    $trailing   The soft breaks that leave the end borders and paddings of a box apart from its content, with where its last block starts, or INF for its lines
     * @param list<float>                                  $avoided    The breaks inside the boxes that avoid breaks inside them, which only an overflowing column that a trailing break would end takes
     * @param float                                        $ceiling    The height the columns get no taller than, past which the content overflows them
     * @param bool                                         $fits       Whether the columns hold the content below the ceiling
     * @param FloatCut|null                                $cut        The height that a float lacks to hold more in its column, and the end, breaks, blank intervals and soft breaks of the content with the floats cut where columns of a height end them, unless the cuts are those of the columns before; with no columns, those of the layout
     * @param list<float>                                  $pushed     The breaks before the first line of a box that floats pushed down, which a column takes only when that line does not fit
     *
     * @return list<array{float, float}>
     */
    public static function partition(float $total, int $count, array $breaks, array $forced = [], ?float $fill = null, bool $overflow = false, array $continuous = [], ?\Closure $resume = null, ?\Closure $extent = null, float &$height = 0.0, array $soft = [], ?\Closure $orphaned = null, ?\Closure $widowed = null, ?\Closure $overflowed = null, array $trailing = [], array $avoided = [], float $ceiling = \INF, bool &$fits = true, ?\Closure $cut = null, array $pushed = []): array
    {
        $height = 0.0;
        $fits = true;
        if ($total <= 0) {
            return [];
        }
        sort($breaks, \SORT_NUMERIC);
        $forced = \array_map(static fn (float|array $at): array => \is_array($at) ? $at : [$at, $at], $forced);
        usort($forced, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $resume ??= static fn (float $at): float => $at;
        $extent ??= static fn (float $from, float $to): float => $to - $from;
        sort($soft, \SORT_NUMERIC);
        $fallback = $soft ? array_merge($breaks, $soft) : $breaks;
        sort($fallback, \SORT_NUMERIC);
        $softs = array_flip(\array_map(static fn (float $at): string => \sprintf('%.17g', $at), $soft));
        $trailing = self::trailingBreaks($trailing, $soft);
        sort($avoided, \SORT_NUMERIC);
        $legal = null === $overflowed ? [] : array_flip(\array_map(static fn (float $at): string => \sprintf('%.17g', $at), $fallback));
        $pushed = array_flip(\array_map(static fn (float $at): string => \sprintf('%.17g', $at), $pushed));
        $place = static function (float $height, float &$shortage = \INF, bool $spill = false) use (&$total, $count, $forced, $overflow, &$continuous, $resume, $extent, &$soft, &$softs, &$legal, &$fallback, $orphaned, $widowed, $overflowed, $trailing, $avoided, $pushed): ?array {
            $parts = [];
            $from = 0.0;
            $shortage = \INF;
            // Like Chrome, the columns past the last that the content overflows are laid out too, to tell how much taller the
            // columns would have to be for one of them to hold more
            $spilled = false;
            for ($column = 0; $from < $total - 1e-9; ++$column) {
                $fits = static fn (float $to): bool => $extent($from, $to) <= $height + 1e-9;
                // like Chrome, a break before a first line that floats pushed down, when a break after that line fits
                $deferred = static function (float $at) use ($pushed, $fallback, $fits): bool {
                    $after = isset($pushed[\sprintf('%.17g', $at)]) ? self::nextBreak($fallback, $at) : null;

                    return null !== $after && $fits($after);
                };
                $limit = min($total, $from + $height);
                $end = $next = null;
                // Like Chrome, a forced break past the last column makes another one, which overflows the box in the inline direction
                $stop = $total;
                foreach ($forced as [$at, $after]) {
                    if ($at > $from + 1e-9 && $after > $from + 1e-9 && $at < $total) {
                        [$end, $next, $stop] = $fits($at) ? [$at, $after, $at] : [null, null, $at];
                        break;
                    }
                }
                if (!$overflow && $column >= $count - 1 && !$fits($stop)) {
                    $spilled = true;
                }
                if (null === $end) {
                    if ($fits($total)) {
                        $end = $total;
                    } elseif ($overflow || $spilled || $column < $count - 1) {
                        // what the rest lacks, when no break before its end does not fit
                        $shortage = min($shortage, $extent($from, $total) - $height);
                        foreach ($fallback as $at) {
                            if ($at <= $from + 1e-9) {
                                continue;
                            }
                            if (!$fits($at)) {
                                // what the first piece that does not fit lacks, and where the lines it ends make the column break
                                $shortage = min($shortage, $extent($from, $at) - $height);
                                if (null !== $overflowed && null !== $line = $overflowed($from, $at)) {
                                    $end = $line > $from + 1e-9 && isset($legal[\sprintf('%.17g', $line)]) && !$deferred($line) ? $line : $end;
                                }
                                break;
                            }
                            if (!isset($softs[\sprintf('%.17g', $at)]) && (null === $orphaned || !$orphaned($from, $at)) && !$deferred($at)) {
                                $end = $at;
                            }
                        }
                        foreach ($continuous as $interval) {
                            [$start, $stop] = $interval;
                            $at = min($limit, $stop);
                            // up to an end that is no break
                            if ($at > $from + 1e-9 && $at >= $start && ($at < $stop - 1e-9 || !isset($interval[2])) && (null === $end || $at > $end) && !$deferred($at)) {
                                $end = $at;
                            }
                            if ($at > $from + 1e-9 && $at >= $start && $at < $stop - 1e-9) {
                                $shortage = min($shortage, $extent($from, $stop) - $height);
                            }
                        }
                    }
                }
                if (null === $end && $overflow) {
                    // the last soft break that fits, a trailing one only when no other does, or else the first break of any kind
                    $last = null;
                    foreach (null === $orphaned ? $soft : $fallback as $at) {
                        if ($at > $from + 1e-9) {
                            if (!$fits($at)) {
                                break;
                            }
                            $from <= ($trailing[\sprintf('%.17g', $at)] ?? -\INF) + 1e-9 ? $last = $at : $end = $at;
                        }
                    }
                    // and, like Chrome, rather than a trailing break, the last that fits inside a box that avoids breaks
                    $avoid = null;
                    foreach (null === $end && null !== $last ? $avoided : [] as $at) {
                        if ($at > $from + 1e-9) {
                            if (!$fits($at)) {
                                break;
                            }
                            $avoid = $at;
                        }
                    }
                    $end ??= $avoid ?? $last;
                    if (null !== $end && $end !== $avoid && null !== $widowed) {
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
                if (null === $end && ($spilled || $spill)) {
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

            return $spilled && !$spill ? null : $parts;
        };
        if (null !== $cut) {
            $place = self::cutPlacement($place, $cut, $total, $breaks, $continuous, $soft, $softs, $legal, $fallback, null !== $overflowed);
        }
        // Like Chrome, the columns get taller by the least that one of them lacks to hold more, until they hold it all, or until
        // the ceiling, like the height at which a float that the flow pushes to the next column would fit in its own, past which
        // the caller lays the flow out again; past as many steps as a bisection would take, a bisection finds the least height
        // that holds it
        for ($step = 0, $at = max(0.0, $fill ?? $total / $count), $shortage = \INF;; ++$step, $at += $shortage) {
            if (null !== $parts = $place($at, $shortage)) {
                $height = $at;

                return $parts;
            }
            if ($step >= 47 && \INF !== $shortage && $at + $shortage <= $ceiling + 1e-9 && null !== $parts = $place($high = min($ceiling, max($total, $at + $shortage)))) {
                for ($low = $at; $high - $low > 1 / 64;) {
                    if (null !== $candidate = $place($middle = ($low + $high) / 2)) {
                        [$high, $parts] = [$middle, $candidate];
                    } else {
                        $low = $middle;
                    }
                }
                // the cuts of the floats, and so the end of the content, are those of the last height tried, which may not hold it
                if (null !== $cut) {
                    $parts = $place($high) ?? $parts;
                }
                $height = max(\array_map(static fn (array $part): float => $extent(...$part), $parts));

                return $parts;
            }
            // and, like Chrome, when no column would hold more however tall, they stay as they are
            if (\INF === $shortage || $at + $shortage > $ceiling + 1e-9 || $step >= 47) {
                $fits = \INF === $shortage || $at + $shortage <= $ceiling + 1e-9;
                $height = $fits ? $at : max($at, $ceiling);

                return $place($height, $shortage, true) ?? [];
            }
        }
    }

    /**
     * The placement of the columns at a height with the floats that the columns break cut where those columns end them,
     * which their cuts move: each cut moves the content after it, and so the columns, which move the cuts, a few times at
     * most, past which the floats stay as the layout cut them. The height that a float lacks to hold more in a column makes
     * the columns taller, like the height that the flow lacks.
     *
     * @param \Closure(float, float &$shortage=, bool=): ?list<array{float, float}> $place
     * @param FloatCut                                                              $cut
     * @param list<float>                                                           $breaks
     * @param list<array{0: float, 1: float, 2?: true}>                             $continuous
     * @param list<float>                                                           $soft
     * @param array<string, int>                                                    $softs
     * @param array<string, int>                                                    $legal
     * @param list<float>                                                           $fallback
     *
     * @return \Closure(float, float &$shortage=, bool=): ?list<array{float, float}>
     */
    private static function cutPlacement(\Closure $place, \Closure $cut, float &$total, array &$breaks, array &$continuous, array &$soft, array &$softs, array &$legal, array &$fallback, bool $lines): \Closure
    {
        $use = static function (array $inputs) use (&$total, &$breaks, &$continuous, &$soft, &$softs, &$legal, &$fallback, $lines): void {
            [, $total, $breaks, $continuous, $soft] = $inputs;
            sort($breaks, \SORT_NUMERIC);
            sort($soft, \SORT_NUMERIC);
            $fallback = $soft ? array_merge($breaks, $soft) : $breaks;
            sort($fallback, \SORT_NUMERIC);
            $softs = array_flip(\array_map(static fn (float $at): string => \sprintf('%.17g', $at), $soft));
            $legal = $lines ? array_flip(\array_map(static fn (float $at): string => \sprintf('%.17g', $at), $fallback)) : [];
        };

        return static function (float $height, float &$shortage = \INF, bool $spill = false) use ($place, $cut, $use): ?array {
            $use($cut($height, null));
            $need = \INF;
            for ($round = 0; $parts = $place($height, $shortage, true); ++$round) {
                $inputs = $cut($height, $parts);
                $need = min($need, $inputs[0]);
                if (!isset($inputs[1])) {
                    break;
                }
                if (self::CUT_ROUNDS === $round) {
                    $need = \INF;
                    $use($cut($height, null));
                    break;
                }
                $use($inputs);
            }
            $parts = $place($height, $shortage, $spill);
            $shortage = min($shortage, $need > $height + 1e-9 ? $need - $height : \INF);

            return $parts;
        };
    }

    /**
     * The first break of a sorted list past a position.
     *
     * @param list<float> $breaks
     */
    public static function nextBreak(array $breaks, float $at): ?float
    {
        for ([$low, $high] = [0, \count($breaks)]; $low < $high;) {
            $middle = ($low + $high) >> 1;
            $breaks[$middle] <= $at + 1e-9 ? $low = $middle + 1 : $high = $middle;
        }

        return $breaks[$low] ?? null;
    }

    /**
     * The trailing breaks by the soft breaks at their points, within the tolerance that tells the soft breaks from the others.
     *
     * @param list<array{float, float}> $trailing The points of the trailing breaks, with where the last block of their box starts
     * @param list<float>               $soft     The soft breaks, sorted
     *
     * @return array<string, float> Where the last block starts, by soft break
     */
    public static function trailingBreaks(array $trailing, array $soft): array
    {
        $starts = [];
        foreach ($trailing as [$at, $start]) {
            for ([$low, $high] = [0, \count($soft)]; $low < $high;) {
                $middle = ($low + $high) >> 1;
                $soft[$middle] < $at - 2e-9 ? $low = $middle + 1 : $high = $middle;
            }
            for (; isset($soft[$low]) && $soft[$low] <= $at + 2e-9; ++$low) {
                $starts[\sprintf('%.17g', $soft[$low])] = $start;
            }
        }

        return $starts;
    }

    /**
     * The height that Chrome first balances columns at: the runs of content between forced breaks share the columns that the
     * breaks leave, see stripsHeight().
     *
     * @param list<float|array{float, float}> $forced
     */
    public static function runsHeight(float $total, int $count, array $forced): float
    {
        $forced = \array_map(static fn (float|array $at): array => \is_array($at) ? $at : [$at, $at], $forced);
        usort($forced, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $runs = [];
        $from = 0.0;
        foreach ($forced as [$at, $after]) {
            if ($at > $from + 1e-9 && $at < $total - 1e-9) {
                $runs[] = $at - $from;
                $from = max($from, $after);
            }
        }
        $runs[] = max(0.0, $total - $from);

        return self::stripsHeight($runs, $count);
    }

    /**
     * The height that Chrome first balances columns at, from the heights of the strips that it lays the content out in when
     * only forced breaks break it: each next column goes to the strip whose columns are then the tallest, rounded up to a
     * layout unit.
     *
     * @param non-empty-list<float> $strips
     */
    public static function stripsHeight(array $strips, int $count): float
    {
        $runs = \array_map(static fn (float $length): array => [$length, 1], $strips);
        if (1 === \count($runs)) {
            return ceil($runs[0][0] / max(1, $count) * 64 - 1e-6) / 64;
        }
        // the runs by the height of their columns, the tallest first, in a heap that each column given takes a logarithm of
        $heap = new \SplPriorityQueue();
        foreach ($runs as $index => [$length]) {
            $heap->insert($index, [$length, -$index]);
        }
        for ($columns = \count($runs); $columns < $count; ++$columns) {
            $tallest = $heap->extract();
            ++$runs[$tallest][1];
            $heap->insert($tallest, [$runs[$tallest][0] / $runs[$tallest][1], -$tallest]);
        }
        $tallest = $heap->top();

        return ceil($runs[$tallest][0] / $runs[$tallest][1] * 64 - 1e-6) / 64;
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
