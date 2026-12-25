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
    private const EDGES = ['margin', 'margin-left', 'margin-right', 'padding', 'padding-left', 'padding-right', 'border-width', 'border-left-width', 'border-right-width'];

    private bool $collectLines = false;
    private bool $quirks = false;
    private int $lineId = 0;
    /** @var \WeakMap<Fragment, string>|null */
    private ?\WeakMap $lineKeys = null;

    public function __construct(private readonly LayoutUnits $units, private readonly LineMetrics $lineMetrics, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly TextMeasurerInterface $textMeasurer, private readonly LayoutBudget $budget, private readonly PlacementMemo $placements = new PlacementMemo())
    {
    }

    /**
     * @param bool $quirks Whether the document is in quirks or limited-quirks mode
     */
    public function reset(bool $quirks = false): void
    {
        $this->quirks = $quirks;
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
     * Joins the parts of an inline box that touch on a line, which the words of a line not merged into one text leave apart,
     * so that the box has one outline, shadow and client rect per line, as in browsers.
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
        $left = min(array_map(static fn (Fragment $part): float => $part->bounds->x, $group));
        $right = max(array_map(static fn (Fragment $part): float => $part->bounds->x + $part->bounds->width, $group));
        // The parts of the inline boxes inside are next to each other now too; a part holding only a break gives none of its marks
        $part = (array_find($group, static fn (Fragment $part): bool => 0.0 !== $part->bounds->width) ?? $first)->with(bounds: new Rect($left, $first->bounds->y, $right - $left, $first->bounds->height), children: $this->joinInlineParts(array_merge(...array_map(static fn (Fragment $part): array => $part->children, $group))));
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
            && 'inline' === ($part->style['display'] ?? null) && ($previous->style === $part->style && $previous->paintOrder === $part->paintOrder || self::breakPart($previous, $part) || self::breakPart($part, $previous)) && '1' !== ($part->style['-renderer-atomic-inline'] ?? null)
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
        // Justification measures the words of the line apart; the lines inside an inline box are kerned in the line around it
        if ('justify' !== $align && $this->textMeasurer instanceof RunContextTextMeasurerInterface && isset($content[1]) && !\in_array($state->box->display, ['inline', 'ruby'], true)) {
            $this->kern($host, $state);
        }
        $width = $state->flowLineWidth;
        $lineTop = $state->innerY + $state->contentHeight;
        $alignment = $trimEnd ? $this->trimLine($state, !$lastLine && !$explicitBreak, $content, $break, $breakBoxes) : $indices;
        // The lines of an inline box are parts of the line around it, which decides whether it is empty
        $phantom = 'inline' !== $state->box->display || $state->holdsFloats || 'none' !== ($style['float'] ?? 'none') || Box::isAbsolutelyPositioned($style);
        foreach ($phantom ? $content : [] as $index) {
            if (!$this->phantomInline($state->children[$index], $style, $width)) {
                $phantom = false;
                break;
            }
        }
        $font = $this->units->font($style, []);
        [$ascent, $descent, $metrics] = $this->lineMetrics->lineStrut($font);
        // Like browsers in quirks and limited-quirks modes, a line without text of its own has no strut, but for a line
        // with nothing else or in a list item: its inline boxes are as tall as their own text, or without text or inline
        // padding and borders, as what they hold
        $quirky = $this->quirks && 'list-item' !== $state->box->display
            && !array_any($content, fn (int $index): bool => (null !== $state->children[$index]->text || $state->children[$index]->node instanceof \Dom\Text) && $this->holdsText($state->children[$index], $width))
            && array_any($content, fn (int $index): bool => $this->holdsAtomic($state->children[$index]) || $this->holdsText($state->children[$index], $width));
        $line = $quirky ? [0.0, 0.0, 0.0] : [$ascent, $descent, 0.0];
        $items = $struts = [];
        if (null !== $break) {
            $items[$break] = $this->lineMetrics->inlineVerticalMetrics($state->children[$break], $font, $metrics, $style);
        }
        foreach ($content as $index) {
            $fragment = $state->children[$index];
            $items[$index] = $this->lineMetrics->inlineVerticalMetrics($fragment, $font, $metrics, $style, $state->inlineMargins[$index] ?? [0.0, 0.0], $explicitBreak && $struts[$index] = $this->phantomInline($fragment, $style, $width));
            if ($quirky && !self::atomic($fragment) && !$this->inlineChrome($fragment, $width) && !\in_array($items[$index][3], ['top', 'bottom'], true)) {
                $baseline = $fragment->bounds->y + $items[$index][0] - $items[$index][5];
                if (null === $extent = $this->quirkyExtent($fragment, $baseline, $width)) {
                    continue;
                }
                $items[$index][7] = $extent[0] - $items[$index][0];
                $items[$index][8] = $extent[1] - $items[$index][4] + $items[$index][0];
            }
            $line = LineMetrics::extendLineMetrics($line, $items[$index]);
            $state->strutless = $state->strutless || $quirky && !$this->phantomInline($fragment, $style, $width);
        }
        $ascent = $line[0];
        $state->lineHeight = $this->lineMetrics->lineBoxHeight($line);
        // Where the line put its items: a relatively positioned one moved away from there
        $at = static fn (int $index): float => $state->children[$index]->bounds->x - InlineFormatting::relativeX($state->children[$index]);
        $left = $alignment ? min(array_map($at, $alignment)) : $at($indices[0]);
        $right = $alignment ? max(array_map(static fn (int $index): float => $at($index) + $state->children[$index]->bounds->width, $alignment)) : $left;
        // The line is aligned as the margin boxes of its items, like Chrome
        [$marginLeft, $marginRight] = [$left, $right];
        if ($alignment && $state->inlineSideMargins) {
            $marginLeft = min(array_map(static fn (int $index): float => $at($index) - ($state->inlineSideMargins[$index][0] ?? 0.0), $alignment));
            $marginRight = max(array_map(static fn (int $index): float => $at($index) + $state->children[$index]->bounds->width + ($state->inlineSideMargins[$index][1] ?? 0.0), $alignment));
        }
        // A lone fragment spaced its own words, unless it holds the parts merged for this line or was laid out unjustified
        if ('justify' === $align && (\count($alignment) > 1 || $alignment && ($state->mergedLine || self::laidOutUnjustified($state->children[$alignment[0]]))) && $width > $marginRight - $marginLeft) {
            $trailingMargin = $marginRight - $right;
            $right = $this->justify($host, $state, $width - $marginRight + $marginLeft);
            $marginRight = $right + $trailingMargin;
        }
        $offset = InlineAlignment::offset($width, $marginRight - $marginLeft, $align, $direction);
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
            $top += (float) ($fragment->style['-renderer-relative-y'] ?? 0);
            // The part of a cut decorated box starts at its content, below the top of the line it was cut from: that line
            // top is the one constrained, so the part keeps the row of the text around it
            $lineBefore = null !== $this->layoutMetrics && isset($fragment->style['-renderer-decoration-before']) && $fragment->children && null === $fragment->text ? (float) $fragment->style['-renderer-decoration-before'] : 0.0;
            $top = null === $this->layoutMetrics ? $top : $this->layoutMetrics->constrainLength($top + $lineBefore, 'inline-baseline-position', true) - $lineBefore;
            $dy = $top - $fragment->bounds->y;
            if (0.0 !== $offset || 0.0 !== $dy) {
                $fragment = 'inline' === $state->box->display ? $host->translateOnInlineLine($fragment, $offset, $dy) : $host->translate($fragment, $offset, $dy);
            }
            if (0.0 !== $shift) {
                // The line keeps its baseline where the shifted fragment's own baseline would be without its shift
                $fragment = $fragment->with(style: array_replace($fragment->style, ['-renderer-baseline-shift' => (string) $shift, '-renderer-baseline-applied' => \sprintf('%.17H', $applied)]));
            }
            $state->children[$index] = $fragment;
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
            $style = 0.0 === $dx && 0.0 === $dy ? null : array_replace($fragment->style, ['-renderer-relative-x' => (string) $dx, '-renderer-relative-y' => (string) $dy]);
            $state->children[$break] = $fragment->with(bounds: new Rect($fragment->bounds->x + $dx, $top, 0.0, $fragment->bounds->height), style: $style);
        } elseif (null !== $break && $quirky) {
            // Like Chrome, a forced break gives no strut to a line without one, and sits on its baseline with no height
            $fragment = $state->children[$break];
            $top = $lineTop + $ascent;
            $top = null === $this->layoutMetrics ? $top : $this->layoutMetrics->constrainLength($top, 'inline-baseline-position', true);
            $state->children[$break] = $fragment->with(new Rect($fragment->bounds->x, $top, 0.0, 0.0), array_diff_key($fragment->style, ['-renderer-text-hit-top' => true, '-renderer-text-hit-height' => true]));
        }
        if ($state->initialIndices) {
            $this->lowerInitialLetters($host, $state);
        }
        // An otherwise empty line has no flow height; retain its source fragments and painting.
        if ($phantom && !$explicitBreak) {
            $state->lineHeight = 0.0;
            // Like Chrome, its boxes have no height either, and sit below the margin before them
            $top = null !== $state->pendingMargin ? max($lineTop, $state->innerY + $state->marginBase + $state->pendingMargin->value()) : $lineTop;
            foreach ($indices as $index) {
                $state->children[$index] = self::flattened($host, $state->children[$index], $top);
            }
        }
        // The lines of an inline box are put in visual order with the line around them, but for a marker, out of it
        if ((!\in_array($state->box->display, ['inline', 'ruby'], true) || 'marker' === $state->box->pseudoElement) && !($state->mergesParts ??= InlineFormatting::keepsSourceOrder($state->box, $style['direction'] ?? 'ltr'))) {
            $indices = $this->bidiOrder($host, $state, $direction, $width, $marginRight - $marginLeft, $align);
            // Like Chrome, a forced break ends the paragraph of the algorithm
            if ($explicitBreak) {
                $state->bidiContext = [];
            }
        }
        if ($this->collectLines) {
            $this->recordLineKeys($state, $indices, \sprintf('%.17H', $lineTop + $ascent).'#'.++$this->lineId);
        }
        $state->inlineGroup = [];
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
     * Gives the texts of the line that continue one shaped run their advances in it.
     */
    private function kern(FormattingContextHostInterface $host, BlockFlowState $state): void
    {
        $line = [];
        $indices = $state->inlineGroup;
        // The box of the forced break that ends the line is not kerned, but follows the end of the line
        $break = 'line-break' === ($state->children[$indices[\count($indices) - 1]]->style['display'] ?? null) ? array_pop($indices) : null;
        foreach ($indices as $index) {
            $line[] = $state->children[$index];
        }
        $font = function (Fragment $fragment): ?array {
            // A text without right-to-left letters is shaped in a left-to-right run, in a right-to-left paragraph too
            $font = LineBreaker::paragraphFont($this->units->font($fragment->style, []), 'ltr');
            if (0.0 !== $font->letterSpacing || preg_match('/[\p{Hebrew}\p{Arabic}\p{Syriac}\p{Thaana}\p{Nko}\p{Samaritan}\p{Mandaic}\x{200F}\x{202B}\x{202E}\x{2067}]/u', (string) $fragment->text) || null === $key = $this->units->fontKey($font)) {
                return null;
            }

            return [$font, $key];
        };
        $kerned = InlineKerning::apply($line, $font, $this->units->runKerning(...), $host->translate(...), $this->units->runText(...));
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
     * Applies the shifts that floats entering the line gave to its earlier runs.
     */
    private function shiftFloatLine(FormattingContextHostInterface $host, BlockFlowState $state): void
    {
        foreach ($state->inlineGroup as $index) {
            $dx = $state->floatLineShift - ($state->inlineOffsets[$index] ?? 0.0);
            if (0.0 !== $dx) {
                $state->children[$index] = $host->translate($state->children[$index], $dx, 0.0);
            }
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
    private function trimLine(BlockFlowState $state, bool $wrapped, array $alignment, ?int $break, ?array $breakBoxes): array
    {
        $indices = $state->inlineGroup;
        $ends = null === $break ? [] : array_map(static fn (int $index): float => self::endEdge($state->children[$index]), $alignment);
        foreach (array_reverse(array_keys($alignment)) as $tail) {
            $index = $indices[$tail];
            [$state->children[$index], $empty] = $this->trimLineEnd($state->children[$index], $wrapped, true, $spaces, $breakBoxes);
            if (!$empty) {
                break;
            }
            unset($alignment[$tail]);
        }
        // A forced break ends the line where the spaces trimmed before it began
        if ($ends) {
            $trimmed = 0.0;
            foreach ($ends as $tail => $end) {
                $trimmed += $end - self::endEdge($state->children[$indices[$tail]]);
            }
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
        $line = array_map(static fn (int $index): Fragment => $state->children[$index], $state->inlineGroup);
        $kerning = function (string $previous, string $text, string $next, Fragment $fragment) use ($fonts): ?float {
            $fonts[$fragment] ??= $this->units->font($fragment->style, []);

            return $this->units->runKerning($previous, $text, $next, $fonts[$fragment], false);
        };
        $line = InlineJustification::apply($line, $free, $measure, $host->translate(...), fn (array $lengths): array => $this->units->distribute($lengths, false), $this->budget->justificationFragments, $state->style['text-justify'] ?? 'auto', $kerning);
        foreach ($state->inlineGroup as $index => $child) {
            $state->children[$child] = $line[$index];
        }

        return max(array_map(static fn (Fragment $fragment): float => $fragment->bounds->x - InlineFormatting::relativeX($fragment) + $fragment->bounds->width, $line));
    }

    /**
     * Lowers the initial letters of the line below the ruby annotations over its baseline.
     */
    private function lowerInitialLetters(FormattingContextHostInterface $host, BlockFlowState $state): void
    {
        $first = $state->children[$state->inlineGroup[0]];
        while (null === $first->text && $first->children) {
            $first = $first->children[0];
        }
        $baseline = $first->bounds->y + (float) ($first->style['-renderer-baseline'] ?? $first->bounds->height);
        $annotationHeight = 0.0;
        $pending = array_map(static fn (int $index): Fragment => $state->children[$index], $state->inlineGroup);
        while ($pending) {
            $part = array_pop($pending);
            if ('ruby-pair' === ($part->style['display'] ?? null) && $part->children) {
                $base = $part->children[0];
                $baseBaseline = $base->bounds->y + LineMetrics::inlineBaselineOffset($base);
                if (abs($baseBaseline - $baseline) <= 8 * \PHP_FLOAT_EPSILON * max(1.0, abs($baseline), abs($baseBaseline))) {
                    $annotationHeight = max($annotationHeight, $base->bounds->y - $part->bounds->y);
                }
            } else {
                array_push($pending, ...$part->children);
            }
        }
        foreach ($state->initialIndices as $index) {
            $state->children[$index] = $host->translate($state->children[$index], 0.0, $annotationHeight);
        }
        $state->initialIndices = [];
    }

    /**
     * Puts the line in visual order, and returns its indices, with the parts it added.
     *
     * @return list<int>
     */
    private function bidiOrder(FormattingContextHostInterface $host, BlockFlowState $state, string $direction, float $room, float $content, string $align): array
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
        $parts = array_map(static fn (int $index): Fragment => $state->children[$index], $indices);
        // Blocks bound the paragraphs of the algorithm
        for ($index = $state->bidiContextEnd; $state->bidiContext && $index < $indices[0]; ++$index) {
            $child = $state->children[$index];
            if (null === $child->topLayer && 'none' === ($child->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($child->style)) {
                $state->bidiContext = [];
            }
        }
        $state->bidiContextEnd = \count($state->children);
        $ordered = InlineBidi::apply($parts, 'rtl' === $direction ? 1 : 0, $style['unicode-bidi'] ?? 'normal', $state->bidiContext, $measure, $edges, $host->translate(...), $this->budget->inlineFragments, static fn (): array => $state->bidiParagraph ??= InlineBidi::paragraph($state->box));
        if (null === $ordered) {
            return $indices;
        }
        [$ordered, $growth] = $ordered;
        // Runs measured apart may make the line wider or narrower: it is aligned again
        $shift = 0.0 === $growth ? 0.0 : InlineAlignment::offset($room, $content + $growth, $align, $direction) - InlineAlignment::offset($room, $content, $align, $direction);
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
        $pending = array_map(static fn (int $index): Fragment => $state->children[$index], $indices);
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
     *
     * @return array{Fragment, bool} The formatted fragment and whether its collapsible tail is empty
     */
    private function trimLineEnd(Fragment $fragment, bool &$hyphen, bool $trims = true, ?\Dom\Node &$spaces = null, ?array $break = null, bool $padded = false): array
    {
        $style = $fragment->style;
        // A forced break, in a part of a decorated box too, ends the line after the spaces it trims
        if ('line-break' === ($style['display'] ?? null)) {
            return [$fragment, true];
        }
        if ('inline' !== ($style['display'] ?? 'inline') || null !== $fragment->image || null !== $fragment->content || null !== $fragment->topLayer) {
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
            $metrics = $this->units->measureText($text, $this->units->font($style, []));
            $width = $metrics->width;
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
                [$children[$index], $empty] = $this->trimLineEnd($child, $hyphen, $trims, $spaces, $break, $padded);
                $changed = $changed || $children[$index] !== $child;
                if (!$empty) {
                    break;
                }
            }
            if (!$changed) {
                return [$fragment, $empty && 0.0 === $width];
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
     * A box of a line without content, with no height, at the top of the line, with its in-flow descendants.
     */
    private static function flattened(FormattingContextHostInterface $host, Fragment $fragment, float $top): Fragment
    {
        // A shifted or relatively positioned box keeps its offset, as in Chrome
        $top += (float) ($fragment->style['-renderer-relative-y'] ?? 0.0) - (float) ($fragment->style['-renderer-baseline-applied'] ?? 0.0);
        if (0.0 !== $fragment->bounds->y - $top) {
            $fragment = $host->translate($fragment, 0.0, $top - $fragment->bounds->y);
        }
        $children = [];
        foreach ($fragment->children as $child) {
            $children[] = null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style) || 'none' !== ($child->style['float'] ?? 'none') ? $child : self::flattened($host, $child, $top);
        }

        // Nor has it a content area, as Chrome gives it no client rect height
        return $fragment->with(new Rect($fragment->bounds->x, $top, $fragment->bounds->width, 0.0), isset($fragment->style['-renderer-content-area']) ? array_diff_key($fragment->style, ['-renderer-content-area' => true]) : null, $children);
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
        if ($this->inlineChrome($fragment, $width)) {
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

    private function inlineChrome(Fragment $fragment, float $width): bool
    {
        // Most inline boxes have no inline padding nor borders
        if (array_all(array_intersect_key($fragment->style, self::INLINE_CHROME), static fn (string $value): bool => \in_array($value, ['0', '0px', 'none'], true))) {
            return false;
        }
        $font = $this->units->font($fragment->style, []);
        $padding = $this->units->edges($fragment->style, 'padding', $width, $font);
        $borders = $this->units->borders($fragment->style, $width, $font);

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
            if (null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style) || 'none' !== ($child->style['float'] ?? 'none')) {
                continue;
            }
            if (null !== $child->text) {
                if (!$this->holdsText($child, $width)) {
                    continue;
                }

                // Its line height spans the rest
                return self::lineExtent($fragment, $baseline);
            }
            if (self::atomic($child)) {
                $inner = [$baseline - $child->bounds->y, $child->bounds->y + $child->bounds->height - $baseline];
            } else {
                $inner = $this->inlineChrome($child, $width) ? self::lineExtent($child, $baseline) : $this->quirkyExtent($child, $baseline, $width);
            }
            if (null !== $inner) {
                $extent = null === $extent ? $inner : [max($extent[0], $inner[0]), max($extent[1], $inner[1])];
            }
        }

        return $extent;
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
        if ('inline' !== ($fragment->style['display'] ?? 'inline') || null !== $fragment->image || null !== $fragment->content || null !== $fragment->run?->selection || '' !== ($fragment->text ?? '') || 0.0 !== $fragment->bounds->width || '1' === ($fragment->style['-renderer-replaced'] ?? null) || '1' === ($fragment->style['-renderer-atomic-inline'] ?? null)) {
            return false;
        }
        // A box laid out on its own lines, as a relatively positioned one, holds the line break it ends with; like Chrome, a
        // <wbr> is text, as wide as nothing
        if ('1' === ($fragment->style['-renderer-line-crossed'] ?? null) || InlineFormatting::wordBreak($fragment->node, $fragment->pseudoElement)) {
            return false;
        }
        $margin = $this->units->edges($fragment->style, 'margin', $width, $this->units->font($fragment->style, $inherited));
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
