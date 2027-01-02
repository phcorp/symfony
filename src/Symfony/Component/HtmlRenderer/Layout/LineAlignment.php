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

use Symfony\Component\HtmlRenderer\Css\ComputedValues;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\RunContextTextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Text\TextRun;

/**
 * Aligns the inline fragments of a finished line box of a block flow.
 *
 * @internal
 */
final class LineAlignment
{
    /** The properties of the horizontal edges of an inline box */
    private const INLINE_CHROME = ['padding' => true, 'padding-left' => true, 'padding-right' => true, 'border-width' => true, 'border-style' => true, 'border-left-width' => true, 'border-left-style' => true, 'border-right-width' => true, 'border-right-style' => true];
    /**
     * The mark of a part that passes boxes aligned with the top or bottom of the line on to it, which parts join whatever:
     * how tall the tallest of each alignment is, all that the lines it is on need, so that none walks the part again
     */
    private const HOLDS_ALIGNED = ['-renderer-holds-aligned' => true, '-renderer-aligned-growth' => true];
    private const EDGES = ['margin', 'margin-left', 'margin-right', 'padding', 'padding-left', 'padding-right', 'border-width', 'border-left-width', 'border-right-width'];

    private bool $collectLines = false;
    private bool $quirks = false;
    /** Whether the document holds ruby, whose annotations may take the space under the last line of a block */
    public bool $annotations = false;
    private int $lineId = 0;
    /** @var \WeakMap<Fragment, string>|null */
    private ?\WeakMap $lineKeys = null;

    public function __construct(private readonly LayoutUnits $units, private readonly LineMetrics $lineMetrics, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly TextMeasurerInterface $textMeasurer, private readonly LayoutBudget $budget, private readonly PlacementMemo $placements = new PlacementMemo())
    {
    }

    /**
     * @param bool $quirks Whether the document is in quirks or limited-quirks mode
     */
    public function reset(bool $quirks = false, bool $annotations = false): void
    {
        $this->quirks = $quirks;
        $this->annotations = $annotations;
        $this->collectLines = false;
        $this->lineId = 0;
        $this->lineKeys = null;
    }

    public function collectsLines(): bool
    {
        return $this->collectLines;
    }

    /**
     * Makes the lines aligned from now on record their key, for lineKey().
     */
    public function collectLines(bool $collect): void
    {
        $this->collectLines = $collect;
    }

    public function lineKey(Fragment $fragment): ?string
    {
        return $this->lineKeys[$fragment] ?? null;
    }

    /**
     * Joins the parts of an inline box that touch on a line, which the words of a line not merged into one text, or the
     * pairs of a ruby box, leave apart, so that the box has one outline, shadow and client rect per line, as in browsers.
     *
     * @param list<Fragment> $children
     *
     * @return list<Fragment>
     */
    public function joinInlineParts(array $children): array
    {
        // Most children have none, so nothing is allocated until two parts adjoin
        $children = array_values($children);
        $first = null;
        for ($index = 1, $count = \count($children); $index < $count; ++$index) {
            if (self::adjoins($children[$index - 1], $children[$index])) {
                $first = $index - 1;
                break;
            }
        }
        if (null === $first) {
            return $children;
        }
        $joined = \array_slice($children, 0, $first);
        $group = [$children[$first]];
        foreach (\array_slice($children, $first + 1) as $child) {
            if (self::adjoins($group[array_key_last($group)], $child)) {
                $group[] = $child;
                continue;
            }
            $joined[] = $this->joined($group);
            $group = [$child];
        }
        $joined[] = $this->joined($group);

        return $joined;
    }

    /**
     * @param non-empty-list<Fragment> $group
     */
    private function joined(array $group): Fragment
    {
        $first = $group[0];
        if (!isset($group[1])) {
            return $first;
        }
        $left = min(\array_map(static fn (Fragment $part): float => $part->bounds->x, $group));
        $right = max(\array_map(static fn (Fragment $part): float => $part->bounds->x + $part->bounds->width, $group));
        // The parts of the inline boxes inside are next to each other now too; a part holding only a break gives none of its marks
        $part = (array_find($group, static fn (Fragment $part): bool => 0.0 !== $part->bounds->width) ?? $first)->with(bounds: new Rect($left, $first->bounds->y, $right - $left, $first->bounds->height), children: $this->joinInlineParts(array_merge(...\array_map(static fn (Fragment $part): array => $part->children, $group))));
        // and it passes on to its line the boxes that any of them passes on
        if (array_any($group, static fn (Fragment $member): bool => isset($member->style['-renderer-holds-aligned']))) {
            $part = $part->with(style: ['-renderer-holds-aligned' => self::heldMark(\array_map(self::heldHeights(...), $group))] + $part->style);
        }
        if (null !== ($lineKeys = $this->lineKeys) && null !== $key = $lineKeys[$first] ?? null) {
            $lineKeys[$part] = $key;
        }

        return $part;
    }

    /**
     * Whether two parts of the same inline box, with nothing of their own to place apart, touch on a line.
     */
    private static function adjoins(Fragment $previous, Fragment $part): bool
    {
        return $previous->node === $part->node && $part->node instanceof \Dom\Element && null === $part->text && null === $previous->text && $previous->pseudoElement === $part->pseudoElement
            && \in_array($part->style['display'] ?? null, ['inline', 'ruby'], true) && (($previous->style === $part->style || array_diff_key($previous->style, self::HOLDS_ALIGNED) === array_diff_key($part->style, self::HOLDS_ALIGNED)) && $previous->paintOrder === $part->paintOrder || self::breakPart($previous, $part) || self::breakPart($part, $previous)) && '1' !== ($part->style['-renderer-atomic-inline'] ?? null)
            && null === $part->image && null === $part->content && null === $part->scroll && null === $part->transform && null === $part->topLayer && null === $part->borderImage && null === $part->clip && null === $part->mask
            && null === $previous->image && null === $previous->content && null === $previous->scroll && null === $previous->transform && null === $previous->topLayer && null === $previous->borderImage && null === $previous->clip && null === $previous->mask
            && $previous->backgrounds == $part->backgrounds
            && abs($previous->bounds->y - $part->bounds->y) < 1e-6 && abs($previous->bounds->height - $part->bounds->height) < 1e-6
            && (abs($previous->bounds->x + $previous->bounds->width - $part->bounds->x) < 1e-6 || abs($part->bounds->x + $part->bounds->width - $previous->bounds->x) < 1e-6);
    }

    /**
     * Whether a part holds only the forced break of the box another part belongs to, as the part of a right-to-left box
     * does (see InlineFormatting::splitBlocks()): it differs from the other part only by the marks of the break it ends
     * with, and by its order among the parts.
     */
    private static function breakPart(Fragment $break, Fragment $part): bool
    {
        if (0.0 !== $break->bounds->width || !$break->children || array_any($break->children, static fn (Fragment $child): bool => 'line-break' !== ($child->style['display'] ?? null))) {
            return false;
        }
        $style = $break->style;
        unset($style['-renderer-line-crossed'], $style['-renderer-trailing-break']);

        return $style === $part->style;
    }

