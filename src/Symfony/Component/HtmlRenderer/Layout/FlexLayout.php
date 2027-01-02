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

use Symfony\Component\HtmlRenderer\Content\BlankContent;
use Symfony\Component\HtmlRenderer\Css\ComputedValues;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Html\Namespaces;

/**
 * @internal
 */
final class FlexLayout
{
    /** @var \WeakMap<Box, bool>|null */
    private ?\WeakMap $heightDependent = null;
    /** @var \WeakMap<Box, bool>|null */
    private ?\WeakMap $hostsContent = null;

    public function __construct(private readonly LayoutUnits $units, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly PlacementMemo $placements = new PlacementMemo())
    {
    }

    public function flex(FormattingContextHostInterface $host, Box $owner, array $boxes, float $x, float $y, float $width, float $height, array $style, FontStyle $font, float $verticalChrome, float $gutterBlock = 0.0, ?float $usedContentHeight = null, array $positioned = [], ?ViewportGuess $pastViewport = null): array
    {
        $boxes = $this->flexItems($host, $boxes, $style);
        if (!$boxes) {
            return [[], 0.0];
        }
        // The percentage vertical margins that a stretch size leaves for layout are of the width of the container
        foreach ($boxes as $index => $box) {
            if (isset($box->style['-renderer-stretch-margins'])) {
                $boxes[$index] = $this->placements->copy($box, 'stretch margins '.$width, fn (): Box => $host->copiedBox($box, $box->with(StretchSize::marginRoom($box->style, $width, $this->units, $this->units->font($box->style, $style)))));
            }
        }
        $definiteHeight = FlexGeometry::definiteHeight($this->units, $style, $height, $font, $verticalChrome, $gutterBlock, $usedContentHeight);
        $boxes = array_replace($boxes, FlexGeometry::autoPercentageHeights($host, $this->placements, $boxes, $style, $definiteHeight));
        $flex = new FlexState(FlexGeometry::ordered($boxes), $style, $width, $height);
        $column = $flex->column;
        $rowGap = FlexGeometry::gap($this->units, $style, false, $width, $font, true);
        $columnGap = FlexGeometry::gap($this->units, $style, true, $width, $font, false);
        $flex->gap = $column ? $rowGap : $columnGap;
        $flex->crossGap = $column ? $columnGap : $rowGap;
        $flex->definiteHeight = $definiteHeight;
        $flex->mainRoom = $column ? $flex->definiteHeight : $width;
        // A container as tall as its items is past the viewport as soon as they are
        $flex->pastViewport = null === $flex->definiteHeight && $flex->horizontalWriting ? $pastViewport : null;
        $this->itemMetrics($host, $flex);
        // An auto height holds the hypothetical sizes of the items, their flex bases within their minimums and maximums
        $flex->mainRoom ??= array_sum(\array_map(static fn (array $metric): float => max($metric['minimum'], min($metric['basis'], $metric['maximum'] ?? \INF)), $flex->metrics)) + $flex->gap * max(0, \count($flex->boxes) - 1);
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
        // The lines of a row of an automatic height share the height its minimum and maximum make of theirs
        if (!$column && null === $flex->definiteHeight && (isset($style['min-height']) || isset($style['max-height']))) {
            $crossRoom = max(0.0, $this->units->constrain($naturalCross + $verticalChrome, $style, 'height', $height, $font, $verticalChrome) - $verticalChrome);
        }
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
    private function flexItems(FormattingContextHostInterface $host, array $boxes, array $style): array
    {
        return array_values(array_filter(\array_map(static function (Box $box) use ($host, $style): ?Box {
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
    private function itemMetrics(FormattingContextHostInterface $host, FlexState $flex): void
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
            $borders = $host->outerBorders($box, $box->style, $width, $childFont);
            $chrome = $column ? $padding[0] + $padding[2] + $borders[0] + $borders[2] : $padding[1] + $padding[3] + $borders[1] + $borders[3];
            $around = $column ? $margin[0] + $margin[2] : $margin[1] + $margin[3];
            $sizing = static fn (string $property): float => LayoutUnits::includesChrome($box->style, $property) ? 0.0 : $chrome;
            $grow = max(0.0, (float) ($box->style['flex-grow'] ?? 0));
            $shrink = max(0.0, (float) ($box->style['flex-shrink'] ?? 1));
            $basis = $box->style['flex-basis'] ?? 'auto';
            $autoBasis = 'auto' === $basis;
            $axis = $column ? 'height' : 'width';
            $basis = 'auto' === $basis ? ($box->style[$axis] ?? 'auto') : $basis;
            $alignment = LayoutUnits::selfAlignment($box->style, $style, false);
            [$autoCrossStart, $autoCrossEnd] = $flex->autoCrossMargins[$index] = [$flex->horizontalWriting && $this->units->autoMargin($box->style, $column ? 'left' : 'top'), $flex->horizontalWriting && $this->units->autoMargin($box->style, $column ? 'right' : 'bottom')];
            $flex->crossWidths[$index] = null;
            $placed = $transferred = null;
            $measured = $box;
            if ($column && ($autoCrossStart || $autoCrossEnd || !\in_array($alignment, ['normal', 'stretch'], true)) && 'auto' === ($box->style['width'] ?? 'auto')) {
                $horizontalChrome = $padding[1] + $padding[3] + $borders[1] + $borders[3];
                $flex->crossWidths[$index] = max($host->minimumWidth($box, $childFont) + $horizontalChrome, min(max(0.0, $width - $margin[1] - $margin[3]), $host->intrinsicWidth($box, $childFont) + $horizontalChrome));
                if (null !== $ratio = self::ratio($box)) {
                    // Its width follows the height it flexes to, as in Chrome
                    $flex->crossRatios[$index] = $ratio;
                }
            } elseif ($column && $flex->horizontalWriting && 'nowrap' === ($style['flex-wrap'] ?? 'nowrap') && 'auto' === ($box->style['width'] ?? 'auto') && self::hasNaturalRatio($box)) {
                // Like Chrome, a replaced item of an aspect ratio stretched across a single line is as wide as the line,
                // which its height follows from the start
                $flex->crossWidths[$index] = $this->units->constrain(max(0.0, $width - $margin[1] - $margin[3]), $box->style, 'width', $width, $childFont, $padding[1] + $padding[3] + $borders[1] + $borders[3]);
            } elseif ($column && $flex->horizontalWriting && 'auto' === ($box->style['width'] ?? 'auto') && \in_array($box->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid'], true) && null !== self::ratio($box)) {
                // An inline-level item is a block stretched across the line, which its height follows from its aspect
                // ratio, as in Chrome
                $flex->crossWidths[$index] = $this->units->constrain(max(0.0, $width - $margin[1] - $margin[3]), $box->style, 'width', $width, $childFont, $padding[1] + $padding[3] + $borders[1] + $borders[3]);
            } elseif ($column && $flex->horizontalWriting && 'nowrap' === ($style['flex-wrap'] ?? 'nowrap') && 0.0 !== $margin[1] + $margin[3] && !$autoCrossStart && !$autoCrossEnd && \in_array($alignment, ['normal', 'stretch'], true) && LayoutUnits::stretchable($box->style, 'width')) {
                // An item measured without its margins is laid out in the width that stretching across the line leaves it
                // beside them, which the boxes in it fill, as in Chrome
                $flex->crossWidths[$index] = $this->units->constrain(max(0.0, $width - $margin[1] - $margin[3]), $box->style, 'width', $width, $childFont, $padding[1] + $padding[3] + $borders[1] + $borders[3]);
            }
            if ($column) {
                // An item of a set height is measured at an automatic height, where the percentages in it stay
                // indefinite, as in Chrome; that placement does not depend on the height of the container, so nested
                // items share it instead of laying out their subtree once more per level
                $intrinsic = 'auto' !== ($box->style['height'] ?? 'auto') && null === $box->image && null === $box->replacedContent && 'auto' === ($box->style['aspect-ratio'] ?? 'auto');
                $measuredBox = $intrinsic ? $host->copiedBox($box, $box->with(['height' => 'auto'] + $box->style)) : $box;
                $place = static fn (): Fragment => $host->place($measuredBox, 0.0, 0.0, $width, $height, $style, true, $flex->crossWidths[$index]);
                // The item goes below those before it, unless they pull it up
                $guessed = null !== $flex->pastViewport && array_sum(array_column($flex->metrics, 'basis')) >= 0.0;
                if ($guessed) {
                    $placed = $flex->pastViewport->placeItem($place);
                } else {
                    $key = $width.' '.$flex->crossWidths[$index].($this->placements->availableHeightFree($box) ? '' : ' '.$height);
                    $placed = $this->placements->placement($box, $key, true, $place);
                    $flex->measuredFrom[$index] = true;
                }
                $natural = $placed->bounds->height;
                // Like Chrome, a list box under size containment flexes from its contained height, not from its rows
                if (isset($box->style['-renderer-list-box-rows']) && null !== $contained = $this->units->containedSize($box->style, true, $height, $childFont)) {
                    $natural = $contained + $chrome;
                }
            } else {
                // Like Chrome, the percentage heights in an item of a definite height, which a percentage of the height of
                // the container or stretching across its single line gives it, resolve in its intrinsic widths
                $verticalChrome = $padding[0] + $padding[2] + $borders[0] + $borders[2];
                if (null !== $flex->definiteHeight && $flex->horizontalWriting && str_contains($box->style['height'] ?? '', '%') && null !== $itemHeight = $this->units->length($box->style['height'], $flex->definiteHeight, $childFont, 'height', true)) {
                    $measured = FlexGeometry::stretchedMeasure($host, $this->placements, $box, $itemHeight + (LayoutUnits::includesChrome($box->style, 'height') ? 0.0 : $verticalChrome), $verticalChrome);
                } elseif (null !== $flex->definiteHeight && $flex->horizontalWriting && 'nowrap' === ($style['flex-wrap'] ?? 'nowrap') && !$autoCrossStart && !$autoCrossEnd && \in_array($alignment, ['normal', 'stretch'], true) && LayoutUnits::stretchable($box->style, 'height')) {
                    $measured = FlexGeometry::stretchedMeasure($host, $this->placements, $box, $flex->definiteHeight - $margin[0] - $margin[2], $verticalChrome);
                }
                $natural = $host->intrinsicWidth($measured, $childFont) + $chrome;
                if (null !== $transferred = $this->rowRatioWidth($host, $flex, $box, $alignment, $margin, $padding, $borders, $childFont)) {
                    $natural = $transferred;
                } elseif (isset($box->style['-renderer-ratio-only']) && 'auto' === ($box->style['width'] ?? 'auto') && 'auto' === ($box->style['height'] ?? 'auto')) {
                    // An image of an aspect ratio alone, without a natural width, flexes from the width of the line
                    $natural = max(0.0, $width - $margin[1] - $margin[3]);
                }
            }
            // A percentage basis in a column of an indefinite height is the content height, as in Chrome
            $resolved = $column && null === $mainRoom && $flex->horizontalWriting && str_contains($basis, '%') ? null : $this->units->length($basis, $mainRoom ?? $height, $childFont, 'flex-basis', $column);
            // Percentages in an item flexed from an indefinite basis in a container of an automatic height stay
            // indefinite, as in its natural placement
            if (null !== $placed && !$guessed && !$intrinsic && [0.0, 0.0, 0.0, 0.0] === $margin && (!$this->heightDependent($box) || null === $flex->definiteHeight && null === $resolved && !$this->hostsContent($box))) {
                $flex->naturals[$index] = $placed;
            }
            $base = null === $resolved ? $natural : $resolved + $sizing($autoBasis ? $axis : 'flex-basis');
            // Intrinsic minimum and maximum widths are widths of the content, which the padding and the borders are added to
            $limits = $column ? $box->style : $host->intrinsicWidthLimits($box, $box->style, $childFont, max(0.0, ($mainRoom ?? $width) - $margin[1] - $margin[3] - $chrome));
            $sizing = static fn (string $property): float => LayoutUnits::includesChrome($limits, $property) ? 0.0 : $chrome;
            $minimum = $this->units->length($limits['min-'.$axis] ?? 'auto', $mainRoom ?? $height, $childFont, 'min-'.$axis, $column);
            $maximum = $this->units->length($limits['max-'.$axis] ?? 'none', $mainRoom ?? $height, $childFont, 'max-'.$axis, $column);
            $minContent = $column ? $natural : ($transferred ?? $host->minimumWidth($measured, $childFont) + $chrome);
            $automaticMinimum = min($base, $minContent);
            if (null === $minimum && (null !== $box->image || null !== $box->replacedContent)) {
                if (!\in_array(ComputedValues::overflowAxis($box->style, $column), ['visible', 'clip'], true)) {
                    // Like Chrome, a replaced item that is a scroll container, as an svg element, has no automatic minimum
                    $automaticMinimum = $chrome;
                } else {
                    // Like Chrome, the content size of a replaced item, its natural size or the one its aspect ratio
                    // gives from a definite size, is its automatic minimum, which a flex basis does not lower; a size of
                    // its own does. That of an item without an aspect ratio is its natural size, 0 high for an audio
                    $automaticMinimum = $column || !(null !== $box->image || $box->replacedContent instanceof BlankContent) ? $minContent : $transferred ?? $host->intrinsicWidth($box, $childFont) + $chrome;
                    if ($box->replacedContent instanceof BlankContent && null === $box->replacedContent->getIntrinsicSize()->aspectRatio) {
                        $size = $box->replacedContent->getIntrinsicSize();
                        $automaticMinimum = ($column ? $size->height : $size->preferredWidth) + $chrome;
                    }
                    if (null !== $preferred = $this->units->length($box->style[$axis] ?? 'auto', $mainRoom ?? ($column ? $height : $width), $childFont, $axis, $column)) {
                        $automaticMinimum = min($automaticMinimum, max(0.0, $preferred + $sizing($axis)));
                    }
                    if (null !== $maximum) {
                        $automaticMinimum = min($automaticMinimum, max(0.0, $maximum + $sizing('max-'.$axis)));
                    }
                }
            }
            if (null === $minimum && 'auto' === ($box->style['min-'.$axis] ?? 'auto') && null === $box->image && null === $box->replacedContent) {
                $preferred = $column ? $this->units->length($box->style['height'] ?? 'auto', $mainRoom ?? $height, $childFont, 'height', true) : $this->units->length($box->style['width'] ?? 'auto', $width, $childFont, 'width');
                // In a column, an item of an auto height is at least as tall as its content, whatever its flex basis,
                // like the flex: 1 main of a page whose body is a column; one of a set height as the smaller of that
                // height and its content height, as in Chrome
                if (null !== $placed && null !== $preferred) {
                    $automaticMinimum = $chrome;
                    if (\in_array(ComputedValues::overflowAxis($box->style, true), ['visible', 'clip'], true)) {
                        // The content height is that of the item placed at an automatic height, which holds the
                        // bottom margin of its last child but not its relatively shifted or positioned children
                        $automaticMinimum = min($natural, max(0.0, $preferred + $sizing($axis)), null === $maximum ? \INF : max(0.0, $maximum + $sizing('max-'.$axis)));
                    }
                } else {
                    $automaticMinimum = $chrome;
                    if (\in_array(ComputedValues::overflowAxis($box->style, $column), ['visible', 'clip'], true)) {
                        $automaticMinimum = $minContent;
                        if (null !== $preferred) {
                            $automaticMinimum = min($automaticMinimum, max(0.0, $preferred + $sizing($axis)));
                        }
                        if (null !== $maximum) {
                            $automaticMinimum = min($automaticMinimum, max(0.0, $maximum + $sizing('max-'.$axis)));
                        }
                    }
                }
            }
            if (!$column && null === $minimum && isset($box->style['-renderer-natural-width']) && null !== $content = $this->units->length($box->style['-renderer-natural-width'], $width, $childFont, 'width')) {
                // Like Chrome, a control whose natural width is its min-content width, as a field, which its overflow
                // clips without making it a scroll container, shrinks to neither that width nor its own, if smaller
                $automaticMinimum = $content + (isset($box->style['-renderer-natural-border-box']) ? 0.0 : $chrome);
                if (null !== $preferred = $this->units->length($box->style['width'] ?? 'auto', $width, $childFont, 'width')) {
                    $automaticMinimum = min($automaticMinimum, max(0.0, $preferred + $sizing('width')));
                }
                if (null !== $maximum) {
                    $automaticMinimum = min($automaticMinimum, max(0.0, $maximum + $sizing('max-'.$axis)));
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
            $metricMinimum = max($chrome + $around, null === $minimum ? $automaticMinimum + $around : $minimum + $around + $sizing('min-'.$axis));
            $metricMaximum = null === $maximum ? null : $maximum + $around + $sizing('max-'.$axis);
            if (!$column && $flex->horizontalWriting && 'auto' === ($box->style['width'] ?? 'auto') && null !== $ratio = self::ratio($box)) {
                // Like Chrome, the minimum and maximum heights of an item of an aspect ratio limit through it the width
                // its content gives it and its automatic minimum width, and the minimum height its width
                [$transferredMinimum, $transferredMaximum] = $this->transferredWidths($box, $ratio, $flex->definiteHeight, $childFont, $padding, $borders);
                if (null !== $transferredMaximum && null === $resolved) {
                    $base = max($transferredMinimum, min($base, $transferredMaximum));
                }
                if (null !== $transferredMaximum && null === $minimum) {
                    $metricMinimum = max($chrome + $around, min($metricMinimum, $transferredMaximum + $around));
                }
                $metricMinimum = max($metricMinimum, $transferredMinimum + $around);
            }
            $flex->metrics[] = ['basis' => $base + $around, 'innerBasis' => $base - $chrome, 'minimum' => $metricMinimum, 'maximum' => $metricMaximum, 'grow' => $grow, 'shrink' => $shrink];
            $before = $column ? 'top' : 'left';
            $after = $column ? 'bottom' : 'right';
            if ($flex->physicalReverse) {
                [$before, $after] = [$after, $before];
            }
            $flex->autoMargins[] = [$this->units->autoMargin($box->style, $before), $this->units->autoMargin($box->style, $after)];
        }
    }

    /**
     * Whether a box or one of its descendants depends on a definite height of the box: a height or a vertical offset in
     * percentages, or content that a host lays out in the room it is given.
     */
    private function heightDependent(Box $box): bool
    {
        $heightDependent = $this->heightDependent ??= new \WeakMap();
        if (null !== $known = $heightDependent[$box] ?? null) {
            return $known;
        }
        $found = null !== $box->replacedContent;
        foreach ($found ? [] : $box->style as $property => $value) {
            if (str_contains($value, '%') && preg_match('/^(?:(?:min-|max-)?(?:height|block-size)|top|bottom|inset(?:-block)?(?:-start|-end)?|flex-basis|grid-(?:template|auto)-rows|aspect-ratio)$/', $property)) {
                $found = true;
                break;
            }
        }

        return $heightDependent[$box] = $found || array_any($box->children, $this->heightDependent(...));
    }

    /**
     * Whether a box or one of its descendants holds content that a host lays out in the room it is given.
     */
    private function hostsContent(Box $box): bool
    {
        $hostsContent = $this->hostsContent ??= new \WeakMap();

        return $hostsContent[$box] ??= null !== $box->replacedContent || array_any($box->children, $this->hostsContent(...));
    }

    private function breakLines(FlexState $flex): void
    {
        $wrap = 'nowrap' !== ($flex->style['flex-wrap'] ?? 'nowrap');
        $used = 0.0;
        $last = 0;
        foreach ($flex->metrics as $index => $metric) {
            $hypothetical = max($metric['minimum'], min($metric['basis'], $metric['maximum'] ?? \INF));
            if ($wrap && $flex->lines[$last] && LayoutUnits::overflows($used + $flex->gap + $hypothetical, $flex->mainRoom)) {
                $flex->lines[++$last] = [];
                $used = 0.0;
            }
            $used += ($flex->lines[$last] ? $flex->gap : 0.0) + $hypothetical;
            $flex->lines[$last][] = $index;
        }
    }

    /** @param list<Box> $positioned */
    private function recordFlexReadingFlow(FormattingContextHostInterface $host, Box $owner, FlexState $flex, array $positioned): void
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
    private function measureLine(FormattingContextHostInterface $host, FlexState $flex, array $line, float $reached = 0.0): float
    {
        $column = $flex->column;
        $metrics = $flex->metrics;
        $sizes = $this->units->distribute(FlexGeometry::resolve(\array_map(static fn (int $index): array => $metrics[$index], $line), $flex->mainRoom, $flex->gap), $column);
        $crossSize = 0.0;
        $ascent = $descent = null;
        foreach ($line as $offset => $index) {
            $margin = $flex->margins[$index];
            $box = $flex->boxes[$index];
            if (isset($flex->crossRatios[$index])) {
                $font = $this->units->font($box->style, $flex->style);
                $padding = $host->padding($box, $box->style, $flex->width, $font);
                $borders = $this->units->borders($box->style, $flex->width, $font);
                $flex->crossWidths[$index] = $this->ratioMinimum($host, $box, $this->units->ratioWidth($box, $flex->crossRatios[$index], $sizes[$offset], $flex->width, $font, $margin, $padding, $borders, $flex->definiteHeight ?? $flex->height), $padding, $borders, $font);
                unset($flex->naturals[$index]);
            }
            $childStyle = array_replace($box->style, ['margin' => '0', 'margin-top' => '0', 'margin-right' => '0', 'margin-bottom' => '0', 'margin-left' => '0']);
            $child = $host->copiedBox($box, $box->with($childStyle));
            $place = static fn (): Fragment => $host->place($child, 0.0, 0.0, $flex->width, $flex->height, $flex->style, null === $flex->definiteHeight, $column ? $flex->crossWidths[$index] : max(0.0, $sizes[$offset] - $margin[1] - $margin[3]), [], $column ? max(0.0, $sizes[$offset] - $margin[0] - $margin[2]) : null);
            if ($baselined = $this->alignsByBaseline($flex, $index)) {
                // An item aligned by its baseline is laid out even where boxes are only sized: the stretched items in it
                // move its baseline
                $placed = $place;
                $place = fn (): Fragment => $this->placements->layout($placed);
            }
            // An item flexed to the height it was placed at is that placement: laying it out again would make nested
            // columns cost twice as much per level
            if ($column && isset($flex->naturals[$index]) && $flex->naturals[$index]->bounds->height === $sizes[$offset]) {
                $fragment = $flex->naturals[$index];
            } elseif ($column && isset($flex->measuredFrom[$index])) {
                // Nested items are placed at the same heights from the measurements they share
                $key = $flex->width.' '.$flex->crossWidths[$index].' '.$sizes[$offset].' '.implode(' ', $margin).($this->placements->availableHeightFree($box) ? '' : ' '.$flex->height);
                $fragment = $this->placements->placement($box, $key, null === $flex->definiteHeight, $place);
            } elseif (!$column && null === $flex->pastViewport && (self::alignsInItsHeight($box) || $flex->horizontalWriting && $this->placements->percentageContent($box))) {
                // A flex or grid container, or a block laid out again at its stretched height, is placed at the same sizes
                // in each of the sizes its own container takes, and only sized there unless its baseline aligns it
                $key = 'row '.$flex->width.' '.max(0.0, $sizes[$offset] - $margin[1] - $margin[3]).($this->placements->heightFree($box) ? '' : ' '.$flex->height);
                unset($flex->sized[$index]);
                if ($baselined) {
                    $fragment = $this->placements->layout(fn (): Fragment => $this->placements->placement($box, $key, null === $flex->definiteHeight, $place));
                } else {
                    $fragment = $this->placements->sizing($box, $key, null === $flex->definiteHeight, $place, $exact);
                    if (!$exact) {
                        $flex->sized[$index] = fn (): Fragment => $this->placements->placement($box, $key, null === $flex->definiteHeight, $place);
                    }
                }
            } else {
                // Measured without its margins: a negative one would place it above where it is measured
                $fragment = null !== $flex->pastViewport && !$column && $margin[0] >= 0.0 ? $flex->pastViewport->placeItem($place) : $place();
            }
            $flex->measured[$index] = $fragment;
            $flex->mainSizes[$index] = $sizes[$offset];
            $crossSize = max($crossSize, $column ? $fragment->bounds->width + $margin[1] + $margin[3] : $fragment->bounds->height + $margin[0] + $margin[2]);
            if (null !== $baseline = $this->baselineOffset($flex, $index, $fragment)) {
                $ascent = max($ascent, $baseline);
                $descent = max($descent, $fragment->bounds->height + $margin[0] + $margin[2] - $baseline);
            }
            if (!$column && null !== $flex->pastViewport) {
                $flex->pastViewport->reached($reached + $crossSize);
            }
        }
        // Items aligned by their baselines share one, which can make the line taller than any of them
        if (null !== $ascent) {
            $flex->lineBaselines[$line[0]] = $ascent;
            $crossSize = max($crossSize, $ascent + $descent);
        }

        return $crossSize;
    }

    /**
     * The first baseline of an item aligned by it, from the cross start of its margin box, or null for other items.
     *
     * Only rows of horizontal writing align items by their baselines; an item without one takes its border box bottom.
     */
    private function baselineOffset(FlexState $flex, int $index, Fragment $fragment): ?float
    {
        if (!$this->alignsByBaseline($flex, $index)) {
            return null;
        }
        $box = $flex->boxes[$index];
        $replaced = null !== $box->image || null !== $box->replacedContent || $box->node instanceof \Dom\Element && null === $box->pseudoElement && \in_array($box->node->localName, ['img', 'video', 'canvas', 'iframe', 'embed', 'object', 'svg', 'audio'], true);

        return $flex->margins[$index][0] + (($replaced ? null : LineMetrics::firstBaselineOffset($fragment)) ?? $fragment->bounds->height);
    }

    /**
     * The border-box width an item of an aspect ratio and an automatic width takes in a row from a definite height:
     * like Chrome, a replaced item stretched across a single row of a definite height takes the width that height gives
     * it, which it does not shrink below. Another item does the same from its own definite height too, and is at least
     * as wide as its min-content width unless it has a minimum width or scrolls (CSS Sizing 4, aspect-ratio).
     *
     * @param array{float, float, float, float} $margin
     * @param array{float, float, float, float} $padding
     * @param array{float, float, float, float} $borders
     */
    private function rowRatioWidth(FormattingContextHostInterface $host, FlexState $flex, Box $box, string $alignment, array $margin, array $padding, array $borders, FontStyle $font): ?float
    {
        if (!$flex->horizontalWriting || 'auto' !== ($box->style['width'] ?? 'auto')) {
            return null;
        }
        $stretched = null !== $flex->definiteHeight && 'nowrap' === ($flex->style['flex-wrap'] ?? 'nowrap') && \in_array($alignment, ['normal', 'stretch'], true) && !$flex->autoCrossMargins[\count($flex->metrics)][0] && !$flex->autoCrossMargins[\count($flex->metrics)][1] && 'auto' === ($box->style['height'] ?? 'auto');
        if (null !== $box->image || null !== $box->replacedContent) {
            if (!$stretched) {
                return null;
            }
            // A declared ratio, or the natural one, which auto with a ratio prefers
            $ratio = LayoutUnits::aspectRatio($box) ?? (!self::hasNaturalRatio($box) ? null : (null !== $box->image ? $box->image->width / $box->image->height : $box->replacedContent?->getIntrinsicSize()->aspectRatio));
            if (null === $ratio) {
                return null;
            }

            return $this->units->ratioWidth($box, $ratio, $flex->definiteHeight, $flex->width, $font, $margin, $padding, $borders);
        }
        if (null === $ratio = self::ratio($box)) {
            return null;
        }
        if ($stretched) {
            $width = $this->units->ratioWidth($box, $ratio, $flex->definiteHeight, $flex->width, $font, $margin, $padding, $borders);
        } elseif (null !== $height = str_contains($box->style['height'] ?? '', '%') && null === $flex->definiteHeight ? null : $this->units->length($box->style['height'] ?? 'auto', $flex->definiteHeight ?? 0.0, $font, 'height', true)) {
            $height += LayoutUnits::includesChrome($box->style, 'height') ? 0.0 : $padding[0] + $padding[2] + $borders[0] + $borders[2];
            $width = $this->units->ratioWidth($box, $ratio, $height, $flex->width, $font, [0.0, 0.0, 0.0, 0.0], $padding, $borders, $flex->definiteHeight ?? $flex->height);
        } else {
            return null;
        }

        return $this->ratioMinimum($host, $box, $width, $padding, $borders, $font);
    }

    /**
     * The border-box widths the minimum and maximum heights of an item give it through its aspect ratio: 0 and null
     * without them. Percentages of an indefinite height have no effect.
     *
     * @param array{float, float, float, float} $padding
     * @param array{float, float, float, float} $borders
     *
     * @return array{float, ?float}
     */
    private function transferredWidths(Box $box, float $ratio, ?float $definiteHeight, FontStyle $font, array $padding, array $borders): array
    {
        $vertical = $padding[0] + $padding[2] + $borders[0] + $borders[2];
        $horizontal = $padding[1] + $padding[3] + $borders[1] + $borders[3];
        $widths = [];
        foreach (['min-height', 'max-height'] as $property) {
            $value = $box->style[$property] ?? ('min-height' === $property ? 'auto' : 'none');
            $height = null === $definiteHeight && str_contains($value, '%') ? null : $this->units->length($value, $definiteHeight ?? 0.0, $font, $property, true);
            if (null === $height || $height < 0) {
                $widths[] = null;
                continue;
            }
            $height += LayoutUnits::includesChrome($box->style, $property) ? 0.0 : $vertical;
            $widths[] = LayoutUnits::finite(LayoutUnits::borderBoxRatio($box->style) ? $height * $ratio : max(0.0, $height - $vertical) * $ratio + $horizontal);
        }

        return [$widths[0] ?? 0.0, $widths[1]];
    }

    /**
     * The aspect ratio of a non-replaced item that sizes it, as in block layout: null for another item.
     */
    private static function ratio(Box $box): ?float
    {
        if (!isset($box->style['aspect-ratio']) || null !== $box->image || null !== $box->replacedContent || !LayoutUnits::ratioDisplay($box, null, true) || 'horizontal-tb' !== ($box->style['writing-mode'] ?? 'horizontal-tb')) {
            return null;
        }

        return LayoutUnits::aspectRatio($box);
    }

    /**
     * Like Chrome, the border-box width an aspect ratio gives a non-replaced item is at least its min-content width,
     * unless the item has a minimum width or scrolls.
     *
     * @param array{float, float, float, float} $padding
     * @param array{float, float, float, float} $borders
     */
    private function ratioMinimum(FormattingContextHostInterface $host, Box $box, float $width, array $padding, array $borders, FontStyle $font): float
    {
        if (!$box->children || 'auto' !== strtolower(trim($box->style['min-width'] ?? 'auto')) || !\in_array(ComputedValues::overflowAxis($box->style, false), ['visible', 'clip'], true)) {
            return $width;
        }

        return max($width, $host->minimumWidth($box, $font) + $padding[1] + $padding[3] + $borders[1] + $borders[3]);
    }

    /** Whether an item is replaced content of an aspect ratio, as an image or a canvas. */
    private static function hasNaturalRatio(Box $box): bool
    {
        return null !== $box->image && !isset($box->style['-renderer-no-ratio']) || $box->replacedContent instanceof BlankContent && null !== $box->replacedContent->getIntrinsicSize()->aspectRatio;
    }

    private function alignsByBaseline(FlexState $flex, int $index): bool
    {
        return !$flex->column && $flex->horizontalWriting && 'wrap-reverse' !== ($flex->style['flex-wrap'] ?? '') && \in_array(LayoutUnits::selfAlignment($flex->boxes[$index]->style, $flex->style, false), ['baseline', 'first baseline'], true) && !$flex->autoCrossMargins[$index][0] && !$flex->autoCrossMargins[$index][1];
    }

    /**
     * Places the items of a line along the main axis, and aligns them on the cross axis.
     *
     * @param list<int> $line
     *
     * @return list<Fragment>
     */
    private function arrangeLine(FormattingContextHostInterface $host, FlexState $flex, array $line, float $lineCross, float $x, float $y, float $crossStart, bool $crossRtl, bool $crossReverse): array
    {
        $style = $flex->style;
        $column = $flex->column;
        $mainSizes = $flex->mainSizes;
        $autoMargins = $flex->autoMargins;
        $spaces = FlexGeometry::spaces(\count($line), $flex->mainRoom - array_sum(\array_map(static fn (int $index): float => $mainSizes[$index], $line)) - $flex->gap * max(0, \count($line) - 1), $flex->gap, $this->justification($flex), \array_map(static fn (int $index): array => $autoMargins[$index], $line));
        if (null !== $this->layoutMetrics && array_sum($spaces) > 0) {
            $spaces = $this->units->distribute($spaces, $column);
        } elseif (null === $this->layoutMetrics) {
            // Auto margins take the free space before justify-content does
            $spaces = FlexGeometry::layoutUnitSpaces($spaces, !array_any($line, static fn (int $index): bool => $autoMargins[$index][0] || $autoMargins[$index][1]));
        }
        $children = [];
        $mainAt = 0.0;
        foreach ($line as $offset => $index) {
            $mainAt += $spaces[$offset];
            $margin = $flex->margins[$index];
            $fragment = $flex->measured[$index];
            $box = $flex->boxes[$index];
            $alignment = LayoutUnits::selfAlignment($box->style, $style, false);
            $crossDimension = $column ? $fragment->bounds->width : $fragment->bounds->height;
            $crossAround = $column ? $margin[1] + $margin[3] : $margin[0] + $margin[2];
            $slack = $lineCross - $crossDimension - $crossAround;
            [$autoCrossStart, $autoCrossEnd] = $flex->autoCrossMargins[$index];
            // The percentages in a block resolve against the height it is stretched to, which is definite even where it
            // is the height of its content
            $percentages = !$column && $flex->horizontalWriting && $this->placements->percentageContent($box);
            if (!$autoCrossStart && !$autoCrossEnd && \in_array($alignment, ['normal', 'stretch'], true) && LayoutUnits::stretchable($box->style, $column ? 'width' : 'height') && ($column || !isset($box->style['-renderer-percentage-height'])) && ($percentages || $crossDimension !== max(0.0, $lineCross - $crossAround))) {
                $contentBox = $fragment->getContentBox();
                $crossChrome = $crossDimension - ($column ? $contentBox->width : $contentBox->height);
                $crossFont = $this->units->font($box->style, $style);
                $limits = $column ? $host->intrinsicWidthLimits($box, $box->style, $crossFont, max(0.0, $lineCross - $crossAround - $crossChrome)) : $box->style;
                $crossSize = $this->units->constrain(max(0.0, $lineCross - $crossAround), $limits, $column ? 'width' : 'height', $column ? $flex->width : ($flex->definiteHeight ?? $flex->height), $crossFont, $crossChrome);
                if (!$column && ($percentages || $crossSize !== $crossDimension && self::alignsInItsHeight($box)) && !$this->placements->keepsStretched()) {
                    // A flex or grid container aligns its own items in the height it is stretched to, and the
                    // percentages in a block resolve against it, once per size, whatever the sizes of the containers
                    // around it
                    $itemWidth = max(0.0, $mainSizes[$index] - $margin[1] - $margin[3]);
                    $unmargined = $box->with(array_replace($box->style, ['margin' => '0', 'margin-top' => '0', 'margin-right' => '0', 'margin-bottom' => '0', 'margin-left' => '0']));
                    $fragment = $this->placements->placement($box, 'row '.$flex->width.' '.$itemWidth.' '.$crossSize.($this->placements->availableHeightFree($box) ? '' : ' '.$flex->height), null === $flex->definiteHeight, static fn (): Fragment => $host->place($host->copiedBox($box, $unmargined), 0.0, 0.0, $flex->width, $flex->height, $style, null === $flex->definiteHeight, $itemWidth, [], $crossSize));
                } elseif ($column && $crossSize !== $crossDimension && self::isControl($box) && !$this->placements->keepsStretched()) {
                    // A control, which fits its content as a block, lays its content out in the width it is stretched
                    // to, as Chrome centers the label of a button
                    $height = $this->laidOut($flex, $index, $fragment)->bounds->height;
                    $unmargined = $box->with(array_replace($box->style, ['margin' => '0', 'margin-top' => '0', 'margin-right' => '0', 'margin-bottom' => '0', 'margin-left' => '0']));
                    $fragment = $this->placements->placement($box, 'column '.$flex->width.' '.$crossSize.' '.$height.($this->placements->availableHeightFree($box) ? '' : ' '.$flex->height), null === $flex->definiteHeight, static fn (): Fragment => $host->place($host->copiedBox($box, $unmargined), 0.0, 0.0, $flex->width, $flex->height, $style, null === $flex->definiteHeight, $crossSize, [], $height));
                } else {
                    $fragment = $this->laidOut($flex, $index, $fragment);
                    $fragment = $fragment->with(bounds: new Rect(0.0, 0.0, $column ? $crossSize : $fragment->bounds->width, $column ? $fragment->bounds->height : $crossSize), children: $column ? $fragment->children : $host->stretchedChildren($box, $fragment, $crossSize));
                }
                $slack = $lineCross - $crossSize - $crossAround;
            } else {
                $fragment = $this->laidOut($flex, $index, $fragment);
            }
            if (isset($flex->lineBaselines[$line[0]]) && null !== $baseline = $this->baselineOffset($flex, $index, $fragment)) {
                $crossShift = $flex->lineBaselines[$line[0]] - $baseline;
            } elseif (($autoCrossStart || $autoCrossEnd) && $slack < 0) {
                $crossShift = $crossRtl ? $slack : 0.0;
            } else {
                $crossShift = $autoCrossStart || $autoCrossEnd ? ($autoCrossStart ? ($autoCrossEnd ? $this->units->half($slack) : $slack) : 0.0) : match ($alignment) {
                    'center' => $this->units->half($slack),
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

    /**
     * The layout of an item from its placement, which only sized it when it holds stretched containers.
     */
    private function laidOut(FlexState $flex, int $index, Fragment $fragment): Fragment
    {
        return isset($flex->sized[$index]) && !$this->placements->isSizing() ? ($flex->sized[$index])() : $fragment;
    }

    /**
     * Whether a box places its children in the height it is given: a flex or grid container, whose items align or
     * stretch in its cross size.
     */
    private static function isControl(Box $box): bool
    {
        return null === $box->pseudoElement && null === $box->image && null === $box->replacedContent && $box->node instanceof \Dom\Element && Namespaces::HTML === $box->node->namespaceURI && \in_array($box->node->localName, ['button', 'input', 'select', 'textarea'], true);
    }

    private static function alignsInItsHeight(Box $box): bool
    {
        return \in_array($box->display, ['flex', 'inline-flex', 'grid', 'inline-grid'], true) && 'horizontal-tb' === ($box->style['writing-mode'] ?? 'horizontal-tb');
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
