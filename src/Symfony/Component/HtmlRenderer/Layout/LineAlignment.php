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

use Symfony\Component\HtmlRenderer\Content\FragmentableContentInterface;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;

/**
 * Aligns the inline fragments of a finished line box of a block flow.
 *
 * @internal
 */
final class LineAlignment
{
    private bool $collectLines = false;
    private int $lineId = 0;
    /** @var \WeakMap<Fragment, string>|null */
    private ?\WeakMap $lineKeys = null;

    public function __construct(private readonly LayoutUnits $units, private readonly LineMetrics $lineMetrics, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly TextMeasurerInterface $textMeasurer, private readonly LayoutBudget $budget)
    {
    }

    public function reset(): void
    {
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
        // The parts of the inline boxes inside are next to each other now too
        $part = $first->with(bounds: new Rect($left, $first->bounds->y, $right - $left, $first->bounds->height), children: $this->joinInlineParts(array_merge(...array_map(static fn (Fragment $part): array => $part->children, $group))));
        if (null !== $key = $this->lineKeys[$first] ?? null) {
            $this->lineKeys[$part] = $key;
        }

        return $part;
    }

    /**
     * Whether two parts of the same inline box, with nothing of their own to place apart, touch on a line.
     */
    private static function adjoins(Fragment $previous, Fragment $part): bool
    {
        return $previous->node === $part->node && $part->node instanceof \Dom\Element && null === $part->text && null === $previous->text && $previous->pseudoElement === $part->pseudoElement
            && 'inline' === ($part->style['display'] ?? null) && $previous->style === $part->style && '1' !== ($part->style['-renderer-atomic-inline'] ?? null)
            && null === $part->image && null === $part->content && null === $part->scroll && null === $part->transform && null === $part->topLayer && null === $part->borderImage && null === $part->clip && null === $part->mask
            && null === $previous->image && null === $previous->content && null === $previous->scroll && null === $previous->transform && null === $previous->topLayer && null === $previous->borderImage && null === $previous->clip && null === $previous->mask
            && $previous->backgrounds == $part->backgrounds && $previous->paintOrder === $part->paintOrder
            && abs($previous->bounds->y - $part->bounds->y) < 1e-6 && abs($previous->bounds->height - $part->bounds->height) < 1e-6
            && (abs($previous->bounds->x + $previous->bounds->width - $part->bounds->x) < 1e-6 || abs($part->bounds->x + $part->bounds->width - $previous->bounds->x) < 1e-6);
    }

