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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Geometry\Rect;

/**
 * @internal
 */
final class GridLayout
{
    private \SplObjectStorage $subgridTracks;
    /** @var \SplObjectStorage<Box, bool> Whether a box holds a row subgrid among its descendants, in this pass */
    private \SplObjectStorage $rowSubgridHolders;

    public function __construct(private readonly LayoutUnits $units, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly PlacementMemo $placements = new PlacementMemo(), private readonly LayoutBudget $budget = new LayoutBudget())
    {
        $this->subgridTracks = new \SplObjectStorage();
        $this->rowSubgridHolders = new \SplObjectStorage();
    }

    public function reset(): void
    {
        $this->subgridTracks = new \SplObjectStorage();
        $this->rowSubgridHolders = new \SplObjectStorage();
    }

    /**
     * The number of subgrids given tracks by their parent grid in this pass.
     */
    public function subgridCount(): int
    {
        return \count($this->subgridTracks);
    }

    public function grid(FormattingContextHostInterface $host, Box $owner, array $boxes, float $x, float $y, float $width, float $height, array $style, FontStyle $font, float $verticalChrome, float $gutterBlock = 0.0, ?float $usedContentHeight = null, array $positioned = [], bool $autoWidthAllowed = false, ?ViewportGuess $pastViewport = null): array
    {
        $boxes = FlexGeometry::ordered($boxes);
        // The rows are sized with the percentage heights of the items as auto, which then resolve against their areas
        $definiteHeight = FlexGeometry::definiteHeight($this->units, $style, $height, $font, $verticalChrome, $gutterBlock, $usedContentHeight);
        // and so are they in a grid of a definite height, like Chrome, for items without percentage heights inside, whose
        // measures at automatic heights count against the budget
        $percentageHeights = FlexGeometry::autoPercentageHeights($host, $this->placements, $boxes, $style, null === $definiteHeight || $this->budget->gridRelayouts > 0 ? null : $definiteHeight);
        if (null !== $definiteHeight) {
            $percentageHeights = array_filter($percentageHeights, fn (int $index): bool => !$this->placements->percentageContent($boxes[$index]), \ARRAY_FILTER_USE_KEY);
        }
        $grid = $this->gridState($owner, array_replace($boxes, $percentageHeights), $width, $height, $style, $font, $usedContentHeight, $autoWidthAllowed);
        $grid->definiteHeight = $definiteHeight;
        // Like Chrome, a percentage row gap of a horizontal grid is one of its content height, none while the rows size
        // that height (CSS Box Alignment 3, 8.3)
        $percentageRowGap = !$grid->verticalGrid && !isset($grid->inheritedTracks['row-span']) && str_contains($style['row-gap'] ?? '', '%');
        if ($percentageRowGap) {
            $grid->rowGap = FlexGeometry::gap($this->units, $style, false, $definiteHeight ?? 0.0, $font, true);
        }
        $inherited = $grid->inheritedTracks;
        if (isset($inherited['row-span']) && \count($inherited['rows'] ?? []) >= $inherited['row-span']) {
            // A row subgrid given its rows already has its percentage gap, which the row subgrids in it then measure in
            $padding = $host->padding($owner, $style, $grid->width, $font);
            $border = $this->units->borders($style, $grid->width, $font);
            $this->subgridPercentageGap($grid, $inherited['rows'], $padding[0] + $padding[2] + $border[0] + $border[2] + array_sum($inherited['row-margins'] ?? [0.0, 0.0]));
        }
        $this->placeItems($host, $grid, $positioned, null === $definiteHeight && !$grid->verticalGrid);
        $grid->unplacedPadding = $this->unplacedPadding($host, $grid);
        if (isset($inherited['row-span'])) {
            // A row subgrid that places its content without them is as tall as its rows and the whole of its padding, its
            // margins only moving it
            $tracks = $this->subgridTracks[$owner];
            $this->subgridTracks[$owner] = ['unplaced' => null === $grid->unplacedPadding ? 0.0 : array_sum($grid->unplacedPadding) + array_sum($tracks['row-margins']) - array_sum($tracks['needed-margins'])] + $tracks;
        }
        if (null !== $grid->unplacedPadding) {
            [$paddingAbove, $paddingBelow] = $grid->unplacedPadding;
            // which it lays its content out in, at a definite height that leaves them out
            $y -= $paddingAbove;
            if (null !== $definiteHeight && !isset($grid->inheritedTracks['row-span'])) {
                $definiteHeight = $grid->definiteHeight = $definiteHeight + $paddingAbove + $paddingBelow;
                $grid->rowRoom += $paddingAbove + $paddingBelow;
                [$rowTracks, $autoRows] = $this->rowTracks($grid, $grid->rowRoom);
                $grid->rows = self::implicitTracks(\array_slice($rowTracks, 0, $grid->explicitRows), $autoRows, $grid->rowLead, $grid->rowCount);
            }
        }
        if ($this->placesColumnsAsMeasured($grid)) {
            // Like Chrome, a row subgrid of columns of fixed lengths in columns without fixed maximums places them as it was
            // first measured, at an indefinite width: without the percentages of its horizontal padding and column gap, and
            // at its start
            $padding = $host->padding($owner, $style, $grid->width, $font);
            $measured = $host->padding($owner, $owner->style, 0.0, $font);
            $x -= $padding[3] - $measured[3];
            $grid->columnRoom += $padding[1] - $measured[1] + $padding[3] - $measured[3];
            $grid->columnGap = FlexGeometry::gap($this->units, $style, true, 0.0, $font, false);
            $grid->columnsAsMeasured = true;
        }
        if (!$grid->verticalGrid) {
            $grid->percentageHeights = array_intersect_key($boxes, $percentageHeights);
        }
        // Like Chrome (CSS Grid 1 12.1, step 3), the columns are sized again once the rows give the items of an aspect ratio
        // stretched along them their widths, and the rows again if the columns change
        $sizeAgain = $this->columnWidths($host, $grid);
        if ($grid->verticalGrid) {
            $definiteHeight = $grid->autoBlock ? null : $width;
        }
        $minimumHeight = null === $definiteHeight && !$grid->verticalGrid ? $this->minimumHeight($style, $font, $verticalChrome, $gutterBlock) : null;
        // A grid as tall as its rows is past the viewport as soon as they are
        $viewport = null === $definiteHeight && !$grid->verticalGrid && !$grid->verticalWriting ? $pastViewport : null;
        [$measured, $rowMetrics, $deferHorizontal] = $this->measureItems($host, $grid, $usedContentHeight, $viewport);
        $this->rowHeights($host, $grid, $rowMetrics, $definiteHeight, $minimumHeight);
        // Like Chrome, the rows of a grid of an automatic height sized again fill the height that their first sizing gave
        // it, which their percentages and those of its gap resolve against (CSS Grid 1, 7.2.1)
        // as do flexible rows, in which the percentages of the edges of row subgrids count
        $flexibleEdges = null === $definiteHeight && !$grid->verticalGrid && $grid->percentageEdgeMetrics && array_any($grid->rows, static fn (array $track): bool => 'fr' === $track['kind']);
        $resized = $replace = false;
        if (($grid->autoPercentageRows || $flexibleEdges) && $this->budget->gridRelayouts > 0) {
            $definiteHeight = $this->firstHeight($grid, $percentageRowGap, $verticalChrome, $gutterBlock, $minimumHeight);
            if ($grid->autoPercentageRows) {
                [$rowTracks, $autoRows] = $this->rowTracks($grid, $definiteHeight);
                // as many as the first sizing repeated, which the items are placed in
                $grid->rows = self::implicitTracks(\array_slice($rowTracks, 0, $grid->explicitRows), $autoRows, $grid->rowLead, $grid->rowCount);
            }
            $resized = $replace = true;
        }
        if ($sizeAgain && $this->budget->gridRelayouts > 0) {
            $widths = $grid->widths;
            $this->columnWidths($host, $grid);
            if ($widths !== $grid->widths) {
                if (null === $definiteHeight && !$grid->verticalGrid) {
                    $definiteHeight = $this->firstHeight($grid, $percentageRowGap, $verticalChrome, $gutterBlock, $minimumHeight);
                }
                // which lays out the items again, and each level of such grids in them twice
                [$measured, $rowMetrics, $deferHorizontal] = $this->relayout(fn (): array => $this->measureItems($host, $grid, $usedContentHeight, $viewport));
                $resized = true;
            }
        }
        if ($resized) {
            foreach ($grid->percentageEdgeMetrics as $index => $outer) {
                $rowMetrics[$index] = self::offsetMetric($rowMetrics[$index], $outer);
            }
            $heights = $grid->heights;
            $this->rowHeights($host, $grid, $rowMetrics, $definiteHeight, $minimumHeight);
            // Rows that the percentages change place the items in them again, which counts against the budget
            $replace = $replace && $heights !== $grid->heights;
        }
        $contentHeight = array_sum($grid->heights) - array_sum($grid->rowDeficits) + $grid->rowGap * max(0, $grid->rowCount - 1);
        if ($percentageRowGap && null === $definiteHeight) {
            $grid->rowGap = FlexGeometry::gap($this->units, $style, false, max($contentHeight, $minimumHeight ?? 0.0), $font, true);
            if (null !== $minimumHeight && $grid->rowGap > 0.0) {
                $this->rowHeights($host, $grid, $rowMetrics, null, $minimumHeight);
                $contentHeight = array_sum($grid->heights) - array_sum($grid->rowDeficits) + $grid->rowGap * max(0, $grid->rowCount - 1);
            }
        }
        $arrange = fn (): array => $this->arrangeItems($host, $grid, $measured, $deferHorizontal, $x, $y, $definiteHeight ?? $contentHeight, $contentHeight);
        $children = $replace ? $this->relayout($arrange) : $arrange();

        return [$children, $grid->verticalGrid ? $grid->columnRoom : ($definiteHeight ?? $contentHeight), $grid->verticalGrid && $grid->autoBlock ? $contentHeight : null];
    }

    /**
     * The content height that the first sizing of the rows of a grid of an automatic height gives it, at most its maximum
     * and at least its definite minimum height (a percentage left out), which a percentage gap then resolves against.
     */
    private function firstHeight(GridState $grid, bool $percentageRowGap, float $verticalChrome, float $gutterBlock, ?float $minimumHeight): float
    {
        $height = array_sum($grid->heights) - array_sum($grid->rowDeficits) + $grid->rowGap * max(0, $grid->rowCount - 1);
        $maximum = $grid->style['max-height'] ?? 'none';
        if (!str_contains($maximum, '%') && null !== $limit = $this->units->length($maximum, 0.0, $grid->font, 'max-height', true)) {
            $height = min($height, max(0.0, $limit - ('border-box' === ($grid->style['box-sizing'] ?? '') ? $verticalChrome : $gutterBlock)));
        }
        // which the minimum overrides
        $height = max($minimumHeight ?? 0.0, $height);
        if ($percentageRowGap) {
            $grid->rowGap = FlexGeometry::gap($this->units, $grid->style, false, $height, $grid->font, true);
        }

        return $height;
    }

    /**
     * The definite minimum content height of a grid of an indefinite height, if it has one; a percentage is left out.
     *
     * @param array<string, string> $style
     */
    private function minimumHeight(array $style, FontStyle $font, float $verticalChrome, float $gutterBlock): ?float
    {
        $declared = $style['min-height'] ?? 'auto';
        if (str_contains($declared, '%') || null === $minimum = $this->units->length($declared, 0.0, $font, 'min-height', true)) {
            return null;
        }

        return $minimum > 0.0 ? max(0.0, $minimum - ('border-box' === ($style['box-sizing'] ?? '') ? $verticalChrome : $gutterBlock)) : null;
    }

    /**
     * The max-content or min-content width of a horizontal grid: the columns its items are placed in, each as wide as
     * the widest contribution of the items it holds alone, plus the gaps; null when the columns depend on the grid
     * width or on their parent grid, or for a max-content width, on the min-content widths of the items. A subgrid of
     * rows only has columns of its own, whether or not its parent has given it its rows yet, so that it measures the
     * same before and after.
     *
     * Under a min-content constraint the free space is zero (CSS Grid 1, 12.6 and 12.7): no column grows past its
     * base size, a flexible one included.
     *
     * @param list<array{Box, float}> $items The in-flow items and their contributions of that size
     * @param array<string, string>   $style
     */
    public function contentWidth(FormattingContextHostInterface $host, Box $owner, array $items, array $style, FontStyle $font, bool $minimum = false): ?float
    {
        if ('normal' !== ($style['reading-flow'] ?? 'normal') || 'horizontal-tb' !== strtolower($style['writing-mode'] ?? 'horizontal-tb') || isset(($this->subgridTracks[$owner] ?? [])['columns'])
            || array_any(['grid-template-columns', 'grid-auto-columns'], static fn (string $property): bool => str_contains($style[$property] ?? '', 'subgrid'))) {
            return null;
        }
        $contributions = new \SplObjectStorage();
        foreach ($items as [$box, $outer]) {
            $contributions[$box] = $outer;
        }
        $grid = $this->gridState($owner, FlexGeometry::ordered(array_column($items, 0)), 0.0, 0.0, $style, $font, null, false);
        // Like Chrome, percentages of its columns are automatic, those of its gaps none, and those of its rows resolve
        // against its definite height, automatic without one (CSS Grid 1, 7.2.1)
        $room = $this->definiteRowRoom($host, $owner, $style, $font);
        $grid->rowRoom = $room ?? 0.0;
        // A minimum height repeats the rows, but leaves the percentages automatic as in layout, where they resolve against the
        // height the content gives
        $this->placeItems($host, $grid, [], null === $room || null === $this->units->length($style['height'] ?? 'auto', 0.0, $font, 'height', true), true);
        foreach ($grid->boxes as $index => $box) {
            // An item measured at the height of its area, as in layout, contributes the width it has there
            $itemFont = $this->units->font($box->style, $style);
            $padding = $host->padding($box, $box->style, 0.0, $itemFont);
            $border = $this->units->borders($box->style, 0.0, $itemFont);
            if ($box !== $measured = $this->measuredItem($host, $grid, $index, $box, $this->units->edges($box->style, 'margin', 0.0, $itemFont), $padding[0] + $padding[2] + $border[0] + $border[2])) {
                $contributions[$box] = $host->intrinsicChildContribution($measured, $itemFont, null, $minimum);
            }
        }
        $sizes = $this->intrinsicColumns($host, $grid, $style, $contributions, $minimum);
        // Like Chrome (CSS Grid 1, 12.1, step 3), the columns are sized again once the rows give the items of an aspect ratio
        // stretched along them their widths
        if ($this->transferRowSizes($host, $owner, $grid, $style, $font, $contributions, $sizes, $minimum)) {
            $sizes = $this->intrinsicColumns($host, $grid, $style, $contributions, $minimum);
        }

        return array_sum($sizes) + $grid->columnGap * max(0, $grid->columnCount - 1);
    }

