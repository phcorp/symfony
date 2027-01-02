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

use Symfony\Component\HtmlRenderer\Css\ColorScheme;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Geometry\Rect;

/**
 * @psalm-type FloatBreaks = array{list<array{list<float>, int, int, int}>, list<float>, list<array{0: float, 1: float, 2?: true}>, list<float>, list<array{float, float}>, Fragment, float, list<array{float, float}>, bool, list<array{float, float}>}
 * @psalm-type FloatEntry = array{float, float, \Dom\Element, FloatBreaks|null}
 * @psalm-type OverflowBox = array{float, float, \Dom\Element, FloatBreaks}
 * @psalm-type FloatSegment = array{0: float, 1: float, 2: float, 3?: true}
 *
 * @psalm-import-type FloatCut from ColumnGeometry
 *
 * @internal
 */
final class MulticolLayout
{
    private const FONT_PROPERTIES = ['font-family' => true, 'font-size' => true, 'font-weight' => true, 'font-style' => true, 'font-variant-caps' => true, 'font-variant-numeric' => true, 'font-variant-position' => true, 'line-height' => true];

    /**
     * How many times at least and at most the flow of a row of columns is laid out again with the floats it moves, see
     * adjustFloats(): each pass lays out the whole row and moves the floats at every end of a column, and a move that changes
     * those after it takes another pass, up to one for each end of a column. A pass that makes the columns taller, as Chrome
     * stretches them until what they hold fits, counts only toward the most.
     */
    private const FLOAT_PUSHES = [3, 10];
    /**
     * The times a pass breaks the content into columns again once the breaks that widows forbid change with where the
     * columns end, see widowedBreaks().
     */
    private const WIDOW_ROUNDS = 3;
    /** The column ends at which a pass lays the flow out again with the floats cut there, see widowedBreaks() */
    private const WIDOW_LAYOUTS = 2;

    public function __construct(private readonly LayoutUnits $units, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly string $preferredColorScheme, private readonly PlacementMemo $placements = new PlacementMemo())
    {
    }

    public function columnSpecification(array $style, float $width, FontStyle $font): ?array
    {
        $count = $style['column-count'] ?? 'auto';
        $columnWidth = $style['column-width'] ?? 'auto';
        $count = ctype_digit((string) $count) && (int) $count > 0 ? min(100, (int) $count) : null;
        $columnWidth = $this->units->length($columnWidth, $width, $font, 'column-width');
        $columnWidth = null !== $columnWidth && $columnWidth > 0 ? $columnWidth : null;
        if (null === $count && null === $columnWidth) {
            return null;
        }
        $gap = $style['column-gap'] ?? 'normal';
        $gap = 'normal' === $gap ? $font->size : ($this->units->length($gap, $width, $font, 'column-gap') ?? 0.0);
        [$count, $columnWidth] = ColumnGeometry::resolve($width, $count, $columnWidth, max(0.0, $gap));
        $columnWidth = $this->layoutMetrics?->constrainLength($columnWidth, 'column-width', false) ?? $columnWidth;

        return [$count, max(0.0, $columnWidth), max(0.0, $gap)];
    }

    /**
     * @param float $height        The height of the containing block of the multi-column box, which its own height resolves against
     * @param float $contentHeight The height the percentage heights of its content resolve against, as auto when $indefiniteHeight
     */
    public function columns(FormattingContextHostInterface $host, array $boxes, float $x, float $y, float $width, float $height, float $contentHeight, bool $indefiniteHeight, array $style, FontStyle $font, float $verticalChrome, array $specification, float $gutterBlock = 0.0): array
    {
        [$count, $columnWidth, $gap] = $specification;
        $children = [];
        $offset = 0.0;
        // A column box has the font of its container
        $columnStyle = ['display' => 'block'] + array_intersect_key($style, self::FONT_PROPERTIES);
        $segments = $this->columnSegments($host, $boxes);
        $lastSpanner = array_key_last(array_filter($segments, static fn (array $segment): bool => $segment[0]));
        foreach ($segments as $index => [$spans, $segment]) {
            if ($spans) {
                $fragment = $host->place(new Box(null, 'flow-root', [], $segment), $x, $y + $offset, $width, $contentHeight, $style, $indefiniteHeight, $width);
                array_push($children, ...$fragment->children);
                $offset += $fragment->bounds->height;
                continue;
            }
            $moves = $seen = $unmoved = $tried = $ahead = [];
            $undo = null;
            $kept = $credited = $cycled = false;
            // the columns that the floats were moved for, and whether the passes went on once more for the breaks that widows forbid
            [$widowColumns, $widowRetried] = [[], false];
            $retried = $aheadTrials = 0;
            $ceiling = \INF;
            $fits = true;
            $steady = 0;
            $estimate = 0.0;
            // Its lines are those of the multi-column box, whose orphans and widows they keep
            $layout = static fn (): Fragment => $host->place(new Box(null, 'flow-root', array_intersect_key($style, ['orphans' => true, 'widows' => true]), $segment), 0.0, 0.0, $columnWidth, $contentHeight, $style, $indefiniteHeight, $columnWidth);
            // Like Chrome, a float that does not fit in the rest of its column starts the next one: the flow is laid out again
            // with it pushed there, or with the floats that columns break made longer, a bounded number of times, after which
            // the floats that still do not fit are kept whole
            for ($layouts = 0;; ++$layouts) {
                // the layouts that a height tried and the one that went back to the moves before do not count as passes
                $pushes = $layouts - $retried;
                $fragment = $layout();
                $total = max($fragment->bounds->height, $this->columnFlowBottom($host, $fragment) - $fragment->bounds->y);
                $flowBreaks = [0.0, $total];
                $forced = $flowBlocked = $forbidden = $areas = $clones = $floats = $paragraphs = $trailing = $pushed = $overflows = [];
                $this->columnBreaks($fragment, $flowBreaks, $forced, $flowBlocked, $forbidden, $areas, $clones, $floats, $paragraphs, $trailing, $pushed, overflows: $overflows);
                $floats = self::unmovedFloats($floats, $unmoved);
                $flowBottom = array_reduce($fragment->children, fn (float $bottom, Fragment $child): float => max($bottom, $this->columnFlowBottom($host, $child)), 0.0) - $fragment->bounds->y;
                $flowAreas = $areas;
                $breaks = $flowBreaks;
                $blocked = $flowBlocked;
                $tallest = 0.0;
                $pieces = $goesOn = [];
                $floatsEnd = $autoFloatsEnd = 0.0;
                foreach ($floats as [$top, $bottom, $element, $inside]) {
                    // a float that no break cuts holds none at last, when it would start the next column
                    if (null === $inside) {
                        if ($kept) {
                            $blocked[] = [$top, $bottom, true];
                        }
                        $tallest = max($tallest, $bottom - $top);
                        continue;
                    }
                    // and one that columns break, between two of its breaks
                    [, $legal, $continuous] = $this->floatBreakPoints($inside);
                    [$own, $blank, $starts] = self::floatFlowBreaks($inside, $continuous, $moves[spl_object_id($element)][5] ?? [], $moves[spl_object_id($element)][2] ?? 0.0);
                    // with those of what overflows a box of a fixed height in it
                    foreach ($overflows[spl_object_id($element)] ?? [] as [, , , $held]) {
                        array_push($own, ...self::overflowFlowBreaks($this->floatBreakPoints($held)[1], [], $moves[spl_object_id($element)][5] ?? []));
                    }
                    array_push($breaks, ...$own);
                    array_push($areas, ...$blank);
                    array_push($goesOn, ...$starts);
                    // past its end, as the layout before broke it, unless those columns did not hold the content below their ceiling
                    $floatsEnd = $fits ? max([$floatsEnd, ...$own]) : $floatsEnd;
                    // and, in columns of a fixed height, past the flow as what a float as tall as what it holds overflows
                    $autoFloatsEnd = $fits && !$inside[8] ? max([$autoFloatsEnd, ...$own]) : $autoFloatsEnd;
                    $ranges = [...\array_map(static fn (float $break): array => [$break, $break], $legal), ...$continuous, [$bottom - ($moves[spl_object_id($element)][2] ?? 0.0), \INF]];
                    usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
                    $pieces[] = [$top, $ranges, $inside];
                }
                // Like Chrome, the columns before a spanner are balanced whatever column-fill says, and those of any row hold what
                // the rows above leave of the height
                $fill = 'auto' === ($style['column-fill'] ?? 'balance') && (null === $lastSpanner || $index > $lastSpanner) ? $this->units->length($style['height'] ?? $style['max-height'] ?? 'auto', $height, $font, 'height', true) : null;
                if (null !== $fill) {
                    $fill = max(0.0, $fill - ('border-box' === ($style['box-sizing'] ?? '') ? $verticalChrome : $gutterBlock) - $offset);
                    // Like Chrome, which fills each column before the next, a column ends where what a float that the columns break
                    // holds goes on in the next, as the layout before put it there, once passes that disagree where it goes on went
                    // round a cycle, rather than hold what the last of them put past that column lower in it
                    if ($cycled) {
                        array_push($forced, ...$goesOn);
                    }
                }
                // Like Chrome, balancing starts from the height that the runs between the forced breaks of the flow and of its floats
                // in the first layout take, and only makes the columns taller from there
                if (!$pushes) {
                    [$estimate, $after] = $this->firstHeight($host, $layout, $total, $count, $forced, $floats, $overflows);
                    // what a float holds after a forced break starts the next column, also when the flow ends in the first
                    $floatsEnd = null === $fill && $total <= $estimate + 1e-9 && $after > 0 ? $estimate + $after : $floatsEnd;
                }
                // Like Chrome, what a float that the columns break holds goes on in the columns after its breaks, also past the end
                // of the flow, which the columns then hold too
                [$total, $flowBottom] = [max($total, $floatsEnd), max($flowBottom, $floatsEnd)];
                /** @var \WeakMap<Fragment, array{list<float>, list<float>}> $reach */
                $reach = new \WeakMap();
                $this->columnIndex($host, $fragment, $fragment, $reach);
                // Like Chrome, which breaks a float apart from the flow beside it, the flow goes on past the margins at a break whatever
                // a float that the columns break holds there, which goes on at the start of the next column, see floatBreaks(), unless
                // what goes on is below that float, which then sets where
                $apart = $below = [];
                foreach ($floats as [$top, $bottom, , $inside]) {
                    if (null !== $inside) {
                        $apart[spl_object_id($inside[5])] = true;
                        // the highest top of the floats ending at each position
                        $below[$key = (string) round($bottom, 4)] = min($below[$key] ?? \INF, $top);
                    }
                }
                // what the floats cut at the ends of the columns move, see ColumnGeometry::partition()
                $resume = function (float $at) use ($host, $fragment, $reach, $apart, $below, &$total, $fill, &$floatsEnd, &$autoFloatsEnd): float {
                    $start = $apart ? $this->columnChildrenStart($host, $fragment, $at, 0.0, $fragment, $reach, $apart) : null;
                    if (null !== $start && ($below[(string) round($start, 4)] ?? \INF) > $at + 1e-9) {
                        return $start;
                    }

                    // and past the flow, what its floats hold goes on in the next balanced column
                    return $this->columnChildrenStart($host, $fragment, $at, 0.0, $fragment, $reach) ?? ((null === $fill ? $floatsEnd : $autoFloatsEnd) > $at + 1e-9 ? $at : $total);
                };
                // and that of a float after one of its breaks, see floatBreaks()
                $floatResume = fn (array $inside, float $at, bool $overflow = false): ?float => $this->floatContentStart($host, $inside, $at, $overflow, $reach);
                // the pieces of each such float, which go on after each of its breaks past the margins there, found only for a piece
                // that would be the tallest
                foreach ($pieces as [$at, $ranges, $inside]) {
                    $break = null;
                    foreach ($ranges as [$start, $end]) {
                        if (null !== $break && $start - $at > $tallest) {
                            $at = max($at, $floatResume($inside, $break) ?? $break);
                            $break = null;
                        }
                        $tallest = max($tallest, $start - $at);
                        $break = $start === $end ? $end : $break;
                        $at = max($at, $end);
                    }
                }
                $extent = static function (float $from, float $to) use (&$flowBottom, $clones): float {
                    $extent = min($to, $flowBottom) - $from;
                    foreach ($clones as [$top, $bottom, $before, $after]) {
                        if ($top < $from - 1e-9 && $bottom > $from + 1e-9) {
                            $extent += $before;
                        }
                        if ($top < $to - 1e-9 && $bottom > $to + 1e-9) {
                            $extent += $after;
                        }
                    }

                    return $extent;
                };
                $floatBlocked = $blocked;
                // Like Chrome, which tells the lines that a break leaves after it in their column laid out as if the column went on,
                // the breaks that widows forbid may change with where the columns end, which then break the content again
                [$flowForbidden, $widowBreaks, $widowRuns, $widowCut] = [$forbidden, $breaks, [], []];
                $widowKey = static fn (float $at): string => \sprintf('%.17g', $at);
                [$widowFill, $widowFits, $widowTotal, $widowBottom, $widowFloatsEnd, $widowAutoEnd] = [$fill, $fits, $total, $flowBottom, $floatsEnd, $autoFloatsEnd];
                [$widowBalanced, $widowFloor, $widowDeferred] = [null, 0.0, false];
                $widowParts = static fn (array $parts): string => json_encode(\array_map(static fn (array $part): array => [round($part[0], 4), round($part[1], 4)], $parts), \JSON_THROW_ON_ERROR);
                for ($widowRound = 0;; ++$widowRound) {
                    $limit = $this->units->length($style['height'] ?? $style['max-height'] ?? 'auto', $height, $font, 'height', true);
                    if (null !== $limit) {
                        $limit = max(0.0, $limit - ('border-box' === ($style['box-sizing'] ?? '') ? $verticalChrome : $gutterBlock) - $offset);
                        // Like Chrome, a box that avoids breaks inside it breaks when no column holds it
                        $blocked = array_values(array_filter($blocked, static fn (array $range): bool => !isset($range[2]) || $range[1] - $range[0] <= $limit + 1e-9));
                        $forbidden = self::heldWidows($forbidden, $paragraphs, $limit);
                    }
                    [$orphaned, $widowed, $overflowed] = self::lineRules($paragraphs, $widowCut);
                    $continuous = $this->columnBlankIntervals($areas, $blocked, $forbidden, $breaks);
                    // like Chrome, a break inside a box that avoids breaks, and nothing else, may still end a column before a trailing break
                    $avoiding = $trailing ? self::avoidedBreaks($breaks, $flowBlocked, \array_slice($floatBlocked, \count($flowBlocked))) : [];
                    [$breaks, $soft, $avoided] = self::legalBreaks($breaks, $blocked, $forced, $forbidden, $avoiding);
                    // whether the flow may break past a position and at most at another, whatever its floats hold, found once asked
                    $flowLegal = null;
                    $flowGoesOn = static function (float $at, float $end) use (&$flowLegal, $flowBreaks, $flowBlocked, $forced, $forbidden): bool {
                        if (null === $flowLegal) {
                            $flowLegal = self::legalBreaks($flowBreaks, $flowBlocked, $forced, $forbidden)[0];
                            sort($flowLegal);
                        }

                        return self::breaksWithin($flowLegal, $at, $end);
                    };
                    $cut = null === $fill ? $this->floatCuts($host, $fragment, $count, $floats, $moves, $floatResume, $flowBreaks, $flowAreas, $blocked, $forbidden, $forced, $fits, $total, $flowBottom, $floatsEnd, $autoFloatsEnd, $breaks, $continuous, $soft, $overflows) : null;
                    $balanced = $overflow = 0.0;
                    // Balancing makes the columns taller from where they start, like Chrome, which is at least as tall as the tallest float,
                    // or part of a float, that no break cuts
                    $least = max($tallest, $estimate, $widowFloor);
                    // The columns get no taller than their limit, past which the content overflows them
                    $parts = ColumnGeometry::partition($total, $count, $breaks, $forced, $fill ?? $least, false, $continuous, $resume, $extent, $balanced, soft: $soft, orphaned: $orphaned, widowed: $widowed, overflowed: $overflowed, trailing: $trailing, avoided: $avoided, ceiling: min(null === $fill ? $ceiling : \INF, null !== $limit && $limit > 0 ? $limit : \INF), fits: $fits, cut: $cut, pushed: $pushed);
                    if (null !== $cut) {
                        // the content with the floats cut where these columns end them, which the floats are moved by
                        $cut($balanced, null);
                        $cut($balanced, $parts);
                    }
                    if (null !== $limit && $limit > 0 && (!$fits && $balanced >= $limit - 1e-9 || array_any($parts, static fn (array $part): bool => $extent(...$part) > $limit + 1e-9))) {
                        // which overflow them as the layout cut them
                        if (null !== $cut) {
                            $cut($limit, null);
                        }
                        $parts = ColumnGeometry::partition($total, $count, $breaks, $forced, $limit, true, $continuous, $resume, $extent, soft: $soft, orphaned: $orphaned, widowed: $widowed, overflowed: $overflowed, trailing: $trailing, avoided: $avoided, pushed: $pushed);
                        // Like Chrome, columns that the content overflows are as tall as the height they are limited to
                        $fill = $overflow = $limit;
                        $fits = true;
                    }
                    $usedHeight = !$parts ? 0.0 : (null === $fill ? $balanced : max($overflow, ...\array_map(static fn (array $part): float => $extent(...$part), $parts)));
                    // A piece going on in the next column reaches the end of its column, which a height sets, and a max-height does not
                    $columnEnd = null !== $fill && 'auto' !== ($style['height'] ?? 'auto') ? $fill : $usedHeight;
                    $widowBalanced ??= $balanced;
                    // once the layouts told where the floats that cross the ends of these columns go on, as the floats moved elsewhere
                    // end the columns elsewhere
                    if ($widowRound >= self::WIDOW_ROUNDS || null === $widowed || !$floats || !array_all($floats, static fn (array $float): bool => ($moves[spl_object_id($float[2])][4] ?? false) || !array_any($parts, static fn (array $part): bool => $part[1] > $float[0] + 1e-9 && $part[1] < $float[1] - 1e-9))) {
                        break;
                    }
                    // the breaks that widows forbid where these columns end, or none: those of the flow
                    [$forbid, $allow] = $this->widowedBreaks($layout, $segment[0], $parts, $columnEnd, $paragraphs, $floats, $widowRuns) ?? [[], []];
                    // and those they allow where balanced columns would end at the height they start from, which the breaks that
                    // widows forbid in the flow may have made them taller than
                    if (null === $fill && $least < $columnEnd - 1e-9) {
                        array_push($allow, ...($this->widowedBreaks($layout, $segment[0], $parts, $least, $paragraphs, $floats, $widowRuns) ?? [[], []])[1]);
                    }
                    // columns that the breaks forbidden where others ended make taller, and where widows forbid none of them, are
                    // kept until the floats are moved for them, which may end them elsewhere
                    if (!$forbid && !$allow && $widowCut && !isset($widowColumns[$widowParts($parts)])) {
                        $widowDeferred = true;
                        break;
                    }
                    $next = array_values(array_diff_key(array_combine(\array_map($widowKey, [...$flowForbidden, ...$forbid]), [...$flowForbidden, ...$forbid]), array_flip(\array_map($widowKey, $allow))));
                    // compared with those of this round, which widows that no column holds did not forbid
                    if (null !== $limit) {
                        $next = self::heldWidows($next, $paragraphs, $limit);
                    }
                    if (array_combine(\array_map($widowKey, $next), $next) == array_combine(\array_map($widowKey, $forbidden), $forbidden)) {
                        break;
                    }
                    // like Chrome, which balances the columns taller while widows forbid their breaks, and no shorter once they do not
                    $widowFloor = $widowCut ? max($widowFloor, $balanced) : $widowFloor;
                    $forbidden = $next;
                    $widowCut = array_fill_keys(\array_map($widowKey, $forbid), false) + array_fill_keys(\array_map($widowKey, $allow), true);
                    [$breaks, $blocked] = [$widowBreaks, $floatBlocked];
                    [$fill, $fits, $total, $flowBottom, $floatsEnd, $autoFloatsEnd] = [$widowFill, $widowFits, $widowTotal, $widowBottom, $widowFloatsEnd, $widowAutoEnd];
                }
                $widowColumns[$widowParts($parts)] = true;
                // Like Chrome, which lays the content out again at each height that it tries, a pass that makes the columns taller than
                // the height it starts from first lays the flow out again with the floats moved where columns of that height put them,
                // and keeps those moves while columns of that height hold the content, and then while the passes make them no taller
                // than that pass did without them
                if (null !== $undo) {
                    // a layout that moved floats it did not have there yet tells where columns of that height put them, before any
                    // taller height is tried: a float that the flow passed moves to where it then starts the next column
                    $settled = array_all($moves, static fn (array $move): bool => $move[4]);
                    if (!$settled && $fits && $balanced > $undo[1] + 1e-6 && ($undo[3] ?? 0) < self::FLOAT_PUSHES[0]) {
                        $trialParts = ColumnGeometry::partition($total, $count, $breaks, $forced, $undo[1], false, $continuous, $resume, $extent, soft: $soft, orphaned: $orphaned, widowed: $widowed, overflowed: $overflowed, trailing: $trailing, avoided: $avoided, ceiling: $undo[1], cut: $cut, pushed: $pushed);
                        $cut($undo[1], null);
                        $cut($undo[1], $trialParts);
                        if ($this->adjustFloats($floats, $trialParts, $undo[1], $moves, true, $floatResume, $flowGoesOn, $ahead, overflows: $overflows)) {
                            $undo[3] = ($undo[3] ?? 0) + 1;
                            continue;
                        }
                    }
                    if (!$fits || $balanced > $undo[1] + 1e-6) {
                        [$moves, $movedFloats, $unmoved, $estimate, $steady, $fits, $ceiling, $pass] = $undo[0];
                        // the floats those moves pushed ahead of the flow stay where the flow has them
                        $ahead = array_fill_keys(array_keys($ahead), true);
                        $this->placements->restoreFloats($movedFloats);
                        $undo = null;
                        // the next layout is that pass again
                        $retried = $layouts + 1 - $pass;
                        continue;
                    }
                    if ($settled) {
                        $undo[1] = $undo[2];
                    }
                } elseif (null === $fill && null !== $cut && $fits && !$kept && $balanced > $least + 1e-6 && !isset($tried[$key = (string) round($least, 4)])) {
                    $tried[$key] = true;
                    $before = [$moves, $this->placements->movedFloats(), $unmoved, $estimate, $steady, $fits, $ceiling, $pushes];
                    $trialParts = ColumnGeometry::partition($total, $count, $breaks, $forced, $least, false, $continuous, $resume, $extent, soft: $soft, orphaned: $orphaned, widowed: $widowed, overflowed: $overflowed, trailing: $trailing, avoided: $avoided, ceiling: $least, cut: $cut, pushed: $pushed);
                    $cut($least, null);
                    $cut($least, $trialParts);
                    if ($this->adjustFloats($floats, $trialParts, $least, $moves, true, $floatResume, $flowGoesOn, $ahead, overflows: $overflows)) {
                        $undo = [$before, $least, $balanced];
                        continue;
                    }
                    $moves = $before[0];
                    $cut($balanced, null);
                    $cut($balanced, $parts);
                }
                // each height is tried once, and none that columns were balanced at, which the moves at that height made taller
                $tried[(string) round($balanced, 4)] = true;
                $steady += $pushes && $balanced <= $estimate + 1e-6 ? 1 : 0;
                $estimate = max($estimate, $widowBalanced);
                $pushLimit = min(self::FLOAT_PUSHES[1], max(self::FLOAT_PUSHES[0], $count - 1));
                // Passes that come back to the moves of an earlier one at the same estimate go round a cycle that no more pass
                // leaves: like the passes past the limit, the next keeps whole the floats that still do not fit (a taller estimate
                // balances the same moves at other heights, and only grows)
                $state = serialize([round($estimate, 4), \array_map(static fn (array $move): array => [$move[1], $move[2], $move[3], $move[5]], $moves)]);
                $cycle = isset($seen[$state]);
                $seen[$state] = true;
                $fitting = \INF;
                // what the passes are at before the floats pushed ahead of the flow in balanced columns, which are tried like the
                // height they start from, a bounded number of times
                $snapshot = null === $fill && null === $undo && $aheadTrials < self::FLOAT_PUSHES[0] ? [$moves, $this->placements->movedFloats(), $unmoved, $estimate, $steady, $fits, $ceiling, $pushes] : null;
                $aheadBefore = array_count_values(\array_map(\intval(...), $ahead));
                if ($kept || !$this->adjustFloats($floats, $parts, $columnEnd, $moves, $steady < $pushLimit && $pushes < self::FLOAT_PUSHES[1] && !$cycle, $floatResume, $flowGoesOn, $ahead, $fitting, $overflows)) {
                    // the columns that widows made taller go on with the floats moved for them, once
                    if ($fits && $widowDeferred && !$widowRetried) {
                        $widowRetried = true;
                        continue;
                    }
                    if ($fits) {
                        break;
                    }
                    // the columns reached the height at which a float the flow pushed would fit, and it still does not: they go on
                    $ceiling = \INF;
                    continue;
                }
                // Like Chrome, which tells how much more room a float that it pushes to the next column lacks in its own, the columns
                // get no taller than the height at which it would fit there before the flow is laid out again
                $ceiling = $fitting > $columnEnd + 1e-9 ? $fitting : \INF;
                $aheadAfter = array_count_values(\array_map(\intval(...), $ahead));
                if (null !== $snapshot && ($aheadAfter[0] ?? 0) > ($aheadBefore[0] ?? 0)) {
                    $undo = [$snapshot, $balanced, $balanced];
                    ++$aheadTrials;
                }
                // the two passes that a float pushed ahead of the flow took before a layout told that the flow did not go on beside it
                // count for none, once
                if (!$credited && ($aheadAfter[1] ?? 0) > ($aheadBefore[1] ?? 0)) {
                    $credited = true;
                    $steady = max(0, $steady - 2);
                }
                $kept = $steady >= $pushLimit || $pushes >= self::FLOAT_PUSHES[1] || $cycle;
                // past a cycle, the exclusions of the floats go on whole, as before: no pass of the cycle agrees where they go on
                if ($cycle) {
                    $cycled = true;
                    foreach ($moves as [$element, $push, $extent, $shorter]) {
                        $this->placements->moveFloat($element, $push, $extent, $shorter);
                    }
                }
            }
            $this->placements->releaseFloats(array_column($moves, 0));
            if (null !== $fill && $parts && $overflows) {
                $parts = $this->overflowColumns($floats, $overflows, $moves, $parts, $floatResume, $columnEnd);
            }
            /** @var \WeakMap<\Dom\Element, list<FloatSegment>> $segments */
            $segments = new \WeakMap();
            // how much lower than in the flow what a float holds goes at most, past the end of its float when that has a fixed height
            $behind = 0.0;
            foreach ($floats as [$top, $bottom, $element, $inside]) {
                $breaks = null === $inside ? null : $this->floatBreaks($inside, $top, $bottom - ($moves[spl_object_id($element)][2] ?? 0.0), $parts, $floatResume, $columnEnd);
                if (null !== $breaks) {
                    $segments[$element] = $breaks[0] && isset($overflows[spl_object_id($element)]) ? self::overflowSegments($breaks[0], $parts) : $breaks[0];
                    $behind = max([$behind, ...\array_map(static fn (array $segment): float => \INF === $segment[1] ? 0.0 : $segment[1], $breaks[0])]);
                }
                foreach ($overflows[spl_object_id($element)] ?? [] as [$boxTop, $boxBottom, $box, $held]) {
                    if ($cuts = $this->overflowCuts($held, $boxTop, $boxBottom, self::floatWindows($breaks[0] ?? null, $parts), $floatResume, $columnEnd)) {
                        $segments[$box] = $cuts;
                        $behind = max([$behind, ...\array_map(static fn (array $segment): float => \INF === $segment[1] ? 0.0 : $segment[1], $cuts)]);
                        // and a float that the columns do not cut goes on empty in those after, where what the box holds goes on
                        $segments[$element] = ($segments[$element] ?? []) ?: self::overflowSegments([[$parts[self::columnOf($parts, $top)][0], 0.0, -\INF]], $parts);
                    }
                }
            }
            foreach ($parts as $column => [$from, $to]) {
                $physicalColumn = 'rtl' === ($style['direction'] ?? 'ltr') ? $count - 1 - $column : $column;
                $pieces = $resumed = [];
                $shift = 0.0;
                // A piece that is never cut is in the column whose end follows where it is in the flow
                $floor = $column > 0 ? $parts[$column - 1][1] : -\INF;
                $ceil = $column < \count($parts) - 1 ? $to : \INF;
                [$first, $last] = self::columnWindow($reach, $fragment, min($from, $floor) - $behind, max($to, $ceil));
                for ($child = $first; $child <= $last; ++$child) {
                    if (null !== $piece = $this->columnFragment($host, $fragment->children[$child], $from, $to, $from + $columnEnd, $shift, 0 === $column, $floor, $ceil, 0.0, $fragment, $reach, $segments, null, $behind, $resumed)) {
                        $pieces[] = $host->translate($piece, $x + $physicalColumn * ($columnWidth + $gap), $y + $offset - $from);
                        $shift += $this->columnClonedChrome($host, $fragment->children[$child], $from, true, 0.0, $reach);
                    }
                }
                $children[] = new Fragment(null, new Rect($x + $physicalColumn * ($columnWidth + $gap), $y + $offset, $columnWidth, $usedHeight), $columnStyle, null, $pieces);
            }
            if (\count($parts) > 1 && $gap > 0 && null !== $rule = $this->columnRule($style, $width, $font)) {
                [$ruleWidth, $ruleStyle, $ruleColor] = $rule;
                for ($column = 1; $column < \count($parts); ++$column) {
                    $edge = 'rtl' === ($style['direction'] ?? 'ltr') ? $count - $column : $column;
                    $ruleX = $x + $edge * $columnWidth + ($edge - .5) * $gap - $ruleWidth / 2;
                    $children[] = new Fragment(null, new Rect($ruleX, $y + $offset, $ruleWidth, $usedHeight), ['border-left-width' => $ruleWidth.'px', 'border-left-style' => $ruleStyle, 'border-left-color' => $ruleColor]);
                }
            }
            $offset += $usedHeight;
        }

        return [$children, $offset];
    }