    public function align(FormattingContextHost $host, BlockFlowState $state, bool $trimEnd, bool $lastLine, bool $explicitBreak = false, ?Box $paragraph = null): void
    {
        $indices = $state->inlineGroup;
        if (!$indices) {
            $state->inlineMargins = [];
            $state->inlineOffsets = [];
            $state->floatLineShift = 0.0;

            return;
        }
        if ($state->inlineOffsets || 0.0 !== $state->floatLineShift) {
            $this->shiftFloatLine($host, $state);
        }
        $style = $state->style;
        $width = $state->flowLineWidth;
        $lineTop = $state->innerY + $state->contentHeight;
        $alignment = $trimEnd ? $this->trimLine($state) : $indices;
        $phantom = true;
        foreach ($indices as $index) {
            if (!$this->phantomInline($state->children[$index], $style, $width)) {
                $phantom = false;
                break;
            }
        }
        $font = $this->units->font($style, []);
        [$ascent, $descent, $metrics] = $this->lineMetrics->lineStrut($font);
        $line = [$ascent, $descent, 0.0];
        $items = [];
        foreach ($indices as $index) {
            $items[$index] = $this->lineMetrics->inlineVerticalMetrics($state->children[$index], $font, $metrics, $style, $state->inlineMargins[$index] ?? [0.0, 0.0], $explicitBreak && $this->phantomInline($state->children[$index], $style, $width));
            $line = LineMetrics::extendLineMetrics($line, $items[$index]);
        }
        $ascent = $line[0];
        $state->lineHeight = $this->lineMetrics->lineBoxHeight($line);
        $left = $alignment ? min(array_map(static fn (int $index): float => $state->children[$index]->bounds->x, $alignment)) : $state->children[$indices[0]]->bounds->x;
        $right = $alignment ? max(array_map(static fn (int $index): float => $state->children[$index]->bounds->x + $state->children[$index]->bounds->width, $alignment)) : $left;
        $direction = $style['direction'] ?? 'ltr';
        foreach ($indices as $index) {
            if (isset($state->children[$index]->style['-renderer-paragraph-direction'])) {
                $direction = $state->children[$index]->style['-renderer-paragraph-direction'];
                break;
            }
        }
        $align = self::textAlign($style, $lastLine);
        // A lone fragment spaced its own words, unless it holds the parts merged for this line
        if ('justify' === $align && (\count($alignment) > 1 || $alignment && $state->mergedLine) && $width > $right - $left) {
            $right = $this->justify($host, $state, $width - $right + $left);
        }
        if (null !== $paragraph && 'rtl' === $direction) {
            $this->reverseAtomicLine($host, $paragraph, $state, $left, $right, $width);
        }
        if (isset($style['-renderer-preserved-breaks']) && 'rtl' === $direction) {
            $this->reverseTabSegments($host, $state, $left, $right);
        }
        $offset = InlineAlignment::offset($width, $right - $left, $align, $direction);
        foreach ($indices as $index) {
            $fragment = $state->children[$index];
            [$baseline, $shift, $applied, $verticalAlign, , $marginTop, $marginBottom] = $items[$index];
            $top = match ($verticalAlign) {
                'top' => $lineTop + $marginTop + $items[$index][7],
                'bottom' => $lineTop + ($state->lineHeight - $fragment->bounds->height - $marginBottom) - $items[$index][8],
                default => $lineTop + ($ascent - $baseline - $applied + $marginTop),
            };
            $top += (float) ($fragment->style['-renderer-relative-y'] ?? 0);
            $top = $this->layoutMetrics?->constrainLength($top, 'inline-baseline-position', true) ?? $top;
            $dy = $top - $fragment->bounds->y;
            if (0.0 !== $offset || 0.0 !== $dy) {
                $fragment = $host->translate($fragment, $offset, $dy);
            }
            if (0.0 !== $shift) {
                $fragment = $fragment->with(style: array_replace($fragment->style, ['-renderer-baseline-shift' => (string) $shift]));
            }
            $state->children[$index] = $fragment;
        }
        if ($state->initialIndices) {
            $this->lowerInitialLetters($host, $state);
        }
        // An otherwise empty line has no flow height; retain its source fragments and painting.
        if ($phantom && !$explicitBreak) {
            $state->lineHeight = 0.0;
        }
        if ('rtl' === $direction && \in_array($style['unicode-bidi'] ?? 'normal', ['normal', 'isolate'], true) && $this->textMeasurer instanceof TextRunMeasurerInterface && isset($style['-renderer-inline-run-context'])) {
            $indices = $this->visualOrder($host, $state, $this->textMeasurer, LineBreaker::paragraphFont($font, $direction));
        }
        if ($this->collectLines) {
            $this->recordLineKeys($state, $indices, \sprintf('%.17H', $lineTop + $ascent).'#'.++$this->lineId);
        }
        $state->inlineGroup = [];
        $state->inlineMargins = [];
        $state->mergedLine = false;
    }