    /**
     * The sizes of the columns of a grid under a min-content or max-content constraint, from the contributions of its items.
     *
     * @param array<string, string> $style
     *
     * @return array<int, float>
     */
    private function intrinsicColumns(FormattingContextHostInterface $host, GridState $grid, array $style, \SplObjectStorage $contributions, bool $minimum): array
    {
        $content = array_fill(0, $grid->columnCount, 0.0);
        $spanning = $subgridSpans = $subgridBases = $subgridMinimums = $subgridLimits = $subgridUnclamped = $subgridFilled = [];
        foreach ($grid->placed as $index => [, $column, $rowSpan, $span]) {
            if (self::isSubgrid($grid->boxes[$index], 'grid-template-columns')) {
                // A column subgrid contributes its items to the columns they are in, as in layout
                $inner = [];
                foreach ($this->subgridContributions($host, $grid->boxes[$index], \array_slice($grid->columns, $column, $span), $rowSpan, 0.0, $style, $grid->columnGap, 0, $inner) as $offset => [$preferred, $lowest, $item, $lowestAuto, $specified]) {
                    if (null !== $specified && 'auto' === ($grid->columns[$column + $offset]['minimumContent'] ?? null)) {
                        $subgridUnclamped[$column + $offset] = max($subgridUnclamped[$column + $offset] ?? 0.0, $specified);
                    }
                    // Like Chrome, under a min-content constraint an automatic minimum takes the minimum contribution
                    $lowestAuto = 'auto' === GridGeometry::minimumFunction($grid->columns[$column + $offset]) ? $lowestAuto : $lowest;
                    // and, like Chrome, its edges alone give no flexible column of a fixed minimum a size
                    if ($item || 'fr' !== $grid->columns[$column + $offset]['kind'] || $grid->columns[$column + $offset]['minimum'] < 0) {
                        $content[$column + $offset] = max($content[$column + $offset], $minimum ? $lowestAuto : $preferred);
                    }
                    $subgridBases[$column + $offset] = max($subgridBases[$column + $offset] ?? 0.0, $lowest);
                    $subgridMinimums[$column + $offset] = max($subgridMinimums[$column + $offset] ?? 0.0, $lowestAuto);
                    $subgridLimits[$column + $offset] = max($subgridLimits[$column + $offset] ?? 0.0, $preferred);
                    if ($item) {
                        $subgridFilled[$column + $offset] = true;
                    }
                }
                foreach ($inner as [$offset, $innerSpan, $lowest, $preferred, $item, $itemStyle, $extra]) {
                    $subgridSpans[] = [$column + $offset, $innerSpan, $lowest, $preferred, $item, $itemStyle, $extra];
                }
            } elseif (1 === $span) {
                $box = $grid->boxes[$index];
                // Like Chrome, under a min-content constraint an automatic minimum takes the minimum contribution
                $content[$column] = max($content[$column], $minimum && 'auto' === GridGeometry::minimumFunction($grid->columns[$column]) ? $this->minimumContribution($host, $box, $style, 0.0, $contributions[$box]) : $contributions[$box]);
            } else {
                $spanning[] = $index;
            }
        }
        $single = $content;
        $fraction = 0.0;
        foreach ($minimum ? [] : $grid->columns as $index => $track) {
            if ('fr' === $track['kind']) {
                // A fixed minimum, as in minmax(200px, 1fr), is the base size of the track
                $fraction = max($fraction, max($content[$index], $track['minimum']) / max(1.0, $track['size']));
            }
        }
        usort($spanning, static fn (int $first, int $second): int => $grid->placed[$first][3] <=> $grid->placed[$second][3]);
        $spanned = $spanningItems = $spannedSizes = $flexible = $fractionItems = [];
        $spannedBases = null;
        foreach ($spanning as $index) {
            [, $column, , $span] = $grid->placed[$index];
            $columns = \array_slice($grid->columns, $column, $span, true);
            if ($minimum && array_any($columns, static fn (array $track): bool => 'fr' === $track['kind'])) {
                // An item that spans flexible columns grows their base sizes when there is no free space, with only the
                // minimum it specifies (CSS Grid 1, 6.6)
                $box = $grid->boxes[$index];
                $itemMaxContent = array_any($columns, static fn (array $track): bool => 'max-content' === ($track['minimumContent'] ?? null)) ? $host->intrinsicChildContribution($box, $this->units->font($box->style, $style), null, false, 0.0, 0.0) : 0.0;
                $flexible[] = [$column, $span, $this->flexibleMinimum($host, $box, $style, 0.0, $contributions[$box]), $contributions[$box], $itemMaxContent];
                continue;
            }
            if ($factors = array_sum(\array_map(static fn (array $track): float => 'fr' === $track['kind'] ? $track['size'] : 0.0, $columns))) {
                // and sizes the fr from what the other columns leave it otherwise, once they are sized
                $box = $grid->boxes[$index];
                // of the minimum it specifies, from its min-content contribution
                $least = $host->intrinsicChildContribution($box, $this->units->font($box->style, $style), null, true, 0.0, 0.0);
                $fractionItems[] = [$column, $span, $this->flexibleMinimum($host, $box, $style, 0.0, $least), $contributions[$box], $factors];
                continue;
            }
            // The items of several columns without a flexible one size them from their growth limits
            $spanned += array_fill_keys(array_keys($columns), true);
            $box = $grid->boxes[$index];
            $other = $host->intrinsicChildContribution($box, $this->units->font($box->style, $style), null, !$minimum, 0.0, 0.0);
            [$least, $most] = $minimum ? [$contributions[$box], $other] : [$other, $contributions[$box]];
            // Like Chrome, with the minimum contribution as in layout, not the limited min-content one (CSS Grid 1, 11.5)
            $spanningItems[] = [$column, $span, $this->spanningMinimum($host, $box, $style, 0.0, $least, $columns, $grid->columnGap, false), $least, $most];
        }
        foreach ($subgridSpans as [$column, $span, $least, $most, $item, $itemStyle, $extra]) {
            $columns = \array_slice($grid->columns, $column, $span, true);
            // with only the minimum it specifies across flexible columns, and the edges around it
            $specified = $this->flexibleMinimum($host, $item, $itemStyle, 0.0, $least - $extra) + $extra;
            if ($minimum && array_any($columns, static fn (array $track): bool => 'fr' === $track['kind'])) {
                $flexible[] = [$column, $span, $specified, $least, 0.0];
            } elseif ($factors = array_sum(\array_map(static fn (array $track): float => 'fr' === $track['kind'] ? $track['size'] : 0.0, $columns))) {
                $fractionItems[] = [$column, $span, $specified, $minimum ? $least : $most, $factors];
            } else {
                $spanned += array_fill_keys(array_keys($columns), true);
                $spanningItems[] = [$column, $span, $this->spanningMinimum($host, $item, $itemStyle, 0.0, $least - $extra, $columns, $grid->columnGap, false) + $extra, $least, $most];
            }
        }
        // which all size them by their spans, the fewest first
        usort($spanningItems, static fn (array $first, array $second): int => $first[1] <=> $second[1]);
        if ($spanningItems || !$minimum && array_any($grid->columns, static fn (array $track): bool => 'min-content' === ($track['content'] ?? null))) {
            // Sized as in layout, from the base sizes under a min-content constraint and the growth limits under a
            // max-content one, which are the min-content contributions for a min-content maximum
            $filled = array_fill_keys(array_column(array_filter($grid->placed, static fn (array $item): bool => 1 === $item[3]), 1), true) + $subgridFilled;
            // from the contributions of the requested size given, and only those of the other size measured, with those of
            // its column subgrids
            $minContents = $this->contentContributions($host, $grid, $style, true, $subgridMinimums, $subgridUnclamped, $subgridBases);
            $other = $minimum ? $this->contentContributions($host, $grid, $style, false, $subgridLimits)[0] : $minContents[0];
            [$spannedBases, $limits] = GridGeometry::spanned($grid->columns, $minimum ? $other : $single, $minimum ? $single : $other, $filled, $spanningItems, $grid->columnGap, unclamped: $minContents[1], minContent: $minContents[2]);
            $spannedSizes = $minimum ? $spannedBases : $limits;
        }
        $sizes = [];
        $minContent = $maxContent = null;
        foreach ($grid->columns as $index => $track) {
            $limit = $track['maximum'] ?? \INF;
            if (!$minimum && 'auto' === $track['kind'] && $content[$index] > $limit && !isset($spanned[$index])) {
                // A fit-content() column stops at its limit, but not below the min-content contribution of its items
                $floor = $track['minimum'] < 0 ? ($minContent ??= $this->contentContributions($host, $grid, $style, true, $subgridMinimums, $subgridUnclamped))[0][$index] ?? 0.0 : $track['minimum'];
                $content[$index] = max($floor, $limit);
            }
            if ($minimum && ('max-content' === ($track['minimumContent'] ?? null) || 'max-content' === ($track['content'] ?? null) && $track['minimum'] < 0)) {
                // A max-content minimum is the base size, the max-content contributions of the items
                $content[$index] = ($maxContent ??= $this->contentContributions($host, $grid, $style, false, $subgridLimits))[0][$index] ?? 0.0;
            }
            if ('fixed' === $track['kind'] && \in_array($track['minimumContent'] ?? null, ['min-content', 'max-content', 'auto'], true)) {
                // A column of a min-content or max-content minimum is at least as wide as that content size, which its
                // fixed maximum does not clamp as it does an auto minimum but for the items of a specified size
                $minContent ??= $this->contentContributions($host, $grid, $style, true, $subgridMinimums, $subgridUnclamped);
                $floor = match ($track['minimumContent']) {
                    'max-content' => $content[$index],
                    'min-content' => $minimum ? $content[$index] : $minContent[0][$index] ?? 0.0,
                    default => max($minimum ? min($content[$index], $track['size']) : 0.0, $minContent[1][$index] ?? 0.0),
                };
                // Under a min-content constraint the column keeps its base size
                $track['size'] = $minimum ? $floor : max($track['size'], $floor);
            } elseif ($minimum && 'fixed' === $track['kind']) {
                $track['size'] = $track['minimum'];
            }
            $sizes[$index] = match ($track['kind']) {
                // an intrinsic minimum at least the base size the items that span it give it
                'fixed' => max($track['size'], isset($track['minimumContent']) ? $spannedSizes[$index] ?? 0.0 : 0.0),
                'fr' => $minimum ? ($track['minimum'] < 0 ? $content[$index] : $track['minimum']) : max($fraction * $track['size'], $track['minimum']),
                // Under a min-content constraint a fixed minimum is the base size, which no free space grows
                default => $spannedSizes[$index] ?? ($minimum && $track['minimum'] >= 0 && !isset($track['minimumContent']) ? $track['minimum'] : max($content[$index], $track['minimum'])),
            };
        }

        if ($fractionItems) {
            // Of the minimum it specifies from their base sizes, of its contribution from their sizes (CSS Grid 1, 12.5 and 12.7)
            // under a max-content constraint, the base sizes are those the minimum contributions give, as under a min-content one
            [$bases, $unclamped] = $this->contentContributions($host, $grid, $style, true, $subgridMinimums, $subgridUnclamped, $subgridBases);
            $maxContent = null;
            foreach ($fractionItems as [$column, $span, $least, $fill, $factors]) {
                $columns = \array_slice($grid->columns, $column, $span, true);
                // Like Chrome, only flexible columns of an intrinsic minimum take that minimum (CSS Grid 1, 12.5.1)
                $least = array_any($columns, static fn (array $track): bool => 'fr' === $track['kind'] && $track['minimum'] < 0) ? $least - $grid->columnGap * ($span - 1) : 0.0;
                $fill -= $grid->columnGap * ($span - 1);
                foreach ($columns as $index => $track) {
                    if ('fr' !== $track['kind']) {
                        // with the contributions of its column subgrids
                        $base = ('max-content' === GridGeometry::minimumFunction($track) ? $maxContent ??= $this->contentContributions($host, $grid, $style, false, $subgridLimits)[0] : $bases)[$index] ?? 0.0;
                        $least -= self::intrinsicBase($track, $base, $unclamped[$index] ?? 0.0, $spannedBases[$index] ?? null);
                        $fill -= $sizes[$index];
                    }
                }
                $fraction = max($fraction, $least / max(1.0, $factors), $fill / max(1.0, $factors));
            }
            foreach ($grid->columns as $index => $track) {
                if ('fr' === $track['kind']) {
                    $sizes[$index] = max($fraction * $track['size'], $track['minimum']);
                }
            }
        }

        return $flexible ? GridGeometry::flexibleSpanned($grid->columns, $sizes, $flexible, $grid->columnGap) : $sizes;
    }

    /**
     * The base size of a column under a max-content constraint: its fixed minimum, or else the contributions of its items
     * for its minimum, clamped by a fixed maximum for an automatic minimum but for the minimums they specify, at least
     * what the items of several columns give it.
     *
     * @param array<string, mixed> $track
     */
    private static function intrinsicBase(array $track, float $content, float $unclamped, ?float $spanned): float
    {
        return max(match (GridGeometry::minimumFunction($track)) {
            null => $track['minimum'],
            'auto' => 'fixed' === $track['kind'] ? max(min($content, $track['size']), $unclamped) : $content,
            default => $content,
        }, $spanned ?? 0.0);
    }

    /**
     * Raises the contributions of the items of an aspect ratio stretched along rows to the widths that the rows give them,
     * once the rows are sized from the columns: fixed rows, and in a grid of a definite height or minimum height, the
     * others, which share what the fixed ones leave from the heights that the columns give their items; when a subgrid
     * takes one of several such rows, their heights are unknown, and only the items in fixed rows take theirs. Whether a
     * contribution grew.
     *
     * @param array<string, string> $style
     * @param array<int, float>     $columns
     */
    private function transferRowSizes(FormattingContextHostInterface $host, Box $owner, GridState $grid, array $style, FontStyle $font, \SplObjectStorage $contributions, array $columns, bool $minimum): bool
    {
        $ratios = [];
        foreach ($grid->placed as $index => $placement) {
            if (null !== ($sizing = $this->ratioSizing($grid->boxes[$index], $style)) && $sizing[3]) {
                $ratios[$index] = $sizing;
            }
        }
        if (!$ratios) {
            return false;
        }
        $rows = $this->transferredRows($host, $owner, $grid, $style, $font, $contributions, $columns, $ratios);
        $grown = false;
        foreach ($ratios as $index => [$ratio]) {
            [$row, , $rowSpan] = $grid->placed[$index];
            $tracks = \array_slice($rows, $row, $rowSpan);
            if (\in_array(null, $tracks, true)) {
                continue;
            }
            $box = $grid->boxes[$index];
            $itemFont = $this->units->font($box->style, $style);
            $margin = $this->units->edges($box->style, 'margin', 0.0, $itemFont);
            $transferred = $this->units->ratioWidth($box, $ratio, array_sum($tracks) + $grid->rowGap * ($rowSpan - 1), 0.0, $itemFont, $margin, $host->padding($box, $box->style, 0.0, $itemFont), $this->units->borders($box->style, 0.0, $itemFont)) + $margin[1] + $margin[3];
            // which replaces the natural width of a replaced element, and is at least the content of another, as in layout
            $replaced = null !== $box->image || null !== $box->replacedContent;
            $visible = 'auto' === ($box->style['min-width'] ?? 'auto') && \in_array($box->style['overflow-x'] ?? $box->style['overflow'] ?? 'visible', ['visible', 'clip'], true);
            $contribution = match (true) {
                $replaced && (!$minimum || $visible) => $transferred,
                $replaced => min($contributions[$box], $transferred),
                !$minimum || $visible => max($contributions[$box], $transferred),
                default => $contributions[$box],
            };
            $grown = $grown || $contribution !== $contributions[$box];
            $contributions[$box] = $contribution;
        }

        return $grown;
    }

    /**
     * The heights of the rows of a grid sized from its columns, see transferRowSizes(); null for those unknown.
     *
     * @param array<string, string>                      $style
     * @param array<int, float>                          $columns
     * @param array<int, array{float, bool, bool, bool}> $ratios
     *
     * @return array<int, ?float>
     */
    private function transferredRows(FormattingContextHostInterface $host, Box $owner, GridState $grid, array $style, FontStyle $font, \SplObjectStorage $contributions, array $columns, array $ratios): array
    {
        $rows = [];
        foreach ($grid->rows as $index => $track) {
            $rows[$index] = 'fixed' === $track['kind'] && !isset($track['minimumContent']) ? max($track['minimum'], $track['size']) : null;
        }
        if (!\in_array(null, $rows, true) || self::percentageRows($style)) {
            return $rows;
        }
        if (null !== $room = $this->definiteRowRoom($host, $owner, $style, $font)) {
            $metrics = $this->estimatedRowMetrics($host, $grid, $style, $contributions, $columns, $ratios, $rows);
        } elseif ($this->budget->gridRelayouts > 0) {
            // A grid of an automatic height estimates its rows from the layout of its items
            $metrics = $this->relayout(fn (): ?array => $this->estimatedRowMetrics($host, $grid, $style, $contributions, $columns, $ratios, $rows));
        } else {
            return $rows;
        }
        if (null === $metrics) {
            return $rows;
        }
        if (null === $room) {
            // In a grid of an automatic height, the rows take their content, as in layout
            return \array_map(static fn (?float $size, float $height): float => $size ?? $height, $rows, self::indefiniteRows($grid, $metrics));
        }
        [$bases, $floors, $least, $flexible] = self::rowContent($grid, $metrics);
        $stretch = \in_array($style['align-content'] ?? 'normal', ['normal', 'stretch'], true);
        foreach (GridGeometry::resolve($grid->rows, $room, $grid->rowGap, $bases, $least, $stretch, $floors, null, $flexible, $bases) as $index => $size) {
            $rows[$index] ??= $size;
        }

        return $rows;
    }

    /**
     * Whether a row subgrid is among the descendants of a box, which each box of the pass is looked at once for.
     */
    private function holdsRowSubgrid(Box $box): bool
    {
        if (isset($this->rowSubgridHolders[$box])) {
            return $this->rowSubgridHolders[$box];
        }
        $holds = false;
        foreach ($box->children as $child) {
            if (self::isSubgrid($child, 'grid-template-rows') || $this->holdsRowSubgrid($child)) {
                $holds = true;
                break;
            }
        }

        return $this->rowSubgridHolders[$box] = $holds;
    }

    /**
     * Lays out items again to size the tracks of a grid from those of the other axis: each level of such grids nested in
     * the items does it again, once per level around it, and what they place counts against a budget of the pass.
     *
     * @template T
     *
     * @param \Closure(): T $layout
     *
     * @return T
     */
    private function relayout(\Closure $layout): mixed
    {
        $placements = $this->budget->placements;
        $allowance = $this->budget->gridRelayouts;
        try {
            return $layout();
        } finally {
            $this->budget->gridRelayouts = $allowance - ($placements - $this->budget->placements);
        }
    }

