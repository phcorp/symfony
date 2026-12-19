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
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;
use Symfony\Component\HtmlRenderer\Text\TextRun;

/**
 * @internal
 */
final class BlockFlowLayout
{
    /** The parts and bytes of the source of one inline paragraph past which it is laid out without it */
    private const MAX_SOURCE_NODES = 20000;
    private const MAX_SOURCE_BYTES = 16777216;
    /** @var \WeakMap<Fragment, bool>|null */
    private static ?\WeakMap $contentlessFragments = null;

    public function __construct(private readonly LayoutUnits $units, private readonly LineMetrics $lineMetrics, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly TextMeasurerInterface $textMeasurer, private readonly LayoutBudget $budget, private readonly LineAlignment $lineAlignment)
    {
    }

    /**
     * @param list<Box> $boxes
     */
    public function layout(BlockFlowHost $host, BlockFlowState $state, array $boxes, float $availableHeight, float $childAvailableHeight, ?float $usedContentHeight, ?float $guessHeight, ?int $scrollbarKey, float $paddingBottom, float $inlineAdvance, float $lengthWidth, bool $sourcePositions): void
    {
        $box = $state->box;
        $font = $state->font;
        $indent = $state->indent;
        $state->boxes = $boxes;
        if (null !== $indent) {
            foreach ($state->boxes as $part) {
                if (\in_array($part->display, ['inline', 'ruby'], true)) {
                    $state->inlineParts[$part] = true;
                }
            }
        }
        $guessKey = null === $guessHeight ? null : $scrollbarKey;
        for ($childIndex = 0; $childIndex < \count($state->boxes); ++$childIndex) {
            // Only a child placed past the height makes the overflow certain, so that the pass without the scrollbar could not settle
            if (null !== $guessKey && $state->contentHeight > $guessHeight && [] !== $state->children && ($last = $state->children[array_key_last($state->children)])->bounds->y + $last->bounds->height - $state->innerY > $guessHeight + $paddingBottom) {
                $host->guessScrollbar($guessKey);
            }
            $child = $state->boxes[$childIndex];
            if ($sourcePositions && 'absolute' === ($child->style['position'] ?? 'static')) {
                $state->positioned[$state->staticIndex++] = [$child, $this->staticPosition($state, $child)];
                continue;
            }
            $state->staticPoint = null;
            if (str_contains($box->display, 'list-item') && 'marker' === $child->pseudoElement && 'inside' !== ($child->style['list-style-position'] ?? $state->style['list-style-position'] ?? 'outside')) {
                $this->placeOutsideMarker($host, $state, $child, $availableHeight);
                continue;
            }
            if ('line-break' === $child->display) {
                $this->forcedLineBreak($host, $state, $child);
                continue;
            }
            $blockClearance = (\in_array($child->display, ['block', 'flow-root', 'list-item'], true) || 'none' !== ($child->style['clear'] ?? 'none') && \in_array($child->display, ['flex', 'grid', 'table'], true)) && 'none' === ($child->style['float'] ?? 'none');
            $hasClearance = !$blockClearance && $this->clearInlineLevel($host, $state, $child);
            $initial = 'first-letter' === $child->pseudoElement ? $host->initialLetterBox($child, $font, $state->style) : null;
            if (null !== $initial) {
                $child = $initial['box'];
            }
            $float = $initial['side'] ?? $child->style['float'] ?? 'none';
            if (\in_array($float, ['left', 'right'], true)) {
                $this->placeFloat($host, $state, $child, $initial, $float, $font, $availableHeight, (bool) $state->inlineGroup);
                continue;
            }
            $inline = \in_array($child->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby', 'ruby-pair'], true);
            $atomic = InlineFormatting::atomicInline($child);
            $inlineFont = $this->units->font($child->style, $state->style);
            $inlineMargin = $inline ? $this->units->edges($child->style, 'margin', $state->innerWidth, $inlineFont) : [0.0, 0.0, 0.0, 0.0];
            $preservedInline = \in_array($child->style['white-space'] ?? $state->style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && \in_array($child->display, ['inline', 'ruby'], true) && null === $child->image && null === $child->replacedContent;
            $childAdvance = $preservedInline ? $inlineAdvance + $state->inlineX : 0.0;
            $intrinsic = $inline ? $host->inlineOuterWidth($child, $state->innerWidth, $inlineFont, $childAdvance) : 0.0;
            $state->lineStart = 0.0;
            $state->lineEnd = $state->innerWidth;
            $handlesFloatLine = $inline && $this->lineBesideFloats($host, $state, $child, $inlineFont, $atomic, $intrinsic);
            if ($inline && !$state->activeFloats && null === $indent && $this->spliceDecoratedParts($host, $state, $childIndex, $child, max(0.0, $state->lineEnd - $state->inlineX))) {
                $child = $state->boxes[$childIndex];
                $inline = 'line-break' !== $child->display;
                $atomic = InlineFormatting::atomicInline($child);
                $intrinsic = $inline ? $host->inlineOuterWidth($child, $state->innerWidth, $inlineFont) : 0.0;
            }
            if ($inline && null !== $indent) {
                $this->indentLine($state, $indent[$state->indentFirst || $indent[2] && $state->indentForced ? 0 : 1]);
            }
            if ($inline && $this->splitOverflowingInline($host, $state, $childIndex, $child, $intrinsic, $handlesFloatLine)) {
                $child = $state->boxes[$childIndex];
                $intrinsic = $host->inlineOuterWidth($child, $state->innerWidth, $inlineFont);
            }
            $merging = false;
            if (isset($state->inlineParts[$child])) {
                [$lastPart, $lineRoom] = $this->lastPartOnLine($host, $state, $childIndex, $intrinsic, $inlineFont, null === $indent);
                $merged = $childIndex < $lastPart ? InlineFormatting::merge(\array_slice($state->boxes, $childIndex, $lastPart - $childIndex + 1)) : null;
                if (null !== $merged && (($mergedWidth = $host->inlineOuterWidth($merged, $state->innerWidth, $inlineFont)) <= $lineRoom || $this->fitsHanging($host, $merged, 0.0, $lineRoom, $state->innerWidth, $inlineFont))) {
                    $childIndex = $lastPart;
                    $state->boxes[$childIndex] = $child = $merged;
                    $state->inlineParts[$child] = $merging = true;
                    $intrinsic = $mergedWidth;
                }
            }
            $fragmentedInline = isset($state->inlineParts[$child]);
            if ($fragmentedInline && $intrinsic > $state->lineEnd - $state->inlineX) {
                [$child, $intrinsic] = $this->trimmedToFit($host, $state, $child, $intrinsic, $inlineFont);
            }
            $joinedPrevious = $childIndex > 0 && InlineFormatting::joins($state->boxes[$childIndex - 1], $child);
            [$runWidth, $runEnd] = $inline && !$joinedPrevious ? $this->joinedRun($host, $state, $childIndex, $intrinsic) : [$intrinsic, $childIndex + 1];
            if ($handlesFloatLine && !$state->inlineGroup && !\in_array($child->style['white-space'] ?? $state->style['white-space'] ?? 'normal', ['pre', 'nowrap'], true) && !\in_array($child->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true) && $runWidth > $state->flowLineWidth) {
                $this->runBelowFloats($state, $inlineFont, $runWidth);
            }
            // Collapsible spaces after only the edges of empty inline boxes still start the line, as in Chrome
            $atLineStart = array_all($state->inlineGroup, static fn (int $index): bool => self::contentless($state->children[$index])) && ($state->contentHeight > 0 || $state->root || !\in_array($box->display, ['inline', 'ruby'], true));
            if ($inline && ($atLineStart || $state->inlineGroup && 'nowrap' !== ($child->style['white-space'] ?? $state->style['white-space'] ?? 'normal') && !$joinedPrevious && $runWidth > $state->lineEnd - $state->inlineX) && InlineFormatting::collapsibleWhitespace($child, $state->style['white-space'] ?? 'normal')) {
                continue;
            }
            $wrapInline = !\in_array(\in_array($child->display, ['inline', 'ruby'], true) && '1' !== ($child->style['-renderer-atomic-inline'] ?? null) ? ($child->style['white-space'] ?? $state->style['white-space'] ?? 'normal') : ($state->style['white-space'] ?? 'normal'), ['pre', 'nowrap'], true);
            if ($state->inlineGroup && (!$inline || $wrapInline && !$joinedPrevious && $runWidth > $state->lineEnd - $state->inlineX && !$this->fitsHanging($host, $child, $runWidth - $intrinsic, $state->lineEnd - $state->inlineX, $state->innerWidth, $inlineFont))) {
                $atLineStart = true;
                $this->wrapBeforeChild($host, $state, $inline, $handlesFloatLine, $inlineFont);
            }
            // Set once the line the merged part goes on is known, as a wrap aligns the previous line
            $state->mergedLine = $state->mergedLine || $merging;
            if (!$state->inlineGroup && ($fragmentedInline || $inline && $atLineStart && InlineFormatting::hasCollapsibleLeadingSpace($child, $state->style['white-space'] ?? 'normal'))) {
                $child = $host->trimBoundary($child, false, $state->style['white-space'] ?? 'normal');
            }
            if ($inline && !$joinedPrevious && \in_array($child->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true) && $runWidth > $state->lineEnd - $state->lineStart && $this->emergencySplit($state, $childIndex, $runEnd)) {
                $child = $state->boxes[$childIndex];
                $inlineFont = $this->units->font($child->style, $state->style);
                $intrinsic = $runWidth = $host->inlineOuterWidth($child, $state->innerWidth, $inlineFont);
                $fragmentedInline = true;
            }
            $childX = $state->innerX + $state->inlineX;
            $childY = $state->innerY + $state->contentHeight;
            $blockMargin = null;
            if (!$inline && \in_array($child->display, ['block', 'flow-root', 'list-item', 'flex', 'grid', 'table'], true)) {
                $blockMargin = $host->collapsedMargins($child, $state->innerWidth, $this->units->font($child->style, $state->style));
                $childY = $this->collapsedTop($state, $child, $blockMargin);
            } else {
                $state->pendingMargin = null;
            }
            if ($blockClearance && null !== $clearedY = $this->clearedTop($state, $child, $childY, $blockMargin)) {
                $hasClearance = true;
                $childY = $clearedY;
            }
            $childWidth = max(0.0, $state->lineEnd - $state->inlineX);
            $childFloats = $handlesFloatLine ? [] : $state->activeFloats;
            if ($host->floatFormattingRoot($child, $child->style, $this->units->font($child->style, $state->style), $state->innerWidth)) {
                [$childX, $childY, $childWidth] = $this->besideFloats($state, $child, $childX, $childY, $childWidth, $blockMargin);
                $childFloats = [];
            }
            $childAdvance = $preservedInline ? $inlineAdvance + $state->inlineX : 0.0;
            [$fragment, $escapingFloats, $clearanceMargin] = $host->placeInFlow($child, $childX, $childY, $childWidth, $childAvailableHeight, $state->style, $childFloats, isset($state->style['-renderer-inline-decoration']) ? $lengthWidth : $state->innerWidth, $childAdvance, null === $usedContentHeight);
            if (null !== $clearanceMargin && null !== $blockMargin) {
                if ($blockMargin['through'] && isset($state->marginInfo['first'][spl_object_id($child)])) {
                    $state->firstMarginSeparated = true;
                }
                $state->usedClearance = true;
                $blockMargin['through'] = false;
                $blockMargin['bottom'] = $blockMargin['clearance-bottom'] = $clearanceMargin;
            }
            if (null !== $escapingFloats) {
                $this->adoptEscapingFloats($state, $escapingFloats);
            }
            $verticalMargins = $atomic && 'ruby-pair' !== $child->display ? [$inlineMargin[0], $inlineMargin[2]] : [0.0, 0.0];
            if ($inline && $state->activeFloats && ($atomic || $handlesFloatLine && !\in_array($child->style['white-space'] ?? $state->style['white-space'] ?? 'normal', ['pre', 'nowrap'], true))) {
                $fragment = $this->fitBesideFloats($host, $state, $fragment, $childX, $childY, $atomic, $inlineMargin, $verticalMargins);
            } elseif ($inline) {
                if (!$state->inlineGroup) {
                    $state->inlineStart = $childX;
                }
                if ($state->activeFloats) {
                    $state->floatLineMetrics = null;
                }
            }
            if (null !== $state->markerIndex) {
                $state->markerContentIndex ??= \count($state->children);
            }
            $bottom = $fragment->bounds->y + $fragment->bounds->height - $state->innerY - ('relative' === ($child->style['position'] ?? 'static') ? $this->relativeTop($state, $child, $availableHeight) : 0.0);
            if ($inline) {
                $this->addInline($host, $state, $childIndex, $child, $fragment, $inlineMargin, $verticalMargins, $wrapInline, $bottom);
            } else {
                $this->addBlock($state, $child, $fragment, $blockMargin, $hasClearance, $bottom);
            }
        }
        $this->finish($host, $state, $lengthWidth);
    }

    /**
     * Closes the flow after its last child: the last margin and clearance, the last line, the marker and the floats it contains.
     */
    private function finish(BlockFlowHost $host, BlockFlowState $state, float $lengthWidth): void
    {
        $box = $state->box;
        $font = $state->font;
        if ($state->bottomMarginSeparated && $state->lastMarginCollapsed && null !== $state->pendingMargin) {
            $state->contentHeight += $state->pendingMargin->value();
        }
        if ($state->usedClearance && !$host->marginFormattingRoot($box, $state->style, $font, $lengthWidth)) {
            $state->usedClearanceMargin = MarginStrut::from($this->units->edges($box->style, 'margin', $lengthWidth, $font)[2]);
            if ($state->lastMarginCollapsed && !$state->bottomMarginSeparated && null !== $state->pendingMargin) {
                $state->usedClearanceMargin = $state->usedClearanceMargin->merge($state->pendingMargin);
            }
        }
        // Inline descendants defer their final whitespace boundary to the containing line.
        $this->lineAlignment->align($host, $state, !\in_array($box->display, ['inline', 'ruby'], true) || $state->root, true, false, !$state->activeFloats && 0.0 === $state->contentHeight ? $box : null);
        if (null !== $state->markerIndex && null !== $state->markerContentIndex && $state->markerContentIndex >= 0 && $state->children[$state->markerContentIndex]->node instanceof \Dom\Text && 'normal' === ($state->children[$state->markerContentIndex]->style['white-space'] ?? 'normal')) {
            $state->children[$state->markerIndex] = $this->markerAtFirstLine($host, $state, $state->children[$state->markerIndex], $state->children[$state->markerContentIndex]);
        }
        $state->children = $this->contextualInlineDirection($box, $state->children, $state->style, $font);
        $state->children = $this->lineAlignment->joinInlineParts($state->children);
        $state->contentHeight = max($state->markerHeight, $state->contentHeight + $state->lineHeight);
        if ($host->floatFormattingRoot($box, $state->style, $font, $lengthWidth)) {
            $state->contentHeight = max($state->contentHeight, $state->ownFloatBottom - $state->innerY);
        }
    }

    /**
     * Splits the inline boxes joined to a child without a break opportunity between them, to measure them as one run.
     *
     * @return array{float, int} The width of the run, and the index after it
     */
    private function joinedRun(BlockFlowHost $host, BlockFlowState $state, int $childIndex, float $runWidth): array
    {
        $runEnd = $childIndex + 1;
        for ($nextIndex = $childIndex + 1; isset($state->boxes[$nextIndex]) && InlineFormatting::joins($state->boxes[$nextIndex - 1], $state->boxes[$nextIndex]); ++$nextIndex) {
            if (!$state->activeFloats && null === $state->indent) {
                $this->spliceDecoratedParts($host, $state, $nextIndex, $state->boxes[$nextIndex], max(0.0, $state->lineEnd - $state->inlineX - $runWidth));
            }
            $nextBox = $state->boxes[$nextIndex];
            if (null !== $nextParts = InlineFormatting::split($nextBox, false, $this->budget->inlineFragments)) {
                if (\count($nextParts) > 1) {
                    array_splice($state->boxes, $nextIndex, 1, $nextParts);
                    foreach ($nextParts as $part) {
                        $state->inlineParts[$part] = true;
                    }
                    $nextBox = $state->boxes[$nextIndex];
                }
            }
            $runEnd = $nextIndex + 1;
            // Its spaces at the end collapse or hang
            $measured = $host->trimBoundary($nextBox, true, $state->style['white-space'] ?? 'normal');
            $runWidth += $host->inlineOuterWidth(InlineFormatting::withoutHangingSpaces($measured) ?? $measured, $state->innerWidth, $this->units->font($nextBox->style, $state->style));
        }

        return [$runWidth, $runEnd];
    }

    /**
     * Moves a formatting root down past the floats until its specified width fits beside them.
     *
     * @param array<string, mixed>|null $blockMargin
     *
     * @return array{float, float, float} The left edge, top and width of the room it takes
     */
    private function besideFloats(BlockFlowState $state, Box $child, float $childX, float $childY, float $childWidth, ?array $blockMargin): array
    {
        $least = $this->units->length($child->style['width'] ?? 'auto', $childWidth, $this->units->font($child->style, $state->style));
        $marginOffset = null !== $blockMargin ? $blockMargin['top']->value() : 0.0;
        while (true) {
            $borderY = $childY + $marginOffset;
            [$left, $room] = FlowGeometry::interval($state->activeFloats, $childX, $borderY, $childWidth, $state->font->lineHeight);
            $next = FlowGeometry::nextEnd($state->activeFloats, $borderY);
            if (null === $least || $least <= $room || null === $next) {
                return [$left, $childY, $room];
            }
            $childY = self::offsetReaching($marginOffset, $next);
        }
    }

    /**
     * Trims the trailing collapsible spaces of a part of a split inline box when only that lets it fit the line.
     *
     * @return array{Box, float}
     */
    private function trimmedToFit(BlockFlowHost $host, BlockFlowState $state, Box $child, float $intrinsic, FontStyle $inlineFont): array
    {
        $trimmed = $host->trimBoundary($child, true, $state->style['white-space'] ?? 'normal');
        $trimmedWidth = $host->inlineOuterWidth($trimmed, $state->innerWidth, $inlineFont);

        return $trimmedWidth <= $state->lineEnd - $state->inlineX ? [$trimmed, $trimmedWidth] : [$child, $intrinsic];
    }

    private function relativeTop(BlockFlowState $state, Box $child, float $availableHeight): float
    {
        $childFont = $this->units->font($child->style, $state->style);

        return $this->units->length($child->style['top'] ?? 'auto', $availableHeight, $childFont, 'top', true) ?? -($this->units->length($child->style['bottom'] ?? '0', $availableHeight, $childFont, 'bottom', true) ?? 0.0);
    }

    private function staticPosition(BlockFlowState $state, Box $child): Rect
    {
        if ($state->lastFloatTop > $state->innerY + $state->contentHeight) {
            return new Rect($state->innerX, $state->innerY, 0.0, 0.0);
        }
        if ('inline' !== $child->display) {
            return new Rect($state->innerX, $state->innerY + $state->contentHeight, 0.0, 0.0);
        }
        if (null === $state->staticPoint) {
            $left = $state->activeFloats ? FlowGeometry::interval($state->activeFloats, $state->innerX, $state->innerY + $state->contentHeight, $state->innerWidth, $state->font->lineHeight)[0] : $state->innerX;
            $state->staticPoint = is_finite($left) ? new Rect($left, $state->innerY + $state->contentHeight, 0.0, 0.0) : new Rect($state->innerX, $state->innerY, 0.0, 0.0);
        }

        return $state->staticPoint;
    }

    private function placeOutsideMarker(BlockFlowHost $host, BlockFlowState $state, Box $child, float $availableHeight): void
    {
        $markerWidth = $host->intrinsicWidth($child, $this->units->font($child->style, $state->style));
        $markerX = 'rtl' === ($state->style['direction'] ?? 'ltr') ? $state->innerX + $state->innerWidth : $state->innerX - $markerWidth;
        $marker = $host->place($child, $markerX, $state->innerY, $markerWidth, $availableHeight, $state->style, $markerWidth);
        $state->markerIndex = \count($state->children);
        $state->children[] = $marker;
        $state->markerHeight = max($state->markerHeight, $marker->bounds->height);
    }

    private function forcedLineBreak(BlockFlowHost $host, BlockFlowState $state, Box $child): void
    {
        if (null !== $state->markerIndex && null === $state->markerContentIndex) {
            $state->markerContentIndex = -1;
        }
        $state->bottomMarginSeparated = $state->lastMarginCollapsed = false;
        $state->style['-renderer-line-crossed'] = '1';
        $this->lineAlignment->align($host, $state, true, true, true);
        $state->contentHeight += max($state->font->lineHeight, $state->lineHeight);
        $state->contentHeight = self::offsetReaching($state->innerY, FlowGeometry::clear($state->activeFloats, $state->innerY + $state->contentHeight, $child->style['clear'] ?? 'none'));
        $state->pendingMargin = null;
        $state->marginBase = $state->contentHeight;
        $state->inlineX = $state->lineHeight = 0.0;
        $state->indentFirst = false;
        $state->indentForced = true;
        if (isset($state->style['-renderer-line-context'])) {
            $state->style['-renderer-line-context'] = '1';
        }
    }

    private function clearInlineLevel(BlockFlowHost $host, BlockFlowState $state, Box $child): bool
    {
        $clear = FlowGeometry::clear($state->activeFloats, $state->innerY + $state->contentHeight, 'none' === ($child->style['float'] ?? 'none') && \in_array($child->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby'], true) ? 'none' : ($child->style['clear'] ?? 'none'));
        if (!($clear > $state->innerY + $state->contentHeight)) {
            return false;
        }
        $hadLine = [] !== $state->inlineGroup;
        $this->lineAlignment->align($host, $state, true, false);
        $state->contentHeight = self::offsetReaching($state->innerY, $clear);
        $state->pendingMargin = null;
        $state->marginBase = $state->contentHeight;
        $state->inlineX = $state->lineHeight = 0.0;
        if ($hadLine && isset($state->style['-renderer-line-context'])) {
            $state->style['-renderer-line-context'] = '1';
        }

        return true;
    }

    /**
     * The offset from an origin that reaches a position: target - origin can fall short of it once added back (33.2 +
     * (191.28 - 33.2) is 191.27999999999997), which leaves a line beside the float it was moved below.
     */
    private static function offsetReaching(float $origin, float $target): float
    {
        $offset = $target - $origin;
        while ($origin + $offset < $target) {
            $offset += max(abs($offset), abs($target)) * \PHP_FLOAT_EPSILON;
        }

        return $offset;
    }

    private function lineBesideFloats(BlockFlowHost $host, BlockFlowState $state, Box $child, FontStyle $inlineFont, bool $atomic, float $intrinsic): bool
    {
        $font = $state->font;
        if (!$state->activeFloats || !($state->inlineGroup || $intrinsic <= $state->innerWidth || \in_array($child->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true) || $host->minimumWidth($child, $inlineFont) > $state->innerWidth)) {
            $state->flowLineWidth = $state->innerWidth;

            return false;
        }
        while (true) {
            [$left, $state->flowLineWidth] = FlowGeometry::interval($state->activeFloats, $state->innerX, $state->innerY + $state->contentHeight, $state->innerWidth, max($font->lineHeight, $inlineFont->lineHeight, $state->inlineGroup && null !== $state->floatLineMetrics ? $this->lineMetrics->lineBoxHeight($state->floatLineMetrics) : 0.0), true);
            $state->lineStart = $left - $state->innerX;
            $state->lineEnd = $state->lineStart + $state->flowLineWidth;
            $next = $state->flowLineWidth > 0 ? null : FlowGeometry::nextFit($state->activeFloats, $state->innerX, $state->innerY + $state->contentHeight, $state->innerWidth, max($font->lineHeight, $inlineFont->lineHeight), $atomic ? $intrinsic : \PHP_FLOAT_MIN, $this->budget->shapeFitWork, $this->layoutMetrics, $inlineFont);
            if ($state->inlineGroup || $state->flowLineWidth > 0 || null === $next) {
                break;
            }
            $state->contentHeight = self::offsetReaching($state->innerY, $next);
        }
        if (!$state->inlineGroup) {
            $state->inlineX = $state->lineStart;
        }

        return true;
    }

    private function spliceDecoratedParts(BlockFlowHost $host, BlockFlowState $state, int $index, Box $part, float $firstRoom): bool
    {
        if (null === $continuations = $host->decoratedInlineParts($part, $state->innerWidth, $firstRoom, $state->style)) {
            return false;
        }
        $state->style['-renderer-inline-run-context'] = '1';
        if (!$state->inlineRunContextChecked && 'rtl' === ($state->style['direction'] ?? 'ltr') && $this->textMeasurer instanceof TextRunMeasurerInterface) {
            $state->inlineRunContext = $this->inlineParagraphSource($state->box, $state->style, $state->font, true);
            $state->inlineRunContextChecked = true;
        }
        array_splice($state->boxes, $index, 1, $continuations);

        return true;
    }

    private function indentLine(BlockFlowState $state, float $indent): void
    {
        [$state->lineStart, $state->flowLineWidth] = FlowGeometry::indentInterval($state->lineStart, $state->lineEnd - $state->lineStart, $indent, $state->style['direction'] ?? 'ltr');
        $state->lineEnd = $state->lineStart + $state->flowLineWidth;
        if (!$state->inlineGroup) {
            $state->inlineX = $state->lineStart;
        }
    }

    /**
     * An element wider than a line that paints a box of its own is cut into its words, so that it paints one box per line;
     * others wrap whole, which costs a third of it. One that could use up what the layout may still split (a word takes at
     * least one byte) is placed whole too.
     */
    private function splitOverflowingInline(BlockFlowHost $host, BlockFlowState $state, int $childIndex, Box $child, float $intrinsic, bool $handlesFloatLine): bool
    {
        $lineRoom = $state->lineEnd - $state->lineStart;
        $remaining = $state->lineEnd - $state->inlineX;
        if (!(null !== $state->indent && $intrinsic > $lineRoom || 'inline' === $child->display && $child->node instanceof \Dom\Element && $intrinsic > $lineRoom && !$state->activeFloats && !$handlesFloatLine && null === $state->indent && self::paintsBox($child) && \strlen($child->node->textContent) < $this->budget->inlineFragments || \in_array($child->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true) && $intrinsic > $lineRoom || $handlesFloatLine && $intrinsic <= $state->innerWidth && $intrinsic > $remaining || ($state->inlineX > $state->lineStart || '1' === ($child->style['-renderer-highlight'] ?? null)) && $intrinsic > $remaining || isset($state->boxes[$childIndex + 1]) && InlineFormatting::joins($child, $state->boxes[$childIndex + 1]) && $intrinsic + $host->inlineOuterWidth($state->boxes[$childIndex + 1], $state->innerWidth, $this->units->font($state->boxes[$childIndex + 1]->style, $state->style)) > $remaining)) {
            return false;
        }
        if (null === ($parts = InlineFormatting::split($child, false, $this->budget->inlineFragments)) || \count($parts) <= 1) {
            return false;
        }
        foreach ($parts as $part) {
            $state->inlineParts[$part] = true;
        }
        array_splice($state->boxes, $childIndex, 1, $parts);

        return true;
    }

    /**
     * Returns the last of the parts from the given one on that fit the line they go on, and the room of that line.
     *
     * A part too wide for what is left of the line starts the next one: the parts after it are measured against a whole
     * line when nothing can make that line narrower than this one.
     *
     * @return array{int, float}
     */
    private function lastPartOnLine(BlockFlowHost $host, BlockFlowState $state, int $index, float $width, FontStyle $font, bool $unindented): array
    {
        $lineRoom = $state->lineEnd - $state->inlineX;
        // Its trailing spaces hang, so the part goes on the next line only when it does not fit without them
        $whiteSpace = $state->boxes[$index]->style['white-space'] ?? $state->style['white-space'] ?? 'normal';
        if ($width > $lineRoom && $state->inlineGroup && $unindented && !$state->activeFloats && ('normal' === $whiteSpace && $host->inlineOuterWidth($host->trimBoundary($state->boxes[$index], true), $state->innerWidth, $font) > $lineRoom
            || 'pre-wrap' === $whiteSpace && null !== InlineFormatting::withoutHangingSpaces($state->boxes[$index]) && !$this->fitsHanging($host, $state->boxes[$index], 0.0, $lineRoom, $state->innerWidth, $font))) {
            $lineRoom = $state->lineEnd - $state->lineStart;
        }
        $room = $lineRoom - $width;
        // A line decides on its own what becomes of the spaces it starts with
        if ($room < 0 || $state->activeFloats || InlineFormatting::collapsibleWhitespace($state->boxes[$index], $state->style['white-space'] ?? 'normal') || $index > 0 && InlineFormatting::joins($state->boxes[$index - 1], $state->boxes[$index])) {
            return [$index, $lineRoom];
        }
        $last = $index;
        if (!isset($state->boxes[$last + 1]) || !InlineFormatting::continues($state->boxes[$last], $state->boxes[$last + 1]) || !$state->mergesParts ??= InlineFormatting::keepsSourceOrder($state->box, $state->style['direction'] ?? 'ltr')) {
            return [$index, $lineRoom];
        }
        while (isset($state->boxes[$last + 1]) && InlineFormatting::continues($state->boxes[$last], $next = $state->boxes[$last + 1]) && 0 <= $room -= $host->inlineOuterWidth($next, $state->innerWidth, $font)) {
            ++$last;
        }
        // Spaces at the end of the line hang past it
        if (isset($next) && $last + 1 < \count($state->boxes) && $next === $state->boxes[$last + 1] && $room < 0 && InlineFormatting::continues($state->boxes[$last], $next) && $this->fitsHanging($host, $next, 0.0, $room + $host->inlineOuterWidth($next, $state->innerWidth, $font), $state->innerWidth, $font)) {
            ++$last;
        }
        // The last part may have to stay on the line of what follows it
        while ($last > $index && isset($state->boxes[$last + 1]) && InlineFormatting::joins($state->boxes[$last], $state->boxes[$last + 1])) {
            --$last;
        }

        return [$last, $lineRoom];
    }

    private static function paintsBox(Box $box): bool
    {
        foreach ($box->style as $property => $value) {
            if ('background-image' === $property && 'none' !== $value
                || 'background-color' === $property && 'transparent' !== $value
                || 'outline-style' === $property && !\in_array($value, ['none', 'hidden'], true)
                || 'box-shadow' === $property && 'none' !== $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a box fits in the room left on a line once its preserved spaces at the end hang past it, with what joins it after.
     */
    private function fitsHanging(BlockFlowHost $host, Box $box, float $after, float $room, float $width, FontStyle $font): bool
    {
        if (0.0 !== $after || null === $trimmed = InlineFormatting::withoutHangingSpaces($box)) {
            return false;
        }

        return $host->inlineOuterWidth($trimmed, $width, $font) <= $room;
    }

    private function runBelowFloats(BlockFlowState $state, FontStyle $inlineFont, float $runWidth): void
    {
        $font = $state->font;
        while (null !== $next = FlowGeometry::nextFit($state->activeFloats, $state->innerX, $state->innerY + $state->contentHeight, $state->innerWidth, max($font->lineHeight, $inlineFont->lineHeight), $runWidth, $this->budget->shapeFitWork, $this->layoutMetrics, $inlineFont)) {
            $state->contentHeight = self::offsetReaching($state->innerY, $next);
            [$left, $state->flowLineWidth] = FlowGeometry::interval($state->activeFloats, $state->innerX, $next, $state->innerWidth, max($font->lineHeight, $inlineFont->lineHeight), true);
            $state->lineStart = $left - $state->innerX;
            $state->lineEnd = $state->lineStart + $state->flowLineWidth;
            $state->inlineX = $state->lineStart;
            if ($runWidth <= $state->flowLineWidth) {
                break;
            }
        }
    }

    private function wrapBeforeChild(BlockFlowHost $host, BlockFlowState $state, bool $inline, bool $handlesFloatLine, FontStyle $inlineFont): void
    {
        $font = $state->font;
        $this->lineAlignment->align($host, $state, true, !$inline);
        $state->contentHeight += $state->lineHeight;
        $state->inlineX = $state->lineHeight = 0.0;
        $state->indentFirst = false;
        $state->indentForced = false;
        $state->lineStart = 0.0;
        $state->lineEnd = $state->flowLineWidth = $state->innerWidth;
        if ($handlesFloatLine) {
            [$left, $state->flowLineWidth] = FlowGeometry::interval($state->activeFloats, $state->innerX, $state->innerY + $state->contentHeight, $state->innerWidth, max($font->lineHeight, $inlineFont->lineHeight, $state->inlineGroup && null !== $state->floatLineMetrics ? $this->lineMetrics->lineBoxHeight($state->floatLineMetrics) : 0.0), true);
            $state->lineStart = $left - $state->innerX;
            $state->lineEnd = $state->lineStart + $state->flowLineWidth;
            $state->inlineX = $state->lineStart;
        }
        if ($inline && null !== $state->indent) {
            $this->indentLine($state, $state->indent[1]);
        }
        if (isset($state->style['-renderer-line-context'])) {
            $state->style['-renderer-line-context'] = '1';
        }
    }

    private function emergencySplit(BlockFlowState $state, int $childIndex, int $runEnd): bool
    {
        $emergencyParts = [];
        for ($index = $childIndex; $index < $runEnd; ++$index) {
            array_push($emergencyParts, ...(InlineFormatting::split($state->boxes[$index], true, $this->budget->inlineFragments) ?? [$state->boxes[$index]]));
        }
        if (\count($emergencyParts) <= $runEnd - $childIndex) {
            return false;
        }
        foreach ($emergencyParts as $part) {
            $state->inlineParts[$part] = true;
        }
        array_splice($state->boxes, $childIndex, $runEnd - $childIndex, $emergencyParts);

        return true;
    }

    /**
     * @param array<string, mixed> $blockMargin
     */
    private function collapsedTop(BlockFlowState $state, Box $child, array $blockMargin): float
    {
        if (null === $state->pendingMargin) {
            $state->marginBase = $state->contentHeight;
        }
        if (!$state->firstMarginSeparated && isset($state->marginInfo['first'][spl_object_id($child)])) {
            $state->pendingMargin = null;
            $state->marginBase = $state->contentHeight = 0.0;

            return $state->innerY - $blockMargin['top']->value();
        }
        if (null !== $state->pendingMargin) {
            $merged = $state->pendingMargin->merge($blockMargin['top']);

            return $state->innerY + $state->marginBase + $merged->value() - $blockMargin['top']->value();
        }

        return $state->innerY + $state->contentHeight;
    }

    /**
     * @param array<string, mixed> $blockMargin
     */
    private function clearedTop(BlockFlowState $state, Box $child, float $childY, array $blockMargin): ?float
    {
        $hypothetical = isset($state->marginInfo['clearance-first'][spl_object_id($child)]) ? $state->innerY : $childY + $blockMargin['top']->value();
        $clearSide = $child->style['clear'] ?? 'none';
        $clear = FlowGeometry::clear($state->activeFloats, $hypothetical, $clearSide);
        $zeroClearance = 'none' !== $clearSide && $clear === $hypothetical && array_any($state->activeFloats, static fn (array $float): bool => ('both' === $clearSide || $float['side'] === $clearSide) && $float['bounds']->y + $float['bounds']->height === $hypothetical);
        if (!($clear > $hypothetical || $zeroClearance)) {
            return null;
        }
        $state->usedClearance = true;
        if (isset($state->marginInfo['first'][spl_object_id($child)]) || isset($state->marginInfo['clearance-first'][spl_object_id($child)])) {
            $state->firstMarginSeparated = true;
        }
        $state->pendingMargin = null;
        $state->marginBase = $state->contentHeight = self::offsetReaching($state->innerY, $clear);

        return $clear - $blockMargin['top']->value();
    }

    /**
     * @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $escapingFloats
     */
    private function adoptEscapingFloats(BlockFlowState $state, array $escapingFloats): void
    {
        foreach ($escapingFloats as $descendantFloat) {
            $state->activeFloats[] = $descendantFloat;
            $state->ownFloatBottom = max($state->ownFloatBottom, $descendantFloat['bounds']->y + $descendantFloat['bounds']->height);
            $state->lastFloatTop = max($state->lastFloatTop, $descendantFloat['bounds']->y);
        }
    }

    /**
     * @param array{float, float, float, float} $inlineMargin
     * @param array{float, float}               $verticalMargins
     */
    private function fitBesideFloats(BlockFlowHost $host, BlockFlowState $state, Fragment $fragment, float $childX, float $childY, bool $atomic, array $inlineMargin, array $verticalMargins): Fragment
    {
        $indent = $state->indent;
        $state->floatLineFont ??= $this->units->font($state->style, []);
        $state->floatLineStrut ??= $this->lineMetrics->lineStrut($state->floatLineFont);
        $baseMetrics = [$state->floatLineStrut[0], $state->floatLineStrut[1], 0.0];
        $previousLine = $state->inlineGroup ? $state->floatLineMetrics : $baseMetrics;
        if (null === $previousLine) {
            // Floats can enter an already started line. Accumulate its earlier runs once.
            $previousLine = $baseMetrics;
            foreach ($state->inlineGroup as $index) {
                $previousLine = LineMetrics::extendLineMetrics($previousLine, $this->lineMetrics->inlineVerticalMetrics($state->children[$index], $state->floatLineFont, $state->floatLineStrut[2], $state->style, $state->inlineMargins[$index] ?? [0.0, 0.0]));
            }
        }
        $item = $this->lineMetrics->inlineVerticalMetrics($fragment, $state->floatLineFont, $state->floatLineStrut[2], $state->style, $verticalMargins);
        $prospectiveLine = LineMetrics::extendLineMetrics($previousLine, $item);
        $outerWidth = $fragment->bounds->width + $inlineMargin[1] + $inlineMargin[3];
        $outerHeight = max($this->lineMetrics->lineBoxHeight($prospectiveLine), $atomic ? $fragment->bounds->height + $inlineMargin[0] + $inlineMargin[2] : 0.0);
        $normalLeft = $state->inlineGroup ? $state->inlineStart : $childX;
        $normalRight = max($state->innerX + $state->inlineX, $childX + $outerWidth);
        [$left, $room] = FlowGeometry::interval($state->activeFloats, $state->innerX, $state->innerY + $state->contentHeight, $state->innerWidth, $outerHeight, true);
        if (null !== $indent) {
            [$left, $room] = FlowGeometry::indentInterval($left, $room, $indent[$state->indentFirst || $indent[2] && $state->indentForced ? 0 : 1], $state->style['direction'] ?? 'ltr');
        }
        if ($normalLeft < $left || $normalRight > $left + $room) {
            if ($normalRight - $normalLeft <= $room) {
                // Keep a fitting line together. Older runs receive this origin change only at finalization.
                $dx = $left - $normalLeft;
                $state->floatLineShift += $dx;
                $state->inlineX += $dx;
                $childX += $dx;
                $fragment = $host->translate($fragment, $dx, 0.0);
                $state->inlineStart = $left;
            } else {
                if ($state->inlineGroup) {
                    $this->lineAlignment->align($host, $state, true, false);
                    $state->contentHeight += $state->lineHeight;
                    $state->lineHeight = 0.0;
                    $state->indentFirst = $state->indentForced = false;
                }
                $prospectiveLine = LineMetrics::extendLineMetrics($baseMetrics, $item);
                $outerHeight = max($this->lineMetrics->lineBoxHeight($prospectiveLine), $atomic ? $fragment->bounds->height + $inlineMargin[0] + $inlineMargin[2] : 0.0);
                $top = $state->innerY + $state->contentHeight;
                while (true) {
                    [$left, $room] = FlowGeometry::interval($state->activeFloats, $state->innerX, $top, $state->innerWidth, $outerHeight, true);
                    if (null !== $indent) {
                        [$left, $room] = FlowGeometry::indentInterval($left, $room, $indent[$state->indentFirst || $indent[2] && $state->indentForced ? 0 : 1], $state->style['direction'] ?? 'ltr');
                    }
                    $next = $outerWidth <= $room ? null : FlowGeometry::nextFit($state->activeFloats, $state->innerX, $top, $state->innerWidth, $outerHeight, $outerWidth, $this->budget->shapeFitWork, $this->layoutMetrics, $state->floatLineFont);
                    if ($outerWidth <= $room || null === $next) {
                        break;
                    }
                    $top = $next;
                }
                $fragment = $host->translate($fragment, $left - $childX, $top - $childY);
                $childX = $left;
                $state->contentHeight = $top - $state->innerY;
                $state->inlineX = $left - $state->innerX;
            }
            $state->flowLineWidth = $room;
            $state->lineEnd = $left - $state->innerX + $room;
        }
        if (!$state->inlineGroup) {
            $state->inlineStart = $childX;
        }
        $state->floatLineMetrics = $prospectiveLine;

        return $fragment;
    }

    /**
     * @param array{float, float, float, float} $inlineMargin
     * @param array{float, float}               $verticalMargins
     */
    private function addInline(BlockFlowHost $host, BlockFlowState $state, int $childIndex, Box $child, Fragment $fragment, array $inlineMargin, array $verticalMargins, bool $wrapInline, float $bottom): void
    {
        $box = $state->box;
        $state->bottomMarginSeparated = $state->lastMarginCollapsed = false;
        if ($state->activeFloats) {
            $state->inlineOffsets[\count($state->children)] = $state->floatLineShift;
        }
        if ('1' === ($fragment->style['-renderer-line-crossed'] ?? null)) {
            $state->style['-renderer-line-context'] = '1';
            $state->style['-renderer-line-crossed'] = '1';
        }
        if ([0.0, 0.0] !== $verticalMargins) {
            $state->inlineMargins[\count($state->children)] = $verticalMargins;
        }
        $state->inlineGroup[] = \count($state->children);
        $state->children[] = $fragment;
        $state->inlineX += $fragment->bounds->width + $inlineMargin[1] + $inlineMargin[3];
        $state->lineHeight = max($state->lineHeight, $bottom - $state->contentHeight);
        $next = $state->boxes[$childIndex + 1] ?? null;
        if ($wrapInline && $state->inlineX >= $state->lineEnd && 'line-break' !== $next?->display && (null === $next || !InlineFormatting::joins($child, $next))) {
            $this->lineAlignment->align($host, $state, null !== $next || !\in_array($box->display, ['inline', 'ruby'], true) || $state->root, false, false, null === $next && !$state->activeFloats && 0.0 === $state->contentHeight ? $box : null);
            $state->contentHeight += $state->lineHeight;
            $state->inlineX = $state->lineHeight = 0.0;
            $state->indentFirst = false;
            $state->indentForced = false;
            if (isset($state->style['-renderer-line-context'])) {
                $state->style['-renderer-line-context'] = '1';
            }
        }
    }

    /**
     * @param array<string, mixed>|null $blockMargin
     */
    private function addBlock(BlockFlowState $state, Box $child, Fragment $fragment, ?array $blockMargin, bool $hasClearance, float $bottom): void
    {
        $state->children[] = $fragment;
        if ($fragment->bounds->height > 0.0) {
            $state->indentFirst = false;
            $state->indentForced = false;
        }
        $childFont = $this->units->font($child->style, $state->style);
        $childMargin = $blockMargin['margin'] ?? $this->units->edges($child->style, 'margin', $state->innerWidth, $childFont);
        if (null === $blockMargin) {
            $state->bottomMarginSeparated = $state->lastMarginCollapsed = false;
            $state->pendingMargin = null;
            $state->contentHeight = $bottom + $childMargin[2];

            return;
        }
        if ($hasClearance) {
            $state->bottomMarginSeparated = true;
        } elseif (!$blockMargin['through']) {
            $state->bottomMarginSeparated = false;
        }
        $state->lastMarginCollapsed = isset($state->marginInfo['last'][spl_object_id($child)]);
        if ($blockMargin['through'] && !$hasClearance) {
            $state->pendingMargin = null === $state->pendingMargin ? $blockMargin['top'] : $state->pendingMargin->merge($blockMargin['top']);
        } else {
            $state->marginBase = $bottom;
            $state->pendingMargin = $hasClearance ? $blockMargin['clearance-bottom'] : $blockMargin['bottom'];
        }
        if (!$state->firstMarginSeparated && !$hasClearance && isset($state->marginInfo['first'][spl_object_id($child)]) && $blockMargin['through']) {
            $state->pendingMargin = null;
            $state->contentHeight = 0.0;
        } else {
            $state->contentHeight = $state->marginBase + ($state->lastMarginCollapsed ? 0.0 : $state->pendingMargin->value());
        }
    }

    private function markerAtFirstLine(BlockFlowHost $host, BlockFlowState $state, Fragment $marker, Fragment $content): Fragment
    {
        // Blocked float bands create empty placeholders before the first usable text line.
        foreach ($content->children as $line) {
            if (null === $line->text || '' === $line->text) {
                continue;
            }
            [$markerLeft, $markerRoom] = FlowGeometry::interval($state->activeFloats, $state->innerX, $line->bounds->y, $state->innerWidth, $line->bounds->height, true);
            $markerX = 'rtl' === ($state->style['direction'] ?? 'ltr') ? $markerLeft + $markerRoom : $markerLeft - $marker->bounds->width;
            $markerY = $line->bounds->y + ((float) ($line->style['-renderer-baseline'] ?? $line->bounds->height) - LineMetrics::inlineBaselineOffset($marker));
            $dx = $markerX - $marker->bounds->x;
            $dy = $markerY - $marker->bounds->y;

            return 0.0 !== $dx || 0.0 !== $dy ? $host->translate($marker, $dx, $dy) : $marker;
        }

        return $marker;
    }

    /**
     * @param array<string, mixed>|null $initial
     */
    private function placeFloat(BlockFlowHost $host, BlockFlowState $state, Box $child, ?array $initial, string $float, FontStyle $font, float $availableHeight, bool $inLine): void
    {
        $floatStyle = $child->style;
        $floatFont = $this->units->font($floatStyle, $state->style);
        $floatPadding = $host->padding($child, $floatStyle, $state->innerWidth, $floatFont);
        $floatBorders = $this->units->borders($floatStyle, $state->innerWidth, $floatFont);
        $floatWidth = null !== $initial ? $initial['width'] + $floatPadding[1] + $floatPadding[3] + $floatBorders[1] + $floatBorders[3] : (!isset($floatStyle['width']) ? min($state->innerWidth, $host->intrinsicWidth($child, $floatFont) + $floatPadding[1] + $floatPadding[3] + $floatBorders[1] + $floatBorders[3]) : null);
        $floatBox = $host->copiedBox($child, new Box($child->node, $child->display, $floatStyle, $child->children, $child->text, $child->image, $child->selection, $child->pseudoElement, $child->topLayer, $child->borderImage, $child->anchor, $child->replacedContent, $child->anchorReferences, $child->positionTries, $child->tableSpans));
        $fragment = $host->place($floatBox, 0.0, 0.0, $state->innerWidth, $availableHeight, $state->style, $floatWidth, [], null !== $initial ? $initial['height'] + $floatPadding[0] + $floatPadding[2] + $floatBorders[0] + $floatBorders[2] : null);
        $margin = $this->units->edges($child->style, 'margin', $state->innerWidth, $this->units->font($floatStyle, $state->style));
        $outerWidth = max(0.0, $fragment->bounds->width + $margin[1] + $margin[3]);
        $top = max($state->innerY + $state->contentHeight, $state->lastFloatTop);
        $gap = FlowGeometry::floatGap($floatBox, $floatFont, $this->layoutMetrics);
        if ($inLine && $outerWidth + $gap + $state->innerX + $state->inlineX - $state->inlineStart > $state->flowLineWidth) {
            $top = max($top, $state->innerY + $state->contentHeight + $state->lineHeight);
        }
        while (true) {
            [$left, $room] = FlowGeometry::interval($state->activeFloats, $state->innerX, $top, $state->innerWidth, max($font->lineHeight, $fragment->bounds->height));
            $next = FlowGeometry::nextEnd($state->activeFloats, $top);
            if ($outerWidth <= $room || null === $next) {
                break;
            }
            $top = $next;
        }
        $left = 'left' === $float ? $left : $left + $room - $outerWidth;
        $fragment = $host->translate($fragment, $left, $top + (null !== $initial ? $initial['offset'] - $floatPadding[0] - $floatBorders[0] : 0.0));
        $state->children[] = $fragment;
        if (null !== $initial && $initial['align']) {
            $state->initialIndices[] = array_key_last($state->children);
        }
        $outer = new Rect($left, $top, $outerWidth, max(0.0, $fragment->bounds->height + (null !== $initial ? $fragment->bounds->y - $top : $margin[0]) + $margin[2], $initial['exclusion'] ?? 0.0));
        $exclusion = $gap > 0 ? new Rect($outer->x - ('right' === $float ? $gap : 0.0), $outer->y, $outer->width + $gap, $outer->height) : $outer;
        $entry = ['side' => $float, 'bounds' => $exclusion];
        if (null !== $initial) {
            $entry['initial-letter'] = true;
        }
        if (null !== $shape = $host->floatShape($floatStyle, $floatFont, $fragment, $outer, $margin, $floatBorders, $floatPadding, $state->innerWidth, null !== $floatBox->image)) {
            $entry['shape'] = $shape;
            $entry['shape-gap'] = $gap;
            $metrics = $this->layoutMetrics;
            $entry['shape-quantize'] = static fn (float $distance): float => $metrics?->constrainLength($distance, 'shape-exclusion-width', false, $floatFont) ?? $distance;
        }
        $state->activeFloats[] = $entry;
        if ($inLine) {
            [$left, $state->flowLineWidth] = FlowGeometry::interval($state->activeFloats, $state->innerX, $state->innerY + $state->contentHeight, $state->innerWidth, max($font->lineHeight, $state->lineHeight), true);
            $dx = $left - $state->inlineStart;
            $state->floatLineShift += $dx;
            $state->inlineX += $dx;
            $state->inlineStart = $left;
        }
        $state->lastFloatTop = $top;
        $state->ownFloatBottom = max($state->ownFloatBottom, $outer->y + $outer->height);
        if (null !== $initial) {
            $state->contentHeight += $initial['raise'];
            $state->lineHeight = max($state->lineHeight, $font->lineHeight);
        }
    }

    private function inlineParagraphSource(Box $paragraph, array $style, FontStyle $font, bool $decorated = false): ?array
    {
        $fontValues = get_object_vars($font);
        unset($fontValues['direction']);
        $text = '';
        $characters = $nodes = $bytes = 0;
        $sources = [];
        if (\count($paragraph->children) > self::MAX_SOURCE_NODES) {
            return null;
        }
        $pending = array_reverse($paragraph->children);
        while ($pending) {
            $part = array_pop($pending);
            if (\is_string($part)) {
                if (($bytes += \strlen($part)) > self::MAX_SOURCE_BYTES) {
                    return null;
                }
                $text .= $part;
                ++$characters;
                continue;
            }
            if (++$nodes > self::MAX_SOURCE_NODES) {
                return null;
            }
            if ('none' === $part->display) {
                continue;
            }
            $values = $part->style;
            if (!\in_array($part->display, ['inline', 'contents'], true) || null !== $part->pseudoElement || null !== $part->topLayer || InlineFormatting::atomicInline($part)
                || 'static' !== ($values['position'] ?? 'static') || 'none' !== ($values['float'] ?? 'none') || 'baseline' !== ($values['vertical-align'] ?? 'baseline')
                || 'horizontal-tb' !== ($values['writing-mode'] ?? 'horizontal-tb') || !\in_array($values['white-space'] ?? 'normal', ['normal', 'nowrap'], true) || 'collapse' !== ($values['white-space-collapse'] ?? 'collapse')
                || array_any(['transform', 'translate', 'rotate', 'scale'], static fn (string $property): bool => 'none' !== ($values[$property] ?? 'none'))) {
                return null;
            }
            if (!$decorated) {
                foreach (['padding', 'padding-left', 'padding-right', 'margin', 'margin-left', 'margin-right', 'border-width', 'border-left-width', 'border-right-width'] as $property) {
                    if (!\in_array($values[$property] ?? '0', ['0', '0px'], true)) {
                        return null;
                    }
                }
            }
            $partFont = get_object_vars($this->units->font($values, $style));
            unset($partFont['direction']);
            if ($partFont !== $fontValues || !\in_array($values['unicode-bidi'] ?? 'normal', ['normal', 'isolate'], true)) {
                return null;
            }
            if ('isolate' === ($values['unicode-bidi'] ?? 'normal')) {
                if (($bytes += 3) > self::MAX_SOURCE_BYTES) {
                    return null;
                }
                $text .= 'rtl' === ($values['direction'] ?? 'ltr') ? "\u{2067}" : "\u{2066}";
                ++$characters;
                $pending[] = "\u{2069}";
            }
            if (null !== $part->text) {
                if (!$part->node instanceof \Dom\Text || $part->children || isset($sources[spl_object_id($part->node)]) || false !== strpbrk($part->node->data, "\t\r\n\f") || preg_match('/[\x00-\x1f\x{2028}-\x{202e}\x{2066}-\x{2069}]/u', $part->text)) {
                    return null;
                }
                if (($bytes += \strlen($part->text) + 128) > self::MAX_SOURCE_BYTES) {
                    return null;
                }
                $sources[spl_object_id($part->node)] = [$part->node, $characters, $part->text, 0, 0];
                $text .= $part->text;
                $characters += LineBreaks::graphemeCount($part->text);
            }
            if (\count($pending) + \count($part->children) > self::MAX_SOURCE_NODES) {
                return null;
            }
            foreach (array_reverse($part->children) as $child) {
                $pending[] = $child;
            }
        }
        if ($characters + 1 > intdiv(self::MAX_SOURCE_BYTES - $bytes, 64)) {
            return null;
        }

        return ['text' => $text, 'sources' => $sources, 'characters' => $characters, 'bytes' => $bytes];
    }

    /** @param list<Fragment> $children */
    private function contextualInlineDirection(Box $paragraph, array $children, array $style, FontStyle $font): array
    {
        if ('rtl' !== ($style['direction'] ?? 'ltr') || null !== $paragraph->replacedContent || null !== $paragraph->image || null !== $paragraph->topLayer || 'static' !== ($style['position'] ?? 'static') || 'none' !== ($style['float'] ?? 'none')
            || array_any(['transform', 'translate', 'rotate', 'scale'], static fn (string $property): bool => 'none' !== ($style[$property] ?? 'none')) || !\in_array($paragraph->display, ['block', 'flow-root', 'list-item'], true) || \count($paragraph->children) < 2
            || 'horizontal-tb' !== ($style['writing-mode'] ?? 'horizontal-tb') || !\in_array($style['white-space'] ?? 'normal', ['normal', 'nowrap'], true) || 'collapse' !== ($style['white-space-collapse'] ?? 'collapse')
            || 'justify' === ($style['text-align'] ?? 'start') || 'justify' === ($style['text-align-last'] ?? 'auto') || !\in_array($style['unicode-bidi'] ?? 'normal', ['normal', 'isolate'], true)) {
            return $children;
        }
        $source = $this->inlineParagraphSource($paragraph, $style, $font);
        if (null === $source) {
            return $children;
        }
        ['text' => $text, 'sources' => $sources, 'characters' => $characters, 'bytes' => $bytes] = $source;
        if (\count($sources) < 2 || \count($children) > self::MAX_SOURCE_NODES || $characters + 1 > intdiv(self::MAX_SOURCE_BYTES - $bytes, 64)) {
            return $children;
        }
        $bytes += ($characters + 1) * 64;
        $measurement = $this->units->measureText($text, $font);
        $positions = $measurement->caretPositions;
        if (null !== $measurement->atomicClusterBoundaries || null === $positions || \count($positions) !== $characters + 1 || 0 !== $positions[0] && 0.0 !== $positions[0]) {
            return $children;
        }
        for ($i = 1; $i < \count($positions); ++$i) {
            if (!is_finite($positions[$i]) || $positions[$i] < $positions[$i - 1]) {
                return $children;
            }
        }
        $pending = array_reverse($children);
        $order = $mapped = $lines = [];
        while ($pending) {
            $fragment = array_pop($pending);
            if (\count($order) >= self::MAX_SOURCE_NODES || ($bytes += 128) > self::MAX_SOURCE_BYTES || \count($pending) + \count($fragment->children) > self::MAX_SOURCE_NODES) {
                return $children;
            }
            $order[] = $fragment;
            foreach (array_reverse($fragment->children) as $child) {
                $pending[] = $child;
            }
            if (null === $fragment->text || '' === $fragment->text) {
                continue;
            }
            if (!$fragment->node instanceof \Dom\Text || !isset($sources[$id = spl_object_id($fragment->node)])) {
                return $children;
            }
            $source = $sources[$id];
            $start = strpos($source[2], $fragment->text, $source[3]);
            if (false === $start || '' !== trim(substr($source[2], $source[3], $start - $source[3]), ' ')) {
                return $children;
            }
            $from = $source[1] + $source[4] + $start - $source[3];
            $length = LineBreaks::graphemeCount($fragment->text);
            $sources[$id][3] = $start + \strlen($fragment->text);
            $sources[$id][4] = $from - $source[1] + $length;
            $advance = (float) ($positions[$from + $length] - $positions[$from]);
            $line = pack('d', 0.0 === $fragment->bounds->y ? 0.0 : $fragment->bounds->y);
            $lines[$line] ??= [$fragment->bounds->x, $positions[$from]];
            if ($advance !== $fragment->bounds->width || $fragment->bounds->x !== $lines[$line][0] + ($positions[$from] - $lines[$line][1])) {
                return $children;
            }
            $mapped[spl_object_id($fragment)] = [$from, $length];
        }
        $replacements = [];
        foreach (array_reverse($order) as $fragment) {
            $nested = array_map(static fn (Fragment $child): Fragment => $replacements[spl_object_id($child)] ?? $child, $fragment->children);
            $values = $fragment->style;
            $run = $fragment->run;
            if (isset($mapped[spl_object_id($fragment)])) {
                [$from, $length] = $mapped[spl_object_id($fragment)];
                $values['direction'] = 'ltr';
                if (null !== $run) {
                    $carets = array_map(static fn (int|float $position): float => $position - $positions[$from], \array_slice($positions, $from, $length + 1));
                    $run = new TextRun($run->start, $run->end, $run->selection, $run->sourceOffsets, $carets);
                }
            }
            if ($values !== $fragment->style || $nested !== $fragment->children || $run !== $fragment->run) {
                $replacements[spl_object_id($fragment)] = new Fragment($fragment->node, $fragment->bounds, $values, $fragment->text, $nested, $fragment->image, $fragment->transform, $fragment->backgrounds, $run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
            }
        }

        return array_map(static fn (Fragment $child): Fragment => $replacements[spl_object_id($child)] ?? $child, $children);
    }

    private static function contentless(Fragment $fragment): bool
    {
        self::$contentlessFragments ??= new \WeakMap();

        return self::$contentlessFragments[$fragment] ??= 'inline' === ($fragment->style['display'] ?? null) && null === $fragment->text && null === $fragment->image && null === $fragment->content && null === $fragment->pseudoElement && array_all($fragment->children, self::contentless(...));
    }
}
