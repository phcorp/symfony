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
 * @internal
 */
final class MulticolLayout
{
    private const FONT_PROPERTIES = ['font-family' => true, 'font-size' => true, 'font-weight' => true, 'font-style' => true, 'font-variant-caps' => true, 'font-variant-numeric' => true, 'font-variant-position' => true, 'line-height' => true];

    /**
     * How many times at least and at most the flow of a row of columns is laid out again with the floats it pushes to the
     * next column: each pass lays out the whole row.
     */
    private const FLOAT_PUSHES = [3, 10];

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

    public function columns(FormattingContextHostInterface $host, array $boxes, float $x, float $y, float $width, float $height, array $style, FontStyle $font, float $verticalChrome, array $specification, float $gutterBlock = 0.0): array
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
                $fragment = $host->place(new Box(null, 'flow-root', [], $segment), $x, $y + $offset, $width, $height, $style, $width);
                array_push($children, ...$fragment->children);
                $offset += $fragment->bounds->height;
                continue;
            }
            $pushed = [];
            $kept = false;
            // Like Chrome, a float that does not fit in the rest of its column starts the next one: the flow is laid out again
            // with it pushed there, a bounded number of times, after which the floats that still do not fit are kept whole
            for ($pushes = 0;; ++$pushes) {
                // Its lines are those of the multi-column box, whose orphans and widows they keep
                $fragment = $host->place(new Box(null, 'flow-root', array_intersect_key($style, ['orphans' => true, 'widows' => true]), $segment), 0.0, 0.0, $columnWidth, $height, $style, $columnWidth);
                $total = max($fragment->bounds->height, $this->columnFlowBottom($host, $fragment) - $fragment->bounds->y);
                $flowBreaks = [0.0, $total];
                $forced = $flowBlocked = $forbidden = $areas = $clones = $floats = $paragraphs = [];
                $this->columnBreaks($fragment, $flowBreaks, $forced, $flowBlocked, $forbidden, $areas, $clones, $floats, $paragraphs);
                [$orphaned, $widowed, $orphanedInRun] = self::lineRules($paragraphs);
                $flowBottom = array_reduce($fragment->children, fn (float $bottom, Fragment $child): float => max($bottom, $this->columnFlowBottom($host, $child)), 0.0) - $fragment->bounds->y;
                /** @var \WeakMap<Fragment, array{list<float>, list<float>}> $reach */
                $reach = new \WeakMap();
                $this->columnIndex($host, $fragment, $fragment, $reach);
                $resume = fn (float $at): float => $this->columnChildrenStart($host, $fragment, $at, 0.0, $fragment, $reach) ?? $total;
                $extent = static function (float $from, float $to) use ($flowBottom, $clones): float {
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
                $breaks = $flowBreaks;
                $blocked = $flowBlocked;
                foreach ($floats as [$top, $bottom, $element, $runs]) {
                    // a float pushed to the next column holds no break, nor does one that would start it, or at last any no break cuts
                    if (isset($pushed[spl_object_id($element)]) || $kept && null === $runs) {
                        $blocked[] = [$top, $bottom, true];
                    }
                }
                $limit = $this->units->length($style['height'] ?? $style['max-height'] ?? 'auto', $height, $font, 'height', true);
                if (null !== $limit) {
                    $limit = max(0.0, $limit - ('border-box' === ($style['box-sizing'] ?? '') ? $verticalChrome : $gutterBlock) - $offset);
                    // Like Chrome, a box that avoids breaks inside it breaks when no column holds it
                    $blocked = array_values(array_filter($blocked, static fn (array $range): bool => !isset($range[2]) || $range[1] - $range[0] <= $limit + 1e-9));
                    $forbidden = self::heldWidows($forbidden, $paragraphs, $limit);
                }
                $continuous = $this->columnBlankIntervals($areas, $blocked, $forbidden);
                $inside = self::insideRanges($breaks, $blocked);
                // and, by the same sweep, on the margins around a forced break, or at a point where no break may come
                $around = self::insideRanges($breaks, array_map(static fn (array $pair): array => [min($pair) - 2e-9, max($pair) + 2e-9], array_values(array_filter($forced, \is_array(...)))));
                $near = self::insideRanges($breaks, array_map(static fn (float $point): array => [$point - 2e-9, $point + 2e-9], $forbidden));
                $soft = [];
                $breaks = array_values(array_filter(
                    $breaks,
                    static function (float $at, int $index) use ($inside, $around, $near, &$soft): bool {
                        if ($inside[$index] || $around[$index]) {
                            return false;
                        }
                        if ($near[$index]) {
                            $soft[] = $at;

                            return false;
                        }

                        return true;
                    },
                    \ARRAY_FILTER_USE_BOTH,
                ));
                // Like Chrome, the columns before a spanner are balanced whatever column-fill says, and those of any row hold what
                // the rows above leave of the height
                $fill = 'auto' === ($style['column-fill'] ?? 'balance') && (null === $lastSpanner || $index > $lastSpanner) ? $this->units->length($style['height'] ?? $style['max-height'] ?? 'auto', $height, $font, 'height', true) : null;
                if (null !== $fill) {
                    $fill = max(0.0, $fill - ('border-box' === ($style['box-sizing'] ?? '') ? $verticalChrome : $gutterBlock) - $offset);
                }
                $balanced = $overflow = 0.0;
                // Balancing searches the height at which the columns hold the flow, which would not be monotonic with orphans counted per
                // column: these count from the start of their run there
                $parts = ColumnGeometry::partition($total, $count, $breaks, $forced, $fill, false, $continuous, $resume, $extent, $balanced, orphaned: null === $fill ? $orphanedInRun : $orphaned, widowed: $widowed);
                if (null !== $limit && $limit > 0 && array_any($parts, static fn (array $part): bool => $extent(...$part) > $limit + 1e-9)) {
                    $parts = ColumnGeometry::partition($total, $count, $breaks, $forced, $limit, true, $continuous, $resume, $extent, soft: $soft, orphaned: $orphaned, widowed: $widowed);
                    // Like Chrome, columns that the content overflows are as tall as the height they are limited to
                    $fill = $overflow = $limit;
                }
                $usedHeight = !$parts ? 0.0 : (null === $fill ? $balanced : max($overflow, ...array_map(static fn (array $part): float => $extent(...$part), $parts)));
                // A piece going on in the next column reaches the end of its column, which a height sets, and a max-height does not
                $columnEnd = null !== $fill && 'auto' !== ($style['height'] ?? 'auto') ? $fill : $usedHeight;
                // One float is pushed a pass, and none twice: each end of a column may take one, at most one per float
                $pushLimit = min(self::FLOAT_PUSHES[1], max(self::FLOAT_PUSHES[0], min(\count($floats), $count - 1)));
                if ($kept || !$this->pushFloats($floats, $parts, $pushed, $pushes < $pushLimit)) {
                    break;
                }
                $kept = $pushes >= $pushLimit;
            }
            $this->placements->releaseFloats($pushed);
            foreach ($parts as $column => [$from, $to]) {
                $physicalColumn = 'rtl' === ($style['direction'] ?? 'ltr') ? $count - 1 - $column : $column;
                $pieces = [];
                $shift = 0.0;
                // A piece that is never cut is in the column whose end follows where it is in the flow
                $floor = $column > 0 ? $parts[$column - 1][1] : -\INF;
                $ceil = $column < \count($parts) - 1 ? $to : \INF;
                [$first, $last] = self::columnWindow($reach, $fragment, min($from, $floor), max($to, $ceil));
                for ($child = $first; $child <= $last; ++$child) {
                    if (null !== $piece = $this->columnFragment($host, $fragment->children[$child], $from, $to, $from + $columnEnd, $shift, 0 === $column, $floor, $ceil, 0.0, $fragment, $reach)) {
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

    private function columnFlowBottom(FormattingContextHostInterface $host, Fragment $fragment, float $relative = 0.0): float
    {
        if (null !== $fragment->topLayer || $host->isPositioned($fragment)) {
            return 0.0;
        }
        $relative += (float) ($fragment->style['-renderer-relative-y'] ?? 0.0);
        // The empty boxes of an empty line keep their vertical alignment below its top, outside the flow
        $bottom = 0.0 === $fragment->bounds->height && 'inline' === ($fragment->style['display'] ?? null) && null === $fragment->text ? -\INF : $fragment->bounds->y + $fragment->bounds->height - $relative;
        if (null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || \in_array($fragment->style['display'] ?? '', ['inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid'], true)) {
            return $bottom;
        }
        foreach ($fragment->children as $child) {
            $bottom = max($bottom, $this->columnFlowBottom($host, $child, $relative));
        }

        return $bottom;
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
        $bounds = array_map(static fn (array $range): array => [$range[0] + 1e-9, $range[1] - 1e-9], $ranges);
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
     * @param list<array{float, float}>                 $areas
     * @param list<array{0: float, 1: float, 2?: true}> $blocked
     * @param list<float>                               $forbidden
     *
     * @return list<array{float, float}>
     */
    private function columnBlankIntervals(array $areas, array $blocked, array $forbidden): array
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

        // Keep orphan and widow restrictions authoritative at the ends of blank areas.
        sort($forbidden, \SORT_NUMERIC);
        $point = 0;
        $allowed = [];
        foreach ($intervals as [$from, $to]) {
            while (isset($forbidden[$point]) && $forbidden[$point] < $from - 1e-9) {
                ++$point;
            }
            if (!isset($forbidden[$point]) || $forbidden[$point] > $to + 1e-9) {
                $allowed[] = [$from, $to];
            }
        }

        return $allowed;
    }

    /**
     * @param list<float>                                                                 $breaks
     * @param list<float|array{float, float}>                                             $forced
     * @param list<array{0: float, 1: float, 2?: true}>                                   $blocked
     * @param list<float>                                                                 $forbidden
     * @param list<array{float, float}>                                                   $areas
     * @param list<array{float, float, \Dom\Element, list<array{list<float>, int}>|null}> $floats       The margin boxes of the floats that the next column may take, with the line ends of each run of lines of one that columns break and its orphans
     * @param list<array{list<float>, int, int}>                                          $paragraphs   The line ends of each run of lines of the flow, with its orphans and widows
     * @param bool                                                                        $fragmentable Whether the fragment is in a flow that columns break, rather than in a box they keep whole
     * @param int|null                                                                    $float        The float the fragment is in, whose lines Chrome breaks apart from those of the flow: its index in $floats, or -1 for one whose lines are not counted
     */
    private function columnBreaks(Fragment $fragment, array &$breaks, array &$forced, array &$blocked, array &$forbidden, array &$areas, array &$clones, array &$floats, array &$paragraphs, float $relative = 0.0, float $containingWidth = 0.0, bool $fragmentable = true, ?int $float = null): void
    {
        $ownFloat = 'none' !== ($fragment->style['float'] ?? 'none');
        $float = $ownFloat ? -1 : $float;
        $parentRelative = $relative;
        $relative += (float) ($fragment->style['-renderer-relative-y'] ?? 0.0);
        $top = $fragment->bounds->y - $relative;
        $bottom = $top + $fragment->bounds->height;
        $breaks[] = $bottom;
        $style = $fragment->style;
        if (('auto' !== ($style['height'] ?? 'auto') || !\in_array($style['min-height'] ?? 'auto', ['auto', '0', '0px'], true)) && \in_array($style['display'] ?? '', ['block', 'flow-root', 'list-item'], true)) {
            $areas[] = [$top, $bottom];
        }
        if ('clone' === strtolower($style['box-decoration-break'] ?? $style['-webkit-box-decoration-break'] ?? 'slice') && \in_array($style['display'] ?? '', ['block', 'flow-root', 'list-item'], true)) {
            $clones[] = [$top, $bottom, (float) ($style['border-top-width'] ?? 0) + (float) ($style['padding-top'] ?? 0), (float) ($style['border-bottom-width'] ?? 0) + (float) ($style['padding-bottom'] ?? 0)];
        }
        // A float that the next column may take holds no break once it is pushed there or kept whole, which the caller says
        if ($floating = $fragmentable && self::pushable($fragment)) {
            $floats[] = [...self::marginBox($fragment, $top, $this->units->edges($style, 'margin', $containingWidth, $this->units->font($style, []))), $fragment->node, null];
            // one that is replaced or scrolls is never cut either: what it holds, like the alternative text of an image, has no break
            if (self::replacedOrScrolled($fragment)) {
                return;
            }
        } elseif ($ownFloat && $fragmentable && null === $fragment->pseudoElement && $fragment->node instanceof \Dom\Element) {
            // Like Chrome, a float that columns break keeps its orphans for the breaks inside it: the next column takes one
            // whose first lines in its column are fewer
            $floats[] = [...self::marginBox($fragment, $top, $this->units->edges($style, 'margin', $containingWidth, $this->units->font($style, []))), $fragment->node, []];
            $float = array_key_last($floats);
        }
        $blockedCount = \count($blocked);
        // A marker is on a line, which no column break cuts, like text, also when it is drawn as a shape
        if (null !== $fragment->text || null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || 'marker' === $fragment->pseudoElement || \in_array($style['display'] ?? '', ['flex', 'grid'], true) || self::atomicInline($fragment)) {
            // An atomic inline holds its line through its margin box: what overflows that line, like Chrome, a break may cut
            $range = self::atomicInline($fragment) && (isset($style['margin']) || isset($style['margin-top']) || isset($style['margin-bottom'])) ? self::marginBox($fragment, $top, $this->units->edges($style, 'margin', $containingWidth, $this->units->font($style, []))) : [$top, $bottom];
            // a float, like a box avoiding breaks, which it may still break when it is too tall for a column
            if (!$floating) {
                $blocked[] = 'none' !== ($style['float'] ?? 'none') && self::atomicInline($fragment) ? [...$range, true] : $range;
            }
            // and, monolithic, holds no break, nor do its replaced content and lines
            if (self::atomicInline($fragment)) {
                return;
            }
        } elseif (!$floating && \in_array($style['break-inside'] ?? 'auto', ['avoid', 'avoid-column'], true)) {
            // which it may still break when it is too tall for a column
            $blocked[] = [$top, $bottom, true];
        }
        // The floats of a box kept whole stay in it
        $fragmentable = $fragmentable && !$floating && $blockedCount === \count($blocked) && \in_array($style['display'] ?? 'inline', ['block', 'flow-root', 'list-item', 'inline'], true);
        $base = $fragment->getContentBox()->width;
        // Percentages of margins resolve against the content width of the containing block
        $width = self::container($style) ? $base : $containingWidth;
        if (\in_array($style['display'] ?? '', ['block', 'flow-root', 'list-item'], true)) {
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
            foreach ($runs as [$lines, $breakLines]) {
                $ends = ColumnGeometry::lineEnds($lines, $breakLines);
                // A break may come at the end of each line box, which the margin box of an atomic inline may take past its other items
                array_push($breaks, ...$ends);
                // Like Chrome, a break leaves widows lines after it in the box unless both these and orphans cannot be, and
                // orphans lines before it in its column, which the caller tells
                $widows = $orphans + (int) ($style['widows'] ?? 2) > \count($ends) ? 1 : max(1, (int) ($style['widows'] ?? 2));
                foreach ($ends as $index => $end) {
                    if ($index < \count($ends) - 1 && \count($ends) - $index - 1 < $widows) {
                        $forbidden[] = $end;
                    }
                }
                // The lines of a float, which may end where those of the flow beside it do, leave the flow its own orphans and widows
                if (null === $float && \count($ends) > 1 && ($orphans > 1 || $widows > 1)) {
                    $paragraphs[] = [$ends, $orphans, $widows];
                } elseif (0 <= $float && \count($ends) > 1 && $orphans > 1 && isset($floats[$float])) {
                    $entry = $floats[$float];
                    $entry[3] = [...$entry[3] ?? [], [$ends, $orphans]];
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
            // The end of a box stays with its last content, unless, like Chrome, the box goes on past it: the spacing below the rows of a table does not
            $last = max(array_map(static fn (Fragment $child): float => $edges($child)[1], $fragment->children));
            if ($last >= $bottom - $end - 1e-6 || \in_array($style['display'] ?? '', ['table', 'inline-table'], true)) {
                $forbidden[] = $last;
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
            $this->columnBreaks($child, $breaks, $forced, $blocked, $forbidden, $areas, $clones, $floats, $paragraphs, $relative, $width, $fragmentable, $float);
        }
    }

    /**
     * Where the content after a position starts, past the margins that end at an unforced break.
     *
     * @param \WeakMap<Fragment, array{list<float>, list<float>}>|null $index
     */
    private function columnContentStart(FormattingContextHostInterface $host, Fragment $fragment, float $at, float $relative = 0.0, ?Fragment $container = null, ?\WeakMap $index = null): ?float
    {
        if (null !== $fragment->topLayer || $host->isPositioned($fragment)) {
            return null;
        }
        $style = $fragment->style;
        // Where it is in the flow, which its relative offset does not move
        $relative += (float) ($style['-renderer-relative-y'] ?? 0.0);
        $top = $fragment->bounds->y - $relative;
        $bottom = $top + $fragment->bounds->height;
        // A marker starts its line, as text does, also when it is drawn as a shape
        $atomic = null !== $fragment->text || null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || 'marker' === $fragment->pseudoElement || \in_array($style['display'] ?? '', ['flex', 'grid'], true) || self::atomicInline($fragment);
        // and an atomic inline starts it with its margin box, which a break before that line keeps whole, like Chrome
        if (self::atomicInline($fragment) && (isset($style['margin']) || isset($style['margin-top']) || isset($style['margin-bottom']))) {
            $start = self::marginBox($fragment, $top, $this->units->edges($style, 'margin', $container?->getContentBox()->width ?? 0.0, $this->units->font($style, [])))[0];
            $top = min($top, $start);
            $bottom = max($bottom, $start);
        }
        if ($bottom <= $at + 1e-9) {
            // Only visible overflow continues past the end of its box
            return $atomic ? null : $this->columnChildrenStart($host, $fragment, $at, $relative, self::container($style) ? $fragment : $container, $index);
        }
        if (!$fragment->children || $atomic) {
            return max($top, $at);
        }
        if ($top >= $at - 1e-9 && (float) ($style['border-top-width'] ?? 0) + (float) ($style['padding-top'] ?? 0) > 0) {
            return $top;
        }
        $start = $this->columnChildrenStart($host, $fragment, $at, $relative, self::container($style) ? $fragment : $container, $index);
        if (null !== $start || $top >= $at - 1e-9) {
            return $start ?? $top;
        }

        return (float) ($style['border-bottom-width'] ?? 0) + (float) ($style['padding-bottom'] ?? 0) > 0 || 'auto' !== ($style['height'] ?? 'auto') ? $at : null;
    }

    /**
     * Where the children of a box start in the flow after a break: those before it and their content end above it, and the
     * content of a child starts below where it reaches, so that a column reads the children near its start only.
     *
     * @param \WeakMap<Fragment, array{list<float>, list<float>}>|null $index
     */
    private function columnChildrenStart(FormattingContextHostInterface $host, Fragment $fragment, float $at, float $relative, ?Fragment $container, ?\WeakMap $index): ?float
    {
        [$first, $last, $lows] = self::columnWindow($index, $fragment, $at + $relative, \INF);
        $start = null;
        for ($child = $first; $child <= $last && (null === $start || null === $lows || $lows[$child] - $relative <= $start + 1e-3); ++$child) {
            if (null !== $part = $this->columnContentStart($host, $fragment->children[$child], $at, $relative, $container, $index)) {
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
                [$start, $end] = $this->columnIndex($host, $child, self::container($style) ? $child : $container, $index);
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
        if ('clone' === strtolower($style['box-decoration-break'] ?? $style['-webkit-box-decoration-break'] ?? 'slice') && \in_array($style['display'] ?? '', ['block', 'flow-root', 'list-item'], true)) {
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
     * Like Chrome, the widows of a run that no column holds do not forbid the breaks before them.
     *
     * @param list<float>                        $forbidden
     * @param list<array{list<float>, int, int}> $paragraphs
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
     * whether a break leaves too few lines after the start of its run.
     *
     * @param list<array{list<float>, int, int}> $paragraphs
     *
     * @return array{(\Closure(float, float): bool)|null, (\Closure(float, float, float): ?float)|null, (\Closure(float, float): bool)|null}
     */
    private static function lineRules(array $paragraphs): array
    {
        if (!$paragraphs) {
            return [null, null, null];
        }
        // Each line end inside a run, by its exact value, with its run and index
        $lines = [];
        foreach ($paragraphs as $run => [$ends]) {
            for ($index = \count($ends) - 2; $index >= 0; --$index) {
                $lines[\sprintf('%.17g', $ends[$index])] = [$run, $index];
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
        $orphaned = static function (float $from, float $at, bool $inRun = false) use ($lines, $paragraphs, $first): bool {
            if (null === [$run, $index] = $lines[\sprintf('%.17g', $at)] ?? null) {
                return false;
            }
            [$ends, $orphans] = $paragraphs[$run];

            return $index - ($inRun ? 0 : $first($ends, $from)) + 1 < $orphans;
        };
        // Like Chrome, a break that leaves too few lines after it moves up to leave widows lines, as far as the orphans lines
        // it leaves in its column let it, when the widows fit in a column
        $widowed = static function (float $from, float $at, float $height) use ($lines, $paragraphs, $first): ?float {
            if (null === [$run, $index] = $lines[\sprintf('%.17g', $at)] ?? null) {
                return null;
            }
            [$ends, $orphans, $widows] = $paragraphs[$run];
            $last = \count($ends) - 1;
            if ($last - $index >= $widows || $ends[$last] - $ends[$last - $widows] > $height + 1e-9) {
                return null;
            }
            $moved = max($last - $widows, $first($ends, $from) + $orphans - 1);

            return $moved < $index ? $ends[$moved] : null;
        };

        return [$orphaned, $widowed, static fn (float $from, float $at): bool => $orphaned($from, $at, true)];
    }

    /**
     * Pushes to the next column the first float that runs past the end of its column without starting it, as Chrome does
     * with a box that no break cuts, or with one whose first lines there are fewer than its orphans: the floats after it move
     * with it, so the flow is laid out again before the next one.
     *
     * @param list<array{float, float, \Dom\Element, list<array{list<float>, int}>|null}> $floats
     * @param list<array{float, float}>                                                   $parts
     * @param array<int, \Dom\Element>                                                    $pushed The floats pushed so far, by their object id
     * @param bool                                                                        $push   Whether to push it, or only to tell whether one does not fit
     *
     * @return bool Whether a float does not fit
     */
    private function pushFloats(array $floats, array $parts, array &$pushed, bool $push): bool
    {
        usort($floats, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $next = 0;
        // one sweep over the columns and the floats by where they start
        foreach (\array_slice($parts, 0, -1) as [$from, $to]) {
            for (; isset($floats[$next]) && $floats[$next][0] <= $from + 1e-6; ++$next) {
            }
            for (; isset($floats[$next]) && $floats[$next][0] < $to - 1e-6; ++$next) {
                [$top, $bottom, $element, $runs] = $floats[$next];
                if ($bottom > $to + 1e-6 && (null === $runs || self::orphanedFloat($runs, $to))) {
                    if ($push) {
                        $this->placements->pushFloat($element, $to - $top);
                        $pushed[spl_object_id($element)] = $element;
                    }

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the end of a column leaves fewer lines of the first run of a float than its orphans, which no earlier line of
     * the float would leave either.
     *
     * @param list<array{list<float>, int}> $runs
     */
    private static function orphanedFloat(array $runs, float $at): bool
    {
        if (!$runs) {
            return false;
        }
        [$ends, $orphans] = array_reduce($runs, static fn (?array $first, array $run): array => null === $first || $run[0][0] < $first[0][0] ? $run : $first);
        $before = \count(array_filter($ends, static fn (float $end): bool => $end <= $at + 1e-6));

        return 0 < $before && $before < \count($ends) && $before < $orphans;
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
     *
     * @param array<string, string> $style
     */
    private static function container(array $style): bool
    {
        return !\in_array($style['display'] ?? 'inline', ['inline', 'line-break', 'contents'], true);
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
        $atomic = static fn (Fragment $part): bool => InlineFormatting::atomicInline($part) || null !== $part->scroll && 'inline' === ($part->style['display'] ?? 'inline') && '1' === ($part->style['-renderer-atomic-inline'] ?? null);

        return $atomic($fragment) || null !== $fragment->node && 1 === \count($fragment->children) && $fragment->children[0]->node === $fragment->node && $atomic($fragment->children[0]);
    }

    /**
     * @param float                                                    $end   The end of the column in the flow, which a piece continuing in the next column reaches
     * @param float                                                    $shift How far the cloned edges before it move the piece down
     * @param \WeakMap<Fragment, array{list<float>, list<float>}>|null $index
     */
    private function columnFragment(FormattingContextHostInterface $host, Fragment $fragment, float $from, float $to, float $end = \INF, float $shift = 0.0, bool $first = false, float $floor = -\INF, float $ceil = \INF, float $relative = 0.0, ?Fragment $container = null, ?\WeakMap $index = null): ?Fragment
    {
        $bounds = $fragment->bounds;
        // A positioned box is in the one column where it is in the flow, like the lines, which relative offsets do not move
        if (null !== $fragment->topLayer || $host->isPositioned($fragment)) {
            $y = $bounds->y - $relative;

            return $floor - 1e-6 <= $y && $y < $ceil - 1e-6 ? $fragment : null;
        }
        $style = $fragment->style;
        $outer = $relative;
        $relative += (float) ($style['-renderer-relative-y'] ?? 0.0);
        // An empty inline box is on one line, where its middle is
        if (!$fragment->children && $bounds->height > 0.0 && 'inline' === ($style['display'] ?? 'inline') && null === $fragment->text && !self::atomicInline($fragment)) {
            $middle = $bounds->y - $relative + $bounds->height / 2;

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
        if ($outside && (null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || \in_array($fragment->style['display'] ?? '', ['inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid'], true))) {
            return null;
        }
        $clone = 'clone' === strtolower($style['box-decoration-break'] ?? $style['-webkit-box-decoration-break'] ?? 'slice') && \in_array($style['display'] ?? '', ['block', 'flow-root', 'list-item'], true);
        $inner = $clone && !$outside && $top > $y ? (float) ($style['border-top-width'] ?? 0) + (float) ($style['padding-top'] ?? 0) : 0.0;
        $children = [];
        $room = $clone && $bottom < $y + $bounds->height - 1e-9 ? $end - (float) ($style['border-bottom-width'] ?? 0) - (float) ($style['padding-bottom'] ?? 0) : $end;
        [$firstChild, $lastChild] = self::columnWindow($index, $fragment, min($from, $floor) + $relative, max($to, $ceil) + $relative);
        foreach (\array_slice($fragment->children, $firstChild, $lastChild - $firstChild + 1) as $child) {
            if (null !== $part = $this->columnFragment($host, $child, $from, $to, $room, $shift + $inner, $first, $floor, $ceil, $relative, self::container($fragment->style) ? $fragment : $container, $index)) {
                $children[] = $inner ? $host->translate($part, 0.0, $inner) : $part;
                $inner += $this->columnClonedChrome($host, $child, $from, true, $relative, $index);
            }
        }
        // An inline box none of whose content is in the column is not in it either
        if (!$children && ($outside || $fragment->children && \in_array($style['display'] ?? 'inline', ['inline', 'ruby'], true))) {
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

            return new Fragment($fragment->node, new Rect($bounds->x, $top + $relative, $bounds->width, 0.0), $style, null, $children, null, $fragment->transform, [], null, $fragment->pseudoElement, $fragment->topLayer, null, null, $fragment->anchor, null, null, null, null, null, $fragment->clip, $fragment->mask, $fragment->paintOrder);
        }
        if ($top > $y && !$clone) {
            $style['border-top-width'] = '0';
        }
        if ($bottom < $y + $bounds->height && !$clone) {
            $style['border-bottom-width'] = '0';
        }
        $height = $bottom - $top + $this->columnClonedChrome($host, $fragment, $from, true, $outer, $index) + $this->columnClonedChrome($host, $fragment, $to, false, $outer, $index);
        if ($bottom < $y + $bounds->height - 1e-9) {
            $height = max($height, $end - $top - $shift);
        }

        return $fragment->with(bounds: new Rect($bounds->x, $top + $relative, $bounds->width, $height), style: $style, children: $children);
    }
}