    /**
     * Applies the shifts that floats entering the line gave to its earlier runs.
     */
    private function shiftFloatLine(FormattingContextHost $host, BlockFlowState $state): void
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
     * @return array<int, int>
     */
    private function trimLine(BlockFlowState $state): array
    {
        $alignment = $indices = $state->inlineGroup;
        foreach (array_reverse(array_keys($indices)) as $tail) {
            $index = $indices[$tail];
            [$state->children[$index], $empty] = $this->trimLineEnd($state->children[$index]);
            if (!$empty) {
                break;
            }
            unset($alignment[$tail]);
        }

        return $alignment;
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
     * Distributes the free space of the line between its justification opportunities, and returns its new right edge.
     */
    private function justify(FormattingContextHost $host, BlockFlowState $state, float $free): float
    {
        $fonts = new \WeakMap();
        $measure = function (string $text, Fragment $fragment) use ($fonts): TextMetrics {
            $fonts[$fragment] ??= $this->units->font($fragment->style, []);

            return $this->units->measureText($text, $fonts[$fragment]);
        };
        $line = array_map(static fn (int $index): Fragment => $state->children[$index], $state->inlineGroup);
        $line = InlineJustification::apply($line, $free, $measure, $host->translate(...), fn (array $lengths): array => $this->units->distribute($lengths, false), $this->budget->justificationFragments, $state->style['text-justify'] ?? 'auto');
        foreach ($state->inlineGroup as $index => $child) {
            $state->children[$child] = $line[$index];
        }

        return max(array_map(static fn (Fragment $fragment): float => $fragment->bounds->x + $fragment->bounds->width, $line));
    }

    /**
     * Mirrors the segments between the tabs of a right-to-left line with preserved breaks.
     */
    private function reverseTabSegments(FormattingContextHost $host, BlockFlowState $state, float $left, float $right): void
    {
        $segments = [];
        $segment = [];
        $hasTab = false;
        foreach ($state->inlineGroup as $index) {
            if (isset($state->children[$index]->style['-renderer-tab-gap'])) {
                if ($segment) {
                    $segments[] = $segment;
                    $segment = [];
                }
                $segments[] = [$index];
                $hasTab = true;
            } else {
                $segment[] = $index;
            }
        }
        if (!$hasTab) {
            return;
        }
        if ($segment) {
            $segments[] = $segment;
        }
        foreach ($segments as $segment) {
            $segmentLeft = min(array_map(static fn (int $index): float => $state->children[$index]->bounds->x, $segment));
            $segmentRight = max(array_map(static fn (int $index): float => $state->children[$index]->bounds->x + $state->children[$index]->bounds->width, $segment));
            $dx = $left + $right - $segmentRight - $segmentLeft;
            foreach ($segment as $index) {
                $state->children[$index] = $host->translate($state->children[$index], $dx, 0.0);
            }
        }
    }

    /**
     * Lowers the initial letters of the line below the ruby annotations over its baseline.
     */
    private function lowerInitialLetters(FormattingContextHost $host, BlockFlowState $state): void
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
     * Reorders the runs of a right-to-left line visually, and returns the indices of the line, with the parts it added.
     *
     * @return list<int>
     */
    private function visualOrder(FormattingContextHost $host, BlockFlowState $state, TextRunMeasurerInterface $measurer, FontStyle $font): array
    {
        $indices = $state->inlineGroup;
        $style = $state->style;
        $parts = array_map(static fn (int $index): Fragment => $state->children[$index], $indices);
        $ordered = InlineVisualOrder::apply($parts, $font, $measurer, fn (array $values): FontStyle => $this->units->font($values, $style), $host->translate(...), $this->budget->inlineFragments, $state->inlineRunContext);
        foreach ($ordered ?? [] as $offset => $part) {
            if (isset($indices[$offset])) {
                $state->children[$indices[$offset]] = $part;
            } else {
                $indices[] = \count($state->children);
                $state->children[] = $part;
            }
        }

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

    /** @return array{Fragment, bool} The formatted fragment and whether its collapsible tail is empty. */
    private function trimLineEnd(Fragment $fragment): array
    {
        $style = $fragment->style;
        if ('inline' !== ($style['display'] ?? 'inline') || !\in_array($style['white-space'] ?? 'normal', ['normal', 'nowrap', 'pre-line'], true) || null !== $fragment->image || null !== $fragment->content || null !== $fragment->run || null !== $fragment->topLayer || (float) ($style['padding-right'] ?? 0) > 0 || (float) ($style['border-right-width'] ?? 0) > 0) {
            return [$fragment, false];
        }
        $text = $fragment->text;
        $children = $fragment->children;
        $width = $fragment->bounds->width;
        if (null !== $text) {
            $trimmed = rtrim($text, ' ');
            if ($trimmed === $text) {
                return [$fragment, '' === $text];
            }
            $text = $trimmed;
            $width = $this->units->measureText($text, $this->units->font($style, []))->width;
            $empty = '' === $text;
        } else {
            $empty = true;
            $changed = false;
            for ($index = \count($children) - 1; $index >= 0; --$index) {
                $child = $children[$index];
                if (null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style) || 'none' !== ($child->style['float'] ?? 'none')) {
                    continue;
                }
                [$children[$index], $empty] = $this->trimLineEnd($child);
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
                $width = max(0.0, $right - $fragment->bounds->x);
            }
        }
        $bounds = new Rect($fragment->bounds->x, $fragment->bounds->y, $width, $fragment->bounds->height);

        return [new Fragment($fragment->node, $bounds, $style, $text, $children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder), $empty && 0.0 === $width];
    }

    private function phantomInline(Fragment $fragment, array $inherited, float $width): bool
    {
        if ('inline' !== ($fragment->style['display'] ?? 'inline') || null !== $fragment->image || null !== $fragment->content || null !== $fragment->run?->selection || '' !== ($fragment->text ?? '') || 0.0 !== $fragment->bounds->width || '1' === ($fragment->style['-renderer-replaced'] ?? null) || '1' === ($fragment->style['-renderer-atomic-inline'] ?? null)) {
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

    private function reverseAtomicLine(FormattingContextHost $host, Box $paragraph, BlockFlowState $state, float $left, float $right, float $width): void
    {
        $indices = $state->inlineGroup;
        $style = $state->style;
        $bidi = $style['unicode-bidi'] ?? 'normal';
        if (!$indices || !is_finite($left) || !is_finite($right) || $right - $left > $width || 'horizontal-tb' !== ($style['writing-mode'] ?? 'horizontal-tb')
            || !\in_array($style['text-indent'] ?? '0', ['0', '0px'], true) || !\in_array($bidi, ['normal', 'isolate'], true) || 'justify' === ($style['text-align'] ?? 'start') || 'justify' === ($style['text-align-last'] ?? 'auto')
            || 'isolate' !== $bidi && !\in_array($paragraph->display, ['block', 'flow-root', 'list-item', 'inline-block'], true)) {
            return;
        }
        $valid = static function (Box|Fragment $part) use ($paragraph, $bidi): bool {
            $values = $part->style;
            if (null !== $part->topLayer || $part instanceof Fragment && null !== $part->transform || 'static' !== ($values['position'] ?? 'static') || 'none' !== ($values['float'] ?? 'none')
                || array_any(['transform', 'translate', 'rotate', 'scale'], static fn (string $property): bool => 'none' !== ($values[$property] ?? 'none'))
                || 'rtl' !== ($values['direction'] ?? 'rtl') || 'horizontal-tb' !== ($values['writing-mode'] ?? 'horizontal-tb') || !\in_array($values['white-space'] ?? 'normal', ['normal', 'nowrap'], true)
                || 'normal' !== ($values['unicode-bidi'] ?? 'normal') && ($values['unicode-bidi'] !== $bidi || null === $paragraph->node || $part->node !== $paragraph->node || $part->pseudoElement !== $paragraph->pseudoElement)) {
                return false;
            }
            foreach (['margin', 'margin-left', 'margin-right', 'margin-inline', 'margin-inline-start', 'margin-inline-end', 'text-indent'] as $property) {
                if (isset($values[$property]) && !\in_array($values[$property], ['0', '0px'], true)) {
                    return false;
                }
            }

            return true;
        };
        $atomic = 0;
        $run = null;
        $leaf = static function (Fragment $part) use (&$leaf, &$atomic, &$run, $valid): bool {
            if (!$valid($part)) {
                return false;
            }
            if (InlineFormatting::atomicInline($part)) {
                ++$atomic;

                return true;
            }
            if ($part->children) {
                if (null !== $part->text) {
                    return false;
                }
                $start = \INF;
                $end = -\INF;
                foreach ($part->children as $child) {
                    $offset = $child->bounds->x - $part->bounds->x;
                    $start = min($start, $offset);
                    $end = max($end, $offset + $child->bounds->width);
                    if (!$leaf($child)) {
                        return false;
                    }
                }

                return 0.0 === $start && $part->bounds->width === $end;
            }
            if (null === $part->text || '' === $part->text || null !== $run || 0.0 === $part->bounds->width) {
                return false;
            }
            $run = $part->text;

            return true;
        };
        foreach ($indices as $index) {
            if (!$leaf($state->children[$index])) {
                return;
            }
        }
        if (!$atomic || $atomic + (null === $run ? 0 : 1) < 2) {
            return;
        }
        $sourceText = null;
        $source = static function (Box $part) use (&$source, &$sourceText, $valid): bool {
            if ('none' === $part->display) {
                return true;
            }
            if (!$valid($part) || $part->replacedContent instanceof FragmentableContentInterface) {
                return false;
            }
            if (InlineFormatting::atomicInline($part)) {
                return true;
            }
            if (!\in_array($part->display, ['inline', 'contents'], true)) {
                return false;
            }
            $text = $part->text ?? ($part->node instanceof \Dom\Text ? $part->node->textContent : null);
            if (null !== $text && '' !== $text) {
                if (null !== $sourceText || preg_match('/[\x00-\x1f\x{85}\x{2028}-\x{202e}\x{2066}-\x{206f}]/u', $text)) {
                    return false;
                }
                $sourceText = $text;
            }
            foreach ($part->children as $child) {
                if (!$source($child)) {
                    return false;
                }
            }

            return true;
        };
        foreach ($paragraph->children as $child) {
            if (!$source($child)) {
                return;
            }
        }
        if (null !== $paragraph->text || null !== $sourceText && trim(preg_replace('/ +/', ' ', $sourceText)) !== trim($run ?? '') || null === $sourceText && null !== $run) {
            return;
        }
        foreach ($indices as $index) {
            $state->children[$index] = $this->mirrorAtomicPart($host, $state->children[$index], $left, $right);
        }
    }

    private function mirrorAtomicPart(FormattingContextHost $host, Fragment $part, float $left, float $right): Fragment
    {
        $offset = $right - $part->bounds->x - $part->bounds->width - ($part->bounds->x - $left);
        if (InlineFormatting::atomicInline($part) || !$part->children) {
            return 0.0 === $offset ? $part : $host->translate($part, $offset, 0.0);
        }

        return $host->translate($part, $offset, 0.0, fn (Fragment $child): Fragment => $this->mirrorAtomicPart($host, $child, $left, $right));
    }
}
