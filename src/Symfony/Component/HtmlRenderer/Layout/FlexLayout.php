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
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Geometry\Rect;

/**
 * @internal
 */
final class FlexLayout
{
    public function __construct(private readonly LayoutUnits $units, private readonly ?LayoutMetricsInterface $layoutMetrics)
    {
    }

    public function flex(FormattingContextHost $host, Box $owner, array $boxes, float $x, float $y, float $width, float $height, array $style, FontStyle $font, float $verticalChrome, float $gutterBlock = 0.0, ?float $usedContentHeight = null, array $positioned = [], ?ViewportGuess $pastViewport = null): array
    {
        $boxes = $this->flexItems($host, $boxes, $style);
        if (!$boxes) {
            return [[], 0.0];
        }
        $flex = new FlexState(FlexGeometry::ordered($boxes), $style, $width, $height);
        $column = $flex->column;
        $rowGap = FlexGeometry::gap($this->units, $style, false, $width, $font, true);
        $columnGap = FlexGeometry::gap($this->units, $style, true, $width, $font, false);
        $flex->gap = $column ? $rowGap : $columnGap;
        $flex->crossGap = $column ? $columnGap : $rowGap;
        $flex->definiteHeight = FlexGeometry::definiteHeight($this->units, $style, $height, $font, $verticalChrome, $gutterBlock, $usedContentHeight);
        $flex->mainRoom = $column ? $flex->definiteHeight : $width;
        // A container as tall as its items is past the viewport as soon as they are
        $flex->pastViewport = null === $flex->definiteHeight && $flex->horizontalWriting ? $pastViewport : null;
        $this->itemMetrics($host, $flex);
        $flex->mainRoom ??= array_sum(array_column($flex->metrics, 'basis')) + $flex->gap * max(0, \count($flex->boxes) - 1);
        $this->breakLines($flex);
        $this->recordFlexReadingFlow($host, $owner, $flex, $positioned);
        $crossSizes = [];
        $reached = 0.0;
        foreach ($flex->lines as $lineIndex => $line) {
            $crossSizes[$lineIndex] = $this->measureLine($host, $flex, $line, $reached);
            $reached += $crossSizes[$lineIndex] + $flex->crossGap;
        }
        $naturalCross = array_sum($crossSizes) + $flex->crossGap * max(0, \count($flex->lines) - 1);
        $crossRoom = $column ? $width : ($flex->definiteHeight ?? $naturalCross);
        $crossFree = max(0.0, $crossRoom - $naturalCross);
        if ('nowrap' === ($style['flex-wrap'] ?? 'nowrap') || \in_array($style['align-content'] ?? 'normal', ['normal', 'stretch'], true)) {
            foreach ($crossSizes as &$crossSize) {
                $crossSize = 'nowrap' === ($style['flex-wrap'] ?? 'nowrap') ? $crossRoom : $crossSize + $crossFree / \count($flex->lines);
            }
            unset($crossSize);
            $crossFree = 0.0;
        }
        $crossSizes = $this->units->distribute($crossSizes, !$column);
        $contentAlignment = $style['align-content'] ?? 'stretch';
        if ($flex->horizontalWriting) {
            $contentAlignment = match ($contentAlignment) {
                'start' => 'wrap-reverse' === ($style['flex-wrap'] ?? '') ? 'flex-end' : 'flex-start',
                'end' => 'wrap-reverse' === ($style['flex-wrap'] ?? '') ? 'flex-start' : 'flex-end',
                default => $contentAlignment,
            };
        }
        $crossSpaces = FlexGeometry::spaces(\count($flex->lines), $crossFree, $flex->crossGap, $contentAlignment);
        if (null !== $this->layoutMetrics && array_sum($crossSpaces) > 0) {
            $crossSpaces = $this->units->distribute($crossSpaces, !$column);
        }
        $children = [];
        $crossRtl = $flex->horizontalWriting && $column && 'rtl' === ($style['direction'] ?? 'ltr');
        $crossReverse = ('wrap-reverse' === ($style['flex-wrap'] ?? '')) !== $crossRtl;
        $crossAt = 0.0;
        foreach ($flex->lines as $lineIndex => $line) {
            $crossAt += $crossSpaces[$lineIndex];
            $lineCross = $crossSizes[$lineIndex];
            $crossStart = $crossReverse ? $crossRoom - $crossAt - $lineCross : $crossAt;
            array_push($children, ...$this->arrangeLine($host, $flex, $line, $lineCross, $x, $y, $crossStart, $crossRtl, $crossReverse));
            $crossAt += $lineCross;
        }

        return [$children, $column ? $flex->mainRoom : $crossRoom];
    }