    /**
     * @param array{Box|null, Box|null, Box|null}|null $breakBoxes The boxes after the line a wrap ends: the first, the one after it when the first holds only the
     *                                                             collapsible spaces the line breaks at, and the one it breaks before otherwise
     */
    public function align(FormattingContextHostInterface $host, BlockFlowState $state, bool $trimEnd, bool $lastLine, bool $explicitBreak = false, ?Box $paragraph = null, ?array $breakBoxes = null): void
    {
        $indices = $state->inlineGroup;
        $state->strutless = false;
        if (!$indices) {
            $state->inlineMargins = $state->inlineSideMargins = [];
            $state->inlineOffsets = [];
            $state->floatLineShift = 0.0;

            return;
        }
        if ($state->inlineOffsets || 0.0 !== $state->floatLineShift) {
            $this->shiftFloatLine($host, $state);
        }
        // Where the items of the line are before it moves them, for the static positions it moves with them
        $placed = [];
        foreach ($state->staticAnchors ? $indices : [] as $index) {
            $placed[$index] = [$state->children[$index]->bounds->x, $state->children[$index]->bounds->x + $state->children[$index]->bounds->width];
        }
        $style = $state->style;
        $direction = $style['-renderer-line-direction'] ?? $style['direction'] ?? 'ltr';
        foreach ($indices as $index) {
            if (isset($state->children[$index]->style['-renderer-paragraph-direction'])) {
                $direction = $state->children[$index]->style['-renderer-paragraph-direction'];
                break;
            }
        }
        $align = self::textAlign($style, $lastLine);
        // The box of a forced break, which ends the line, goes where it ends, and makes nothing of the line
        $content = $indices;
        $break = 'line-break' === ($state->children[$indices[\count($indices) - 1]]->style['display'] ?? null) ? array_pop($content) : null;
        // Justification measures the words of the line apart; the lines inside an inline box are kerned in the line around it,
        // which can be all of it
        if ($this->textMeasurer instanceof RunContextTextMeasurerInterface && self::ownLines($state->box)) {
            if ('justify' !== $align && (isset($content[1]) || [] !== ($state->children[$content[0] ?? -1]->children ?? []))) {
                $this->kern($host, $state, $content);
            }
            // The first text of the next line may continue the run of the last one of this line across the wrap
            $state->kerningTail = $lastLine || $explicitBreak || null !== $break ? null : InlineKerning::lastText(\array_map(static fn (int $index): Fragment => $state->children[$index], $content));
        }
        $width = $state->flowLineWidth;
        $lineTop = $state->innerY + $state->contentHeight;
        $alignment = $trimEnd ? $this->trimLine($host, $state, !$lastLine && !$explicitBreak, $content, $break, $breakBoxes) : $indices;
        // The lines of an inline box are parts of the line around it, which decides whether it is empty; like Chrome, the
        // outside marker of an item makes a line of the only line after it
        $phantom = ('inline' !== $state->box->display || $state->holdsFloats || 'none' !== ($style['float'] ?? 'none') || Box::isAbsolutelyPositioned($style)) && !$state->markerLine;
        foreach ($phantom ? $content : [] as $index) {
            if (!$this->phantomInline($state->children[$index], $style, $width)) {
                $phantom = false;
                break;
            }
        }
        $font = $this->units->font($style, []);
        [$ascent, $descent, $metrics] = $this->lineMetrics->lineStrut($font);
        // Like browsers in quirks and limited-quirks modes, a line without text of its own has no strut, but for a line
        // with nothing else, in a list item or its marker: its inline boxes are as tall as their own text, or without text or
        // inline padding and borders, as what they hold. The line of such an inline box aligned with the top or bottom of the
        // line is part of that line, which has its strut when it has text, unless a forced break in that box gives it the
        // metrics of a text
        $quirky = !$this->keepsStrut($state->box) && !array_any($content, fn (int $index): bool => $this->ownText($state->children[$index], $width))
            && ('inline' === $state->box->display && !self::passesAligned($state->box->style, $state->box->display) && !$this->inlineChrome($state->box->style, $width) && !($state->box->node instanceof \Dom\Element && null !== $state->box->node->querySelector('br')) || array_any($content, fn (int $index): bool => $this->holdsAtomic($state->children[$index]) || $this->holdsText($state->children[$index], $width)));
        // Like Chrome, a line without a strut has no height until its items give it some, which a lowered item may give
        // above its baseline only
        $line = $quirky ? [-\INF, -\INF, 0.0] : [$ascent, $descent, 0.0];
        // Like Chrome, the boxes aligned with the top or bottom of a line of an inline box that is not are aligned with the
        // line around it, which the line of a block or of such an aligned box ends: they leave its line and baseline alone.
        // The lines of one laid out on several lines are lines of the block, which hold their own boxes so aligned. A line
        // that a wrap ends before nothing is the last
        $passesAligned = ($lastLine || null !== $breakBoxes && null === $breakBoxes[0]) && !$explicitBreak && 0.0 === $state->contentHeight && self::passesAligned($state->box->style, $state->box->display);
        $items = $struts = $aligned = $groups = $held = $heldHeights = $nothing = $baseLine = [];
        if (null !== $break) {
            $items[$break] = $this->lineMetrics->inlineVerticalMetrics($state->children[$break], $font, $metrics, $style);
        }
        foreach ($content as $index) {
            $fragment = $state->children[$index];
            $items[$index] = $this->lineMetrics->inlineVerticalMetrics($fragment, $font, $metrics, $style, $state->inlineMargins[$index] ?? [0.0, 0.0], $explicitBreak && $struts[$index] = $this->phantomInline($fragment, $style, $width));
            $topOrBottom = \in_array($items[$index][3], ['top', 'bottom'], true);
            if (null === $item = $this->quirkyItem($fragment, $items[$index], $width, null === $break ? null : $state->children[$break]->node)) {
                $nothing[$index] = true;
            } else {
                $items[$index] = $item;
            }
            if (isset($nothing[$index])) {
                // A box without anything of the line in it is no part of it, but for what it passes on
            } elseif (!$topOrBottom) {
                $line = LineMetrics::extendLineMetrics($line, $items[$index]);
            } elseif ($passesAligned) {
                $aligned[$index] = true;
            } else {
                self::group($groups, $fragment, $items[$index][3], $items[$index][0] + $items[$index][7], $items[$index][4] - $items[$index][0] + $items[$index][8]);
            }
            if (isset($fragment->style['-renderer-holds-aligned'])) {
                $aligned[$index] = true;
                if (!$passesAligned) {
                    self::groupHeld($groups, $fragment);
                }
            }
            $state->strutless = $state->strutless || $quirky && !$this->phantomInline($fragment, $style, $width);
        }
        $line = self::heldLine($line);
        if ($groups) {
            $baseLine = $line;
            $line = $this->alignedEdges($line, $groups, $content, $state->children, $items, $style, $width);
            foreach (self::groupItems($groups) as $item) {
                $line = LineMetrics::extendLineMetrics($line, $item);
            }
        }
        $ascent = LineMetrics::lineAscent($line);
        $state->lineHeight = $this->lineMetrics->lineBoxHeight($line);
        // A part of an inline box aligned with the top or bottom of the line keeps how much the boxes it aligns so made it
        // grow, and how tall the tallest of them is: the parts of the box on a line align them as one
        if ($groups || isset($state->style['-renderer-aligned-growth'])) {
            unset($state->style['-renderer-aligned-growth']);
            if ($groups && 'inline' === $state->box->display && !$passesAligned && \in_array($state->box->style['vertical-align'] ?? 'baseline', ['top', 'bottom'], true)) {
                $state->style['-renderer-aligned-growth'] = \sprintf('%.17H %.17H %.17H %d', $ascent - $baseLine[0], $state->lineHeight - $ascent - $baseLine[1], $line[2], ($line[3] ?? false) ? 1 : 0);
            }
        }
        // The lines of an inline box are spaced again in the line of its container, but those of a ruby box wrap its pairs
        $annotated = $state->annotated ??= 'ruby' === $state->box->display || self::ownLines($state->box) && $this->annotations && $this->placements->boxFact('ruby', $state->box, static fn (): bool => self::holdsRuby($state->box));
        // Annotations overhang the texts beside their ruby boxes through the inline boxes of the line, which its container lays out
        if ($annotated) {
            $this->overhangAnnotations($host, $state, $content, $indices);
        }
        // Where the line put its items: a relatively positioned one moved away from there
        $at = static fn (int $index): float => $state->children[$index]->bounds->x - InlineFormatting::relativeX($state->children[$index]);
        $left = $alignment ? min(\array_map($at, $alignment)) : $at($indices[0]);
        $right = $alignment ? max(\array_map(static fn (int $index): float => $at($index) + $state->children[$index]->bounds->width, $alignment)) : $left;
        // Like Chrome, the preserved spaces that hang at a wrap of a line of a block are past its end, which it aligns without them
        $hanging = $alignment && $trimEnd && !$lastLine && !$explicitBreak && self::ownLines($state->box) ? $this->hangingWidth($state, $alignment) : 0.0;
        if ('rtl' === $direction) {
            $left += $hanging;
        } else {
            $right -= $hanging;
        }
        // The line is aligned as the margin boxes of its items, like Chrome
        [$marginLeft, $marginRight] = [$left, $right];
        if ($alignment && $state->inlineSideMargins) {
            $marginLeft = min(\array_map(static fn (int $index): float => $at($index) - ($state->inlineSideMargins[$index][0] ?? 0.0), $alignment));
            $marginRight = max(\array_map(static fn (int $index): float => $at($index) + $state->children[$index]->bounds->width + ($state->inlineSideMargins[$index][1] ?? 0.0), $alignment));
        }
        // A lone fragment spaced its own words, unless it holds the parts merged for this line or was laid out unjustified
        if ('justify' === $align && (\count($alignment) > 1 || $alignment && ($state->mergedLine || self::laidOutUnjustified($state->children[$alignment[0]]))) && $width > $marginRight - $marginLeft) {
            $trailingMargin = $marginRight - $right;
            $right = $this->justify($host, $state, $width - $marginRight + $marginLeft);
            $marginRight = $right + $trailingMargin;
        }
        // Right to left, they hang past its left end, where its items start
        $offset = InlineAlignment::offset($width, $marginRight - $marginLeft, $align, $direction) - ('rtl' === $direction ? $hanging : 0.0);
        foreach ($indices as $index) {
            $fragment = $state->children[$index];
            [$baseline, $shift, $applied, $verticalAlign, , $marginTop, $marginBottom] = $items[$index];
            // Like Chrome, an empty box given the strut of a line its forced break ends is still as tall as its glyphs, and
            // starts below the top of that strut, and ends above its bottom, by as much as they are smaller
            $top = match ($verticalAlign) {
                'top' => $lineTop + $marginTop + $items[$index][7] - (($struts[$index] ?? false) && !$fragment->children && null === $fragment->text ? (float) ($fragment->style['-renderer-decoration-before'] ?? 0.0) : 0.0),
                'bottom' => $lineTop + ($state->lineHeight - $fragment->bounds->height - $marginBottom) - $items[$index][8] + (($struts[$index] ?? false) && !$fragment->children && null === $fragment->text ? (float) ($fragment->style['-renderer-decoration-after'] ?? 0.0) : 0.0),
                default => $lineTop + ($ascent - $baseline - $applied + $marginTop) - (($struts[$index] ?? false) && !$fragment->children && null === $fragment->text ? (float) ($fragment->style['-renderer-decoration-before'] ?? 0.0) : 0.0),
            };
            if (\in_array($verticalAlign, ['top', 'bottom'], true)) {
                [$fragmentAscent, $fragmentDescent] = [$baseline + $items[$index][7], $items[$index][4] - $baseline + $items[$index][8]];
                if ($passesAligned) {
                    // The line around keeps how far it reaches from its baseline, and its top from the edge of the line
                    $fragment = $fragment->with(style: array_replace($fragment->style, ['-renderer-aligned-extent' => \sprintf('%.17H %.17H %.17H', $fragmentAscent, $fragmentDescent, 'top' === $verticalAlign ? $top - $lineTop : $lineTop + $state->lineHeight - $top)]));
                    self::group($held, $fragment, $verticalAlign, $fragmentAscent, $fragmentDescent);
                } else {
                    $top += self::groupOffset($groups, $fragment, $verticalAlign, $fragmentAscent, $fragmentDescent);
                    $fragment = $this->alignOwn($host, $fragment, $groups, $fragmentAscent, $fragmentDescent);
                }
            }
            $top = $this->placedTop($fragment, $top);
            $dy = $top - $fragment->bounds->y;
            if (0.0 !== $offset || 0.0 !== $dy) {
                $fragment = 'inline' === $state->box->display ? $host->translateOnInlineLine($fragment, $offset, $dy) : $host->translate($fragment, $offset, $dy);
            }
            if (0.0 !== $shift) {
                // The line keeps its baseline where the shifted fragment's own baseline would be without its shift
                $fragment = $fragment->with(style: array_replace($fragment->style, ['-renderer-baseline-shift' => (string) $shift, '-renderer-baseline-applied' => \sprintf('%.17H', $applied)]));
            }
            if (\in_array($verticalAlign, ['top', 'bottom'], true)) {
                // A fragment aligned with the top or bottom of its line keeps where the baseline of the line is, which is
                // that of a block container whose last line it is
                $fragment = $fragment->with(style: array_replace($fragment->style, ['-renderer-line-baseline' => \sprintf('%.17H', $lineTop + $ascent - $top + (float) ($fragment->style['-renderer-relative-y'] ?? 0))]));
                if (!$passesAligned) {
                    $fragment = self::groupBounds($fragment, $groups, $baseline + $items[$index][7], $items[$index][4] - $baseline + $items[$index][8]);
                }
            }
            if (isset($aligned[$index]) && !$passesAligned) {
                $fragment = $this->heldArea($this->alignHeld($host, $fragment, $lineTop, $state->lineHeight, $groups, 0.0));
            } elseif ($passesAligned && isset($fragment->style['-renderer-holds-aligned'])) {
                $heldHeights[] = self::heldHeights($fragment);
            }
            $state->children[$index] = $fragment;
        }
        if ($aligned && $passesAligned) {
            foreach ($held as [$verticalAlign, $groupAscent, $groupDescent]) {
                $heldHeights[] = 'top' === $verticalAlign ? [$groupAscent + $groupDescent, -1.0] : [-1.0, $groupAscent + $groupDescent];
            }
            $state->style['-renderer-holds-aligned'] = self::heldMark($heldHeights);
        }
        // A forced break lifted out of the inline boxes around it sits on the baseline of the last part of its parent, and
        // moves with the relatively positioned boxes around that part
        if (null !== $break && null !== $part = $this->parentPart($state, $content, $state->children[$break], $dx, $dy)) {
            $fragment = $state->children[$break];
            $top = $fragment->bounds->y + $dy;
            if ('baseline' === ($fragment->style['vertical-align'] ?? 'baseline')) {
                $top = $part->bounds->y + LineMetrics::inlineBaselineOffset($part) - (float) $fragment->style['-renderer-baseline'];
                $top = null === $this->layoutMetrics ? $top : $this->layoutMetrics->constrainLength($top, 'inline-baseline-position', true);
            }
            // The offsets are kept as those of a relatively positioned box, which the visual order of the line keeps
            $breakStyle = 0.0 === $dx && 0.0 === $dy ? null : array_replace($fragment->style, ['-renderer-relative-x' => (string) $dx, '-renderer-relative-y' => (string) $dy]);
            $state->children[$break] = $fragment->with(bounds: new Rect($fragment->bounds->x + $dx, $top, 0.0, $fragment->bounds->height), style: $breakStyle);
        } elseif (null !== $break && $quirky) {
            // Like Chrome, a forced break gives no strut to a line without one, and sits on its baseline with no height
            $fragment = $state->children[$break];
            $top = $lineTop + $ascent;
            $top = null === $this->layoutMetrics ? $top : $this->layoutMetrics->constrainLength($top, 'inline-baseline-position', true);
            $state->children[$break] = $fragment->with(new Rect($fragment->bounds->x, $top, 0.0, 0.0), array_diff_key($fragment->style, ['-renderer-text-hit-top' => true, '-renderer-text-hit-height' => true]));
        }
        // Like Chrome, annotations may take the room over and under the em boxes of the texts of the line
        [$over, $under] = $this->annotations ? $this->emExtent(\array_map(static fn (int $index): Fragment => $state->children[$index], $indices), $style) ?? [$metrics->ascent, $metrics->descent] : [$metrics->ascent, $metrics->descent];
        $annotationShift = 0.0;
        if ($annotated) {
            // and the content of the line takes in the boxes aligned with its top or bottom
            $reach = ['top' => 0.0, 'bottom' => 0.0];
            foreach ($groups as [$verticalAlign, $groupAscent, $groupDescent]) {
                $reach[$verticalAlign] = max($reach[$verticalAlign], $groupAscent + $groupDescent);
            }
            $contentTop = $lineTop + $ascent - $over;
            $contentBottom = $lineTop + $ascent + $under;
            $annotationShift = $this->makeRoomForAnnotations($host, $state, $indices, $lineTop, $reach['bottom'] > 0 ? min($contentTop, $lineTop + $state->lineHeight - $reach['bottom']) : $contentTop, max($contentBottom, $lineTop + $reach['top']));
        } elseif ($this->annotations) {
            // and the annotations after it the space under its content
            $state->annotationSpace = max(0.0, $state->lineHeight - $ascent - $under);
            $state->annotationEnd = $lineTop + $state->lineHeight;
        }
        // The initial letters of the line go down with it
        foreach (0.0 === $annotationShift ? [] : $state->initialIndices as $index) {
            $state->children[$index] = $host->translate($state->children[$index], 0.0, $annotationShift);
        }
        $state->initialIndices = [];
        // An otherwise empty line has no flow height; retain its source fragments and painting.
        $staticTop = $lineTop;
        if ($phantom && !$explicitBreak) {
            $state->lineHeight = 0.0;
            // Like Chrome, its boxes have no height either, and sit below the margin before them
            $top = $staticTop = null !== $state->pendingMargin ? max($lineTop, $state->innerY + $state->marginBase + $state->pendingMargin->value()) : $lineTop;
            // the boxes aligned with its top or bottom where a strut gives it a baseline
            $extent = $this->keepsStrut($state->box) ? $this->emptyLineExtent($indices, $state->children, $font) : null;
            foreach ($indices as $index) {
                $state->children[$index] = $this->flattened($host, $state->children[$index], $top, $top, 0.0, $extent);
            }
        }
        // Like Chrome, the positioned boxes in the inline boxes of the line of a block have their static positions on it,
        // wherever it aligns those boxes; the lines of an inline box are only parts of such lines
        if ('inline' !== $state->box->display || $state->lineStatics) {
            $host->moveHeldStaticPositions($state, $indices, $staticTop, fn (Fragment $fragment, array $inherited): bool => !$this->phantomInline($fragment, $inherited, $width), !$lastLine && !$explicitBreak);
        }
        // The lines of an inline box are put in visual order with the line around them, but for a marker, out of it
        // and the bidi algorithm may put others in the places of these
        $logical = [];
        foreach ($placed ? $indices : [] as $index) {
            $logical[$index] = $state->children[$index];
        }
        if ((!\in_array($state->box->display, ['inline', 'ruby'], true) || 'marker' === $state->box->pseudoElement) && !($state->mergesParts ??= InlineFormatting::keepsSourceOrder($state->box, $style['direction'] ?? 'ltr'))) {
            $indices = $this->bidiOrder($host, $state, $direction, $width, $marginRight - $marginLeft, $align, $content, $lineTop);
            // Like Chrome, a forced break ends the paragraph of the algorithm
            if ($explicitBreak) {
                $state->bidiContext = [];
            }
        }
        if ($this->collectLines) {
            $this->recordLineKeys($state, $indices, \sprintf('%.17H', $lineTop + $ascent).'#'.++$this->lineId);
        }
        if ($placed) {
            $this->moveStaticPositions($state, $placed, $content, $lineTop, $direction, $logical, $indices);
        }
        $state->inlineGroup = [];
        $state->contentlessBoxes = 0;
        $state->lineHasContent = false;
        $state->inlineMargins = $state->inlineSideMargins = [];
        $state->mergedLine = false;
        // The floats that went below the line take its bottom, now that all of it is laid out
        if ($state->deferredFloats) {
            $floats = $state->deferredFloats;
            $state->deferredFloats = [];
            foreach ($floats as $place) {
                $place($lineTop + $state->lineHeight);
            }
        }
    }

    /**
     * Like Chrome, the static position of a positioned box in a line is that of a neutral character there: it goes where
     * the content after it in the line starts, or at the end of the line, where the content before it ends once the spaces
     * it ends with are trimmed, in the direction it takes from them, or from the paragraph when they disagree. Right to
     * left, the box ends there.
     *
     * @param array<int, array{float, float}> $placed  Where the items of the line were before it was aligned, by index
     * @param list<int>                       $content The items of the line, without the forced break that ends it
     * @param array<int, Fragment>            $logical The items of the line before the bidi algorithm ordered them, by index
     * @param list<int>                       $visual  The items of the line in visual order
     */
    private function moveStaticPositions(BlockFlowState $state, array $placed, array $content, float $lineTop, string $direction, array $logical, array $visual): void
    {
        // The line around the lines of an inline box puts them in visual order, and its positioned boxes with them (see
        // InlineBidi): here they keep their place in the content laid out from the left
        $ordered = !self::orderedAround($state->box);
        $rtl = $ordered && 'rtl' === $direction;
        // Where an item went: the part of it, when the algorithm cut it, its content starts or ends with
        $placedItem = static function (int $index, bool $right) use ($state, $logical, $visual): Fragment {
            $item = $logical[$index];
            if ($state->children[$index]->node === $item->node && $state->children[$index]->pseudoElement === $item->pseudoElement) {
                return $state->children[$index];
            }
            $found = null;
            foreach ($visual as $at) {
                $part = $state->children[$at];
                if ($part->node === $item->node && $part->pseudoElement === $item->pseudoElement && (null === $found || ($right ? $part->bounds->x + $part->bounds->width > $found->bounds->x + $found->bounds->width : $part->bounds->x < $found->bounds->x))) {
                    $found = $part;
                }
            }

            return $found ?? $state->children[$index];
        };
        foreach ($state->staticAnchors as $positioned => [$anchor, $inLine]) {
            [$child, $point] = $state->positioned[$positioned];
            if (!$inLine && $point->y !== $lineTop) {
                // A line without it went before
                $this->alignStaticPosition($state, $positioned);
                continue;
            }
            if (null === [$next, $previous] = self::staticNeighbours($anchor, $inLine, $content, array_keys($placed))) {
                // It goes on a line to come
                continue;
            }
            unset($state->staticAnchors[$positioned]);
            $nextRtl = null === $next || !$ordered ? $rtl : self::runsRightToLeft($placedItem($next, false), false) ?? $rtl;
            $previousRtl = null === $previous || !$ordered ? $rtl : self::runsRightToLeft($placedItem($previous, false), true) ?? $rtl;
            $end = $nextRtl === $previousRtl ? $nextRtl : $rtl;
            // Left to right, it keeps how far it was from the edge it goes with, which the margins of that content may set; at
            // the start of the line, the start of the line the floats and the indent leave that content
            [$index, $start] = null !== $next && ($end === $nextRtl || null === $previous) ? [$next, true] : [$previous, false];
            $bounds = $placedItem($index, $start === $end)->bounds;
            $x = match (true) {
                $end => $start ? $bounds->x + $bounds->width : $bounds->x,
                $start => $bounds->x - ($inLine ? $placed[$index][0] - $point->x : $state->inlineSideMargins[$index][0] ?? 0.0),
                default => $point->x + $bounds->x + $bounds->width - $placed[$index][1],
            };
            $state->positioned[$positioned] = [$child, new Rect($x, $point->y, 0.0, 0.0), $end];
        }
    }