    /**
     * The heights that the items in rows of unknown heights need from them, for transferredRows(); null when a subgrid
     * makes several rows unknown.
     *
     * @param array<string, string>                      $style
     * @param array<int, float>                          $columns
     * @param array<int, array{float, bool, bool, bool}> $ratios
     * @param array<int, ?float>                         $rows
     *
     * @return list<array{row: int, span: int, height: float, explicit?: ?float, edges?: float, edge?: true, inset?: float}>|null
     */
    private function estimatedRowMetrics(FormattingContextHostInterface $host, GridState $grid, array $style, \SplObjectStorage $contributions, array $columns, array $ratios, array $rows): ?array
    {
        $several = \count(array_filter($rows, static fn (?float $size): bool => null === $size)) > 1;
        $metrics = [];
        foreach ($grid->placed as $index => [$row, $column, $rowSpan, $span]) {
            if (!\in_array(null, \array_slice($rows, $row, $rowSpan), true)) {
                continue;
            }
            $box = $grid->boxes[$index];
            if (self::isSubgrid($box, 'grid-template-columns') || self::isSubgrid($box, 'grid-template-rows')) {
                // A subgrid in one of several rows of unknown heights makes them all unknown; in the only one, it can only
                // make it taller than its share of the room
                if ($several) {
                    return null;
                }
                continue;
            }
            $itemFont = $this->units->font($box->style, $style);
            $margin = $this->units->edges($box->style, 'margin', 0.0, $itemFont);
            $areaWidth = array_sum(\array_slice($columns, $column, $span)) + $grid->columnGap * ($span - 1);
            if (!isset($ratios[$index]) || 1 !== $rowSpan || $box->children || null !== $box->text || $box->node instanceof \Dom\Text) {
                // Like Chrome, another item is as tall as its layout in its columns
                $forced = $this->forcedWidth($host, $grid, $box, $itemFont, $margin, $areaWidth);
                $height = $this->placements->sizing($box, 'grid-rows '.$areaWidth.' '.$forced.' 0', true, static fn (): Fragment => $host->place($box, 0.0, 0.0, $areaWidth, 0.0, $style, true, $forced))->bounds->height;
                $height = max(0.0, $height + $margin[0] + $margin[2]);
                $metrics[] = ['row' => $row, 'span' => $rowSpan, 'height' => $height] + $this->rowMinimums($host, $box, $style, $areaWidth, $height);
                continue;
            }
            // An item of an aspect ratio without content is as tall as the width its columns, or for one that they do not
            // stretch, its own width give it
            $padding = $host->padding($box, $box->style, 0.0, $itemFont);
            $border = $this->units->borders($box->style, 0.0, $itemFont);
            $horizontal = $padding[1] + $padding[3] + $border[1] + $border[3];
            $vertical = $padding[0] + $padding[2] + $border[0] + $border[2];
            $width = ($ratios[$index][1] ? $areaWidth : $contributions[$box]) - $margin[1] - $margin[3];
            $height = LayoutUnits::borderBoxRatio($box->style) ? $width / $ratios[$index][0] : max(0.0, $width - $horizontal) / $ratios[$index][0] + $vertical;
            $metrics[] = ['row' => $row, 'span' => 1, 'height' => LayoutUnits::finite($this->units->constrain($height, $box->style, 'height', 0.0, $itemFont, $vertical)) + $margin[0] + $margin[2]];
        }

        return $metrics;
    }

    /**
     * The content height of a grid that its rows fill before their items are measured: its definite height, or else its
     * definite minimum height; null when neither is definite, or for a percentage.
     *
     * @param array<string, string> $style
     */
    private function definiteRowRoom(FormattingContextHostInterface $host, Box $owner, array $style, FontStyle $font): ?float
    {
        if (self::percentageRows($style)) {
            return null;
        }
        $padding = $host->padding($owner, $style, 0.0, $font);
        $border = $this->units->borders($style, 0.0, $font);
        $chrome = $padding[0] + $padding[2] + $border[0] + $border[2];
        if (null === $height = $this->units->length($style['height'] ?? 'auto', 0.0, $font, 'height', true)) {
            return $this->minimumHeight($style, $font, $chrome, $chrome);
        }

        return $this->units->constrain('border-box' === ($style['box-sizing'] ?? '') ? $height : $height + $chrome, $style, 'height', 0.0, $font, $chrome) - $chrome;
    }

    /**
     * Whether the heights or gaps of the rows of a grid depend on a percentage, unknown while its columns are measured.
     *
     * @param array<string, string> $style
     */
    private static function percentageRows(array $style): bool
    {
        return array_any(['height', 'min-height', 'max-height', 'row-gap', 'gap'], static fn (string $property): bool => str_contains($style[$property] ?? '', '%'));
    }

    /**
     * The min-content (minimum for an automatic minimum) or max-content contributions of the items that span a single
     * column to that column, the minimums that a fixed maximum does not clamp, and the contributions of the size asked for
     * themselves, in one pass over the items. A column subgrid contributes those of its items given instead.
     *
     * @param array<string, string>  $style
     * @param array<int, float>      $subgrids     The contributions of that size of the items of the column subgrids, by column
     * @param array<int, float>      $unclamped    The minimums those items specify in columns of an automatic minimum
     * @param array<int, float>|null $subgridSizes Their contributions of the size asked for themselves, when the first are
     *                                             minimum contributions
     *
     * @return array{array<int, float>, array<int, float>, array<int, float>}
     */
    private function contentContributions(FormattingContextHostInterface $host, GridState $grid, array $style, bool $minimum, array $subgrids, array $unclamped = [], ?array $subgridSizes = null): array
    {
        $contributions = $subgrids;
        $sizes = $subgridSizes ?? $subgrids;
        foreach ($grid->placed as $item => [, $column, , $span]) {
            $box = $grid->boxes[$item];
            if (1 !== $span || self::isSubgrid($box, 'grid-template-columns')) {
                continue;
            }
            $itemFont = $this->units->font($box->style, $style);
            // As in the layout of the columns, a specified width is the contribution
            $contribution = $host->intrinsicChildContribution($box, $itemFont, null, $minimum, 0.0, 0.0);
            // and an automatic minimum, the minimum contribution
            $sizes[$column] = max($sizes[$column] ?? 0.0, $contribution);
            $contributions[$column] = max($contributions[$column] ?? 0.0, $minimum && 'auto' === GridGeometry::minimumFunction($grid->columns[$column]) ? $this->minimumContribution($host, $box, $style, 0.0, $contribution) : $contribution);
            if ('auto' === ($grid->columns[$column]['minimumContent'] ?? null)) {
                $unclamped[$column] = max($unclamped[$column] ?? 0.0, $this->clampFloor($host, $box, $style, 0.0, $contribution));
            }
        }

        return [$contributions, $unclamped, $sizes];
    }

    /**
     * The minimum contribution of an item that a fixed maximum does not clamp: its min-content contribution if its size
     * does not depend on the grid, as a length or min-content does, or else the outer minimum size it specifies; null
     * when it is automatic (CSS Grid 1, 6.6). The size is the height in a grid whose columns run along it.
     *
     * @param array<string, string> $style
     */
    private function unclampedMinimum(FormattingContextHostInterface $host, Box $box, array $style, float $width, float $minContent, bool $vertical = false): ?float
    {
        $itemFont = $this->units->font($box->style, $style);
        [$size, $start, $end] = $vertical ? ['height', 0, 2] : ['width', 3, 1];
        $declared = strtolower(trim($box->style['min-'.$size] ?? 'auto'));
        if (!$vertical && 'max-content' === $declared) {
            // Like Chrome, a max-content minimum width wins over the width and the maximum width of the item
            return max($minContent, $host->intrinsicWidth($box, $itemFont) + $this->outerEdges($host, $box, $width, $itemFont, $start, $end, true));
        }
        $preferred = strtolower(trim($box->style[$size] ?? 'auto'));
        if ('auto' !== $preferred && !str_contains($preferred, '%') && !str_contains($preferred, 'fit-content') && !str_contains($preferred, 'stretch')) {
            // which a minimum of a length already clamps
            return $minContent;
        }
        if (!$vertical && \in_array($declared, ['min-content', 'fit-content'], true)) {
            // Like Chrome, a min-content or fit-content minimum width is the min-content contribution
            return $minContent;
        }
        // A percentage of the grid area, cyclic here, counts as auto
        if (str_contains($declared, '%') || null === $minimum = $this->units->length($declared, $width, $itemFont, 'min-'.$size, $vertical)) {
            return null;
        }

        return max(0.0, $minimum) + $this->outerEdges($host, $box, $width, $itemFont, $start, $end, !LayoutUnits::includesChrome($box->style, 'min-'.$size));
    }

    /**
     * The minimum contribution of an item in a track of an automatic minimum and a fixed maximum, which that maximum does
     * not clamp: the one unclampedMinimum() gives, or else, like Chrome, the margins, borders and padding of the item, as
     * the maximum clamps only its content box.
     *
     * @param array<string, string> $style
     */
    private function clampFloor(FormattingContextHostInterface $host, Box $box, array $style, float $width, float $minContent, bool $vertical = false): float
    {
        [$start, $end] = $vertical ? [0, 2] : [3, 1];

        return $this->unclampedMinimum($host, $box, $style, $width, $minContent, $vertical) ?? $this->outerEdges($host, $box, $width, $this->units->font($box->style, $style), $start, $end, true);
    }

    /**
     * The minimum contribution of an item that spans a flexible track (CSS Grid 1, 6.6): the one it specifies, or else
     * only its edges, as its automatic minimum is zero.
     *
     * @param array<string, string> $style
     */
    private function flexibleMinimum(FormattingContextHostInterface $host, Box $box, array $style, float $width, float $minContent, bool $vertical = false): float
    {
        [$start, $end] = $vertical ? [0, 2] : [3, 1];

        return $this->unclampedMinimum($host, $box, $style, $width, $minContent, $vertical) ?? $this->outerEdges($host, $box, $width, $this->units->font($box->style, $style), $start, $end, true);
    }

    /**
     * The minimum contribution of an item that spans several tracks (CSS Grid 1, 6.6): the one it specifies, or else its
     * content-based minimum, or else only its edges.
     *
     * @param array<string, string>       $style
     * @param array<array<string, mixed>> $tracks The tracks it spans
     */
    private function spanningMinimum(FormattingContextHostInterface $host, Box $box, array $style, float $width, float $minContent, array $tracks, float $gap, bool $vertical): float
    {
        if (null !== $minimum = $this->explicitMinimum($host, $box, $style, $width, $minContent, $vertical)) {
            return $minimum;
        }
        [$start, $end] = $vertical ? [0, 2] : [3, 1];
        $edges = $this->outerEdges($host, $box, $width, $this->units->font($box->style, $style), $start, $end, true);

        // Like Chrome, fixed maximums clamp the content-based minimum no further than the margins, borders and padding
        return null === ($minimum = GridGeometry::contentMinimum($tracks, $gap, $minContent)) ? $edges : max($minimum, $edges);
    }

    /**
     * What gives the minimum contribution of an item to its rows, which rowContent() takes for their tracks: the minimum it
     * specifies or the edges of a scroll container, null for its content-based minimum, and its vertical edges.
     *
     * @param array<string, string> $style
     *
     * @return array{explicit: ?float, edges: float}
     */
    private function rowMinimums(FormattingContextHostInterface $host, Box $box, array $style, float $width, float $height): array
    {
        return [
            'explicit' => $this->explicitMinimum($host, $box, $style, $width, $height, true),
            'edges' => $this->outerEdges($host, $box, $width, $this->units->font($box->style, $style), 0, 2, true),
        ];
    }

    /**
     * The minimum contribution of an item when it is not its content-based minimum (CSS Grid 1, 6.6): the outer size or
     * minimum size it specifies, or only the edges of a scroll container; null otherwise. The size is the height for a
     * vertical one.
     *
     * @param array<string, string> $style
     */
    private function explicitMinimum(FormattingContextHostInterface $host, Box $box, array $style, float $width, float $minContent, bool $vertical): ?float
    {
        if (null !== $minimum = $this->unclampedMinimum($host, $box, $style, $width, $minContent, $vertical)) {
            return $minimum;
        }
        if (\in_array($box->style[$vertical ? 'overflow-y' : 'overflow-x'] ?? $box->style['overflow'] ?? 'visible', ['visible', 'clip'], true)) {
            return null;
        }

        [$start, $end] = $vertical ? [0, 2] : [3, 1];

        return $this->outerEdges($host, $box, $width, $this->units->font($box->style, $style), $start, $end, true);
    }

    /**
     * The minimum contribution of an item to a column of an automatic minimum (CSS Grid 1, 6.6), like Chrome's: that of
     * its minimum width, or for an automatic one, its min-content contribution, but only its edges for a scroll container.
     */
    private function minimumContribution(FormattingContextHostInterface $host, Box $box, array $style, float $width, float $minContent): float
    {
        if ('auto' !== strtolower(trim($box->style['min-width'] ?? 'auto')) && null !== $minimum = $this->unclampedMinimum($host, $box, $style, $width, $minContent)) {
            return $minimum;
        }
        if (\in_array($box->style['overflow-x'] ?? $box->style['overflow'] ?? 'visible', ['visible', 'clip'], true)) {
            return $minContent;
        }

        return $this->outerEdges($host, $box, $width, $this->units->font($box->style, $style), 3, 1, true);
    }

    /**
     * The margins of an item on two sides, with its padding and borders there when its size leaves them out.
     */
    private function outerEdges(FormattingContextHostInterface $host, Box $box, float $width, FontStyle $font, int $start, int $end, bool $chrome): float
    {
        $margin = $this->units->edges($box->style, 'margin', $width, $font);
        if (!$chrome) {
            return $margin[$start] + $margin[$end];
        }
        $padding = $host->padding($box, $box->style, $width, $font);
        $border = $this->units->borders($box->style, $width, $font);

        return $padding[$start] + $padding[$end] + $border[$start] + $border[$end] + $margin[$start] + $margin[$end];
    }

    /** @param list<Box> $boxes */
    private function gridState(Box $owner, array $boxes, float $width, float $height, array $style, FontStyle $font, ?float $usedContentHeight, bool $autoWidthAllowed): GridState
    {
        $writingMode = strtolower($style['writing-mode'] ?? 'horizontal-tb');
        $grid = new GridState($owner, $boxes, $width, $height, $style, $font, \in_array($writingMode, ['vertical-rl', 'vertical-lr'], true));
        $grid->inheritedTracks = $this->subgridTracks[$owner] ?? null;
        if ($grid->verticalWriting) {
            $this->verticalGrid($grid, $usedContentHeight, $autoWidthAllowed);
        }
        $grid->inlineReverse = ($grid->verticalGrid || !$grid->verticalWriting) && 'rtl' === strtolower($style['direction'] ?? 'ltr');
        $grid->blockReverse = $grid->verticalGrid && 'vertical-rl' === $writingMode;
        $grid->columnRoom = $grid->verticalGrid ? ($grid->autoInline ? 0.0 : $height) : $width;
        $grid->rowRoom = $grid->verticalGrid ? ($grid->autoBlock ? 0.0 : $width) : $height;
        $grid->rowGap = FlexGeometry::gap($this->units, $style, false, $width, $font, !$grid->verticalGrid);
        $grid->columnGap = FlexGeometry::gap($this->units, $style, true, $width, $font, $grid->verticalGrid);
        // A subgrid takes the gap of its parent unless it has one of its own: normal is none; like Chrome, a percentage one
        // of a subgrid of rows resolves while its rows size against what its edges leave of the fixed maximums of the rows
        // it spans, 0 unless they all have one, and against their height once they are given
        $ownGap = static fn (string $property): bool => 'normal' !== strtolower(trim($style[$property] ?? 'normal'));
        if (isset($grid->inheritedTracks['columns']) && !$ownGap('column-gap')) {
            $grid->columnGap = $grid->inheritedTracks['column-gap'];
        }
        if (isset($grid->inheritedTracks['row-span']) && !$ownGap('row-gap')) {
            $grid->rowGap = $grid->inheritedTracks['row-gap'];
        } elseif (isset($grid->inheritedTracks['row-span']) && str_contains($style['row-gap'], '%')) {
            $grid->rowGap = FlexGeometry::gap($this->units, $style, false, $grid->inheritedTracks['needed-gap'] ?? 0.0, $font, true);
        }

        return $grid;
    }