    /**
     * Drops the items that are only collapsible white space, and indents the text of the others.
     *
     * @param list<Box> $boxes
     *
     * @return list<Box>
     */
    private function flexItems(FormattingContextHost $host, array $boxes, array $style): array
    {
        return array_values(array_filter(array_map(static function (Box $box) use ($host, $style): ?Box {
            if (($box->node instanceof \Dom\Text || null === $box->node && null === $box->replacedContent && null === $box->image && 'block' === $box->display && !array_any($box->children, static fn (Box $child): bool => 'inline' !== $child->display)) && \in_array($box->style['white-space'] ?? 'normal', ['normal', 'nowrap', 'pre-line'], true)) {
                $box = $host->trimBoundary($host->trimBoundary($box, false), true);
                if ('' === $box->text) {
                    return null;
                }
            }

            return isset($style['text-indent']) ? $host->indentFlexBox($box, $style) : $box;
        }, $boxes)));
    }

    /**
     * Resolves the flex base size, the bounds and the flexibility of each item.
     */
    private function itemMetrics(FormattingContextHost $host, FlexState $flex): void
    {
        $style = $flex->style;
        $width = $flex->width;
        $height = $flex->height;
        $column = $flex->column;
        $mainRoom = $flex->mainRoom;
        foreach ($flex->boxes as $index => $box) {
            $childFont = $this->units->font($box->style, $style);
            $margin = $flex->margins[$index] = $this->units->edges($box->style, 'margin', $width, $childFont);
            $padding = $host->padding($box, $box->style, $width, $childFont);
            $borders = $this->units->borders($box->style, $width, $childFont);
            $chrome = $column ? $padding[0] + $padding[2] + $borders[0] + $borders[2] : $padding[1] + $padding[3] + $borders[1] + $borders[3];
            $around = $column ? $margin[0] + $margin[2] : $margin[1] + $margin[3];
            $sizing = static fn (string $property): float => LayoutUnits::includesChrome($box->style, $property) ? 0.0 : $chrome;
            $shorthand = ValueTokenizer::split($box->style['flex'] ?? '0 1 auto');
            if (['none'] === $shorthand) {
                $shorthand = ['0', '0', 'auto'];
            } elseif (['auto'] === $shorthand) {
                $shorthand = ['1', '1', 'auto'];
            }
            $grow = max(0.0, (float) ($box->style['flex-grow'] ?? $shorthand[0] ?? 0));
            $shrink = max(0.0, (float) ($box->style['flex-shrink'] ?? (isset($shorthand[1]) && is_numeric($shorthand[1]) ? $shorthand[1] : 1)));
            $basis = $box->style['flex-basis'] ?? $shorthand[2] ?? (isset($shorthand[1]) && !is_numeric($shorthand[1]) ? $shorthand[1] : '0%');
            $autoBasis = 'auto' === $basis;
            $axis = $column ? 'height' : 'width';
            $basis = 'auto' === $basis ? ($box->style[$axis] ?? 'auto') : $basis;
            $alignment = $box->style['align-self'] ?? $style['align-items'] ?? 'stretch';
            if ('auto' === $alignment) {
                $alignment = $style['align-items'] ?? 'stretch';
            }
            [$autoCrossStart, $autoCrossEnd] = $flex->autoCrossMargins[$index] = [$flex->horizontalWriting && $this->units->autoMargin($box->style, $column ? 'left' : 'top'), $flex->horizontalWriting && $this->units->autoMargin($box->style, $column ? 'right' : 'bottom')];
            $flex->crossWidths[$index] = null;
            if ($column && ($autoCrossStart || $autoCrossEnd || !\in_array($alignment, ['normal', 'stretch'], true)) && 'auto' === ($box->style['width'] ?? 'auto')) {
                $horizontalChrome = $padding[1] + $padding[3] + $borders[1] + $borders[3];
                $flex->crossWidths[$index] = max($host->minimumWidth($box, $childFont) + $horizontalChrome, min(max(0.0, $width - $margin[1] - $margin[3]), $host->intrinsicWidth($box, $childFont) + $horizontalChrome));
            }
            if ($column) {
                $place = static fn (): Fragment => $host->place($box, 0.0, 0.0, $width, $height, $style, $flex->crossWidths[$index]);
                // The item goes below those before it, unless they pull it up
                $natural = (null !== $flex->pastViewport && array_sum(array_column($flex->metrics, 'basis')) >= 0.0 ? $flex->pastViewport->placeItem($place) : $place())->bounds->height;
            } else {
                $natural = $host->intrinsicWidth($box, $childFont) + $chrome;
            }
            $resolved = $this->units->length($basis, $mainRoom ?? $height, $childFont, 'flex-basis', $column);
            $base = null === $resolved ? $natural : $resolved + $sizing($autoBasis ? $axis : 'flex-basis');
            $minimum = $this->units->length($box->style['min-'.$axis] ?? 'auto', $mainRoom ?? $height, $childFont, 'min-'.$axis, $column);
            $maximum = $this->units->length($box->style['max-'.$axis] ?? 'none', $mainRoom ?? $height, $childFont, 'max-'.$axis, $column);
            $minContent = $column ? $natural : $host->minimumWidth($box, $childFont) + $chrome;
            $automaticMinimum = min($base, $minContent);
            if (!$column && null === $minimum && 'auto' === ($box->style['min-width'] ?? 'auto') && null === $box->image && null === $box->replacedContent && 'auto' === ($box->style['aspect-ratio'] ?? 'auto')) {
                $automaticMinimum = $chrome;
                if (\in_array(ComputedValues::overflowAxis($box->style, false), ['visible', 'clip'], true)) {
                    $automaticMinimum = $minContent;
                    $preferred = $this->units->length($box->style['width'] ?? 'auto', $width, $childFont, 'width');
                    if (null !== $preferred) {
                        $automaticMinimum = min($automaticMinimum, max(0.0, $preferred + $sizing('width')));
                    }
                    if (null !== $maximum) {
                        $automaticMinimum = min($automaticMinimum, max(0.0, $maximum + $sizing('max-'.$axis)));
                    }
                }
            }
            if ($this->layoutMetrics instanceof MarginBoxMetricsInterface && !$column && 0.0 === $grow && $autoBasis) {
                $used = max($chrome, min($base, null === $maximum ? $base : $maximum + $sizing('max-'.$axis)));
                $used = max($used, null === $minimum ? $automaticMinimum : $minimum + $sizing('min-'.$axis));
                $margin = $flex->margins[$index] = $this->units->marginBox($box->style, $width, $childFont, $used, $chrome, $margin);
                $around = $margin[1] + $margin[3];
            }
            if ($column && null !== $flex->pastViewport) {
                $flex->pastViewport->reached(array_sum(array_column($flex->metrics, 'basis')) + $base + $around + $flex->gap * \count($flex->metrics));
            }
            $flex->metrics[] = ['basis' => $base + $around, 'innerBasis' => $base - $chrome, 'minimum' => max($chrome + $around, null === $minimum ? $automaticMinimum + $around : $minimum + $around + $sizing('min-'.$axis)), 'maximum' => null === $maximum ? null : $maximum + $around + $sizing('max-'.$axis), 'grow' => $grow, 'shrink' => $shrink];
            $before = $column ? 'top' : 'left';
            $after = $column ? 'bottom' : 'right';
            if ($flex->physicalReverse) {
                [$before, $after] = [$after, $before];
            }
            $flex->autoMargins[] = [$this->units->autoMargin($box->style, $before), $this->units->autoMargin($box->style, $after)];
        }
    }