    /**
     * The items of a line after and before the static position of a positioned box, or null when it goes on a line to come.
     * A forced break after it ends the paragraph of the algorithm there.
     *
     * @param list<int> $content The items of the line, without the forced break that ends it
     * @param list<int> $items   The items of the line
     *
     * @return array{int|null, int|null}|null
     */
    private static function staticNeighbours(int $anchor, bool $inLine, array $content, array $items): ?array
    {
        $next = $previous = null;
        foreach ($content as $index) {
            if ($index >= $anchor) {
                $next = min($next ?? $index, $index);
            } elseif ($inLine) {
                $previous = max($previous ?? $index, $index);
            }
        }
        if (null === $next && null === $previous && $inLine && \count($content) < \count($items)) {
            $next = $items[\count($items) - 1];
        }

        return null === $next && null === $previous ? null : [$next, $previous];
    }

    /**
     * Whether the lines of a box are put in visual order by the line around them, as those of an inline box are.
     */
    private static function orderedAround(Box $box): bool
    {
        return 'inline' === $box->display && 'marker' !== $box->pseudoElement;
    }

    /**
     * The direction of the run the first or last text of an item of a line is in, as the bidi algorithm resolved it.
     */
    private static function runsRightToLeft(Fragment $fragment, bool $last): ?bool
    {
        if (null !== $fragment->text) {
            return 'rtl' === ($fragment->style['direction'] ?? 'ltr');
        }
        foreach ($last ? array_reverse($fragment->children) : $fragment->children as $child) {
            if (null === $child->topLayer && !Box::isAbsolutelyPositioned($child->style) && null !== $rtl = self::runsRightToLeft($child, $last)) {
                return $rtl;
            }
        }

        return $fragment->children ? null : 'rtl' === ($fragment->style['direction'] ?? 'ltr');
    }

    /**
     * Like Chrome, the static positions of the positioned boxes on no line are where its alignment puts an empty line.
     */
    public function alignStaticPositions(BlockFlowState $state): void
    {
        foreach ($state->staticAnchors as $positioned => $anchor) {
            $this->alignStaticPosition($state, $positioned);
        }
    }

    private function alignStaticPosition(BlockFlowState $state, int $positioned): void
    {
        unset($state->staticAnchors[$positioned]);
        $direction = self::orderedAround($state->box) ? 'ltr' : $state->style['direction'] ?? 'ltr';
        [$child, $point] = $state->positioned[$positioned];
        $state->positioned[$positioned] = [$child, new Rect($point->x + InlineAlignment::offset($point->width, 0.0, self::textAlign($state->style, true), $direction), $point->y, 0.0, 0.0), 'rtl' === $direction];
    }

    /**
     * Whether the lines of a box pass the boxes aligned with their top or bottom on to the line around it: those of an
     * inline box whose lines are parts of the lines around it, but for one aligned so itself, which aligns them with its
     * own line as the line of a block does.
     *
     * @param array<string, string> $style
     */
    public static function passesAligned(array $style, string $display): bool
    {
        return 'inline' === $display && 'none' === ($style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($style) && !\in_array($style['vertical-align'] ?? 'baseline', ['top', 'bottom'], true);
    }

    /**
     * Adds a fragment aligned with the top or bottom of the line to the box it is a part of: like Chrome, the parts of a box
     * on a line are aligned as the box, on their baseline, how far they reach from it given.
     *
     * @param array<array{0: string, 1: float, 2: float, 3?: float, 4?: float, 5?: float, 6?: bool}> $groups The alignment of each box and how far its parts reach, and of each other fragment
     */
    private static function group(array &$groups, Fragment $fragment, string $verticalAlign, float $ascent, float $descent): void
    {
        if (null === $key = self::groupKey($fragment)) {
            $groups[] = [$verticalAlign, $ascent, $descent];

            return;
        }
        // A part that aligns boxes with its own top or bottom reaches as far as its other content, which the tallest of the
        // boxes that all parts align so may make the box taller than
        [$baseAscent, $baseDescent, $tallest, $bottom] = [$ascent, $descent, 0.0, false];
        if (isset($fragment->style['-renderer-aligned-growth'])) {
            [$ascentGrowth, $descentGrowth, $tallest, $bottom] = explode(' ', $fragment->style['-renderer-aligned-growth']);
            [$baseAscent, $baseDescent, $tallest, $bottom] = [$ascent - (float) $ascentGrowth, $descent - (float) $descentGrowth, (float) $tallest, '1' === $bottom];
        }
        if (!isset($groups[$key])) {
            // The lone part reaches as far as its line does
            $groups[$key] = [$verticalAlign, $ascent, $descent, $baseAscent, $baseDescent, $tallest, $bottom];

            return;
        }
        $group = $groups[$key];
        $group[3] = max($group[3], $baseAscent);
        $group[4] = max($group[4], $baseDescent);
        if ($tallest > $group[5]) {
            [$group[5], $group[6]] = [$tallest, $bottom];
        }
        // as the line of a block, of which the tallest box aligned with its bottom moves the baseline down
        $group[1] = $group[3] + ($group[6] ? max(0.0, $group[5] - $group[3] - $group[4]) : 0.0);
        $group[2] = max($group[3] + $group[4], $group[5]) - $group[1];
        $groups[$key] = $group;
    }

    /**
     * Adds a fragment aligned with the top or bottom of the line to the box it is a part of, and gives how tall that box is.
     *
     * @param array<array{0: string, 1: float, 2: float, 3?: float, 4?: float, 5?: float, 6?: bool}> $groups
     */
    public static function groupHeight(array &$groups, Fragment $fragment, string $verticalAlign, float $ascent, float $descent): float
    {
        if (null === $key = self::groupKey($fragment)) {
            return $ascent + $descent;
        }
        self::group($groups, $fragment, $verticalAlign, $ascent, $descent);

        return $groups[$key][1] + $groups[$key][2];
    }

    /**
     * Gives a part of an inline box aligned with the top or bottom of the line the extent of the box its parts make on the
     * line, which joins them.
     *
     * @param array<array{0: string, 1: float, 2: float, 3?: float, 4?: float, 5?: float, 6?: bool}> $groups
     */
    private static function groupBounds(Fragment $fragment, array $groups, float $ascent, float $descent): Fragment
    {
        if (null === ($key = self::groupKey($fragment)) || !isset($groups[$key]) || abs($groups[$key][1] - $ascent) < 1e-9 && abs($groups[$key][2] - $descent) < 1e-9) {
            return $fragment;
        }
        $up = $groups[$key][1] - $ascent;
        $style = isset($fragment->style['-renderer-line-baseline']) ? array_replace($fragment->style, ['-renderer-line-baseline' => \sprintf('%.17H', (float) $fragment->style['-renderer-line-baseline'] + $up)]) : null;

        return $fragment->with(new Rect($fragment->bounds->x, $fragment->bounds->y - $up, $fragment->bounds->width, $fragment->bounds->height + $up + $groups[$key][2] - $descent), $style);
    }

    /**
     * Moves the boxes that a part of an inline box aligned with the top or bottom of the line aligns with its own top or
     * bottom to those of its box, which its other parts on the line may make taller.
     *
     * @param array<array{0: string, 1: float, 2: float, 3?: float, 4?: float, 5?: float, 6?: bool}> $groups
     */
    private function alignOwn(FormattingContextHostInterface $host, Fragment $fragment, array $groups, float $ascent, float $descent): Fragment
    {
        if (!isset($fragment->style['-renderer-aligned-growth']) || null === ($key = self::groupKey($fragment)) || !isset($groups[$key])) {
            return $fragment;
        }
        $up = $ascent - $groups[$key][1];
        $down = $groups[$key][2] - $descent;
        if (abs($up) < 1e-9 && abs($down) < 1e-9) {
            return $fragment;
        }
        $move = static function (Fragment $parent) use ($host, $up, $down, &$move): Fragment {
            return $host->translate($parent, 0.0, 0.0, static function (Fragment $child) use ($host, $up, $down, $move): Fragment {
                if (null === $child->topLayer && !Box::isAbsolutelyPositioned($child->style) && 'none' === ($child->style['float'] ?? 'none') && \in_array($child->style['vertical-align'] ?? 'baseline', ['top', 'bottom'], true)) {
                    $dy = 'top' === $child->style['vertical-align'] ? $up : $down;

                    // Its line, where its parent has its baseline, does not move
                    return 0.0 === $dy ? $child : $host->translate($child->with(style: array_replace($child->style, ['-renderer-line-baseline' => \sprintf('%.17H', (float) ($child->style['-renderer-line-baseline'] ?? 0) - $dy)])), 0.0, $dy);
                }

                return isset($child->style['-renderer-holds-aligned']) ? $move($child) : $child;
            });
        };

        return $move($fragment);
    }

    /**
     * Gives an inline box that holds nothing of its line but the boxes it passes on to the line around it, which leave it
     * without height, its content area by its baseline, like Chrome. Its client rects are that area.
     */
    private function heldArea(Fragment $fragment): Fragment
    {
        $children = null;
        foreach ($fragment->children as $index => $child) {
            if (isset($child->style['-renderer-holds-aligned']) && !\in_array($child->style['vertical-align'] ?? 'baseline', ['top', 'bottom'], true) && $child !== $area = $this->heldArea($child)) {
                $children ??= $fragment->children;
                $children[$index] = $area;
            }
        }
        $style = null;
        if (0.0 === $fragment->bounds->height && isset($fragment->style['-renderer-content-area'], $fragment->style['-renderer-holds-aligned']) && !isset($fragment->style['-renderer-decoration-before']) && !self::atomic($fragment)) {
            [$ascent, $descent, $snap] = \array_map(\floatval(...), explode(' ', $fragment->style['-renderer-content-area'])) + [2 => 0.0];
            $top = LineMetrics::verticalDecoration($fragment, 'top');
            $height = $ascent + $descent + $top + LineMetrics::verticalDecoration($fragment, 'bottom');
            $y = $fragment->bounds->y + LineMetrics::inlineBaselineOffset($fragment) - $ascent + $snap - $top;
            $style = array_replace($fragment->style, ['-renderer-held-area' => '1']);
        }

        return null === $style && null === $children ? $fragment : $fragment->with(null === $style ? null : new Rect($fragment->bounds->x, $y, $fragment->bounds->width, $height), $style, $children);
    }

    /**
     * Adds the fragments that an inline box passes on to the line, in tree order, to the boxes they are parts of: the line
     * that does not pass them on walks the parts that do, each once.
     *
     * @param array<array{0: string, 1: float, 2: float, 3?: float, 4?: float, 5?: float, 6?: bool}> $groups
     */
    private static function groupHeld(array &$groups, Fragment $fragment): void
    {
        foreach ($fragment->children as $child) {
            if (isset($child->style['-renderer-aligned-extent'])) {
                [$ascent, $descent] = explode(' ', $child->style['-renderer-aligned-extent']);
                self::group($groups, $child, $child->style['vertical-align'], (float) $ascent, (float) $descent);
            }
            if (isset($child->style['-renderer-holds-aligned'])) {
                self::groupHeld($groups, $child);
            }
        }
    }

    /**
     * How tall the tallest box aligned with the top, and with the bottom, of the line is that a part passes on to it, -1
     * without one.
     *
     * @return array{float, float}
     */
    private static function heldHeights(Fragment $fragment): array
    {
        return isset($fragment->style['-renderer-holds-aligned']) ? \array_map(\floatval(...), explode(' ', $fragment->style['-renderer-holds-aligned'])) : [-1.0, -1.0];
    }

    /**
     * @param list<array{float, float}> $heights
     */
    private static function heldMark(array $heights): string
    {
        return \sprintf('%.17H %.17H', max(-1.0, ...array_column($heights, 0)), max(-1.0, ...array_column($heights, 1)));
    }

    /**
     * The line metrics of the boxes that an inline box passes on to the line, as extendLineMetrics() takes them: that line
     * is as tall as each.
     *
     * @return list<array{float, float, float, string, float, float, float, float, float}>
     */
    public static function heldItems(Fragment $fragment): array
    {
        $items = [];
        foreach (array_combine(['top', 'bottom'], self::heldHeights($fragment)) as $verticalAlign => $height) {
            if ($height >= 0.0) {
                $items[] = [0.0, 0.0, 0.0, $verticalAlign, $height, 0.0, 0.0, 0.0, 0.0];
            }
        }

        return $items;
    }

    /**
     * @param array<array{0: string, 1: float, 2: float, 3?: float, 4?: float, 5?: float, 6?: bool}> $groups
     *
     * @return list<array{float, float, float, string, float, float, float, float, float}>
     */
    private static function groupItems(array $groups): array
    {
        return \array_map(static fn (array $group): array => [0.0, 0.0, 0.0, $group[0], $group[1] + $group[2], 0.0, 0.0, 0.0, 0.0], array_values($groups));
    }

    /**
     * How far down a fragment aligned with the top or bottom of the line goes for the other parts of its box.
     *
     * @param array<array{0: string, 1: float, 2: float, 3?: float, 4?: float, 5?: float, 6?: bool}> $groups
     */
    private static function groupOffset(array $groups, Fragment $fragment, string $verticalAlign, float $ascent, float $descent): float
    {
        // A box that a line without a strut leaves out, as it holds nothing of a line, goes alone to its top or bottom
        if (null === ($key = self::groupKey($fragment)) || !isset($groups[$key])) {
            return 0.0;
        }

        return 'top' === $verticalAlign ? $groups[$key][1] - $ascent : $descent - $groups[$key][2];
    }

    /**
     * The box a fragment is a part of, or null when it is no part of an inline box.
     */
    private static function groupKey(Fragment $fragment): ?string
    {
        return $fragment->node instanceof \Dom\Element && 'inline' === ($fragment->style['display'] ?? null) && null === $fragment->text && !self::atomic($fragment) ? spl_object_id($fragment->node).':'.$fragment->pseudoElement : null;
    }

    /**
     * Moves the boxes that an inline box passes on to the top or bottom of the line, and like Chrome, by as much as the
     * boxes around them in it are raised, lowered or relatively positioned.
     *
     * @param array<array{0: string, 1: float, 2: float, 3?: float, 4?: float, 5?: float, 6?: bool}> $groups
     */
    private function alignHeld(FormattingContextHostInterface $host, Fragment $fragment, float $lineTop, float $lineHeight, array $groups, float $offset): Fragment
    {
        $offset += (float) ($fragment->style['-renderer-relative-y'] ?? 0) - (float) ($fragment->style['-renderer-baseline-applied'] ?? 0);

        return $host->translate($fragment, 0.0, 0.0, function (Fragment $child) use ($host, $lineTop, $lineHeight, $groups, $offset): Fragment {
            if (isset($child->style['-renderer-aligned-extent'])) {
                [$ascent, $descent, $edge] = \array_map(\floatval(...), explode(' ', $child->style['-renderer-aligned-extent']));
                $verticalAlign = $child->style['vertical-align'];
                $top = $this->placedTop($child, $offset + ('top' === $verticalAlign ? $lineTop + $edge : $lineTop + $lineHeight - $edge) + self::groupOffset($groups, $child, $verticalAlign, $ascent, $descent));
                $dy = $top - $child->bounds->y;
                // Its line, where its parent has its baseline, does not move
                $child = $host->translate($child->with(style: array_replace($child->style, ['-renderer-line-baseline' => \sprintf('%.17H', (float) ($child->style['-renderer-line-baseline'] ?? 0) - $dy)])), 0.0, $dy);
                $child = self::groupBounds($this->alignOwn($host, $child, $groups, $ascent, $descent), $groups, $ascent, $descent);
            }

            return isset($child->style['-renderer-holds-aligned']) ? $this->alignHeld($host, $child, $lineTop, $lineHeight, $groups, $offset) : $child;
        });
    }

    /**
     * The top of a fragment of the line at the top given, moved as it is relatively positioned, on the grid of the layout
     * metrics.
     */
    private function placedTop(Fragment $fragment, float $top): float
    {
        $top += (float) ($fragment->style['-renderer-relative-y'] ?? 0);
        // The part of a cut decorated box starts at its content, below the top of the line it was cut from: that line
        // top is the one constrained, so the part keeps the row of the text around it
        $lineBefore = null !== $this->layoutMetrics && isset($fragment->style['-renderer-decoration-before']) && $fragment->children && null === $fragment->text ? (float) $fragment->style['-renderer-decoration-before'] : 0.0;

        return null === $this->layoutMetrics ? $top : $this->layoutMetrics->constrainLength($top + $lineBefore, 'inline-baseline-position', true) - $lineBefore;
    }

    /**
     * Gives the texts of the line that continue one shaped run their advances in it.
     *
     * @param list<int> $indices The fragments of the line, without the forced break that ends it
     */
    private function kern(FormattingContextHostInterface $host, BlockFlowState $state, array $indices): void
    {
        $line = [];
        // The box of the forced break that ends the line is not kerned, but follows the end of the line
        $break = \count($indices) < \count($state->inlineGroup) ? $state->inlineGroup[\count($state->inlineGroup) - 1] : null;
        foreach ($indices as $index) {
            $line[] = $state->children[$index];
        }
        $kerned = $this->kerned($host, $line, $state->kerningTail);
        if ($kerned !== $line) {
            foreach ($indices as $position => $index) {
                $state->children[$index] = $kerned[$position];
            }
            $last = \count($line) - 1;
            if (null !== $break && 0.0 !== $dx = self::endEdge($kerned[$last]) - self::endEdge($line[$last])) {
                $state->children[$break] = $host->translate($state->children[$break], $dx, 0.0);
            }
        }
    }

    /**
     * The fragments of a line with the advances their texts take in the runs they continue.
     *
     * @param list<Fragment>                       $line
     * @param array{Fragment, list<Fragment>}|null $before The last text of the line before, with the inline boxes around it, when a wrap ends that line
     *
     * @return list<Fragment>
     */
    public function kerned(FormattingContextHostInterface $host, array $line, ?array $before = null): array
    {
        $font = function (Fragment $fragment): ?array {
            // A text without right-to-left letters is shaped in a left-to-right run, in a right-to-left paragraph too
            $font = LineBreaker::paragraphFont($this->units->font($fragment->style, []), 'ltr');
            if (0.0 !== $font->letterSpacing || preg_match('/[\p{Hebrew}\p{Arabic}\p{Syriac}\p{Thaana}\p{Nko}\p{Samaritan}\p{Mandaic}\x{200F}\x{202B}\x{202E}\x{2067}]/u', (string) $fragment->text)) {
                return null;
            }

            return [$font, $this->units->fontKey($font)];
        };

        $edges = fn (Fragment $box): array => $this->units->runEdges($box->style, $this->units->font($box->style, []));

        return InlineKerning::apply($line, $font, $this->units->runKerning(...), fn (string $text, FontStyle $font): float => $this->units->measureText($text, $font)->width, $host->translate(...), $this->units->runText(...), $edges, null === $this->layoutMetrics, $before);
    }

    /**
     * Applies the shifts that floats entering the line gave to its earlier runs, and to the static positions among them.
     */
    private function shiftFloatLine(FormattingContextHostInterface $host, BlockFlowState $state): void
    {
        foreach ($state->inlineGroup as $index) {
            $dx = $state->floatLineShift - ($state->inlineOffsets[$index] ?? 0.0);
            if (0.0 !== $dx) {
                $state->children[$index] = $host->translate($state->children[$index], $dx, 0.0);
            }
        }
        // An anchor left by an earlier line that held nothing stays where that line put it
        $lineTop = $state->innerY + $state->contentHeight;
        foreach ($state->staticAnchors as $positioned => [, $inLine, $shift]) {
            if (($inLine || $state->positioned[$positioned][1]->y === $lineTop) && 0.0 !== $dx = $state->floatLineShift - $shift) {
                [$child, $point, $end] = $state->positioned[$positioned];
                $state->positioned[$positioned] = [$child, new Rect($point->x + $dx, $point->y, $point->width, 0.0), $end];
            }
            $state->staticAnchors[$positioned][2] = 0.0;
        }
        $state->inlineOffsets = [];
        $state->floatLineShift = 0.0;
    }

    /**
     * Trims the collapsible spaces ending the line, and returns the indices of the fragments left to align.
     *
     * @param list<int>                                $alignment  The indices of the fragments of the line but the forced break ending it
     * @param ?int                                     $break      The index of that forced break
     * @param array{Box|null, Box|null, Box|null}|null $breakBoxes The boxes after the line a wrap ends
     *
     * @return array<int, int>
     */
    private function trimLine(FormattingContextHostInterface $host, BlockFlowState $state, bool $wrapped, array $alignment, ?int $break, ?array $breakBoxes): array
    {
        $indices = $state->inlineGroup;
        // How far the spaces trimmed move the end of each item they change, which a forced break ends the line after
        $ends = [];
        $tails = [];
        foreach (array_reverse(array_keys($alignment)) as $tail) {
            $index = $indices[$tail];
            $untrimmed = $state->children[$index];
            [$state->children[$index], $empty] = $this->trimLineEnd($host, $untrimmed, $wrapped, true, $spaces, $breakBoxes, false, $state->children, $indices, $tail);
            if ($untrimmed !== $state->children[$index]) {
                $ends[$tail] = self::endEdge($untrimmed) - self::endEdge($state->children[$index]);
            }
            $tails[] = $tail;
            if (!$empty) {
                break;
            }
            // Like Chrome, an inline box with nothing in it stays on the line that aligns, with its padding, borders and margins
            if (!self::holdsNothing($state->children[$index])) {
                unset($alignment[$tail]);
            }
        }
        // Like Chrome, the empty inline boxes and the positioned boxes after spaces trimmed move back as far as these, which
        // gives the positioned ones the static position where the spaces began, as does a forced break, which ends the line there
        $trimmed = 0.0;
        foreach (array_reverse($tails) as $tail) {
            $fragment = $state->children[$indices[$tail]];
            if (0.0 !== $trimmed && (self::outOfFlowOnly($fragment) || self::holdsNothing($fragment))) {
                $state->children[$indices[$tail]] = $host->translate($fragment, -$trimmed, 0.0);
            }
            $trimmed += $ends[$tail] ?? 0.0;
        }
        if (null !== $break && $tails) {
            $fragment = $state->children[$break];
            $state->children[$break] = $fragment->with(bounds: new Rect($fragment->bounds->x - $trimmed, $fragment->bounds->y, 0.0, $fragment->bounds->height));
        }

        return $alignment;
    }

    /**
     * The last part on the line of the parent of a forced break, when that parent is an inline box laid out on the line,
     * whose baseline a vertical alignment of its own or of the boxes around it may move off that of the line.
     *
     * @param list<int> $content The indices of the fragments of the line before the break
     *
     * @param-out float $dx How far the relatively positioned boxes from the line to that part move it
     * @param-out float $dy and how far down
     */
    private function parentPart(BlockFlowState $state, array $content, Fragment $break, mixed &$dx, mixed &$dy): ?Fragment
    {
        $dx = $dy = 0.0;
        $parent = $break->node?->parentNode;
        // A parent without a box, as one of display: contents, leaves the break to the box around it
        for ($boxless = (int) ($break->style['-renderer-boxless-parents'] ?? 0); $boxless > 0 && null !== $parent; --$boxless) {
            $parent = $parent->parentNode;
        }
        if (null === $parent || $parent === $state->box->node) {
            return null;
        }
        for ($position = \count($content) - 1; $position >= 0; --$position) {
            if (null !== $part = self::lastPartOf($state->children[$content[$position]], $parent, $dx, $dy)) {
                return $part;
            }
        }

        return null;
    }

    /**
     * The last part of an inline element in a fragment of a line, not one of its pseudo-elements.
     *
     * @param float $dx Increased by how far the relatively positioned fragments down to that part move it
     * @param float $dy and how far down
     */
    private static function lastPartOf(Fragment $fragment, \Dom\Node $node, float &$dx, float &$dy): ?Fragment
    {
        if ($fragment->node === $node && null === $fragment->pseudoElement) {
            $dx += InlineFormatting::relativeX($fragment);
            $dy += (float) ($fragment->style['-renderer-relative-y'] ?? 0.0);

            return $fragment;
        }
        if (null !== $fragment->text || 'inline' !== ($fragment->style['display'] ?? null)) {
            return null;
        }
        for ($index = \count($fragment->children) - 1; $index >= 0; --$index) {
            if (null !== $part = self::lastPartOf($fragment->children[$index], $node, $dx, $dy)) {
                $dx += InlineFormatting::relativeX($fragment);
                $dy += (float) ($fragment->style['-renderer-relative-y'] ?? 0.0);

                return $part;
            }
        }

        return null;
    }

    /**
     * Where the last text in flow in a fragment ends.
     */
    /**
     * Whether a fragment of a line is a positioned box out of the flow, or a part of an inline box that holds only such boxes.
     */
    private static function outOfFlowOnly(Fragment $fragment): bool
    {
        if (null !== $fragment->topLayer || Box::isAbsolutelyPositioned($fragment->style)) {
            return true;
        }

        return 'inline' === ($fragment->style['display'] ?? null) && null === $fragment->text && $fragment->children && array_all($fragment->children, self::outOfFlowOnly(...));
    }

    /**
     * Whether a fragment of a line is an inline box with nothing in it but empty inline boxes, texts trimmed away and
     * positioned boxes, whatever its padding, borders and margins.
     */
    private static function holdsNothing(Fragment $fragment): bool
    {
        return null === $fragment->text && !self::atomic($fragment) && null === $fragment->topLayer && !Box::isAbsolutelyPositioned($fragment->style)
            && array_all($fragment->children, static fn (Fragment $child): bool => '' === $child->text || null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style) || self::holdsNothing($child));
    }