    /**
     * Decides whether a grid in a vertical writing mode lays its tracks out along the block axis, and whether it sizes them from its items.
     */
    private function verticalGrid(GridState $grid, ?float $usedContentHeight, bool $autoWidthAllowed): void
    {
        $style = $grid->style;
        $boxes = $grid->boxes;
        $emptyItems = array_all($boxes, static fn (Box $item): bool => !$item->children && null === $item->text && !$item->node instanceof \Dom\Text && null === $item->image && null === $item->replacedContent);
        $closedEmptyItems = $emptyItems && !array_any(
            $boxes,
            static fn (Box $item): bool => isset($item->style['aspect-ratio'])
                || array_any(
                    ['width', 'height', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left'],
                    static fn (string $property): bool => str_contains($item->style[$property] ?? '', '%'),
                )
                || array_any(
                    ['min-width', 'max-width', 'min-height', 'max-height'],
                    static fn (string $property): bool => !\in_array(strtolower(trim($item->style[$property] ?? 'auto')), ['auto', 'none'], true),
                ),
        );
        $grid->autoInline = $closedEmptyItems && null === $usedContentHeight && 'auto' === strtolower(trim($style['height'] ?? 'auto')) && 'auto' !== strtolower(trim($style['width'] ?? 'auto'))
            && null === $grid->inheritedTracks && 'none' === ($style['grid-template-areas'] ?? 'none') && !str_contains($style['grid-auto-flow'] ?? '', 'column')
            && !array_any(['grid-template-columns', 'grid-auto-columns', 'gap', 'row-gap', 'column-gap'], static fn (string $property): bool => str_contains($style[$property] ?? '', '%'))
            && !array_any(['min-width', 'max-width', 'min-height', 'max-height'], static fn (string $property): bool => !\in_array(strtolower(trim($style[$property] ?? 'auto')), ['auto', 'none'], true))
            && !array_any($boxes, static fn (Box $item): bool => array_any(['grid-column', 'grid-column-start', 'grid-column-end'], static fn (string $property): bool => isset($item->style[$property])));
        if ($grid->autoInline) {
            $font = $grid->font;
            $grid->autoInlineTracks = GridGeometry::tracks($style['grid-template-columns'] ?? 'none', 0.0, 0.0, fn (string $value): ?float => $this->units->length($value, 0.0, $font, 'grid-template-columns', true), \count($boxes), 0, $lines);
            $grid->autoInlineLines = $lines ?? [];
            $grid->autoInline = $grid->autoInlineTracks && array_all($grid->autoInlineTracks, static fn (array $track): bool => 'fixed' === $track['kind']);
        }
        $grid->autoBlock = $closedEmptyItems && $autoWidthAllowed && null !== $usedContentHeight
            && !array_any(['min-height', 'max-height'], static fn (string $property): bool => !\in_array(strtolower(trim($style[$property] ?? 'auto')), ['auto', 'none'], true))
            && null === $grid->inheritedTracks && !array_any(['grid-template-rows', 'grid-auto-rows', 'gap', 'row-gap', 'column-gap'], static fn (string $property): bool => str_contains($style[$property] ?? '', '%'));
        $grid->verticalGrid = (null !== $usedContentHeight || $grid->autoInline) && ('auto' !== strtolower(trim($style['width'] ?? 'auto')) || $grid->autoBlock);
        if (!$grid->verticalGrid) {
            return;
        }
        foreach ($boxes as $item) {
            if (!$item->children && null === $item->text && !$item->node instanceof \Dom\Text && null === $item->image && null === $item->replacedContent) {
                continue;
            }
            $inline = $item->style['height'] ?? 'auto';
            if ('auto' === strtolower(trim($inline)) || str_contains($inline, '%')) {
                $grid->verticalGrid = false;

                return;
            }
            $knownHeight = $this->units->length($inline, $grid->height, $this->units->font($item->style, $style), 'height', true);
            if (null === $knownHeight || !is_finite($knownHeight)) {
                $grid->verticalGrid = false;

                return;
            }
        }
    }

    /**
     * Places the items in the explicit tracks of the grid, and adds the implicit tracks they need.
     *
     * @param list<Box> $positioned
     */
    private function placeItems(FormattingContextHostInterface $host, GridState $grid, array $positioned, bool $autoPercentages = false, bool $autoColumnPercentages = false): void
    {
        $style = $grid->style;
        $font = $grid->font;
        $inherited = $grid->inheritedTracks;
        $verticalGrid = $grid->verticalGrid;
        $columnRoom = $grid->columnRoom;
        $length = fn (string $value): ?float => $autoColumnPercentages && str_contains($value, '%') ? \NAN : $this->units->length($value, $columnRoom, $font, 'grid-template-columns', $verticalGrid);
        $areas = GridGeometry::areas($style['grid-template-areas'] ?? 'none') ?? [];
        $areaColumns = $areas ? max(array_column($areas, 3)) + 1 : 1;
        $areaRows = $areas ? max(array_column($areas, 2)) + 1 : 1;
        $columnLines = [];
        $tracks = $verticalGrid && $grid->autoInline ? $grid->autoInlineTracks : GridGeometry::tracks($style['grid-template-columns'] ?? 'none', $columnRoom, $grid->columnGap, $length, \count($grid->boxes), 0, $columnLines);
        if ($verticalGrid && $grid->autoInline) {
            $columnLines = $grid->autoInlineLines;
            $grid->columnRoom = array_sum(array_column($tracks, 'size')) + $grid->columnGap * max(0, \count($tracks) - 1);
        }
        if (isset($inherited['columns'])) {
            $tracks = [];
            foreach (self::subgridTracks($inherited['columns'], $inherited['column-gap'], $grid->columnGap) as $index => $size) {
                // whose maximums are those of the columns of its parent
                $tracks[] = ['kind' => 'fixed', 'size' => max(0.0, $size), 'minimum' => max(0.0, $size), 'stretch' => false, 'fixedMaximum' => $inherited['fixed-maximums'][$index] ?? true];
                $grid->columnDeficits[$index] = max(0.0, -$size);
            }
        }
        [$rowTracks, $autoRows] = $this->rowTracks($grid, $autoPercentages ? null : $grid->rowRoom, $rowLines);
        // Areas past the limit of explicit tracks end at it, as the lines placements name do
        $explicitColumns = max(\count($tracks), $areas && !isset($inherited['columns']) ? min(GridGeometry::TRACKS, $areaColumns) : 0);
        $explicitRows = max(\count($rowTracks), $areas && !isset($inherited['row-span']) ? min(GridGeometry::TRACKS, $areaRows) : 0);
        $placed =
            $grid->placed = GridGeometry::place(
                GridGeometry::namedStyles(
                    array_column($grid->boxes, 'style'),
                    $areas,
                    $columnLines,
                    $rowLines,
                    $explicitColumns,
                    $explicitRows,
                ),
                $explicitColumns,
                str_contains($style['grid-auto-flow'] ?? '', 'dense'),
                str_contains($style['grid-auto-flow'] ?? '', 'column'),
                $explicitRows,
                $columnLead,
                $rowLead,
                isset($inherited['columns']),
                isset($inherited['row-span']),
            );
        $readingFlow = $style['reading-flow'] ?? 'normal';
        if (\in_array($readingFlow, ['grid-rows', 'grid-columns', 'grid-order'], true)) {
            $indices = array_keys($grid->boxes);
            if ('grid-order' !== $readingFlow) {
                $first = 'grid-columns' === $readingFlow ? 1 : 0;
                $second = 1 - $first;
                usort($indices, static fn (int $left, int $right): int => ($placed[$left][$first] <=> $placed[$right][$first]) ?: $placed[$left][$second] <=> $placed[$right][$second]);
            }
            $host->recordReadingFlow($grid->owner, [...\array_map(static fn (int $index): Box => $grid->boxes[$index], $indices), ...$positioned]);
        }
        $grid->columnCount = max([$explicitColumns + $columnLead, ...\array_map(static fn (array $item): int => $item[1] + $item[3], $placed)]);
        $grid->rowCount = max([$explicitRows + $rowLead, ...\array_map(static fn (array $item): int => $item[0] + $item[2], $placed)]);
        $autoColumns = GridGeometry::tracks($style['grid-auto-columns'] ?? 'auto', $grid->columnRoom, $grid->columnGap, $length) ?: GridGeometry::tracks('auto', $grid->columnRoom, $grid->columnGap, $length);
        $grid->columns = self::implicitTracks($tracks, $autoColumns, $columnLead, $grid->columnCount);
        $grid->rowLead = $rowLead;
        $grid->explicitRows = \count($rowTracks);
        $grid->rows = self::implicitTracks($rowTracks, $autoRows, $rowLead, $grid->rowCount);
        foreach ($placed as $index => [, , $rowSpan]) {
            $box = $grid->boxes[$index];
            // A subgrid of rows that places its items in columns fills the rows it spans, also in the intrinsic widths that
            // the columns measure before it is laid out
            if (isset($box->style['grid-auto-flow']) && str_contains($box->style['grid-auto-flow'], 'column') && self::isSubgrid($box, 'grid-template-rows')) {
                $this->subgridTracks[$box] = ($this->subgridTracks[$box] ?? []) + ['row-span' => $rowSpan, 'row-gap' => $grid->rowGap, 'rows' => []];
            }
        }
    }

    /**
     * The explicit rows of a grid and those it adds, of percentages that resolve against $room, or that are automatic when
     * it is null, as in a grid of an automatic height while its rows size it (CSS Grid 1, 7.2.1).
     *
     * @param array<mixed>|null $lines The names of the explicit lines, which it sets
     *
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>}
     */
    private function rowTracks(GridState $grid, ?float $room, ?array &$lines = null): array
    {
        $style = $grid->style;
        $length = function (string $value) use ($grid, $room): ?float {
            if (null === $room && str_contains($value, '%')) {
                $grid->autoPercentageRows = true;

                return \NAN;
            }

            return $this->units->length($value, $room ?? $grid->rowRoom, $grid->font, 'grid-template-rows', !$grid->verticalGrid);
        };
        // which repeat once to fill an indefinite height
        $tracks = GridGeometry::tracks($style['grid-template-rows'] ?? 'none', null === $room && str_contains($style['grid-template-rows'] ?? '', '%') ? 0.0 : $grid->rowRoom, $grid->rowGap, $length, null, 0, $lines);
        if (isset($grid->inheritedTracks['row-span'])) {
            $tracks = GridGeometry::tracks(implode(' ', array_fill(0, $grid->inheritedTracks['row-span'], 'auto')), $grid->rowRoom, $grid->rowGap, $length);
        }

        return [$tracks, GridGeometry::tracks($style['grid-auto-rows'] ?? 'auto', $grid->rowRoom, $grid->rowGap, $length) ?: GridGeometry::tracks('auto', $grid->rowRoom, $grid->rowGap, $length)];
    }

    /**
     * Repeats the automatic tracks before the explicit ones for the lines placed before them, and after them up to the count.
     *
     * @param list<array{kind: string, size: float, minimum: float, maximum?: ?float, stretch: bool, content?: string, minimumContent?: ?string}> $tracks
     * @param list<array{kind: string, size: float, minimum: float, maximum?: ?float, stretch: bool, content?: string, minimumContent?: ?string}> $autoTracks
     *
     * @return list<array{kind: string, size: float, minimum: float, maximum?: ?float, stretch: bool, content?: string, minimumContent?: ?string}>
     */
    private static function implicitTracks(array $tracks, array $autoTracks, int $lead, int $count): array
    {
        $repeat = \count($autoTracks);
        if ($lead) {
            $leading = [];
            for ($track = -$lead; $track < 0; ++$track) {
                $leading[] = $autoTracks[($track % $repeat + $repeat) % $repeat];
            }
            $tracks = [...$leading, ...$tracks];
        }
        $sized = \count($tracks);
        for ($track = $sized; $track < $count; ++$track) {
            $tracks[] = $autoTracks[($track - $sized) % $repeat];
        }

        return $tracks;
    }

    /**
     * Sizes the columns from the contributions of the items they hold, and returns whether the contribution of an item
     * waits for the sizes of its rows.
     */
    private function columnWidths(FormattingContextHostInterface $host, GridState $grid): bool
    {
        $awaitsRows = false;
        $style = $grid->style;
        $width = $grid->width;
        $boxes = $grid->boxes;
        $inlineNeedsContent = $grid->verticalGrid && array_any($grid->columns, static fn (array $track): bool => 'auto' === $track['kind'] || $track['minimum'] < 0);
        $grid->blockNeedsContent = $grid->verticalGrid && array_any($grid->rows, static fn (array $track): bool => 'auto' === $track['kind'] || $track['minimum'] < 0);
        $intrinsic = $minContent = $least = [];
        foreach ($boxes as $index => $box) {
            $itemFont = $this->units->font($box->style, $style);
            $margin = $this->units->edges($box->style, 'margin', $width, $itemFont);
            $padding = $host->padding($box, $box->style, $width, $itemFont);
            $border = $this->units->borders($box->style, $width, $itemFont);
            if ($grid->verticalGrid) {
                $grid->blockIntrinsic[$index] = $grid->blockNeedsContent ? $host->inlineOuterWidth($box, $width, $itemFont) : 0.0;
                $inline = 0.0;
                if ($inlineNeedsContent) {
                    $inline = $this->gridHeightContribution($host, $box, $itemFont, $grid->columnRoom, [$padding, $border]);
                }
                $intrinsic[$index] = $minContent[$index] = $inline + $margin[0] + $margin[2];
            } else {
                // A specified width is the min-content contribution, as it is the max-content one in inlineOuterWidth(); a
                // percentage width, minimum or maximum, cyclic here, counts as auto in both, like Chrome
                $cyclic = array_any(['width', 'min-width', 'max-width'], static fn (string $property): bool => str_contains($box->style[$property] ?? '', '%'));
                // An item of a percentage height, auto while the rows are sized, is measured at the height it resolves to
                $original = str_contains(($grid->percentageHeights[$index] ?? $box)->style['height'] ?? '', '%') ? $grid->percentageHeights[$index] ?? $box : $box;
                if ($original === $box || $original === $measured = $this->measuredItem($host, $grid, $index, $original, $margin, $padding[0] + $padding[2] + $border[0] + $border[2])) {
                    $measured = $this->measuredItem($host, $grid, $index, $box, $margin, $padding[0] + $padding[2] + $border[0] + $border[2]);
                }
                // Like Chrome, percentage margins and padding, cyclic here too, contribute nothing (CSS Sizing 3, 5.2.1)
                $intrinsic[$index] = $cyclic || self::percentageEdges($box) ? $host->intrinsicChildContribution($measured, $itemFont, null, false, 0.0, 0.0) : $host->inlineOuterWidth($measured, $width, $itemFont);
                $minContent[$index] = $host->intrinsicChildContribution($measured, $itemFont, null, true, 0.0, 0.0);
                if (!$grid->verticalWriting && null !== ($sizing = $this->ratioSizing($box, $style)) && $sizing[3] && isset($grid->placed[$index]) && !isset($grid->percentageHeights[$index])) {
                    $grid->ratioRows = true;
                    // An item of an aspect ratio stretched along rows of a definite size contributes the width they give it
                    [$row, , $rowSpan] = $grid->placed[$index];
                    $tracks = \array_slice($grid->rows, $row, $rowSpan);
                    if ($grid->heights || array_all($tracks, static fn (array $track): bool => 'fixed' === $track['kind'])) {
                        $areaHeight = max(0.0, ($grid->heights ? array_sum(\array_slice(self::signedSizes($grid->heights, $grid->rowDeficits), $row, $rowSpan)) : array_sum(\array_map(static fn (array $track): float => max($track['minimum'], $track['size']), $tracks))) + $grid->rowGap * ($rowSpan - 1));
                        $transferred = $this->units->ratioWidth($box, $sizing[0], $areaHeight, $width, $itemFont, $margin, $padding, $border) + $margin[1] + $margin[3];
                        // which replaces the natural width of a replaced element, and is at least the content of another
                        $replaced = null !== $box->image || null !== $box->replacedContent;
                        $intrinsic[$index] = $replaced ? $transferred : max($intrinsic[$index], $transferred);
                        if ('auto' === ($box->style['min-width'] ?? 'auto') && \in_array($box->style['overflow-x'] ?? $box->style['overflow'] ?? 'visible', ['visible', 'clip'], true)) {
                            $minContent[$index] = $replaced ? $transferred : max($minContent[$index], $transferred);
                        } elseif ($replaced) {
                            $minContent[$index] = min($minContent[$index], $transferred);
                        }
                    } else {
                        $awaitsRows = true;
                    }
                }
                $least[$index] = $this->minimumContribution($host, $box, $style, 0.0, $minContent[$index]);
            }
        }
        $content = $minimum = $minContents = array_fill(0, $grid->columnCount, 0.0);
        $unclamped = $filled = $subgridSpans = [];
        foreach ($grid->placed as $index => [, $column, $rowSpan, $span]) {
            if (self::isSubgrid($boxes[$index], 'grid-template-columns')) {
                $inner = [];
                foreach ($this->subgridContributions($host, $boxes[$index], \array_slice($grid->columns, $column, $span), $rowSpan, $width, $style, $grid->columnGap, 0, $inner) as $offset => [$preferred, $lowest, $item, $lowestAuto, $specified]) {
                    $content[$column + $offset] = max($content[$column + $offset], $preferred);
                    $minimum[$column + $offset] = max($minimum[$column + $offset], 'auto' === GridGeometry::minimumFunction($grid->columns[$column + $offset]) ? $lowestAuto : $lowest);
                    if (null !== $specified && 'auto' === ($grid->columns[$column + $offset]['minimumContent'] ?? null)) {
                        $unclamped[$column + $offset] = max($unclamped[$column + $offset] ?? 0.0, $specified);
                    }
                    $minContents[$column + $offset] = max($minContents[$column + $offset], $lowest);
                    if ($item) {
                        $filled[$column + $offset] = true;
                    }
                }
                foreach ($inner as [$offset, $innerSpan, $lowest, $preferred, $item, $itemStyle, $extra]) {
                    $subgridSpans[] = [$column + $offset, $innerSpan, $lowest, $preferred, $item, $itemStyle, $extra];
                }
                continue;
            }
            if (1 === $span) {
                $filled[$column] = true;
                $content[$column] = max($content[$column], $intrinsic[$index]);
                $minimum[$column] = max($minimum[$column], 'auto' === GridGeometry::minimumFunction($grid->columns[$column]) ? $least[$index] ?? $minContent[$index] : $minContent[$index]);
                // and the min-content contributions, which a min-content maximum grows to
                $minContents[$column] = max($minContents[$column], $minContent[$index]);
                if ('auto' === ($grid->columns[$column]['minimumContent'] ?? null)) {
                    $unclamped[$column] = max($unclamped[$column] ?? 0.0, $this->clampFloor($host, $boxes[$index], $style, $grid->verticalGrid ? $width : 0.0, $minContent[$index], $grid->verticalGrid));
                }
            }
        }
        $spanning = $flexible = [];
        foreach ($grid->placed as $index => [, $column, , $span]) {
            if ($span < 2 || self::isSubgrid($boxes[$index], 'grid-template-columns')) {
                continue;
            }
            $tracks = \array_slice($grid->columns, $column, $span);
            if (array_any($tracks, static fn (array $track): bool => 'fr' === $track['kind'])) {
                // An item that spans a flexible column only has the minimum it specifies, or its edges (CSS Grid 1, 6.6)
                $flexible[] = [$column, $span, $this->flexibleMinimum($host, $boxes[$index], $style, $grid->verticalGrid ? $width : 0.0, $minContent[$index], $grid->verticalGrid), $minContent[$index], $intrinsic[$index]];
            } else {
                $spanning[] = [$column, $span, $this->spanningMinimum($host, $boxes[$index], $style, $grid->verticalGrid ? $width : 0.0, $minContent[$index], $tracks, $grid->columnGap, $grid->verticalGrid), $minContent[$index], $intrinsic[$index]];
            }
        }
        // as do the items of several columns of its column subgrids
        foreach ($subgridSpans as [$column, $span, $lowest, $preferred, $item, $itemStyle, $extra]) {
            $tracks = \array_slice($grid->columns, $column, $span);
            if (array_any($tracks, static fn (array $track): bool => 'fr' === $track['kind'])) {
                // with only the minimum it specifies, and the edges around it
                $flexible[] = [$column, $span, $this->flexibleMinimum($host, $item, $itemStyle, 0.0, $lowest - $extra) + $extra, $lowest, $preferred];
            } else {
                $spanning[] = [$column, $span, $this->spanningMinimum($host, $item, $itemStyle, 0.0, $lowest - $extra, $tracks, $grid->columnGap, false) + $extra, $lowest, $preferred];
            }
        }
        usort($spanning, static fn (array $first, array $second): int => $first[1] <=> $second[1]);
        $spanned = $spanning ? GridGeometry::spanned($grid->columns, $content, $minimum, $filled, $spanning, $grid->columnGap, unclamped: $unclamped, minContent: $minContents) : null;
        $grid->widths = $this->units->distribute(GridGeometry::resolve($grid->columns, $grid->columnRoom, $grid->columnGap, $content, $minimum, \in_array($style['justify-content'] ?? 'normal', ['normal', 'stretch'], true), $unclamped, $spanned, $flexible, $minContents), $grid->verticalGrid);

        return $awaitsRows;
    }

    /**
     * The box to measure the widths of an item stretched along rows of fixed sizes: its copy at the height of its area,
     * see FlexGeometry::stretchedMeasure().
     *
     * @param array{float, float, float, float} $margin
     */
    private function measuredItem(FormattingContextHostInterface $host, GridState $grid, int $index, Box $box, array $margin, float $verticalChrome): Box
    {
        // A percentage height resolves against the height of the area, in which the percentages in the item resolve
        $percentage = null === $box->image && null === $box->replacedContent && str_contains($box->style['height'] ?? '', '%');
        if ($grid->verticalWriting || !isset($grid->placed[$index]) || !$percentage && (!\in_array($this->itemAlignment($grid, $box, $grid->style, false), ['normal', 'stretch'], true) || !LayoutUnits::stretchable($box->style, 'height'))) {
            return $box;
        }
        [$row, , $rowSpan] = $grid->placed[$index];
        $tracks = \array_slice($grid->rows, $row, $rowSpan);
        if (!array_all($tracks, static fn (array $track): bool => 'fixed' === $track['kind'] && !isset($track['minimumContent']))) {
            return $box;
        }
        $areaHeight = array_sum(\array_map(static fn (array $track): float => max($track['minimum'], $track['size']), $tracks)) + $grid->rowGap * ($rowSpan - 1);
        if (!$percentage) {
            return FlexGeometry::stretchedMeasure($host, $this->placements, $box, $areaHeight - $margin[0] - $margin[2], $verticalChrome);
        }
        if (null === $height = $this->units->length($box->style['height'], $areaHeight, $this->units->font($box->style, $grid->style), 'height', true)) {
            return $box;
        }

        return FlexGeometry::stretchedMeasure($host, $this->placements, $box, $height + (LayoutUnits::includesChrome($box->style, 'height') ? 0.0 : $verticalChrome), $verticalChrome);
    }

    /**
     * Lays the items out in their columns, and returns them with the heights they need from their rows.
     *
     * @return array{array<int, Fragment>, list<array{row: int, span: int, height: float, explicit?: ?float, edges?: float, edge?: true, inset?: float}>, bool}
     */
    private function measureItems(FormattingContextHostInterface $host, GridState $grid, ?float $usedContentHeight, ?ViewportGuess $pastViewport = null): array
    {
        $reached = [];
        $grid->percentageEdgeMetrics = [];
        $style = $grid->style;
        $width = $grid->width;
        $boxes = $grid->boxes;
        $verticalGrid = $grid->verticalGrid;
        $measured = $rowMetrics = [];
        $deferHorizontal = !$grid->verticalWriting && null !== $usedContentHeight
            && array_all($grid->rows, static fn (array $track): bool => \in_array($track['kind'], ['fixed', 'fr'], true))
            && array_all($boxes, static fn (Box $box): bool => !$box->children && null === $box->text && !$box->node instanceof \Dom\Text && null === $box->image && null === $box->replacedContent)
            && array_any($boxes, static fn (Box $box): bool => str_contains($box->style['height'] ?? '', '%'))
            && !array_any($boxes, static fn (Box $box): bool => array_any(['min-height', 'max-height'], static fn (string $property): bool => !\in_array(strtolower(trim($box->style[$property] ?? 'auto')), ['auto', 'none'], true)));
        // The rows reached so far, kept as a total that each item changes by what it adds
        $reachedTotal = 0.0;
        $fixed = $ownRows = $sizedAgain = null;
        foreach ($grid->placed as $index => [$row, $column, $rowSpan, $columnSpan]) {
            $box = $boxes[$index];
            $areaWidth = self::areaSize($grid->widths, $grid->columnDeficits, $column, $columnSpan, $grid->columnGap * ($columnSpan - 1));
            $itemFont = $this->units->font($box->style, $style);
            $grid->percentageEdges[$index] = self::percentageEdges($box);
            // Like Chrome, percentage margins resolve against the inline size of the grid area
            $margin = $grid->itemMargins[$index] = $this->units->edges($box->style, 'margin', $areaWidth, $itemFont);
            if (self::isSubgrid($box, 'grid-template-columns')) {
                // Its first and last columns leave out its own margins, borders and padding on their sides, percentages of its area
                $columns = \array_slice(self::signedSizes($grid->widths, $grid->columnDeficits), $column, $columnSpan);
                [$start, $end] = $this->subgridEdges($host, $box, $areaWidth, $itemFont);
                $columns[0] -= $start;
                $columns[$columnSpan - 1] -= $end;
                $fixedMaximums = \array_map(self::fixedMaximum(...), array_values(\array_slice($grid->columns, $column, $columnSpan)));
                $this->subgridTracks[$box] = ['columns' => $columns, 'column-gap' => $grid->columnGap, 'fixed-maximums' => $fixedMaximums, 'measured-once' => $grid->percentageEdges[$index] && !array_all($fixedMaximums, static fn (bool $fixed): bool => $fixed) && !$grid->autoPercentageRows && !($sizedAgain ??= self::sizedAgain($grid))];
            }
            if (self::isSubgrid($box, 'grid-template-rows')) {
                // Measured at the width of this layout, with margins of this width: the rows it needs follow from it
                // Like Chrome, percentages of its edges resolve in the rows it needs against the fixed maximums of its columns,
                // as in the columns a column subgrid needs, and count as 0 unless they all have one
                $spanned = \array_slice($grid->columns, $column, $columnSpan);
                $fixedMaximums = array_all($spanned, self::fixedMaximum(...));
                $fixedColumns = !$grid->percentageEdges[$index] || $fixedMaximums;
                $neededWidth = self::maximumsWidth($spanned, $grid->columnGap);
                $neededMargin = $this->units->edges($box->style, 'margin', $neededWidth, $itemFont);
                // and a percentage gap of its own against the fixed maximums of its rows less its edges there
                $neededPadding = $host->padding($box, $box->style, $neededWidth, $itemFont);
                $neededBorder = $this->units->borders($box->style, $areaWidth, $itemFont);
                $neededGap = self::maximumsWidth(\array_slice($grid->rows, $row, $rowSpan), $grid->rowGap) - $neededMargin[0] - $neededMargin[2] - $neededPadding[0] - $neededPadding[2] - $neededBorder[0] - $neededBorder[2];
                $this->subgridTracks[$box] = ['row-span' => $rowSpan, 'needed-gap' => max(0.0, $neededGap), 'row-gap' => $grid->rowGap, 'row-margins' => [$margin[0], $margin[2]], 'needed-margins' => [$neededMargin[0], $neededMargin[2]], 'needed-width' => $neededWidth, 'row-percentages' => $fixedColumns, 'fixed-maximum-columns' => $fixedMaximums, 'measured-once' => $grid->percentageEdges[$index] && !$grid->autoPercentageRows && array_all(\array_slice($grid->rows, $row, $rowSpan), self::definiteTrack(...)) && !($sizedAgain ??= self::sizedAgain($grid)), 'measuring' => true] + ($this->subgridTracks[$box] ?? []) + ['rows' => []];
                if ($row + $rowSpan <= \count($grid->inheritedTracks['rows'] ?? [])) {
                    $tracks = $this->subgridTracks[$box];
                    $ownRows ??= self::subgridTracks($grid->inheritedTracks['rows'], $grid->inheritedTracks['row-gap'], $grid->rowGap);
                    $tracks['rows'] = \array_slice($ownRows, $row, $rowSpan);
                    $this->subgridTracks[$box] = $tracks;
                }
            }
            if ($verticalGrid) {
                if ($grid->blockNeedsContent && !$box->children && null === $box->text && !$box->node instanceof \Dom\Text && null === $box->image && null === $box->replacedContent && (str_contains($box->style['width'] ?? '', '%') || $grid->percentageEdges[$index])) {
                    $grid->blockIntrinsic[$index] = $host->intrinsicChildContribution($box, $itemFont, null, false, 0.0, $areaWidth);
                }
                $naturalWidth = $grid->blockNeedsContent ? max(0.0, $grid->blockIntrinsic[$index] - $margin[1] - $margin[3]) : 0.0;
                $rowMetrics[] = ['row' => $row, 'span' => $rowSpan, 'height' => max(0.0, $naturalWidth + $margin[1] + $margin[3])];
                continue;
            }
            $forced = $this->forcedWidth($host, $grid, $box, $itemFont, $margin, $areaWidth);
            $rowTracks = \array_slice($grid->rows, $row, $rowSpan);
            $sizing = $grid->verticalWriting || isset($grid->percentageHeights[$index]) ? null : $this->ratioSizing($box, $style);
            $ratioStretched = null !== $sizing && $sizing[2] && !$sizing[1];
            if ($ratioStretched && array_all($rowTracks, static fn (array $track): bool => 'fixed' === $track['kind'])) {
                // An item of an aspect ratio stretched along rows of a definite size only takes its width from their height
                $forced = $this->units->ratioWidth($box, $sizing[0], array_sum(\array_map(static fn (array $track): float => max($track['minimum'], $track['size']), $rowTracks)) + $grid->rowGap * ($rowSpan - 1), $width, $itemFont, $margin, $host->padding($box, $box->style, $width, $itemFont), $this->units->borders($box->style, $width, $itemFont));
            }
            $grid->itemWidths[$index] = $forced;
            if ($deferHorizontal) {
                $padding = $host->padding($box, $box->style, $areaWidth, $itemFont);
                $border = $this->units->borders($box->style, $areaWidth, $itemFont);
                $rowMetrics[] = ['row' => $row, 'span' => $rowSpan, 'height' => $this->gridHeightContribution($host, $box, $itemFont, 0.0, [$padding, $border], true) + $margin[0] + $margin[2]];
                continue;
            }
            $place = static fn (): Fragment => $host->place($box, 0.0, 0.0, $areaWidth, $grid->height, $style, null === $grid->definiteHeight, $forced);
            // An item at the start of its area is placed at or below where it is measured, one aligned to its end or center
            // can rise above it
            $alignment = $this->itemAlignment($grid, $box, $style, false);
            if (null !== $pastViewport && $margin[0] >= 0.0 && \in_array($alignment, ['normal', 'stretch', 'start', 'self-start', 'flex-start'], true)) {
                $measured[$index] = $pastViewport->placeItem($place);
            } elseif (isset($grid->percentageHeights[$index])) {
                // Measured at an automatic height and laid out again at the height of its area: nested grids share both
                $original = $grid->percentageHeights[$index];
                $measure = fn (): Fragment => $this->placements->placement($original, 'grid-measure '.$areaWidth.' '.$forced.($this->placements->availableHeightFree($original) ? '' : ' '.$grid->height), null === $grid->definiteHeight, $place);
                $measured[$index] = null === $grid->definiteHeight ? $measure() : $this->relayout($measure);
            } elseif ($ratioStretched || \in_array($box->display, ['flex', 'grid'], true) && !self::isSubgrid($box, 'grid-template-rows') || !$grid->verticalWriting && $this->placements->percentageContent($box)) {
                // A flex or grid container, or a block laid out again at its stretched height, is placed at the same sizes
                // in each of the sizes its own container takes, as an item of an aspect ratio placed again at the width
                // its rows give it
                $key = 'grid '.$areaWidth.' '.$forced.$this->subgridColumns($box).($this->placements->heightFree($box) ? '' : ' '.$grid->height);
                unset($grid->sized[$index]);
                $measured[$index] = $this->placements->sizing($box, $key, null === $grid->definiteHeight, $place, $exact);
                if (!$exact) {
                    $grid->sized[$index] = fn (): Fragment => $this->placements->placement($box, $key, null === $grid->definiteHeight, $place);
                }
            } elseif ($grid->ratioRows) {
                $measured[$index] = $this->placements->placement($box, 'grid-rows '.$areaWidth.' '.$forced.' '.$grid->height, null === $grid->definiteHeight, $place);
            } else {
                $measured[$index] = $place();
            }
            $needed = ($this->subgridTracks[$box] ?? [])['needed'] ?? null;
            $subgridRows = null !== $needed && \count($needed) <= $rowSpan;
            if ($subgridRows) {
                // Like Chrome, the items of a row subgrid size the rows of its parent, those at its edges with its margins
                [$marginAbove, $marginBelow] = $this->subgridTracks[$box]['needed-margins'];
                // and those of its edges that its rows leave out, which the rows sized again count
                $left = [0.0, 0.0];
                if ($grid->percentageEdges[$index]) {
                    $padding = $host->padding($box, $box->style, $areaWidth, $itemFont);
                    $neededPadding = $host->padding($box, $box->style, $this->subgridTracks[$box]['needed-width'], $itemFont);
                    $left = [$margin[0] - $marginAbove + $padding[0] - $neededPadding[0], $margin[2] - $marginBelow + $padding[2] - $neededPadding[2]];
                }
                foreach ($this->subgridTracks[$box]['metrics'] as $metric) {
                    $first = 0 === $metric['row'];
                    $last = $metric['row'] + $metric['span'] === \count($needed);
                    $metric = self::offsetMetric($metric, ($first ? $marginAbove : 0.0) + ($last ? $marginBelow : 0.0));
                    $metric['row'] += $row;
                    if (0.0 !== $outer = ($first ? $left[0] : 0.0) + ($last ? $left[1] : 0.0)) {
                        $grid->percentageEdgeMetrics[\count($rowMetrics)] = $outer;
                    }
                    $rowMetrics[] = $metric;
                }
            }
            $naturalHeight = $subgridRows ? array_sum($needed) + $grid->rowGap * ($rowSpan - 1) : $measured[$index]->bounds->height;
            if (!$subgridRows) {
                $height = max(0.0, $naturalHeight + $margin[0] + $margin[2]);
                $rowMetrics[] = ['row' => $row, 'span' => $rowSpan, 'height' => $height] + $this->rowMinimums($host, $box, $style, $areaWidth, $height);
            }
            if (null !== $pastViewport && 1 === $rowSpan && 'fixed' !== $grid->rows[$row]['kind']) {
                // Rows sized by their content are at least as tall as their items, the rows not yet measured at least empty
                if (($reachedHeight = $naturalHeight + $margin[0] + $margin[2]) > ($reached[$row] ?? 0.0)) {
                    $reachedTotal += $reachedHeight - ($reached[$row] ?? 0.0);
                    $reached[$row] = $reachedHeight;
                }
                $fixed ??= array_sum(\array_map(static fn (array $track): float => 'fixed' === $track['kind'] ? max($track['minimum'], $track['size']) : 0.0, $grid->rows));
                $pastViewport->reached($reachedTotal + $fixed + $grid->rowGap * max(0, $grid->rowCount - 1));
            }
        }

        return [$measured, $rowMetrics, $deferHorizontal];
    }

    /**
     * The width an item is laid out at in its area, null for its own: like Chrome, an item fits an automatic width in its
     * area, but not below its min-content width, and stretches a natural one only when it stretches.
     *
     * @param array{float, float, float, float} $margin
     */
    private function forcedWidth(FormattingContextHostInterface $host, GridState $grid, Box $box, FontStyle $font, array $margin, float $areaWidth): ?float
    {
        // Like Chrome, a column subgrid fills its area whatever its width (CSS Grid 2, 9)
        if (!$grid->verticalGrid && self::isSubgrid($box, 'grid-template-columns')) {
            return max(0.0, $areaWidth - $margin[1] - $margin[3]);
        }
        $stretches = \in_array($this->itemAlignment($grid, $box, $grid->style, true), ['normal', 'stretch'], true);
        if (!($stretches ? LayoutUnits::stretchable($box->style, 'width') : 'auto' === ($box->style['width'] ?? 'auto')) || self::startsReplaced($box, $grid->style, true)) {
            return null;
        }

        return max(0.0, ($stretches ? $areaWidth : $this->fitContent($host, $box, $font, $grid->width, $areaWidth)) - $margin[1] - $margin[3]);
    }

    /**
     * The outer fit-content width of an item in its area: its max-content width, at most the area, at least its
     * min-content width.
     */
    private function fitContent(FormattingContextHostInterface $host, Box $box, FontStyle $font, float $width, float $areaWidth): float
    {
        $preferred = $host->inlineOuterWidth($box, $width, $font);

        return $preferred > $areaWidth ? max($areaWidth, $host->intrinsicChildContribution($box, $font, null, true, 0.0, $width)) : $preferred;
    }

    /**
     * The heights of the rows of a grid of an automatic height, from the heights their items need.
     *
     * @param list<array{row: int, span: int, height: float, explicit?: ?float, edges?: float, edge?: true, inset?: float}> $rowMetrics
     *
     * @return array<int, float>
     */
    private static function indefiniteRows(GridState $grid, array $rowMetrics): array
    {
        // Like Chrome, an item that spans a flexible row sizes the flexible rows, and not the others
        $crossing = array_filter($rowMetrics, static fn (array $metric): bool => $metric['span'] > 1 && array_any(\array_slice($grid->rows, $metric['row'], $metric['span']), static fn (array $track): bool => 'fr' === $track['kind']));
        [$rowContent, $floors, $least, $flexible] = self::rowContent($grid, $rowMetrics);
        $heights = $fractions = $bases = [];
        foreach ($grid->rows as $index => $track) {
            $heights[$index] = match ($track['kind']) {
                'fixed' => max($track['minimum'], $track['size'], $floors[$index] ?? 0.0),
                // a fit-content() row at its limit, but not below its base size
                default => max($track['minimum'], $least[$index], min($rowContent[$index], $track['maximum'] ?? \INF)),
            };
            // the base size of a fixed minimum, as in minmax(0, 1fr), being that minimum
            $bases[$index] = match (true) {
                'fixed' === $track['kind'] => max(0.0, $track['minimum'], $floors[$index] ?? 0.0),
                null === GridGeometry::minimumFunction($track) => max(0.0, $track['minimum']),
                default => $least[$index],
            };
            if ('fr' === $track['kind'] && $track['size'] > 0) {
                $fractions[$index] = $track['size'];
            }
        }
        // The base sizes of the flexible rows grow from those of the others by the minimums of the items across them
        // (CSS Grid 1, 12.5), before the free space grows the others
        foreach ($flexible ? GridGeometry::flexibleSpanned($grid->rows, $bases, $flexible, $grid->rowGap) : [] as $index => $size) {
            if ('fr' === $grid->rows[$index]['kind']) {
                $heights[$index] = max($heights[$index], $size);
            }
        }
        $unit = GridGeometry::indefiniteFr($heights, $fractions, $crossing, $grid->rowGap);
        foreach ($fractions as $index => $fraction) {
            $heights[$index] = max($heights[$index], $unit * $fraction);
        }

        return $heights;
    }

    /**
     * Sizes the rows from the heights their items need.
     *
     * @param list<array{row: int, span: int, height: float, explicit?: ?float, edges?: float, edge?: true, inset?: float}> $rowMetrics
     */
    private function rowHeights(FormattingContextHostInterface $host, GridState $grid, array $rowMetrics, ?float $definiteHeight, ?float $minimumHeight = null): void
    {
        $stretch = \in_array($grid->style['align-content'] ?? 'normal', ['normal', 'stretch'], true);
        if (null !== $definiteHeight) {
            [$rowContent, $floors, $least, $flexible] = self::rowContent($grid, $rowMetrics);
            $heights = GridGeometry::resolve($grid->rows, $definiteHeight, $grid->rowGap, $rowContent, $least, $stretch, $floors, null, $flexible, $rowContent);
        } else {
            $heights = self::indefiniteRows($grid, $rowMetrics);
            // Like Chrome, the rows fill a definite minimum height as they would a definite height (CSS Grid 1, 12.7 and 12.8)
            if (null !== $minimumHeight && array_sum($heights) + $grid->rowGap * max(0, $grid->rowCount - 1) < $minimumHeight) {
                [$rowContent, $floors, $least, $flexible] = self::rowContent($grid, $rowMetrics);
                $heights = GridGeometry::resolve($grid->rows, $minimumHeight, $grid->rowGap, $rowContent, $least, $stretch, $floors, null, $flexible, $rowContent);
            }
        }
        $inherited = $grid->inheritedTracks;
        if (isset($inherited['row-span'])) {
            $padding = $host->padding($grid->owner, $grid->style, $grid->width, $grid->font);
            $border = $this->units->borders($grid->style, $grid->width, $grid->font);
            $above = $padding[0] + $border[0] - ($grid->unplacedPadding[0] ?? 0.0);
            $below = $padding[2] + $border[2] - ($grid->unplacedPadding[1] ?? 0.0);
            if (isset($inherited['needed-width'])) {
                $padding = $host->padding($grid->owner, $grid->owner->style, $inherited['needed-width'], $grid->font);
            }
            [$neededAbove, $neededBelow] = [$padding[0] + $border[0], $padding[2] + $border[2]];
            // The rows of the parent, which it needs and gives in its own gaps
            $needed = \array_map(static fn (float $size): float => max(0.0, $size), self::subgridTracks($heights, $grid->rowGap, $inherited['row-gap']));
            if ($needed) {
                $needed[0] += $neededAbove;
                $needed[array_key_last($needed)] += $neededBelow;
            }
            // The first layout since its parent measured it tells what it needs, the others only place it in the rows it gets
            if (!isset($inherited['needed']) || ($inherited['measuring'] ?? false)) {
                $this->subgridTracks[$grid->owner] = ['needed' => $needed, 'metrics' => self::subgridMetrics($rowMetrics, \count($needed), $grid->rowGap - $inherited['row-gap'], $neededAbove, $neededBelow), 'measuring' => false] + ($this->subgridTracks[$grid->owner] ?? []);
            }
            $given = $inherited['rows'];
            if ($grid->rowCount > \count($given) && $needed && ($inherited['measuring'] ?? false) && !($inherited['row-percentages'] ?? true)) {
                // Its parent gives it the rows it needs without the percentages of its edges, which it lays out now
                $given = $needed;
                $given[0] += $inherited['needed-margins'][0];
                $given[array_key_last($given)] += $inherited['needed-margins'][1];
            }
            if ($grid->rowCount <= \count($given)) {
                // Its first and last rows leave out its own margins, borders and padding on their sides
                [$marginAbove, $marginBelow] = $inherited[null === $grid->unplacedPadding ? 'row-margins' : 'needed-margins'] ?? [0.0, 0.0];
                // A percentage gap of its own is one of the height they give it
                $this->subgridPercentageGap($grid, $given, $above + $marginAbove + $below + $marginBelow);
                foreach (self::subgridTracks($given, $inherited['row-gap'], $grid->rowGap) as $row => $size) {
                    $size -= (0 === $row ? $above + $marginAbove : 0.0) + ($row === $grid->rowCount - 1 ? $below + $marginBelow : 0.0);
                    $heights[$row] = max(0.0, $size);
                    $grid->rowDeficits[$row] = max(0.0, -$size);
                }
            }
        }
        $grid->heights = $this->units->distribute($heights, !$grid->verticalGrid);
    }

    /**
     * Like Chrome, resolves a percentage row gap of a row subgrid of its own, none while its rows size, against the height
     * of the rows it is given, less its margins, borders and padding.
     *
     * @param array<int, float> $given
     */
    private function subgridPercentageGap(GridState $grid, array $given, float $edges): void
    {
        if (str_contains($grid->style['row-gap'] ?? '', '%')) {
            $height = array_sum($given) + $grid->inheritedTracks['row-gap'] * max(0, \count($given) - 1) - $edges;
            $grid->rowGap = FlexGeometry::gap($this->units, $grid->style, false, max(0.0, $height), $grid->font, true);
        }
    }

    /**
     * Aligns the content in the grid and the items in their areas.
     *
     * @param array<int, Fragment> $measured
     *
     * @return list<Fragment>
     */
    private function arrangeItems(FormattingContextHostInterface $host, GridState $grid, array $measured, bool $deferHorizontal, float $x, float $y, float $blockRoom, float $contentHeight): array
    {
        $style = $grid->style;
        $verticalGrid = $grid->verticalGrid;
        $widths = $grid->widths;
        $heights = $grid->heights;
        $boxes = $grid->boxes;
        // A row subgrid with a percentage gap of its own, measured before its parent gives it rows, is laid out again in them:
        // the percentage gaps of the row subgrids in it then resolve
        $provisional = isset($grid->inheritedTracks['row-span']) && str_contains($style['row-gap'] ?? '', '%') && $grid->rowCount > \count($grid->inheritedTracks['rows'] ?? []);
        $justifyContent = $grid->columnsAsMeasured ? 'normal' : $style['justify-content'] ?? 'normal';
        if ($grid->inlineReverse) {
            $justifyContent = match ($justifyContent) {
                'left' => 'end', 'right' => 'start', default => $justifyContent,
            };
        }
        $columnSpaces = FlexGeometry::spaces($grid->columnCount, $grid->columnRoom - array_sum($widths) + array_sum($grid->columnDeficits) - $grid->columnGap * max(0, $grid->columnCount - 1), $grid->columnGap, $justifyContent);
        $rowSpaces = FlexGeometry::spaces($grid->rowCount, $blockRoom - $contentHeight, $grid->rowGap, $style['align-content'] ?? 'normal');
        // Free space before a track snapped like the tracks, centering leaving its odd unit after them
        if (null !== $this->layoutMetrics && array_sum(\array_slice($columnSpaces, 0, -1)) > $grid->columnGap * max(0, $grid->columnCount - 1)) {
            $columnSpaces = 'center' === $justifyContent ? array_reverse($this->units->distribute(array_reverse($columnSpaces), $verticalGrid)) : $this->units->distribute($columnSpaces, $verticalGrid);
        }
        if (null !== $this->layoutMetrics && array_sum(\array_slice($rowSpaces, 0, -1)) > $grid->rowGap * max(0, $grid->rowCount - 1)) {
            $rowSpaces = 'center' === ($style['align-content'] ?? 'normal') ? array_reverse($this->units->distribute(array_reverse($rowSpaces), !$verticalGrid)) : $this->units->distribute($rowSpaces, !$verticalGrid);
        }
        if (null === $this->layoutMetrics) {
            // Chrome divides the free space between tracks as LayoutUnits: every share is truncated to 1/64 pixel
            $columnSpaces = self::layoutUnitSpaces($columnSpaces);
            $rowSpaces = self::layoutUnitSpaces($rowSpaces);
        }
        $columnOffsets = self::trackOffsets($widths, $columnSpaces, $grid->columnDeficits);
        $rowOffsets = self::trackOffsets($heights, $rowSpaces, $grid->rowDeficits);
        $children = [];
        $first = $grid->verticalWriting ? null : self::firstItem($grid);
        foreach ($grid->placed as $index => [$row, $column, $rowSpan, $columnSpan]) {
            $margin = $grid->itemMargins[$index];
            $areaWidth = self::areaSize($widths, $grid->columnDeficits, $column, $columnSpan, array_sum(\array_slice($columnSpaces, $column + 1, $columnSpan - 1)));
            $areaHeight = self::areaSize($heights, $grid->rowDeficits, $row, $rowSpan, array_sum(\array_slice($rowSpaces, $row + 1, $rowSpan - 1)));
            if ($verticalGrid) {
                $box = $boxes[$index];
                $justify = $this->itemAlignment($grid, $box, $style, true);
                $align = $this->itemAlignment($grid, $box, $style, false);
                $forcedWidth = null;
                $stretches = \in_array($align, ['normal', 'stretch'], true);
                if ($stretches ? LayoutUnits::stretchable($box->style, 'width') : 'auto' === ($box->style['width'] ?? 'auto')) {
                    $forcedWidth = $stretches ? max(0.0, $areaHeight - $margin[1] - $margin[3]) : max(0.0, min($areaHeight, $host->inlineOuterWidth($box, $grid->width, $this->units->font($box->style, $style))) - $margin[1] - $margin[3]);
                }
                $forcedHeight = LayoutUnits::stretchable($box->style, 'height') && \in_array($justify, ['normal', 'stretch'], true) ? max(0.0, $areaWidth - $margin[0] - $margin[2]) : null;
                $fragment = $host->place($box, 0.0, 0.0, $areaHeight, $areaWidth, $style, false, $forcedWidth, [], $forcedHeight, null, 0.0, $grid->percentageEdges[$index] ? $areaWidth : null);
            } else {
                $fragment = match (true) {
                    $deferHorizontal => $host->place($boxes[$index], 0.0, 0.0, $areaWidth, $areaHeight, $style, false, $grid->itemWidths[$index]),
                    isset($grid->percentageHeights[$index]) => $this->placements->placement($grid->percentageHeights[$index], 'grid-area '.$areaWidth.' '.$areaHeight.' '.$grid->itemWidths[$index], false, static fn (): Fragment => $host->place($grid->percentageHeights[$index], 0.0, 0.0, $areaWidth, $areaHeight, $style, false, $grid->itemWidths[$index])),
                    default => $measured[$index],
                };
            }
            if (!$verticalGrid && self::isSubgrid($boxes[$index], 'grid-template-rows') && \count(($this->subgridTracks[$boxes[$index]] ?? [])['needed'] ?? []) <= $rowSpan) {
                $tracks = $this->subgridTracks[$boxes[$index]];
                $given = \array_slice(self::signedSizes($heights, $grid->rowDeficits), $row, $rowSpan);
                // It needs no other layout at the rows it needs, with its margins, unless a percentage gap of its own resolves
                // against them; another, which lays out the row subgrids in it again, counts against the budget
                // but for the percentages of its edges, which resolved against other columns there
                $needed = $grid->percentageEdges[$index] && !($tracks['measured-once'] ?? false) ? [] : $tracks['needed'] ?? [];
                if ($needed) {
                    $needed[0] += $tracks['needed-margins'][0];
                    $needed[array_key_last($needed)] += $tracks['needed-margins'][1];
                }
                $gapChanged = $rowSpan > 1 && $tracks['row-gap'] !== $grid->rowGap;
                // Once the budget is spent, it still is at other rows than those it needs when it holds no row subgrid: such
                // subgrids are never nested, and each is only laid out once more
                $leaf = $tracks['rows'] !== $given && $needed !== $given && $this->budget->gridRelayouts <= 0 && !$this->holdsRowSubgrid($boxes[$index]);
                if (($tracks['rows'] !== $given || $gapChanged) && ($needed !== $given || $gapChanged || $rowSpan > 1 && str_contains($boxes[$index]->style['row-gap'] ?? '', '%') && !$provisional) && ($this->budget->gridRelayouts > 0 || $leaf)) {
                    // in the gap the rows have now, which a percentage one of its own resolved since
                    $tracks['rows'] = $given;
                    $tracks['row-gap'] = $grid->rowGap;
                    $this->subgridTracks[$boxes[$index]] = $tracks;
                    $fragment = $this->relayout(static fn (): Fragment => $host->place($boxes[$index], 0.0, 0.0, $areaWidth, $grid->height, $style, null === $grid->definiteHeight, $grid->itemWidths[$index]));
                }
            }
            $justify = $this->itemAlignment($grid, $boxes[$index], $style, true);
            $align = $this->itemAlignment($grid, $boxes[$index], $style, false);
            $dx = $this->gridAlignment($justify, $areaWidth - $fragment->bounds->width - $margin[1] - $margin[3], false);
            $dy = $this->gridAlignment($align, $areaHeight - $fragment->bounds->height - $margin[0] - $margin[2], false);
            $sizing = $verticalGrid || $grid->verticalWriting || $deferHorizontal || isset($grid->percentageHeights[$index]) ? null : $this->ratioSizing($boxes[$index], $style);
            if (null !== $sizing && $sizing[2] && !$sizing[1]) {
                // An item of an aspect ratio stretched along its rows only takes its width from its stretched height, at
                // which the levels of such items inside it are placed once each
                $itemFont = $this->units->font($boxes[$index]->style, $style);
                $padding = $host->padding($boxes[$index], $boxes[$index]->style, $grid->width, $itemFont);
                $border = $this->units->borders($boxes[$index]->style, $grid->width, $itemFont);
                $areaItemHeight = $this->units->constrain(max(0.0, $areaHeight - $margin[0] - $margin[2]), $boxes[$index]->style, 'height', $areaHeight, $itemFont, $padding[0] + $padding[2] + $border[0] + $border[2]);
                $ratioWidth = $this->units->ratioWidth($boxes[$index], $sizing[0], $areaHeight, $grid->width, $itemFont, $margin, $padding, $border);
                if (($ratioWidth !== $fragment->bounds->width || $areaItemHeight !== $fragment->bounds->height) && $this->placements->keepsStretched()) {
                    $fragment = $fragment->with(bounds: new Rect($fragment->bounds->x, $fragment->bounds->y, $ratioWidth, $areaItemHeight));
                    $dx = $this->gridAlignment($justify, $areaWidth - $ratioWidth - $margin[1] - $margin[3], false);
                } elseif ($ratioWidth !== $fragment->bounds->width || $areaItemHeight !== $fragment->bounds->height) {
                    $box = $boxes[$index];
                    $fragment = $this->placements->placement($box, 'grid-ratio '.$areaWidth.' '.$ratioWidth.' '.$areaItemHeight.($this->placements->heightFree($box) ? '' : ' '.$grid->height), null === $grid->definiteHeight, static fn (): Fragment => $host->place($box, 0.0, 0.0, $areaWidth, $grid->height, $style, null === $grid->definiteHeight, $ratioWidth, [], $areaItemHeight));
                    $dx = $this->gridAlignment($justify, $areaWidth - $fragment->bounds->width - $margin[1] - $margin[3], false);
                } else {
                    $fragment = $this->laidOut($grid, $index, $fragment);
                }
            } elseif (!$verticalGrid && \in_array($align, ['normal', 'stretch'], true) && !self::startsReplaced($boxes[$index], $style, false) && (null === $sizing || $sizing[2]) && LayoutUnits::stretchable(($grid->percentageHeights[$index] ?? $boxes[$index])->style, 'height')) {
                $chrome = $fragment->bounds->height - $fragment->getContentBox()->height;
                // A row subgrid keeps in its box the vertical padding it places its content without
                $unplaced = ($this->subgridTracks[$boxes[$index]] ?? [])['unplaced'] ?? 0.0;
                $areaItemHeight = $this->units->constrain(max(0.0, $areaHeight - $margin[0] - $margin[2] + $unplaced), $boxes[$index]->style, 'height', $areaHeight, $this->units->font($boxes[$index]->style, $style), $chrome);
                // The percentages in a block resolve against the height it is stretched to, which is definite even where
                // it is the height of its content, as those of the rows of a grid, which are not sized again at that height
                if (($areaItemHeight !== $fragment->bounds->height && \in_array($boxes[$index]->display, ['flex', 'grid'], true) || $this->measuredOnceColumns($boxes[$index]) || 'grid' === $boxes[$index]->display && (str_contains($boxes[$index]->style['grid-template-rows'] ?? '', '%') || str_contains($boxes[$index]->style['grid-auto-rows'] ?? '', '%')) || !$grid->verticalWriting && $this->placements->percentageContent($boxes[$index])) && 'horizontal-tb' === ($boxes[$index]->style['writing-mode'] ?? 'horizontal-tb') && !self::isSubgrid($boxes[$index], 'grid-template-rows') && !$this->placements->keepsStretched()) {
                    // A flex or grid container aligns its own items in the height it is stretched to, and the
                    // percentages in a block resolve against it, once per size, whatever the sizes of the containers
                    // around it
                    $fragment = $this->placements->placement($boxes[$index], 'grid '.$areaWidth.' '.$grid->itemWidths[$index].$this->subgridColumns($boxes[$index]).' '.$areaItemHeight.($this->placements->availableHeightFree($boxes[$index]) ? '' : ' '.$grid->height), null === $grid->definiteHeight, static fn (): Fragment => $host->place($boxes[$index], 0.0, 0.0, $areaWidth, $grid->height, $style, null === $grid->definiteHeight, $grid->itemWidths[$index], [], $areaItemHeight));
                } else {
                    $fragment = $this->laidOut($grid, $index, $fragment);
                    $fragment = $fragment->with(bounds: new Rect($fragment->bounds->x, $fragment->bounds->y, $fragment->bounds->width, $areaItemHeight), children: $host->stretchedChildren($boxes[$index], $fragment, $areaItemHeight));
                }
            } else {
                $fragment = $this->laidOut($grid, $index, $fragment);
            }
            if (!$verticalGrid && self::isSubgrid($boxes[$index], 'grid-template-columns') && $fragment->bounds->width > $subgridWidth = max(0.0, $areaWidth - $margin[1] - $margin[3])) {
                // Like Chrome, a column subgrid is as wide as its area, even narrower than its padding and borders, which its
                // first and last columns already leave out; a row subgrid is as tall as its edges
                $fragment = $fragment->with(bounds: new Rect($fragment->bounds->x, $fragment->bounds->y, $subgridWidth, $fragment->bounds->height));
            }
            if ($verticalGrid || $grid->inlineReverse) {
                $inlineSize = $verticalGrid ? $fragment->bounds->height + $margin[0] + $margin[2] : $fragment->bounds->width + $margin[1] + $margin[3];
                $blockSize = $verticalGrid ? $fragment->bounds->width + $margin[1] + $margin[3] : $fragment->bounds->height + $margin[0] + $margin[2];
                $inlineOffset = $this->gridAlignment($justify, $areaWidth - $inlineSize, $grid->inlineReverse);
                $blockOffset = $this->gridAlignment($align, $areaHeight - $blockSize, $grid->blockReverse);
                $inline = $grid->inlineReverse ? $grid->columnRoom - $columnOffsets[$column] - $inlineOffset - $inlineSize : $columnOffsets[$column] + $inlineOffset;
                $block = $grid->blockReverse ? ($grid->autoBlock ? $contentHeight : $grid->width) - $rowOffsets[$row] - $blockOffset - $blockSize : $rowOffsets[$row] + $blockOffset;
                $children[] = $host->translate($fragment, $x + ($verticalGrid ? $block : $inline), $y + ($verticalGrid ? $inline : $block));
            } else {
                $children[] = $host->translate($fragment, $x + $columnOffsets[$column] + $dx, $y + $rowOffsets[$row] + $dy);
            }
            if ($index === $first) {
                $children[] = ($last = array_pop($children))->with(style: ['-renderer-first-item' => '1'] + $last->style);
            }
        }

        return $children;
    }

    /**
     * The percentages of the vertical padding of a subgrid that, like Chrome, it places its content without, with those of
     * its vertical margins for the rows of a row subgrid: those of a subgrid in columns that do not all have fixed
     * maximums, which it is first measured in with its percentages as 0, and whose rows all have definite sizes, for
     * which it is not laid out again, unless its parent sizes percentage rows again. Its box still has them. Null for
     * other subgrids and grids.
     *
     * @return array{float, float}|null
     */
    private function unplacedPadding(FormattingContextHostInterface $host, GridState $grid): ?array
    {
        $inherited = $grid->inheritedTracks;
        $rows = isset($inherited['row-span']);
        if (!($inherited['measured-once'] ?? false) || $grid->verticalGrid || $grid->verticalWriting || !$rows && !array_all($grid->rows, self::definiteTrack(...))) {
            return null;
        }
        $padding = $host->padding($grid->owner, $grid->style, $grid->width, $grid->font);
        $measured = $host->padding($grid->owner, $grid->owner->style, $inherited['needed-width'] ?? 0.0, $grid->font);

        return [$padding[0] - $measured[0], $padding[2] - $measured[2]];
    }

    /**
     * Whether a column subgrid places its content without its vertical percentage padding (see unplacedPadding()): like
     * Chrome, once stretched, it lays it out again at that height, which leaves that padding out.
     */
    private function measuredOnceColumns(Box $box): bool
    {
        $tracks = $this->subgridTracks[$box] ?? [];

        return isset($tracks['columns']) && !isset($tracks['row-span']) && ($tracks['measured-once'] ?? false);
    }

    /**
     * Whether a subgrid only takes the rows of its parent, in columns that do not all have fixed maximums, and has columns
     * of fixed lengths, which it is not laid out again for once measured.
     */
    private function placesColumnsAsMeasured(GridState $grid): bool
    {
        $inherited = $grid->inheritedTracks;

        return isset($inherited['row-span']) && !isset($inherited['columns']) && !($inherited['fixed-maximum-columns'] ?? true) && !$grid->verticalGrid && !$grid->verticalWriting
            && !str_contains(($grid->style['grid-template-columns'] ?? '').($grid->style['grid-auto-columns'] ?? ''), '%') && array_all($grid->columns, self::definiteTrack(...));
    }

    /**
     * Whether a grid measures its subgrids again with the percentages of their edges, as Chrome does for flexible rows of
     * an indefinite height.
     */
    private static function sizedAgain(GridState $grid): bool
    {
        return !$grid->verticalGrid && null === $grid->definiteHeight && array_any($grid->rows, static fn (array $track): bool => 'fr' === $track['kind']);
    }

    /**
     * Whether a track has a fixed maximum, which those of a subgrid tell from the columns of its parent.
     *
     * @param array{kind: string, fixedMaximum?: bool, ...} $track
     */
    private static function fixedMaximum(array $track): bool
    {
        return $track['fixedMaximum'] ?? 'fixed' === $track['kind'];
    }

    /**
     * The fixed maximums of tracks and the gaps between them, the first limits of their sizes, or 0 when one of them has
     * none: like Chrome, the percentages of the edges of a subgrid resolve against them while its parent sizes its tracks.
     *
     * @param list<array{kind: string, size: float, fixedMaximum?: bool, ...}> $tracks
     */
    private static function maximumsWidth(array $tracks, float $gap): float
    {
        return $tracks && array_all($tracks, self::fixedMaximum(...)) ? max(0.0, array_sum(array_column($tracks, 'size')) + $gap * (\count($tracks) - 1)) : 0.0;
    }

    /**
     * Whether a track has a definite size, which no content or free space changes.
     *
     * @param array{kind: string, size: float, minimum: float, ...} $track
     */
    private static function definiteTrack(array $track): bool
    {
        return 'fixed' === $track['kind'] && $track['minimum'] === $track['size'];
    }

    /**
     * The item whose baseline is that of the grid (CSS Grid 1, 10.8): like Chrome, the first in grid order of its first
     * row that aligns by its baseline, else the first in grid order of that row, wherever either is placed.
     */
    private static function firstItem(GridState $grid): ?int
    {
        $first = $firstKey = null;
        $alignItems = $grid->style['align-items'] ?? 'normal';
        foreach ($grid->placed as $index => [$row, $column]) {
            $align = $grid->boxes[$index]->style['align-self'] ?? 'auto';
            $key = [$row, \in_array('auto' === $align ? $alignItems : $align, ['baseline', 'first baseline'], true) ? 0 : 1, $column];
            if (null === $firstKey || $key < $firstKey) {
                [$first, $firstKey] = [$index, $key];
            }
        }

        return $first;
    }

    /**
     * @param array<int, float> $sizes
     * @param array<int, float> $spaces   The free space before each track
     * @param array<int, float> $deficits How far below zero each track is, which brings the next ones back
     *
     * @return array<int, float>
     */
    private static function trackOffsets(array $sizes, array $spaces, array $deficits): array
    {
        $offsets = [];
        $offset = 0.0;
        foreach ($sizes as $index => $size) {
            $offsets[$index] = $offset += $spaces[$index];
            $offset += $size - ($deficits[$index] ?? 0.0);
        }

        return $offsets;
    }

    private function gridHeightContribution(FormattingContextHostInterface $host, Box $box, FontStyle $font, float $base, array $edges, bool $ignorePercentage = false): float
    {
        [$padding, $border] = $edges;
        $chrome = $padding[0] + $padding[2] + $border[0] + $border[2];
        $value = $box->style['height'] ?? 'auto';
        $specified = $ignorePercentage && str_contains($value, '%') ? null : $this->units->length($value, $base, $font, 'height', true);
        $size = 0.0;
        if (null !== $specified) {
            $size = $this->units->constrain($specified + (LayoutUnits::includesChrome($box->style, 'height') ? 0.0 : $chrome), $box->style, 'height', $base, $font, $chrome);
        } elseif (!$box->children && null === $box->text && null === $box->image && null === $box->replacedContent) {
            $size = $this->units->constrain(($this->units->containedSize($box->style, true, $base, $font) ?? 0.0) + $chrome, $box->style, 'height', $base, $font, $chrome);
        }

        return $size;
    }

    /**
     * The max-content, min-content and minimum contributions of the items of a column subgrid to the columns of its parent,
     * and the minimums they specify, or its edges alone, which a fixed maximum does not clamp (null for none), which
     * add, like Chrome, the margins, borders and padding of the subgrid on its sides and half the difference of its gap
     * and its parent's on the sides of its inner lines (CSS Grid 2, 9), and whether an item is in the column: one its
     * edges alone take room in keeps the growth limit of an empty column. Its items of several columns are added to the
     * spanning items given, as a first column, a span, min-content and max-content contributions, the item, the style it
     * inherits and what its edges and the difference of its gaps add.
     *
     * @param list<array{kind: string, size: float, ...}>                            $tracks    The columns it spans
     * @param array<string, string>                                                  $inherited
     * @param list<array{int, int, float, float, Box, array<string, string>, float}> $spanning
     *
     * @return array<int, array{float, float, bool, float, ?float}>
     */
    private function subgridContributions(FormattingContextHostInterface $host, Box $box, array $tracks, int $rowSpan, float $width, array $inherited, float $parentGap, int $depth = 0, array &$spanning = []): array
    {
        $span = \count($tracks);
        $boxFont = $this->units->font($box->style, $inherited);
        // Like Chrome, percentages of its edges resolve against the fixed maximums of the columns it spans, and those of its
        // gap against what its edges leave of them
        $maximums = self::maximumsWidth($tracks, $parentGap);
        [$start, $end] = $this->subgridEdges($host, $box, $maximums, $boxFont);
        $gap = 'normal' === strtolower(trim($box->style['column-gap'] ?? 'normal')) ? $parentGap : FlexGeometry::gap($this->units, $box->style, true, max(0.0, $maximums - $start - $end), $boxFont, false);
        $half = ($gap - $parentGap) / 2;
        $children = array_values(array_filter($box->children, static fn (Box $child): bool => 'none' !== $child->display && !Box::isAbsolutelyPositioned($child->style)));
        $children = FlexGeometry::ordered($children);
        $columnFlow = str_contains($box->style['grid-auto-flow'] ?? '', 'column');
        $rows = 1;
        if ($columnFlow) {
            // Placed in columns, its items fill the rows of the area it spans when they are a subgrid, or its own rows, which its
            // template areas add to
            $font = $this->units->font($box->style, $inherited);
            $areas = GridGeometry::areas($box->style['grid-template-areas'] ?? 'none') ?? [];
            $rows = self::isSubgrid($box, 'grid-template-rows') ? $rowSpan : max(1, \count(GridGeometry::tracks($box->style['grid-template-rows'] ?? 'none', 0.0, 0.0, fn (string $value): ?float => $this->units->length($value, 0.0, $font, 'grid-template-rows', true))), $areas ? min(GridGeometry::TRACKS, max(array_column($areas, 2)) + 1) : 0);
        }
        $placed = GridGeometry::place(array_column($children, 'style'), $span, str_contains($box->style['grid-auto-flow'] ?? '', 'dense'), $columnFlow, $rows, $columnLead, $rowLead, true, $columnFlow && self::isSubgrid($box, 'grid-template-rows'));
        $contributions = $spans = [];
        $given = null;
        foreach ($placed as $index => [, $column, $childRowSpan, $childSpan]) {
            $child = $children[$index];
            if ($depth < 8 && self::isSubgrid($child, 'grid-template-columns')) {
                $inner = [];
                // the columns it gives its items, those of its own parent less its edges and half the difference of the gaps
                $given ??= \array_map(static fn (array $track, int $at): array => ['size' => $track['size'] - (0 === $at ? $start : $half) - ($span - 1 === $at ? $end : $half)] + $track, $tracks, array_keys($tracks));
                foreach ($this->subgridContributions($host, $child, \array_slice($given, $column, $childSpan), $childRowSpan, $width, $box->style, $gap, $depth + 1, $inner) as $offset => [$preferred, $minimum, $item, $least, $specified]) {
                    $at = $column + $offset;
                    $contributions[$at] = [max($contributions[$at][0] ?? 0.0, $preferred), max($contributions[$at][1] ?? 0.0, $minimum), $item || ($contributions[$at][2] ?? false), max($contributions[$at][3] ?? 0.0, $least), null === ($contributions[$at][4] ?? null) ? $specified : max($contributions[$at][4], $specified ?? 0.0)];
                }
                foreach ($inner as [$offset, $innerSpan, $minimum, $preferred, $item, $itemStyle, $extra]) {
                    $spans[] = [$column + $offset, $innerSpan, $minimum, $preferred, $item, $itemStyle, $extra];
                }
            } elseif ($childSpan > 1) {
                $font = $this->units->font($child->style, $box->style ?: $inherited);
                $minimum = $host->intrinsicChildContribution($child, $font, null, true, 0.0, 0.0);
                $preferred = self::percentageEdges($child) ? $host->intrinsicChildContribution($child, $font, null, false, 0.0, 0.0) : $host->inlineOuterWidth($child, $width, $font);
                $spans[] = [$column, $childSpan, $minimum, $preferred, $child, $box->style ?: $inherited, 0.0];
            } elseif (1 === $childSpan) {
                $font = $this->units->font($child->style, $box->style ?: $inherited);
                // as those of the items of a grid, where a specified width is the min-content contribution, and percentages
                // of edges count as 0
                $minimum = $host->intrinsicChildContribution($child, $font, null, true, 0.0, 0.0);
                $preferred = self::percentageEdges($child) ? $host->intrinsicChildContribution($child, $font, null, false, 0.0, 0.0) : $host->inlineOuterWidth($child, $width, $font);
                // and of an automatic minimum, the minimum contribution
                $least = $this->minimumContribution($host, $child, $box->style ?: $inherited, 0.0, $minimum);
                $specified = $this->unclampedMinimum($host, $child, $box->style ?: $inherited, 0.0, $minimum);
                if (null === $specified && 'fixed' === $tracks[$column]['kind'] && 'auto' === ($tracks[$column]['minimumContent'] ?? null)) {
                    // Like Chrome, a fixed maximum limits the content-based minimum of the item to itself less twice the
                    // edges of the subgrid, and less its own margins, borders and padding, and no longer clamps it
                    $edges = (0 === $column ? $start : $half) + ($span - 1 === $column ? $end : $half);
                    $least = $specified = max(min($least, $tracks[$column]['size'] - 2 * $edges), $this->outerEdges($host, $child, 0.0, $font, 3, 1, true));
                }
                $contributions[$column] = [max($contributions[$column][0] ?? 0.0, $preferred), max($contributions[$column][1] ?? 0.0, $minimum), true, max($contributions[$column][3] ?? 0.0, $least), null === ($contributions[$column][4] ?? null) ? $specified : max($contributions[$column][4], $specified ?? 0.0)];
            }
        }

        $contributions = array_filter($contributions, static fn (int $column): bool => $column < $span, \ARRAY_FILTER_USE_KEY);
        foreach ($contributions as $column => [$preferred, $minimum, $item, $least, $specified]) {
            $extra = (0 === $column ? $start : $half) + ($span - 1 === $column ? $end : $half);
            $contributions[$column] = [max(0.0, $preferred + $extra), max(0.0, $minimum + $extra), $item, max(0.0, $least + $extra), null === $specified ? null : $specified + $extra];
        }
        foreach ($spans as [$column, $childSpan, $minimum, $preferred, $item, $itemStyle, $extra]) {
            if ($column + $childSpan <= $span) {
                // its edges, or half the difference of the gaps, at the sides of the item, which those of the subgrids within
                // it already count in
                $edge = (0 === $column ? $start : $half) + ($span === $column + $childSpan ? $end : $half);
                $spanning[] = [$column, $childSpan, max(0.0, $minimum + $edge), max(0.0, $preferred + $edge), $item, $itemStyle, $extra + $edge];
            }
        }
        // Its edges take room in its first and last columns even where no item does, its gap not, and like Chrome, a fixed
        // maximum does not clamp them
        foreach (1 === $span ? [0 => $start + $end] : [0 => $start, $span - 1 => $end] as $column => $edge) {
            if ($edge > 0.0) {
                $contributions[$column] = [max($contributions[$column][0] ?? 0.0, $edge), max($contributions[$column][1] ?? 0.0, $edge), $contributions[$column][2] ?? false, max($contributions[$column][3] ?? 0.0, $edge), max($contributions[$column][4] ?? 0.0, $edge)];
            }
        }

        return $contributions;
    }

    /**
     * The margins, borders and padding of a subgrid on the start and end sides of its columns.
     *
     * @return array{float, float}
     */
    private function subgridEdges(FormattingContextHostInterface $host, Box $box, float $width, FontStyle $font): array
    {
        $margin = $this->units->edges($box->style, 'margin', $width, $font);
        $padding = $host->padding($box, $box->style, $width, $font);
        $border = $this->units->borders($box->style, $width, $font);
        $left = $margin[3] + $border[3] + $padding[3];
        $right = $margin[1] + $border[1] + $padding[1];

        return 'rtl' === strtolower($box->style['direction'] ?? 'ltr') ? [$right, $left] : [$left, $right];
    }

    /**
     * The layout of an item from its placement, which only sized it when it holds stretched containers.
     */
    private function laidOut(GridState $grid, int $index, Fragment $fragment): Fragment
    {
        return isset($grid->sized[$index]) && !$this->placements->isSizing() ? ($grid->sized[$index])() : $fragment;
    }

    /**
     * Whether an item keeps its own size on an axis of its area, as a replaced element does unless stretched: like
     * Chrome, normal aligns an image, a canvas or a video to the start of its area, at its natural size.
     *
     * @param array<string, string> $container
     */
    private static function startsReplaced(Box $box, array $container, bool $inline): bool
    {
        if (null === $box->image && !$box->replacedContent instanceof BlankContent) {
            return false;
        }
        $alignment = $box->style[$inline ? 'justify-self' : 'align-self'] ?? 'auto';

        return 'stretch' !== ('auto' === $alignment ? $container[$inline ? 'justify-items' : 'align-items'] ?? 'normal' : $alignment);
    }

    /**
     * How an item of an aspect ratio and of an automatic size fills its area, like Chrome: its ratio, whether its width
     * is stretched across its columns, whether its height is stretched along its rows, and whether its rows size its
     * columns. normal stretches the width of a non-replaced item, and its height only when not its width; it stretches
     * neither for a replaced element. Auto margins in an axis keep the item from being stretched along it. Null when the
     * item has no aspect ratio.
     *
     * @param array<string, string> $container
     *
     * @return array{float, bool, bool, bool}|null
     */
    private function ratioSizing(Box $box, array $container): ?array
    {
        $style = $box->style;
        // Like Chrome, a row subgrid, whose rows size it, has none
        if ('auto' !== ($style['width'] ?? 'auto') || 'auto' !== ($style['height'] ?? 'auto') || 'horizontal-tb' !== ($style['writing-mode'] ?? 'horizontal-tb') || isset($style['contain']) || isset($style['content-visibility']) || self::isSubgrid($box, 'grid-template-rows')) {
            return null;
        }
        $replaced = null !== $box->image || $box->replacedContent instanceof BlankContent;
        $ratio = LayoutUnits::aspectRatio($box);
        if (null === $ratio && $replaced) {
            $ratio = null !== $box->image ? ($box->image->height > 0 && !isset($style['-renderer-no-ratio']) ? $box->image->width / $box->image->height : null) : $box->replacedContent->getIntrinsicSize()->aspectRatio;
        } elseif (!$replaced && (null !== $box->replacedContent || !LayoutUnits::ratioDisplay($box, null, true) || isset($style['column-count']) || isset($style['column-width']))) {
            return null;
        }
        if (null === $ratio || $ratio <= 0 || !is_finite($ratio)) {
            return null;
        }
        $units = $this->units;
        $alignment = static function (bool $inline) use ($style, $container, $units): string {
            if ($units->autoMargin($style, $inline ? 'left' : 'top') || $units->autoMargin($style, $inline ? 'right' : 'bottom')) {
                return 'auto';
            }
            $alignment = $style[$inline ? 'justify-self' : 'align-self'] ?? 'auto';

            return 'auto' === $alignment ? $container[$inline ? 'justify-items' : 'align-items'] ?? 'normal' : $alignment;
        };
        $justify = $alignment(true);
        $align = $alignment(false);
        $inline = 'stretch' === $justify || !$replaced && \in_array($justify, ['normal', 'legacy'], true) && 'stretch' !== $align;
        $block = 'stretch' === $align || !$replaced && 'normal' === $align && !$inline;

        return [$ratio, $inline, $block, 'stretch' === $align || !$replaced && 'normal' === $align];
    }

    /**
     * The columns a column subgrid takes from its grid, which lay it out: its placements at the same sizes in other
     * columns differ.
     */
    private function subgridColumns(Box $box): string
    {
        $tracks = $this->subgridTracks[$box] ?? [];

        return isset($tracks['columns']) ? ' ['.implode(' ', $tracks['columns']).' '.$tracks['column-gap'].']' : '';
    }

    /**
     * The tracks a subgrid takes from those of its parent: a gap of its own replaces its parent's between them, which
     * each side of such a gap gives or takes half the difference of. The sizes it needs from its parent are the
     * reverse, from its gap to its parent's. A size can be negative, see GridState::$columnDeficits.
     *
     * @param array<int, float> $sizes
     *
     * @return array<int, float>
     */
    private static function subgridTracks(array $sizes, float $parentGap, float $gap): array
    {
        $half = ($parentGap - $gap) / 2;
        $last = array_key_last($sizes);
        foreach ($sizes as $index => $size) {
            $sizes[$index] = $size + $half * ((int) ($index > 0) + (int) ($index < $last));
        }

        return $sizes;
    }

    /**
     * The sizes the items of a grid need from its rows: like its columns (CSS Grid 1, 11.5), an item of a single row sizes
     * it, and an item of several shares what it needs past them equally, first between the rows that no item of a single row
     * sizes. Also the base sizes that items of several rows give the fixed maximums of an intrinsic minimum, which their
     * maximums do not clamp, the base sizes of the rows, which the minimum contributions of the items give an automatic
     * minimum, and the items across flexible rows, which size them later (see GridGeometry::flexibleSpanned()).
     *
     * @param array<int, array{row: int, span: int, height: float, explicit?: ?float, edges?: float, edge?: true, inset?: float}> $metrics
     *
     * @return array{list<float>, array<int, float>, list<float>, list<array{int, int, ?float, float, float}>}
     */
    private static function rowContent(GridState $grid, array $metrics): array
    {
        $content = $least = array_fill(0, $grid->rowCount, 0.0);
        $filled = $spanning = $flexible = $unclamped = [];
        foreach ($metrics as $metric) {
            if (1 === $metric['span']) {
                $row = $metric['row'];
                if (isset($metric['edge']) && 'fr' === $grid->rows[$row]['kind']) {
                    // Like Chrome, the edges of a row subgrid are no item a flexible row shares the free space with: they
                    // only give an intrinsic minimum of the row its base size
                    if (null !== GridGeometry::minimumFunction($grid->rows[$row])) {
                        $least[$row] = max($least[$row], $metric['height']);
                    }
                    continue;
                }
                $content[$row] = max($content[$row], $metric['height']);
                // Like Chrome, the edges of a row subgrid leave the growth limit of their row to its items
                if (!isset($metric['edge'])) {
                    $filled[$row] = true;
                }
                // An automatic minimum takes the minimum contribution, which a fixed maximum does not clamp when the item
                // specifies it (CSS Grid 1, 6.6)
                $function = GridGeometry::minimumFunction($grid->rows[$row]);
                $minimum = 'auto' === $function ? $metric['explicit'] ?? null : null;
                if (null === $minimum && isset($metric['inset']) && !isset($metric['edge']) && 'auto' === $function && 'fixed' === $grid->rows[$row]['kind']) {
                    // and, like Chrome, a fixed maximum limits the content-based minimum of an item of a subgrid to itself
                    // less twice the edges of the subgrid, and less the margins, borders and padding of the item, and no
                    // longer clamps it
                    $minimum = max(min($metric['height'], $grid->rows[$row]['size'] - $metric['inset']), $metric['edges'] ?? $metric['inset']);
                }
                $least[$row] = max($least[$row], $minimum ?? $metric['height']);
                // which, like Chrome, clamps a content-based minimum no further than the margins, borders and padding, and
                // not the edges of a row subgrid
                if (null !== $minimum ??= isset($metric['edge']) ? $metric['height'] : $metric['edges'] ?? null) {
                    $unclamped[$row] = max($unclamped[$row] ?? 0.0, $minimum);
                }
                continue;
            }
            $tracks = \array_slice($grid->rows, $metric['row'], $metric['span']);
            if (array_any($tracks, static fn (array $track): bool => 'fr' === $track['kind'])) {
                // An item across a flexible row has only the minimum it specifies (CSS Grid 1, 6.6)
                $flexible[] = [$metric['row'], $metric['span'], isset($metric['edges']) ? $metric['explicit'] ?? $metric['edges'] : null, $metric['height'], $metric['height']];
            } else {
                // and another the one it specifies, or else its content-based minimum, or else its edges
                $spanning[] = [$metric['row'], $metric['span'], $metric['explicit'] ?? (null === ($based = GridGeometry::contentMinimum($tracks, $grid->rowGap, $metric['height'])) ? $metric['edges'] ?? 0.0 : max($based, $metric['edges'] ?? 0.0)), $metric['height'], $metric['height']];
            }
        }
        usort($spanning, static fn (array $first, array $second): int => $first[1] <=> $second[1]);
        // In the block axis, the min-content contributions are the max-content ones
        [$bases, $limits] = GridGeometry::spanned($grid->rows, $content, $least, $filled, $spanning, $grid->rowGap, unclamped: $unclamped, minContent: $content);
        $floors = [];
        foreach ($grid->rows as $row => $track) {
            // A row of an intrinsic maximum takes the growth limit the items give it, a fixed maximum of an intrinsic
            // minimum the base size, even past it, and a flexible row nothing: its limit is its factor
            if ('auto' === $track['kind']) {
                $content[$row] = max($content[$row], $limits[$row]);
                $least[$row] = $bases[$row];
            } elseif ('fixed' === $track['kind'] && null !== GridGeometry::minimumFunction($track)) {
                $floors[$row] = $bases[$row];
            }
        }

        return [$content, $floors, $least, $flexible];
    }

    /**
     * The heights the items of a subgrid need from the rows of its parent (CSS Grid 2, 9): the first and last rows hold its
     * edges, as items of their own that fill no row, and gain them on the items in them, and the items on its inner lines half the difference
     * of its gap and its parent's.
     *
     * @param list<array{row: int, span: int, height: float, explicit?: ?float, edges?: float, edge?: true, inset?: float}> $metrics
     *
     * @return list<array{row: int, span: int, height: float, explicit?: ?float, edges?: float, edge?: true, inset?: float}>
     */
    private static function subgridMetrics(array $metrics, int $count, float $gapDifference, float $above, float $below): array
    {
        if (!$count) {
            return [];
        }
        $last = $count - 1;
        $needed = [['row' => 0, 'span' => 1, 'height' => $above + ($last ? 0.0 : $below), 'edge' => true]];
        if ($last) {
            $needed[] = ['row' => $last, 'span' => 1, 'height' => $below, 'edge' => true];
        }
        // The tallest item of each placement is enough, one for the items of a content-based minimum and one for the others,
        // with the largest minimum: nested subgrids pass on no more than their rows give placements
        foreach ($metrics as $metric) {
            $end = $metric['row'] + $metric['span'] - 1;
            $metric = self::offsetMetric($metric, ($metric['row'] > 0 ? $gapDifference / 2 : $above) + ($end < $last ? $gapDifference / 2 : $below));
            $metric['height'] = max(0.0, $metric['height']);
            $key = $metric['row'].' '.$metric['span'].(null === ($metric['explicit'] ?? null) ? '' : ' explicit');
            if (null !== $other = $needed[$key] ?? null) {
                $metric['height'] = max($metric['height'], $other['height']);
                if (null !== ($metric['explicit'] ?? null)) {
                    $metric['explicit'] = max($metric['explicit'], $other['explicit']);
                }
                if (isset($other['edges'])) {
                    $metric['edges'] = max($metric['edges'] ?? 0.0, $other['edges']);
                }
            }
            $needed[$key] = $metric;
        }

        return array_values($needed);
    }

    /**
     * A row metric of an item of a subgrid with the edges of the subgrid around it, on its height and its minimums, and
     * what all the edges around it add as its inset.
     *
     * @param array{row: int, span: int, height: float, explicit?: ?float, edges?: float, edge?: true, inset?: float} $metric
     *
     * @return array{row: int, span: int, height: float, explicit?: ?float, edges?: float, edge?: true, inset?: float}
     */
    private static function offsetMetric(array $metric, float $offset): array
    {
        $metric['height'] += $offset;
        $metric['inset'] = ($metric['inset'] ?? 0.0) + $offset;
        if (null !== ($metric['explicit'] ?? null)) {
            $metric['explicit'] = max(0.0, $metric['explicit'] + $offset);
        }
        if (isset($metric['edges'])) {
            $metric['edges'] = max(0.0, $metric['edges'] + $offset);
        }

        return $metric;
    }

    /**
     * The sizes of tracks less how far below zero each one is, which a nested subgrid inherits.
     *
     * @param array<int, float> $sizes
     * @param array<int, float> $deficits
     *
     * @return array<int, float>
     */
    private static function signedSizes(array $sizes, array $deficits): array
    {
        foreach ($deficits as $index => $deficit) {
            if (isset($sizes[$index])) {
                $sizes[$index] -= $deficit;
            }
        }

        return $sizes;
    }

    /**
     * The size of an area from its first line to its last, which tracks below zero bring back, and never below zero,
     * like Chrome.
     *
     * @param array<int, float> $sizes
     * @param array<int, float> $deficits
     */
    private static function areaSize(array $sizes, array $deficits, int $start, int $span, float $spaces): float
    {
        return max(0.0, array_sum(\array_slice(self::signedSizes($sizes, $deficits), $start, $span)) + $spaces);
    }

    private static function percentageEdges(Box $box): bool
    {
        return array_any(['margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left'], static fn (string $property): bool => str_contains($box->style[$property] ?? '', '%'));
    }

    private static function isSubgrid(Box $box, string $tracks): bool
    {
        return \in_array($box->display, ['grid', 'inline-grid'], true) && 'subgrid' === trim($box->style[$tracks] ?? '');
    }

    /**
     * @param list<float> $spaces
     *
     * @return list<float>
     */
    private static function layoutUnitSpaces(array $spaces): array
    {
        $last = \count($spaces) - 1;
        foreach ($spaces as $index => $space) {
            if ($index < $last) {
                $spaces[$index] = LayoutUnits::truncatedUnit($space);
                $spaces[$last] += $space - $spaces[$index];
            }
        }

        return $spaces;
    }

    /**
     * The alignment of an item of a horizontal grid on one axis: like Chrome, auto margins take the free space of its
     * area before justify-self or align-self do, both centering it and one pushing it to the other side, none of them
     * when it overflows the area, and an item with an auto margin is not stretched.
     *
     * @param array<string, string> $container
     */
    private function itemAlignment(GridState $grid, Box $box, array $container, bool $inline): string
    {
        // A subgrid is stretched in the axes it takes the tracks of its parent in, whatever its alignment and auto margins
        if (!$grid->verticalGrid && self::isSubgrid($box, $inline ? 'grid-template-columns' : 'grid-template-rows')) {
            return 'stretch';
        }
        // Auto margins align an item, which they keep from stretching, in the physical sides of each axis
        [$start, $end] = $grid->verticalGrid
            ? ($inline ? ($grid->inlineReverse ? ['bottom', 'top'] : ['top', 'bottom']) : ($grid->blockReverse ? ['right', 'left'] : ['left', 'right']))
            : ($inline ? ($grid->inlineReverse ? ['right', 'left'] : ['left', 'right']) : ['top', 'bottom']);
        $autoStart = $this->units->autoMargin($box->style, $start);
        $autoEnd = $this->units->autoMargin($box->style, $end);
        if ($autoStart || $autoEnd) {
            return $autoStart ? ($autoEnd ? 'auto-center' : 'auto-end') : 'auto-start';
        }

        return LayoutUnits::selfAlignment($box->style, $container, $inline);
    }

    private function gridAlignment(string $alignment, float $free, bool $reverse): float
    {
        return match (strtolower($alignment)) {
            'auto-center' => $this->units->half(max(0.0, $free)),
            'auto-end' => max(0.0, $free),
            'center' => $this->units->half($free),
            'end', 'flex-end' => $free,
            'left' => $reverse ? $free : 0.0,
            'right' => $reverse ? 0.0 : $free,
            default => 0.0,
        };
    }
}