    private function breakLines(FlexState $flex): void
    {
        $wrap = 'nowrap' !== ($flex->style['flex-wrap'] ?? 'nowrap');
        $used = 0.0;
        $last = 0;
        foreach ($flex->metrics as $index => $metric) {
            $hypothetical = max($metric['minimum'], min($metric['basis'], $metric['maximum'] ?? \INF));
            if ($wrap && $flex->lines[$last] && $used + $flex->gap + $hypothetical > $flex->mainRoom) {
                $flex->lines[++$last] = [];
                $used = 0.0;
            }
            $used += ($flex->lines[$last] ? $flex->gap : 0.0) + $hypothetical;
            $flex->lines[$last][] = $index;
        }
    }

    /** @param list<Box> $positioned */
    private function recordFlexReadingFlow(FormattingContextHost $host, Box $owner, FlexState $flex, array $positioned): void
    {
        $readingFlow = $flex->style['reading-flow'] ?? 'normal';
        if ('flex-flow' === $readingFlow) {
            $host->recordReadingFlow($owner, [...$flex->boxes, ...$positioned]);
        } elseif ('flex-visual' === $readingFlow) {
            $ordered = [];
            foreach ('wrap-reverse' === ($flex->style['flex-wrap'] ?? '') ? array_reverse($flex->lines) : $flex->lines as $line) {
                foreach ($flex->reverse ? array_reverse($line) : $line as $index) {
                    $ordered[] = $flex->boxes[$index];
                }
            }
            $host->recordReadingFlow($owner, [...$ordered, ...$positioned]);
        }
    }

