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
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Geometry\Rect;

/**
 * @internal
 */
final class MulticolLayout
{
    public function __construct(private readonly LayoutUnits $units, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly string $preferredColorScheme)
    {
    }

    public function columnSpecification(array $style, float $width, FontStyle $font): ?array
    {
        $count = $style['column-count'] ?? 'auto';
        $columnWidth = $style['column-width'] ?? 'auto';
        foreach (ValueTokenizer::split($style['columns'] ?? '') as $part) {
            if (ctype_digit($part)) {
                $count = $style['column-count'] ?? $part;
            } elseif ('auto' !== $part) {
                $columnWidth = $style['column-width'] ?? $part;
            }
        }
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

    public function columns(FormattingContextHost $host, array $boxes, float $x, float $y, float $width, float $height, array $style, FontStyle $font, float $verticalChrome, array $specification, float $gutterBlock = 0.0): array
    {
        [$count, $columnWidth, $gap] = $specification;
        $children = [];
        $offset = 0.0;
        foreach ($this->columnSegments($host, $boxes) as [$spans, $segment]) {
            if ($spans) {
                $fragment = $host->place(new Box(null, 'flow-root', [], $segment), $x, $y + $offset, $width, $height, $style, $width);
                array_push($children, ...$fragment->children);
                $offset += $fragment->bounds->height;
                continue;
            }
            $fragment = $host->place(new Box(null, 'flow-root', [], $segment), 0.0, 0.0, $columnWidth, $height, $style, $columnWidth);
            $total = max($fragment->bounds->height, $this->columnFlowBottom($host, $fragment) - $fragment->bounds->y);
            $breaks = [0.0, $total];
            $forced = $blocked = $forbidden = $areas = $clones = [];
            $this->columnBreaks($fragment, $breaks, $forced, $blocked, $forbidden, $areas, $clones);
            $flowBottom = array_reduce($fragment->children, fn (float $bottom, Fragment $child): float => max($bottom, $this->columnFlowBottom($host, $child)), 0.0) - $fragment->bounds->y;
            $resume = function (float $at) use ($host, $fragment, $total): float {
                $start = null;
                foreach ($fragment->children as $child) {
                    if (null !== $part = $this->columnContentStart($host, $child, $at)) {
                        $start = null === $start ? $part : min($start, $part);
                    }
                }

                return $start ?? $total;
            };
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
            $continuous = $this->columnBlankIntervals($areas, $blocked, $forbidden);
            $breaks = array_values(array_filter($breaks, static fn (float $at): bool => !array_any($forced, static fn (float|array $pair): bool => \is_array($pair) && $at >= min($pair) - 1e-9 && $at <= max($pair) + 1e-9) && !array_any($blocked, static fn (array $range): bool => $at > $range[0] + 1e-9 && $at < $range[1] - 1e-9) && !array_any($forbidden, static fn (float $point): bool => abs($point - $at) < 1e-9)));
            $fill = 'auto' === ($style['column-fill'] ?? 'balance') ? $this->units->length($style['height'] ?? $style['max-height'] ?? 'auto', $height, $font, 'height', true) : null;
            if (null !== $fill) {
                $fill = max(0.0, $fill - ('border-box' === ($style['box-sizing'] ?? '') ? $verticalChrome : $gutterBlock));
            }
            $balanced = 0.0;
            $parts = ColumnGeometry::partition($total, $count, $breaks, $forced, $fill, false, $continuous, $resume, $extent, $balanced);
            $limit = $this->units->length($style['height'] ?? $style['max-height'] ?? 'auto', $height, $font, 'height', true);
            if (null !== $limit) {
                $limit = max(0.0, $limit - ('border-box' === ($style['box-sizing'] ?? '') ? $verticalChrome : $gutterBlock));
            }
            if (null !== $limit && $limit > 0 && array_any($parts, static fn (array $part): bool => $extent(...$part) > $limit + 1e-9)) {
                $parts = ColumnGeometry::partition($total, $count, $breaks, $forced, $limit, true, $continuous, $resume, $extent);
                $fill = $limit;
            }
            $usedHeight = !$parts ? 0.0 : (null === $fill ? $balanced : max(array_map(static fn (array $part): float => $extent(...$part), $parts)));
            foreach ($parts as $column => [$from, $to]) {
                $physicalColumn = 'rtl' === ($style['direction'] ?? 'ltr') ? $count - 1 - $column : $column;
                $pieces = [];
                $shift = 0.0;
                foreach ($fragment->children as $child) {
                    if (null !== $piece = $this->columnFragment($host, $child, $from, $to, $from + $usedHeight, $shift)) {
                        $pieces[] = $host->translate($piece, $x + $physicalColumn * ($columnWidth + $gap), $y + $offset - $from);
                        $shift += $this->columnClonedChrome($host, $child, $from, true);
                    }
                }
                $children[] = new Fragment(null, new Rect($x + $physicalColumn * ($columnWidth + $gap), $y + $offset, $columnWidth, $usedHeight), ['display' => 'block'], null, $pieces);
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
        foreach (ValueTokenizer::split($style['column-rule'] ?? '') as $part) {
            if (\in_array($part, ['none', 'hidden', 'solid', 'double', 'dashed', 'dotted', 'groove', 'ridge', 'inset', 'outset'], true)) {
                $kind = $style['column-rule-style'] ?? $part;
            } elseif (isset(Length::LINE_WIDTHS[$part]) || null !== $this->units->length($part, $width, $font, 'column-rule-width')) {
                $size = $style['column-rule-width'] ?? $part;
            } else {
                $color = $style['column-rule-color'] ?? $part;
            }
        }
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
    private function columnSegments(FormattingContextHost $host, array $boxes, int $depth = 0): array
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
                        $inner[] = [false, [$host->copiedBox($box, new Box($box->node, $box->display, $style, $children, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans))]];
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

    private function columnFlowBottom(FormattingContextHost $host, Fragment $fragment, float $relative = 0.0): float
    {
        if (null !== $fragment->topLayer || $host->isPositioned($fragment)) {
            return 0.0;
        }
        $relative += (float) ($fragment->style['-renderer-relative-y'] ?? 0.0);
        $bottom = $fragment->bounds->y + $fragment->bounds->height - $relative;
        if (null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || \in_array($fragment->style['display'] ?? '', ['inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid'], true)) {
            return $bottom;
        }
        foreach ($fragment->children as $child) {
            $bottom = max($bottom, $this->columnFlowBottom($host, $child, $relative));
        }

        return $bottom;
    }

    /**
     * @param list<array{float, float}> $areas
     * @param list<array{float, float}> $blocked
     * @param list<float>               $forbidden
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
     * @param list<float>                     $breaks
     * @param list<float|array{float, float}> $forced
     * @param list<array{float, float}>       $blocked
     * @param list<float>                     $forbidden
     * @param list<array{float, float}>       $areas
     */
    private function columnBreaks(Fragment $fragment, array &$breaks, array &$forced, array &$blocked, array &$forbidden, array &$areas, array &$clones, float $relative = 0.0): void
    {
        $parentRelative = $relative;
        $relative += (float) ($fragment->style['-renderer-relative-y'] ?? 0.0);
        $top = $fragment->bounds->y - $relative;
        $bottom = $top + $fragment->bounds->height;
        $breaks[] = $bottom;
        $style = $fragment->style;
        if ('auto' !== ($style['height'] ?? 'auto') && \in_array($style['display'] ?? '', ['block', 'flow-root', 'list-item'], true)) {
            $areas[] = [$top, $bottom];
        }
        if ('clone' === strtolower($style['box-decoration-break'] ?? $style['-webkit-box-decoration-break'] ?? 'slice') && \in_array($style['display'] ?? '', ['block', 'flow-root', 'list-item'], true)) {
            $clones[] = [$top, $bottom, (float) ($style['border-top-width'] ?? 0) + (float) ($style['padding-top'] ?? 0), (float) ($style['border-bottom-width'] ?? 0) + (float) ($style['padding-bottom'] ?? 0)];
        }
        if (null !== $fragment->text || null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || \in_array($style['break-inside'] ?? 'auto', ['avoid', 'avoid-column'], true) || \in_array($style['display'] ?? '', ['inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid'], true)) {
            $blocked[] = [$top, $bottom];
        }
        if ('block' === ($style['display'] ?? '')) {
            $lines = [];
            $collect = static function (Fragment $part, float $shift) use (&$collect, &$lines): void {
                $shift += (float) ($part->style['-renderer-relative-y'] ?? 0.0);
                if (null !== $part->text) {
                    $lines[] = [$part->bounds->y - $shift, $part->bounds->y + $part->bounds->height - $shift];
                }
                foreach ($part->children as $child) {
                    if ('block' !== ($child->style['display'] ?? 'inline')) {
                        $collect($child, $shift);
                    }
                }
            };
            $collect($fragment, $parentRelative);
            $ends = array_values(array_unique(array_column($lines, 1)));
            sort($ends, \SORT_NUMERIC);
            foreach ($ends as $index => $end) {
                if ($index < \count($ends) - 1 && ($index + 1 < (int) ($style['orphans'] ?? 2) || \count($ends) - $index - 1 < (int) ($style['widows'] ?? 2))) {
                    $forbidden[] = $end;
                }
            }
        }
        $base = $fragment->getContentBox()->width;
        $margin = fn (Fragment $part, string $edge): float => max(0.0, $this->units->edges($part->style, 'margin', $base, $this->units->font($part->style, []))['top' === $edge ? 0 : 2]);
        $edges = static function (Fragment $part) use ($relative): array {
            $top = $part->bounds->y - $relative - (float) ($part->style['-renderer-relative-y'] ?? 0.0);

            return [$top, $top + $part->bounds->height];
        };
        if ($fragment->children && (float) ($style['border-bottom-width'] ?? 0) + (float) ($style['padding-bottom'] ?? 0) > 0) {
            // The end of a box stays with its last content
            $forbidden[] = max(array_map(static fn (Fragment $child): float => $edges($child)[1], $fragment->children));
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
            $this->columnBreaks($child, $breaks, $forced, $blocked, $forbidden, $areas, $clones, $relative);
        }
    }

    /**
     * Where the content after a position starts, past the margins that end at an unforced break.
     */
    private function columnContentStart(FormattingContextHost $host, Fragment $fragment, float $at): ?float
    {
        $top = $fragment->bounds->y;
        $bottom = $top + $fragment->bounds->height;
        if (null !== $fragment->topLayer || $host->isPositioned($fragment)) {
            return null;
        }
        $style = $fragment->style;
        $atomic = null !== $fragment->text || null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || \in_array($style['display'] ?? '', ['inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid'], true);
        if ($bottom <= $at + 1e-9) {
            // Only visible overflow continues past the end of its box
            $start = null;
            foreach ($atomic ? [] : $fragment->children as $child) {
                if (null !== $part = $this->columnContentStart($host, $child, $at)) {
                    $start = null === $start ? $part : min($start, $part);
                }
            }

            return $start;
        }
        if (!$fragment->children || null !== $fragment->text || null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || \in_array($style['display'] ?? '', ['inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid'], true)) {
            return max($top, $at);
        }
        if ($top >= $at - 1e-9 && (float) ($style['border-top-width'] ?? 0) + (float) ($style['padding-top'] ?? 0) > 0) {
            return $top;
        }
        $start = null;
        foreach ($fragment->children as $child) {
            if (null !== $part = $this->columnContentStart($host, $child, $at)) {
                $start = null === $start ? $part : min($start, $part);
            }
        }
        if (null !== $start || $top >= $at - 1e-9) {
            return $start ?? $top;
        }

        return (float) ($style['border-bottom-width'] ?? 0) + (float) ($style['padding-bottom'] ?? 0) > 0 || 'auto' !== ($style['height'] ?? 'auto') ? $at : null;
    }

    /**
     * The borders and paddings that cloned boxes repeat on one side of a break.
     */
    private function columnClonedChrome(FormattingContextHost $host, Fragment $fragment, float $at, bool $before): float
    {
        $top = $fragment->bounds->y;
        if ($top >= $at - 1e-9 || $top + $fragment->bounds->height <= $at + 1e-9 || null !== $fragment->topLayer || $host->isPositioned($fragment)) {
            return 0.0;
        }
        $chrome = 0.0;
        $style = $fragment->style;
        if ('clone' === strtolower($style['box-decoration-break'] ?? $style['-webkit-box-decoration-break'] ?? 'slice') && \in_array($style['display'] ?? '', ['block', 'flow-root', 'list-item'], true)) {
            $edge = $before ? 'top' : 'bottom';
            $chrome = (float) ($style['border-'.$edge.'-width'] ?? 0) + (float) ($style['padding-'.$edge] ?? 0);
        }
        foreach ($fragment->children as $child) {
            $chrome += $this->columnClonedChrome($host, $child, $at, $before);
        }

        return $chrome;
    }

    /**
     * @param float $end   The end of the column in the flow, which a piece continuing in the next column reaches
     * @param float $shift How far the cloned edges before it move the piece down
     */
    private function columnFragment(FormattingContextHost $host, Fragment $fragment, float $from, float $to, float $end = \INF, float $shift = 0.0): ?Fragment
    {
        $bounds = $fragment->bounds;
        if (null !== $fragment->topLayer || $host->isPositioned($fragment)) {
            return $from <= $bounds->y && $bounds->y < $to ? $fragment : null;
        }
        $top = max($from, $bounds->y);
        $bottom = min($to, $bounds->y + $bounds->height);
        $outside = $bottom <= $top;
        if ($outside && (null !== $fragment->image || null !== $fragment->content || null !== $fragment->scroll || \in_array($fragment->style['display'] ?? '', ['inline-block', 'inline-flex', 'inline-grid', 'flex', 'grid'], true))) {
            return null;
        }
        $style = $fragment->style;
        $clone = 'clone' === strtolower($style['box-decoration-break'] ?? $style['-webkit-box-decoration-break'] ?? 'slice') && \in_array($style['display'] ?? '', ['block', 'flow-root', 'list-item'], true);
        $inner = $clone && !$outside && $top > $bounds->y ? (float) ($style['border-top-width'] ?? 0) + (float) ($style['padding-top'] ?? 0) : 0.0;
        $children = [];
        $room = $clone && $bottom < $bounds->y + $bounds->height - 1e-9 ? $end - (float) ($style['border-bottom-width'] ?? 0) - (float) ($style['padding-bottom'] ?? 0) : $end;
        foreach ($fragment->children as $child) {
            if (null !== $part = $this->columnFragment($host, $child, $from, $to, $room, $shift + $inner)) {
                $children[] = $inner ? $host->translate($part, 0.0, $inner) : $part;
                $inner += $this->columnClonedChrome($host, $child, $from, true);
            }
        }
        if ($outside && !$children) {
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

            return new Fragment($fragment->node, new Rect($bounds->x, $top, $bounds->width, 0.0), $style, null, $children, null, $fragment->transform, [], null, $fragment->pseudoElement, $fragment->topLayer, null, null, $fragment->anchor, null, null, null, null, null, $fragment->clip, $fragment->mask, $fragment->paintOrder);
        }
        if ($top > $bounds->y && !$clone) {
            $style['border-top-width'] = '0';
        }
        if ($bottom < $bounds->y + $bounds->height && !$clone) {
            $style['border-bottom-width'] = '0';
        }
        $height = $bottom - $top + $this->columnClonedChrome($host, $fragment, $from, true) + $this->columnClonedChrome($host, $fragment, $to, false);
        if ($bottom < $bounds->y + $bounds->height - 1e-9 && null === $fragment->text) {
            $height = max($height, $end - $top - $shift);
        }

        return new Fragment($fragment->node, new Rect($bounds->x, $top, $bounds->width, $height), $style, $fragment->text, $children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
    }
}