    /**
     * How wide the items that end a line are when they hold only preserved spaces that hang, as white-space: pre-wrap has
     * them, with the collapsible spaces before these, which Chrome leaves out too: the spaces a text wraps after are
     * trimmed from it already.
     *
     * @param list<int> $alignment
     */
    private function hangingWidth(BlockFlowState $state, array $alignment): float
    {
        $width = 0.0;
        $hangs = false;
        for ($position = \count($alignment) - 1; $position >= 0; --$position) {
            $fragment = $state->children[$alignment[$position]];
            if (self::spacesOnly($fragment, true)) {
                $hangs = true;
            } elseif (!$hangs || !self::spacesOnly($fragment, false) && !self::holdsNothing($fragment)) {
                // and the preserved spaces that end the text before them
                return $hangs ? $width + $this->endingSpaces($fragment) : 0.0;
            }
            $width += $fragment->bounds->width;
        }

        return $hangs ? $width : 0.0;
    }

    /** How wide the preserved spaces that end the text of a fragment are, with no edge after them. */
    private function endingSpaces(Fragment $fragment): float
    {
        while (null === $fragment->text && [] !== $fragment->children && 'inline' === ($fragment->style['display'] ?? 'inline') && null === $fragment->image && null === $fragment->content && 0.0 === (float) ($fragment->style['padding-right'] ?? 0) + (float) ($fragment->style['border-right-width'] ?? 0) + (float) ($fragment->style['margin-right'] ?? 0)) {
            $fragment = $fragment->children[array_key_last($fragment->children)];
        }
        if (null === $fragment->text || 'pre-wrap' !== ($fragment->style['white-space'] ?? 'normal') || !str_ends_with($fragment->text, ' ')) {
            return 0.0;
        }

        return max(0.0, $fragment->bounds->width - $this->units->measureText(rtrim($fragment->text, ' '), $this->units->font($fragment->style, []))->width);
    }

    /** Whether a fragment holds only spaces, preserved ones that hang or collapsible ones. */
    private static function spacesOnly(Fragment $fragment, bool $preserved): bool
    {
        if ($preserved !== ('pre-wrap' === ($fragment->style['white-space'] ?? 'normal')) || 'inline' !== ($fragment->style['display'] ?? 'inline') || null !== $fragment->image || null !== $fragment->content || null !== $fragment->topLayer || Box::isAbsolutelyPositioned($fragment->style)) {
            return false;
        }
        if (null !== $fragment->text) {
            return '' !== $fragment->text && '' === trim($fragment->text, ' ');
        }

        return [] !== $fragment->children && $fragment->bounds->width === array_sum(\array_map(static fn (Fragment $child): float => $child->bounds->width, $fragment->children)) && array_all($fragment->children, static fn (Fragment $child): bool => self::spacesOnly($child, $preserved));
    }

    private static function endEdge(Fragment $fragment): float
    {
        while (null === $fragment->text) {
            $children = array_filter($fragment->children, static fn (Fragment $child): bool => null === $child->topLayer && !Box::isAbsolutelyPositioned($child->style) && 'none' === ($child->style['float'] ?? 'none'));
            if (!$children) {
                break;
            }
            $fragment = $children[array_key_last($children)];
        }

        return $fragment->bounds->x + $fragment->bounds->width;
    }

    /**
     * Whether a lone fragment on a justified line was laid out without its words spaced to the line: a part of a box cut at
     * its lines, or a text of a single line, which is the last line of its own text but not of the block.
     */
    private static function laidOutUnjustified(Fragment $fragment): bool
    {
        if (isset($fragment->style['-renderer-decoration-before'])) {
            return true;
        }
        if (!$fragment->node instanceof \Dom\Text || null !== $fragment->text) {
            return false;
        }

        return [] !== $fragment->children && array_all($fragment->children, static fn (Fragment $line): bool => $line->bounds->y === $fragment->children[0]->bounds->y);
    }

    private static function textAlign(array $style, bool $lastLine): string
    {
        $align = $style['text-align'] ?? 'start';
        if ($lastLine) {
            $last = $style['text-align-last'] ?? 'auto';
            $align = 'auto' === $last ? ('justify' === $align ? 'start' : $align) : $last;
        }

        // A line left unjustified is at the start, like Chrome
        return 'justify' === $align && 'none' === ($style['text-justify'] ?? 'auto') ? 'start' : $align;
    }