    /**
     * Lays out the items of a line at their flexed main sizes, and returns the cross size of the line.
     *
     * @param list<int> $line
     */
    private function measureLine(FormattingContextHost $host, FlexState $flex, array $line, float $reached = 0.0): float
    {
        $column = $flex->column;
        $metrics = $flex->metrics;
        $sizes = $this->units->distribute(FlexGeometry::resolve(array_map(static fn (int $index): array => $metrics[$index], $line), $flex->mainRoom, $flex->gap), $column);
        $crossSize = 0.0;
        foreach ($line as $offset => $index) {
            $margin = $flex->margins[$index];
            $box = $flex->boxes[$index];
            $childStyle = array_replace($box->style, ['margin' => '0', 'margin-top' => '0', 'margin-right' => '0', 'margin-bottom' => '0', 'margin-left' => '0']);
            $child = $host->copiedBox($box, new Box($box->node, $box->display, $childStyle, $box->children, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans));
            $host->inheritMarkerGutter($box, $child);
            $place = static fn (): Fragment => $host->place($child, 0.0, 0.0, $flex->width, $flex->height, $flex->style, $column ? $flex->crossWidths[$index] : max(0.0, $sizes[$offset] - $margin[1] - $margin[3]), [], $column ? max(0.0, $sizes[$offset] - $margin[0] - $margin[2]) : null);
            // Measured without its margins: a negative one would place it above where it is measured
            $fragment = null !== $flex->pastViewport && !$column && $margin[0] >= 0.0 ? $flex->pastViewport->placeItem($place) : $place();
            $flex->measured[$index] = $fragment;
            $flex->mainSizes[$index] = $sizes[$offset];
            $crossSize = max($crossSize, $column ? $fragment->bounds->width + $margin[1] + $margin[3] : $fragment->bounds->height + $margin[0] + $margin[2]);
            if (!$column && null !== $flex->pastViewport) {
                $flex->pastViewport->reached($reached + $crossSize);
            }
        }

        return $crossSize;
    }