    /**
     * The height that Chrome first balances columns at, from the strips that it lays the content out in when only forced
     * breaks break it, see ColumnGeometry::stripsHeight(): those of the flow end a strip, while those of a float that the
     * columns break apart from the flow beside it end that float in its strip, beside which the flow goes on, and each piece
     * of the float after them goes on in a strip of its own, with what the flow has there.
     *
     * @param \Closure(): Fragment            $layout    The layout of the flow
     * @param list<float|array{float, float}> $forced    The forced breaks of the flow in its first layout
     * @param list<FloatEntry>                $floats
     * @param array<int, list<OverflowBox>>   $overflows What overflows the boxes of a fixed height in each float, by its object id, see columnBreaks()
     *
     * @return array{float, float} The height, and how tall the tallest strip after the first is
     */
    private function firstHeight(FormattingContextHostInterface $host, \Closure $layout, float $total, int $count, array $forced, array $floats, array $overflows = []): array
    {
        // like those of what overflows a box of a fixed height in a float, which start a strip too
        foreach ($overflows ? $floats : [] as $index => [, , $element, $inside]) {
            if (null !== $inside && isset($overflows[spl_object_id($element)])) {
                $inside[7] = array_merge($inside[7], ...\array_map(static fn (array $box): array => $box[3][7], $overflows[spl_object_id($element)]));
                usort($inside[7], static fn (array $a, array $b): int => $a[0] <=> $b[0]);
                $floats[$index][3] = $inside;
            }
        }
        $broken = array_values(array_filter($floats, static fn (array $float): bool => [] !== ($float[3][7] ?? [])));
        if (!$broken) {
            return [ColumnGeometry::runsHeight($total, $count, $forced), 0.0];
        }
        // the flow laid out again with each such float ending at its first forced break
        $cut = [];
        foreach ($broken as [, $bottom, $element, $inside]) {
            $this->placements->moveFloat($element, 0.0, $inside[7][0][0] - $bottom, 0.0);
            $cut[spl_object_id($element)] = true;
        }
        $fragment = $layout();
        $this->placements->releaseFloats(array_column($broken, 2));
        $length = max($fragment->bounds->height, $this->columnFlowBottom($host, $fragment, 0.0, $cut) - $fragment->bounds->y);
        $strips = $opened = [];
        $from = 0.0;
        if ($forced) {
            $forced = $breaks = $blocked = $forbidden = $areas = $clones = $probed = $paragraphs = $trailing = $pushed = [];
            $this->columnBreaks($fragment, $breaks, $forced, $blocked, $forbidden, $areas, $clones, $probed, $paragraphs, $trailing, $pushed);
            $forced = \array_map(static fn (float|array $at): array => \is_array($at) ? $at : [$at, $at], $forced);
            usort($forced, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            foreach ($forced as [$at, $after]) {
                if ($at > $from + 1e-9 && $at < $length - 1e-9) {
                    $strips[] = $at - $from;
                    $opened[] = $at;
                    $from = max($from, $after);
                }
            }
        }
        $strips[] = max(0.0, $length - $from);
        foreach ($broken as [$top, $bottom, $element, $inside]) {
            // the strip the float breaks in, the last that a forced break before it opens, after which each of its pieces takes the
            // next, up to its end or to the end of what it holds, which may overflow it, or a box of a fixed height in it
            $strip = \count(array_filter($opened, static fn (float $at): bool => $at < $top + 1e-9));
            $end = max($bottom, ...\array_slice($inside[1], 1), ...array_merge([], ...\array_map(static fn (array $box): array => $box[3][1], $overflows[spl_object_id($element)] ?? [])));
            foreach ($inside[7] as $piece => [, $after]) {
                $strips += array_fill(0, $strip + $piece + 2, 0.0);
                $strips[$strip + $piece + 1] = max($strips[$strip + $piece + 1], ($inside[7][$piece + 1][0] ?? $end) - $after);
            }
        }
        $strips = array_values($strips);

        return [ColumnGeometry::stripsHeight($strips, $count), max([0.0, ...\array_slice($strips, 1)])];
    }

    private function columnRule(array $style, float $width, FontStyle $font): ?array
    {
        $kind = $style['column-rule-style'] ?? 'none';
        $size = $style['column-rule-width'] ?? 'medium';
        $color = $style['column-rule-color'] ?? $style['color'] ?? 'black';
        $scheme = ColorScheme::used($style['color-scheme'] ?? 'normal', $this->preferredColorScheme);
        $alias = fn (string $value) => $this->units->colorAlias($value, $scheme);
        $size = $this->units->length(Length::LINE_WIDTHS[$size] ?? $size, $width, $font, 'column-rule-width') ?? 0.0;
        if (\in_array($kind, ['none', 'hidden'], true) || $size <= 0) {
            return null;
        }
        $color = 'currentcolor' === strtolower($color) ? ($style['color'] ?? 'black') : $color;
        $resolved = ColorValue::parse($color, $scheme, $alias);

        return [$size, $kind, \is_array($resolved) ? ColorValue::stringify($resolved) : 'black'];
    }

    /**
     * @param list<Box> $boxes
     *
     * @return list<array{bool, list<Box>}>
     */
    private function columnSegments(FormattingContextHostInterface $host, array $boxes, int $depth = 0): array
    {
        $segments = [];
        $run = [];
        foreach ($boxes as $box) {
            $inner = null;
            if ('all' === ($box->style['column-span'] ?? 'none')) {
                $inner = [[true, [$box]]];
            } elseif ($depth < 8 && 'block' === $box->display && $box->children && 'static' === ($box->style['position'] ?? 'static') && !isset($box->style['height']) && !isset($box->style['width']) && !$host->floatFormattingRoot($box, $box->style, $this->units->font($box->style, []), 0.0)) {
                $nested = $this->columnSegments($host, $box->children, $depth + 1);
                if (array_any($nested, static fn (array $part): bool => $part[0])) {
                    $pieces = array_keys(array_filter($nested, static fn (array $part): bool => !$part[0]));
                    $clone = 'clone' === strtolower($box->style['box-decoration-break'] ?? $box->style['-webkit-box-decoration-break'] ?? 'slice');
                    $inner = [];
                    foreach ($nested as $index => [$spans, $children]) {
                        if ($spans) {
                            $inner[] = [true, $children];
                            continue;
                        }
                        $style = $box->style;
                        foreach ([[$index !== $pieces[0], 'top'], [$index !== $pieces[\count($pieces) - 1], 'bottom']] as [$cut, $edge]) {
                            if ($cut) {
                                $style['margin-'.$edge] = '0';
                                if (!$clone) {
                                    $style['border-'.$edge.'-width'] = $style['padding-'.$edge] = '0';
                                }
                            }
                        }
                        $inner[] = [false, [$host->copiedBox($box, $box->with($style, $children))]];
                    }
                }
            }
            if (null === $inner) {
                $run[] = $box;
                continue;
            }
            if ($run) {
                $segments[] = [false, $run];
                $run = [];
            }
            array_push($segments, ...$inner);
        }
        if ($run) {
            $segments[] = [false, $run];
        }

        return $segments;
    }

    /**
     * @param array<int, true> $cut  The floats whose boxes end what they hold, by the object id of their element
     * @param array<int, true> $skip The floats left out, by the object id of their element
     */
    private function columnFlowBottom(FormattingContextHostInterface $host, Fragment $fragment, float $relative = 0.0, array $cut = [], array $skip = []): float
    {
        if (null !== $fragment->topLayer || $host->isPositioned($fragment) || null !== $fragment->node && isset($skip[spl_object_id($fragment->node)])) {
            return 0.0;
        }
        $relative += (float) ($fragment->style['-renderer-relative-y'] ?? 0.0);
        // The empty boxes of an empty line keep their vertical alignment below its top, outside the flow, and so do those
        // aligned with the top or bottom of a line, which they can reach past
        $display = self::display($fragment);
        $bottom = 'inline' === $display && null === $fragment->text && (0.0 === $fragment->bounds->height || !$fragment->children && 0.0 === $fragment->bounds->width && \in_array($fragment->style['vertical-align'] ?? 'baseline', ['top', 'bottom'], true)) ? -\INF : $fragment->bounds->y + $fragment->bounds->height - $relative;
        if (null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || \in_array($display ?? '', ['inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid'], true) || null !== $fragment->node && isset($cut[spl_object_id($fragment->node)])) {
            return $bottom;
        }
        foreach ($fragment->children as $child) {
            $bottom = max($bottom, $this->columnFlowBottom($host, $child, $relative, $cut, $skip));
        }

        return $bottom;
    }

    /**
     * The breaks that may end a column: none inside a box that avoids breaks, nor, by the same sweep, on the margins around a
     * forced break, and only soft ones at a point where no break may come.
     *
     * @param list<float>                               $breaks
     * @param list<array{0: float, 1: float, 2?: true}> $blocked
     * @param list<float|array{float, float}>           $forced
     * @param list<float>                               $forbidden
     * @param array<int, bool>                          $avoiding  The breaks inside a box that avoids breaks that may still end a column, by their index, see avoidedBreaks()
     *
     * @return array{list<float>, list<float>, list<float>} The breaks, the soft breaks, and those of $avoiding
     */
    private static function legalBreaks(array $breaks, array $blocked, array $forced, array $forbidden, array $avoiding = []): array
    {
        $inside = self::insideRanges($breaks, $blocked);
        $around = self::insideRanges($breaks, \array_map(static fn (array $pair): array => [min($pair) - 2e-9, max($pair) + 2e-9], array_values(array_filter($forced, \is_array(...)))));
        $near = self::insideRanges($breaks, \array_map(static fn (float $point): array => [$point - 2e-9, $point + 2e-9], $forbidden));
        $legal = $soft = $avoided = [];
        foreach ($breaks as $index => $at) {
            if ($inside[$index] || $around[$index]) {
                if (!$around[$index] && ($avoiding[$index] ?? false)) {
                    $avoided[] = $at;
                }
            } elseif ($near[$index]) {
                $soft[] = $at;
            } else {
                $legal[] = $at;
            }
        }

        return [$legal, $soft, $avoided];
    }

    /**
     * Like Chrome, which cuts a float that columns break at the end of each column, apart from the flow beside it, the content
     * with the floats that columns break cut where columns of a height end them, see ColumnGeometry::partition(): what follows
     * a float moves down by as much as these cuts make it longer than the layout did, and its breaks are those of its new cuts.
     * A float that does not fit keeps the cuts of the layout, which moves it, and one that the layout pushed is cut where these
     * columns place it, see placedFloatBreaks(). With no columns, the content is that of the layout again, and so are the ends
     * it sets.
     *
     * @param list<FloatEntry>                          $floats
     * @param array<int, array<int, mixed>>             $moves
     * @param list<float>                               $flowBreaks
     * @param list<array{float, float}>                 $flowAreas
     * @param list<array{0: float, 1: float, 2?: true}> $blocked
     * @param list<float>                               $forbidden
     * @param list<float|array{float, float}>           $forced
     * @param list<float>                               $breaks     The breaks of the layout, with $continuous and $soft
     * @param list<array{0: float, 1: float, 2?: true}> $continuous
     * @param list<float>                               $soft
     * @param array<int, list<OverflowBox>>             $overflows  See columnBreaks()
     *
     * @return FloatCut|null
     */
    private function floatCuts(FormattingContextHostInterface $host, Fragment $fragment, int $count, array $floats, array $moves, \Closure $floatResume, array $flowBreaks, array $flowAreas, array $blocked, array $forbidden, array $forced, bool $fits, float &$total, float &$flowBottom, float &$floatsEnd, float &$autoFloatsEnd, array $breaks, array $continuous, array $soft, array $overflows = []): ?\Closure
    {
        // the border box of each float, what it holds and its blank areas, which its cuts do not change
        $skip = $ends = $blanks = [];
        foreach ($floats as [, , $element, $inside]) {
            if (null !== $inside) {
                $skip[$id = spl_object_id($element)] = true;
                // what overflows a box of a fixed height in it ends at its own breaks, see overflowFlowBreaks()
                $boxes = array_fill_keys(\array_map(static fn (array $box): int => spl_object_id($box[2]), $overflows[$id] ?? []), true);
                $ends[$id] = [$this->columnFlowBottom($host, $inside[5], $inside[6], [$id => true]), array_reduce($inside[5]->children, fn (float $bottom, Fragment $child): float => max($bottom, $this->columnFlowBottom($host, $child, $inside[6], $boxes)), -\INF)];
                $blanks[$id] = $this->floatBreakPoints($inside)[2];
            }
        }
        if (!$skip) {
            return null;
        }
        $flowOnly = array_reduce($fragment->children, fn (float $bottom, Fragment $child): float => max($bottom, $this->columnFlowBottom($host, $child, 0.0, [], $skip)), 0.0) - $fragment->bounds->y;
        $base = [$total, $flowBottom, $floatsEnd, $autoFloatsEnd];
        $current = null;

        return function (float $height, ?array $parts) use ($fragment, $count, $floats, $moves, $floatResume, $flowBreaks, $flowAreas, $blocked, $forbidden, $forced, $fits, &$total, &$flowBottom, &$floatsEnd, &$autoFloatsEnd, $breaks, $continuous, $soft, $flowOnly, $ends, $blanks, $base, &$current, $overflows): array {
            if (null === $parts) {
                $current = null;
                [$total, $flowBottom, $floatsEnd, $autoFloatsEnd] = $base;

                return [\INF, $total, $breaks, $continuous, $soft];
            }
            $cuts = [];
            $need = \INF;
            // what overflows the last column stays in it
            $parts = \array_slice($parts, 0, $count);
            foreach ($floats as [$top, $bottom, $element, $inside]) {
                $move = $moves[spl_object_id($element)] ?? null;
                if (null !== $inside) {
                    $cut = !($move[1] ?? 0.0) ? $this->floatBreaks($inside, $top, $bottom - ($move[2] ?? 0.0), $parts, $floatResume, $height, $need) : $this->placedFloatBreaks($inside, $top, $bottom - ($move[2] ?? 0.0), $move[1] ?? 0.0, $parts, $floatResume, $height, $need);
                    $segments = null === $cut ? $move[5] ?? [] : $cut[0];
                    // and the breaks of what overflows its boxes of a fixed height, which the columns hold too
                    $cuts[spl_object_id($element)] = [$segments, null === $cut ? $move[2] ?? 0.0 : $cut[1], $this->overflowBreaks($overflows[spl_object_id($element)] ?? [], $segments, $parts, $floatResume, $height, $need)];
                }
            }
            if (null !== $current && $cuts == $current) {
                return [$need];
            }
            $current = $cuts;
            $cutBreaks = $flowBreaks;
            $areas = $flowAreas;
            $floatsEnd = $autoFloatsEnd = $end = 0.0;
            foreach ($floats as [, , $element, $inside]) {
                if (null === $inside) {
                    continue;
                }
                [$segments, $extent, $overflowing] = $cuts[$id = spl_object_id($element)];
                // its border box, longer by as much as these cuts make it rather than those of the layout, and what it holds, lower
                // by as much as they move its end
                $lowered = array_filter(array_column($segments, 1), static fn (float $lower): bool => \INF !== $lower);
                $end = max($end, $ends[$id][0] - $fragment->bounds->y + $extent - ($moves[$id][2] ?? 0.0), $ends[$id][1] - $fragment->bounds->y + ($lowered ? end($lowered) : 0.0));
                [$own, $blank] = self::floatFlowBreaks($inside, $blanks[$id], $segments, $extent);
                array_push($cutBreaks, ...$own);
                array_push($areas, ...$blank);
                $floatsEnd = $fits ? max([$floatsEnd, ...$own]) : $floatsEnd;
                $autoFloatsEnd = $fits && !$inside[8] ? max([$autoFloatsEnd, ...$own]) : $autoFloatsEnd;
                $end = max([$end, ...$overflowing]);
                array_push($cutBreaks, ...$overflowing);
            }
            $total = $flowBottom = max($flowOnly, $end, $floatsEnd);
            $cutContinuous = $this->columnBlankIntervals($areas, $blocked, $forbidden, $cutBreaks);
            [$cutBreaks, $cutSoft] = self::legalBreaks($cutBreaks, $blocked, $forced, $forbidden);

            return [$need, $total, $cutBreaks, $cutContinuous, $cutSoft];
        };
    }

    /**
     * Whether each break falls strictly inside one of the ranges: a long column flow has thousands of both, so one sweep
     * over them sorted finds the breaks instead of testing every range for every break.
     *
     * @param list<float>                               $breaks
     * @param list<array{0: float, 1: float, 2?: true}> $ranges
     *
     * @return array<int, bool> By the index of the break
     */
    private static function insideRanges(array $breaks, array $ranges): array
    {
        $bounds = \array_map(static fn (array $range): array => [$range[0] + 1e-9, $range[1] - 1e-9], $ranges);
        usort($bounds, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        asort($breaks);
        $inside = [];
        // The farthest end of the ranges that start before the break
        $reach = -\INF;
        $next = 0;
        foreach ($breaks as $index => $at) {
            for (; isset($bounds[$next]) && $bounds[$next][0] < $at; ++$next) {
                $reach = max($reach, $bounds[$next][1]);
            }
            $inside[$index] = $reach > $at;
        }

        return $inside;
    }

    /**
     * Whether each break is inside a box that avoids breaks inside it, and inside nothing that holds no break, like the
     * floats that no break cuts.
     *
     * @param list<float>                               $breaks
     * @param list<array{0: float, 1: float, 2?: true}> $blocked The ranges that boxes avoiding breaks inside them hold, with a flag, and those no break cuts
     * @param list<array{0: float, 1: float, 2?: true}> $held    More ranges that no break cuts
     *
     * @return array<int, bool>
     */
    private static function avoidedBreaks(array $breaks, array $blocked, array $held = []): array
    {
        $avoiding = self::insideRanges($breaks, array_values(array_filter($blocked, static fn (array $range): bool => isset($range[2]))));
        $holding = self::insideRanges($breaks, [...array_filter($blocked, static fn (array $range): bool => !isset($range[2])), ...$held]);
        foreach ($avoiding as $index => $inside) {
            $avoiding[$index] = $inside && !$holding[$index];
        }

        return $avoiding;
    }

    /**
     * @param list<array{float, float}>                 $areas
     * @param list<array{0: float, 1: float, 2?: true}> $blocked
     * @param list<float>                               $forbidden
     * @param list<float>                               $breaks    The breaks, after which a forbidden break leaves the next one
     *
     * @return list<array{0: float, 1: float, 2?: true}> With a flag when the end, which is a forbidden break, is no break
     */
    private function columnBlankIntervals(array $areas, array $blocked, array $forbidden, array $breaks): array
    {
        if (!$areas) {
            return [];
        }
        $events = [];
        foreach ([$areas, $blocked] as $kind => $ranges) {
            foreach ($ranges as [$from, $to]) {
                if ($to > $from) {
                    $events[] = [$from, $kind, 1];
                    $events[] = [$to, $kind, -1];
                }
            }
        }
        usort($events, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $depth = [0, 0];
        $last = null;
        $intervals = [];
        foreach ($events as [$at, $kind, $change]) {
            if (null !== $last && $at > $last && $depth[0] > 0 && 0 === $depth[1]) {
                $index = \count($intervals) - 1;
                if ($index >= 0 && $intervals[$index][1] === $last) {
                    $intervals[$index][1] = $at;
                } else {
                    $intervals[] = [$last, $at];
                }
            }
            $depth[$kind] += $change;
            $last = $at;
        }

        // Like Chrome, a column may end in a blank area up to a forbidden break, not at it, and not from there to the next
        // break, like inside the end borders and paddings that stay with the last content of a box
        sort($forbidden, \SORT_NUMERIC);
        $sorted = null;
        $point = 0;
        $past = -\INF;
        $allowed = [];
        foreach ($intervals as [$from, $to]) {
            $from = max($from, $past);
            while (isset($forbidden[$point]) && $forbidden[$point] < $from - 1e-9) {
                ++$point;
            }
            for (; isset($forbidden[$point]) && $forbidden[$point] <= $to + 1e-9; ++$point) {
                if ($forbidden[$point] > $from + 1e-9) {
                    $allowed[] = [$from, $forbidden[$point], true];
                }
                if (null === $sorted) {
                    $sorted = $breaks;
                    sort($sorted, \SORT_NUMERIC);
                }
                $from = max($from, ColumnGeometry::nextBreak($sorted, $forbidden[$point]) ?? \INF);
            }
            if ($to > $from + 1e-9) {
                $allowed[] = [$from, $to];
            }
            $past = $from;
        }

        return $allowed;
    }

    /**
     * @param list<float>                               $breaks
     * @param list<float|array{float, float}>           $forced
     * @param list<array{0: float, 1: float, 2?: true}> $blocked
     * @param list<float>                               $forbidden
     * @param list<array{float, float}>                 $areas
     * @param list<FloatEntry>                          $floats       The margin boxes of the floats of the flow, with the breaks inside one that columns break, see floatBreaks()
     * @param list<array{list<float>, int, int, int}>   $paragraphs   The line ends of each run of lines of the flow, with its orphans and widows
     * @param list<array{float, float}>                 $trailing     The forbidden breaks between the last content of a box and its end borders and paddings, with where its last block starts, see ColumnGeometry::partition()
     * @param list<float>                               $pushed       The breaks before the first line of a box that a float above pushed down, see ColumnGeometry::partition()
     * @param bool                                      $fragmentable Whether the fragment is in a flow that columns break, rather than in a box they keep whole
     * @param int|null                                  $float        The float the fragment is in, whose lines Chrome breaks apart from those of the flow: its index in $floats, or -1 for one whose lines are not counted
     * @param array<int, list<OverflowBox>>             $overflows    What overflows the boxes of a fixed height in each float that the columns break, by the object id of the float: the top and bottom of each box, the box and what it holds, which the columns break apart from the float, see overflowCuts()
     * @param bool                                      $overflowing  Whether the fragment is in such a box
     */
    private function columnBreaks(Fragment $fragment, array &$breaks, array &$forced, array &$blocked, array &$forbidden, array &$areas, array &$clones, array &$floats, array &$paragraphs, array &$trailing, array &$pushed, float $relative = 0.0, float $containingWidth = 0.0, bool $fragmentable = true, ?int $float = null, array &$overflows = [], bool $overflowing = false): void
    {
        $ownFloat = 'none' !== ($fragment->style['float'] ?? 'none');
        // the floats of a float break with it
        $outermost = $ownFloat && null === $float;
        $float = $ownFloat ? -1 : $float;
        $starts = [\count($breaks), \count($blocked), \count($forbidden), \count($areas), \count($forced), \count($trailing)];
        $parentRelative = $relative;
        $relative += (float) ($fragment->style['-renderer-relative-y'] ?? 0.0);
        $top = $fragment->bounds->y - $relative;
        $bottom = $top + $fragment->bounds->height;
        $breaks[] = $bottom;
        $style = $fragment->style;
        $display = self::display($fragment);
        if (($this->fixedHeight($style) || $this->minimumHeight($style)) && \in_array($display ?? '', ['block', 'flow-root', 'list-item'], true)) {
            // up to its end borders and paddings, past which no column ends when what it holds ends before them, see unbrokenEnd()
            $end = self::unbrokenEnd($style);
            $areas[] = [$top, $end > 0.0 && !array_any($fragment->children, static fn (Fragment $child): bool => $child->bounds->y + $child->bounds->height - $relative - (float) ($child->style['-renderer-relative-y'] ?? 0.0) > $bottom - $end + 1e-6) ? $bottom - $end : $bottom];
        }
        if ('clone' === strtolower($style['box-decoration-break'] ?? $style['-webkit-box-decoration-break'] ?? 'slice') && \in_array($display ?? '', ['block', 'flow-root', 'list-item'], true)) {
            $clones[] = [$top, $bottom, (float) ($style['border-top-width'] ?? 0) + (float) ($style['padding-top'] ?? 0), (float) ($style['border-bottom-width'] ?? 0) + (float) ($style['padding-bottom'] ?? 0)];
        }
        // A float that no break cuts, which the next column may take, holds none once kept whole, which the caller says
        if ($floating = $outermost && $fragmentable && self::pushable($fragment)) {
            $floats[] = [...self::marginBox($fragment, $top, $this->units->edges($style, 'margin', $containingWidth, $this->units->font($style, []))), $fragment->node, null];
            // one that is replaced or scrolls is never cut either: what it holds, like the alternative text of an image, has no break
            if (self::replacedOrScrolled($fragment)) {
                return;
            }
        } elseif ($outermost && $fragmentable && null === $fragment->pseudoElement && $fragment->node instanceof \Dom\Element) {
            // Like Chrome, the columns break a float apart from the flow beside it, at its own breaks, see floatBreaks()
            $floats[] = [...self::marginBox($fragment, $top, $this->units->edges($style, 'margin', $containingWidth, $this->units->font($style, []))), $fragment->node, [[], [], [], [], [], $fragment, $parentRelative, [], $this->fixedHeight($style), []]];
            $float = array_key_last($floats);
        }
        $blockedCount = \count($blocked);
        // A marker is on a line, which no column break cuts, like text, also when it is drawn as a shape
        if (null !== $fragment->text || null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || 'marker' === $fragment->pseudoElement || \in_array($display ?? '', ['flex', 'grid'], true) || self::atomicInline($fragment)) {
            // An atomic inline holds its line through its margin box: what overflows that line, like Chrome, a break may cut
            $range = self::atomicInline($fragment) && (isset($style['margin']) || isset($style['margin-top']) || isset($style['margin-bottom'])) ? self::marginBox($fragment, $top, $this->units->edges($style, 'margin', $containingWidth, $this->units->font($style, []))) : [$top, $bottom];
            // a float, like a box avoiding breaks, which it may still break when it is too tall for a column
            if (!$floating) {
                $blocked[] = 'none' !== ($style['float'] ?? 'none') && self::atomicInline($fragment) ? [...$range, true] : $range;
            }
            // and, monolithic, holds no break, nor do its replaced content and lines, nor what a scroll container clips, like the
            // lines that overflow it
            if (self::atomicInline($fragment) || null !== $fragment->scroll) {
                return;
            }
        } elseif (!$floating && \in_array($style['break-inside'] ?? 'auto', ['avoid', 'avoid-column'], true)) {
            // which it may still break when it is too tall for a column
            $blocked[] = [$top, $bottom, true];
        }
        // The floats of a box kept whole stay in it
        $fragmentable = $fragmentable && !$floating && $blockedCount === \count($blocked) && \in_array($display ?? 'inline', ['block', 'flow-root', 'list-item', 'inline'], true);
        // where the lines of what overflows a box of a fixed height in a float start in those of the float, see below
        $lineStart = !$overflowing && !$ownFloat && null !== $float && 0 <= $float && isset($floats[$float][3]) && $fragmentable && $this->overflowsFixedHeight($fragment, $display, $bottom, $relative) ? \count($floats[$float][3][0]) : null;
        $base = $fragment->getContentBox()->width;
        // Percentages of margins resolve against the content width of the containing block
        $width = self::container($fragment) ? $base : $containingWidth;
        if (\in_array($display ?? '', ['block', 'flow-root', 'list-item'], true)) {
            $lines = $breakLines = $runs = $inlines = [];
            // A float, an absolutely positioned box or one in the top layer is out of the flow of the lines
            $outOfFlow = static fn (Fragment $part): bool => 'none' !== ($part->style['float'] ?? 'none') || Box::isAbsolutelyPositioned($part->style) || null !== $part->topLayer;
            // Each item stands for the part of its line box it takes: the line-height box of a text, the margin box of an atomic
            // inline, and an empty inline box from the middle of its content area, which is its bounds, to their end
            $units = $this->units;
            $margins = static fn (Fragment $part): array => isset($part->style['margin']) || isset($part->style['margin-top']) || isset($part->style['margin-right']) || isset($part->style['margin-bottom']) || isset($part->style['margin-left']) ? $units->edges($part->style, 'margin', $base, $units->font($part->style, [])) : [0.0, 0.0, 0.0, 0.0];
            $collect = static function (Fragment $part, float $shift) use (&$collect, &$lines, &$breakLines, &$inlines, $outOfFlow, $margins, $units): void {
                $shift += (float) ($part->style['-renderer-relative-y'] ?? 0.0);
                $top = $part->bounds->y - $shift;
                // An atomic inline is on a line, which the lines inside it are not
                if (self::atomicInline($part)) {
                    $lines[] = self::marginBox($part, $top, $margins($part));

                    return;
                }
                // The parts of generated content carry the box that generates them, which is not an inline box for them
                if (null !== $part->node && null === $part->pseudoElement) {
                    $inlines[spl_object_id($part->node)] = true;
                }
                if (null !== $part->text) {
                    if (0.0 < $part->bounds->height) {
                        $lines[] = [$top, $top + $part->bounds->height];
                    }
                } elseif ('line-break' === ($part->style['display'] ?? null)) {
                    if (0.0 === $part->bounds->width) {
                        $breakLines[] = [$top, $top + $part->bounds->height];
                    }
                } elseif (!array_any($part->children, static fn (Fragment $child): bool => !$outOfFlow($child)) && (0.0 < $part->bounds->width || 0.0 !== ($inline = $margins($part))[1] || 0.0 !== $inline[3])) {
                    // Like Chrome, an empty inline box with inline padding, borders or margins is not an empty line, which ends with
                    // its box, or its line-height box around the middle of that box when its line-height is smaller
                    $middle = $top + $part->bounds->height / 2;
                    $lines[] = [$middle, min($top + $part->bounds->height, $middle + $units->font($part->style, [])->lineHeight / 2)];
                }
                foreach ($part->children as $child) {
                    if (!$outOfFlow($child)) {
                        $collect($child, $shift);
                    }
                }
            };
            // The lines between two block-level children are those of an anonymous block, whose orphans and widows they keep;
            // like Chrome, a block in an inline box is a line of them
            $shift = $parentRelative + (float) ($style['-renderer-relative-y'] ?? 0.0);
            foreach ($fragment->children as $child) {
                // An outside marker is beside the lines of its list item, not one of them
                if ($outOfFlow($child) || 'marker' === $child->pseudoElement && 'inside' !== ($child->style['list-style-position'] ?? $style['list-style-position'] ?? 'outside')) {
                    continue;
                }
                if (!\in_array($child->style['display'] ?? 'inline', ['block', 'flow-root', 'list-item', 'table', 'flex', 'grid'], true)) {
                    $collect($child, $shift);
                } elseif (null === $child->pseudoElement && null !== ($parent = $child->node?->parentNode) && isset($inlines[spl_object_id($parent)])) {
                    $top = $child->bounds->y - $shift - (float) ($child->style['-renderer-relative-y'] ?? 0.0);
                    $lines[] = [$top, $top + $child->bounds->height];
                } else {
                    $runs[] = [$lines, $breakLines];
                    $lines = $breakLines = [];
                }
            }
            $runs[] = [$lines, $breakLines];
            // The closure holds itself: release it without the cycle collector
            $collect = null;
            $orphans = max(1, (int) ($style['orphans'] ?? 2));
            foreach ($runs as $run => [$lines, $breakLines]) {
                $ends = ColumnGeometry::lineEnds($lines, $breakLines);
                // A break may come at the end of each line box, which the margin box of an atomic inline may take past its other items
                array_push($breaks, ...$ends);
                // and before a first line that a float above pushed down, below the top of its content, at the end of that float
                $first = 0 === $run && $lines ? min(array_column($lines, 0)) : null;
                if (null !== $first && $first > $top + (float) ($style['border-top-width'] ?? 0) + (float) ($style['padding-top'] ?? 0) + 1e-6 && array_any($floats, static fn (array $entry): bool => abs($entry[1] - $first) <= 1e-6)) {
                    $breaks[] = $pushed[] = $first;
                }
                // Like Chrome, a break leaves widows lines after it in the box, fewer when the box has not enough for both these
                // and orphans, and orphans lines before it in its column, which the caller tells
                $widows = max(1, min((int) ($style['widows'] ?? 2), \count($ends) - $orphans));
                foreach ($ends as $index => $end) {
                    if ($index < \count($ends) - 1 && \count($ends) - $index - 1 < $widows) {
                        $forbidden[] = $end;
                    }
                }
                // The lines of a float, which may end where those of the flow beside it do, leave the flow its own orphans and widows
                if (null === $float && \count($ends) > 1 && ($orphans > 1 || $widows > 1)) {
                    $paragraphs[] = [$ends, $orphans, $widows, (int) ($style['widows'] ?? 2)];
                } elseif (0 <= $float && \count($ends) > 1 && ($orphans > 1 || $widows > 1) && isset($floats[$float][3])) {
                    $entry = $floats[$float];
                    $entry[3][0][] = [$ends, $orphans, $widows, (int) ($style['widows'] ?? 2)];
                    $floats[$float] = $entry;
                }
            }
        }
        $margin = fn (Fragment $part, string $edge): float => max(0.0, $this->units->edges($part->style, 'margin', $width, $this->units->font($part->style, []))['top' === $edge ? 0 : 2]);
        $edges = static function (Fragment $part) use ($relative): array {
            $top = $part->bounds->y - $relative - (float) ($part->style['-renderer-relative-y'] ?? 0.0);

            return [$top, $top + $part->bounds->height];
        };
        if ($fragment->children && 0.0 < $end = (float) ($style['border-bottom-width'] ?? 0) + (float) ($style['padding-bottom'] ?? 0)) {
            // The end of a box stays with its last content, unless, like Chrome, the box goes on past it, and its margin: the
            // spacing below the rows of a table does not
            $ends = \array_map(static fn (Fragment $child): float => $edges($child)[1], $fragment->children);
            $last = max($ends);
            $child = $fragment->children[array_search($last, $ends, true)];
            if ($last + $margin($child, 'bottom') >= $bottom - $end - 1e-6 || \in_array($display ?? '', ['table', 'inline-table'], true)) {
                $forbidden[] = $last;
                // and, like Chrome, takes the break before them last in a column that its lines, or its last block, start in
                $trailing[] = [$last, \in_array($child->style['display'] ?? 'inline', ['block', 'flow-root', 'list-item', 'table', 'flex', 'grid'], true) ? $edges($child)[0] : \INF];
            }
        }
        // Margins around a forced break stay in the columns on both sides of it
        foreach ($fragment->children as $index => $child) {
            [$childTop, $childBottom] = $edges($child);
            if (\in_array($child->style['break-before'] ?? 'auto', ['column', 'always'], true)) {
                $previous = $fragment->children[$index - 1] ?? null;
                if (null === $previous) {
                    $forced[] = $childTop;
                } else {
                    $previousBottom = $edges($previous)[1];
                    $forced[] = [min($childTop, $previousBottom + $margin($previous, 'bottom')), max($previousBottom, $childTop - $margin($child, 'top'))];
                }
            }
            if (\in_array($child->style['break-after'] ?? 'auto', ['column', 'always'], true)) {
                $next = $fragment->children[$index + 1] ?? null;
                if (null === $next) {
                    $forced[] = $childBottom;
                } else {
                    $nextTop = $edges($next)[0];
                    $forced[] = [min($nextTop, $childBottom + $margin($child, 'bottom')), max($childBottom, $nextTop - $margin($next, 'top'))];
                }
            }
            $this->columnBreaks($child, $breaks, $forced, $blocked, $forbidden, $areas, $clones, $floats, $paragraphs, $trailing, $pushed, $relative, $width, $fragmentable, $float, $overflows, $overflowing || null !== $lineStart);
        }
        // Like Chrome, what overflows a box of a fixed height in a float that the columns break goes on at the ends of the
        // columns, at its own breaks, apart from what follows the box in the float, which follows its end, see overflowCuts()
        if (null !== $lineStart && $fragment->node instanceof \Dom\Element && null !== $held = $floats[$float][3]) {
            $inside = [\array_slice($held[0], $lineStart), array_splice($breaks, $starts[0]), array_splice($blocked, $starts[1]), array_splice($forbidden, $starts[2]), array_splice($areas, $starts[3]), $fragment, $parentRelative, self::ownForced($forced, $starts[4], $fragment, $edges, true), true, array_splice($trailing, $starts[5])];
            $held[0] = \array_slice($held[0], 0, $lineStart);
            $floats[$float][3] = $held;
            // its own end and area stay those of the float, which, like Chrome, breaks before the box rather than in it above the
            // first break of what it holds that leaves its orphans
            $breaks[] = $bottom;
            if (null !== $area = array_shift($inside[4])) {
                $areas[] = $area;
            }
            if (($first = min($bottom, $this->firstBreakPastOrphans($inside, $top))) > $top + 1e-6) {
                $blocked[] = [$top, $first, true];
            }
            $overflows[spl_object_id($floats[$float][2])][] = [$top, $bottom, $fragment->node, $inside];
        }
        // What a float that columns break holds restricts its own breaks, not those of the flow, which may still come where it
        // may break, see floatFlowBreaks()
        if (0 <= $float && $outermost && isset($floats[$float][3])) {
            $entry = $floats[$float];
            $entry[3] = [$entry[3][0], array_splice($breaks, $starts[0]), array_splice($blocked, $starts[1]), array_splice($forbidden, $starts[2]), array_splice($areas, $starts[3]), $fragment, $parentRelative, self::ownForced($forced, $starts[4], $fragment, $edges), $entry[3][8], array_splice($trailing, $starts[5])];
            $floats[$float] = $entry;
        }
    }

    /**
     * Whether a box may break apart from a float that the columns break because what it holds overflows its fixed height:
     * a block of the flow, not generated content.
     */
    private function overflowsFixedHeight(Fragment $fragment, ?string $display, float $bottom, float $relative): bool
    {
        return null === $fragment->pseudoElement && \in_array($display ?? '', ['block', 'flow-root', 'list-item'], true) && $this->fixedHeight($fragment->style)
            && array_any($fragment->children, static fn (Fragment $child): bool => $child->bounds->y + $child->bounds->height - $relative - (float) ($child->style['-renderer-relative-y'] ?? 0.0) > $bottom + 1e-6);
    }

    /**
     * Where the first break of what a box holds that leaves its orphans is, or a blank area that it may break anywhere in
     * starts, past its top.
     *
     * @param FloatBreaks $inside
     */
    private function firstBreakPastOrphans(array $inside, float $top): float
    {
        [, $legal, $continuous] = $this->floatBreakPoints($inside);
        $orphaned = self::lineRules($inside[0])[0];

        return min([array_find($legal, static fn (float $break): bool => $break > $top + 1e-6 && (null === $orphaned || !$orphaned($top, $break))) ?? \INF, ...array_column($continuous, 0)]);
    }

    /**
     * Like Chrome, the forced breaks inside a float that the columns break, or inside what overflows a box of a fixed height
     * in one, break what it holds, not the flow, at the end of what is before them, past which what follows goes on in the
     * next column with its margins; those before what it holds or after it break nothing, or, for such a box, the float.
     *
     * @param list<float|array{float, float}>         $forced The forced breaks, from which those after $start are taken
     * @param \Closure(Fragment): array{float, float} $edges
     *
     * @return list<array{float, float}>
     */
    private static function ownForced(array &$forced, int $start, Fragment $fragment, \Closure $edges, bool $keep = false): array
    {
        $own = [];
        $ends = $fragment->children ? \array_map($edges, $fragment->children) : [[\INF, -\INF]];
        [$first, $end] = [min(array_column($ends, 0)), max(array_column($ends, 1))];
        foreach (array_splice($forced, $start) as $at) {
            $break = \is_array($at) ? [min($at), $at[1]] : [$at, $at];
            if ($break[0] > $first + 1e-6 && $break[0] < $end - 1e-6) {
                $own[] = $break;
            } elseif ($keep) {
                $forced[] = $at;
            }
        }
        usort($own, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $own;
    }

    /**
     * Where the content after a position starts, past the margins that end at an unforced break.
     *
     * @param \WeakMap<Fragment, array{list<float>, list<float>}>|null $index
     * @param array<int, true>                                         $apart The floats that the columns break apart from the flow, by object id
     */
    private function columnContentStart(FormattingContextHostInterface $host, Fragment $fragment, float $at, float $relative = 0.0, ?Fragment $container = null, ?\WeakMap $index = null, array $apart = []): ?float
    {
        if (null !== $fragment->topLayer || $host->isPositioned($fragment) || isset($apart[spl_object_id($fragment)])) {
            return null;
        }
        $style = $fragment->style;
        // Where it is in the flow, which its relative offset does not move
        $relative += (float) ($style['-renderer-relative-y'] ?? 0.0);
        $top = $fragment->bounds->y - $relative;
        $bottom = $top + $fragment->bounds->height;
        // A float that starts past the break starts the next column with its margin box, unless it goes on apart from the flow
        if ($top > $at - 1e-9 && 'none' !== ($style['float'] ?? 'none') && null === $fragment->pseudoElement) {
            return max($at, self::marginBox($fragment, $top, $this->units->edges($style, 'margin', $container?->getContentBox()->width ?? 0.0, $this->units->font($style, [])))[0]);
        }
        // A marker starts its line, as text does, also when it is drawn as a shape
        $atomic = null !== $fragment->text || null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || 'marker' === $fragment->pseudoElement || \in_array(self::display($fragment) ?? '', ['flex', 'grid'], true) || self::atomicInline($fragment);
        // and an atomic inline starts it with its margin box, which a break before that line keeps whole, like Chrome
        if (self::atomicInline($fragment) && (isset($style['margin']) || isset($style['margin-top']) || isset($style['margin-bottom']))) {
            $start = self::marginBox($fragment, $top, $this->units->edges($style, 'margin', $container?->getContentBox()->width ?? 0.0, $this->units->font($style, [])))[0];
            $top = min($top, $start);
            $bottom = max($bottom, $start);
        }
        if ($bottom <= $at + 1e-9) {
            // Only visible overflow continues past the end of its box
            return $atomic ? null : $this->columnChildrenStart($host, $fragment, $at, $relative, self::container($fragment) ? $fragment : $container, $index, $apart);
        }
        // An empty inline box aligned with the top or bottom of its line starts no line: it can reach above its line
        if (!$fragment->children && !$atomic && 0.0 === $fragment->bounds->width && \in_array($style['vertical-align'] ?? 'baseline', ['top', 'bottom'], true)) {
            return null;
        }
        if (!$fragment->children || $atomic) {
            return max($top, $at);
        }
        if ($top >= $at - 1e-9 && (float) ($style['border-top-width'] ?? 0) + (float) ($style['padding-top'] ?? 0) > 0) {
            return $top;
        }
        $start = $this->columnChildrenStart($host, $fragment, $at, $relative, self::container($fragment) ? $fragment : $container, $index, $apart);
        if (null !== $start || $top >= $at - 1e-9) {
            return $start ?? $top;
        }

        return (float) ($style['border-bottom-width'] ?? 0) + (float) ($style['padding-bottom'] ?? 0) > 0 || $this->fixedHeight($style) ? $at : null;
    }

    /**
     * Where what a float holds goes on after one of its breaks, or what overflows it after its end: like its breaks, see
     * unmovedFloats(), its box goes on to where it ends in the first layout, not to where the length its moves give it ends.
     *
     * @param FloatBreaks                                              $inside
     * @param \WeakMap<Fragment, array{list<float>, list<float>}>|null $index
     */
    private function floatContentStart(FormattingContextHostInterface $host, array $inside, float $at, bool $overflow, ?\WeakMap $index): ?float
    {
        $float = $inside[5];
        $start = $this->columnChildrenStart($host, $float, $at, $inside[6] + (float) ($float->style['-renderer-relative-y'] ?? 0.0), $float, $index);
        if (null !== $start || $overflow || $at >= $inside[1][0] - 1e-9) {
            return $start;
        }

        return $inside[8] || (float) ($float->style['border-bottom-width'] ?? 0) + (float) ($float->style['padding-bottom'] ?? 0) > 0 ? $at : null;
    }

    /**
     * Where the children of a box start in the flow after a break: those before it and their content end above it, and the
     * content of a child starts below where it reaches, so that a column reads the children near its start only.
     *
     * @param \WeakMap<Fragment, array{list<float>, list<float>}>|null $index
     * @param array<int, true>                                         $apart See columnContentStart()
     */
    private function columnChildrenStart(FormattingContextHostInterface $host, Fragment $fragment, float $at, float $relative, ?Fragment $container, ?\WeakMap $index, array $apart = []): ?float
    {
        [$first, $last, $lows] = self::columnWindow($index, $fragment, $at + $relative, \INF);
        $start = null;
        for ($child = $first; $child <= $last && (null === $start || null === $lows || $lows[$child] - $relative <= $start + 1e-3); ++$child) {
            if (null !== $part = $this->columnContentStart($host, $fragment->children[$child], $at, $relative, $container, $index, $apart)) {
                $start = null === $start ? $part : min($start, $part);
            }
        }

        return $start;
    }

    /**
     * The children of a box that may reach a range of the flow, where the children are without the relative offsets of their
     * ancestors: those after the last that reaches its start and before the first that starts past its end.
     *
     * @param \WeakMap<Fragment, array{list<float>, list<float>}>|null $index
     *
     * @return array{int, int, list<float>|null} The first and last child, and the start of the nearest child after each
     */
    private static function columnWindow(?\WeakMap $index, Fragment $fragment, float $from, float $to): array
    {
        $count = \count($fragment->children);
        if (null === $entry = null === $index ? null : $index[$fragment] ?? null) {
            return [0, $count - 1, null];
        }
        [$highs, $lows] = $entry;
        // a margin around the range, past the tolerances of the comparisons that place what is in it
        [$from, $to] = [$from - 1e-2, $to + 1e-2];
        for ([$low, $high] = [0, $count]; $low < $high;) {
            $middle = ($low + $high) >> 1;
            $highs[$middle] < $from ? $low = $middle + 1 : $high = $middle;
        }
        $first = $low;
        for ($high = $count; $low < $high;) {
            $middle = ($low + $high) >> 1;
            $lows[$middle] <= $to ? $low = $middle + 1 : $high = $middle;
        }

        return [$first, $low - 1, $lows];
    }

    /**
     * Indexes where each box and what it holds reach in the flow, which relative offsets do not move: for the children of
     * each box, the farthest end of those up to each and the nearest start of those from each. A long flow has thousands of
     * boxes and as many columns when they overflow its height: each column reads those near it rather than all of them.
     *
     * @param \WeakMap<Fragment, array{list<float>, list<float>}> $index
     *
     * @return array{float, float} Where the children reach, without the relative offset of the box
     */
    private function columnIndex(FormattingContextHostInterface $host, Fragment $parent, ?Fragment $container, \WeakMap $index): array
    {
        $lows = $highs = [];
        foreach ($parent->children as $child) {
            if (null !== $child->topLayer || $host->isPositioned($child)) {
                $lows[] = $highs[] = $child->bounds->y;
                continue;
            }
            $style = $child->style;
            $own = (float) ($style['-renderer-relative-y'] ?? 0.0);
            $low = $child->bounds->y - $own;
            $high = $low + $child->bounds->height;
            if (self::atomicInline($child) && (isset($style['margin']) || isset($style['margin-top']) || isset($style['margin-bottom']))) {
                [$start, $end] = self::marginBox($child, $low, $this->units->edges($style, 'margin', $container?->getContentBox()->width ?? 0.0, $this->units->font($style, [])));
                [$low, $high] = [min($low, $start), max($high, $end)];
            }
            if ($child->children) {
                [$start, $end] = $this->columnIndex($host, $child, self::container($child) ? $child : $container, $index);
                [$low, $high] = [min($low, $start - $own), max($high, $end - $own)];
            }
            $lows[] = $low;
            $highs[] = $high;
        }
        if (!$lows) {
            return [\INF, -\INF];
        }
        $reach = [min($lows), max($highs)];
        for ($child = 1, $count = \count($highs); $child < $count; ++$child) {
            $highs[$child] = max($highs[$child], $highs[$child - 1]);
            $lows[$count - 1 - $child] = min($lows[$count - 1 - $child], $lows[$count - $child]);
        }
        $index[$parent] = [array_values($highs), array_values($lows)];

        return $reach;
    }

    /**
     * The borders and paddings that cloned boxes repeat on one side of a break.
     *
     * @param \WeakMap<Fragment, array{list<float>, list<float>}>|null $index
     */
    private function columnClonedChrome(FormattingContextHostInterface $host, Fragment $fragment, float $at, bool $before, float $relative = 0.0, ?\WeakMap $index = null): float
    {
        // where the box is in the flow, which its relative offset does not move
        $relative += (float) ($fragment->style['-renderer-relative-y'] ?? 0.0);
        $top = $fragment->bounds->y - $relative;
        if ($top >= $at - 1e-9 || $top + $fragment->bounds->height <= $at + 1e-9 || null !== $fragment->topLayer || $host->isPositioned($fragment)) {
            return 0.0;
        }
        $chrome = 0.0;
        $style = $fragment->style;
        if ('clone' === strtolower($style['box-decoration-break'] ?? $style['-webkit-box-decoration-break'] ?? 'slice') && \in_array(self::display($fragment) ?? '', ['block', 'flow-root', 'list-item'], true)) {
            $edge = $before ? 'top' : 'bottom';
            $chrome = (float) ($style['border-'.$edge.'-width'] ?? 0) + (float) ($style['padding-'.$edge] ?? 0);
        }
        [$first, $last] = self::columnWindow($index, $fragment, $at + $relative, $at + $relative);
        foreach (\array_slice($fragment->children, $first, $last - $first + 1) as $child) {
            $chrome += $this->columnClonedChrome($host, $child, $at, $before, $relative, $index);
        }

        return $chrome;
    }

    /**
     * Like Chrome, which tells how many lines a break leaves after it by laying the rest of their run out as if the column went
     * on past its end, beside the pieces that the floats in it have there, which end with the column, rather than beside what
     * they hold in the next column: the line ends of the runs with widows whose lines are beside a float that widows forbid then
     * and the flow does not, and those that the flow forbids and widows then do not, in each column but the last, or null when
     * none differs. Each column end lays the flow out once more, with the floats cut there, once per moves of the floats, for
     * a bounded number of column ends a pass.
     *
     * @param list<array{float, float}>                 $parts
     * @param list<array{list<float>, int, int, int}>   $paragraphs
     * @param list<FloatEntry>                          $floats
     * @param array<string, array<string, list<float>>> $runs       The line ends of each run laid out with the floats cut at a column end, found so far
     *
     * @return array{list<float>, list<float>}|null
     */
    private function widowedBreaks(\Closure $layout, Box $first, array $parts, float $height, array $paragraphs, array $floats, array &$runs): ?array
    {
        $forbid = $allow = [];
        for ($column = 0; $column < \count($parts) - 1; ++$column) {
            [$from] = $parts[$column];
            $end = $from + $height;
            foreach ($paragraphs as [$ends, $orphans, $widows, $own]) {
                $last = \count($ends) - 1;
                if ($own < 2 || $ends[$last] <= $end + 1e-9) {
                    continue;
                }
                // the line ends in the column that a break may take
                $candidates = array_keys(array_filter($ends, static fn (float $at, int $index): bool => $index < $last && $at > $from + 1e-9 && $at <= $end + 1e-9, \ARRAY_FILTER_USE_BOTH));
                if (!$candidates || !array_any($floats, static fn (array $float): bool => $float[0] < $end - 1e-9 && $float[1] > $ends[$candidates[0]] + 1e-9)) {
                    continue;
                }
                // a bounded number of column ends a pass, the first ones, past which the flow tells
                if (!isset($runs[$key = \sprintf('%.17g %.17g', $from, $end)]) && \count($runs) >= self::WIDOW_LAYOUTS) {
                    continue;
                }
                $cut = $runs[$key] ??= $this->cutRuns($layout, $first, $floats, $from, $end);
                if (null === $after = $cut[\sprintf('%.17g', $ends[0])] ?? null) {
                    continue;
                }
                $known = array_flip(\array_map(static fn (float $at): string => \sprintf('%.17g', $at), $after));
                foreach ($candidates as $index) {
                    $at = $ends[$index];
                    if (!isset($known[\sprintf('%.17g', $at)])) {
                        continue;
                    }
                    $rest = \count(array_filter($after, static fn (float $line): bool => $line > $at + 1e-9));
                    $cutForbids = $rest < max(1, min($own, $index + 1 + $rest - $orphans));
                    $flowForbids = $last - $index < $widows;
                    if ($cutForbids && !$flowForbids) {
                        $forbid[] = $at;
                    } elseif (!$cutForbids && $flowForbids) {
                        $allow[] = $at;
                    }
                }
            }
        }

        return $forbid || $allow ? [$forbid, $allow] : null;
    }

    /**
     * The line ends of each run of lines of the flow, by its first, laid out with the exclusion of each float that starts
     * before a column end cut there, and without where it goes on in the columns after the one that starts at $from.
     *
     * @param list<FloatEntry> $floats
     *
     * @return array<string, list<float>>
     */
    private function cutRuns(\Closure $layout, Box $first, array $floats, float $from, float $end): array
    {
        $moved = $this->placements->movedFloats();
        $cuts = [];
        foreach ($floats as [$top, $bottom, $element, $inside]) {
            if ($top >= $end - 1e-9) {
                continue;
            }
            [$push, $extent, $shorter, $resumes] = null === $moved ? [0.0, 0.0, 0.0, []] : $moved[$element] ?? [0.0, 0.0, 0.0, []];
            $kept = array_values(array_filter($resumes, static fn (float $resume): bool => $top + $resume <= $from + 1e-6));
            // where its piece ends: the column end, or the end of the content box of one of a fixed height that holds nothing past
            // it, before end borders and paddings that do not fit, see unbrokenEnd()
            $stop = null !== $inside && $inside[8] && $inside[1][0] > $end + 1e-6 && ($content = $inside[1][0] - self::unbrokenEnd($inside[5]->style)) <= $end + 1e-6 && max([$top, ...\array_slice($inside[1], 1)]) <= $content + 1e-6 ? $content : $end;
            $cut = min($shorter, $stop - $bottom);
            if ($kept !== $resumes || $cut < $shorter - 1e-9) {
                $cuts[] = [$element, $push, $extent, $cut, $kept];
            }
        }
        $key = \sprintf('%.17g %.17g ', $from, $end).serialize(\array_map(static fn (array $cut): array => [spl_object_id($cut[0]), ...\array_slice($cut, 1)], $cuts)).serialize(\array_map(static fn (array $float): array => [spl_object_id($float[2]), null === $moved ? null : $moved[$float[2]] ?? null], $floats));

        return $this->placements->cutRuns($first, $key, function () use ($layout, $moved, $cuts): array {
            foreach ($cuts as [$element, $push, $extent, $cut, $kept]) {
                $this->placements->moveFloat($element, $push, $extent, $cut, $kept);
            }
            $fragment = $layout();
            $this->placements->restoreFloats($moved);
            $breaks = $forced = $blocked = $forbidden = $areas = $clones = $floats = $paragraphs = $trailing = $pushed = [];
            $this->columnBreaks($fragment, $breaks, $forced, $blocked, $forbidden, $areas, $clones, $floats, $paragraphs, $trailing, $pushed);
            $runs = [];
            foreach ($paragraphs as [$ends]) {
                $runs[\sprintf('%.17g', $ends[0])] ??= $ends;
            }

            return $runs;
        });
    }

    /**
     * Like Chrome, the widows of a run that no column holds do not forbid the breaks before them.
     *
     * @param list<float>                             $forbidden
     * @param list<array{list<float>, int, int, int}> $paragraphs
     *
     * @return list<float>
     */
    private static function heldWidows(array $forbidden, array $paragraphs, float $height): array
    {
        $free = [];
        foreach ($paragraphs as [$ends, , $widows]) {
            $last = \count($ends) - 1;
            if ($widows > 1 && $ends[$last] - $ends[$last - $widows] > $height + 1e-9) {
                for ($index = $last - $widows + 1; $index < $last; ++$index) {
                    $free[\sprintf('%.17g', $ends[$index])] = true;
                }
            }
        }

        return $free ? array_values(array_filter($forbidden, static fn (float $at): bool => !isset($free[\sprintf('%.17g', $at)]))) : $forbidden;
    }

    /**
     * The rules of orphans and widows, by the line ends of each run of lines, see ColumnGeometry::partition(): whether a
     * break leaves too few lines of its run in its column, where a break that leaves too few after it moves up to, and
     * where a column breaks the run whose lines overflow it.
     *
     * @param list<array{list<float>, int, int, int}> $paragraphs
     * @param array<string, bool>                     $cut        Whether widows allow each line end that they forbid in the flow and not where its column ends, or the other way round, see widowedBreaks()
     *
     * @return array{(\Closure(float, float): bool)|null, (\Closure(float, float, float): ?float)|null, (\Closure(float, float): ?float)|null}
     */
    private static function lineRules(array $paragraphs, array $cut = []): array
    {
        if (!$paragraphs) {
            return [null, null, null];
        }
        // Each line end of a run, by its exact value, with its run and index
        $lines = [];
        foreach ($paragraphs as $run => [$ends]) {
            for ($index = \count($ends) - 1; $index >= 0; --$index) {
                $lines[\sprintf('%.17g', $ends[$index])] ??= [$run, $index];
            }
        }
        // The index of the first line of a run past a position
        $first = static function (array $ends, float $from): int {
            for ([$low, $high] = [0, \count($ends)]; $low < $high;) {
                $middle = ($low + $high) >> 1;
                $ends[$middle] <= $from + 1e-9 ? $low = $middle + 1 : $high = $middle;
            }

            return $low;
        };
        // Like Chrome, a column that a run goes on in, rather than starts, holds as many of its lines as its widows too
        $orphaned = static function (float $from, float $at) use ($lines, $paragraphs, $first): bool {
            if (null === [$run, $index] = $lines[\sprintf('%.17g', $at)] ?? null) {
                return false;
            }
            [$ends, $orphans, $widows] = $paragraphs[$run];
            if ($index === \count($ends) - 1) {
                return false;
            }
            $start = $first($ends, $from);

            return $index - $start + 1 < ($start > 0 ? max($orphans, $widows) : $orphans);
        };
        // Like Chrome, a break that leaves too few lines after it moves up to leave widows lines, when the orphans lines it
        // leaves in its column let it all the way and the widows fit in a column, and else stays
        $widowed = static function (float $from, float $at, float $height) use ($lines, $paragraphs, $first, $cut): ?float {
            if (($cut[$key = \sprintf('%.17g', $at)] ?? false) || null === [$run, $index] = $lines[$key] ?? null) {
                return null;
            }
            [$ends, $orphans, $widows] = $paragraphs[$run];
            if (isset($cut[$key])) {
                // as high as the first line end that widows allow where the column ends
                for ($moved = $index - 1; $moved >= $first($ends, $from) + $orphans - 1 && false === ($cut[\sprintf('%.17g', $ends[$moved])] ?? null); --$moved) {
                }

                return $moved >= $first($ends, $from) + $orphans - 1 ? $ends[$moved] : null;
            }
            $last = \count($ends) - 1;
            if ($index === $last || $last - $index >= $widows || $ends[$last] - $ends[$last - $widows] > $height + 1e-9) {
                return null;
            }
            $moved = $last - $widows;

            return $moved < $index && $moved >= $first($ends, $from) + $orphans - 1 ? $ends[$moved] : null;
        };
        // Like Chrome, a column that the lines of a run overflow, once it holds enough of them, breaks after the last that fits,
        // or as much higher as leaves the run its widows in the box, as far as the orphans in the column let it: the original
        // widows, not those the box has room for, which may then go unmet
        $overflowed = static function (float $from, float $at) use ($lines, $paragraphs, $first, $cut): ?float {
            if (null === [$run, $index] = $lines[\sprintf('%.17g', $at)] ?? null) {
                return null;
            }
            [$ends, $orphans, $widows] = $paragraphs[$run];
            $start = $first($ends, $from);
            if ($index - $start < ($start > 0 ? max($orphans, $widows) : $orphans)) {
                return null;
            }
            $last = \count($ends) - 1;

            $line = $last - $index + 1 >= $widows || ($cut[\sprintf('%.17g', $ends[$index - 1])] ?? false) ? $index - 1 : max($last - $widows, $start + $orphans - 1);
            // and higher while widows forbid it where the column ends
            while ($line > $start + $orphans - 1 && false === ($cut[\sprintf('%.17g', $ends[$line])] ?? null)) {
                --$line;
            }

            return $ends[$line];
        };

        return [$orphaned, $widowed, $overflowed];
    }

    /**
     * Moves the floats that do not fit in their column, as Chrome does, and tells whether one moved, after which the flow is
     * laid out again. A float that runs past the end of its column without starting it goes to the next one when no break
     * cuts it, or when none leaves its orphans there, and the floats after it in that column go with it; a float that starts
     * its column, which no break cuts, overflows it, and its exclusion ends there; and a float that the columns break apart
     * from the flow is longer by the space its own breaks leave, see floatBreaks(). Each layout tells the moves anew from
     * where the floats would be without them, which their own moves do not change: one made from a layout that the moves of
     * the floats before it then change is undone or corrected by the next.
     *
     * @param list<FloatEntry>                                                                             $floats
     * @param list<array{float, float}>                                                                    $parts
     * @param float                                                                                        $height     How tall the columns are, which a piece of a float reaches the end of
     * @param array<int, array{\Dom\Element, float, float, float, bool, list<array{float, float, float}>}> $moves      How far each float moved is pushed down, how much longer than its margin box it is, how much shorter its exclusion is still, whether a layout with it there told these, and where the columns break what it holds, see floatBreaks(), by its object id
     * @param bool                                                                                         $move       Whether to move them, or only to tell whether one does not fit
     * @param \Closure(FloatBreaks, float, bool=): ?float                                                  $resume     Where what a float holds goes on after one of its breaks, if it does
     * @param \Closure(float, float): bool                                                                 $flowGoesOn Whether the flow may break past a position and at most at another, whatever its floats hold
     * @param array<int, bool>                                                                             $ahead      The floats pushed ahead of the flow, by object id: false once pushed, true once a layout with one there tells that the flow did not go on beside it, or its push is undone, after which it stays where the flow has it
     * @param array<int, list<OverflowBox>>                                                                $overflows  See columnBreaks()
     */
    private function adjustFloats(array $floats, array $parts, float $height, array &$moves, bool $move, \Closure $resume, \Closure $flowGoesOn, array &$ahead, float &$ceiling = \INF, array $overflows = []): bool
    {
        if (!$parts) {
            return false;
        }
        usort($floats, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $moved = false;
        $last = \count($parts) - 1;
        // where the column of a float that this layout pushes ends: the floats after it in that column go with it, and so do those
        // at the top of one that this layout pushes down, or moves once pushed ahead of the flow: they start no higher than it,
        // which a layout with it there tells
        $pushedTo = $movedTop = -\INF;
        $before = [];
        foreach ($floats as [$top, $bottom, $element, $inside]) {
            // the ends of the floats before it beside it, past which what it holds may go on elsewhere
            $ends = array_filter($before, static fn (float $end): bool => $end > $top + 1e-6);
            // where the float before it starts, which it starts no higher than
            $after = $before ? $floats[\count($before) - 1][0] : -\INF;
            // where its exclusion ends, which the layout ended that much higher
            $before[] = $bottom + min(0.0, $moves[spl_object_id($element)][3] ?? 0.0);
            if ($top < $pushedTo - 1e-6 || $top <= $movedTop + 1e-6) {
                continue;
            }
            $id = spl_object_id($element);
            [, $push, $extent, $shorter, $told, $segments] = $moves[$id] ?? [$element, 0.0, 0.0, 0.0, true, []];
            // where it would be without its moves
            $natural = self::columnOf($parts, $top - $push);
            [$from, $to] = $parts[$natural];
            // one that starts at the end of a column or past it, before the next starts, in the margins that the break truncates,
            // starts the next one with its margin box
            $next = $top - $push < $from - 1e-6 ? $from : ($natural < $last && $top - $push > $to - 1e-6 ? $parts[$natural + 1][0] : null);
            $gap = null !== $next && $next > $top - $push + 1e-6 ? $next - $top + $push : 0.0;
            // Like Chrome, a float that starts a column as the column before ends at its top, where the flow could go on, is in the
            // column before: when it does not fit in the room left there, the flow goes on beside nothing and the float starts the
            // next column, which this layout puts past where columns of that height end, and the next one where the flow starts it,
            // unless the flow did not go on there, where it then stays
            if (!$gap && $natural > 0 && $top > $after + 1e-6 && abs($top - $push - $from) <= 1e-6 && abs($parts[$natural - 1][1] - $from) <= 1e-6 && ($end = $parts[$natural - 1][0] + $height) > $from + 1e-6) {
                if ($push > 1e-6) {
                    // a float pushed ahead of the flow that still starts its column: the flow did not go on beside it, and it stays
                    // where the flow has it from now on; a float pushed for any other reason is not told apart here
                    if (isset($ahead[$id])) {
                        $ahead[$id] = true;
                    }
                } elseif (!isset($ahead[$id]) && $flowGoesOn($from, $end) && $this->overflowsRoom($inside, $top, $bottom - $extent, $parts, $natural, $end, $resume, $height)) {
                    $gap = $end - $from;
                    $ahead[$id] = false;
                }
            }
            if (null === $inside) {
                $pushTo = $gap ?: ($natural < $last && $bottom - $push > $to + 1e-6 && $top - $push > $from + 1e-6 ? $parts[$natural + 1][0] - $top + $push : 0.0);
                if ($pushTo > 0) {
                    $ceiling = min($ceiling, $bottom - $push - $from);
                }
                // where this layout moves it, it starts its column, and its exclusion ends with it, no higher than a layout with it
                // there ended it: the lines that this one moves to the next column move that end, and no line runs under the float
                $moving = $pushTo - $push;
                $column = self::columnOf($parts, $top + $moving);
                $length = $column < $last && $bottom + $moving > $parts[$column][1] + 1e-6 ? $parts[$column][1] - $bottom - $moving : 0.0;
                $lengths = [0.0, $shorter < 0 && $told && abs($moving) <= 1e-6 ? max($shorter, $length) : $length];
            } else {
                $bottom -= $extent;
                $need = \INF;
                $breaks = $this->floatBreaks($inside, $top, $bottom, $shifted = $push ? \array_map(static fn (array $part): array => [$part[0] + $push, $part[1] + $push], $parts) : $parts, $resume, $height, $need);
                // like Chrome, which moves to the next column a float that what overflows a box of a fixed height at its start does
                // not fit in either, where its breaks leave fewer lines than its orphans, rather than one with no break there
                foreach (null === $breaks ? [] : $overflows[$id] ?? [] as [$boxTop, $boxBottom, , $held]) {
                    $windows = self::floatWindows($breaks[0], $shifted);
                    $end = ($windows[self::columnOf($windows, $boxTop)][0] ?? 0.0) + $height;
                    if (!array_any(\array_slice($inside[1], 1), static fn (float $break): bool => $break > $top + 1e-6 && $break < $boxTop + 1e-6) && array_any($this->floatBreakPoints($held)[0], static fn (float $break): bool => $break > $boxTop + 1e-6 && $break <= $end + 1e-6) && null === $this->floatBreaks($held, $boxTop, $boxBottom, $windows, $resume, $height)) {
                        $breaks = null;
                    }
                }
                $pushTo = $gap ?: (null === $breaks ? $parts[$natural + 1][0] - $top + $push : 0.0);
                $ceiling = min($ceiling, $need);
                // and where this layout moves it
                if ($pushTo) {
                    $moving = $pushTo - $push;
                    $breaks = $this->floatBreaks($inside, $top, $bottom, abs($moving) > 1e-6 ? \array_map(static fn (array $part): array => [$part[0] - $moving, $part[1] - $moving], $parts) : $parts, $resume, $height);
                }
                $lengths = [$breaks[1] ?? 0.0, $breaks[2] ?? 0.0];
                // where the next layout moves what it holds, from where the columns broke it: the columns stay
                $moving = $pushTo - $push;
                $segments = abs($moving) > 1e-6 ? \array_map(static fn (array $segment): array => [$segment[0] + $moving, $segment[1], $segment[2] + $moving], $breaks[0] ?? []) : $breaks[0] ?? [];
            }
            $pushes = abs($pushTo - $push) > 1e-6;
            if ($pushes || abs($lengths[0] - $extent) > 1e-6 || abs($lengths[1] - $shorter) > 1e-6) {
                if (!$move) {
                    // A float that stays where it is with an exclusion that a layout with it elsewhere ended, ends it no higher than
                    // its column in this one
                    $column = self::columnOf($parts, $top);
                    if (null === $inside && !$told && $shorter < 0 && $column < $last && $parts[$column][1] - $bottom > $shorter + 1e-6) {
                        $shorter = min(0.0, $parts[$column][1] - $bottom);
                        $this->placements->moveFloat($element, $push, $extent, $shorter, self::resumes($inside, $segments, $ends, $top));
                        $moves[$id] = [$element, $push, $extent, $shorter, $told, $segments];
                    }
                    $moved = true;
                    continue;
                }
                [$extent, $shorter] = $lengths;
                $this->placements->moveFloat($element, $pushTo, $extent, $shorter, self::resumes($inside, $segments, $ends, $top + $pushTo - $push));
                $moves[$id] = [$element, $pushTo, $extent, $shorter, !$pushes, $segments];
                $moved = true;
                if ($pushTo > $push) {
                    $pushedTo = $to;
                }
                if ($pushes && ($pushTo > $push || isset($ahead[$id]))) {
                    $movedTop = $top;
                }
            } else {
                if (!$told || $segments !== ($moves[$id][5] ?? [])) {
                    $moves[$id] = [$element, $push, $extent, $shorter, true, $segments];
                }
                // the layout there told the lengths that the one before guessed, broke what it holds elsewhere or moved the floats
                // before it, which moves its exclusion where what it holds goes on, also in the last pass, which then lays the flow
                // out once more, with nothing moved, so that its exclusion goes on where the columns put what it holds
                if (($resumes = self::resumes($inside, $segments, $ends, $top)) !== $this->placements->floatResumes($element)) {
                    $this->placements->moveFloat($element, $push, $extent, $shorter, $resumes);
                    $moved = true;
                }
            }
        }

        return $moved;
    }

    /**
     * Whether a float at the start of a column does not fit in the room that the column before leaves up to where columns of
     * a height end it, nor breaks there, see floatBreaks().
     *
     * @param FloatBreaks|null                            $inside
     * @param non-empty-list<array{float, float}>         $parts
     * @param \Closure(FloatBreaks, float, bool=): ?float $resume
     */
    private function overflowsRoom(?array $inside, float $top, float $bottom, array $parts, int $column, float $end, \Closure $resume, float $height): bool
    {
        if (null === $inside) {
            return $bottom > $end + 1e-6;
        }
        // the columns with the room of the column before, and those after it lowered by as much
        $lower = $end - $parts[$column][0];
        $rooms = [...\array_slice($parts, 0, $column - 1), [$parts[$column - 1][0], $end], ...\array_map(static fn (array $part): array => [$part[0] + $lower, $part[1] + $lower], \array_slice($parts, $column))];

        return null === $this->floatBreaks($inside, $top, $bottom, $rooms, $resume, $height);
    }

    /**
     * Where what a float holds goes on in each next column, see floatBreaks(), which its exclusion moves from, see
     * PlacementMemo::moveFloat(): only past the end of a float before it beside it, as nothing else moves it there.
     *
     * @param FloatBreaks|null                 $inside
     * @param list<array{float, float, float}> $segments
     * @param array<float>                     $ends     Where the floats before it that it is beside end
     * @param float                            $top      Where its margin box starts in the layout that the segments are for
     *
     * @return list<float> How far below the start of its margin box
     */
    private static function resumes(?array $inside, array $segments, array $ends, float $top): array
    {
        // not one that a forced break cuts: firstHeight() sets its columns from that break, which the passes do not settle on
        if (!$ends || null === $inside || $inside[7]) {
            return [];
        }
        $first = min($ends);

        return array_values(\array_map(static fn (array $segment): float => $segment[0] - $top, array_filter(\array_slice($segments, 1), static fn (array $segment): bool => \INF !== $segment[1] && $segment[0] > $first - 1e-6)));
    }

    /**
     * The index of the column that a position of the flow is in, the last one for a position past them all, or 0 for none.
     *
     * @param list<array{float, float}> $parts
     */
    private static function columnOf(array $parts, float $at): int
    {
        for ([$low, $high] = [0, \count($parts) - 1]; $low < $high;) {
            $middle = ($low + $high) >> 1;
            $parts[$middle][1] <= $at + 1e-6 ? $low = $middle + 1 : $high = $middle;
        }

        return $low;
    }

    /**
     * Where the columns break a float apart from the flow beside it, as Chrome does: at the last of its own breaks that fits
     * in each column and leaves its orphans and widows, past which what it holds goes on at the start of the next column,
     * past the margins at the break.
     *
     * @param FloatBreaks                                 $inside  The runs of lines, breaks, blocked ranges, forbidden breaks and blank areas inside it, the float and the relative offset of its parent, its own forced breaks and whether it has a fixed height, see fixedHeight()
     * @param float                                       $bottom  Where what it holds ends in the flow
     * @param list<array{float, float}>                   $parts
     * @param \Closure(FloatBreaks, float, bool=): ?float $resume  Where what it holds goes on after one of its breaks, if it does
     * @param float                                       $height  How tall the columns are, which a piece of it reaches the end of
     * @param float                                       $need    Lowered to how tall the columns would have to be for a break of it that leaves its orphans to fit, so that over several floats or places it keeps the least
     * @param bool                                        $against Set when no break that it allows fits in a column, which then breaks it at one it avoids, like one against its orphans or widows
     *
     * @return array{list<array{float, float, float}>, float, float}|null For each column it is in, when it is in more than one,
     *                                                                    where that column starts, how much lower than in the flow
     *                                                                    what it holds is there, infinitely in a column after its
     *                                                                    end, and where that starts in the flow; how much longer it
     *                                                                    is; and how much shorter than its margin box its exclusion
     *                                                                    is, ending with the flow beside it. Null when it does not
     *                                                                    start its column and no break leaves its orphans there.
     */
    private function floatBreaks(array $inside, float $top, float $bottom, array $parts, \Closure $resume, float $height, float &$need = \INF, bool &$against = false): ?array
    {
        [$soft, $legal, $continuous, $avoided] = $this->floatBreakPoints($inside);
        // where what it holds ends, the last of its breaks after its own end
        $content = \count($inside[1]) > 1 ? max(\array_slice($inside[1], 1)) : $bottom;
        // like Chrome, a float as tall as what it holds keeps its end borders and paddings with the last of it, while a break
        // truncates the margins there
        $trailing = ColumnGeometry::trailingBreaks($inside[9], $soft);
        if (!$inside[8] && \count($inside[1]) > 1 && (float) ($inside[5]->style['padding-bottom'] ?? 0) + (float) ($inside[5]->style['border-bottom-width'] ?? 0) > 0.0) {
            $legal = array_values(array_filter($legal, static fn (float $break): bool => $break < $content - 1e-9 || $break >= $inside[1][0] - 1e-9));
            // the breaks between the end of what it holds and its own end take the place of the break at that end
            $own = ColumnGeometry::trailingBreaks($inside[9], [$content])[\sprintf('%.17g', $content)] ?? null;
            foreach (null === $own ? [] : $soft as $break) {
                if ($break >= $content - 1e-9 && $break < $inside[1][0] - 1e-9) {
                    $trailing[\sprintf('%.17g', $break)] = $own;
                }
            }
        }
        [$orphaned, $widowed, $overflowed] = self::lineRules($inside[0]);
        $segments = [];
        $lower = $length = 0.0;
        // like Chrome, a float of a fixed height takes the rest of each column that it goes on from, not what it holds lowered
        $fixed = $inside[8];
        $at = $top;
        // the cuts only go down, so each list is read from where the cut before left it, once for each column at most
        $next = [0, 0, 0, 0, 0];
        for ($column = $parts ? self::columnOf($parts, $top) : 0, $last = \count($parts) - 1; $column < $last; ++$column) {
            // like Chrome, a float is cut at the end of its column, which may be past where the flow beside it breaks, or before
            // where a monolithic line that overflows the column makes it break
            $to = $parts[$column][0] + $height;
            $from = $parts[$column][0];
            for (; isset($inside[7][$next[3]]) && $inside[7][$next[3]][0] <= $at + 1e-9; ++$next[3]) {
            }
            // what it holds past a forced break goes on in the next column
            [$forced, $after] = $inside[7][$next[3]] ?? [\INF, \INF];
            // where its box ends in this column, which that of a fixed height does by the length it takes, and what it holds, which
            // may overflow that box
            $end = $bottom + ($fixed ? $length : $lower);
            if (max($end, $content + $lower) <= $to + 1e-6 && $forced >= max($bottom, $content) - 1e-6) {
                // and one that ends past where the flow beside it breaks ends in that column too, its exclusion with the flow there
                if (max($end, $content + $lower) > $parts[$column][1] + 1e-6) {
                    $segments = [...$segments ?: [[$from, 0.0, -\INF]], [$parts[$column + 1][0], \INF, max($content, $bottom)]];
                }

                return [$segments, $fixed ? $length : $lower, min(0.0, $parts[$column][1] - $end)];
            }
            if (!$segments) {
                $segments[] = [$from, 0.0, -\INF];
            }
            $limit = $to - $lower;
            $cut = $forced <= $limit + 1e-9 ? $forced : self::lastBreak($legal, $next[0], $at, $limit, null === $orphaned ? null : static fn (float $break): bool => !$orphaned($at, $break));
            // like the flow, see ColumnGeometry::partition(), a column that the lines of a run overflow breaks where they leave
            // the run its widows
            if ($cut !== $forced && null !== $overflowed && null !== $past = self::firstBreakPast($soft, $next[2], $at, $limit)) {
                $line = $overflowed($at, $past);
                $cut = null !== $line && $line > $at + 1e-9 && self::holds($soft, $line) ? $line : $cut;
            }
            for (; isset($continuous[$next[1]]) && $continuous[$next[1]][1] <= $at + 1e-9; ++$next[1]) {
            }
            for ($interval = $next[1]; $cut !== $forced && isset($continuous[$interval]) && $continuous[$interval][0] <= $limit && $limit > $at + 1e-9; ++$interval) {
                // up to an end that is no break
                if ($limit < $continuous[$interval][1] - 1e-9 || !isset($continuous[$interval][2])) {
                    $cut = max($cut ?? -\INF, min($limit, $continuous[$interval][1]));
                }
            }
            if (null === $cut) {
                // like Chrome, which moves it to the next column, unless all it holds fits and only its end borders and paddings,
                // which stay with the last of it, do not, while a break before keeps them with what follows it
                $keeps = $trailing ? static fn (float $break): bool => $at > ($trailing[\sprintf('%.17g', $break)] ?? -\INF) + 1e-9 : null;
                if ($at === $top && $top > $from + 1e-6 && ($content > $limit + 1e-9 || null === self::lastBreak($soft, $next[2], $at, $limit, $keeps))) {
                    // how tall the column would have to be for the first break that leaves its orphans there to fit
                    foreach ($legal as $break) {
                        if ($break > $limit + 1e-9 && (null === $orphaned || !$orphaned($at, $break))) {
                            // no more than another float or another place tried needs
                            $need = min($need, $break - $from);
                            break;
                        }
                    }

                    return null;
                }
                // like Chrome, the last break that fits leaves fewer lines than its orphans or widows, and what no break fits
                // overflows its column
                // and, like Chrome, one that leaves the end borders and paddings of a box apart from its content only when no other
                // does, not even one inside a box that avoids breaks
                $against = true;
                $cut = self::lastBreak($soft, $next[2], $at, $limit, $keeps);
                $avoid = null === $cut && null !== self::lastBreak($soft, $next[2], $at, $limit) ? self::lastBreak($avoided, $next[4], $at, $limit) : null;
                $cut ??= self::lastBreak($soft, $next[2], $at, $limit);
                $cut = $avoid ?? (null === $cut ? $soft[$next[2]] ?? $bottom : (null === $widowed ? null : $widowed($at, $cut, $height)) ?? $cut);
            }
            // like Chrome, which tells how much more room the first break past the column that leaves its orphans lacks, the
            // columns get no taller than the height at which it fits before the flow is laid out again
            for ($index = $next[0]; $cut !== $forced && isset($legal[$index]) && $legal[$index] < $forced - 1e-9; ++$index) {
                if ($legal[$index] > $limit + 1e-9 && (null === $orphaned || !$orphaned($at, $legal[$index]))) {
                    $need = min($need, $legal[$index] + $lower - $from);
                    break;
                }
            }
            $start = $cut === $forced ? $after : $resume($inside, $cut);
            // and the end borders and paddings of one of a fixed height that the column ends before go on, when nothing it holds
            // does, see unbrokenEnd()
            $chrome = $fixed && $cut < $inside[1][0] - 1e-6 && $cut >= $inside[1][0] - self::unbrokenEnd($inside[5]->style) - 1e-6 && null === $resume($inside, $cut, true);
            $start ??= $chrome ? $cut : null;
            // past which, when nothing goes on, the float ends with the column, as its margins there do
            if (null === $start) {
                $segments[] = [$parts[$column + 1][0], \INF, $cut];

                return [$segments, $fixed ? $length : $lower, min(0.0, $parts[$column][1] - $bottom - ($fixed ? $length : $lower))];
            }
            $lower = $parts[$column + 1][0] - $start;
            // and the box of a fixed height that ends in this column keeps its length while what overflows it goes on
            if ($end > $to + 1e-6) {
                $length += $parts[$column + 1][0] - ($chrome ? $cut + $length : $to);
            }
            $segments[] = [$parts[$column + 1][0], $lower, $cut];
            $at = $cut;
        }

        return [$segments, $fixed ? $length : $lower, 0.0];
    }

    /**
     * Where columns of a height break a float that the layout pushed down, as Chrome places it in them, see floatBreaks():
     * where the flow has it without the push when it fits there, or else at the start of the next column. The layout keeps
     * it where it pushed it, so what it holds after its first break goes as much lower as Chrome moves it, and so does its
     * end. Like Chrome, which makes the columns taller rather than break such a float at a break that it avoids, like one
     * against its orphans or widows, one that these columns would break so keeps the cuts of the layout, and so does one of
     * a fixed height, which takes the rest of each column that it goes on from.
     *
     * @param FloatBreaks                                 $inside
     * @param float                                       $push   How far the layout pushed it down
     * @param list<array{float, float}>                   $parts
     * @param \Closure(FloatBreaks, float, bool=): ?float $resume
     *
     * @return array{list<array{float, float, float}>, float, float}|null Null when it keeps the cuts of the layout
     */
    private function placedFloatBreaks(array $inside, float $top, float $bottom, float $push, array $parts, \Closure $resume, float $height, float &$need): ?array
    {
        if ($inside[8] || !$parts) {
            return null;
        }
        $natural = $top - $push;
        foreach ([$natural, $parts[self::columnOf($parts, $natural) + 1][0] ?? null] as $at) {
            if (null === $at) {
                break;
            }
            $moving = $at - $top;
            $against = false;
            if (null === $breaks = $this->floatBreaks($inside, $top, $bottom, \array_map(static fn (array $part): array => [$part[0] - $moving, $part[1] - $moving], $parts), $resume, $height, $need, $against)) {
                continue;
            }
            if ($against) {
                return null;
            }
            $segments = \array_map(static fn (array $segment, int $index): array => [$segment[0] + $moving, $index && \INF !== $segment[1] ? $segment[1] + $moving : $segment[1], $segment[2]], $breaks[0], array_keys($breaks[0]));

            return [$segments, \count($segments) > 1 ? $breaks[1] + $moving : $breaks[1], $breaks[2]];
        }

        return null;
    }

    /**
     * The floats that columns break with the breaks inside them that the first layout told, moved to where they are: what a
     * float holds is laid out the same wherever the columns move it, while its box, which its moves make longer or shorter,
     * would add or remove breaks at its end, and the next moves would read these as its own.
     *
     * @param list<FloatEntry>                      $floats
     * @param array<int, array{float, FloatBreaks}> $unmoved The top and breaks of each float in the first layout, by the object id of its element
     *
     * @return list<FloatEntry>
     */
    private static function unmovedFloats(array $floats, array &$unmoved): array
    {
        foreach ($floats as $index => [$top, , $element, $inside]) {
            if (null === $inside) {
                continue;
            }
            if (null === [$first, $breaks] = $unmoved[spl_object_id($element)] ?? null) {
                $unmoved[spl_object_id($element)] = [$top, $inside];
                continue;
            }
            $by = $top - $first;
            $move = static fn (float $at): float => $at + $by;
            $range = static fn (array $range): array => [$range[0] + $by, $range[1] + $by] + $range;
            $floats[$index][3] = [
                \array_map(static fn (array $run): array => [\array_map($move, $run[0]), $run[1], $run[2]], $breaks[0]),
                \array_map($move, $breaks[1]),
                \array_map($range, $breaks[2]),
                \array_map($move, $breaks[3]),
                \array_map($range, $breaks[4]),
                $inside[5],
                $inside[6],
                \array_map($range, $breaks[7]),
                $breaks[8],
                \array_map($range, $breaks[9]),
            ];
        }

        return $floats;
    }

    /**
     * The last break of a sorted list past a position and at most at a limit that a rule accepts, read from an index past
     * which the breaks are, which it moves past those at most at the position.
     *
     * @param list<float>                  $breaks
     * @param (\Closure(float): bool)|null $accepts
     */
    private static function lastBreak(array $breaks, int &$next, float $at, float $limit, ?\Closure $accepts = null): ?float
    {
        for (; isset($breaks[$next]) && $breaks[$next] <= $at + 1e-9; ++$next) {
        }
        $last = null;
        for ($index = $next; isset($breaks[$index]) && $breaks[$index] <= $limit + 1e-9; ++$index) {
            if (null === $accepts || $accepts($breaks[$index])) {
                $last = $breaks[$index];
            }
        }

        return $last;
    }

    /**
     * Whether a column break cuts a box between all it holds and its end borders and paddings, or cuts a box that it holds
     * there, which like Chrome ends there too, with the borders and paddings it clones: one whose height is fixed only at the
     * end of its content box.
     *
     * @param \WeakMap<Fragment, array{list<float>, list<float>}>|null $index
     */
    private function brokenBeforeEnd(Fragment $fragment, float $relative, float $at, ?\WeakMap $index): bool
    {
        $style = $fragment->style;
        $fixed = $this->fixedHeight($style);
        if (0.0 < $end = self::unbrokenEnd($style)) {
            $highs = null === $index ? null : ($index[$fragment] ?? null)[0] ?? null;
            if (null !== $highs ? !$highs || end($highs) <= $at + $relative + 1e-6 : !array_any($fragment->children, static fn (Fragment $child): bool => $child->bounds->y + $child->bounds->height - $relative - (float) ($child->style['-renderer-relative-y'] ?? 0.0) > $at + 1e-6)) {
                // that of a fixed height at the end of its content box, see unbrokenEnd()
                return !$fixed || $at >= $fragment->bounds->y + $fragment->bounds->height - $relative - $end - 1e-6;
            }
        }
        if ($fixed) {
            return false;
        }
        [$first, $last] = self::columnWindow($index, $fragment, $at + $relative, $at + $relative);
        foreach (\array_slice($fragment->children, $first, $last - $first + 1) as $child) {
            $inner = $relative + (float) ($child->style['-renderer-relative-y'] ?? 0.0);
            if (null === $child->text && $child->children && 'none' === ($child->style['float'] ?? 'none') && \in_array(self::display($child), ['block', 'flow-root', 'list-item', null], true) && $child->bounds->y - $inner < $at - 1e-6 && $child->bounds->y + $child->bounds->height - $inner > $at + 1e-6) {
                return $this->brokenBeforeEnd($child, $inner, $at, $index);
            }
        }

        return false;
    }

    /**
     * Whether a sorted list of breaks holds one past a position and at most at another.
     *
     * @param list<float> $breaks
     */
    private static function breaksWithin(array $breaks, float $from, float $to): bool
    {
        for ([$low, $high] = [0, \count($breaks)]; $low < $high;) {
            $middle = ($low + $high) >> 1;
            $breaks[$middle] <= $from + 1e-6 ? $low = $middle + 1 : $high = $middle;
        }

        return isset($breaks[$low]) && $breaks[$low] <= $to + 1e-6;
    }

    /**
     * Whether a sorted list of breaks holds a position.
     *
     * @param list<float> $breaks
     */
    private static function holds(array $breaks, float $at): bool
    {
        for ([$low, $high] = [0, \count($breaks)]; $low < $high;) {
            $middle = ($low + $high) >> 1;
            $breaks[$middle] < $at - 1e-9 ? $low = $middle + 1 : $high = $middle;
        }

        return isset($breaks[$low]) && $breaks[$low] <= $at + 1e-9;
    }

    /**
     * The first break of a sorted list past a position and a limit, read from an index past which the breaks are, which it
     * moves past those at most at the position, see lastBreak().
     *
     * @param list<float> $breaks
     */
    private static function firstBreakPast(array $breaks, int &$next, float $at, float $limit): ?float
    {
        for (; isset($breaks[$next]) && $breaks[$next] <= $at + 1e-9; ++$next) {
        }
        for ($index = $next; isset($breaks[$index]) && $breaks[$index] <= $limit + 1e-9; ++$index) {
        }

        return $breaks[$index] ?? null;
    }

    /**
     * The breaks inside a float that cut nothing, and those of them that no rule of its own forbids, like its widows, sorted,
     * the blank areas it may break anywhere in, and the breaks inside the boxes in it that avoid breaks, sorted.
     *
     * @param FloatBreaks $inside
     *
     * @return array{list<float>, list<float>, list<array{0: float, 1: float, 2?: true}>, list<float>}
     */
    private function floatBreakPoints(array $inside): array
    {
        [, $breaks, $blocked, $forbidden, $areas] = $inside;
        $within = self::insideRanges($breaks, $blocked);
        $near = self::insideRanges($breaks, \array_map(static fn (float $point): array => [$point - 2e-9, $point + 2e-9], $forbidden));
        $avoiding = $inside[9] ? self::avoidedBreaks($breaks, $blocked) : [];
        $soft = $legal = $avoided = [];
        foreach ($breaks as $index => $break) {
            if ($avoiding[$index] ?? false) {
                $avoided[] = $break;
            }
            if (!$within[$index]) {
                $soft[] = $break;
                if (!$near[$index]) {
                    $legal[] = $break;
                }
            }
        }
        sort($soft, \SORT_NUMERIC);
        sort($legal, \SORT_NUMERIC);
        sort($avoided, \SORT_NUMERIC);

        return [$soft, $legal, $this->columnBlankIntervals($areas, $blocked, $forbidden, $breaks), $avoided];
    }

    /**
     * The columns of a fixed height, with what overflows a box of a fixed height in a float going on past the end of the last
     * of them, in columns after, like the rest of what overflows them: the columns that its breaks need at once, and again
     * for those that the cuts of the new columns push further, a bounded number of times. Like ColumnGeometry::partition(),
     * a column shorter than what is before the next break goes on to that break, so that at most as many columns as breaks
     * are added however small their height.
     *
     * @param list<FloatEntry>                            $floats
     * @param array<int, list<OverflowBox>>               $overflows See columnBreaks()
     * @param array<int, array<int, mixed>>               $moves
     * @param non-empty-list<array{float, float}>         $parts
     * @param \Closure(FloatBreaks, float, bool=): ?float $resume
     *
     * @return non-empty-list<array{float, float}>
     */
    private function overflowColumns(array $floats, array $overflows, array $moves, array $parts, \Closure $resume, float $height): array
    {
        for ($round = 0; $round < self::FLOAT_PUSHES[0]; ++$round) {
            $breaks = [];
            foreach ($floats as [$top, $bottom, $element, $inside]) {
                if (null !== $inside && isset($overflows[spl_object_id($element)])) {
                    $segments = $this->floatBreaks($inside, $top, $bottom - ($moves[spl_object_id($element)][2] ?? 0.0), $parts, $resume, $height)[0] ?? [];
                    array_push($breaks, ...$this->overflowBreaks($overflows[spl_object_id($element)], $segments, $parts, $resume, $height));
                }
            }
            [$from, $to] = $parts[$last = \count($parts) - 1];
            if (!$breaks || max($breaks) <= $to + 1e-6) {
                break;
            }
            sort($breaks, \SORT_NUMERIC);
            $end = end($breaks);
            $parts[$last][1] = max($to, min($end, max($from + $height, self::nextBreak($breaks, $from))));
            for ($start = $parts[$last][1]; $start < $end - 1e-6; $start = $stop) {
                $parts[] = [$start, $stop = max($start + $height, self::nextBreak($breaks, $start))];
            }
        }

        return $parts;
    }

    /**
     * The first of sorted breaks past a position, or the last of them.
     *
     * @param non-empty-list<float> $breaks
     */
    private static function nextBreak(array $breaks, float $at): float
    {
        for ([$low, $high] = [0, \count($breaks) - 1]; $low < $high;) {
            $middle = ($low + $high) >> 1;
            $breaks[$middle] <= $at + 1e-6 ? $low = $middle + 1 : $high = $middle;
        }

        return $breaks[$low];
    }

    /**
     * Where the breaks of what overflows the boxes of a fixed height in a float are in the flow, see columnBreaks(), with the
     * columns cutting the float into these segments, see floatBreaks().
     *
     * @param list<OverflowBox>                           $boxes
     * @param list<array{float, float, float}>            $segments
     * @param list<array{float, float}>                   $parts
     * @param \Closure(FloatBreaks, float, bool=): ?float $resume
     *
     * @return list<float>
     */
    private function overflowBreaks(array $boxes, array $segments, array $parts, \Closure $resume, float $height, float &$need = \INF): array
    {
        if (!$boxes) {
            return [];
        }
        $windows = self::floatWindows($segments, $parts);
        $floatSegments = $segments ? self::overflowSegments($segments, $parts) : [];
        $breaks = [];
        foreach ($boxes as [$top, $bottom, , $held]) {
            array_push($breaks, ...self::overflowFlowBreaks([$bottom, ...$held[1]], $this->overflowCuts($held, $top, $bottom, $windows, $resume, $height, $need), $floatSegments));
        }

        return $breaks;
    }

    /**
     * Where the columns cut what overflows a box of a fixed height in a float, see floatBreaks(), in the windows of the float,
     * see floatWindows(): like Chrome, at the start of that box when none of its breaks in its column leaves its orphans, and
     * past its column when none is there, as when the box starts it.
     *
     * @param FloatBreaks                                 $held
     * @param list<array{float, float}>                   $windows
     * @param \Closure(FloatBreaks, float, bool=): ?float $resume
     *
     * @return list<FloatSegment>
     */
    private function overflowCuts(array $held, float $top, float $bottom, array $windows, \Closure $resume, float $height, float &$need = \INF): array
    {
        if (null !== $cuts = $this->floatBreaks($held, $top, $bottom, $windows, $resume, $height, $need)) {
            return $cuts[0];
        }
        $window = self::columnOf($windows, $top);
        $end = ($windows[$window][0] ?? 0.0) + $height;
        if (!array_any($this->floatBreakPoints($held)[0], static fn (float $break): bool => $break > $top + 1e-6 && $break <= $end + 1e-6)) {
            return $this->floatBreaks($held, $windows[$window][0] ?? $top, $bottom, $windows, $resume, $height, $need)[0] ?? [];
        }
        if (!isset($windows[$window + 1])) {
            return [];
        }

        return [[$windows[$window][0], 0.0, -\INF], [$windows[$window + 1][0], $windows[$window + 1][0] - $top, $top]];
    }

    /**
     * Where breaks of what overflows a box of a fixed height in a float are in the flow, lower by as much as its own cuts and
     * then those of the float move them, see floatWindows().
     *
     * @param list<float>        $breaks
     * @param list<FloatSegment> $segments      See floatBreaks()
     * @param list<FloatSegment> $floatSegments See overflowSegments()
     *
     * @return list<float>
     */
    private static function overflowFlowBreaks(array $breaks, array $segments, array $floatSegments): array
    {
        [$own, $float] = [self::segmentLowers($segments), self::segmentLowers($floatSegments)];

        return \array_map(static fn (float $at): float => ($at += $own($at)) + $float($at), $breaks);
    }

    /**
     * How much lower than in the flow segments put what is past a position, see floatBreaks(): as low as the last segment
     * that starts at most there in what the float holds, or as the one before when that one has no end, found by bisection.
     *
     * @param list<FloatSegment> $segments
     *
     * @return \Closure(float): float
     */
    private static function segmentLowers(array $segments): \Closure
    {
        $starts = $lowers = [];
        $lower = 0.0;
        foreach ($segments as [, $segmentLower, $start]) {
            $starts[] = $start;
            $lowers[] = $lower = \INF === $segmentLower ? $lower : $segmentLower;
        }

        return static function (float $at) use ($starts, $lowers): float {
            for ([$low, $high] = [0, \count($starts)]; $low < $high;) {
                $middle = ($low + $high) >> 1;
                $starts[$middle] <= $at + 1e-6 ? $low = $middle + 1 : $high = $middle;
            }

            return $low ? $lowers[$low - 1] : 0.0;
        };
    }

    /**
     * Where what a float holds that each column shows starts and ends, which is where what overflows a box of a fixed height
     * in it is cut, see columnBreaks(): the columns themselves when the float is in one.
     *
     * @param list<array{float, float, float}>|null $segments See floatBreaks()
     * @param list<array{float, float}>             $parts
     *
     * @return list<array{float, float}>
     */
    private static function floatWindows(?array $segments, array $parts): array
    {
        if (!$segments) {
            return $parts;
        }
        $windows = [];
        foreach ($segments = self::overflowSegments($segments, $parts) as $index => [$start, $lower]) {
            $windows[] = [$start - $lower, $segments[$index + 1][2] ?? \INF];
        }

        return $windows;
    }

    /**
     * The segments of a float, see floatBreaks(), going on past its end in the columns after, as low as in its last column,
     * where what overflows a box of a fixed height in it goes on, and it is empty, see floatSegment().
     *
     * @param list<FloatSegment>        $segments
     * @param list<array{float, float}> $parts
     *
     * @return list<FloatSegment>
     */
    private static function overflowSegments(array $segments, array $parts): array
    {
        $lower = 0.0;
        foreach ($segments as $index => $segment) {
            if (\INF === $segment[1]) {
                $segments = \array_slice($segments, 0, $index);
                break;
            }
            $lower = $segment[1];
        }
        for ($column = self::columnOf($parts, end($segments)[0]) + 1; $column < \count($parts); ++$column) {
            $segments[] = [$parts[$column][0], $lower, $parts[$column][0] - $lower, true];
        }

        return $segments;
    }

    /**
     * Where the part of what a float holds that a column shows starts and ends in the flow, how much lower it is, see
     * floatBreaks(), and whether it goes on in a later column, or null for a column before the float.
     *
     * @param list<FloatSegment> $segments
     *
     * @return array{float, float, float, bool, bool}|null Also whether it goes on from a column before
     */
    private static function floatSegment(array $segments, float $from): ?array
    {
        // the last segment of a column starting at most there
        for ([$low, $high] = [0, \count($segments)]; $low < $high;) {
            $middle = ($low + $high) >> 1;
            $segments[$middle][0] <= $from + 1e-6 ? $low = $middle + 1 : $high = $middle;
        }
        if (0 === $low) {
            return null;
        }
        [, $lower, $start] = $segments[$low - 1];

        return [$start, $segments[$low][2] ?? \INF, $lower, \INF !== ($segments[$low][1] ?? \INF) && !isset($segments[$low][3]), $low > 1];
    }

    /**
     * The breaks and blank areas of a float that the columns break that the flow may take too, where the layout before moved
     * what it holds: those not inside its lines, past each of its own breaks lower by as much as the next column moved what
     * follows, and the space that this leaves blank up to the start of that column. Like Chrome, a column then ends where the
     * float breaks, not where what it holds would end unbroken.
     *
     * @param FloatBreaks                               $inside
     * @param list<array{0: float, 1: float, 2?: true}> $continuous The blank intervals inside it, see floatBreakPoints()
     * @param list<array{float, float, float}>          $segments   See floatBreaks()
     * @param float                                     $extent     How much longer than its margin box it is in this layout, by the last of them
     *
     * @return array{list<float>, list<array{float, float}>, list<float>} Also where what it holds goes on at the start of a column
     */
    private static function floatFlowBreaks(array $inside, array $continuous, array $segments, float $extent): array
    {
        // how much lower the layout before moved what it holds past a position, or just before it
        $lower = static function (float $at, bool $past) use ($segments): float {
            for ([$low, $high] = [0, \count($segments)]; $low < $high;) {
                $middle = ($low + $high) >> 1;
                ($past ? $segments[$middle][2] <= $at + 1e-6 : $segments[$middle][2] < $at - 1e-6) ? $low = $middle + 1 : $high = $middle;
            }
            $lower = $segments[$low - 1][1] ?? 0.0;

            return \INF === $lower ? 0.0 : $lower;
        };
        // where a position is then: its own end, the first of its breaks, is that of a fixed height where the layout put it,
        // longer or shorter by the space its breaks leave, unlike what it holds, which may overflow it
        $end = $segments && $inside[8] ? $inside[1][0] ?? null : null;
        $move = static fn (float $at, bool $past): float => null !== $end && abs($at - $end) <= 1e-6 ? $at + $extent : $at + $lower($at, $past);
        $within = self::insideRanges($inside[1], $inside[2]);
        $breaks = $areas = $starts = [];
        foreach ($inside[1] as $index => $break) {
            if (!$within[$index]) {
                $breaks[] = $move($break, false);
            }
        }
        foreach ($continuous as [$start, $end]) {
            $areas[] = [$move($start, true), $move($end, false)];
        }
        foreach ($segments as [$start, $moved, $cut]) {
            if ($moved > 1e-6 && \INF !== $moved) {
                $breaks[] = $starts[] = $start;
                $areas[] = [$move($cut, false), $start];
            }
        }

        return [$breaks, $areas, $starts];
    }

    /**
     * How tall the end borders and paddings of a box are, which, like Chrome, no column break cuts: when they do not fit in
     * the column where its content box ends, the column ends there and they go on in the next. Those of a box that clones
     * them are in each of its columns.
     *
     * @param array<string, string> $style
     */
    private static function unbrokenEnd(array $style): float
    {
        if ('clone' === strtolower($style['box-decoration-break'] ?? $style['-webkit-box-decoration-break'] ?? 'slice')) {
            return 0.0;
        }

        return (float) ($style['border-bottom-width'] ?? 0) + (float) ($style['padding-bottom'] ?? 0);
    }

    /**
     * Whether a box has a fixed height: one that its layout resolved, as a length or a percentage, which an intrinsic size
     * keyword like fit-content is not, no more than a percentage that the layout took as auto, which its style then holds.
     *
     * @param array<string, string> $style
     */
    private function fixedHeight(array $style): bool
    {
        return 'auto' !== ($style['height'] ?? 'auto') && null !== $this->units->length($style['height'], 0.0, $this->units->font($style, []), 'height', true);
    }

    /**
     * Whether a box has a minimum height, which may make it taller than what it holds: one that resolves past zero, however
     * it is written.
     *
     * @param array<string, string> $style
     */
    private function minimumHeight(array $style): bool
    {
        $minimum = $style['min-height'] ?? 'auto';

        return 'auto' !== $minimum && 0.0 < ($this->units->length($minimum, 0.0, $this->units->font($style, []), 'min-height', true) ?? 0.0);
    }

    /**
     * Whether a box is a float of an element that the next column may take: a monolithic one, which no break cuts.
     *
     * @phpstan-assert-if-true \Dom\Element $fragment->node
     */
    private static function pushable(Fragment $fragment): bool
    {
        return 'none' !== ($fragment->style['float'] ?? 'none') && null === $fragment->pseudoElement && $fragment->node instanceof \Dom\Element && self::monolithic($fragment);
    }

    /**
     * Whether a box is monolithic, as Chrome keeps whole: a replaced element, a scroll container, or one avoiding breaks.
     */
    private static function monolithic(Fragment $fragment): bool
    {
        return self::replacedOrScrolled($fragment) || \in_array($fragment->style['break-inside'] ?? 'auto', ['avoid', 'avoid-column'], true);
    }

    /**
     * Whether a box, or the box of its element that it holds alone, is replaced or a scroll container, which no break cuts,
     * unlike one avoiding breaks, which Chrome breaks when no column holds it. Like Chrome, an image that shows its
     * alternative text instead is replaced too.
     */
    private static function replacedOrScrolled(Fragment $fragment): bool
    {
        $own = 1 === \count($fragment->children) && $fragment->children[0]->node === $fragment->node ? $fragment->children[0] : $fragment;

        return null !== $own->image || null !== $own->content || null !== $own->scroll || $own->node instanceof \Dom\HTMLElement && 'img' === $own->node->localName && null === $own->pseudoElement;
    }

    /**
     * Whether a box holds blocks in a box of its own, whose content width the percentages of their margins resolve against.
     */
    private static function container(Fragment $fragment): bool
    {
        return !\in_array(self::display($fragment) ?? 'inline', ['inline', 'line-break', 'contents'], true);
    }

    /**
     * The display of a box, which, like Chrome, a float blockifies: an inline-block or an empty span that floats breaks as a block.
     */
    private static function display(Fragment $fragment): ?string
    {
        $display = $fragment->style['display'] ?? null;

        return 'none' === ($fragment->style['float'] ?? 'none') ? $display : match ($display) {
            'inline', 'inline-block', 'ruby' => 'block',
            'inline-flex' => 'flex',
            'inline-grid' => 'grid',
            'inline-table' => 'table',
            default => $display,
        };
    }

    /**
     * The part of its line box an atomic inline takes in the flow: its margin box, with, when its margins move that box out
     * of its border box, the point it aligns on its line by, which is in that line. A float, which no line aligns, takes its
     * margin box, like Chrome, from its top however its margins move its border box.
     *
     * @param array{float, float, float, float} $margin
     *
     * @return array{float, float}
     */
    private static function marginBox(Fragment $fragment, float $top, array $margin): array
    {
        $bottom = $top + $fragment->bounds->height;
        $start = $top - $margin[0];
        $end = $bottom + $margin[2];
        if ('none' !== ($fragment->style['float'] ?? 'none')) {
            return [$start, max($start, $end)];
        }
        if ($start < $bottom && $end > $top && $end > $start || $bottom <= $top && $end >= $start) {
            return [$start, $end];
        }
        $at = match ($fragment->style['vertical-align'] ?? 'baseline') {
            'top', 'text-top' => $start,
            // just above the end of the line, where its margin box ends
            'bottom', 'text-bottom' => $end - 1e-3,
            'middle' => ($top + $bottom) / 2,
            default => $top + LineMetrics::inlineBaselineOffset($fragment, $margin[2]),
        };

        return $end < $start ? [$at, $at] : [min($start, $at), max($end, $at)];
    }

    /**
     * Whether a fragment is an atomic inline, an inline scrolled box, or the box of the element of one, which holds it alone.
     */
    private static function atomicInline(Fragment $fragment): bool
    {
        // a float is blockified, unless it is replaced
        $atomic = static fn (Fragment $part): bool => InlineFormatting::atomicInline($part) && (null !== $part->image || null !== $part->content || 'none' === ($part->style['float'] ?? 'none')) || null !== $part->scroll && 'inline' === ($part->style['display'] ?? 'inline') && '1' === ($part->style['-renderer-atomic-inline'] ?? null);

        return $atomic($fragment) || null !== $fragment->node && 1 === \count($fragment->children) && $fragment->children[0]->node === $fragment->node && $atomic($fragment->children[0]);
    }

    /**
     * @param float                                                    $end      The end of the column in the flow, which a piece continuing in the next column reaches
     * @param float                                                    $shift    How far the cloned edges before it move the piece down
     * @param \WeakMap<Fragment, array{list<float>, list<float>}>|null $index
     * @param \WeakMap<\Dom\Element, list<FloatSegment>>|null          $segments The parts of the floats that the columns break apart from the flow, see floatBreaks()
     * @param \Dom\Element|null                                        $cut      The float whose segment an ancestor applied, which the boxes of its element inside do not apply again
     * @param float                                                    $behind   How much lower than in the flow what a float holds goes at most, which the boxes around it, outside it, are read that much before
     * @param array<string, float>                                     $resumed  How far from each side of their containing block the floats that go on in the column reach there, see resumedFloat()
     */
    private function columnFragment(FormattingContextHostInterface $host, Fragment $fragment, float $from, float $to, float $end = \INF, float $shift = 0.0, bool $first = false, float $floor = -\INF, float $ceil = \INF, float $relative = 0.0, ?Fragment $container = null, ?\WeakMap $index = null, ?\WeakMap $segments = null, ?\Dom\Element $cut = null, float $behind = 0.0, array &$resumed = []): ?Fragment
    {
        $bounds = $fragment->bounds;
        // A positioned box is in the one column where it is in the flow, like the lines, which relative offsets do not move
        if (null !== $fragment->topLayer || $host->isPositioned($fragment)) {
            $y = $bounds->y - $relative;

            return $floor - 1e-6 <= $y && $y < $ceil - 1e-6 ? $fragment : null;
        }
        $style = $fragment->style;
        $display = self::display($fragment);
        $outer = $relative;
        $relative += (float) ($style['-renderer-relative-y'] ?? 0.0);
        // An empty inline box is on one line, where its middle is, or the baseline of its line when it is aligned with the top
        // or bottom of the line, which it can reach past
        if (!$fragment->children && $bounds->height > 0.0 && 'inline' === ($display ?? 'inline') && null === $fragment->text && !self::atomicInline($fragment)) {
            $middle = $bounds->y - $relative + (isset($style['-renderer-line-baseline']) && \in_array($style['vertical-align'] ?? 'baseline', ['top', 'bottom'], true) ? (float) $style['-renderer-line-baseline'] - (float) ($style['-renderer-relative-y'] ?? 0.0) : $bounds->height / 2);

            return $floor <= $middle && $middle < $ceil ? $fragment : null;
        }
        // Like Chrome, a text or an atomic inline is monolithic: a break across what overflows its line leaves it whole in the
        // column of that line, where the top of its margin box is in the flow, which its relative offset does not move
        // A float that is replaced or scrolls, which a break does not cut either, overflows the column where it starts, like Chrome
        if (null !== $fragment->text || self::atomicInline($fragment) || 'none' !== ($style['float'] ?? 'none') && self::replacedOrScrolled($fragment)) {
            $start = $bounds->y - $relative;
            if (null === $fragment->text && (isset($style['margin']) || isset($style['margin-top']) || isset($style['margin-bottom']))) {
                $start = self::marginBox($fragment, $start, $this->units->edges($style, 'margin', $container?->getContentBox()->width ?? 0.0, $this->units->font($style, [])))[0];
            }

            return $floor - 1e-6 <= $start && $start < $ceil - 1e-6 ? $fragment : null;
        }
        // A box is cut where it is in the flow, and keeps its relative offset from there
        $y = $bounds->y - $relative;
        $top = max($from, $y);
        $bottom = min($to, $y + $bounds->height);
        // Like Chrome, an empty box, like those of an inline before and after the blocks it holds, stays at the end of a
        // column rather than move to the start of the next one
        $outside = $bottom <= $top && !($bounds->height <= 0.0 && ($from < $y || $first && $from <= $y) && $y <= $to);
        if ($outside && (null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || \in_array($display ?? '', ['inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid'], true))) {
            return null;
        }
        $clone = 'clone' === strtolower($style['box-decoration-break'] ?? $style['-webkit-box-decoration-break'] ?? 'slice') && \in_array($display ?? '', ['block', 'flow-root', 'list-item'], true);
        $inner = $clone && !$outside && $top > $y ? (float) ($style['border-top-width'] ?? 0) + (float) ($style['padding-top'] ?? 0) : 0.0;
        $children = [];
        $room = $clone && $bottom < $y + $bounds->height - 1e-9 ? $end - (float) ($style['border-bottom-width'] ?? 0) - (float) ($style['padding-bottom'] ?? 0) : $end;
        // What a float that the columns break apart from the flow holds is cut at its own breaks, lower than in the flow
        [$cutFrom, $cutTo, $cutFloor, $cutCeil, $lower, $goesOn, $resumes] = [$from, $to, $floor, $ceil, 0.0, true, false];
        if ($fragment->node instanceof \Dom\Element && null === $fragment->pseudoElement && $fragment->node !== $cut && isset($segments[$fragment->node]) && null !== $segment = self::floatSegment($segments[$fragment->node], $from)) {
            $cut = $fragment->node;
            // which, when no break of it fits, overflows its column, and is in none after its end
            [$start, $stop, $lower, $goesOn, $resumes] = $segment;
            if (\INF === $lower) {
                return null;
            }
            // and the last piece of one of a fixed height, like Chrome, holds what overflows it down to the end of its column, past
            // where the flow there ends when what it holds is lower than the flow, see floatBreaks()
            // and a piece that goes on ends with its column, before where the flow breaks when a monolithic line makes that longer,
            // or where it is cut past that, after a box that does not break
            $bottom = $goesOn ? min($bottom, max($end, $stop + $lower, $top)) : $bottom;
            [$cutFrom, $cutTo, $cutFloor, $cutCeil] = [$from - $lower, \INF === $stop ? ($this->fixedHeight($style) ? max($to, $end) : $to) - $lower : $stop, max($floor - $lower, $start), \INF === $stop ? $ceil - $lower : $stop];
        }
        [$firstChild, $lastChild] = self::columnWindow($index, $fragment, min($cutFrom, $cutFloor) - $behind + $relative, max($cutTo, $cutCeil) + $relative);
        foreach (\array_slice($fragment->children, $firstChild, $lastChild - $firstChild + 1) as $child) {
            if (null !== $part = $this->columnFragment($host, $child, $cutFrom, $cutTo, $room - $lower, $shift + $inner, $first, $cutFloor, $cutCeil, $relative, self::container($fragment) ? $fragment : $container, $index, $segments, $cut, $behind, $resumed)) {
                $children[] = $inner + $lower ? $host->translate($part, 0.0, $inner + $lower) : $part;
                $inner += $this->columnClonedChrome($host, $child, $cutFrom, true, $relative, $index);
            }
        }
        // An inline box none of whose content is in the column is not in it either
        if (!$children && ($outside || $fragment->children && \in_array($display ?? 'inline', ['inline', 'ruby'], true))) {
            return null;
        }
        if ($outside) {
            // Visible overflow can continue after its owner's border box has ended.
            // Keep the semantic carrier and effects, without repeating its own decoration.
            foreach (['top', 'right', 'bottom', 'left'] as $edge) {
                $style['border-'.$edge.'-width'] = '0';
            }
            $style['background'] = $style['background-image'] = 'none';
            $style['background-color'] = 'transparent';

            $piece = new Fragment($fragment->node, new Rect($bounds->x, $top + $relative, $bounds->width, 0.0), $style, null, $children, null, $fragment->transform, [], null, $fragment->pseudoElement, $fragment->topLayer, null, null, $fragment->anchor, null, null, null, null, null, $fragment->clip, $fragment->mask, $fragment->paintOrder);

            return $resumes ? $this->resumedFloat($host, $piece, $container, $resumed) : $piece;
        }
        if ($top > $y && !$clone) {
            $style['border-top-width'] = '0';
        }
        if ($bottom < $y + $bounds->height && !$clone) {
            $style['border-bottom-width'] = '0';
        }
        $height = $bottom - $top + $this->columnClonedChrome($host, $fragment, $from, true, $outer, $index) + $this->columnClonedChrome($host, $fragment, $to, false, $outer, $index);
        // A box that goes on past where the flow breaks reaches the end of its column, unless, like Chrome, it is a float that
        // the columns break apart from the flow, as tall as what it holds, that ends in this column, or a box broken before its
        // end borders and paddings, which ends with what it holds
        if ($bottom < $y + $bounds->height - 1e-9) {
            $height = $this->brokenBeforeEnd($fragment, $relative, $cutTo, $index) ? $height - $bottom + $top + $cutTo - max($cutFrom, $y) : max($height, ($goesOn || $this->fixedHeight($style) ? $end : min($end, $y + $bounds->height)) - $top - $shift);
        }

        $piece = $fragment->with(bounds: new Rect($bounds->x, $top + $relative, $bounds->width, $height), style: $style, children: $children);

        return $resumes ? $this->resumedFloat($host, $piece, $container, $resumed) : $piece;
    }

    /**
     * Like Chrome, which places the floats that go on from a column before at the start of the next, side by side, a float
     * there is against the side of its containing block, past those before it that take room in the column.
     *
     * @param array<string, float> $resumed See columnFragment()
     */
    private function resumedFloat(FormattingContextHostInterface $host, Fragment $piece, ?Fragment $container, array &$resumed): Fragment
    {
        if (null === $container) {
            return $piece;
        }
        $style = $piece->style;
        $right = 'right' === ($style['float'] ?? 'left');
        $content = $container->getContentBox();
        [, $marginRight, , $marginLeft] = $this->units->edges($style, 'margin', $content->width, $this->units->font($style, []));
        $key = spl_object_id($container).($right ? 'r' : 'l');
        $reach = $resumed[$key] ?? 0.0;
        $x = $right ? $content->x + $content->width - $reach - $marginRight - $piece->bounds->width : $content->x + $reach + $marginLeft;
        if ($piece->bounds->height > 0.0) {
            $resumed[$key] = $reach + $marginLeft + $piece->bounds->width + $marginRight;
        }

        return abs($x - $piece->bounds->x) > 1e-9 ? $host->translate($piece, $x - $piece->bounds->x, 0.0) : $piece;
    }
}