    /**
     * Distributes the free space of the line between its justification opportunities, and returns its new right edge,
     * where the line put its items.
     */
    private function justify(FormattingContextHostInterface $host, BlockFlowState $state, float $free): float
    {
        $fonts = new \WeakMap();
        $measure = function (string $text, Fragment $fragment) use ($fonts): TextMetrics {
            $fonts[$fragment] ??= $this->units->font($fragment->style, []);

            // Justification places the words of a text by their advances in its item
            return $this->units->measureAdvance($text, $fonts[$fragment]);
        };
        $line = \array_map(static fn (int $index): Fragment => $state->children[$index], $state->inlineGroup);
        $kerning = function (string $previous, string $text, string $next, Fragment $fragment) use ($fonts): ?float {
            $fonts[$fragment] ??= $this->units->font($fragment->style, []);

            return $this->units->runKerning($previous, $text, $next, $fonts[$fragment], false);
        };
        $line = InlineJustification::apply($line, $free, $measure, $host->translate(...), fn (array $lengths): array => $this->units->distribute($lengths, false), $this->budget->justificationFragments, $state->style['text-justify'] ?? 'auto', $kerning);
        foreach ($state->inlineGroup as $index => $child) {
            $state->children[$child] = $line[$index];
        }

        return max(\array_map(static fn (Fragment $fragment): float => $fragment->bounds->x - InlineFormatting::relativeX($fragment) + $fragment->bounds->width, $line));
    }

    /**
     * Whether the lines of a box are lines of its own, not parts of the lines around it: a floated or positioned inline
     * box lays its content out in lines of its own, as a block does.
     */
    private static function ownLines(Box $box): bool
    {
        return !\in_array($box->display, ['inline', 'ruby'], true) || 'none' !== ($box->style['float'] ?? 'none') || Box::isAbsolutelyPositioned($box->style);
    }

