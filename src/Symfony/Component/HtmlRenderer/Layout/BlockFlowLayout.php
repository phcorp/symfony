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

use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Html\Namespaces;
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
    // The bytes of the text before a part of one text on a line past which it starts again at the part before it, as LayoutUnits keeps measurements up to that
    private const PART_RUN_BYTES = 256;
    /** @var \WeakMap<Fragment, bool>|null */
    private static ?\WeakMap $contentlessFragments = null;

    public function __construct(private readonly LayoutUnits $units, private readonly LineMetrics $lineMetrics, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly LayoutBudget $budget, private readonly LineAlignment $lineAlignment, private readonly PlacementMemo $placements = new PlacementMemo())
    {
    }

    /**
     * @param list<Box> $boxes
     * @param bool      $indefiniteHeight Whether the containing block of the boxes has an automatic height
     */
    public function layout(BlockFlowHostInterface $host, BlockFlowState $state, array $boxes, float $availableHeight, float $childAvailableHeight, bool $indefiniteHeight, ?float $guessHeight, ?int $scrollbarKey, float $paddingBottom, float $inlineAdvance, float $lengthWidth, bool $sourcePositions): void
    {
        $box = $state->box;
        $indent = $state->indent;
        $state->boxes = $boxes;
        $state->percentageBase = $childAvailableHeight;
        $state->indefiniteHeight = $indefiniteHeight;
        if (null !== $indent) {
            self::markInlineParts($state);
        }
        $guessKey = null === $guessHeight ? null : $scrollbarKey;
        // Like Chrome, the percentages of the margins of the boxes in an inline box resolve against the width of its containing block
        $percentWidth = isset($state->style['-renderer-inline-decoration']) ? $lengthWidth : $state->innerWidth;
        for ($childIndex = 0; $childIndex < \count($state->boxes); ++$childIndex) {
            // Only a child placed past the height makes the overflow certain, so that the pass without the scrollbar could not settle
            if (null !== $guessKey && $state->contentHeight > $guessHeight && [] !== $state->children && ($last = $state->children[array_key_last($state->children)])->bounds->y + $last->bounds->height - $state->innerY > $guessHeight + $paddingBottom) {
                $host->guessScrollbar($guessKey);
            }
            $child = $state->boxes[$childIndex];
            if ($this->placeOutOfLine($host, $state, $child, $availableHeight, $sourcePositions)) {
                continue;
            }
            $blockClearance = (\in_array($child->display, ['block', 'flow-root', 'list-item'], true) || 'none' !== ($child->style['clear'] ?? 'none') && \in_array($child->display, ['flex', 'grid', 'table'], true)) && 'none' === ($child->style['float'] ?? 'none');
            $hasClearance = !$blockClearance && $this->clearInlineLevel($host, $state, $child);
            if (null === $child = $this->placeUnlessFloat($host, $state, $child, $childAvailableHeight, $indefiniteHeight)) {
                continue;
            }
            $inline = \in_array($child->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby', 'ruby-pair'], true);
            $atomic = InlineFormatting::atomicInline($child);
            $inlineFont = $this->units->font($child->style, $state->style);
            $inlineMargin = $inline ? $this->units->edges($child->style, 'margin', $percentWidth, $inlineFont) : [0.0, 0.0, 0.0, 0.0];
            $preservedInline = \in_array($child->style['white-space'] ?? $state->style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && \in_array($child->display, ['inline', 'ruby'], true) && null === $child->image && null === $child->replacedContent;
            $childAdvance = $preservedInline ? $inlineAdvance + $state->inlineX : 0.0;
            // The rest of a broken ruby pair is as wide as the words it has left, which are not measured again for each line
            $intrinsic = $inline ? (isset($state->rubyRests[$child]) ? $state->rubyRests[$child][0]->width($state->rubyRests[$child][1], $state->rubyRests[$child][2]) : $this->inlineOuterWidth($host, $state, $child, $percentWidth, $inlineFont, $childAdvance)) : 0.0;
            $state->lineStart = 0.0;
            $state->lineEnd = $state->innerWidth;
            $handlesFloatLine = $inline && $this->lineBesideFloats($host, $state, $child, $inlineFont, $atomic, $intrinsic);
            // The indent of the line it starts leaves the box the rest of that line, as content before it would; a right-to-left
            // line keeps its indent off its end, which the content before the box does not count
            $firstIndent = null === $indent || $state->inlineGroup && 'rtl' !== ($state->style['direction'] ?? 'ltr') ? 0.0 : self::lineIndent($state);
            // A box that holds decorated boxes is cut as they are when it does not fit whole, or when it holds a forced break,
            // which a decorated box in it would break at and it with it, like Chrome; the cheap tests come first, as most boxes
            // of a line are texts that fit
            if ($inline && (InlineFormatting::mayDecorate($child->style) || (LayoutUnits::overflowsLine($intrinsic, ($this->lineAlignment->annotations ? $this->lineRoom($host, $state, $childIndex) : $state->lineEnd - $state->inlineX) - $firstIndent) || $child->children && InlineFormatting::holdsLineBreak($child, $this->placements)) && InlineFormatting::holdsDecorated($child, $this->placements)) && self::cutsDecoratedParts($state) && $this->spliceDecoratedParts($host, $state, $childIndex, $child, max(0.0, ($this->lineAlignment->annotations ? $this->lineRoom($host, $state, $childIndex, within: false) : $state->lineEnd - $state->inlineX) - $firstIndent), isset($state->decoratedStays[$child]), preceded: [] !== $state->inlineGroup, lineRoom: $handlesFloatLine ? null : $state->lineEnd - $state->lineStart)) {
                $child = $state->boxes[$childIndex];
                $inline = 'line-break' !== $child->display;
                $atomic = InlineFormatting::atomicInline($child);
                $inlineMargin = $inline ? $this->units->edges($child->style, 'margin', $percentWidth, $inlineFont) : [0.0, 0.0, 0.0, 0.0];
                $intrinsic = $inline ? $this->inlineOuterWidth($host, $state, $child, $percentWidth, $inlineFont) : 0.0;
                // Its first part may go beside floats where the whole box was too wide to
                if (!$handlesFloatLine && $inline) {
                    $state->lineStart = 0.0;
                    $state->lineEnd = $state->innerWidth;
                    $handlesFloatLine = $this->lineBesideFloats($host, $state, $child, $inlineFont, $atomic, $intrinsic);
                }
            }
            if ($inline && null !== $indent) {
                $this->indentLine($state, self::lineIndent($state));
            }
            if ($inline && $this->splitOverflowingInline($host, $state, $childIndex, $child, $intrinsic, $handlesFloatLine)) {
                $child = $state->boxes[$childIndex];
                $intrinsic = $this->inlineOuterWidth($host, $state, $child, $percentWidth, $inlineFont);
                // Like Chrome, its first part goes beside the floats that the whole box was too wide to go beside
                if (!$handlesFloatLine) {
                    $state->lineStart = 0.0;
                    $state->lineEnd = $state->innerWidth;
                    $handlesFloatLine = $this->lineBesideFloats($host, $state, $child, $inlineFont, $atomic, $intrinsic);
                    if ($handlesFloatLine && null !== $indent) {
                        $this->indentLine($state, self::lineIndent($state));
                    }
                }
            }
            // Only the lines that hold ruby boxes, in a document with ruby, look for pairs to break
            if ($inline && $this->lineAlignment->annotations && $this->holdsRuby($state) && $this->breakRubyPair($host, $state, $childIndex, $child, $intrinsic)) {
                $child = $state->boxes[$childIndex];
                $intrinsic = $this->inlineOuterWidth($host, $state, $child, $percentWidth, $inlineFont);
            }
            $merging = isset($state->restart[1]) && $state->restart[0] === $childIndex;
            // The box before merged parts is the one before the first of them
            $previousIndex = $merging ? $state->restart[1] : $childIndex - 1;
            if (isset($state->inlineParts[$child]) && null !== $merged = $this->mergedLineParts($host, $state, $childIndex, $intrinsic, $inlineFont, null === $indent)) {
                [$childIndex, $child, $intrinsic] = $merged;
                $merging = true;
            }
            $fragmentedInline = isset($state->inlineParts[$child]);
            if ($fragmentedInline && LayoutUnits::overflowsLine($intrinsic, ($this->lineAlignment->annotations ? $this->lineRoom($host, $state, $childIndex) : $state->lineEnd - $state->inlineX) - (null === $state->kerning ? 0.0 : $this->kerned($state, $childIndex, $childIndex + 1)))) {
                [$child, $intrinsic] = $this->trimmedToFit($host, $state, $childIndex, $child, $intrinsic, $inlineFont);
            }
            // A float between two inline boxes leaves them joined, or not, as without it
            $joinedPrevious = null !== ($previousInFlow = self::previousInFlow($state, $previousIndex + 1)) && InlineFormatting::joins($previousInFlow, $child);
            // Like Chrome, the edges of inline boxes without content are no break opportunity: such a box stays on the line
            // of the content before it, and the content after it joins that content as without it, or stays at the start of
            // the line when there is none and it does not break
            $contentless = $inline && $this->contentlessBox($child);
            // Like Chrome, the first part of a box cut at its lines that holds only its start edges, its first word going to
            // the next line, goes there too when those edges do not fit after the content before it: the box is cut again there
            $startEdges = $contentless && (isset($state->decoratedMoves[$child]) || isset($state->joinedCuts[$child])) && self::startEdgesAlone($state, $childIndex, $child);
            $leading = false;
            if ($inline && !$joinedPrevious && null !== $previousInFlow && $this->contentlessBox($previousInFlow)) {
                $joinedPrevious = null !== ($before = $this->contentBefore($state, $previousIndex + 1)) && InlineFormatting::joins($before, $child);
                // A box that breaks into lines still starts after them: its first part goes on their line
                $leading = null === $before && !$this->breaksIntoParts($child);
            }
            // Like Chrome, an absolutely positioned box after a space lets the line break before it, also before the preserved
            // spaces after it, which the spaces before it then no longer join
            if ($joinedPrevious && $state->positioned && $inline && self::positionedAfterSpace($state, $childIndex, $child)) {
                $joinedPrevious = false;
                $afterPositioned = $child;
            }
            [$runWidth, $runEnd] = $inline && !$joinedPrevious && !$contentless ? $this->joinedRun($host, $state, $childIndex, $intrinsic) : [$intrinsic, $childIndex + 1];
            // Like Chrome, the line holds the run kerned with the texts it continues
            $runKerning = $inline && null !== $state->kerning ? $this->kerned($state, $childIndex, $runEnd) : 0.0;
            // A break after a soft hyphen needs room for the hyphen it shows
            if ($inline && isset($state->boxes[$runEnd])) {
                $runWidth += $this->softHyphenWidth($state, $state->boxes[$runEnd - 1]);
            }
            // Like Chrome, a line of empty inline boxes beside floats is still empty: what does not fit there goes below them
            $belowFloats = $handlesFloatLine && !$contentless && (!$state->inlineGroup || self::contentlessLine($state) && !$this->breaksIntoParts($child));
            if ($belowFloats && !\in_array($state->style['white-space'] ?? 'normal', ['pre', 'nowrap'], true) && !\in_array($child->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true) && LayoutUnits::overflowsLine($runWidth, $state->flowLineWidth)) {
                // Like Chrome, the empty inline boxes already there stay beside the floats, on a line of their own
                if ($state->inlineGroup) {
                    $this->wrapBeforeChild($host, $state, true, true, $inlineFont);
                }
                if (LayoutUnits::overflowsLine($runWidth, $state->flowLineWidth)) {
                    $this->runBelowFloats($state, $inlineFont, $runWidth);
                }
            }
            // Collapsible spaces after only the edges of empty inline boxes still start the line, as in Chrome
            $atLineStart = $childIndex === ($state->restart[0] ?? null) || self::contentlessLine($state) && ($state->contentHeight > 0 || $state->root || !InlineFormatting::inlineBox($box));
            // So do the texts, and the parts of boxes, that collapse into a space before them, which leave nothing
            if ($inline && ($atLineStart || $state->inlineGroup && 'nowrap' !== ($child->style['white-space'] ?? $state->style['white-space'] ?? 'normal') && !$joinedPrevious && LayoutUnits::overflowsLine($runWidth, ($this->lineAlignment->annotations ? $this->lineRoom($host, $state, $childIndex, $runEnd) : $state->lineEnd - $state->inlineX) - $runKerning) || (null !== $child->text || $child->node instanceof \Dom\Text || isset($state->inlineParts[$child])) && isset(InlineFormatting::firstText($child)[1]['-renderer-collapse-leading-space'])) && InlineFormatting::collapsibleWhitespace($child, $state->style['white-space'] ?? 'normal')) {
                continue;
            }
            $wrapInline = !\in_array(\in_array($child->display, ['inline', 'ruby'], true) && '1' !== ($child->style['-renderer-atomic-inline'] ?? null) ? ($child->style['white-space'] ?? $state->style['white-space'] ?? 'normal') : ($state->style['white-space'] ?? 'normal'), ['pre', 'nowrap'], true);
            // The white-space of the container decides the break before an unbreakable inline box, as in Chrome
            $wrapBefore = $wrapInline || $inline && !\in_array($state->style['white-space'] ?? 'normal', ['pre', 'nowrap'], true);
            // At a collapsible space, the white-space of the box holding the space decides the break, as in Chrome
            if ($inline && null !== $wraps = self::wrapsAtSpace($state, self::previousInFlow($state, $previousIndex + 1), $child)) {
                $wrapBefore = $wraps;
            }
            // Like Chrome, a <wbr> lets the line break after it whatever the white-space
            if ($inline && !$wrapBefore && null !== $previousInFlow && InlineFormatting::endsWithWordBreak($previousInFlow)) {
                $wrapBefore = true;
            }
            // The first part of a decorated box whose first word does not fit goes to the next line when the line can break before it
            $moving = $state->decoratedMoves[$child] ?? null;
            $continuesPart = $fragmentedInline && null !== $state->partRun && InlineFormatting::continues($state->partRun[1][\count($state->partRun[1]) - 1], $child);
            $fitsByRun = false;
            if (
                $state->inlineGroup
                && (
                    !$inline
                    || isset($state->rubyRests[$child])
                    || $wrapBefore
                        && !$joinedPrevious
                        && (!$contentless || $startEdges)
                        && !$leading
                        // The parts of a box broken inside its first word join no content: the box itself decides, and only a
                        // break that is no emergency one moves it
                        && (null === $moving || null === $previousInFlow || $startEdges || !isset($previousInFlow->style['-renderer-emergency-break']) && !InlineFormatting::joins($previousInFlow, $moving[0]))
                        && (null !== $moving || $this->runOverflows($host, $state, $childIndex, $runEnd, $child, $runWidth, $intrinsic, $inlineFont, $runKerning))
                        && ($wrapInline || $this->overflowsBeforeForcedBreak($host, $state, $child, $inlineFont))
                        && (null !== $moving || !($fitsByRun =
                            null !== $state->partRun
                            && $this->partRunFits(
                                $host,
                                $state,
                                $childIndex,
                                $runEnd,
                                $continuesPart ? $child : null,
                                $continuesPart ? $runWidth - $intrinsic : $runWidth,
                                $runKerning,
                            )))
                )
            ) {
                $atLineStart = true;
                $continuesPart = false;
                // Floats that went below the line leave the next one narrower: the box is placed again, beside them
                $floats = \count($state->activeFloats);
                // A line that breaks before the positioned boxes after a space starts with them (see positionedAfterSpace())
                $starting = [];
                foreach (($afterPositioned ?? null) === $child ? $state->staticAnchors : [] as $positioned => [$anchor]) {
                    if ($anchor >= \count($state->children)) {
                        $state->staticAnchors[$positioned][1] = false;
                        $starting[] = $positioned;
                    }
                }
                $this->wrapBeforeChild($host, $state, $inline, $handlesFloatLine, $inlineFont, [$state->boxes[$previousIndex] ?? null, $child, $child]);
                foreach ($starting as $positioned) {
                    if (isset($state->staticAnchors[$positioned])) {
                        $state->positioned[$positioned][1] = $this->staticPosition($state, $state->positioned[$positioned][0]);
                        $state->staticAnchors[$positioned] = [\count($state->children), false, $state->floatLineShift];
                    }
                }
                $besideNewFloats = $inline && !$handlesFloatLine && \count($state->activeFloats) > $floats;
                // The boxes of the run cut for the room after the content they join on the line it leaves are cut again where
                // the run goes, as they are when the main loop reaches them, and end the run its letters may break into; one
                // the run starts with, after content an emergency break left on the line, is cut again as the box that moves
                $recut = false;
                for ($index = $runEnd - 1; null !== $state->joinedCuts && $index >= $childIndex; --$index) {
                    if (null !== $cut = $state->joinedCuts[$state->boxes[$index]] ?? null) {
                        array_splice($state->boxes, $index, $cut[1], [$cut[0]]);
                        $runEnd = $index;
                        $recut = $index === $childIndex;
                    }
                }
                // The box is cut again for the room of the line it starts, which is indented again as it is placed
                // and so is a ruby pair, or the rest of one broken at the end of the line it leaves, too wide for the line it starts
                if (null !== $moving || $recut || $besideNewFloats || isset($state->rubyRests[$child]) || $state->holdsRuby && null !== self::rubyPair($child) && LayoutUnits::overflowsLine($intrinsic, $this->lineAlignment->annotations ? $this->lineRoom($host, $state, $childIndex) : $state->lineEnd - $state->inlineX)) {
                    $state->inlineX = 0.0;
                    // Beside floats that went below its line, it starts that line as after the wrap, still made of the parts it merges
                    $state->restart = $besideNewFloats ? [$childIndex, $merging ? $previousIndex : null] : null;
                    if ($besideNewFloats) {
                        $state->partRun = null;
                    }
                    if (null !== $moving) {
                        array_splice($state->boxes, $childIndex, $moving[1], [$moving[0]]);
                    }
                    --$childIndex;
                    continue;
                }
            } elseif (null !== $moving && !$moving[2]) {
                // A box that cannot move stays, cut for the room left on its line, which starts where it did when it was cut
                $state->inlineX = $moving[3];
                $stays = $state->decoratedStays ??= new \WeakMap();
                $stays[$moving[0]] = true;
                $state->restart = null;
                array_splice($state->boxes, $childIndex, $moving[1], [$moving[0]]);
                --$childIndex;
                continue;
            }
            $state->partRun = $inline && $fragmentedInline ? ($continuesPart ? [$state->partRun[0], [...$state->partRun[1], $child], $state->partRun[2]] : [$state->inlineX, [$child], null]) : null;
            // Set once the line the merged part goes on is known, as a wrap aligns the previous line
            $state->mergedLine = $state->mergedLine || $merging;
            // Like Chrome, so do those after only empty inline boxes, or boxes positioned out of the line
            if ((!$state->inlineGroup && $fragmentedInline || $inline && $atLineStart && InlineFormatting::hasCollapsibleLeadingSpace($child, $state->style['white-space'] ?? 'normal')) && !self::followsContent($state)) {
                $child = $host->trimBoundary($child, false, $state->style['white-space'] ?? 'normal');
            }
            // Like Chrome, the collapsible spaces before a forced break are gone before the lines of a box are aligned: one laid
            // out on lines of its own aligns its last line without them
            if ($inline && 'line-break' === ($state->boxes[$childIndex + 1] ?? null)?->display && InlineFormatting::hasCollapsibleTrailingSpace($child, $state->style['white-space'] ?? 'normal')) {
                $child = $host->trimBoundary($child, true, $state->style['white-space'] ?? 'normal');
            }
            if ($inline && !$joinedPrevious && \in_array($child->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true) && LayoutUnits::overflowsLine($runWidth, $state->lineEnd - $state->lineStart) && $this->emergencySplit($state, $childIndex, $runEnd)) {
                $child = $state->boxes[$childIndex];
                $inlineFont = $this->units->font($child->style, $state->style);
                $intrinsic = $runWidth = $this->inlineOuterWidth($host, $state, $child, $percentWidth, $inlineFont);
                $fragmentedInline = true;
            }
            $childX = $state->innerX + $state->inlineX;
            [$childY, $blockMargin, $cleared] = $this->childTop($host, $state, $child, $inline, $blockClearance);
            $hasClearance = $hasClearance || $cleared;
            // The texts inside the box are kerned by its own lines
            $childWidth = max(0.0, ($this->lineAlignment->annotations ? $this->lineRoom($host, $state, $childIndex, within: false) : $state->lineEnd - $state->inlineX) - ($inline && null !== $state->kerning ? $this->kerned($state, $childIndex, $childIndex + 1) - $state->kerning->inside($child, $state->style) : 0.0));
            // What follows parts that fit as their text keeps its own width, which may pass the line by what shaping saves,
            // and so does what fits by the layout unit a line gives its items
            if ($fitsByRun || $inline && !LayoutUnits::overflowsLine($intrinsic, $childWidth)) {
                $childWidth = max($childWidth, $intrinsic);
            }
            // Like Chrome, an inline box that cannot break, joined to the content before it, overflows the line with all its
            // width rather than being cut to what is left of it
            if ($inline && $joinedPrevious && !$atomic && LayoutUnits::overflows($intrinsic, $childWidth) && !LayoutUnits::overflows($intrinsic, $host->minimumWidth($child, $inlineFont))) {
                $childWidth = $intrinsic;
            }
            $childFloats = $handlesFloatLine ? [] : $state->activeFloats;
            if ($host->floatFormattingRoot($child, $child->style, $this->units->font($child->style, $state->style), $state->innerWidth)) {
                [$childX, $childY, $childWidth] = $this->besideFloats($host, $state, $child, $childX, $childY, $childWidth, $blockMargin);
                $childFloats = [];
            }
            $childAdvance = $preservedInline ? $inlineAdvance + $state->inlineX : 0.0;
            [$fragment, $escapingFloats, $clearanceMargin] = $host->placeInFlow($child, $childX, $childY, $childWidth, $childAvailableHeight, $inline ? $state->style : $this->annotationFloor($state), $childFloats, $percentWidth, $childAdvance, $indefiniteHeight);
            // The flow ends where the box was before its relative offset, the one its placement resolved
            $relativeY = 'relative' === ($child->style['position'] ?? 'static') ? (float) ($fragment->style['-renderer-relative-y'] ?? 0.0) : 0.0;
            if (null !== $clearanceMargin && null !== $blockMargin) {
                $blockMargin = $this->separatedByClearance($state, $child, $blockMargin, $clearanceMargin);
            }
            if (null !== $escapingFloats) {
                $this->adoptEscapingFloats($state, $escapingFloats);
            }
            $verticalMargins = $atomic && 'ruby-pair' !== $child->display ? [$inlineMargin[0], $inlineMargin[2]] : [0.0, 0.0];
            if ($inline && $state->activeFloats && !$contentless && ($atomic || $handlesFloatLine && !\in_array($state->style['white-space'] ?? 'normal', ['pre', 'nowrap'], true))) {
                // Like Chrome, the cloned end edges of a part of a decorated box may overflow its line beside floats
                $outerWidth = isset($child->style['-renderer-decorated-continuation']) ? $this->inlineOuterWidth($host, $state, $child, $percentWidth, $inlineFont) : $fragment->bounds->width + $inlineMargin[1] + $inlineMargin[3];
                $fragment = $this->fitBesideFloats($host, $state, $fragment, $childX, $childY, $atomic, $inlineMargin, $verticalMargins, $outerWidth);
            } elseif ($inline) {
                if (!$state->inlineGroup) {
                    $state->inlineStart = $childX;
                }
                if ($state->activeFloats) {
                    $state->floatLineMetrics = $state->floatLineEstimate = null;
                }
            }
            if (null !== $state->markerIndex) {
                $state->markerContentIndex ??= \count($state->children);
            }
            if (null !== $state->partRun && $inline && null === $this->layoutMetrics) {
                $fragment = $this->textItemPart($state, $fragment);
            }
            $bottom = $fragment->bounds->y + $fragment->bounds->height - $state->innerY - $relativeY;
            if ($inline) {
                $this->addInline($host, $state, $childIndex, $child, $fragment, $inlineMargin, $verticalMargins, $wrapInline, $bottom);
            } else {
                $this->addBlock($state, $child, $fragment, $blockMargin, $hasClearance, $bottom);
            }
        }
        $this->finish($host, $state, $lengthWidth);
    }

    /**
     * The style a block child is placed in: in a document with ruby, with where the content before it ends, past the
     * margins collapsed before it, and the space under that content, which the annotations of its first line may rise into.
     *
     * @return array<string, string>
     */
    private function annotationFloor(BlockFlowState $state): array
    {
        if (!$this->lineAlignment->annotations) {
            return $state->style;
        }
        $floor = null === $state->annotationSpace ? [$this->lineAlignment->floorBeforeFirstChild($state), 0.0] : [$state->annotationEnd, max(0.0, $state->annotationSpace)];

        return ['-renderer-annotation-floor' => \sprintf('%.17H %.17H', ...$floor)] + $state->style;
    }

    /**
     * The room an inline-level box takes on its line, with the percentages of its inline margins and paddings resolved against
     * the width they are placed with: in an inline box, that of its containing block. The continuation of a decorated box is
     * measured as it was laid out, with no percentage to resolve.
     */
    private function inlineOuterWidth(BlockFlowHostInterface $host, BlockFlowState $state, Box $child, float $percentWidth, FontStyle $font, float $inlineAdvance = 0.0): float
    {
        $width = $host->inlineOuterWidth($child, $state->innerWidth, $font, $inlineAdvance);
        if ($percentWidth === $state->innerWidth || isset($child->style['-renderer-decorated-continuation']) || !array_any(['margin', 'margin-left', 'margin-right', 'padding', 'padding-left', 'padding-right'], static fn (string $property): bool => str_contains($child->style[$property] ?? '', '%'))) {
            return $width;
        }
        $room = fn (float $base): float => array_sum(array_intersect_key($this->units->edges($child->style, 'margin', $base, $font), [1 => true, 3 => true])) + array_sum(array_intersect_key($this->units->edges($child->style, 'padding', $base, $font), [1 => true, 3 => true]));

        return $width + $room($percentWidth) - $room($state->innerWidth);
    }

    /**
     * Places a float, an initial letter that floats included, and returns null; returns the box to place in the flow
     * otherwise, which for an initial letter is its sized copy.
     */
    private function placeUnlessFloat(BlockFlowHostInterface $host, BlockFlowState $state, Box $child, float $availableHeight, bool $indefiniteHeight): ?Box
    {
        $initial = 'first-letter' === $child->pseudoElement ? $host->initialLetterBox($child, $state->font, $state->style) : null;
        if (null !== $initial) {
            $child = $initial['box'];
        }
        $float = $initial['side'] ?? $child->style['float'] ?? 'none';
        if (!\in_array($float, ['left', 'right'], true)) {
            return $child;
        }
        $state->partRun = null;
        $this->placeFloat($host, $state, $child, $initial, $float, $state->font, $availableHeight, $indefiniteHeight, (bool) $state->inlineGroup);

        return null;
    }

    /**
     * Merges the parts from the one at the index to the last one that fits on its line into one box, which replaces
     * that last one, when it fits there.
     *
     * @return array{int, Box, float}|null The index of the merged box, the box and its width
     */
    private function mergedLineParts(BlockFlowHostInterface $host, BlockFlowState $state, int $index, float $width, FontStyle $font, bool $unindented): ?array
    {
        [$lastPart, $lineRoom] = $this->lastPartOnLine($host, $state, $index, $width, $font, $unindented);
        $merged = $index < $lastPart ? InlineFormatting::merge(\array_slice($state->boxes, $index, $lastPart - $index + 1)) : null;
        if (null === $merged || LayoutUnits::overflowsLine($mergedWidth = $host->inlineOuterWidth($merged, $state->innerWidth, $font), $lineRoom) && !$this->fitsHanging($host, $merged, 0.0, $lineRoom, $state->innerWidth, $font)) {
            return null;
        }
        $state->boxes[$lastPart] = $merged;
        $state->inlineParts[$merged] = true;

        return [$lastPart, $merged, $mergedWidth];
    }

    /**
     * Whether the line is the first of the flow of an inline box cut after content on that line: the collapsible spaces it
     * starts with follow that content, and stay, as in Chrome.
     */
    private static function followsContent(BlockFlowState $state): bool
    {
        return isset($state->style['-renderer-follows-content']) && $state->indentFirst;
    }

    /** The inline boxes of an indented flow are parts of their lines, which merge with the parts beside them. */
    private static function markInlineParts(BlockFlowState $state): void
    {
        foreach ($state->boxes as $part) {
            if (\in_array($part->display, ['inline', 'ruby'], true)) {
                $state->inlineParts[$part] = true;
            }
        }
    }

    /**
     * Places a child that takes no room in the lines of the flow, and tells whether it was one: an absolutely positioned
     * box at its static position, when the flow keeps source positions, an outside list marker or a forced line break.
     */
    private function placeOutOfLine(BlockFlowHostInterface $host, BlockFlowState $state, Box $child, float $availableHeight, bool $sourcePositions): bool
    {
        if ($sourcePositions && \in_array($child->style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
            $point = $this->staticPosition($state, $child);
            if (str_starts_with($child->display, 'inline')) {
                // Like Chrome, an inline-level one goes where the content after it goes once its line is aligned
                $state->staticAnchors[$state->staticIndex] = [\count($state->children), [] !== $state->inlineGroup, $state->floatLineShift];
                $state->positioned[$state->staticIndex++] = [$child, $point, false];

                return true;
            }
            // and a block-level one right to left ends where its line starts; below that line when content of the line went
            // before it, which the line of the block tells for one in an inline box
            if ($end = 'rtl' === ($state->style['direction'] ?? 'ltr')) {
                $point = new Rect($point->x + $state->innerWidth, $point->y, 0.0, 0.0);
            }
            if ('inline' === $state->box->display) {
                $state->lineStatics[] = $state->staticIndex;
            } elseif ($state->inlineGroup) {
                $state->precededStatics[] = $state->staticIndex;
            }
            $state->positioned[$state->staticIndex++] = [$child, $point, $end, [] !== $state->inlineGroup, 0.0 === $state->contentHeight];

            return true;
        }
        $state->staticPoint = null;
        if (str_contains($state->box->display, 'list-item') && 'marker' === $child->pseudoElement && 'inside' !== ($child->style['list-style-position'] ?? $state->style['list-style-position'] ?? 'outside')) {
            $this->placeOutsideMarker($host, $state, $child, $availableHeight);

            return true;
        }
        if ('line-break' === $child->display) {
            $state->partRun = null;
            $this->forcedLineBreak($host, $state, $child);

            return true;
        }

        return false;
    }

    /**
     * The top of a child in the flow after the margins it collapses with and its clearance, with the collapsed margins
     * of a block-level child and whether its clearance moved it.
     *
     * @return array{float, array<string, mixed>|null, bool}
     */
    private function childTop(BlockFlowHostInterface $host, BlockFlowState $state, Box $child, bool $inline, bool $blockClearance): array
    {
        $childY = $state->innerY + $state->contentHeight;
        $blockMargin = null;
        if (!$inline && \in_array($child->display, ['block', 'flow-root', 'list-item', 'flex', 'grid', 'table'], true)) {
            $blockMargin = $host->collapsedMargins($child, $state->innerWidth, $this->units->font($child->style, $state->style), $state->indefiniteHeight ? null : $state->percentageBase);
            $childY = $this->collapsedTop($state, $child, $blockMargin);
        } elseif (null !== $state->pendingMargin && !$this->units->phantomInline($child, $state->style, $state->innerWidth)) {
            $state->pendingMargin = null;
        }
        if ($blockClearance && null !== $clearedY = $this->clearedTop($state, $child, $childY, $blockMargin)) {
            return [$clearedY, $blockMargin, true];
        }

        return [$childY, $blockMargin, false];
    }

    /**
     * The collapsed margins of a block child whose clearance separated its bottom margin, which no longer collapses
     * through it.
     *
     * @param array<string, mixed> $blockMargin
     *
     * @return array<string, mixed>
     */
    private function separatedByClearance(BlockFlowState $state, Box $child, array $blockMargin, MarginStrut $clearanceMargin): array
    {
        if ($blockMargin['through'] && isset($state->marginInfo['first'][spl_object_id($child)])) {
            $state->firstMarginSeparated = true;
        }
        $state->usedClearance = true;
        $blockMargin['through'] = false;
        $blockMargin['bottom'] = $blockMargin['clearance-bottom'] = $clearanceMargin;

        return $blockMargin;
    }

    /**
     * Closes the flow after its last child: the last margin and clearance, the last line, the marker and the floats it contains.
     */
    private function finish(BlockFlowHostInterface $host, BlockFlowState $state, float $lengthWidth): void
    {
        $box = $state->box;
        $font = $state->font;
        if ($state->bottomMarginSeparated && $state->lastMarginCollapsed && null !== $state->pendingMargin) {
            $state->contentHeight += ($state->quirkyContainer ? $state->pendingMargin->withoutQuirks() : $state->pendingMargin)->value();
        }
        // and the quirky margins after its last content that stay in it
        if ($state->quirkyContainer && !$state->lastMarginCollapsed && null !== $state->pendingMargin) {
            $state->contentHeight -= $state->pendingMargin->value() - $state->pendingMargin->withoutQuirks()->value();
        }
        if ($state->usedClearance && !$host->marginFormattingRoot($box, $state->style, $font, $lengthWidth)) {
            $state->usedClearanceMargin = MarginStrut::from($this->units->edges($box->style, 'margin', $lengthWidth, $font)[2]);
            if ($state->lastMarginCollapsed && !$state->bottomMarginSeparated && null !== $state->pendingMargin) {
                $state->usedClearanceMargin = $state->usedClearanceMargin->merge($state->pendingMargin);
            }
        }
        // So does the line of an outside marker alone
        if ($state->inlineGroup || null !== $state->markerIndex && null === $state->markerContentIndex && 0.0 === $state->contentHeight) {
            $this->pushEmptyLine($host, $state);
        }
        $state->markerLine = null !== $state->markerIndex && 0.0 === $state->contentHeight && $state->inlineGroup && $state->inlineGroup[0] === $state->markerContentIndex;
        // Inline descendants defer their final whitespace boundary to the containing line.
        $this->lineAlignment->align($host, $state, !\in_array($box->display, ['inline', 'ruby'], true) || $state->root, true, false, !$state->activeFloats && self::onlyLineOfRun($state) ? $box : null);
        if ($state->staticAnchors) {
            $this->lineAlignment->alignStaticPositions($state);
        }
        if (null !== $state->markerIndex && null !== $state->markerContentIndex && $state->markerContentIndex >= 0) {
            $this->alignOutsideMarker($host, $state);
        } elseif (null !== $state->markerIndex && null === $state->markerContentIndex && 0.0 === $state->lineHeight) {
            $this->alignLoneMarker($host, $state);
        }
        $state->children = $this->contextualInlineDirection($box, $state->children, $state->style, $font);
        $state->children = $this->lineAlignment->joinInlineParts($state->children);
        $state->contentHeight = max($state->markerHeight, $state->contentHeight + $state->lineHeight);
        // The root element is a formatting context root too
        if ($state->root || $state->holdsFloats || $host->floatFormattingRoot($box, $state->style, $font, $lengthWidth)) {
            $state->contentHeight = max($state->contentHeight, $state->ownFloatBottom - $state->innerY);
        }
    }

    /**
     * A width the first word of an inline box has at least: that of the start of the first word of the text it starts with,
     * which the edges before that text only add to, or none when the line may break that word sooner or kerns it.
     */
    private function firstWordWidth(BlockFlowHostInterface $host, BlockFlowState $state, Box $box): float
    {
        if (null !== $state->kerning || null === $word = InlineFormatting::firstWord($box, $host->hyphenatedText(...))) {
            return 0.0;
        }
        $measured = $host->measuredBoundary($word, true, $state->style['white-space'] ?? 'normal');

        return $host->inlineOuterWidth(InlineFormatting::withoutHangingSpaces($measured) ?? $measured, $state->innerWidth, $this->units->font($word->style, $state->style));
    }

    /**
     * Splits the inline boxes joined to a child without a break opportunity between them, to measure them as one run.
     *
     * @return array{float, int} The width of the run, and the index after it
     */
    private function joinedRun(BlockFlowHostInterface $host, BlockFlowState $state, int $childIndex, float $runWidth): array
    {
        $runEnd = $childIndex + 1;
        $previous = $state->boxes[$childIndex];
        for ($nextIndex = $childIndex + 1; isset($state->boxes[$nextIndex]); ++$nextIndex) {
            // A float between two inline boxes leaves them joined, or not, as without it, and takes no room in the run
            if (self::outOfFlow($state->boxes[$nextIndex])) {
                continue;
            }
            // An inline box without content goes with the run, which goes on after it
            if ($this->contentlessBox($state->boxes[$nextIndex])) {
                $runEnd = $nextIndex + 1;
                $runWidth += $host->inlineOuterWidth($state->boxes[$nextIndex], $state->innerWidth, $this->units->font($state->boxes[$nextIndex]->style, $state->style));
                continue;
            }
            if (!InlineFormatting::joins($previous, $state->boxes[$nextIndex])) {
                break;
            }
            $overflows = false;
            // A box that holds decorated boxes is cut as they are, when it does not fit whole, as at the start of its run
            $next = $state->boxes[$nextIndex];
            if ((InlineFormatting::mayDecorate($next->style) || InlineFormatting::holdsDecorated($next, $this->placements) && LayoutUnits::overflowsLine($runWidth + $host->inlineOuterWidth($next, $state->innerWidth, $this->units->font($next->style, $state->style)), $this->lineAlignment->annotations ? $this->lineRoom($host, $state, $childIndex, $nextIndex + 1) : $state->lineEnd - $state->inlineX)) && self::cutsDecoratedParts($state) && $host->cutsDecoratedInline($next, $state->innerWidth, $state->style)) {
                // A decorated box is cut once the line of the content it joins is known: content that does not fit the line by
                // itself is broken or moved first, and so is a run whose first word does not fit, the line breaking before that
                // content if it can; the box is then cut where it goes, as the boxes nested in it are, not for a room it leaves
                if (LayoutUnits::overflowsLine($runWidth, $this->lineAlignment->annotations ? $this->lineRoom($host, $state, $childIndex, $nextIndex) : $state->lineEnd - $state->inlineX)) {
                    return [$runWidth, $nextIndex];
                }
                if (LayoutUnits::overflowsLine($first = $runWidth + $this->firstWordWidth($host, $state, $state->boxes[$nextIndex]), $this->lineAlignment->annotations ? $this->lineRoom($host, $state, $childIndex, $nextIndex) : $state->lineEnd - $state->inlineX)) {
                    return [$first, $nextIndex];
                }
                // A box whose first word does not fit after the content it joins overflows the line with that content, as it
                // does whole: the line breaks before that content if it can, and the box is cut again there
                if ($this->spliceDecoratedParts($host, $state, $nextIndex, $original = $state->boxes[$nextIndex], max(0.0, ($this->lineAlignment->annotations ? $this->lineRoom($host, $state, $childIndex, $nextIndex + 1, false) : $state->lineEnd - $state->inlineX) - $runWidth), true, false, $overflows, $runWidth > 0 || [] !== $state->inlineGroup, joinsContent: !$this->contentlessBox($previous)) && $overflows) {
                    return [$runWidth + $host->inlineOuterWidth($original, $state->innerWidth, $this->units->font($original->style, $state->style)), $nextIndex + 1];
                }
            }
            $nextBox = $state->boxes[$nextIndex];
            if (!$this->placements->unbroken($nextBox) && null !== $nextParts = InlineFormatting::split($nextBox, false, $this->budget->inlineFragments, $this->placements)) {
                if (\count($nextParts) > 1 && !$this->unbroken($state, $nextBox, $nextParts)) {
                    array_splice($state->boxes, $nextIndex, 1, $nextParts);
                    foreach ($nextParts as $part) {
                        $state->inlineParts[$part] = true;
                    }
                    $nextBox = $state->boxes[$nextIndex];
                }
            }
            $runEnd = $nextIndex + 1;
            $previous = $nextBox;
            // Its spaces at the end collapse or hang
            $measured = $host->measuredBoundary($nextBox, true, $state->style['white-space'] ?? 'normal');
            $runWidth += $host->inlineOuterWidth(InlineFormatting::withoutHangingSpaces($measured) ?? $measured, $state->innerWidth, $this->units->font($nextBox->style, $state->style));
        }

        return [$runWidth, $runEnd];
    }

    /**
     * Whether the parts an inline box splits into all join the next one, and lay out as the box does whole: the text they
     * make has no break opportunity, and the boxes in it share the font, line height and baseline of the box, so that its
     * parts are as tall as one another and their line joins them back into one (see LineAlignment::joinInlineParts()).
     * Nothing in it may break a word either: no hyphenation, which needs the word the parts make whole, no break between
     * any letters, and only collapsible white space.
     *
     * Such a box is measured and placed whole, as the boxes in it are then, without being split at each level as many
     * times as the levels around it: the boxes in it are remembered for the pass, as they split into parts that all join too.
     *
     * @param list<Box> $parts
     */
    private function unbroken(BlockFlowState $state, Box $box, array $parts): bool
    {
        // Kerned runs and the order of right-to-left text are found across the parts of a line
        if (null !== $state->kerning) {
            return false;
        }
        if (null !== $tested = $this->placements->testedUnbroken($box)) {
            return $tested;
        }
        if (!$this->joinsWhole($state, $box, $parts)) {
            $this->placements->keepBroken($box);

            return false;
        }
        $line = self::lineStyle($box->style);
        $font = $this->units->fontKey($this->units->font($box->style, $state->style));
        $boxes = [];
        $pending = [[$box, $state->style]];
        while ($pending) {
            [$current, $inherited] = array_pop($pending);
            if ('inline' !== $current->display || self::lineStyle($current->style) !== $line || $this->units->fontKey($this->units->font($current->style, $inherited)) !== $font || self::breaksWords($current->style)) {
                $this->placements->keepBroken($box);

                return false;
            }
            $boxes[] = $current;
            foreach ($current->children as $child) {
                $pending[] = [$child, $current->style];
            }
        }
        $this->placements->keepUnbroken($boxes);

        return true;
    }

    /**
     * Whether the parts of an inline box join one another into a text in source order with no break opportunity, by the
     * word-break and line-break of the box, which the boxes in it share.
     *
     * @param list<Box> $parts
     */
    private function joinsWhole(BlockFlowState $state, Box $box, array $parts): bool
    {
        $text = '';
        foreach ($parts as $index => $part) {
            for ($leaf = $part; null === $leaf->text && 1 === \count($leaf->children); $leaf = $leaf->children[0]) {
            }
            if (null === $leaf->text || $index > 0 && !InlineFormatting::joins($parts[$index - 1], $part)) {
                return false;
            }
            $text .= $leaf->text;
        }

        return !preg_match('/[\s\x{00AD}\x{200B}]/u', $text)
            && \count(LineBreaks::tokens($text, $box->style['word-break'] ?? 'normal', $box->style['line-break'] ?? 'auto')) <= 1
            && InlineFormatting::keepsSourceOrder($box, $state->style['direction'] ?? 'ltr');
    }

    /**
     * Whether a style lets a line break inside a word: by hyphenation, between any letters, or at preserved white space.
     *
     * @param array<string, string> $style
     */
    private static function breaksWords(array $style): bool
    {
        return 'auto' === ($style['hyphens'] ?? 'manual')
            || \in_array($style['word-break'] ?? 'normal', ['break-all', 'break-word'], true)
            || 'anywhere' === ($style['line-break'] ?? 'auto')
            || \in_array($style['overflow-wrap'] ?? 'normal', ['anywhere', 'break-word'], true)
            || 'normal' !== ($style['white-space'] ?? 'normal');
    }

    /**
     * The style of an inline box that places its content on the line.
     *
     * @param array<string, string> $style
     *
     * @return array<string, string>
     */
    private static function lineStyle(array $style): array
    {
        return array_filter($style, static fn (string $property): bool => 1 === preg_match('/^(?:vertical-align|text-(?:orientation|box|combine)|writing-mode|direction|unicode-bidi|white-space|word-break|line-break|overflow-wrap|hyphen|position|-renderer-)/', $property), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * The width of the content after an inline box that joins it, up to its first break opportunity, measured without
     * cutting it.
     */
    private function joinedWidth(BlockFlowHostInterface $host, BlockFlowState $state, int $index): float
    {
        $width = 0.0;
        $previous = $state->boxes[$index];
        // What it would split of the content counts against the inline fragments once, when it does
        $remaining = $this->budget->inlineFragments;
        for ($nextIndex = $index + 1; isset($state->boxes[$nextIndex]); ++$nextIndex) {
            $next = $state->boxes[$nextIndex];
            if (self::outOfFlow($next)) {
                continue;
            }
            if ($this->contentlessBox($next)) {
                $width += $host->inlineOuterWidth($next, $state->innerWidth, $this->units->font($next->style, $state->style));
                continue;
            }
            // The end edges of a decorated box around it, which a word joiner stands for in the line that box is cut from,
            // stay on the line of its last word too
            if (null === $next->node && isset($next->style['-renderer-decorated-continuation'])) {
                $width += $host->inlineOuterWidth($next, $state->innerWidth, $this->units->font($next->style, $state->style));
                break;
            }
            if (!InlineFormatting::joins($previous, $next)) {
                break;
            }
            $parts = InlineFormatting::split($next, false, $remaining, $this->placements);
            $measured = $host->measuredBoundary($parts[0] ?? $next, true, $state->style['white-space'] ?? 'normal');
            $width += $host->inlineOuterWidth(InlineFormatting::withoutHangingSpaces($measured) ?? $measured, $state->innerWidth, $this->units->font($next->style, $state->style));
            if (null !== $parts && \count($parts) > 1) {
                break;
            }
            $previous = $next;
        }

        return $width;
    }

    /**
     * Moves a formatting root down past the floats until its specified width, or a table's minimum one, fits beside them.
     *
     * @param array<string, mixed>|null $blockMargin
     *
     * @return array{float, float, float} The left edge, top and width of the room its margin box takes
     */
    private function besideFloats(BlockFlowHostInterface $host, BlockFlowState $state, Box $child, float $childX, float $childY, float $childWidth, ?array $blockMargin): array
    {
        if (!$state->activeFloats) {
            return [$childX, $childY, $childWidth];
        }
        $childFont = $this->units->font($child->style, $state->style);
        [, $marginRight, , $marginLeft] = $this->units->edges($child->style, 'margin', $childWidth, $childFont);
        // Like Chrome, a table goes down past the floats until its columns fit beside them, its margins aside
        if ('table' === $child->display) {
            $least = $this->units->length($child->style['width'] ?? 'auto', $childWidth, $childFont) ?? $host->intrinsicChildContribution($child, $childFont, $state->innerWidth, true) - $marginLeft - $marginRight;
        } else {
            $least = $this->leastBorderWidth($host, $child, $childFont, $childWidth, $state->innerWidth, $marginLeft + $marginRight);
        }
        $marginOffset = null !== $blockMargin ? $blockMargin['top']->value() : 0.0;
        while (true) {
            $borderY = $childY + $marginOffset;
            [$left, $room] = FlowGeometry::interval($state->activeFloats, $childX, $borderY, $childWidth, $state->font->lineHeight);
            $next = FlowGeometry::nextEnd($state->activeFloats, $borderY);
            // Like Chrome, its border box keeps out of the floats, but its margins only keep it from the edges of its containing
            // block: beside floats that narrow the room, they overlap the floats, and a negative one does not pull it over
            // them nor past the room on the side they leave free
            $narrowed = $room < $childWidth;
            $start = $narrowed ? max($left - $marginLeft, $childX) : $childX;
            $end = $narrowed ? min($left + $room + $marginRight, $childX + $childWidth) : $childX + $childWidth;
            // It fits from its start margin to the end of the room, past which its end margin may go: one of any width
            // needs its border box to start in the room
            $fit = 'rtl' === ($state->style['direction'] ?? 'ltr') ? $end - $marginRight - $left : $left + $room - $start - $marginLeft;
            if (($least ?? 0.0) <= $fit || null === $next) {
                return [$start, $childY, $end - $start];
            }
            ++$this->budget->floatSteps;
            $childY = self::offsetReaching($marginOffset, $next);
        }
    }

    /**
     * The border-box width a formatting root takes at least beside floats, or null when it takes any room: like Chrome,
     * its width, a keyword one sized by its content, within its minimum and maximum widths, and with its padding and
     * borders, which an automatic width does not go below either.
     */
    private function leastBorderWidth(BlockFlowHostInterface $host, Box $child, FontStyle $font, float $base, float $innerWidth, float $margins): ?float
    {
        $style = $child->style;
        $padding = $host->padding($child, $style, $base, $font);
        $borders = $this->units->borders($style, $base, $font);
        $chrome = $padding[1] + $padding[3] + $borders[1] + $borders[3];
        $border = static fn (?float $length): ?float => null === $length ? null : (LayoutUnits::includesChrome($style, 'width') ? max($length, $chrome) : $length + $chrome);
        $keyword = strtolower(trim($style['width'] ?? 'auto'));
        $least = \in_array($keyword, ['max-content', 'min-content', 'fit-content', '-webkit-fit-content'], true)
            ? $host->intrinsicChildContribution($child, $font, $innerWidth, 'max-content' !== $keyword) - $margins
            : $border($this->units->length($style['width'] ?? 'auto', $base, $font));
        if (null !== $least && null !== $maximum = $border($this->units->length($style['max-width'] ?? 'none', $base, $font))) {
            $least = min($least, $maximum);
        }
        if (null !== $minimum = $border($this->units->length($style['min-width'] ?? 'auto', $base, $font))) {
            $least = max($least ?? 0.0, $minimum);
        }
        if (null === $least && $chrome <= 0.0) {
            return null;
        }

        return max($least ?? 0.0, $chrome);
    }

    /**
     * Trims the trailing collapsible spaces of a part of a split inline box when only that lets it fit the line.
     *
     * @return array{Box, float}
     */
    private function trimmedToFit(BlockFlowHostInterface $host, BlockFlowState $state, int $index, Box $child, float $intrinsic, FontStyle $inlineFont): array
    {
        // like Chrome, the line then breaks before what comes after it, see InlineFormatting::endsBeforeDroppedSpace()
        $trimmed = $host->trimBoundary($child, true, $state->style['white-space'] ?? 'normal', true);
        $trimmedWidth = $host->inlineOuterWidth($trimmed, $state->innerWidth, $inlineFont);

        return !LayoutUnits::overflowsLine($trimmedWidth, ($this->lineAlignment->annotations ? $this->lineRoom($host, $state, $index) : $state->lineEnd - $state->inlineX) - ($state->kerning?->advance($state->kerning->cursor($state), $trimmed, $state->style)[0] ?? 0.0)) ? [$trimmed, $trimmedWidth] : [$child, $intrinsic];
    }

    private function staticPosition(BlockFlowState $state, Box $child): Rect
    {
        // A block-level box would start at the line in progress, below it once content went before it on it (see
        // placeOutOfLine()); an inline one where that line has got to, or like Chrome beside the floats at the top of a line
        // to come, wherever the floats before it went
        if (!str_starts_with($child->display, 'inline')) {
            return new Rect($state->innerX, $state->lastFloatTop > $state->innerY + $state->contentHeight ? $state->innerY : $state->innerY + $state->contentHeight, 0.0, 0.0);
        }
        if ($state->inlineGroup) {
            return new Rect($state->innerX + $state->inlineX, $state->innerY + $state->contentHeight, 0.0, 0.0);
        }
        if (null === $state->staticPoint) {
            // The point holds the room of the line, which the alignment of an empty line places it in: like Chrome, beside the
            // margin boxes of the floats, whatever their shapes, and moved by its indent, which leaves that room as wide
            $top = $state->innerY + $state->contentHeight;
            [$left, $width] = $state->activeFloats ? FlowGeometry::interval($state->activeFloats, $state->innerX, $top, $state->innerWidth, $state->font->lineHeight) : [$state->innerX, $state->innerWidth];
            $indent = 'rtl' === ($state->style['direction'] ?? 'ltr') ? -self::lineIndent($state) : self::lineIndent($state);
            $state->staticPoint = is_finite($left) ? new Rect($left + $indent, $top, $width, 0.0) : new Rect($state->innerX, $state->innerY, $state->innerWidth, 0.0);
        }

        return $state->staticPoint;
    }

    private function placeOutsideMarker(BlockFlowHostInterface $host, BlockFlowState $state, Box $child, float $availableHeight): void
    {
        $markerWidth = $host->intrinsicWidth($child, $this->units->font($child->style, $state->style));
        // The room a symbol marker leaves before the text
        $gap = (float) ($child->style['-renderer-marker-gap'] ?? 0.0);
        $markerX = 'rtl' === ($state->style['direction'] ?? 'ltr') ? $state->innerX + $state->innerWidth + $gap : $state->innerX - $markerWidth - $gap;
        $marker = $host->place($child, $markerX, $state->innerY, $markerWidth, $availableHeight, $state->style, $state->indefiniteHeight, $markerWidth);
        $state->markerIndex = \count($state->children);
        $state->children[] = $marker;
        $state->markerHeight = max($state->markerHeight, $marker->bounds->height);
        // Like Chrome in quirks mode, a marker before a list takes a line of its own
        if ($host->quirksMode() && self::beforeList($state->boxes, $child)) {
            $state->markerContentIndex = -1;
            $state->contentHeight += $marker->bounds->height;
            $state->pendingMargin = null;
            $state->marginBase = $state->contentHeight;
            $state->firstMarginSeparated = true;
        }
    }

    /**
     * Whether the children of an item other than its marker are all floated, absolutely positioned or collapsible spaces.
     */
    private static function outOfFlowAlone(BlockFlowState $state): bool
    {
        $collapsible = \in_array($state->style['white-space'] ?? 'normal', ['normal', 'nowrap'], true);

        return array_all($state->boxes, static fn (Box $box): bool => 'marker' === $box->pseudoElement || 'none' !== ($box->style['float'] ?? 'none') || Box::isAbsolutelyPositioned($box->style)
            || $collapsible && null !== $box->text && !$box->children && '' === trim($box->text, " \t\n\r\f"));
    }

    /**
     * Whether the box after a marker, among the children of its item, is a <ul> or an <ol> in the flow.
     *
     * @param list<Box> $boxes
     */
    public static function beforeList(array $boxes, Box $marker): bool
    {
        $next = $boxes[(int) array_search($marker, $boxes, true) + 1] ?? null;
        $node = $next?->node;

        return $node instanceof \Dom\Element && Namespaces::HTML === $node->namespaceURI && \in_array($node->localName, ['ul', 'ol'], true)
            && \in_array($next->display, ['block', 'list-item', 'flow-root', 'flex', 'grid', 'table'], true) && 'none' === ($next->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($next->style);
    }

    private function forcedLineBreak(BlockFlowHostInterface $host, BlockFlowState $state, Box $child): void
    {
        if (null !== $state->markerIndex && null === $state->markerContentIndex) {
            $state->markerContentIndex = -1;
        }
        $state->bottomMarginSeparated = $state->lastMarginCollapsed = false;
        $state->style['-renderer-line-crossed'] = '1';
        $wrap = isset($child->style['-renderer-wrap']);
        if (!$wrap) {
            $state->style['-renderer-trailing-break'] = '1';
        }
        $this->pushEmptyLine($host, $state);
        // Like Chrome, a <br> is an item of no width that ends its line, which places it as it places a text: on a line of a
        // block, or on a line of a decorated inline box, which is cut into a part per line that keeps it, alone too
        $block = !\in_array($state->box->display, ['inline', 'ruby'], true) || $state->root || 'none' !== ($state->box->style['float'] ?? 'none') || Box::isAbsolutelyPositioned($state->box->style);
        if ('1' === ($child->style['-renderer-forced-break'] ?? null) && !\in_array($child->style['display'] ?? 'inline', ['none', 'contents'], true) && ($block || '1' === ($state->style['-renderer-inline-decoration'] ?? null))) {
            $this->addLineBreak($state, $child);
        }
        $this->lineAlignment->align($host, $state, true, !$wrap, !$wrap);
        $state->contentHeight += $state->strutless ? $state->lineHeight : max($state->font->lineHeight, $state->lineHeight);
        $state->contentHeight = self::offsetReaching($state->innerY, FlowGeometry::clear($state->activeFloats, $state->innerY + $state->contentHeight, $child->style['clear'] ?? 'none'));
        $state->pendingMargin = null;
        $state->marginBase = $state->contentHeight;
        $state->inlineX = $state->lineHeight = 0.0;
        $state->indentFirst = false;
        $state->indentForced = !$wrap;
        if (isset($state->style['-renderer-line-context'])) {
            $state->style['-renderer-line-context'] = '1';
        }
    }

    /**
     * Puts the item of a forced break at the end of the line: as tall as the line height of its font, as a text is, with
     * the ascent and descent of the font as the box it is hit on.
     */
    private function addLineBreak(BlockFlowState $state, Box $child): void
    {
        $font = $this->units->font($child->style, $state->style);
        $metrics = $this->units->measureText('', $font);
        $baseline = LineMetrics::textBaseline($font, $metrics);
        $style = array_replace($child->style, [
            'display' => 'line-break',
            '-renderer-baseline' => \sprintf('%.17H', $baseline),
            '-renderer-text-hit-top' => \sprintf('%.17H', $this->units->textHitTop($baseline - $metrics->ascent, $font)),
            '-renderer-text-hit-height' => \sprintf('%.17H', $metrics->ascent + $metrics->descent),
        ]);
        // Alone on its line, it starts it as a text would: beside the floats, after the indent
        if (!$state->inlineGroup) {
            [$left, $state->flowLineWidth] = $state->activeFloats ? FlowGeometry::interval($state->activeFloats, $state->innerX, $state->innerY + $state->contentHeight, $state->innerWidth, max($state->font->lineHeight, $font->lineHeight), true) : [$state->innerX, $state->innerWidth];
            $state->lineStart = $left - $state->innerX;
            $state->lineEnd = $state->lineStart + $state->flowLineWidth;
            if (null !== $state->indent) {
                $this->indentLine($state, self::lineIndent($state));
            }
            $state->inlineX = $state->lineStart;
        }
        if ($state->activeFloats) {
            $state->inlineOffsets[\count($state->children)] = $state->floatLineShift;
        }
        // After a text laid out on several lines, which did not shorten the line, the line goes on from its last one
        $x = $state->innerX + $state->inlineX;
        if ([] !== $state->inlineGroup && null === ($last = $state->children[$state->inlineGroup[array_key_last($state->inlineGroup)]])->text && '1' !== ($last->style['-renderer-line-crossed'] ?? null) && \count($last->children) > 1 && $last->children[\count($last->children) - 1]->bounds->y > $last->children[0]->bounds->y) {
            $x -= $this->lastLineShortfall($last, $state);
        }
        $state->inlineGroup[] = \count($state->children);
        $state->children[] = new Fragment($child->node, new Rect($x, $state->innerY + $state->contentHeight, 0.0, $font->lineHeight), $this->units->shared($style));
    }

    /**
     * Moves a line of empty inline boxes, or of none, down to where Chrome puts it beside floats that leave it no room and
     * close the band off (see FlowGeometry::emptyLineTop()).
     */
    private function pushEmptyLine(BlockFlowHostInterface $host, BlockFlowState $state): void
    {
        if (!$state->activeFloats || !self::contentlessLine($state)) {
            return;
        }
        $top = $state->innerY + $state->contentHeight;
        if (($pushed = FlowGeometry::emptyLineTop($state->activeFloats, $state->innerX, $top, $state->innerWidth, max($state->font->lineHeight, $state->lineHeight)) - $top) <= 0.0) {
            return;
        }
        // The outside marker goes down with the first line
        if (null !== $state->markerIndex && 0.0 === $state->contentHeight) {
            $state->children[$state->markerIndex] = $host->translate($state->children[$state->markerIndex], 0.0, $pushed);
            $state->markerHeight += $pushed;
        }
        $state->contentHeight = self::offsetReaching($state->innerY, $top + $pushed);
        [$left, $state->flowLineWidth] = FlowGeometry::interval($state->activeFloats, $state->innerX, $top + $pushed, $state->innerWidth, max($state->font->lineHeight, $state->lineHeight), true);
        // The empty inline boxes on it start it there
        $dx = $left - $state->innerX - $state->lineStart;
        foreach (0.0 === $dx ? [] : $state->inlineGroup as $index) {
            $state->children[$index] = $host->translate($state->children[$index], $dx, 0.0);
        }
        $state->lineStart = $left - $state->innerX;
        $state->lineEnd = $state->lineStart + $state->flowLineWidth;
        $state->inlineX = $state->lineStart;
    }

    private function clearInlineLevel(BlockFlowHostInterface $host, BlockFlowState $state, Box $child): bool
    {
        // Like Chrome, a float clears the floats before it by its own top, which leaves the line and the flow where they are
        $clear = FlowGeometry::clear($state->activeFloats, $state->innerY + $state->contentHeight, 'none' !== ($child->style['float'] ?? 'none') || \in_array($child->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby'], true) ? 'none' : ($child->style['clear'] ?? 'none'));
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

    private function lineBesideFloats(BlockFlowHostInterface $host, BlockFlowState $state, Box $child, FontStyle $inlineFont, bool $atomic, float $intrinsic): bool
    {
        $font = $state->font;
        if (!$state->activeFloats || !($state->inlineGroup || $intrinsic <= $state->innerWidth || \in_array($child->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true) || $host->minimumWidth($child, $inlineFont) > $state->innerWidth)) {
            $state->flowLineWidth = $state->innerWidth;

            return false;
        }
        // Like Chrome, the lines of a block that does not wrap stay beside the floats
        $wraps = !\in_array($state->style['white-space'] ?? 'normal', ['pre', 'nowrap'], true);
        // Like Chrome in quirks mode, an atomic inline on a line without text of its own and without a strut leaves the
        // height of the line to the line estimate, once it is laid out
        $strut = !$atomic || $this->lineAlignment->keepsStrut($state->box) || $state->inlineGroup && ($state->floatLineEstimate['strut'] ?? true) ? max($font->lineHeight, $inlineFont->lineHeight) : 0.0;
        while (true) {
            [$left, $state->flowLineWidth] = FlowGeometry::interval($state->activeFloats, $state->innerX, $state->innerY + $state->contentHeight, $state->innerWidth, max($strut, $state->inlineGroup && null !== $state->floatLineMetrics ? $this->lineMetrics->lineBoxHeight($state->floatLineMetrics) : 0.0), true);
            $state->lineStart = $left - $state->innerX;
            $state->lineEnd = $state->lineStart + $state->flowLineWidth;
            $next = $state->flowLineWidth > 0 || !$wraps ? null : FlowGeometry::nextFit($state->activeFloats, $state->innerX, $state->innerY + $state->contentHeight, $state->innerWidth, $strut, $atomic ? $intrinsic : \PHP_FLOAT_MIN, $this->budget->shapeFitWork, $this->layoutMetrics, $inlineFont);
            if ($state->inlineGroup || $state->flowLineWidth > 0 || null === $next || $this->contentlessBox($child)) {
                break;
            }
            ++$this->budget->floatSteps;
            $state->contentHeight = self::offsetReaching($state->innerY, $next);
        }
        if (!$state->inlineGroup) {
            $state->inlineX = $state->lineStart;
        }

        return true;
    }

    /**
     * How much shorter than an inline box laid out on its own lines its last line is, at the end of the line around it.
     *
     * The texts and the margin boxes of the atomic inlines of a line lie in its line box, and the line boxes of the box
     * do not overlap: the lowest of them is on the last line, with all those that reach into the band they cover
     * together.
     */
    private function lastLineShortfall(Fragment $fragment, BlockFlowState $state): float
    {
        $leaves = $nested = [];
        $stack = [$fragment];
        while ($stack) {
            $piece = array_pop($stack);
            if (null !== $piece->text) {
                $leaves[] = $piece->bounds;
                continue;
            }
            if ($piece !== $fragment && InlineFormatting::atomicInline($piece)) {
                // A negative margin lets an atomic inline stick out of its line box, which its margin box does not
                $margin = $this->units->edges($piece->style, 'margin', $state->innerWidth, $this->units->font($piece->style, $fragment->style));
                $leaves[] = new Rect($piece->bounds->x, $piece->bounds->y - $margin[0], $piece->bounds->width, max(0.0, $piece->bounds->height + $margin[0] + $margin[2]));
                continue;
            }
            // An inline box nested on one line ends with its own padding and border
            if ($piece !== $fragment && $piece->node instanceof \Dom\Element && '1' !== ($piece->style['-renderer-line-crossed'] ?? null)) {
                $nested[] = $piece;
            }
            foreach ($piece->children as $child) {
                if (null === $child->topLayer && 'none' === ($child->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($child->style)) {
                    $stack[] = $child;
                }
            }
        }
        if (!$leaves) {
            return 0.0;
        }
        usort($leaves, static fn (Rect $a, Rect $b): int => $b->y + $b->height <=> $a->y + $a->height);
        // The line around the box ends where its own direction does, whatever that of the box
        $rtl = 'rtl' === ($state->style['-renderer-line-direction'] ?? $state->style['direction'] ?? 'ltr');
        $top = \INF;
        $lineEdge = null;
        foreach ($leaves as $leaf) {
            if ($leaf->y + $leaf->height > $top + 1e-6 || null === $lineEdge) {
                $top = min($top, $leaf->y);
                $lineEdge = max($lineEdge ?? -\INF, $rtl ? -$leaf->x : $leaf->x + $leaf->width);
            }
        }
        foreach ($nested as $piece) {
            $pieceEdge = $rtl ? -$piece->bounds->x : $piece->bounds->x + $piece->bounds->width;
            if ($pieceEdge > $lineEdge && $piece->bounds->y + $piece->bounds->height / 2 > $top) {
                $lineEdge = $pieceEdge;
            }
        }
        // The padding and border on that side end the last line when they are those of the end of the box, or of every line
        if (('rtl' === ($fragment->style['direction'] ?? 'ltr')) === $rtl || 'clone' === strtolower($fragment->style['box-decoration-break'] ?? $fragment->style['-webkit-box-decoration-break'] ?? 'slice')) {
            $font = $this->units->font($fragment->style, $state->style);
            $side = $rtl ? 3 : 1;
            $lineEdge += $this->units->edges($fragment->style, 'padding', $state->innerWidth, $font)[$side] + $this->units->borders($fragment->style, $state->innerWidth, $font)[$side];
        }

        return max(0.0, ($rtl ? -$fragment->bounds->x : $fragment->bounds->x + $fragment->bounds->width) - $lineEdge);
    }

    /**
     * Whether decorated inline boxes are cut into their lines where they are placed: not beside floats with a shape, where
     * they are placed whole.
     */
    private static function cutsDecoratedParts(BlockFlowState $state): bool
    {
        return array_all($state->activeFloats, static fn (array $float): bool => !isset($float['shape']));
    }

    /**
     * @param bool       $overflows    Set to whether the first word of the box does not fit its first room
     * @param bool       $preceded     Whether content precedes the box on its line
     * @param float|null $lineRoom     The room of the line the first room was taken from when that line was not narrowed by the floats beside it
     * @param bool       $joinsContent Whether the box joins content before it in a run, which keeps the spaces it starts with
     */
    private function spliceDecoratedParts(BlockFlowHostInterface $host, BlockFlowState $state, int $index, Box $part, float $firstRoom, bool $exact = false, bool $moves = true, bool &$overflows = false, bool $preceded = false, ?float $lineRoom = null, bool $joinsContent = false): bool
    {
        $overflows = false;
        // The floats beside its lines, from the start of the line it starts: those that end above it narrow none of them.
        // The box is cut on lines of its own height, the first of which the line it starts may be taller than: the floats
        // move up by the difference, those beside that line staying beside the first line of the box only
        $top = $state->innerY + $state->contentHeight;
        $floats = [];
        $own = 0.0;
        if ($state->activeFloats) {
            // The height of the lines the box is cut on, the strut of the line or its own line height, which the cut measures
            // the floats over too
            $own = max($state->font->lineHeight, $this->units->font($part->style, $state->style)->lineHeight);
            $first = max($own, $state->lineHeight, $state->inlineGroup && null !== $state->floatLineMetrics ? $this->lineMetrics->lineBoxHeight($state->floatLineMetrics) : 0.0);
            foreach ($state->activeFloats as $float) {
                $floatTop = $float['bounds']->y - $top;
                $floatBottom = $floatTop + $float['bounds']->height;
                if ($floatBottom > 0) {
                    $shiftedTop = $floatTop - $first + $own;
                    $shiftedBottom = $floatBottom > $first ? $floatBottom - $first + $own : min($floatBottom, $own);
                    $floats[] = ['side' => $float['side'], 'bounds' => new Rect($float['bounds']->x - $state->innerX, $shiftedTop, $float['bounds']->width, $shiftedBottom - $shiftedTop)];
                }
            }
        }
        // Each box beside many floats reads them all: the reads count against the inline parts the layout may cut
        if (($this->budget->inlineFragments -= \count($floats)) < 0) {
            throw new LengthException('Inline fragmentation exceeds the box count limit.');
        }
        // The content after the box that joins it goes with its last word
        if (null === $continuations = $host->decoratedInlineParts($part, $state->innerWidth, $firstRoom, $state->style, $state->percentageBase, $state->indefiniteHeight, fn (): float => $this->joinedWidth($host, $state, $index), $state->indent, $moveRoom, $exact, $floats, $lineRoom, $preceded, $own, $joinsContent || [] !== $state->inlineGroup && !self::contentlessLine($state) || self::followsContent($state))) {
            return false;
        }
        array_splice($state->boxes, $index, 1, $continuations);
        $overflows = null !== $moveRoom;
        // The parts of a box are shared by the passes that cut it for the same room: what one recorded for them goes
        unset($state->decoratedMoves[$continuations[0]], $state->joinedCuts[$continuations[0]]);
        // A box joined to the content before it does not move: it is cut for the room after that content, like one that
        // stays, and again if the line breaks before that content
        if (!$moves) {
            $cuts = $state->joinedCuts ??= new \WeakMap();
            $cuts[$continuations[0]] = [$part, \count($continuations)];
        } elseif (null !== $moveRoom) {
            $moving = $state->decoratedMoves ??= new \WeakMap();
            $moving[$continuations[0]] = [$part, \count($continuations), $moveRoom === $firstRoom, $state->inlineX];
        }

        return true;
    }

    /**
     * The in-flow box before a child on its line, or null at the start of a line.
     */
    private static function previousInFlow(BlockFlowState $state, int $index): ?Box
    {
        while (--$index >= 0) {
            $previous = $state->boxes[$index];
            if ('line-break' === $previous->display) {
                return null;
            }
            if (!self::outOfFlow($previous)) {
                return $previous;
            }
        }

        return null;
    }

    private static function outOfFlow(Box $box): bool
    {
        return 'none' !== ($box->style['float'] ?? 'none') || Box::isAbsolutelyPositioned($box->style);
    }

    /**
     * Whether a box that starts with a preserved space follows a space with only boxes without content between them, one
     * of them absolutely positioned.
     */
    private static function positionedAfterSpace(BlockFlowState $state, int $index, Box $box): bool
    {
        if (null === ($first = InlineFormatting::firstText($box)) || !str_starts_with($first[0], ' ') || !\in_array($first[1]['white-space'] ?? $state->style['white-space'] ?? 'normal', ['pre-wrap', 'break-spaces'], true)) {
            return false;
        }
        $positioned = false;
        while (--$index >= 0) {
            $previous = $state->boxes[$index];
            if (self::outOfFlow($previous)) {
                $positioned = $positioned || Box::isAbsolutelyPositioned($previous->style);
            } elseif (isset(InlineFormatting::firstText($previous)[1]['-renderer-collapse-leading-space']) && InlineFormatting::collapsibleWhitespace($previous, $state->style['white-space'] ?? 'normal')) {
                // a space that collapses into the one before it is gone
                continue;
            } elseif (null !== $last = InlineFormatting::lastText($previous)) {
                return $positioned && str_ends_with($last[0], ' ');
            } elseif ('line-break' === $previous->display || InlineFormatting::atomicInline($previous)) {
                return false;
            }
        }

        return false;
    }

    /**
     * Whether the line may wrap between two boxes at a collapsible space, as Chrome decides it: by the white-space of the
     * box holding a space that ends the first box, and by that of the first box for a space that starts the second one,
     * since a space after text that wraps lets the line break whatever its own white-space; null without such a space.
     */
    private static function wrapsAtSpace(BlockFlowState $state, ?Box $previous, Box $next): ?bool
    {
        if (null === $previous || null === $edge = InlineFormatting::lastText($previous)) {
            return null;
        }
        $collapsible = ['normal', 'nowrap', 'pre-line'];
        $whiteSpace = $edge[1]['white-space'] ?? $state->style['white-space'] ?? 'normal';
        if (str_ends_with($edge[0], ' ')) {
            return \in_array($whiteSpace, $collapsible, true) ? 'nowrap' !== $whiteSpace : null;
        }
        if (null === ($first = InlineFormatting::firstText($next)) || !str_starts_with($first[0], ' ') || !\in_array($first[1]['white-space'] ?? $state->style['white-space'] ?? 'normal', $collapsible, true)) {
            return null;
        }

        return !\in_array($whiteSpace, ['pre', 'nowrap'], true);
    }

    /**
     * The text indent of the line the state is on: that of the first line, of a line after a forced break when each-line
     * indents those too, or of the others.
     */
    private static function lineIndent(BlockFlowState $state): float
    {
        $indent = $state->indent ?? [0.0, 0.0, false];
        if ($state->indentFirst) {
            return $indent[0];
        }

        return $indent[2] && $state->indentForced ? $indent[3] ?? $indent[0] : $indent[1];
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
     * An element wider than a line that paints a box of its own is cut into its words, so that it paints one box per line,
     * and so is one wider than the rest of its line that inline content follows; others wrap whole, which costs a third of
     * it. One that could use up what the layout may still split (a word takes at least one byte) is placed whole too.
     */
    private function splitOverflowingInline(BlockFlowHostInterface $host, BlockFlowState $state, int $childIndex, Box $child, float $intrinsic, bool $handlesFloatLine): bool
    {
        $lineRoom = $state->lineEnd - $state->lineStart;
        $remaining = ($this->lineAlignment->annotations ? $this->lineRoom($host, $state, $childIndex) : $state->lineEnd - $state->inlineX) - (null === $state->kerning ? 0.0 : $this->kerned($state, $childIndex, $childIndex + 1));
        // Inline content after it continues on its last line, which a box wrapped whole would not leave open
        $next = $state->boxes[$childIndex + 1] ?? null;
        // A break after a soft hyphen it ends with needs room for the hyphen
        if (null !== $next) {
            $intrinsic += $this->softHyphenWidth($state, $child);
        }
        // and neither would it a float, which goes beside that line when it fits there, nor an absolutely positioned box,
        // whose static position is on that line, like Chrome
        $continued = null !== $next && LayoutUnits::overflowsLine($intrinsic, $remaining) && !self::paintsBox($child) && ('none' !== ($next->style['float'] ?? 'none') || Box::isAbsolutelyPositioned($next->style) || \in_array($next->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby'], true));
        if (
            !(
                $continued
                || null !== $state->indent
                    && LayoutUnits::overflowsLine($intrinsic, $lineRoom)
                || 'inline' === $child->display
                    && $child->node instanceof \Dom\Element
                    && LayoutUnits::overflowsLine($intrinsic, $lineRoom)
                    && !$state->activeFloats
                    && !$handlesFloatLine
                    && null === $state->indent
                    && self::paintsBox($child)
                    && \strlen($child->node->textContent) < $this->budget->inlineFragments
                || \in_array($child->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true)
                    && LayoutUnits::overflowsLine($intrinsic, $lineRoom)
                // Like Chrome, each line of an inline box is a line of its block, at least as tall as the strut of the block:
                // a box whose lines are not the block's own goes on them in parts
                || 'inline' === $child->display
                    && $child->node instanceof \Dom\Element
                    && LayoutUnits::overflowsLine($intrinsic, $lineRoom)
                    && $this->strutShapesLines($state, $child)
                    && \strlen($child->node->textContent) < $this->budget->inlineFragments
                // and the bidi algorithm puts the lines of the block in visual order item by item
                || 'inline' === $child->display
                    && $child->node instanceof \Dom\Element
                    && LayoutUnits::overflowsLine($intrinsic, $lineRoom)
                    && \strlen($child->node->textContent) < $this->budget->inlineFragments
                    && !($state->mergesParts ??= InlineFormatting::keepsSourceOrder($state->box, $state->style['direction'] ?? 'ltr'))
                || $handlesFloatLine
                    && !LayoutUnits::overflowsLine($intrinsic, $state->innerWidth)
                    && LayoutUnits::overflowsLine($intrinsic, $remaining)
                // Like Chrome, empty inline boxes before a text keep their line, where the text starts
                || ($state->inlineX > $state->lineStart || [] !== $state->inlineGroup && null !== $child->text || '1' === ($child->style['-renderer-highlight'] ?? null))
                    && LayoutUnits::overflowsLine($intrinsic, $remaining)
                || $this->joinedRunOverflows($host, $state, $childIndex, $intrinsic, $remaining)
            )
        ) {
            return false;
        }
        // Parts that all join stay on one line, which joins them back
        $unbreakable = !$state->activeFloats && !$handlesFloatLine && null === $state->indent && !\in_array($child->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true);
        if ($unbreakable && $this->placements->unbroken($child)) {
            return false;
        }
        if (null === ($parts = InlineFormatting::split($child, false, $this->budget->inlineFragments, $this->placements)) || \count($parts) <= 1 || $unbreakable && $this->unbroken($state, $child, $parts)) {
            return false;
        }
        foreach ($parts as $part) {
            $state->inlineParts[$part] = true;
        }
        array_splice($state->boxes, $childIndex, 1, $parts);

        return true;
    }

    /**
     * Like Chrome, breaks a ruby pair too wide for the rest of its line, alone or as the part of a ruby box, inside its base
     * and annotation, see RubyColumn::break(): its part goes on the line, which ends after it, and the rest starts the next
     * line, where it may break again, or is built whole where it is not. A part still too wide for a line that holds content
     * before it goes to the next line whole instead.
     */
    private function breakRubyPair(BlockFlowHostInterface $host, BlockFlowState $state, int $childIndex, Box $child, float $intrinsic): bool
    {
        $rest = $state->rubyRests[$child] ?? null;
        if (null !== $rest && $state->inlineGroup || null === $found = self::rubyPair($child)) {
            return false;
        }
        [$pair, $wrappers] = $found;
        $room = ($this->lineAlignment->annotations ? $this->lineRoom($host, $state, $childIndex) : $state->lineEnd - $state->inlineX) - (null === $state->kerning ? 0.0 : $this->kerned($state, $childIndex, $childIndex + 1));
        $breaks = LayoutUnits::overflowsLine($intrinsic, $room) && self::breaksRubyPairs($state->style);
        if (null === $rest && !$breaks) {
            return false;
        }
        [$column, $baseStart, $annotationStart] = $rest ?? [$this->placements->boxFact('ruby column', $child, fn (): array => [RubyColumn::cut(
            $pair,
            fn (Box $box): ?array => InlineFormatting::split($box, false, $this->budget->inlineFragments, $this->placements),
            fn (Box $box): float => $host->inlineOuterWidth($box, $state->innerWidth, $this->units->font($box->style, $pair->style)),
            static fn (Box $box): Box => $host->measuredBoundary($box, true, $box->style['white-space'] ?? $pair->style['white-space'] ?? 'normal'),
            static fn (Box $box): Box => $host->trimBoundary($box, true, $box->style['white-space'] ?? $pair->style['white-space'] ?? 'normal'),
        )])[0], 0, 0];
        if (null === $column) {
            return false;
        }
        $wrap = static function (Box $piece) use ($wrappers): Box {
            foreach (array_reverse($wrappers) as $wrapper) {
                $piece = $wrapper->with(children: [$piece]);
            }

            return $piece;
        };
        // The parts are kept by the room they were broken for, so that the boxes of a line placed again are the same. The
        // rest is the pair where it starts, built only once it is not broken again
        $broken = $breaks ? $this->placements->boxFact(\sprintf('ruby break %.17H', $room), $child, static function () use ($column, $baseStart, $annotationStart, $room, $wrap, $pair): array {
            if (null === $broken = $column->break($baseStart, $annotationStart, $room)) {
                return [null];
            }

            return [$wrap($broken[0]), $wrap($pair->with()), $broken[3], [$column, $broken[1], $broken[2]]];
        }) : [null];
        if (null === $broken[0] || $state->inlineGroup && LayoutUnits::overflowsLine($broken[2], $room)) {
            if (null !== $rest) {
                $state->boxes[$childIndex] = $this->placements->boxFact('ruby rest', $child, static fn (): Box => $wrap($column->rest($baseStart, $annotationStart)));
            }

            return null !== $rest;
        }
        array_splice($state->boxes, $childIndex, 1, [$broken[0], $broken[1]]);
        $rests = $state->rubyRests ??= new \WeakMap();
        $rests[$broken[1]] = $broken[3];

        return true;
    }

    /**
     * The ruby pair that an inline-level box is, alone or as the only content of inline boxes without edges of their own,
     * as the parts of inline and ruby boxes cut at their words are, and these boxes from the outermost.
     *
     * @return array{Box, list<Box>}|null
     */
    private static function rubyPair(Box $box): ?array
    {
        $wrappers = [];
        while (\in_array($box->display, ['inline', 'ruby'], true) && 1 === \count($box->children) && null === $box->text && !$box->node instanceof \Dom\Text && \in_array($box->style['position'] ?? 'static', ['static', 'relative'], true) && !self::hasInlineEdges($box->style)) {
            $wrappers[] = $box;
            $box = $box->children[0];
        }

        return 'ruby-pair' === $box->display ? [$box, $wrappers] : null;
    }

    /**
     * Whether an inline box has a border, padding or margin, which only its first and last parts on lines take.
     *
     * @param array<string, string> $style
     */
    private static function hasInlineEdges(array $style): bool
    {
        return InlineFormatting::hasMargin($style) || array_any(['top', 'right', 'bottom', 'left'], static fn (string $side): bool => 0.0 !== (float) ($style['border-'.$side.'-width'] ?? 0) || 0.0 !== (float) ($style['padding-'.$side] ?? 0));
    }

    /**
     * Like Chrome, a line breaks inside ruby pairs only where it wraps, and greedily.
     *
     * @param array<string, string> $style
     */
    public static function breaksRubyPairs(array $style): bool
    {
        return !\in_array($style['white-space'] ?? 'normal', ['nowrap', 'pre'], true) && 'nowrap' !== ($style['text-wrap-mode'] ?? 'wrap')
            && !preg_match('/\b(?:balance|pretty)\b/', ($style['text-wrap'] ?? '').' '.($style['text-wrap-style'] ?? ''));
    }

    /**
     * Whether the lines of the inline box differ from lines of its block: its font, its line height or its vertical
     * alignment would let the strut of the block make them taller or move them.
     */
    private function strutShapesLines(BlockFlowState $state, Box $child): bool
    {
        if ('baseline' !== ($child->style['vertical-align'] ?? 'baseline')) {
            return true;
        }
        $font = $this->units->font($child->style, $state->style);

        return $font->size !== $state->font->size || $font->lineHeight !== $state->font->lineHeight || $font->family !== $state->font->family;
    }

    /**
     * Whether the box and the boxes joined after it, with no break between them, overflow the room.
     *
     * Past the box after it, only a box that breaks into parts is measured with the run, which ends at the first box
     * after it that breaks into parts too: the boxes a run is measured over are not measured again from another box, so
     * a run of boxes each joined to the next, even of no width, costs a scan of it, not one per box.
     */
    private function joinedRunOverflows(BlockFlowHostInterface $host, BlockFlowState $state, int $childIndex, float $width, float $room): bool
    {
        $child = $state->boxes[$childIndex];
        if (!\in_array($child->display, ['inline', 'ruby'], true) || \in_array($child->style['white-space'] ?? 'normal', ['pre', 'nowrap'], true)) {
            return false;
        }
        // Without kerning, the boxes joined after it only add their widths
        if (null === $state->kerning) {
            for ($index = $childIndex + 1; isset($state->boxes[$index]) && InlineFormatting::joins($state->boxes[$index - 1], $next = $state->boxes[$index]); ++$index) {
                if (LayoutUnits::overflowsLine($width += $host->inlineOuterWidth($next, $state->innerWidth, $this->units->font($next->style, $state->style)), $room)) {
                    return true;
                }
                // Measured past the box after it only when it breaks into parts, up to the next box that does
                if (isset($state->boxes[$index + 1]) && ($index === $childIndex + 1 && !$this->breaksIntoParts($child) || $this->breaksIntoParts($next) && ('ruby' !== $next->display || !$this->joinsWholeRuby($next)))) {
                    return false;
                }
            }

            return false;
        }
        // The room is left after the box kerned; the boxes joined after it change the line more
        $cursor = $state->kerning->advance($state->kerning->cursor($state), $child, $state->style);
        $kerned = $cursor[0];
        for ($index = $childIndex + 1; isset($state->boxes[$index]) && InlineFormatting::joins($state->boxes[$index - 1], $next = $state->boxes[$index]); ++$index) {
            $cursor = $state->kerning->advance($cursor, $next, $state->style);
            if (LayoutUnits::overflowsLine(($width += $host->inlineOuterWidth($next, $state->innerWidth, $this->units->font($next->style, $state->style))) + $cursor[0] - $kerned, $room)) {
                return true;
            }
            // Measured past the box after it only when it breaks into parts, up to the next box that does
            if (isset($state->boxes[$index + 1]) && ($index === $childIndex + 1 && !$this->breaksIntoParts($child) || $this->breaksIntoParts($next) && ('ruby' !== $next->display || !$this->joinsWholeRuby($next)))) {
                return false;
            }
        }

        return false;
    }

    /**
     * Whether the pairs a ruby breaks into all join one another: like Chrome, it then joins the content around it as a word
     * does, which the line breaks before or after it only.
     */
    private function joinsWholeRuby(Box $ruby): bool
    {
        return $this->placements->boxFact('ruby joins whole', $ruby, function () use ($ruby): bool {
            $remaining = $this->budget->inlineFragments;
            $parts = InlineFormatting::split($ruby, false, $remaining, $this->placements) ?? [];

            return array_all(\array_slice($parts, 1, null, true), static fn (Box $part, int $index): bool => InlineFormatting::joins($parts[$index - 1], $part));
        });
    }

    /**
     * Whether a box breaks into parts, without spending the budget of its split. A box placed whole because its parts all
     * join is one part, as the first of them would be.
     */
    private function breaksIntoParts(Box $box): bool
    {
        if ($this->placements->unbroken($box)) {
            return false;
        }
        $remaining = $this->budget->inlineFragments;
        try {
            return null !== ($parts = InlineFormatting::split($box, false, $remaining, $this->placements)) && \count($parts) > 1;
        } catch (LengthException) {
            return false;
        }
    }

    /**
     * Returns the last of the parts from the given one on that fit the line they go on, and the room of that line.
     *
     * A part too wide for what is left of the line starts the next one: the parts after it are measured against a whole
     * line when nothing can make that line narrower than this one.
     *
     * @return array{int, float}
     */
    private function lastPartOnLine(BlockFlowHostInterface $host, BlockFlowState $state, int $index, float $width, FontStyle $font, bool $unindented): array
    {
        $lineRoom = ($this->lineAlignment->annotations ? $this->lineRoom($host, $state, $index) : $state->lineEnd - $state->inlineX) - (null === $state->kerning ? 0.0 : $this->kerned($state, $index, $index + 1));
        // Its trailing spaces hang, so the part goes on the next line only when it does not fit without them
        $whiteSpace = $state->boxes[$index]->style['white-space'] ?? $state->style['white-space'] ?? 'normal';
        if (LayoutUnits::overflowsLine($width, $lineRoom) && $state->inlineGroup && $unindented && false !== self::wrapsAtSpace($state, self::previousInFlow($state, $index), $state->boxes[$index]) && !$state->activeFloats && ('normal' === $whiteSpace && LayoutUnits::overflowsLine($host->inlineOuterWidth($host->measuredBoundary($state->boxes[$index], true), $state->innerWidth, $font), $lineRoom)
            || 'pre-wrap' === $whiteSpace && null !== InlineFormatting::withoutHangingSpaces($state->boxes[$index]) && !$this->fitsHanging($host, $state->boxes[$index], 0.0, $lineRoom, $state->innerWidth, $font))) {
            $lineRoom = $state->lineEnd - $state->lineStart;
        }
        $room = $lineRoom - $width;
        // A line decides on its own what becomes of the spaces it starts with
        if (LayoutUnits::overflowsLine($width, $lineRoom) || $state->activeFloats || InlineFormatting::collapsibleWhitespace($state->boxes[$index], $state->style['white-space'] ?? 'normal') || $index > 0 && InlineFormatting::joins($state->boxes[$index - 1], $state->boxes[$index])) {
            return [$index, $lineRoom];
        }
        $last = $index;
        if (!isset($state->boxes[$last + 1]) || !InlineFormatting::continues($state->boxes[$last], $state->boxes[$last + 1]) || !$state->mergesParts ??= InlineFormatting::keepsSourceOrder($state->box, $state->style['direction'] ?? 'ltr')) {
            return [$index, $lineRoom];
        }
        while (isset($state->boxes[$last + 1]) && InlineFormatting::continues($state->boxes[$last], $next = $state->boxes[$last + 1])) {
            // A part ending with a soft hyphen ends the line with the hyphen when it is not the last
            $hyphen = isset($state->boxes[$last + 2]) ? $this->softHyphenWidth($state, $next) : 0.0;
            if (LayoutUnits::overflowsLine($lineRoom - ($room -= $host->inlineOuterWidth($next, $state->innerWidth, $font)) + $hyphen, $lineRoom)) {
                // Parts measured apart can add up to more than their text shaped as one run, which is what the line holds:
                // a fraction of a pixel per word
                $saving = ($last + 2 - $index) * $font->size / 32;
                if ($hyphen - $room > $saving || LayoutUnits::overflowsLine(($merged = $host->inlineOuterWidth(InlineFormatting::merge(\array_slice($state->boxes, $index, $last + 2 - $index)), $state->innerWidth, $font)) + $hyphen, $lineRoom) || $merged < $lineRoom - $room - $saving) {
                    break;
                }
                $room = $lineRoom - $merged;
            }
            ++$last;
        }
        // Spaces at the end of the line hang past it
        if (isset($next) && $last + 1 < \count($state->boxes) && $next === $state->boxes[$last + 1] && LayoutUnits::overflowsLine($lineRoom - $room, $lineRoom) && InlineFormatting::continues($state->boxes[$last], $next) && $this->fitsHanging($host, $next, 0.0, $room + $host->inlineOuterWidth($next, $state->innerWidth, $font), $state->innerWidth, $font)) {
            ++$last;
        }
        // The last part may have to stay on the line of what follows it, unless what follows fits after it: like Chrome,
        // its text is then measured with the text before it as one item
        if ($last > $index && isset($state->boxes[$last + 1]) && InlineFormatting::joins($state->boxes[$last], $state->boxes[$last + 1]) && $this->joinedAfterFits($host, $state, $index, $last, $lineRoom, $font)) {
            return [$last, $lineRoom];
        }
        while ($last > $index && isset($state->boxes[$last + 1]) && InlineFormatting::joins($state->boxes[$last], $state->boxes[$last + 1])) {
            --$last;
        }

        return [$last, $lineRoom];
    }

    /**
     * Whether the parts from the one at the index to the last one, shaped as one run, and the boxes joined after them
     * fit the room of the line. Each box joined after them is measured whole, which may only overestimate the run.
     */
    private function joinedAfterFits(BlockFlowHostInterface $host, BlockFlowState $state, int $index, int $last, float $lineRoom, FontStyle $font): bool
    {
        $width = $host->inlineOuterWidth(InlineFormatting::merge(\array_slice($state->boxes, $index, $last - $index + 1)), $state->innerWidth, $font);
        for ($next = $last + 1; isset($state->boxes[$next]) && InlineFormatting::joins($state->boxes[$next - 1], $state->boxes[$next]); ++$next) {
            $box = $state->boxes[$next];
            $measured = $host->measuredBoundary($box, true, $state->style['white-space'] ?? 'normal');
            if (LayoutUnits::overflowsLine($width += $host->inlineOuterWidth(InlineFormatting::withoutHangingSpaces($measured) ?? $measured, $state->innerWidth, $this->units->font($box->style, $state->style)), $lineRoom)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The width of the hyphen that an inline box ending with a soft hyphen shows when a line breaks after it, or 0.
     */
    private function softHyphenWidth(BlockFlowState $state, Box $box): float
    {
        if (null === $style = InlineFormatting::softHyphenEnd($box)) {
            return 0.0;
        }

        return $this->units->measureText(LineBreaker::hyphenCharacter($style), $this->units->font($style, $state->style))->width;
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
     * The room left on the line for the boxes from an index to another, the box at the index alone by default.
     *
     * Like Chrome, the annotations of the ruby boxes of a line overhang the texts beside them, which moves the rest of the
     * line back (see LineAlignment::overhangAnnotations()): the line breaks as if they did already, those of the boxes it
     * holds and of those it would hold. The line still places its boxes end to end, and only its alignment moves them back
     * by these overhangs, once. A box laid out on lines of its own counts those inside it itself: within false counts only
     * those across its edges.
     */
    private function lineRoom(BlockFlowHostInterface $host, BlockFlowState $state, ?int $from = null, ?int $to = null, bool $within = true, ?array $boxes = null): float
    {
        // Called only when the document holds ruby: lines without it are not slowed down by a call for each check
        $room = $state->lineEnd - $state->inlineX;
        if (!$this->holdsRuby($state)) {
            return $room;
        }

        return $room + $this->overhangCredit($host, $state, $boxes ?? (null === $from ? [] : \array_slice($state->boxes, $from, ($to ?? $from + 1) - $from)), $within);
    }

    /** Whether the lines hold ruby boxes, through the inline boxes in them */
    private function holdsRuby(BlockFlowState $state): bool
    {
        return $state->holdsRuby ??= 'ruby' === $state->box->display || $this->placements->boxFact('ruby', $state->box, static fn (): bool => LineAlignment::holdsRuby($state->box));
    }

    /**
     * How far the annotations of the ruby boxes of the line, with boxes after what it holds, overhang the texts beside them
     * in all. A ruby box not laid out yet may overhang as far as its pairs laid out once in the pass do (see
     * BlockFlowHostInterface::rubyOverhangs()).
     *
     * @param list<Box> $boxes
     */
    private function overhangCredit(BlockFlowHostInterface $host, BlockFlowState $state, array $boxes, bool $within): float
    {
        $known = $this->lineOverhangs($state);
        $credit = $known[4] ?? 0.0;
        if (!$boxes) {
            return $credit;
        }
        // The leaves the line ends with, and those of the boxes after it, by the box that holds them on lines of its own
        $leaves = self::lineTail($known[3] ?? [], $state->innerWidth);
        $tail = \count($leaves);
        $owners = array_fill(0, $tail, -1);
        $rubies = 'ruby' === (($leaves[$tail - 1] ?? null)?->style['display'] ?? null);
        foreach ($boxes as $index => $box) {
            // The rest of a ruby pair broken at the end of the line before is not laid out again for each line it starts
            if (isset($state->rubyRests[$box])) {
                $leaves[] = null;
                $owners[] = -2;
                continue;
            }
            // The part of a box cut at its lines is laid out already, as the line will hold it
            if (isset($box->style['-renderer-decorated-continuation']) && null !== $part = $host->cutPart($box)) {
                foreach (LineAlignment::lineLeaves([$part]) as $leaf) {
                    $leaves[] = $leaf;
                    $owners[] = -2;
                    $rubies = $rubies || 'ruby' === ($leaf?->style['display'] ?? null);
                }
                continue;
            }
            $rubies = self::boxLeaves($box, $leaves, $owners, $index) || $rubies;
        }
        if (!$rubies) {
            return $credit;
        }
        $overhangs = $this->lineAlignment->overhangs(
            $leaves,
            static fn (Box $ruby): array => $host->rubyOverhangs($ruby, $state->innerWidth, $state->style),
            // after a ruby box, without the spaces it ends with, which hang or collapse at the end of the line
            function (Box $text, bool $after) use ($host, $state): float {
                $measured = $host->measuredBoundary($text, true, $state->style['white-space'] ?? 'normal');

                return $host->inlineOuterWidth(($after ? InlineFormatting::withoutHangingSpaces($measured) : null) ?? $measured, $state->innerWidth, $this->units->font($text->style, $state->style));
            },
        );
        foreach ($overhangs as $position => [$start, $end]) {
            // Those of the leaves the line holds count already, but not over the leaf after the last of them
            if ($position >= $tail && ($within || $owners[$position] !== ($owners[$position - 1] ?? -2) || $owners[$position] < 0)) {
                $credit += $start;
            }
            if ($position >= $tail - 1 && ($within || $owners[$position] !== ($owners[$position + 1] ?? -2) || $owners[$position] < 0)) {
                $credit += $end;
            }
        }

        return $credit;
    }

    /**
     * The leaves of the line, and how far the annotations among them overhang one another's texts, found for the items the
     * line adds only: a line of many items is not walked again for each one.
     *
     * @return array{Fragment, Fragment, int, list<Fragment|null>, float}|null
     */
    private function lineOverhangs(BlockFlowState $state): ?array
    {
        if (!$group = $state->inlineGroup) {
            return null;
        }
        $count = \count($group);
        $first = $state->children[$group[0]];
        $last = $state->children[$group[$count - 1]];
        $known = $state->lineOverhangs;
        if (null !== $known && $known[0] === $first && $known[1] === $last && $known[2] === $count) {
            return $known;
        }
        // The line keeps the items it had and adds some, or is another one
        $state->lineOverhangs = null;
        if (null === $known || $known[0] !== $first || $known[2] >= $count || $state->children[$group[$known[2] - 1]] !== $known[1]) {
            $known = [$first, $last, 0, [], 0.0];
        }
        $added = [];
        for ($index = $known[2]; $index < $count; ++$index) {
            $added[] = $state->children[$group[$index]];
        }
        $leaves = self::lineTail($known[3], $state->innerWidth);
        $tail = \count($leaves);
        array_push($leaves, ...$added = LineAlignment::lineLeaves($added));
        foreach ($this->lineAlignment->overhangs($leaves) as $position => [$start, $end]) {
            $known[4] += ($position >= $tail ? $start : 0.0) + ($position >= $tail - 1 ? $end : 0.0);
        }
        array_push($known[3], ...$added);
        [$known[1], $known[2]] = [$last, $count];

        return $state->lineOverhangs = $known;
    }

    /**
     * The leaves a line ends with that the overhangs of the leaves after them depend on: its last leaf, and the parts of its
     * text before it as wide as the line together, which no annotation overhangs by more than half of.
     *
     * @param list<Fragment|null> $leaves
     *
     * @return list<Fragment|null>
     */
    private static function lineTail(array $leaves, float $width): array
    {
        if (!$leaves) {
            return [];
        }
        $last = array_key_last($leaves);
        $node = $leaves[$last]?->node;
        $taken = $leaves[$last]?->bounds->width ?? 0.0;
        // Parts of no width, a few, are not walked through on each check of a line of many
        for ($first = $last; $first > 0 && $taken < $width && $last - $first < 64 && $node instanceof \Dom\Text && $leaves[$first - 1]?->node === $node; --$first) {
            $taken += $leaves[$first - 1]->bounds->width;
        }

        return \array_slice($leaves, $first);
    }

    /**
     * Adds the leaves of a box to those of a line, as LineAlignment::lineLeaves() finds them in the fragments of the box,
     * with the index of the box holding each one on lines of its own, -2 for a leaf the box is; tells whether a ruby box is
     * among them.
     *
     * @param list<Fragment|Box|null> $leaves
     * @param list<int>               $owners
     */
    private static function boxLeaves(Box $box, array &$leaves, array &$owners, int $index, bool $nested = false): bool
    {
        if ('ruby' === $box->display || null !== $box->text || $box->node instanceof \Dom\Text) {
            $leaves[] = $box;
            $owners[] = $nested ? $index : -2;

            return 'ruby' === $box->display;
        }
        if ('inline' !== $box->display || !$box->children || InlineFormatting::atomicInline($box) || isset($box->style['-renderer-decorated-continuation'])) {
            $leaves[] = null;
            $owners[] = -2;

            return false;
        }
        $rubies = false;
        foreach ($box->children as $child) {
            $rubies = self::boxLeaves($child, $leaves, $owners, $index, true) || $rubies;
        }

        return $rubies;
    }

    /**
     * How much the texts of the boxes from $start to before $end change the line they go on, after what it holds, in
     * the shaped runs they continue: 0 when the text measurer does not tell.
     */
    private function kerned(BlockFlowState $state, int $start, int $end): float
    {
        return null !== $state->kerning && $start < $end ? $state->kerning->change($state, $state->boxes, $start, $end) : 0.0;
    }

    /**
     * Whether a run overflows the room left on the line, even when the run is its box alone and the preserved spaces
     * at the end of that box hang.
     */
    private function runOverflows(BlockFlowHostInterface $host, BlockFlowState $state, int $index, int $end, Box $box, float $runWidth, float $width, FontStyle $font, float $kerning): bool
    {
        $room = ($this->lineAlignment->annotations ? $this->lineRoom($host, $state, $index, $end) : $state->lineEnd - $state->inlineX) - $kerning;

        return LayoutUnits::overflowsLine($runWidth, $room) && !$this->fitsHanging($host, $box, $runWidth - $width, $room, $state->innerWidth, $font);
    }

    /**
     * Whether the content of an inline box that does not wrap overflows the line up to its first forced break: only that
     * goes on the line it starts, and an inline box without one overflows as a whole.
     */
    private function overflowsBeforeForcedBreak(BlockFlowHostInterface $host, BlockFlowState $state, Box $box, FontStyle $font): bool
    {
        // The annotations after the break do not overhang this line, but the rest of a ruby pair and the part of a box cut at
        // its lines are found by the box they come from, whose part ends at the break already
        return null === ($cut = self::beforeForcedBreak($box)) || LayoutUnits::overflowsLine($host->inlineOuterWidth($cut, $state->innerWidth, $font), $this->lineAlignment->annotations ? $this->lineRoom($host, $state, boxes: [isset($state->rubyRests[$box]) || isset($box->style['-renderer-decorated-continuation']) ? $box : $cut]) : $state->lineEnd - $state->inlineX);
    }

    /**
     * An inline box cut before its first forced line break, or null when no forced break is in it.
     */
    private static function beforeForcedBreak(Box $box): ?Box
    {
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        if (null !== $text) {
            $end = strcspn($text, "\r\n");
            if ($end === \strlen($text) || !\in_array($box->style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'pre-line', 'break-spaces'], true)) {
                return null;
            }

            return new Box($box->node, $box->display, $box->style, [], substr($text, 0, $end), null, null, $box->pseudoElement);
        }
        if (!\in_array($box->display, ['inline', 'ruby'], true)) {
            return null;
        }
        foreach ($box->children as $index => $child) {
            if ('line-break' === $child->display) {
                return $box->with(null, \array_slice($box->children, 0, $index));
            }
            if (null !== $cut = self::beforeForcedBreak($child)) {
                return $box->with(null, [...\array_slice($box->children, 0, $index), $cut]);
            }
        }

        return null;
    }

    /**
     * Whether a box fits in the room left on a line once its preserved spaces at the end hang past it, with what joins it after.
     */
    private function fitsHanging(BlockFlowHostInterface $host, Box $box, float $after, float $room, float $width, FontStyle $font): bool
    {
        if (0.0 !== $after || null === $trimmed = InlineFormatting::withoutHangingSpaces($box)) {
            return false;
        }

        return !LayoutUnits::overflowsLine($host->inlineOuterWidth($trimmed, $width, $font), $room);
    }

    /**
     * Whether the parts of one text that end the line, with the given part of it, and the width after them fit the line
     * as the text they make.
     *
     * Parts measured apart can add up to more than their text shaped as one run, which is what a shrink-to-fit box is
     * sized by and what Chrome lays out. The line moves them by the kerning of its texts with those of other nodes.
     */
    private function partRunFits(BlockFlowHostInterface $host, BlockFlowState $state, int $index, int $end, ?Box $part, float $after, float $kerning): bool
    {
        // The line ends further by how far its annotations overhang its texts
        [$x, $parts, $lineEnd] = [$state->partRun[0], $state->partRun[1], $this->lineAlignment->annotations ? $state->inlineX + $this->lineRoom($host, $state, $index, $end) : $state->lineEnd];
        if (null !== $part) {
            // The spaces it ends with collapse at the end of the line, as when it fits trimmed (see trimmedToFit())
            $parts[] = $part = 0.0 === $after ? $host->trimBoundary($part, true, $state->style['white-space'] ?? 'normal') : $part;
        }
        $font = $this->units->font($parts[0]->style, $state->style);
        // Shaping saves a fraction of a pixel per word: measuring the text again is no use when the parts overflow by more
        $saving = \count($parts) * $font->size / 32;
        $sum = $state->inlineX - $x + (null !== $part ? $host->inlineOuterWidth($part, $state->innerWidth, $font) : 0.0);
        if ($x + $sum + $after + $kerning - $lineEnd > $saving) {
            return false;
        }
        $width = $host->inlineOuterWidth(InlineFormatting::merge($parts), $state->innerWidth, $font);

        // Nor is it shaping when the whole is narrower by more, as parts sized by their box rather than their text
        return $width >= $sum - $saving && !LayoutUnits::overflowsLine($width + $after, $lineEnd - $x - $kerning);
    }

    /**
     * The text before a part of a text on a line that its width is measured with, as textItemPart() gives it.
     *
     * @param list<string> $before The texts of the parts of its text before it on the line
     */
    public static function partPrefix(array $before, string $text): string
    {
        $run = null;
        $last = '';
        foreach ($before as $part) {
            $run = null === $run ? $part : (\strlen($run.$part) > self::PART_RUN_BYTES ? $last : $run).$part;
            $last = $part;
        }

        return null === $run ? '' : (\strlen($run.$text) > self::PART_RUN_BYTES ? $last : $run);
    }

    /**
     * Gives a part of a text the width it adds to the text item of its line, which Chrome shapes and rounds up to layout
     * units as a whole: the parts of a text that go on one line add up to the width of all their text, not to the sum of
     * their own widths.
     */
    private function textItemPart(BlockFlowState $state, Fragment $fragment): Fragment
    {
        $leaf = $fragment;
        while (null === $leaf->text && 1 === \count($leaf->children) && null === $leaf->image && null === $leaf->content) {
            $leaf = $leaf->children[0];
        }
        $before = $state->partRun[2];
        if (null === $leaf->text || '' === $leaf->text || false === $before) {
            $state->partRun[2] = false;

            return $fragment;
        }
        // The first part keeps its width; each next one is measured with the text before it
        if (null === $before) {
            $state->partRun[2] = [$leaf->text, $leaf->text];

            return $fragment;
        }
        // Measuring the text again for each part would cost time quadratic in its length: past a bound, the text before a
        // part starts again at the part before it, whose kerning with it still counts
        $prefix = \strlen($before[0].$leaf->text) > self::PART_RUN_BYTES ? $before[1] : $before[0];
        $text = $prefix.$leaf->text;
        $state->partRun[2] = \strlen($text) > self::PART_RUN_BYTES ? false : [$text, $leaf->text];
        $font = $this->units->font($leaf->style, $state->style);
        $measured = $leaf->bounds->width;
        if (false === $state->partRun[2] || abs($measured - $this->units->measureText($leaf->text, $font)->width) > 1e-9
            || $measured === $width = max(0.0, $this->units->measureText($text, $font)->width - $this->units->measureText($prefix, $font)->width)) {
            return $fragment;
        }
        // The boxes around the text that are as wide as it take its width
        $narrowed = static function (Fragment $fragment) use (&$narrowed, $measured, $width): Fragment {
            $children = null !== $fragment->text ? null : [$narrowed($fragment->children[0])];
            $bounds = $measured === $fragment->bounds->width ? new Rect($fragment->bounds->x, $fragment->bounds->y, $width, $fragment->bounds->height) : null;

            return null === $bounds && $children === $fragment->children ? $fragment : $fragment->with(bounds: $bounds, children: $children);
        };

        $fragment = $narrowed($fragment);
        // The closure holds itself: release it without the cycle collector
        $narrowed = null;

        return $fragment;
    }

    private function runBelowFloats(BlockFlowState $state, FontStyle $inlineFont, float $runWidth): void
    {
        $font = $state->font;
        while (null !== $next = FlowGeometry::nextFit($state->activeFloats, $state->innerX, $state->innerY + $state->contentHeight, $state->innerWidth, max($font->lineHeight, $inlineFont->lineHeight), $runWidth, $this->budget->shapeFitWork, $this->layoutMetrics, $inlineFont)) {
            ++$this->budget->floatSteps;
            $state->contentHeight = self::offsetReaching($state->innerY, $next);
            [$left, $state->flowLineWidth] = FlowGeometry::interval($state->activeFloats, $state->innerX, $next, $state->innerWidth, max($font->lineHeight, $inlineFont->lineHeight), true);
            $state->lineStart = $left - $state->innerX;
            $state->lineEnd = $state->lineStart + $state->flowLineWidth;
            $state->inlineX = $state->lineStart;
            if (!LayoutUnits::overflowsLine($runWidth, $state->flowLineWidth)) {
                break;
            }
        }
    }

    /**
     * @param array{Box|null, Box|null, Box|null}|null $breakBoxes The boxes after the line it ends, as LineAlignment::align() takes them
     */
    private function wrapBeforeChild(BlockFlowHostInterface $host, BlockFlowState $state, bool $inline, bool $handlesFloatLine, FontStyle $inlineFont, ?array $breakBoxes = null): void
    {
        $font = $state->font;
        $this->lineAlignment->align($host, $state, true, !$inline, false, !$inline && !$state->activeFloats && self::onlyLineOfRun($state) ? $state->box : null, $breakBoxes);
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
            array_push($emergencyParts, ...(self::outOfFlow($state->boxes[$index]) ? null : InlineFormatting::split($state->boxes[$index], true, $this->budget->inlineFragments, $this->placements)) ?? [$state->boxes[$index]]);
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
        // Like Chrome, the top border edge of a box that the margins collapse through is where the margins before it put it
        // with its top margin only: its bottom margin moves the boxes after it, not itself
        $top = $blockMargin['through'] ? $blockMargin['clearance-top'] : $blockMargin['top'];
        // Like Chrome in quirks mode, a quirky container drops the quirky margins before its first content
        if ($state->quirkyStart) {
            $top = $top->withoutQuirks();
        }
        if (null !== $state->pendingMargin) {
            $merged = ($state->quirkyStart ? $state->pendingMargin->withoutQuirks() : $state->pendingMargin)->merge($top);

            return $state->innerY + $state->marginBase + $merged->value() - $blockMargin['top']->value();
        }

        return $state->innerY + $state->contentHeight + $top->value() - $blockMargin['top']->value();
    }

    /**
     * @param array<string, mixed> $blockMargin
     */
    private function clearedTop(BlockFlowState $state, Box $child, float $childY, array $blockMargin): ?float
    {
        // The hypothetical position of an empty box is that of its top border edge, after the pending margins collapsed with
        // its top margin only: those margins are kept as they are, for the test of the floats below
        $hypothetical = match (true) {
            isset($state->marginInfo['clearance-first'][spl_object_id($child)]) => $state->innerY,
            !$blockMargin['through'] => $childY + $blockMargin['top']->value(),
            null !== $state->pendingMargin => $state->innerY + $state->marginBase + ($margins = $state->pendingMargin->merge($blockMargin['clearance-top'])->value()),
            default => $state->innerY + $state->contentHeight + ($margins = $blockMargin['clearance-top']->value()),
        };
        $clearSide = $child->style['clear'] ?? 'none';
        $clear = FlowGeometry::clear($state->activeFloats, $hypothetical, $clearSide);
        // Like Chrome, a box clears with no move past a float that ends where it would go, and an empty box after the margins
        // of the boxes before it, not those of its parent, past a float of the side it clears that ends below the top of the
        // parent's border box by more than those margins, however far above the box: its margins are separated all the same
        $zeroClearance = 'none' !== $clearSide && $clear === $hypothetical && array_any($state->activeFloats, static fn (array $float): bool => ('both' === $clearSide || $float['side'] === $clearSide) && ($blockMargin['through'] && !isset($state->marginInfo['first'][spl_object_id($child)]) && !isset($state->marginInfo['clearance-first'][spl_object_id($child)]) && $float['bounds']->y + $float['bounds']->height > $state->top + ($margins ?? 0.0) || $float['bounds']->y + $float['bounds']->height === $hypothetical));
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
     * The estimate of a line with an item, as LineAlignment::align() makes it: the boxes aligned with the top or bottom of
     * the line that it passes on to it, and like those, the parts of a box so aligned aligned as the box; in quirks mode,
     * its boxes only as tall as what they hold, and the strut only with text of the line itself.
     *
     * @param array{line: array{0: float, 1: float, 2: float, 3?: bool}, groups: array<array{0: string, 1: float, 2: float, 3?: float, 4?: float, 5?: float, 6?: bool}>, alignments: list<string>, reach: array{float, float}, pending: list<array{Fragment, array{float, float, float, string, float, float, float, float, float}}>, strut: bool} $estimate
     * @param array{float, float}                                                                                                                                                                                                                                                                                                                  $verticalMargins
     *
     * @return array{line: array{0: float, 1: float, 2: float, 3?: bool}, groups: array<array{0: string, 1: float, 2: float, 3?: float, 4?: float, 5?: float, 6?: bool}>, alignments: list<string>, reach: array{float, float}, pending: list<array{Fragment, array{float, float, float, string, float, float, float, float, float}}>, strut: bool}
     */
    private function extendedLine(BlockFlowState $state, array $estimate, Fragment $fragment, array $verticalMargins): array
    {
        $item = $this->lineMetrics->inlineVerticalMetrics($fragment, $state->floatLineFont, $state->floatLineStrut[2], $state->style, $verticalMargins);
        // How far its boxes reach matters only to the boxes aligned with the top or bottom of the line, once there are some
        $estimate['pending'][] = [$fragment, $item];
        $estimate['strut'] = $estimate['strut'] || $this->lineAlignment->ownText($fragment, $state->innerWidth);
        if (null !== $item = $this->lineAlignment->quirkyItem($fragment, $item, $state->innerWidth)) {
            $topOrBottom = \in_array($item[3], ['top', 'bottom'], true);
            $estimate['line'] = LineMetrics::extendLineMetrics($estimate['line'], $topOrBottom ? [0.0, 0.0, 0.0, $item[3], LineAlignment::groupHeight($estimate['groups'], $fragment, $item[3], $item[0] + $item[7], $item[4] - $item[0] + $item[8]), 0.0, 0.0, 0.0, 0.0] : $item);
            if ($topOrBottom) {
                $estimate['alignments'][] = $item[3];
            }
        }
        foreach (isset($fragment->style['-renderer-holds-aligned']) ? LineAlignment::heldItems($fragment) : [] as $held) {
            $estimate['line'] = LineMetrics::extendLineMetrics($estimate['line'], $held);
            $estimate['alignments'][] = $held[3];
        }
        if ($estimate['alignments']) {
            foreach ($estimate['pending'] as [$pending, $pendingItem]) {
                $estimate['reach'] = $this->lineAlignment->lineReach($pending, $pendingItem, $state->style, $estimate['reach'], $state->innerWidth);
            }
            $estimate['pending'] = [];
        }

        return $estimate;
    }

    /**
     * The metrics of a line as estimated.
     *
     * @param array{line: array{0: float, 1: float, 2: float, 3?: bool}, groups: array<array{0: string, 1: float, 2: float, 3?: float, 4?: float, 5?: float, 6?: bool}>, alignments: list<string>, reach: array{float, float}, pending: list<array{Fragment, array{float, float, float, string, float, float, float, float, float}}>, strut: bool} $estimate
     *
     * @return array{0: float, 1: float, 2: float, 3?: bool}
     */
    private function estimatedLine(BlockFlowState $state, array $estimate): array
    {
        $line = LineAlignment::heldLine($estimate['line']);
        if ($estimate['strut']) {
            $line = [max($line[0], $state->floatLineStrut[0]), max($line[1], $state->floatLineStrut[1])] + $line;
        }

        return LineAlignment::raisedLine($line, $estimate['alignments'], [max($line[0], $estimate['reach'][0]), max($line[1], $estimate['reach'][1])]);
    }

    /**
     * @param array{float, float, float, float} $inlineMargin
     * @param array{float, float}               $verticalMargins
     * @param float                             $outerWidth      The room the box takes on its line
     */
    private function fitBesideFloats(BlockFlowHostInterface $host, BlockFlowState $state, Fragment $fragment, float $childX, float $childY, bool $atomic, array $inlineMargin, array $verticalMargins, float $outerWidth): Fragment
    {
        $indent = $state->indent;
        $state->floatLineFont ??= $this->units->font($state->style, []);
        $state->floatLineStrut ??= $this->lineMetrics->lineStrut($state->floatLineFont);
        $strut = $this->lineAlignment->keepsStrut($state->box);
        $base = ['line' => $strut ? [$state->floatLineStrut[0], $state->floatLineStrut[1], 0.0] : [-\INF, -\INF, 0.0], 'groups' => [], 'alignments' => [], 'reach' => [0.0, 0.0], 'pending' => [], 'strut' => $strut];
        $previous = $state->inlineGroup ? $state->floatLineEstimate : $base;
        if (null === $previous) {
            // Floats can enter an already started line. Accumulate its earlier runs once.
            $previous = $base;
            foreach ($state->inlineGroup as $index) {
                $previous = $this->extendedLine($state, $previous, $state->children[$index], $state->inlineMargins[$index] ?? [0.0, 0.0]);
            }
        }
        $estimate = $this->extendedLine($state, $previous, $fragment, $verticalMargins);
        $prospectiveLine = $this->estimatedLine($state, $estimate);
        $outerHeight = max($this->lineMetrics->lineBoxHeight($prospectiveLine), $atomic ? $fragment->bounds->height + $inlineMargin[0] + $inlineMargin[2] : 0.0);
        $normalLeft = $state->inlineGroup ? $state->inlineStart : $childX;
        $normalRight = max($state->innerX + $state->inlineX, $childX + $outerWidth);
        [$left, $room] = FlowGeometry::interval($state->activeFloats, $state->innerX, $state->innerY + $state->contentHeight, $state->innerWidth, $outerHeight, true);
        // An inline box overflowing a line that no float narrows overflows it as without floats
        $narrowed = $atomic || LayoutUnits::overflows($state->innerWidth, $room);
        if (null !== $indent) {
            [$left, $room] = FlowGeometry::indentInterval($left, $room, self::lineIndent($state), $state->style['direction'] ?? 'ltr');
        }
        if ($normalLeft < $left || $normalRight > $left + $room && $narrowed) {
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
                $estimate = $this->extendedLine($state, $base, $fragment, $verticalMargins);
                $prospectiveLine = $this->estimatedLine($state, $estimate);
                $outerHeight = max($this->lineMetrics->lineBoxHeight($prospectiveLine), $atomic ? $fragment->bounds->height + $inlineMargin[0] + $inlineMargin[2] : 0.0);
                $top = $state->innerY + $state->contentHeight;
                while (true) {
                    [$left, $room] = FlowGeometry::interval($state->activeFloats, $state->innerX, $top, $state->innerWidth, $outerHeight, true);
                    if (null !== $indent) {
                        [$left, $room] = FlowGeometry::indentInterval($left, $room, self::lineIndent($state), $state->style['direction'] ?? 'ltr');
                    }
                    $next = $outerWidth <= $room ? null : FlowGeometry::nextFit($state->activeFloats, $state->innerX, $top, $state->innerWidth, $outerHeight, $outerWidth, $this->budget->shapeFitWork, $this->layoutMetrics, $state->floatLineFont);
                    if ($outerWidth <= $room || null === $next) {
                        break;
                    }
                    ++$this->budget->floatSteps;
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
        $state->floatLineEstimate = $estimate;

        return $fragment;
    }

    /** Whether the line is the first of its inline content: the first of the flow, or after a block-level box */
    private static function onlyLineOfRun(BlockFlowState $state): bool
    {
        if (0.0 === $state->contentHeight) {
            return true;
        }
        $previous = $state->children[($state->inlineGroup[0] ?? 0) - 1] ?? null;

        return null !== $previous && LineAlignment::blockLevel($previous->style);
    }

    /**
     * @param array{float, float, float, float} $inlineMargin
     * @param array{float, float}               $verticalMargins
     */
    private function addInline(BlockFlowHostInterface $host, BlockFlowState $state, int $childIndex, Box $child, Fragment $fragment, array $inlineMargin, array $verticalMargins, bool $wrapInline, float $bottom): void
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
        if (isset($state->style['-renderer-trailing-break'])) {
            unset($state->style['-renderer-trailing-break']);
        }
        if ([0.0, 0.0] !== $verticalMargins) {
            $state->inlineMargins[\count($state->children)] = $verticalMargins;
            // The baseline of an atomic inline without lines is its bottom margin edge, for the lines around this one too
            if (0.0 !== $verticalMargins[1]) {
                $fragment = $fragment->with(style: ['-renderer-margin-bottom' => \sprintf('%.17H', $verticalMargins[1])] + $fragment->style);
            }
        }
        if (0.0 !== $inlineMargin[1] || 0.0 !== $inlineMargin[3]) {
            $state->inlineSideMargins[\count($state->children)] = [$inlineMargin[3], $inlineMargin[1]];
        }
        $state->inlineGroup[] = \count($state->children);
        $state->children[] = $fragment;
        $state->quirkyStart = $state->quirkyStart && $this->contentlessBox($child);
        $state->inlineX += $fragment->bounds->width + $inlineMargin[1] + $inlineMargin[3];
        $state->kerning?->commit($state, $child, '1' === ($fragment->style['-renderer-line-crossed'] ?? null));
        // The content after an inline box laid out on its own lines follows its last line, like Chrome
        if ('1' === ($fragment->style['-renderer-line-crossed'] ?? null) && 'inline' === $child->display) {
            $state->inlineX -= $this->lastLineShortfall($fragment, $state);
        }
        // The vertical padding and borders of an inline box overflow its line (CSS 2.1 section 10.8.1)
        if ('inline' === $child->display && null === $fragment->text && !InlineFormatting::atomicInline($fragment) && '1' !== ($fragment->style['-renderer-replaced'] ?? null)) {
            $bottom -= LineMetrics::verticalDecorations($fragment);
        }
        $state->lineHeight = max($state->lineHeight, $bottom - $state->contentHeight);
        // An inline box laid out on its own lines that ends with a line break ends the line around it too, like Chrome
        if ('1' === ($fragment->style['-renderer-trailing-break'] ?? null) && 'inline' === $child->display) {
            $this->forcedLineBreak($host, $state, new Box(null, 'line-break', []));

            return;
        }
        $next = $state->boxes[$childIndex + 1] ?? null;
        // Nothing as wide as nothing overflows a line, even an empty one, nor ends it before what joins the content before it
        $joinsAfterContentless = null !== $next && $this->contentlessBox($child) && null !== ($before = $this->contentBefore($state, $childIndex)) && InlineFormatting::joins($before, $next);
        if ($wrapInline && $state->inlineX + (null === $state->kerning ? 0.0 : $state->kerning->cursor($state)[0]) >= $state->lineEnd && $state->inlineX > $state->lineStart && 'line-break' !== $next?->display && (null === $next || !InlineFormatting::joins($child, $next) && !$this->emptyInline($host, $state, $child, $fragment, $next) && !$joinsAfterContentless && !$this->zeroWidthAtomic($host, $state, $next) && !self::outOfFlowOnly($next))) {
            $this->lineAlignment->align($host, $state, null !== $next || !\in_array($box->display, ['inline', 'ruby'], true) || $state->root, false, false, null === $next && !$state->activeFloats && self::onlyLineOfRun($state) ? $box : null, [$next, $state->boxes[$childIndex + 2] ?? null, $next]);
            $state->contentHeight += $state->lineHeight;
            $state->inlineX = $state->lineHeight = 0.0;
            $state->indentFirst = false;
            $state->indentForced = false;
            // The text of the next line is an item of its own
            $state->partRun = null;
            if (isset($state->style['-renderer-line-context'])) {
                $state->style['-renderer-line-context'] = '1';
            }
        }
    }

    /** Like Chrome, an atomic inline as wide as nothing stays on the line that the box before it fills. */
    private function zeroWidthAtomic(BlockFlowHostInterface $host, BlockFlowState $state, Box $box): bool
    {
        return InlineFormatting::atomicInline($box) && !LayoutUnits::overflowsLine($host->inlineOuterWidth($box, $state->innerWidth, $this->units->font($box->style, $state->style)), 0.0);
    }

    /** Like Chrome, a positioned box, or the part of an inline box holding only such, stays on the line its source ends. */
    private static function outOfFlowOnly(Box $box): bool
    {
        if (null !== $box->topLayer || Box::isAbsolutelyPositioned($box->style)) {
            return true;
        }

        return 'inline' === $box->display && null === $box->text && !$box->node instanceof \Dom\Text && $box->children && array_all($box->children, self::outOfFlowOnly(...));
    }

    /** An inline box without content stays on the line that the one-line box before it ends, as in Chrome. */
    private function emptyInline(BlockFlowHostInterface $host, BlockFlowState $state, Box $previous, Fragment $fragment, Box $box): bool
    {
        return !LayoutUnits::overflows($fragment->bounds->height, $this->units->font($previous->style, $state->style)->lineHeight) && $this->contentlessBox($box);
    }

    /**
     * Whether a box without content is the first part of a decorated box cut at its lines, its start edges, after content
     * on its line, before the rest of the box on the next line.
     */
    private static function startEdgesAlone(BlockFlowState $state, int $index, Box $part): bool
    {
        return isset($part->style['-renderer-spaced-start'])
            && isset($state->boxes[$index + 1]->style['-renderer-wrap'])
            && !self::contentlessLine($state);
    }

    /**
     * Whether a box is an inline box in the flow without text or atomic inline in it: its edges are no break opportunity.
     *
     * Looked for once per box in a pass, not again for each inline box around it, as the line of each of them asks.
     */
    private function contentlessBox(Box $box): bool
    {
        return $this->placements->contentless($box, fn (): bool => $this->holdsNoContent($box));
    }

    private function holdsNoContent(Box $box): bool
    {
        if ('inline' !== $box->display || '' !== ($box->text ?? '') || null !== $box->image || null !== $box->replacedContent || '1' === ($box->style['-renderer-atomic-inline'] ?? null)) {
            return false;
        }
        // A <wbr> is a break opportunity, which the content on both sides of it does not join through
        if (null === $box->text && $box->node instanceof \Dom\Text && '' !== $box->node->data || self::outOfFlow($box) || InlineFormatting::wordBreak($box->node, $box->pseudoElement)) {
            return false;
        }
        foreach ($box->children as $child) {
            if (!$this->contentlessBox($child)) {
                return false;
            }
        }

        return true;
    }

    /** The in-flow box before an index past the inline boxes without content, on the same line of the source. */
    private function contentBefore(BlockFlowState $state, int $index): ?Box
    {
        $state->contentBefore ??= new \WeakMap();
        $passed = [];
        $found = false;
        while (--$index >= 0) {
            $previous = $state->boxes[$index];
            if ('line-break' === $previous->display) {
                break;
            }
            if (self::outOfFlow($previous)) {
                continue;
            }
            if (!$this->contentlessBox($previous)) {
                $found = $previous;
                break;
            }
            // The boxes without content in a row share the box before them
            if (isset($state->contentBefore[$previous])) {
                $found = $state->contentBefore[$previous];
                break;
            }
            $passed[] = $previous;
        }
        foreach ($passed as $box) {
            $state->contentBefore[$box] = $found;
        }

        return $found ?: null;
    }

    /**
     * @param array<string, mixed>|null $blockMargin
     */
    private function addBlock(BlockFlowState $state, Box $child, Fragment $fragment, ?array $blockMargin, bool $hasClearance, float $bottom): void
    {
        $state->children[] = $fragment;
        // Like Chrome, the ruby annotations after a block may rise into the margins after it and the space under its
        // content, unless it collapses through
        if (null === $blockMargin || !$blockMargin['through']) {
            $state->annotationSpace = (float) ($fragment->style['-renderer-annotation-space'] ?? 0.0);
            $state->annotationEnd = $state->innerY + $bottom;
        } elseif (null !== $state->annotationSpace) {
            $state->annotationSpace = min($state->annotationSpace, 0.0);
        }
        if ($fragment->bounds->height > 0.0) {
            $state->indentFirst = false;
            $state->indentForced = false;
        }
        $state->quirkyStart = $state->quirkyStart && null !== $blockMargin && $blockMargin['through'];
        $childFont = $this->units->font($child->style, $state->style);
        $childMargin = $blockMargin['margin'] ?? $this->units->edges($child->style, 'margin', $state->innerWidth, $childFont);
        if (null === $blockMargin) {
            $state->bottomMarginSeparated = $state->lastMarginCollapsed = false;
            $state->pendingMargin = null;
            $state->contentHeight = $bottom + $childMargin[2];

            return;
        }
        // Like Chrome, the margins after an empty box with clearance collapse as from the top of its top margin, with its own
        // and the margins after it, which an empty box that clears restarts again, with clearance or not
        // Only those margins stay out of the parent's: the bottom margin of a box with content collapses as without clearance
        if ($restarts = $blockMargin['through'] && ($hasClearance || 'none' !== ($child->style['clear'] ?? 'none') && null !== $state->pendingMargin && $state->pendingMargin === $state->clearedStrut)) {
            $state->bottomMarginSeparated = true;
        } elseif (!$blockMargin['through']) {
            $state->bottomMarginSeparated = false;
        }
        $state->lastMarginCollapsed = isset($state->marginInfo['last'][spl_object_id($child)]);
        // The restarted margins are a copy that no margin of a box, such as a shared one of no length, can pass for: they stay
        // the pending ones until a box that the margins do not collapse through replaces them
        if ($restarts) {
            $state->marginBase = $bottom - $blockMargin['clearance-top']->value();
            $state->pendingMargin = $state->clearedStrut = clone $blockMargin['top'];
        } elseif ($blockMargin['through'] && !$hasClearance && null !== $state->pendingMargin && $state->pendingMargin === $state->clearedStrut) {
            $state->pendingMargin = $state->clearedStrut = clone $state->pendingMargin->merge($blockMargin['top']);
        } elseif ($blockMargin['through'] && !$hasClearance) {
            $state->pendingMargin = null === $state->pendingMargin ? $blockMargin['top'] : $state->pendingMargin->merge($blockMargin['top']);
        } else {
            $state->marginBase = $bottom;
            $state->pendingMargin = $hasClearance ? $blockMargin['clearance-bottom'] : $blockMargin['bottom'];
        }
        if (!$state->firstMarginSeparated && !$restarts && isset($state->marginInfo['first'][spl_object_id($child)]) && $blockMargin['through']) {
            $state->pendingMargin = null;
            $state->contentHeight = 0.0;
        } else {
            $state->contentHeight = $state->marginBase + ($state->lastMarginCollapsed ? 0.0 : $state->pendingMargin->value());
        }
    }

    /**
     * Like Chrome, an outside marker goes on the baseline of the first line after it, in the boxes without lines it
     * passes too, and the content from that line goes down for a marker that would rise above the item. The marker then
     * overflows below the line, which gives the item no height of its own.
     */
    private function alignOutsideMarker(BlockFlowHostInterface $host, BlockFlowState $state): void
    {
        $marker = $state->children[$state->markerIndex];
        if (null !== $line = self::markerLine($state, $marker, $state->children[$state->markerContentIndex])) {
            $marker = $this->markerAtFirstLine($host, $state, $marker, $line);
        }
        // The empty inline boxes of the line it keeps have its baseline
        if (null === $first = LineMetrics::firstChildBaseline($state->children, !$state->markerLine, false, $state->markerContentIndex)) {
            $state->children[$state->markerIndex] = $marker;

            return;
        }
        [$index, $baseline] = $first;
        if (null === $line) {
            $marker = $host->translate($marker, 0.0, $baseline - LineMetrics::inlineBaselineOffset($marker) - $marker->bounds->y);
        }
        $state->markerHeight = 0.0;
        if (($shift = $state->innerY - $marker->bounds->y) > 0.0) {
            // Like Chrome, the floats before the content of the line it keeps go down with that content, as alone
            if ($state->markerLine) {
                $this->showOnMarkerLine($host, $state, $shift, $state->markerContentIndex);
            }
            $marker = $host->translate($marker, 0.0, $shift);
            $top = $state->children[$index]->bounds->y;
            // A line takes the static positions on it, before its content too, and a block only those after it
            $line = str_starts_with($state->children[$index]->style['display'] ?? 'inline', 'inline');
            for ($count = \count($state->children); $index < $count; ++$index) {
                $state->children[$index] = $host->translate($state->children[$index], 0.0, $shift);
            }
            foreach ($state->positioned as $key => $positioned) {
                if (\is_array($positioned) && ($line ? $positioned[1]->y >= $top : $positioned[1]->y > $top)) {
                    $positioned[1] = new Rect($positioned[1]->x, $positioned[1]->y + $shift, 0.0, 0.0);
                    $state->positioned[$key] = $positioned;
                }
            }
            $state->contentHeight += $shift;
            $state->ownFloatBottom += $state->ownFloatBottom > $top ? $shift : 0.0;
        }
        $state->children[$state->markerIndex] = $marker;
    }

    /**
     * Like Chrome, an outside marker alone makes a line of the item, with its strut: the marker goes on its baseline, and
     * the line down for a marker that reaches higher than the strut.
     */
    private function alignLoneMarker(BlockFlowHostInterface $host, BlockFlowState $state): void
    {
        $marker = $state->children[$state->markerIndex];
        $strutAscent = $this->lineMetrics->lineStrut($state->font)[0];
        $markerAscent = LineMetrics::inlineBaselineOffset($marker);
        if ($strutAscent > $markerAscent) {
            $state->children[$state->markerIndex] = $host->translate($marker, 0.0, $strutAscent - $markerAscent);
        }
        $state->markerHeight = $marker->bounds->y - $state->innerY + max($strutAscent, $markerAscent) + $state->font->lineHeight - $strutAscent;
        // Like Chrome, an item that holds only floats and boxes out of the flow holds them on the line of its marker
        if (self::outOfFlowAlone($state)) {
            $this->showOnMarkerLine($host, $state, $markerAscent - $strutAscent, \count($state->children));
            foreach ($markerAscent > $strutAscent ? $state->positioned : [] as $key => $positioned) {
                if (\is_array($positioned)) {
                    $positioned[1] = new Rect($positioned[1]->x, $positioned[1]->y + $markerAscent - $strutAscent, 0.0, 0.0);
                    $state->positioned[$key] = $positioned;
                }
            }
        }
    }

    /**
     * Shows the floats of the only line of an item, before an index, as far down as a marker that reaches higher than the
     * line moves it: like Chrome, they keep their room where they were placed.
     */
    private function showOnMarkerLine(BlockFlowHostInterface $host, BlockFlowState $state, float $dy, int $before): void
    {
        for ($index = 0; $dy > 0.0 && $index < $before; ++$index) {
            if ($index !== $state->markerIndex && 'none' !== ($state->children[$index]->style['float'] ?? 'none')) {
                $state->children[$index] = $host->translate($state->children[$index], 0.0, $dy);
            }
        }
    }

    private function markerAtFirstLine(BlockFlowHostInterface $host, BlockFlowState $state, Fragment $marker, Fragment $line): Fragment
    {
        [$markerLeft, $markerRoom] = FlowGeometry::interval($state->activeFloats, $state->innerX, $line->bounds->y, $state->innerWidth, $line->bounds->height, true);
        $gap = (float) ($marker->style['-renderer-marker-gap'] ?? 0.0);
        $markerX = 'rtl' === ($state->style['direction'] ?? 'ltr') ? $markerLeft + $markerRoom + $gap : $markerLeft - $marker->bounds->width - $gap;
        $markerY = $line->bounds->y + ((float) ($line->style['-renderer-baseline'] ?? $line->bounds->height) - LineMetrics::inlineBaselineOffset($marker));
        $dx = $markerX - $marker->bounds->x;
        $dy = $markerY - $marker->bounds->y;

        return 0.0 !== $dx || 0.0 !== $dy ? $host->translate($marker, $dx, $dy) : $marker;
    }

    /**
     * A float too wide for the room beside the floats before it in its smallest device form: its margin box takes the
     * whole units of its unconstrained size, its content keeps the width it needs, and a margin that faces the floats
     * at least twice as wide as their gap takes that gap in.
     *
     * @param array{float, float, float, float} $padding
     * @param array{float, float, float, float} $borders
     * @param array{float, float, float, float} $margin
     *
     * @return array{Fragment, array{float, float, float, float}, float}|false The fragment, its margins and the gap it takes in
     */
    private function compactFloat(BlockFlowHostInterface $host, Box $child, Box $floatBox, string $float, FontStyle $font, array $padding, array $borders, Fragment $fragment, array $margin, float $gap, float $base, float $availableHeight, bool $indefiniteHeight, array $inherited): array|false
    {
        [$width, $used] = $this->units->floatMarginBox($floatBox->style, $base, $font, $fragment->bounds->width, $margin, $float);
        if ($width < $fragment->bounds->width) {
            $width = min($fragment->bounds->width, max($width, $host->minimumWidth($child, $font) + $padding[1] + $padding[3] + $borders[1] + $borders[3]));
        }
        $facing = 'left' === $float ? 3 : 1;
        $absorbed = $gap > 0 && $used[$facing] >= 2 * $gap ? $gap : 0.0;
        if ($width >= $fragment->bounds->width && $used === $margin && 0.0 === $absorbed) {
            return false;
        }
        if ($width < $fragment->bounds->width) {
            $fragment = $host->place($floatBox, $used[3] - $margin[3], 0.0, $base, $availableHeight, $inherited, $indefiniteHeight, $width, [], null);
        } elseif ($used[3] !== $margin[3]) {
            $fragment = $host->translate($fragment, $used[3] - $margin[3], 0.0);
        }

        return [$fragment, $used, $absorbed];
    }

    /**
     * The first text of the first line of a list item that its outside marker follows: its first text, or the first
     * text of the inline elements or inline blocks it starts with when a float takes room from the marker or from that
     * line.
     */
    private static function markerLine(BlockFlowState $state, Fragment $marker, Fragment $content): ?Fragment
    {
        if (null !== $line = self::firstLineText($content, false)) {
            return $line;
        }
        if (!$state->activeFloats || null === $line = self::firstLineText($content, true)) {
            return null;
        }
        foreach ([$marker->bounds, $line->bounds] as $band) {
            if ([$state->innerX, $state->innerWidth] !== FlowGeometry::interval($state->activeFloats, $state->innerX, $band->y, $state->innerWidth, $band->height, true)) {
                return $line;
            }
        }

        return null;
    }

    private static function firstLineText(Fragment $content, bool $elements): ?Fragment
    {
        if ('normal' !== ($content->style['white-space'] ?? 'normal')) {
            return null;
        }
        if ($content->node instanceof \Dom\Text) {
            // Blocked float bands create empty placeholders before the first usable text line.
            foreach ($content->children as $line) {
                if (null !== $line->text && '' !== $line->text) {
                    return $line;
                }
            }

            return null;
        }
        // Like Chrome, an inline block on the baseline gives the line its first text too
        if (!$elements || !$content->node instanceof \Dom\Element || null !== $content->pseudoElement || !\in_array($content->style['display'] ?? 'inline', ['inline', 'inline-block'], true) || 'baseline' !== ($content->style['vertical-align'] ?? 'baseline')) {
            return null;
        }
        foreach ($content->children as $child) {
            if (null !== $line = self::firstLineText($child, true)) {
                return $line;
            }
            if (!$child->node instanceof \Dom\Text && !\in_array($child->style['display'] ?? 'inline', ['inline', 'none'], true)) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed>|null $initial
     */
    private function placeFloat(BlockFlowHostInterface $host, BlockFlowState $state, Box $child, ?array $initial, string $float, FontStyle $font, float $availableHeight, bool $indefiniteHeight, bool $inLine): void
    {
        $floatStyle = $child->style;
        $floatFont = $this->units->font($floatStyle, $state->style);
        $floatPadding = $host->padding($child, $floatStyle, $state->innerWidth, $floatFont);
        $floatBorders = $host->outerBorders($child, $floatStyle, $state->innerWidth, $floatFont);
        $margin = $this->units->edges($child->style, 'margin', $state->innerWidth, $floatFont);
        $floatChrome = $floatPadding[1] + $floatPadding[3] + $floatBorders[1] + $floatBorders[3];
        $floatWidth = null;
        if (null !== $initial) {
            $floatWidth = $initial['width'] + $floatChrome;
        } elseif (isset($floatStyle['aspect-ratio']) && null !== $ratioWidth = $host->autoAspectRatioWidth($child, $floatStyle, $floatFont, $state->innerWidth)) {
            // A float of a height takes its width from its aspect ratio
            $floatWidth = $ratioWidth + (LayoutUnits::includesChrome($floatStyle, 'width') ? 0.0 : $floatChrome);
        } elseif ('auto' === strtolower(trim($floatStyle['width'] ?? 'auto')) && !LayoutUnits::stretchedImage($child, $floatStyle)) {
            // Like Chrome, a float shrinks to fit the room its margins leave, but never below its min-content width
            $preferred = $host->intrinsicWidth($child, $floatFont) + $floatChrome;
            $floatWidth = min(max(0.0, $state->innerWidth - $margin[1] - $margin[3]), $preferred);
            if (LayoutUnits::overflows($preferred, $floatWidth)) {
                $floatWidth = min($preferred, max($floatWidth, $host->minimumWidth($child, $floatFont) + $floatChrome));
            }
        }
        $floatBox = $host->copiedBox($child, $child->with($floatStyle));
        $fragment = $host->place($floatBox, 0.0, 0.0, $state->innerWidth, $availableHeight, $state->style, $indefiniteHeight, $floatWidth, [], null !== $initial ? $initial['height'] + $floatPadding[0] + $floatPadding[2] + $floatBorders[0] + $floatBorders[2] : null);
        $outerWidth = max(0.0, $fragment->bounds->width + $margin[1] + $margin[3]);
        // A float below the last collapsed-through margin sits below that margin, which the flow height leaves out
        $flowTop = $state->lastMarginCollapsed && null !== $state->pendingMargin ? $state->marginBase + $state->pendingMargin->value() : $state->contentHeight;
        $top = max($state->innerY + $flowTop, $state->lastFloatTop);
        // Like Chrome, a float that a multi-column box pushes to its next column starts that column, below the line it is on
        $pushed = null === $initial ? $this->placements->pushedFloat($child) : null;
        if (null !== $pushed && !$inLine) {
            $top += $pushed;
        }
        $gap = FlowGeometry::floatGap($floatBox, $floatFont, $this->layoutMetrics);
        $clear = $floatStyle['clear'] ?? 'none';
        // Like Chrome, a float too wide for the rest of its line goes below it, unless only empty inline boxes of no width are on
        // it; so does a float that clears a float beside the line, and any float after one that went below. It is placed once
        // the line is laid out, below all of it
        $onLine = $inLine && null === $initial && ($state->inlineX > $state->inlineStart || !self::contentlessLine($state));
        // The spaces ending the line hang past it, so they leave the float room
        $below = $onLine && ($state->deferredFloats || FlowGeometry::clear($state->activeFloats, $top, $clear) > $top || $outerWidth + $gap + $state->innerX + $state->inlineX - $state->inlineStart - $this->trailingSpace($state) > $state->flowLineWidth);
        if (null !== $pushed && $inLine || $below) {
            $state->children[] = $fragment;
            $key = array_key_last($state->children);
            // one pushed moves from where it would be, on the line or below it
            $pushedTop = null === $pushed || $below ? -\INF : $top + $pushed;
            $pushedBelow = $below ? $pushed ?? 0.0 : 0.0;
            $state->deferredFloats[] = function (float $lineBottom) use ($host, $state, $child, $float, $font, $availableHeight, $indefiniteHeight, $floatBox, $floatFont, $floatPadding, $floatBorders, $floatStyle, $fragment, $margin, $gap, $outerWidth, $clear, $key, $pushedTop, $pushedBelow): void {
                $top = FlowGeometry::clear($state->activeFloats, max($lineBottom, $state->lastFloatTop, $pushedTop), $clear) + $pushedBelow;
                $this->positionFloat($host, $state, $child, null, $float, $font, $availableHeight, $indefiniteHeight, false, $floatBox, $floatFont, $floatPadding, $floatBorders, $floatStyle, $fragment, $margin, $gap, $outerWidth, $top, $key);
            };

            return;
        }
        $top = FlowGeometry::clear($state->activeFloats, $top, $clear);
        $this->positionFloat($host, $state, $child, $initial, $float, $font, $availableHeight, $indefiniteHeight, $inLine, $floatBox, $floatFont, $floatPadding, $floatBorders, $floatStyle, $fragment, $margin, $gap, $outerWidth, $top, null);
    }

    /**
     * The width of the collapsible spaces that end the text the line has got to.
     */
    private function trailingSpace(BlockFlowState $state): float
    {
        $fragment = $state->inlineGroup ? $state->children[end($state->inlineGroup)] : null;
        // A text laid out in runs holds them, and an inline box the text it ends with
        while (null !== $fragment && null === $fragment->text && $fragment->children && (!$fragment->node instanceof \Dom\Element || 'inline' === ($fragment->style['display'] ?? 'inline'))) {
            $children = $fragment->children;
            $fragment = $children[array_key_last($children)];
        }
        if (null === $fragment?->text || !str_ends_with($fragment->text, ' ') || \in_array($fragment->style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true)) {
            return 0.0;
        }

        return max(0.0, $fragment->bounds->width - $this->units->measureText(rtrim($fragment->text, ' '), $this->units->font($fragment->style, []))->width);
    }

    /**
     * Places a float at the first position from the given top where it fits beside the floats before it.
     *
     * @param array{float, float, float, float} $floatPadding
     * @param array{float, float, float, float} $floatBorders
     * @param array{float, float, float, float} $margin
     * @param int|null                          $key          The key of the child the float replaces, or null to add it
     */
    private function positionFloat(BlockFlowHostInterface $host, BlockFlowState $state, Box $child, ?array $initial, string $float, FontStyle $font, float $availableHeight, bool $indefiniteHeight, bool $inLine, Box $floatBox, FontStyle $floatFont, array $floatPadding, array $floatBorders, array $floatStyle, Fragment $fragment, array $margin, float $gap, float $outerWidth, float $top, ?int $key): void
    {
        $compact = null;
        while (true) {
            [$left, $room] = FlowGeometry::interval($state->activeFloats, $state->innerX, $top, $state->innerWidth, max($font->lineHeight, $fragment->bounds->height));
            $next = FlowGeometry::nextEnd($state->activeFloats, $top);
            if ($outerWidth <= $room || null === $next) {
                break;
            }
            if (null === $initial && null !== $this->layoutMetrics && false !== ($compact ??= $this->compactFloat($host, $child, $floatBox, $float, $floatFont, $floatPadding, $floatBorders, $fragment, $margin, $gap, $state->innerWidth, $availableHeight, $indefiniteHeight, $state->style))) {
                // Device lengths constrained one by one can add up to more than the specified sizes that fit beside floats
                [$compactLeft, $compactRoom] = FlowGeometry::interval($state->activeFloats, $state->innerX, $top, $state->innerWidth, max($font->lineHeight, $compact[0]->bounds->height));
                $absorbed = $compact[2] * ('left' === $float ? (int) ($compactLeft > $state->innerX) : (int) ($compactLeft + $compactRoom < $state->innerX + $state->innerWidth));
                if ($compact[0]->bounds->width + $compact[1][1] + $compact[1][3] - $absorbed <= $compactRoom) {
                    [$fragment, $margin] = $compact;
                    $outerWidth = max(0.0, $fragment->bounds->width + $margin[1] + $margin[3]);
                    $left = $compactLeft - ('left' === $float ? $absorbed : 0.0);
                    $room = $compactRoom + $absorbed;
                    break;
                }
            }
            ++$this->budget->floatSteps;
            $top = $next;
        }
        $left = 'left' === $float ? $left : $left + $room - $outerWidth;
        [$extent, $shorter, $resumes] = null === $initial ? $this->placements->floatLengths($child) : [0.0, 0.0, []];
        if (0.0 !== $extent) {
            $fragment = $fragment->with(bounds: new Rect($fragment->bounds->x, $fragment->bounds->y, $fragment->bounds->width, max(0.0, $fragment->bounds->height + $extent)));
        }
        $fragment = $host->translate($fragment, $left, $top + (null !== $initial ? $initial['offset'] - $floatPadding[0] - $floatBorders[0] : 0.0));
        if (null === $key) {
            $state->children[] = $fragment;
        } else {
            $state->children[$key] = $fragment;
        }
        if (null !== $initial && $initial['align']) {
            $state->initialIndices[] = array_key_last($state->children);
        }
        $outer = new Rect($left, $top, $outerWidth, max(0.0, $fragment->bounds->height + (null !== $initial ? $fragment->bounds->y - $top : $margin[0]) + $margin[2], $initial['exclusion'] ?? 0.0));
        $exclusion = $gap > 0 || $shorter < 0 ? new Rect($outer->x - ('right' === $float ? $gap : 0.0), $outer->y, $outer->width + $gap, max(0.0, $outer->height + $shorter)) : $outer;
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
        array_push($state->activeFloats, ...self::resumedExclusions($state, $entry, $resumes));
        if ($inLine) {
            [$left, $state->flowLineWidth] = FlowGeometry::interval($state->activeFloats, $state->innerX, $state->innerY + $state->contentHeight, $state->innerWidth, max($font->lineHeight, $state->lineHeight), true);
            // The line keeps its indent
            if (null !== $state->indent) {
                [$left, $state->flowLineWidth] = FlowGeometry::indentInterval($left, $state->flowLineWidth, self::lineIndent($state), $state->style['direction'] ?? 'ltr');
            }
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

    /**
     * The exclusion of a float that a multi-column box breaks, from each place where it goes on in a next column: like Chrome,
     * which places what goes on there against the side of the containing block, past what goes on there before it, so the
     * lines beside it get the room that the floats ending in a column before leave.
     *
     * @param array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float} $entry
     * @param list<float>                                                                                                                                      $resumes How far below the start of its margin box it goes on in each next column
     *
     * @return non-empty-list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}>
     */
    private static function resumedExclusions(BlockFlowState $state, array $entry, array $resumes): array
    {
        $bounds = $entry['bounds'];
        $bottom = $bounds->y + $bounds->height;
        if (isset($entry['shape']) || !$resumes = array_values(array_filter(\array_map(static fn (float $below): float => $bounds->y + $below, $resumes), static fn (float $at): bool => $at > $bounds->y + 1e-9 && $at < $bottom - 1e-9))) {
            return [$entry];
        }
        $entries = [];
        [$from, $x] = [$bounds->y, $bounds->x];
        foreach ([...$resumes, $bottom] as $to) {
            $entries[] = ['bounds' => new Rect($x, $from, $bounds->width, $to - $from)] + $entry;
            // the floats before it go on there before it, and it stays where it is when they leave it no room
            [$left, $room] = FlowGeometry::interval($state->activeFloats, $state->innerX, $to, $state->innerWidth, 1e-6);
            [$from, $x] = [$to, $room < $bounds->width - 1e-6 ? $x : ('left' === $entry['side'] ? $left : $left + $room - $bounds->width)];
        }

        return $entries;
    }

    private function inlineParagraphSource(Box $paragraph, array $style, FontStyle $font): ?array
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
            foreach (['padding', 'padding-left', 'padding-right', 'margin', 'margin-left', 'margin-right', 'border-width', 'border-left-width', 'border-right-width'] as $property) {
                if (!\in_array($values[$property] ?? '0', ['0', '0px'], true)) {
                    return null;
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
            $nested = \array_map(static fn (Fragment $child): Fragment => $replacements[spl_object_id($child)] ?? $child, $fragment->children);
            $values = $fragment->style;
            $run = $fragment->run;
            if (isset($mapped[spl_object_id($fragment)])) {
                [$from, $length] = $mapped[spl_object_id($fragment)];
                $values['direction'] = 'ltr';
                if (null !== $run) {
                    $carets = \array_map(static fn (int|float $position): float => $position - $positions[$from], \array_slice($positions, $from, $length + 1));
                    $run = new TextRun($run->start, $run->end, $run->selection, $run->sourceOffsets, $carets);
                }
            }
            if ($values !== $fragment->style || $nested !== $fragment->children || $run !== $fragment->run) {
                $replacements[spl_object_id($fragment)] = new Fragment(
                    $fragment->node,
                    $fragment->bounds,
                    $values,
                    $fragment->text,
                    $nested,
                    $fragment->image,
                    $fragment->transform,
                    $fragment->backgrounds,
                    $run,
                    $fragment->pseudoElement,
                    $fragment->topLayer,
                    $fragment->scroll,
                    $fragment->borderImage,
                    $fragment->anchor,
                    $fragment->content,
                    $fragment->surfaceBackground,
                    $fragment->outline,
                    $fragment->shadows,
                    $fragment->fieldset,
                    $fragment->clip,
                    $fragment->mask,
                    $fragment->paintOrder,
                );
            }
        }

        return \array_map(static fn (Fragment $child): Fragment => $replacements[spl_object_id($child)] ?? $child, $children);
    }

    /**
     * Whether the boxes on the line so far are all inline boxes without content: the line only grows until it is reset,
     * so the boxes already checked are not checked again.
     */
    private static function contentlessLine(BlockFlowState $state): bool
    {
        for ($count = \count($state->inlineGroup); !$state->lineHasContent && $state->contentlessBoxes < $count; ++$state->contentlessBoxes) {
            $state->lineHasContent = !self::contentless($state->children[$state->inlineGroup[$state->contentlessBoxes]]);
        }

        return !$state->lineHasContent;
    }

    private static function contentless(Fragment $fragment): bool
    {
        // A copy that lines moved holds what the fragment it copies holds, without building it
        if (null !== $source = LineTranslation::source($fragment)) {
            return self::contentless($source[0]);
        }
        $contentless = self::$contentlessFragments ??= new \WeakMap();

        // Like Chrome, the placeholder of a positioned box holds none either, whatever its display: the space after it
        // collapses at the start of a line
        return $contentless[$fragment] ??= null === $fragment->text && null === $fragment->image && null === $fragment->content && null === $fragment->pseudoElement && ('inline' === ($fragment->style['display'] ?? null) || Box::isAbsolutelyPositioned($fragment->style)) && array_all($fragment->children, self::contentless(...));
    }
}