    /**
     * Places the items of a line along the main axis, and aligns them on the cross axis.
     *
     * @param list<int> $line
     *
     * @return list<Fragment>
     */
    private function arrangeLine(FormattingContextHost $host, FlexState $flex, array $line, float $lineCross, float $x, float $y, float $crossStart, bool $crossRtl, bool $crossReverse): array
    {
        $style = $flex->style;
        $column = $flex->column;
        $mainSizes = $flex->mainSizes;
        $autoMargins = $flex->autoMargins;
        $spaces = FlexGeometry::spaces(\count($line), $flex->mainRoom - array_sum(array_map(static fn (int $index): float => $mainSizes[$index], $line)) - $flex->gap * max(0, \count($line) - 1), $flex->gap, $this->justification($flex), array_map(static fn (int $index): array => $autoMargins[$index], $line));
        if (null !== $this->layoutMetrics && array_sum($spaces) > 0) {
            $spaces = $this->units->distribute($spaces, $column);
        }
        $children = [];
        $mainAt = 0.0;
        foreach ($line as $offset => $index) {
            $mainAt += $spaces[$offset];
            $margin = $flex->margins[$index];
            $fragment = $flex->measured[$index];
            $box = $flex->boxes[$index];
            $alignment = $box->style['align-self'] ?? $style['align-items'] ?? 'stretch';
            if ('auto' === $alignment) {
                $alignment = $style['align-items'] ?? 'stretch';
            }
            $crossDimension = $column ? $fragment->bounds->width : $fragment->bounds->height;
            $crossAround = $column ? $margin[1] + $margin[3] : $margin[0] + $margin[2];
            $slack = $lineCross - $crossDimension - $crossAround;
            [$autoCrossStart, $autoCrossEnd] = $flex->autoCrossMargins[$index];
            if (!$autoCrossStart && !$autoCrossEnd && \in_array($alignment, ['normal', 'stretch'], true) && 'auto' === ($box->style[$column ? 'width' : 'height'] ?? 'auto') && $crossDimension !== max(0.0, $lineCross - $crossAround)) {
                $contentBox = $fragment->getContentBox();
                $crossChrome = $crossDimension - ($column ? $contentBox->width : $contentBox->height);
                $crossSize = $this->units->constrain(max(0.0, $lineCross - $crossAround), $box->style, $column ? 'width' : 'height', $column ? $flex->width : ($flex->definiteHeight ?? $flex->height), $this->units->font($box->style, $style), $crossChrome);
                $fragment = new Fragment($fragment->node, new Rect(0.0, 0.0, $column ? $crossSize : $fragment->bounds->width, $column ? $fragment->bounds->height : $crossSize), $fragment->style, $fragment->text, $column ? $fragment->children : $host->stretchedChildren($box, $fragment, $crossSize), $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
                $slack = $lineCross - $crossSize - $crossAround;
            }
            if (($autoCrossStart || $autoCrossEnd) && $slack < 0) {
                $crossShift = $crossRtl ? $slack : 0.0;
            } else {
                $crossShift = $autoCrossStart || $autoCrossEnd ? ($autoCrossStart ? ($autoCrossEnd ? $slack / 2 : $slack) : 0.0) : match ($alignment) {
                    'center' => $slack / 2,
                    'normal', 'stretch', 'flex-start' => $flex->horizontalWriting && $crossReverse ? $slack : 0.0,
                    'flex-end' => $flex->horizontalWriting && $crossReverse ? 0.0 : $slack,
                    'start' => $crossRtl ? $slack : 0.0,
                    'end' => $crossRtl ? 0.0 : $slack,
                    default => 0.0,
                };
            }
            $main = $flex->physicalReverse ? $flex->mainRoom - $mainAt - $mainSizes[$index] : $mainAt;
            $children[] = $host->translate($fragment, $x + ($column ? $crossStart + $crossShift : $main) + $margin[3], $y + ($column ? $main : $crossStart + $crossShift) + $margin[0]);
            $mainAt += $mainSizes[$index];
        }

        return $children;
    }

    private function justification(FlexState $flex): string
    {
        $justify = $flex->style['justify-content'] ?? 'flex-start';

        return match ($justify) {
            'start' => $flex->reverse ? 'flex-end' : 'flex-start',
            'end' => $flex->reverse ? 'flex-start' : 'flex-end',
            'left' => !$flex->column ? ($flex->physicalReverse ? 'flex-end' : 'flex-start') : $justify,
            'right' => !$flex->column ? ($flex->physicalReverse ? 'flex-start' : 'flex-end') : $justify,
            default => $justify,
        };
    }
}