    /**
     * Whether a box holds ruby boxes on its lines, through the inline boxes in it.
     *
     * @internal
     */
    public static function holdsRuby(Box $box): bool
    {
        foreach ($box->children as $child) {
            if ('ruby' === $child->display || \in_array($child->display, ['inline', 'contents'], true) && self::holdsRuby($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Like Chrome, moves the line down by as much as its ruby annotations rise above it, less the room above it: the
     * margin and padding before the first line of a box, the space below the content of the line before; and
     * annotations under the line push the next line down, unless the room above its content takes them.
     *
     * @param list<int> $indices
     *
     * @return float How far the line moved down
     */
    private function makeRoomForAnnotations(FormattingContextHostInterface $host, BlockFlowState $state, array $indices, float $lineTop, float $contentTop, float $contentBottom): float
    {
        $lineBottom = $lineTop + $state->lineHeight;
        $this->alignAnnotations($host, $state, $indices, $lineTop, $lineBottom);
        $over = $lineTop;
        $under = $lineBottom;
        foreach ($indices as $index) {
            $state->children[$index] = $this->annotated($state->children[$index], $over, $under);
        }
        $room = match (true) {
            // The space under the content before the line, and the margins between
            null !== $state->annotationSpace => $state->annotationSpace < 0 ? $state->annotationSpace : $state->annotationSpace + max(0.0, $lineTop - $state->annotationEnd),
            $lineTop > $state->innerY => 0.0,
            // The line of the container of a ruby box makes room for the annotations of its first line
            'ruby' === $state->box->display => \INF,
            default => $this->roomBeforeFirstLine($state),
        };
        // The lines of a ruby box leave the annotations under them out of their heights, which its container's line
        // takes for the last one: the next line goes past them instead
        $inRuby = 'ruby' === $state->box->display;
        $pushed = $inRuby && $room < 0 ? -$room : 0.0;
        $shift = match (true) {
            $over < $lineTop => max(0.0, $lineTop - $over - max(0.0, $room)) + $pushed,
            $room < 0 => $pushed - min(max(0.0, $contentTop - $lineTop), -$room),
            default => 0.0,
        };
        if (0.0 !== $shift) {
            foreach ($indices as $index) {
                $state->children[$index] = $host->translate($state->children[$index], 0.0, $shift);
            }
            $state->lineHeight += $shift;
        }
        $overflow = max(0.0, $under - $lineBottom);
        $state->annotationSpace = $overflow > 0 ? -$overflow : $lineBottom - $contentBottom;
        $state->lineHeight += $inRuby ? 0.0 : $overflow;
        $state->annotationEnd = $lineTop + $state->lineHeight;

        return $shift;
    }

    /**
     * Like Chrome, stacks the annotations over the bases of a line as one line of annotations on the em boxes of all these
     * bases, and those under them as another, on the em boxes of the bases over which annotations stand when there are
     * some: a line whose annotated bases hold no text stacks them on its own box instead.
     *
     * @param list<int> $indices
     */
    private function alignAnnotations(FormattingContextHostInterface $host, BlockFlowState $state, array $indices, float $lineTop, float $lineBottom): void
    {
        // The cells of a terminal keep the offset of each annotation on its base
        if (null !== $this->layoutMetrics) {
            return;
        }
        $pairs = [];
        foreach ($indices as $index) {
            self::rubyPairs($state->children[$index], $pairs);
        }
        if (!$pairs) {
            return;
        }
        // By side, 0 over the bases and 1 under them
        $bases = [[], []];
        $annotations = [[0.0, 0.0], [0.0, 0.0]];
        $over = false;
        foreach ($pairs as $pair) {
            $em = \array_map(\floatval(...), explode(' ', $pair->style['-renderer-ruby-em']));
            $side = self::rubySide($pair);
            $over = $over || 0 === $side;
            $annotations[$side] = [max($annotations[$side][0], $em[1]), max($annotations[$side][1], $em[2])];
            if (isset($em[3])) {
                $bases[$side][] = [$pair->bounds->y + $em[3], $pair->bounds->y + $em[4]];
            }
        }
        $base = $over ? $bases[0] : $bases[1];
        [$top, $bottom] = $base ? [min(array_column($base, 0)), max(array_column($base, 1))] : [$lineTop, $lineBottom];
        $baselines = [$top - $annotations[0][1], $bottom + $annotations[1][0]];
        /** @var \WeakMap<Fragment, bool> $aligned */
        $aligned = new \WeakMap();
        foreach ($pairs as $pair) {
            $aligned[$pair] = true;
        }
        foreach ($indices as $index) {
            $state->children[$index] = $this->shiftAnnotations($host, $state->children[$index], $baselines, $aligned);
        }
    }

    private static function rubySide(Fragment $pair): int
    {
        return 'under' === ($pair->style['ruby-position'] ?? 'over') ? 1 : 0;
    }

    /**
     * Collects the ruby pairs of a fragment of a line, but those of a ruby box laid out on lines of its own, which stacked
     * their annotations: the pairs of one line share its baseline, which their boxes all hold.
     *
     * @param list<Fragment> $pairs
     *
     * @return array{float, float}|null The lowest top and the highest bottom of the pairs collected, null without any
     */
    private static function rubyPairs(Fragment $part, array &$pairs): ?array
    {
        if (isset($part->style['-renderer-ruby-em'])) {
            $pairs[] = $part;

            return [$part->bounds->y, $part->bounds->y + $part->bounds->height];
        }
        if ('ruby-pair' === ($part->style['display'] ?? null) || InlineFormatting::atomicInline($part)) {
            return null;
        }
        $start = \count($pairs);
        $span = null;
        $top = \INF;
        foreach ($part->children as $child) {
            if (null !== $own = self::rubyPairs($child, $pairs)) {
                $span = null === $span ? $own : [max($span[0], $own[0]), min($span[1], $own[1])];
                $top = min($top, $own[0]);
            }
        }
        // Pairs on lines that touch, as those of lines no taller than their pairs, are on lines of their own too
        if (null !== $span && ($span[0] > $span[1] || $top < $span[0] && $span[1] - $span[0] < 1e-6)) {
            array_splice($pairs, $start);

            return null;
        }

        return $span;
    }

    /**
     * Moves the annotation of each aligned ruby pair of a fragment of a line to the baseline of its side, with how far it
     * reaches.
     *
     * @param array{float, float}      $baselines The baselines over and under the bases
     * @param \WeakMap<Fragment, bool> $aligned
     */
    private function shiftAnnotations(FormattingContextHostInterface $host, Fragment $part, array $baselines, \WeakMap $aligned): Fragment
    {
        if (isset($aligned[$part])) {
            $em = explode(' ', $part->style['-renderer-ruby-em']);
            $shift = $baselines[self::rubySide($part)] - $part->bounds->y - (float) $em[0];
            if (abs($shift) < 1e-9) {
                return $part;
            }
            $em[0] = \sprintf('%.17H', (float) $em[0] + $shift);
            $style = array_replace($part->style, ['-renderer-ruby-em' => implode(' ', $em)]);
            if (isset($style['-renderer-ruby-reach'])) {
                $style['-renderer-ruby-reach'] = implode(' ', \array_map(static fn (string $reach): string => \sprintf('%.17H', (float) $reach + $shift), explode(' ', $style['-renderer-ruby-reach'])));
            }
            $children = \array_map(static fn (Fragment $child): Fragment => 'ruby-text' === ($child->style['display'] ?? null) ? $host->translate($child, 0.0, $shift) : $child, $part->children);

            return $part->with(style: $style, children: $children);
        }
        if ('ruby-pair' === ($part->style['display'] ?? null) || InlineFormatting::atomicInline($part) || !$part->children) {
            return $part;
        }
        $children = \array_map(fn (Fragment $child): Fragment => $this->shiftAnnotations($host, $child, $baselines, $aligned), $part->children);

        return $children === $part->children ? $part : $part->with(children: $children);
    }

    /**
     * Like Chrome, lets the annotations of the ruby boxes of the line that are wider than their bases overhang the texts
     * beside them, up to half their width, when these are no larger, and moves the rest of the line back: a ruby box
     * keeps the part of the line it takes. The rubies and texts are found through the inline boxes of the line, which
     * narrow as their content does. The other items of the line after it, as a forced break, move back with it.
     *
     * @param list<int> $content
     * @param list<int> $indices
     */
    private function overhangAnnotations(FormattingContextHostInterface $host, BlockFlowState $state, array $content, array $indices): void
    {
        $overhangs = $this->overhangs(self::lineLeaves(\array_map(static fn (int $index): Fragment => $state->children[$index], $content)));
        if (!$overhangs) {
            return;
        }
        $shift = 0.0;
        // Moves each leaf back by the overhangs before it, and narrows each box by those in it; a box moves with what it
        // holds, which moves on from there
        $ordinal = 0;
        $move = static function (Fragment $fragment, float $moved) use (&$move, &$shift, &$ordinal, $overhangs, $host): Fragment {
            $container = 'ruby' !== ($fragment->style['display'] ?? null) && null === $fragment->text && $fragment->children && 'inline' === ($fragment->style['display'] ?? 'inline') && !InlineFormatting::atomicInline($fragment);
            if (!$container && isset($overhangs[$position = $ordinal++])) {
                [$start, $end] = $overhangs[$position];
                $shift += $start;
                $fragment = $host->translate($fragment, $moved - $shift, 0.0);
                $shift += $end;

                return $fragment->with(bounds: new Rect($fragment->bounds->x + $start, $fragment->bounds->y, max(0.0, $fragment->bounds->width - $start - $end), $fragment->bounds->height));
            }
            if ($container) {
                $before = $shift;
                if ($moved !== $before) {
                    $fragment = $host->translate($fragment, $moved - $before, 0.0);
                }
                $children = [];
                foreach ($fragment->children as $child) {
                    $children[] = $move($child, $before);
                }
                if ($children === $fragment->children && $shift === $before) {
                    return $fragment;
                }
                $bounds = $fragment->bounds;

                return $fragment->with(bounds: new Rect($bounds->x, $bounds->y, max(0.0, $bounds->width - ($shift - $before)), $bounds->height), children: $children);
            }

            return $moved === $shift ? $fragment : $host->translate($fragment, $moved - $shift, 0.0);
        };
        foreach ($content as $index) {
            $state->children[$index] = $move($state->children[$index], 0.0);
        }
        // The forced break that ends the line, the only other item of it, goes back by them all, wherever margins put it
        foreach (array_diff($indices, $content) as $index) {
            $state->children[$index] = $host->translate($state->children[$index], -$shift, 0.0);
        }
    }

    /**
     * The leaves of a line in order, through its inline boxes, across their padding, borders and margins too, as Chrome
     * goes: its texts, its ruby boxes, and null for anything else.
     *
     * @param list<Fragment> $fragments
     *
     * @return list<Fragment|null>
     */
    public static function lineLeaves(array $fragments): array
    {
        $leaves = [];
        $walk = static function (Fragment $fragment) use (&$walk, &$leaves): void {
            if ('ruby' === ($fragment->style['display'] ?? null) || null !== $fragment->text) {
                $leaves[] = $fragment;
            } elseif ('inline' === ($fragment->style['display'] ?? 'inline') && $fragment->children && !InlineFormatting::atomicInline($fragment)) {
                foreach ($fragment->children as $child) {
                    $walk($child);
                }
            } else {
                $leaves[] = null;
            }
        };
        foreach ($fragments as $fragment) {
            $walk($fragment);
        }

        return $leaves;
    }

    /**
     * How far the annotations of the ruby boxes among the leaves of a line overhang the texts beside them, on each side,
     * by their place among the leaves. The leaves may be boxes the line does not hold yet, whose line breaking counts on
     * these overhangs (see BlockFlowLayout::lineRoom()): a ruby box is measured by how far it may overhang, and a text by
     * the room it takes.
     *
     * @param list<Fragment|Box|null>                   $leaves
     * @param (\Closure(Box): array{float, float})|null $rubyOverhangs How far the annotations of a ruby box may overhang
     * @param (\Closure(Box, bool): float)|null         $width         The room a text takes on its line, after a ruby box or before it
     *
     * @return array<int, array{float, float}>
     */
    public function overhangs(array $leaves, ?\Closure $rubyOverhangs = null, ?\Closure $width = null): array
    {
        $overhangs = [];
        foreach ($leaves as $position => $leaf) {
            if (null === $leaf || 'ruby' !== ($leaf instanceof Box ? $leaf->display : $leaf->style['display'] ?? null)) {
                continue;
            }
            if ($leaf instanceof Box) {
                // Measured only beside a text
                if (null === $rubyOverhangs || !($leaves[$position - 1] ?? null)?->node instanceof \Dom\Text && !($leaves[$position + 1] ?? null)?->node instanceof \Dom\Text) {
                    continue;
                }
                [$start, $end] = $rubyOverhangs($leaf);
                $sizes = [(float) ($leaf->style['font-size'] ?? 16), (float) ($leaf->style['font-size'] ?? 16)];
            } elseif ($leaf->children) {
                [$start, $end] = self::rubyOverhangs($leaf);
                $sizes = [(float) ($leaf->style['font-size'] ?? 16), (float) ($leaf->children[array_key_last($leaf->children)]->style['font-size'] ?? 16)];
            } else {
                continue;
            }
            $start = $this->overhangOf($start, 0, $leaves, $position - 1, $sizes[0], $width);
            $end = $this->overhangOf($end, 1, $leaves, $position + 1, $sizes[1], $width);
            if (0.0 !== $start || 0.0 !== $end) {
                $overhangs[$position] = [$start, $end];
            }
        }

        return $overhangs;
    }

    /**
     * How far the annotations of the pairs at the edges of a laid out ruby box may overhang what is beside it, at most.
     *
     * @return array{float, float}
     */
    public static function rubyOverhangs(Fragment $ruby): array
    {
        if (!$ruby->children) {
            return [0.0, 0.0];
        }
        $first = $ruby->children[0]->style['-renderer-ruby-overhang'] ?? null;
        $last = $ruby->children[array_key_last($ruby->children)]->style['-renderer-ruby-overhang'] ?? null;

        return [null === $first ? 0.0 : (float) explode(' ', $first)[0], null === $last ? 0.0 : (float) explode(' ', $last)[1]];
    }

    /**
     * How far the annotation of a ruby pair at an edge of its ruby box overhangs the text beside the box on that side,
     * when that text is no larger than the pair.
     *
     * @param list<Fragment|Box|null>           $leaves
     * @param int                               $at     The place of the leaf beside the box among the leaves
     * @param (\Closure(Box, bool): float)|null $width  The room a text not laid out yet takes on its line, after a ruby box or before it
     */
    private function overhangOf(float $overhang, int $side, array $leaves, int $at, float $size, ?\Closure $width): float
    {
        $beside = $leaves[$at] ?? null;
        if (0.0 >= $overhang || !$beside?->node instanceof \Dom\Text || (float) ($beside->style['font-size'] ?? 16) > $size) {
            return 0.0;
        }
        $taken = $beside instanceof Box ? (null === $width ? 0.0 : $width($beside, 1 === $side)) : $beside->bounds->width;
        // A text after it that a wrap leaves empty on the line counts whole, as a text past the line does
        if (0.0 >= $taken && (0 === $side || $beside instanceof Box)) {
            return 0.0;
        }
        // Like Chrome, by half the part of the text before it on the line at most, the parts of that text before it on the
        // line included, and by half the whole text after it, wherever the line ends
        if (0 === $side) {
            for ($before = $at - 1; $taken < 2 * $overhang && ($leaves[$before] ?? null)?->node === $beside->node; --$before) {
                $taken += $leaves[$before] instanceof Box ? (null === $width ? 0.0 : $width($leaves[$before], false)) : $leaves[$before]->bounds->width;
            }
        } else {
            $taken = $this->textWidth($beside, $taken, 2 * $overhang);
        }

        return min($overhang, $taken / 2);
    }

    /**
     * The width of the text of a fragment or box from its start, or of as much of it as is at least as wide as given: a long
     * text is measured by prefixes four times longer each.
     */
    private function textWidth(Fragment|Box $item, float $taken, float $enough): float
    {
        $data = $item->node instanceof \Dom\Text ? $item->node->data : '';
        $font = $this->units->font($item->style, $item->style);
        $preserved = \in_array($item->style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true);
        for ($length = 16;; $length *= 4) {
            $text = mb_strcut($data, 0, $length, 'UTF-8');
            $width = $this->units->measureText($preserved ? $text : (string) preg_replace('/[\t\n\r\f ]+/', ' ', $text), $font)->width;
            if ($width >= $enough || $length >= \strlen($data)) {
                return max($width, $taken);
            }
        }
    }

    /**
     * Finds how far the ruby annotations in a fragment of a line reach over and under it, and gives its ruby boxes the
     * content area of their font over their bases, as Chrome does.
     */
    private function annotated(Fragment $part, float &$over, float &$under): Fragment
    {
        if ('ruby-pair' === ($part->style['display'] ?? null)) {
            if (isset($part->style['-renderer-ruby-reach'])) {
                [$top, $bottom] = \array_map(\floatval(...), explode(' ', $part->style['-renderer-ruby-reach']));
                'under' === ($part->style['ruby-position'] ?? 'over') ? $under = max($under, $part->bounds->y + $bottom) : $over = min($over, $part->bounds->y + $top);
            }

            return $part;
        }
        if (InlineFormatting::atomicInline($part) || !$part->children) {
            return $part;
        }
        $children = [];
        $baseline = null;
        foreach ($part->children as $child) {
            $children[] = $this->annotated($child, $over, $under);
            if (null === $baseline && isset($child->style['-renderer-ruby-baseline'])) {
                $baseline = $child->bounds->y + (float) $child->style['-renderer-ruby-baseline'];
            }
        }
        $bounds = null;
        if (null !== $baseline && 'ruby' === ($part->style['display'] ?? null)) {
            $metrics = $this->units->measureText('', $this->units->font($part->style, []));
            $bounds = new Rect($part->bounds->x, $baseline - $metrics->ascent, $part->bounds->width, $metrics->ascent + $metrics->descent);
        }

        return null === $bounds && $children === $part->children ? $part : $part->with(bounds: $bounds, children: $children);
    }

    /**
     * The room for annotations above the first line of a box, like Chrome: its padding, and without a border before it
     * unless it starts a formatting context, the margins collapsed before it and the space under the content before them.
     */
    public function roomBeforeFirstLine(BlockFlowState $state): float
    {
        $padding = $state->innerY - $state->top - self::topBorder($state->style);
        if (!self::marginsHoldAnnotations($state)) {
            return $padding;
        }
        [$floor, $space] = $state->annotationFloor ?? [$state->top - $state->marginInfo['margin'][0], 0.0];

        return max($padding, $state->innerY - $floor + $space);
    }

    /**
     * Where the content before the first block child of a box ends, which its ruby annotations may rise up to, like
     * Chrome: past the margins before the box too, when no border or padding separates them.
     */
    public function floorBeforeFirstChild(BlockFlowState $state): float
    {
        return $state->innerY === $state->top && self::marginsHoldAnnotations($state) ? ($state->annotationFloor[0] ?? $state->top - $state->marginInfo['margin'][0]) : $state->innerY;
    }

    private static function marginsHoldAnnotations(BlockFlowState $state): bool
    {
        $style = $state->style;

        return 0.0 === self::topBorder($style) && !$state->root && !$state->holdsFloats && \in_array($state->box->display, ['block', 'list-item'], true) && 'none' === ($style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($style) && \in_array(ComputedValues::overflowAxis($style, true), ['visible', 'clip'], true);
    }

    /**
     * How far the em boxes of the texts of fragments reach over and under the baseline of their line, or null when they hold
     * no text.
     *
     * @param list<Fragment>        $fragments
     * @param array<string, string> $style
     *
     * @return array{float, float}|null
     */
    private function emExtent(array $fragments, array $style): ?array
    {
        $extent = null;
        foreach ($fragments as $fragment) {
            $box = match (true) {
                null !== $fragment->text => '' === trim($fragment->text) ? null : $this->textEmBox($fragment->text, $this->units->font($fragment->style, $style)),
                \in_array($fragment->style['display'] ?? null, ['inline', 'ruby', 'ruby-base'], true) => $this->emExtent($fragment->children, $fragment->style),
                // A ruby pair stacks its annotation on its base
                'ruby-pair' === ($fragment->style['display'] ?? null) => $this->emExtent(\array_slice($fragment->children, 0, 1), $fragment->style),
                default => null,
            };
            if (null !== $box) {
                $extent = null === $extent ? $box : [max($extent[0], $box[0]), max($extent[1], $box[1])];
            }
        }

        return $extent;
    }

    /**
     * The em box of a text, which its ascent and descent stand for when the measurer does not tell it.
     *
     * @return array{float, float}
     */
    private function textEmBox(string $text, FontStyle $font): array
    {
        if (null !== $box = $this->units->emBox($text, $font)) {
            return $box;
        }
        $metrics = $this->units->measureText($text, $font);

        return [$metrics->ascent, $metrics->descent];
    }

    /**
     * @param array<string, string> $style
     */
    private static function topBorder(array $style): float
    {
        return \in_array($style['border-top-style'] ?? 'none', ['none', 'hidden'], true) ? 0.0 : (float) ($style['border-top-width'] ?? 0);
    }

    /**
     * Puts the line in visual order, and returns its indices, with the parts it added.
     *
     * @return list<int>
     */
    private function bidiOrder(FormattingContextHostInterface $host, BlockFlowState $state, string $direction, float $room, float $content, string $align, array $items, float $lineTop): array
    {
        $indices = $state->inlineGroup;
        $style = $state->style;
        $base = $state->innerWidth;
        $edges = function (array $values) use ($base, $style): array {
            if (!array_any(self::EDGES, static fn (string $property): bool => !\in_array($values[$property] ?? '0', ['0', '0px'], true))) {
                return [0.0, 0.0, 0.0, 0.0];
            }
            $font = $this->units->font($values, $style);
            $margin = $this->units->edges($values, 'margin', $base, $font);
            $padding = $this->units->edges($values, 'padding', $base, $font);
            $border = $this->units->borders($values, $base, $font);

            return [$margin[3], $border[3] + $padding[3], $padding[1] + $border[1], $margin[1]];
        };
        $measure = fn (string $text, array $values, string $textDirection): float => $this->units->measureAdvance($text, LineBreaker::paragraphFont($this->units->font($values, $style), $textDirection))->width;
        $parts = \array_map(static fn (int $index): Fragment => $state->children[$index], $indices);
        // Like Chrome, the static positions of the positioned boxes of the line are those of neutral characters, which the
        // algorithm places with the line: each goes in as a placeholder before the content after it
        $temporary = new \SplObjectStorage();
        foreach ($state->staticAnchors as $positioned => [$anchor, $inLine]) {
            if (($inLine || $state->positioned[$positioned][1]->y === $lineTop) && null !== self::staticNeighbours($anchor, $inLine, $items, $indices)) {
                $temporary[$placeholder = new Fragment(null, new Rect(0.0, 0.0, 0.0, 0.0), ['position' => 'absolute'])] = $positioned;
                $at = \count(array_filter($indices, static fn (int $index): bool => $index < $anchor)) + \count($temporary) - 1;
                array_splice($parts, $at, 0, [$placeholder]);
            }
        }
        $resolved = [];
        $placeholders = static function (Fragment $fragment, float $x, bool $end) use ($host, $temporary, &$resolved): Fragment {
            if (!$temporary->offsetExists($fragment)) {
                return $host->movePlaceholder($fragment, $x, $end);
            }
            $resolved[$temporary[$fragment]] = [$x, $end];

            return $fragment;
        };
        // Blocks bound the paragraphs of the algorithm
        for ($index = $state->bidiContextEnd; $state->bidiContext && $index < $indices[0]; ++$index) {
            $child = $state->children[$index];
            if (null === $child->topLayer && 'none' === ($child->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($child->style)) {
                $state->bidiContext = [];
            }
        }
        $state->bidiContextEnd = \count($state->children);
        $ordered = InlineBidi::apply($parts, 'rtl' === $direction ? 1 : 0, $style['unicode-bidi'] ?? 'normal', $state->bidiContext, $measure, $edges, $host->translate(...), $this->budget->inlineFragments, static fn (): array => $state->bidiParagraph ??= InlineBidi::paragraph($state->box), $placeholders, $this->placements->documentOrdinals(...));
        if (null === $ordered) {
            return $indices;
        }
        [$ordered, $growth] = $ordered;
        // Runs measured apart may make the line wider or narrower: it is aligned again
        $shift = 0.0 === $growth ? 0.0 : InlineAlignment::offset($room, $content + $growth, $align, $direction) - InlineAlignment::offset($room, $content, $align, $direction);
        foreach ($resolved as $positioned => [$x, $end]) {
            unset($state->staticAnchors[$positioned]);
            $state->positioned[$positioned] = [$state->positioned[$positioned][0], new Rect($x + $shift, $state->positioned[$positioned][1]->y, 0.0, 0.0), $end];
        }
        if ($temporary->count()) {
            $ordered = array_values(array_filter($ordered, static fn (Fragment $part): bool => !$temporary->offsetExists($part)));
        }
        foreach ($ordered as $offset => $part) {
            if (0.0 !== $shift) {
                $part = $host->translate($part, $shift, 0.0);
            }
            if (isset($indices[$offset])) {
                $state->children[$indices[$offset]] = $part;
            } else {
                $indices[] = \count($state->children);
                $state->children[] = $part;
            }
        }
        $state->bidiContextEnd = \count($state->children);

        return $indices;
    }

    /** @param list<int> $indices */
    private function recordLineKeys(BlockFlowState $state, array $indices, string $key): void
    {
        $this->lineKeys ??= new \WeakMap();
        $pending = \array_map(static fn (int $index): Fragment => $state->children[$index], $indices);
        while ($pending) {
            $part = array_pop($pending);
            $this->lineKeys[$part] = $key;
            array_push($pending, ...$part->children);
        }
    }

    /**
     * Whether the soft hyphen ending the text of a fragment shows its hyphen at the end of the line, like Chrome: when the text
     * ends with it, with no spaces after it, or when the line breaks inside that text.
     *
     * @param array{Box|null, Box|null, Box|null}|null $break
     */
    private static function showsHyphen(Fragment $fragment, string $text, ?\Dom\Node $spaces, ?array $break): bool
    {
        return self::breaksInsideText($fragment, $spaces, $break) || null === $spaces && null === self::breakNodes($break)[1] && !str_ends_with($text, ' ');
    }

    /**
     * Whether the line breaks inside the text of a fragment: before the rest of its text, after only spaces of that text.
     *
     * @param array{Box|null, Box|null, Box|null}|null $break
     */
    private static function breaksInsideText(Fragment $fragment, ?\Dom\Node $spaces, ?array $break): bool
    {
        [$node, $skipped] = self::breakNodes($break);

        return null !== $fragment->node && $fragment->node === $node && (null === $spaces || $spaces === $fragment->node) && (null === $skipped || $skipped === $fragment->node);
    }

    /**
     * The node the line breaks before and that of the collapsible spaces it skipped there, if any: those of the first box
     * after the line or just before it, or those the box it breaks before starts with.
     *
     * @param array{Box|null, Box|null, Box|null}|null $break
     *
     * @return array{\Dom\Node|null, \Dom\Node|null}
     */
    private static function breakNodes(?array $break): array
    {
        $first = $break[0] ?? null;
        $skipped = null === $first ? null : self::spacesNode($first);
        // An empty or out-of-flow box first after the line, whose spaces before it stayed on the line, leaves the break at them
        if (null !== $first && null === $skipped && (!self::inFlow($first) || null === $first->text && [] !== $first->children && !array_any($first->children, self::inFlow(...)))) {
            $before = ($first->children[0] ?? $first)->node?->previousSibling;
            $skipped = $before instanceof \Dom\Text && '' !== $before->data && '' === trim($before->data, " \t\r\n\f") ? $before : null;
        }
        $next = $break[null === $skipped ? 2 : 1] ?? null;
        $leaf = null === $next ? null : self::firstLeaf($next);

        return [$leaf?->node, $skipped ?? (null === $leaf ? null : self::spacesNode($leaf))];
    }

    /**
     * The node of the text a box holds when it holds only collapsible spaces, besides out-of-flow and empty boxes, as one the
     * line end skips: null when it holds anything else, which is on the line.
     */
    private static function spacesNode(Box $box): ?\Dom\Node
    {
        while (null === $box->text && [] !== $box->children) {
            $inFlow = array_values(array_filter($box->children, self::inFlow(...)));
            if (1 !== \count($inFlow)) {
                return null;
            }
            $box = $inFlow[0];
        }
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->data : '');

        return '' !== $text && '' === trim($text, " \t\r\n\f") ? $box->node : null;
    }

    /**
     * The first box inside a box that holds no other, such as the text a part of an inline box starts with, past
     * out-of-flow and empty boxes.
     */
    private static function firstLeaf(Box $box): Box
    {
        while (null === $box->text && null !== $child = array_find($box->children, self::inFlow(...))) {
            $box = $child;
        }

        return $box;
    }

    /**
     * The texts of the parts of a text node that go before a part of it on its line, in their order.
     *
     * @param array<int, Fragment> $line   The fragments of its line
     * @param list<int>|null       $order  The indices of those in line order, null when they are in it
     * @param int                  $before How many fragments of the line go before the part
     *
     * @return list<string>
     */
    private static function sameTextBefore(?\Dom\Node $node, array $line, ?array $order, int $before): array
    {
        $texts = [];
        for ($position = $before - 1; $position >= 0; --$position) {
            $leaf = $line[null === $order ? $position : $order[$position]] ?? null;
            if (null === $leaf) {
                break;
            }
            while (null === $leaf->text && 1 === \count($leaf->children) && null === $leaf->image && null === $leaf->content) {
                $leaf = $leaf->children[0];
            }
            if (null === $node || $leaf->node !== $node || null === $leaf->text) {
                break;
            }
            $texts[] = $leaf->text;
        }

        return array_reverse($texts);
    }

    /**
     * Whether a box is on the line with content, like the boxes the trimming of the line end does not skip: not an
     * out-of-flow box nor an empty inline box, as one of an empty pseudo-element or a <wbr>.
     */
    private static function inFlow(Box $box): bool
    {
        return null === $box->topLayer && !Box::isAbsolutelyPositioned($box->style) && 'none' === ($box->style['float'] ?? 'none')
            && ('' !== ($box->text ?? ($box->node instanceof \Dom\Text ? $box->node->data : '')) || [] !== $box->children || null !== $box->image || null !== $box->replacedContent || 'inline' !== $box->display);
    }

    /**
     * @param bool                                     $hyphen Whether the line wraps after the fragment, with nothing but empty boxes after it yet: a soft hyphen ending its text shows a hyphen
     * @param bool                                     $trims  Whether its collapsible spaces may be trimmed
     * @param \Dom\Node|null                           $spaces The text node of the spaces trimmed after the fragment, if any: only a soft hyphen of the same text shows its hyphen before them
     * @param array{Box|null, Box|null, Box|null}|null $break  The boxes after the line it wraps, as align() takes them
     * @param bool                                     $padded Whether it is inside a box with an end padding or border, where a soft hyphen before spaces shows no hyphen
     * @param array<int, Fragment>                     $line   The fragments of its line, in the box it is in
     * @param list<int>|null                           $order  The indices of those in line order, null when they are in it
     * @param int                                      $before How many fragments of the line go before it
     *
     * @return array{Fragment, bool} The formatted fragment and whether its collapsible tail is empty
     */
    private function trimLineEnd(FormattingContextHostInterface $host, Fragment $fragment, bool &$hyphen, bool $trims = true, ?\Dom\Node &$spaces = null, ?array $break = null, bool $padded = false, array $line = [], ?array $order = null, int $before = 0): array
    {
        $style = $fragment->style;
        // A forced break, in a part of a decorated box too, ends the line after the spaces it trims
        if ('line-break' === ($style['display'] ?? null)) {
            return [$fragment, true];
        }
        if ($this->settles($fragment)) {
            $hyphen = false;

            return [$fragment, false];
        }
        // Like Chrome, a soft hyphen shows its hyphen in any white space that wraps and in the text of a form control, where
        // spaces are not trimmed; the text of a node is trimmed whatever its run maps, as for a shadow or a selection, and
        // inside a box with an end padding or border too
        $trims = $trims && \in_array($style['white-space'] ?? 'normal', ['normal', 'nowrap', 'pre-line'], true) && (null === $fragment->run || $fragment->node instanceof \Dom\Text);
        $padded = $padded || (float) ($style['padding-right'] ?? 0) > 0 || (float) ($style['border-right-width'] ?? 0) > 0;
        if (!$trims && !$hyphen) {
            return [$fragment, false];
        }
        $text = $fragment->text;
        $children = $fragment->children;
        $width = $fragment->bounds->width;
        $run = $fragment->run;
        if (null !== $text) {
            $wraps = $hyphen;
            $trimmed = $trims ? rtrim($text, ' ') : $text;
            // Like Chrome, a soft hyphen before the spaces the line ends with shows its hyphen too, when the line breaks inside
            // its text: not before spaces kept, or in a box with an end padding or border
            if ($hyphen && isset($style['-renderer-soft-hyphen']) && ($trims && !$padded || !str_ends_with($text, ' ')) && self::showsHyphen($fragment, $text, $spaces, $break)) {
                $hyphenated = $trimmed.LineBreaker::hyphenCharacter($style);
                // The hyphen is shown once, however often the line is trimmed
                unset($style['-renderer-soft-hyphen']);
                $style = $this->units->shared($style);
            } elseif ($trimmed === $text) {
                $empty = $trims && '' === $text;
                $hyphen = $hyphen && $empty;

                return [$fragment, $empty];
            }
            // Like Chrome, spaces that hang after a soft hyphen of their text leave it at the end of the line, where it
            // shows its hyphen: the fragment before them then needs the same text
            if ($hyphen = !isset($hyphenated) && $hyphen && '' === $trimmed && self::breaksInsideText($fragment, $spaces, $break)) {
                $spaces = $fragment->node;
            }
            $text = $hyphenated ?? $trimmed;
            $font = $this->units->font($style, []);
            $own = $this->units->measureText($fragment->text, $font)->width;
            if (isset($hyphenated) || '' === $text || abs($width - $own) <= 1e-9) {
                $width = $this->units->measureText($text, $font)->width;
            } else {
                // A part of a text that has the width it takes in the text item of its line takes it without its spaces,
                // with the kerning of the texts around it
                $prefix = BlockFlowLayout::partPrefix(self::sameTextBefore($fragment->node, $line, $order, $before), $fragment->text);
                $width = max(0.0, $this->units->measureText($prefix.$text, $font)->width - ('' === $prefix ? $own : $this->units->measureText($prefix.$fragment->text, $font)->width) + $width);
            }
            // Like Chrome, the spaces that hang at a wrap are still shaped with the text: its last word keeps their kerning
            if ($wraps && !isset($hyphenated) && '' !== $text && 0.0 === $font->letterSpacing && !isset($style['-renderer-soft-hyphen'])) {
                $word = substr($text, (int) strrpos(' '.$text, ' '));
                // A layout unit is left to the rounding of the text in its run
                if (($word !== $text || $fragment->node instanceof \Dom\Text && str_starts_with($this->units->runText($fragment->node), mb_strtolower($text))) && abs($share = $this->units->runKerning('', $word, ' ', $font) ?? 0.0) > 1 / 64 + 1e-9) {
                    $width += $share;
                }
            }
            $empty = '' === $text;
            if (null !== $run) {
                if (\strlen($trimmed) < \strlen($fragment->text)) {
                    // The trimmed spaces leave the run
                    $run = $run->slice(0, preg_match_all('/\X/u', $trimmed));
                }
                if (isset($hyphenated)) {
                    // The hyphen maps to the end of the source text, as the hyphen of a break inside the text does
                    $offsets = $run->sourceOffsets ?? range($run->start, $run->end);
                    $offsets[] = $run->end;
                    $positions = null === $run->caretPositions ? null : [...$run->caretPositions, $width];
                    $run = new TextRun($run->start, $run->end, $run->selection, $offsets, $positions);
                }
            }
        } else {
            $empty = true;
            $changed = false;
            for ($index = \count($children) - 1; $index >= 0; --$index) {
                $child = $children[$index];
                if (null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style) || 'none' !== ($child->style['float'] ?? 'none')) {
                    continue;
                }
                // A box around the text alone is where the text is on the line
                [$children[$index], $empty] = 1 === \count($children) ? $this->trimLineEnd($host, $child, $hyphen, $trims, $spaces, $break, $padded, $line, $order, $before) : $this->trimLineEnd($host, $child, $hyphen, $trims, $spaces, $break, $padded, $children, null, $index);
                $changed = $changed || $children[$index] !== $child;
                if (!$empty) {
                    break;
                }
            }
            // Like Chrome, an inline box with nothing in it lets the spaces before it be trimmed, whatever its padding and borders
            if (!$changed) {
                return [$fragment, $empty];
            }
            // and moves back as far as they, as on the line (trimLine())
            for ($shift = 0.0, $index = max(0, $index); $index < \count($children); ++$index) {
                // with the placeholders of the absolutely positioned boxes after them
                if (0.0 !== $shift && (self::holdsNothing($children[$index]) || null === $children[$index]->topLayer && Box::isAbsolutelyPositioned($children[$index]->style))) {
                    $children[$index] = $host->translate($children[$index], -$shift, 0.0);
                } else {
                    $shift += self::endEdge($fragment->children[$index]) - self::endEdge($children[$index]);
                }
            }
            if ('auto' === ($style['width'] ?? 'auto') && \in_array($style['min-width'] ?? 'auto', ['auto', '0', '0px'], true)) {
                $right = $fragment->bounds->x;
                foreach ($children as $child) {
                    if ($child->bounds->width > 0 && null === $child->topLayer && !Box::isAbsolutelyPositioned($child->style) && 'none' === ($child->style['float'] ?? 'none')) {
                        $right = max($right, $child->bounds->x + $child->bounds->width);
                    }
                }
                $width = max(0.0, $right - $fragment->bounds->x + (float) ($style['padding-right'] ?? 0) + (float) ($style['border-right-width'] ?? 0));
            }
        }
        $bounds = new Rect($fragment->bounds->x, $fragment->bounds->y, $width, $fragment->bounds->height);

        return [
            new Fragment(
                $fragment->node,
                $bounds,
                $style,
                $text,
                $children,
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
            ),
            $empty && 0.0 === $width,
        ];
    }

    /**
     * Whether trimming the end of a line leaves a fragment as it is and not empty, and shows no hyphen, whatever it is given:
     * an atomic inline, a text that does not end with spaces it trims, or an inline box whose last in-flow child is such.
     * Each line around a box cut at its lines trims its parts again, which the line of the box trimmed first.
     */
    private function settles(Fragment $fragment): bool
    {
        return $this->placements->fragmentFact('settled end', $fragment, function (Fragment $fragment): bool {
            $style = $fragment->style;
            if ('inline' !== ($style['display'] ?? 'inline') || null !== $fragment->image || null !== $fragment->content || null !== $fragment->topLayer) {
                return 'line-break' !== ($style['display'] ?? null);
            }
            if (isset($style['-renderer-soft-hyphen'])) {
                return false;
            }
            if (null !== $fragment->text) {
                return '' !== $fragment->text && !str_ends_with($fragment->text, ' ') || !\in_array($style['white-space'] ?? 'normal', ['normal', 'nowrap', 'pre-line'], true) || null !== $fragment->run && !$fragment->node instanceof \Dom\Text;
            }
            for ($index = \count($fragment->children) - 1; $index >= 0; --$index) {
                $child = LineTranslation::source($fragment->children[$index])[0] ?? $fragment->children[$index];
                if (null === $child->topLayer && !Box::isAbsolutelyPositioned($child->style) && 'none' === ($child->style['float'] ?? 'none')) {
                    return $this->settles($child);
                }
            }

            return false;
        });
    }

    /**
     * A box of a line without content, with no height, at the top of the line, with its in-flow descendants.
     *
     * Like Chrome, a box aligned with the top or bottom of the line goes where its baseline would be from the baseline of
     * the line, the boxes of such a line reaching as far as their glyphs with no line height do, and then by as much as
     * the boxes around it are shifted.
     *
     * @param float                    $offset How much the boxes around the fragment are shifted and relatively positioned down
     * @param array{float, float}|null $extent How far the boxes of the line reach above and below its baseline, or null for a line without a strut
     */
    private function flattened(FormattingContextHostInterface $host, Fragment $fragment, float $top, float $lineTop, float $offset, ?array $extent): Fragment
    {
        $verticalAlign = $fragment->style['vertical-align'] ?? 'baseline';
        if (null !== $extent && \in_array($verticalAlign, ['top', 'bottom'], true) && self::boxOfLine($fragment)) {
            $top = $lineTop + $offset + $this->zeroLineAscent($fragment->style) + ('top' === $verticalAlign ? -$extent[0] : $extent[1]);
        }
        // A shifted or relatively positioned box keeps its offset, as in Chrome
        $shift = (float) ($fragment->style['-renderer-relative-y'] ?? 0.0) - (float) ($fragment->style['-renderer-baseline-applied'] ?? 0.0);
        $top += $shift;
        if (0.0 !== $fragment->bounds->y - $top) {
            $fragment = $host->translate($fragment, 0.0, $top - $fragment->bounds->y);
        }
        $children = [];
        foreach ($fragment->children as $child) {
            $children[] = null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style) || 'none' !== ($child->style['float'] ?? 'none') ? $child : $this->flattened($host, $child, $top, $lineTop, $offset + $shift, $extent);
        }

        // Nor has it a content area, as Chrome gives it no client rect height
        return $fragment->with(new Rect($fragment->bounds->x, $top, $fragment->bounds->width, 0.0), isset($fragment->style['-renderer-content-area']) ? array_diff_key($fragment->style, ['-renderer-content-area' => true]) : null, $children);
    }

    /**
     * How far the strut and the inline boxes on the baseline of a line without content reach above and below it, with
     * their glyphs and no line height: an inline box that holds a box aligned with the top or bottom of the line reaches
     * down to its own baseline at least.
     *
     * @param list<int>            $indices
     * @param array<int, Fragment> $children
     *
     * @return array{float, float}
     */
    private function emptyLineExtent(array $indices, array $children, FontStyle $font): array
    {
        $ascent = $this->zeroLineAscent(null, $font);
        $extent = [$ascent, -$ascent];
        $pending = \array_map(static fn (int $index): array => [$children[$index], 0.0], $indices);
        while (null !== [$fragment, $raised] = array_pop($pending)) {
            if (!self::boxOfLine($fragment) || \in_array($fragment->style['vertical-align'] ?? 'baseline', ['top', 'bottom'], true)) {
                continue;
            }
            $raised += (float) ($fragment->style['-renderer-baseline-applied'] ?? 0.0);
            $ascent = $this->zeroLineAscent($fragment->style);
            $holdsAligned = array_any($fragment->children, static fn (Fragment $child): bool => \in_array($child->style['vertical-align'] ?? 'baseline', ['top', 'bottom'], true));
            $extent = [max($extent[0], $ascent + $raised), max($extent[1], ($holdsAligned ? 0.0 : -$ascent) - $raised)];
            foreach ($fragment->children as $child) {
                $pending[] = [$child, $raised];
            }
        }

        return $extent;
    }

    /**
     * How far the glyphs of a font reach above the baseline with no line height, rounded as Chrome rounds them.
     *
     * @param array<string, string>|null $style
     */
    private function zeroLineAscent(?array $style, ?FontStyle $font = null): float
    {
        $metrics = $this->units->measureText('', $font ?? $this->units->font($style ?? [], []));
        [$ascent, $descent] = [round($metrics->ascent), round($metrics->descent)];

        return $ascent + floor(-($ascent + $descent) / 2);
    }

    /**
     * Whether a fragment is a part of an inline box that is not atomic.
     */
    private static function boxOfLine(Fragment $fragment): bool
    {
        return null === $fragment->text && !self::atomic($fragment);
    }

    private static function atomic(Fragment $fragment): bool
    {
        return 'inline' !== ($fragment->style['display'] ?? 'inline') || null !== $fragment->image || null !== $fragment->content || '1' === ($fragment->style['-renderer-replaced'] ?? null) || '1' === ($fragment->style['-renderer-atomic-inline'] ?? null);
    }

    /**
     * Whether a fragment of a line holds text other than collapsible spaces outside its atomic inlines, or is an inline
     * box with an inline padding or border, which keep their line height in quirks mode.
     */
    private function holdsText(Fragment $fragment, float $width): bool
    {
        if (self::atomic($fragment) || null !== $fragment->topLayer || Box::isAbsolutelyPositioned($fragment->style) || 'none' !== ($fragment->style['float'] ?? 'none')) {
            return false;
        }
        if (null !== $fragment->text) {
            return '' !== trim($fragment->text, " \t\n\r\f") || \in_array($fragment->style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && '' !== $fragment->text && "\n" !== $fragment->text;
        }
        if ($this->inlineChrome($fragment->style, $width)) {
            return true;
        }

        return array_any($fragment->children, fn (Fragment $child): bool => $this->holdsText($child, $width));
    }

    /**
     * Whether a fragment is or holds an atomic inline in the flow, looked for once per fragment in a pass, not again for
     * each inline box around it.
     */
    private function holdsAtomic(Fragment $fragment): bool
    {
        return $this->placements->holdsAtomic($fragment, fn (): bool => $this->findsAtomic($fragment));
    }

    private function findsAtomic(Fragment $fragment): bool
    {
        if (null !== $fragment->topLayer || Box::isAbsolutelyPositioned($fragment->style) || 'none' !== ($fragment->style['float'] ?? 'none')) {
            return false;
        }

        return self::atomic($fragment) || array_any($fragment->children, $this->holdsAtomic(...));
    }

    /**
     * @param array<string, string> $style
     */
    private function inlineChrome(array $style, float $width): bool
    {
        // Most inline boxes have no inline padding nor borders
        if (array_all(array_intersect_key($style, self::INLINE_CHROME), static fn (string $value): bool => \in_array($value, ['0', '0px', 'none'], true))) {
            return false;
        }
        $font = $this->units->font($style, []);
        $padding = $this->units->edges($style, 'padding', $width, $font);
        $borders = $this->units->borders($style, $width, $font);

        return 0.0 !== $padding[1] || 0.0 !== $padding[3] || 0.0 !== $borders[1] || 0.0 !== $borders[3];
    }

    /**
     * The ascent and descent above and below a baseline of an inline box of a line without text of its own: those of
     * its line height when it holds text, else of the atomic inlines and inline boxes with text, inline padding or
     * borders in it, or null when it holds none.
     *
     * @return array{float, float}|null
     */
    private function quirkyExtent(Fragment $fragment, float $baseline, float $width): ?array
    {
        $extent = null;
        foreach ($fragment->children as $child) {
            // What the box passes on to the line is aligned with it, not with the box
            if (null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style) || 'none' !== ($child->style['float'] ?? 'none') || isset($child->style['-renderer-aligned-extent'])) {
                continue;
            }
            if (null !== $child->text) {
                if (!$this->holdsText($child, $width)) {
                    continue;
                }

                // Its line height spans the rest
                return self::lineExtent($fragment, $baseline);
            }
            // A relative offset moves the box after the line is laid out
            $at = $baseline + (float) ($child->style['-renderer-relative-y'] ?? 0.0);
            if (self::atomic($child)) {
                $inner = [$at - $child->bounds->y, $child->bounds->y + $child->bounds->height - $at];
            } else {
                $inner = $this->inlineChrome($child->style, $width) ? self::lineExtent($child, $at) : $this->quirkyExtent($child, $at, $width);
            }
            if (null !== $inner) {
                $extent = null === $extent ? $inner : [max($extent[0], $inner[0]), max($extent[1], $inner[1])];
            }
        }

        return $extent;
    }

    /**
     * The line metrics of an item of a line, as align() takes them, or null when it is none of the line: like Chrome in
     * quirks mode, an inline box without text or inline padding and borders is only as tall as what it holds, as spaces
     * are nothing. Without anything, a box aligned with the top or bottom of the line is a point at its baseline.
     *
     * @param array{float, float, float, string, float, float, float, float, float} $item
     * @param \Dom\Node|null                                                        $break The forced break that ends the line
     *
     * @return array{float, float, float, string, float, float, float, float, float}|null
     */
    public function quirkyItem(Fragment $fragment, array $item, float $width, ?\Dom\Node $break = null): ?array
    {
        // The shape of a disc, circle or square marker stands for a glyph of the font of the marker, as Chrome draws it: the
        // strut of the line of the marker is its line height
        if (isset($fragment->style['-renderer-marker-symbol'])) {
            return null;
        }
        // A box with text of its own keeps its line height, and so does a marker, which Chrome draws as text, and a box
        // that holds the forced break that ends the line, which gives the box it is in the metrics of a text
        if (!$this->quirks || 'marker' === $fragment->pseudoElement || null !== $break && null !== $fragment->node && $fragment->node !== $break && $fragment->node->contains($break) || self::atomic($fragment) || $this->inlineChrome($fragment->style, $width) || $this->ownText($fragment, $width)
            || array_any($fragment->children, fn (Fragment $child): bool => $this->ownText($child, $width))) {
            return $item;
        }
        if (null === $extent = $this->quirkyExtent($fragment, $fragment->bounds->y + $item[0] - $item[5], $width) ?? (\in_array($item[3], ['top', 'bottom'], true) ? [0.0, 0.0] : null)) {
            return null;
        }
        $item[7] = $extent[0] - $item[0];
        $item[8] = $extent[1] - $item[4] + $item[0];

        return $item;
    }

    /**
     * Like Chrome, the boxes aligned with the top or bottom of a line go to the top or bottom of the line height of every
     * inline box of the line with a box of its own that holds something: of one that quirks mode leaves out of the line
     * too, and of one in a box so aligned, where it is before that box is aligned.
     *
     * @param array{0: float, 1: float, 2: float, 3?: bool}                                          $line
     * @param array<array{0: string, 1: float, 2: float, 3?: float, 4?: float, 5?: float, 6?: bool}> $groups
     * @param list<int>                                                                              $content
     * @param array<int, Fragment>                                                                   $children
     * @param array<int, array{float, float, float, string, float, float, float, float, float}>      $items
     * @param array<string, string>                                                                  $style
     *
     * @return array{0: float, 1: float, 2: float, 3?: bool}
     */
    private function alignedEdges(array $line, array $groups, array $content, array $children, array $items, array $style, float $width): array
    {
        $reach = [$line[0], $line[1]];
        foreach ($content as $index) {
            $reach = $this->lineReach($children[$index], $items[$index], $style, $reach, $width);
        }

        return self::raisedLine($line, array_column($groups, 0), $reach);
    }

    /**
     * How far the line heights of the boxes of an item of a line reach above and below its baseline, with the reach given,
     * for the boxes aligned with the top or bottom of the line.
     *
     * @param array{float, float, float, string, float, float, float, float, float} $item  Its line metrics before quirkyItem()
     * @param array<string, string>                                                 $style
     * @param array{float, float}                                                   $reach
     *
     * @return array{float, float}
     */
    public function lineReach(Fragment $fragment, array $item, array $style, array $reach, float $width): array
    {
        if (null !== $fragment->text || self::atomic($fragment)) {
            return $reach;
        }
        $topOrBottom = \in_array($item[3], ['top', 'bottom'], true);

        return $this->boxReach($fragment, $style, $topOrBottom ? 0.0 : $item[2], $reach, !$topOrBottom, $width);
    }

    /**
     * The metrics of a line whose edges go as far as the reach of its boxes where boxes are aligned with them.
     *
     * @param array{0: float, 1: float, 2: float, 3?: bool} $line
     * @param list<string>                                  $alignments The alignments with the top or bottom of the boxes so aligned
     * @param array{float, float}                           $reach
     *
     * @return array{0: float, 1: float, 2: float, 3?: bool}
     */
    public static function raisedLine(array $line, array $alignments, array $reach): array
    {
        foreach ($alignments as $verticalAlign) {
            $edge = 'top' === $verticalAlign ? 0 : 1;
            $line[$edge] = max($line[$edge], $reach[$edge]);
        }

        return $line;
    }

    /**
     * The metrics of a line, empty as a line without a strut that nothing gave a height.
     *
     * @param array{0: float, 1: float, 2: float, 3?: bool} $line
     *
     * @return array{0: float, 1: float, 2: float, 3?: bool}
     */
    public static function heldLine(array $line): array
    {
        if (-\INF === $line[0] || -\INF === $line[1]) {
            $line[0] = $line[1] = 0.0;
        }

        return $line;
    }

    /**
     * Whether an item of a line is text of the line itself, which gives it its strut in quirks mode.
     */
    public function ownText(Fragment $fragment, float $width): bool
    {
        return (null !== $fragment->text || $fragment->node instanceof \Dom\Text) && $this->holdsText($fragment, $width);
    }

    /**
     * Whether the lines of a block keep their strut without text of their own, in a list item or its marker, or as
     * outside quirks mode.
     */
    public function keepsStrut(Box $box): bool
    {
        return !$this->quirks || 'list-item' === $box->display || 'marker' === $box->pseudoElement;
    }

    /**
     * How far the line heights of an inline box and of the boxes in it that have a box of their own and hold something
     * reach above and below the baseline of the line, which the baseline of the box is the height given above.
     *
     * @param array<string, string> $inherited
     * @param array{float, float}   $reach
     * @param bool                  $counts    Whether the box itself counts, as it is not aligned with the top or bottom of the line
     *
     * @return array{float, float}
     */
    private function boxReach(Fragment $box, array $inherited, float $up, array $reach, bool $counts, float $width): array
    {
        $baseline = null;
        foreach ($box->children as $child) {
            if (null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style) || 'none' !== ($child->style['float'] ?? 'none') || null !== $child->text && !$this->holdsText($child, $width)) {
                continue;
            }
            if ($counts && $this->ownBox($box, $width)) {
                [$ascent, $descent] = $this->lineMetrics->lineStrut($this->units->font($box->style, $inherited));
                $reach = [max($reach[0], $ascent + $up), max($reach[1], $descent - $up)];
                $counts = false;
            }
            // Those passed on to the line are aligned with it already
            if (null === $child->text && !self::atomic($child) && !isset($child->style['-renderer-aligned-extent'])) {
                $baseline ??= $box->bounds->y + LineMetrics::inlineBaselineOffset($box);
                // where it is before its relative offset
                $reach = $this->boxReach($child, $box->style, $up + $baseline - $child->bounds->y + (float) ($child->style['-renderer-relative-y'] ?? 0.0) - LineMetrics::inlineBaselineOffset($child), $reach, !\in_array($child->style['vertical-align'] ?? 'baseline', ['top', 'bottom'], true), $width);
            }
        }

        return $reach;
    }

    /**
     * Whether an inline box has a box of its own on its lines, as in Chrome, which culls one that paints none, nor needs
     * one around its content: an atomic inline, an inline box with a margin, its own vertical alignment or a font of other
     * metrics, or nothing but empty boxes.
     */
    private function ownBox(Fragment $box, float $width): bool
    {
        $style = $box->style;
        if (InlineFormatting::paintsBox($style) || InlineFormatting::hasMargin($style) || 'static' !== ($style['position'] ?? 'static') || 1.0 !== (float) ($style['opacity'] ?? 1) || 'none' !== ($style['transform'] ?? 'none') || 'none' !== ($style['filter'] ?? 'none')) {
            return true;
        }
        foreach ($box->children as $child) {
            if (null === $child->text && (self::atomic($child) || InlineFormatting::hasMargin($child->style) || 'baseline' !== ($child->style['vertical-align'] ?? 'baseline')
                || ($child->style['font-size'] ?? null) !== ($style['font-size'] ?? null) || ($child->style['font-family'] ?? null) !== ($style['font-family'] ?? null))) {
                return true;
            }
        }

        return !$this->holdsText($box, $width) && !$this->holdsAtomic($box);
    }

    /**
     * The ascent and descent above and below a baseline of the line height of an inline box, which its vertical padding
     * and borders overflow.
     *
     * @return array{float, float}
     */
    private static function lineExtent(Fragment $fragment, float $baseline): array
    {
        $top = isset($fragment->style['-renderer-decoration-before']) ? (float) $fragment->style['-renderer-decoration-before'] : LineMetrics::verticalDecoration($fragment, 'top');
        $bottom = isset($fragment->style['-renderer-decoration-after']) ? (float) $fragment->style['-renderer-decoration-after'] : LineMetrics::verticalDecoration($fragment, 'bottom');

        return [$baseline - $fragment->bounds->y - $top, $fragment->bounds->y + $fragment->bounds->height - $bottom - $baseline];
    }

    private function phantomInline(Fragment $fragment, array $inherited, float $width): bool
    {
        if (!\in_array($fragment->style['display'] ?? 'inline', ['inline', 'ruby'], true) || null !== $fragment->image || null !== $fragment->content || null !== $fragment->run?->selection || '' !== ($fragment->text ?? '') || 0.0 !== $fragment->bounds->width || '1' === ($fragment->style['-renderer-replaced'] ?? null) || '1' === ($fragment->style['-renderer-atomic-inline'] ?? null)) {
            return false;
        }
        // A box laid out on its own lines, as a relatively positioned one, holds the line break it ends with; like Chrome, a
        // <wbr> is text, as wide as nothing
        if ('1' === ($fragment->style['-renderer-line-crossed'] ?? null) || InlineFormatting::wordBreak($fragment->node, $fragment->pseudoElement)) {
            return false;
        }
        // Like browsers in quirks and limited-quirks modes, its margins do not give it a line
        $margin = $this->quirks ? [0.0, 0.0, 0.0, 0.0] : $this->units->edges($fragment->style, 'margin', $width, $this->units->font($fragment->style, $inherited));
        if (0.0 !== $margin[1] || 0.0 !== $margin[3]) {
            return false;
        }
        foreach ($fragment->children as $child) {
            if (null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style) || 'none' !== ($child->style['float'] ?? 'none')) {
                continue;
            }
            if (!$this->phantomInline($child, $fragment->style, $width)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a box of these values is in flow and block-level.
     *
     * @param array<string, string> $style
     */
    public static function blockLevel(array $style): bool
    {
        return \in_array($style['display'] ?? 'inline', ['block', 'flow-root', 'list-item', 'table', 'flex', 'grid'], true) && 'none' === ($style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($style);
    }
}
