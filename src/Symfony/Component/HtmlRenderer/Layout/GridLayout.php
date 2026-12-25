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
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Geometry\Rect;

/**
 * @internal
 */
final class GridLayout
{
    private \SplObjectStorage $subgridTracks;
    private bool $sizingAgain = false;

    public function __construct(private readonly LayoutUnits $units, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly PlacementMemo $placements = new PlacementMemo())
    {
        $this->subgridTracks = new \SplObjectStorage();
    }

    public function reset(): void
    {
        $this->subgridTracks = new \SplObjectStorage();
        $this->sizingAgain = false;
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
        if (!$boxes) {
            return [[], 0.0, null];
        }
        $boxes = FlexGeometry::ordered($boxes);
        // The rows are sized with the percentage heights of the items as auto, which then resolve against their areas
        $percentageHeights = FlexGeometry::autoPercentageHeights($host, $this->placements, $boxes, $style, FlexGeometry::definiteHeight($this->units, $style, $height, $font, $verticalChrome, $gutterBlock, $usedContentHeight));
        $grid = $this->gridState($owner, array_replace($boxes, $percentageHeights), $width, $height, $style, $font, $usedContentHeight, $autoWidthAllowed);
        $this->placeItems($host, $grid, $positioned);
        if (!$grid->verticalGrid) {
            $grid->percentageHeights = array_intersect_key($boxes, $percentageHeights);
        }
        // Like Chrome (CSS Grid 1 12.1, step 3), the columns are sized again once the rows give the items of an aspect ratio
        // stretched along them their widths, and the rows again if the columns change. The grids measured meanwhile size
        // theirs once: each level would measure the levels inside it twice
        $sizeAgain = $this->columnWidths($host, $grid) && !$this->sizingAgain;
        $this->sizingAgain = $this->sizingAgain || $sizeAgain;
        try {
            $definiteHeight = $grid->verticalGrid ? ($grid->autoBlock ? null : $width) : FlexGeometry::definiteHeight($this->units, $style, $height, $font, $verticalChrome, $gutterBlock, $usedContentHeight);
            // A grid as tall as its rows is past the viewport as soon as they are
            [$measured, $rowMetrics, $deferHorizontal] = $this->measureItems($host, $grid, $usedContentHeight, null === $definiteHeight && !$grid->verticalGrid && !$grid->verticalWriting ? $pastViewport : null);
            $this->rowHeights($host, $grid, $rowMetrics, $definiteHeight);
            if ($sizeAgain) {
                $widths = $grid->widths;
                $this->columnWidths($host, $grid);
                if ($widths !== $grid->widths) {
                    [$measured, $rowMetrics, $deferHorizontal] = $this->measureItems($host, $grid, $usedContentHeight, null === $definiteHeight && !$grid->verticalGrid && !$grid->verticalWriting ? $pastViewport : null);
                    $this->rowHeights($host, $grid, $rowMetrics, $definiteHeight);
                }
            }
        } finally {
            $this->sizingAgain = $this->sizingAgain && !$sizeAgain;
        }
        $contentHeight = array_sum($grid->heights) + $grid->rowGap * max(0, $grid->rowCount - 1);
        $children = $this->arrangeItems($host, $grid, $measured, $deferHorizontal, $x, $y, $definiteHeight ?? $contentHeight, $contentHeight);

        return [$children, $grid->verticalGrid ? $grid->columnRoom : ($definiteHeight ?? $contentHeight), $grid->verticalGrid && $grid->autoBlock ? $contentHeight : null];
    }

    /**
     * The max-content width of a horizontal grid: the columns its items are placed in, each as wide as the widest item
     * it holds alone, plus the gaps; null when the columns depend on the grid width, on their parent grid or on the
     * min-content widths of the items. A subgrid of rows only has columns of its own, whether or not its parent has
     * given it its rows yet, so that it measures the same before and after.
     *
     * @param list<array{Box, float}> $items The in-flow items and their max-content contributions
     * @param array<string, string>   $style
     */
    public function maxContentWidth(FormattingContextHostInterface $host, Box $owner, array $items, array $style, FontStyle $font): ?float
    {
        if (!$items || 'normal' !== ($style['reading-flow'] ?? 'normal') || 'horizontal-tb' !== strtolower($style['writing-mode'] ?? 'horizontal-tb') || isset(($this->subgridTracks[$owner] ?? [])['columns'])
            || array_any(['grid-template-columns', 'grid-auto-columns', 'column-gap', 'gap'], static fn (string $property): bool => str_contains($style[$property] ?? '', '%') || str_contains($style[$property] ?? '', 'subgrid'))) {
            return null;
        }
        $contributions = new \SplObjectStorage();
        foreach ($items as [$box, $outer]) {
            $contributions[$box] = $outer;
        }
        $grid = $this->gridState($owner, FlexGeometry::ordered(array_column($items, 0)), 0.0, 0.0, $style, $font, null, false);
        $this->placeItems($host, $grid, []);
        if (array_any($grid->columns, static fn (array $track): bool => 'min-content' === ($track['content'] ?? null))) {
            return null;
        }
        $content = array_fill(0, $grid->columnCount, 0.0);
        $spanning = [];
        foreach ($grid->placed as $index => [, $column, , $span]) {
            if (1 === $span) {
                $content[$column] = max($content[$column], $contributions[$grid->boxes[$index]]);
            } else {
                $spanning[] = $index;
            }
        }
        $fraction = 0.0;
        foreach ($grid->columns as $index => $track) {
            if ('fr' === $track['kind']) {
                // A fixed minimum, as in minmax(200px, 1fr), is the base size of the track
                $fraction = max($fraction, max($content[$index], $track['minimum']) / max(1.0, $track['size']));
            }
        }
        usort($spanning, static fn (int $first, int $second): int => $grid->placed[$first][3] <=> $grid->placed[$second][3]);
        $spanned = [];
        foreach ($spanning as $index) {
            [, $column, , $span] = $grid->placed[$index];
            $columns = \array_slice($grid->columns, $column, $span, true);
            $spanned += array_fill_keys(array_keys($columns), true);
            $fill = $contributions[$grid->boxes[$index]] - $grid->columnGap * ($span - 1);
            // An item that spans flexible columns sizes the fr from what the other columns leave it
            if ($factors = array_sum(array_map(static fn (array $track): float => 'fr' === $track['kind'] ? $track['size'] : 0.0, $columns))) {
                foreach ($columns as $track => $size) {
                    $fill -= 'fr' === $size['kind'] ? 0.0 : ('fixed' === $size['kind'] ? $size['size'] : $content[$track]);
                }
                $fraction = max($fraction, $fill / max(1.0, $factors));
                continue;
            }
            $missing = $fill - array_sum(\array_slice($content, $column, $span));
            $growing = array_keys(array_filter($columns, static fn (array $track): bool => 'fixed' !== $track['kind']));
            foreach ($missing > 0 ? $growing : [] as $track) {
                $content[$track] += $missing / \count($growing);
            }
        }
        $width = $grid->columnGap * max(0, $grid->columnCount - 1);
        foreach ($grid->columns as $index => $track) {
            $limit = $track['maximum'] ?? \INF;
            if ('auto' === $track['kind'] && $content[$index] > $limit && !isset($spanned[$index])) {
                // A fit-content() column stops at its limit, but not below the min-content contribution of its items
                $floor = $track['minimum'];
                foreach ($track['minimum'] < 0 ? $grid->placed : [] as $item => [, $column]) {
                    if ($column === $index) {
                        $box = $grid->boxes[$item];
                        $itemFont = $this->units->font($box->style, $style);
                        $margin = $this->units->edges($box->style, 'margin', 0.0, $itemFont);
                        $padding = $host->padding($box, $box->style, 0.0, $itemFont);
                        $border = $this->units->borders($box->style, 0.0, $itemFont);
                        $floor = max($floor, $host->minimumWidth($box, $itemFont) + $margin[1] + $margin[3] + $padding[1] + $padding[3] + $border[1] + $border[3]);
                    }
                }
                $content[$index] = max($floor, $limit);
            }
            $width += match ($track['kind']) {
                'fixed' => $track['size'],
                'fr' => max($fraction * $track['size'], $track['minimum']),
                default => max($content[$index], $track['minimum']),
            };
        }

        return $width;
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
        if (isset($grid->inheritedTracks['columns']) && !isset($style['column-gap'])) {
            $grid->columnGap = $grid->inheritedTracks['column-gap'];
        }
        if (isset($grid->inheritedTracks['row-span'])) {
            $grid->rowGap = $grid->inheritedTracks['row-gap'];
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
    private function placeItems(FormattingContextHostInterface $host, GridState $grid, array $positioned): void
    {
        $style = $grid->style;
        $font = $grid->font;
        $inherited = $grid->inheritedTracks;
        $verticalGrid = $grid->verticalGrid;
        $columnRoom = $grid->columnRoom;
        $length = fn (string $value): ?float => $this->units->length($value, $columnRoom, $font, 'grid-template-columns', $verticalGrid);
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
            $tracks = array_map(static fn (float $size): array => ['kind' => 'fixed', 'size' => $size, 'minimum' => 0.0, 'stretch' => false], $inherited['columns']);
        }
        $rowRoom = $grid->rowRoom;
        $rowLength = fn (string $value): ?float => $this->units->length($value, $rowRoom, $font, 'grid-template-rows', !$verticalGrid);
        $rowTracks = GridGeometry::tracks($style['grid-template-rows'] ?? 'none', $rowRoom, $grid->rowGap, $rowLength, null, 0, $rowLines);
        if (isset($inherited['row-span'])) {
            $rowTracks = GridGeometry::tracks(implode(' ', array_fill(0, $inherited['row-span'], 'auto')), $rowRoom, $grid->rowGap, $rowLength);
        }
        $explicitColumns = max(\count($tracks), $areas && !isset($inherited['columns']) ? $areaColumns : 0);
        if ($explicitColumns > 1000 && $explicitColumns > \count($tracks)) {
            throw new LengthException('A grid cannot generate more than 1000 tracks along either axis.');
        }
        $explicitRows = max(\count($rowTracks), $areas && !isset($inherited['row-span']) ? $areaRows : 0);
        if ($explicitRows > 1000 && $explicitRows > \count($rowTracks)) {
            throw new LengthException('A grid cannot generate more than 1000 tracks along either axis.');
        }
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
            $host->recordReadingFlow($grid->owner, [...array_map(static fn (int $index): Box => $grid->boxes[$index], $indices), ...$positioned]);
        }
        $grid->columnCount = max($explicitColumns + $columnLead, ...array_map(static fn (array $item): int => $item[1] + $item[3], $placed));
        $grid->rowCount = max($explicitRows + $rowLead, ...array_map(static fn (array $item): int => $item[0] + $item[2], $placed));
        $autoColumns = GridGeometry::tracks($style['grid-auto-columns'] ?? 'auto', $grid->columnRoom, $grid->columnGap, $length) ?: GridGeometry::tracks('auto', $grid->columnRoom, $grid->columnGap, $length);
        $grid->columns = self::implicitTracks($tracks, $autoColumns, $columnLead, $grid->columnCount);
        $autoRows = GridGeometry::tracks($style['grid-auto-rows'] ?? 'auto', $rowRoom, $grid->rowGap, $rowLength) ?: GridGeometry::tracks('auto', $rowRoom, $grid->rowGap, $rowLength);
        $grid->rows = self::implicitTracks($rowTracks, $autoRows, $rowLead, $grid->rowCount);
    }

    /**
     * Repeats the automatic tracks before the explicit ones for the lines placed before them, and after them up to the count.
     *
     * @param list<array{kind: string, size: float, minimum: float, maximum?: ?float, stretch: bool, content?: string}> $tracks
     * @param list<array{kind: string, size: float, minimum: float, maximum?: ?float, stretch: bool, content?: string}> $autoTracks
     *
     * @return list<array{kind: string, size: float, minimum: float, maximum?: ?float, stretch: bool, content?: string}>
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
        $intrinsic = $minContent = [];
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
                $intrinsic[$index] = $host->inlineOuterWidth($box, $width, $itemFont);
                $minContent[$index] = $host->minimumWidth($box, $itemFont) + $margin[1] + $margin[3] + $padding[1] + $padding[3] + $border[1] + $border[3];
                if (!$grid->verticalWriting && null !== ($sizing = $this->ratioSizing($box, $style)) && $sizing[3] && isset($grid->placed[$index]) && !isset($grid->percentageHeights[$index])) {
                    // An item of an aspect ratio stretched along rows of a definite size contributes the width they give it
                    [$row, , $rowSpan] = $grid->placed[$index];
                    $tracks = \array_slice($grid->rows, $row, $rowSpan);
                    if ($grid->heights || array_all($tracks, static fn (array $track): bool => 'fixed' === $track['kind'])) {
                        $areaHeight = ($grid->heights ? array_sum(\array_slice($grid->heights, $row, $rowSpan)) : array_sum(array_map(static fn (array $track): float => max($track['minimum'], $track['size']), $tracks))) + $grid->rowGap * ($rowSpan - 1);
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
            }
        }
        $content = $minimum = array_fill(0, $grid->columnCount, 0.0);
        foreach ($grid->placed as $index => [, $column, , $span]) {
            if (self::isSubgrid($boxes[$index], 'grid-template-columns')) {
                foreach ($this->subgridContributions($host, $boxes[$index], $span, $width, $style) as $offset => [$preferred, $least]) {
                    $content[$column + $offset] = max($content[$column + $offset], $preferred);
                    $minimum[$column + $offset] = max($minimum[$column + $offset], $least);
                }
                continue;
            }
            if (1 === $span) {
                $content[$column] = max($content[$column], $intrinsic[$index]);
                $minimum[$column] = max($minimum[$column], $minContent[$index]);
            }
        }
        $placed = $grid->placed;
        $spanning = array_keys($placed);
        usort($spanning, static fn (int $first, int $second): int => $placed[$first][3] <=> $placed[$second][3]);
        foreach ($spanning as $index) {
            [, $column, , $span] = $placed[$index];
            if ($span < 2 || self::isSubgrid($boxes[$index], 'grid-template-columns') || array_filter(\array_slice($grid->columns, $column, $span), static fn (array $track): bool => 'auto' !== $track['kind'])) {
                continue;
            }
            $missing = $intrinsic[$index] - array_sum(\array_slice($content, $column, $span)) - $grid->columnGap * ($span - 1);
            if ($missing > 0) {
                for ($i = 0; $i < $span; ++$i) {
                    $content[$column + $i] += $missing / $span;
                }
            }
        }
        $grid->widths = $this->units->distribute(GridGeometry::resolve($grid->columns, $grid->columnRoom, $grid->columnGap, $content, $minimum, \in_array($style['justify-content'] ?? 'normal', ['normal', 'stretch'], true)), $grid->verticalGrid);

        return $awaitsRows;
    }

    /**
     * Lays the items out in their columns, and returns them with the heights they need from their rows.
     *
     * @return array{array<int, Fragment>, list<array{row: int, span: int, height: float}>, bool}
     */
    private function measureItems(FormattingContextHostInterface $host, GridState $grid, ?float $usedContentHeight, ?ViewportGuess $pastViewport = null): array
    {
        $reached = [];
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
        foreach ($grid->placed as $index => [$row, $column, $rowSpan, $columnSpan]) {
            $box = $boxes[$index];
            $areaWidth = array_sum(\array_slice($grid->widths, $column, $columnSpan)) + $grid->columnGap * ($columnSpan - 1);
            $itemFont = $this->units->font($box->style, $style);
            $grid->percentageEdges[$index] = false;
            $marginPercent = false;
            foreach (['margin', 'padding'] as $property) {
                foreach (['', '-top', '-right', '-bottom', '-left'] as $edge) {
                    if (str_contains($box->style[$property.$edge] ?? '', '%')) {
                        $grid->percentageEdges[$index] = true;
                        $marginPercent = $marginPercent || 'margin' === $property;
                    }
                }
            }
            $margin = $grid->itemMargins[$index] = $this->units->edges($box->style, 'margin', $marginPercent && ($verticalGrid || $deferHorizontal) ? $areaWidth : $width, $itemFont);
            if (self::isSubgrid($box, 'grid-template-columns')) {
                $this->subgridTracks[$box] = ['columns' => \array_slice($grid->widths, $column, $columnSpan), 'column-gap' => $grid->columnGap];
            }
            if (self::isSubgrid($box, 'grid-template-rows')) {
                $this->subgridTracks[$box] = ($this->subgridTracks[$box] ?? []) + ['row-span' => $rowSpan, 'row-gap' => $grid->rowGap, 'rows' => []];
                if ($row + $rowSpan <= \count($grid->inheritedTracks['rows'] ?? [])) {
                    $tracks = $this->subgridTracks[$box];
                    $tracks['rows'] = \array_slice($grid->inheritedTracks['rows'], $row, $rowSpan);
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
            $availableItemWidth = max(0.0, $areaWidth - $margin[1] - $margin[3]);
            $justify = $this->itemAlignment($grid, $box, $style, true);
            // Like Chrome, an item fits an automatic width in its area, and stretches a natural one only when it stretches
            $stretches = \in_array($justify, ['normal', 'stretch'], true);
            $forced = ($stretches ? LayoutUnits::stretchable($box->style, 'width') : 'auto' === ($box->style['width'] ?? 'auto')) && !self::startsReplaced($box, $style, true) ? ($stretches ? $availableItemWidth : max(0.0, min($areaWidth, $host->inlineOuterWidth($box, $width, $itemFont)) - $margin[1] - $margin[3])) : null;
            $rowTracks = \array_slice($grid->rows, $row, $rowSpan);
            $sizing = $grid->verticalWriting || isset($grid->percentageHeights[$index]) ? null : $this->ratioSizing($box, $style);
            $ratioStretched = null !== $sizing && $sizing[2] && !$sizing[1];
            if ($ratioStretched && array_all($rowTracks, static fn (array $track): bool => 'fixed' === $track['kind'])) {
                // An item of an aspect ratio stretched along rows of a definite size only takes its width from their height
                $forced = $this->units->ratioWidth($box, $sizing[0], array_sum(array_map(static fn (array $track): float => max($track['minimum'], $track['size']), $rowTracks)) + $grid->rowGap * ($rowSpan - 1), $width, $itemFont, $margin, $host->padding($box, $box->style, $width, $itemFont), $this->units->borders($box->style, $width, $itemFont));
            }
            $grid->itemWidths[$index] = $forced;
            if ($deferHorizontal) {
                $padding = $host->padding($box, $box->style, $areaWidth, $itemFont);
                $border = $this->units->borders($box->style, $areaWidth, $itemFont);
                $rowMetrics[] = ['row' => $row, 'span' => $rowSpan, 'height' => $this->gridHeightContribution($host, $box, $itemFont, 0.0, [$padding, $border], true) + $margin[0] + $margin[2]];
                continue;
            }
            $place = static fn (): Fragment => $host->place($box, 0.0, 0.0, $areaWidth, $grid->height, $style, $forced);
            // An item at the start of its area is placed at or below where it is measured, one aligned to its end or center
            // can rise above it
            $alignment = $this->itemAlignment($grid, $box, $style, false);
            if (null !== $pastViewport && $margin[0] >= 0.0 && \in_array($alignment, ['normal', 'stretch', 'start', 'self-start', 'flex-start'], true)) {
                $measured[$index] = $pastViewport->placeItem($place);
            } elseif (isset($grid->percentageHeights[$index])) {
                // Measured at an automatic height and laid out again at the height of its area: nested grids share both
                $original = $grid->percentageHeights[$index];
                $measured[$index] = $this->placements->placement($original, 'grid-measure '.$areaWidth.' '.$forced.($this->placements->availableHeightFree($original) ? '' : ' '.$grid->height), $place);
            } elseif ($ratioStretched || \in_array($box->display, ['flex', 'grid'], true) && !self::isSubgrid($box, 'grid-template-rows') && !self::isSubgrid($box, 'grid-template-columns')) {
                // A flex or grid container is placed at the same sizes in each of the sizes its own container takes, as an
                // item of an aspect ratio placed again at the width its rows give it
                $key = 'grid '.$areaWidth.' '.$forced.($this->placements->heightFree($box) ? '' : ' '.$grid->height);
                unset($grid->sized[$index]);
                $measured[$index] = $this->placements->sizing($box, $key, $place, $exact);
                if (!$exact) {
                    $grid->sized[$index] = fn (): Fragment => $this->placements->placement($box, $key, $place);
                }
            } else {
                $measured[$index] = $place();
            }
            $needed = ($this->subgridTracks[$box] ?? [])['needed'] ?? null;
            if (null !== $needed && \count($needed) <= $rowSpan) {
                foreach ($needed as $offset => $neededHeight) {
                    $rowMetrics[] = ['row' => $row + $offset, 'span' => 1, 'height' => $neededHeight];
                }
            }
            $naturalHeight = null !== $needed && \count($needed) <= $rowSpan ? array_sum($needed) + $grid->rowGap * ($rowSpan - 1) : $measured[$index]->bounds->height;
            $rowMetrics[] = ['row' => $row, 'span' => $rowSpan, 'height' => max(0.0, $naturalHeight + $margin[0] + $margin[2])];
            if (null !== $pastViewport && 1 === $rowSpan && 'fixed' !== $grid->rows[$row]['kind']) {
                // Rows sized by their content are at least as tall as their items, the rows not yet measured at least empty
                $reached[$row] = max($reached[$row] ?? 0.0, $naturalHeight + $margin[0] + $margin[2]);
                $fixed = array_sum(array_map(static fn (array $track): float => 'fixed' === $track['kind'] ? max($track['minimum'], $track['size']) : 0.0, $grid->rows));
                $pastViewport->reached(array_sum($reached) + $fixed + $grid->rowGap * max(0, $grid->rowCount - 1));
            }
        }

        return [$measured, $rowMetrics, $deferHorizontal];
    }

    /**
     * Sizes the rows from the heights their items need.
     *
     * @param list<array{row: int, span: int, height: float}> $rowMetrics
     */
    private function rowHeights(FormattingContextHostInterface $host, GridState $grid, array $rowMetrics, ?float $definiteHeight): void
    {
        $rowContent = TableGeometry::rows($rowMetrics, $grid->rowCount, $grid->rowGap);
        if (null !== $definiteHeight) {
            $heights = GridGeometry::resolve($grid->rows, $definiteHeight, $grid->rowGap, $rowContent, $rowContent, \in_array($grid->style['align-content'] ?? 'normal', ['normal', 'stretch'], true));
        } else {
            $unit = 0.0;
            foreach ($grid->rows as $index => $track) {
                if ('fr' === $track['kind'] && $track['size'] > 0) {
                    $unit = max($unit, $rowContent[$index] / $track['size']);
                }
            }
            $heights = [];
            foreach ($grid->rows as $index => $track) {
                $heights[$index] = match ($track['kind']) {
                    'fixed' => max($track['minimum'], $track['size']),
                    'fr' => max($track['minimum'], $unit * $track['size']),
                    default => max($track['minimum'], $rowContent[$index]),
                };
            }
        }
        $inherited = $grid->inheritedTracks;
        if (isset($inherited['row-span'])) {
            $padding = $host->padding($grid->owner, $grid->style, $grid->width, $grid->font);
            $border = $this->units->borders($grid->style, $grid->width, $grid->font);
            $above = $padding[0] + $border[0];
            $below = $padding[2] + $border[2];
            $needed = $heights;
            if ($needed) {
                $needed[0] += $above;
                $needed[array_key_last($needed)] += $below;
            }
            $this->subgridTracks[$grid->owner] = ($this->subgridTracks[$grid->owner] ?? []) + ['needed' => $needed];
            if ($grid->rowCount <= \count($inherited['rows'])) {
                foreach ($inherited['rows'] as $row => $size) {
                    $heights[$row] = max($heights[$row], $size - (0 === $row ? $above : 0.0) - ($row === $grid->rowCount - 1 ? $below : 0.0));
                }
            }
        }
        $grid->heights = $this->units->distribute($heights, !$grid->verticalGrid);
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
        $justifyContent = $style['justify-content'] ?? 'normal';
        if ($grid->inlineReverse) {
            $justifyContent = match ($justifyContent) {
                'left' => 'end', 'right' => 'start', default => $justifyContent,
            };
        }
        $columnSpaces = FlexGeometry::spaces($grid->columnCount, $grid->columnRoom - array_sum($widths) - $grid->columnGap * max(0, $grid->columnCount - 1), $grid->columnGap, $justifyContent);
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
        $columnOffsets = self::trackOffsets($widths, $columnSpaces);
        $rowOffsets = self::trackOffsets($heights, $rowSpaces);
        $children = [];
        foreach ($grid->placed as $index => [$row, $column, $rowSpan, $columnSpan]) {
            $margin = $grid->itemMargins[$index];
            $areaWidth = array_sum(\array_slice($widths, $column, $columnSpan)) + array_sum(\array_slice($columnSpaces, $column + 1, $columnSpan - 1));
            $areaHeight = array_sum(\array_slice($heights, $row, $rowSpan)) + array_sum(\array_slice($rowSpaces, $row + 1, $rowSpan - 1));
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
                $fragment = $host->place($box, 0.0, 0.0, $areaHeight, $areaWidth, $style, $forcedWidth, [], $forcedHeight, null, 0.0, $grid->percentageEdges[$index] ? $areaWidth : null);
            } else {
                $fragment = match (true) {
                    $deferHorizontal => $host->place($boxes[$index], 0.0, 0.0, $areaWidth, $areaHeight, $style, $grid->itemWidths[$index]),
                    isset($grid->percentageHeights[$index]) => $this->placements->placement($grid->percentageHeights[$index], 'grid-area '.$areaWidth.' '.$areaHeight.' '.$grid->itemWidths[$index], static fn (): Fragment => $host->place($grid->percentageHeights[$index], 0.0, 0.0, $areaWidth, $areaHeight, $style, $grid->itemWidths[$index])),
                    default => $measured[$index],
                };
            }
            if (!$verticalGrid && self::isSubgrid($boxes[$index], 'grid-template-rows') && \count(($this->subgridTracks[$boxes[$index]] ?? [])['needed'] ?? []) <= $rowSpan) {
                $tracks = $this->subgridTracks[$boxes[$index]];
                $given = \array_slice($heights, $row, $rowSpan);
                if ($tracks['rows'] !== $given && ($tracks['needed'] ?? []) !== $given) {
                    $tracks['rows'] = $given;
                    $this->subgridTracks[$boxes[$index]] = $tracks;
                    $fragment = $host->place($boxes[$index], 0.0, 0.0, $areaWidth, $grid->height, $style, $grid->itemWidths[$index]);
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
                    $fragment = $this->placements->placement($box, 'grid-ratio '.$areaWidth.' '.$ratioWidth.' '.$areaItemHeight.($this->placements->heightFree($box) ? '' : ' '.$grid->height), static fn (): Fragment => $host->place($box, 0.0, 0.0, $areaWidth, $grid->height, $style, $ratioWidth, [], $areaItemHeight));
                    $dx = $this->gridAlignment($justify, $areaWidth - $fragment->bounds->width - $margin[1] - $margin[3], false);
                } else {
                    $fragment = $this->laidOut($grid, $index, $fragment);
                }
            } elseif (!$verticalGrid && \in_array($align, ['normal', 'stretch'], true) && !self::startsReplaced($boxes[$index], $style, false) && (null === $sizing || $sizing[2]) && LayoutUnits::stretchable(($grid->percentageHeights[$index] ?? $boxes[$index])->style, 'height')) {
                $chrome = $fragment->bounds->height - $fragment->getContentBox()->height;
                $areaItemHeight = $this->units->constrain(max(0.0, $areaHeight - $margin[0] - $margin[2]), $boxes[$index]->style, 'height', $areaHeight, $this->units->font($boxes[$index]->style, $style), $chrome);
                if ($areaItemHeight !== $fragment->bounds->height && \in_array($boxes[$index]->display, ['flex', 'grid'], true) && 'horizontal-tb' === ($boxes[$index]->style['writing-mode'] ?? 'horizontal-tb') && !self::isSubgrid($boxes[$index], 'grid-template-rows') && !self::isSubgrid($boxes[$index], 'grid-template-columns') && !$this->placements->keepsStretched()) {
                    // A flex or grid container aligns its own items in the height it is stretched to
                    // once per size, whatever the sizes of the containers around it
                    $fragment = $this->placements->placement($boxes[$index], 'grid '.$areaWidth.' '.$grid->itemWidths[$index].' '.$areaItemHeight.($this->placements->availableHeightFree($boxes[$index]) ? '' : ' '.$grid->height), static fn (): Fragment => $host->place($boxes[$index], 0.0, 0.0, $areaWidth, $grid->height, $style, $grid->itemWidths[$index], [], $areaItemHeight));
                } else {
                    $fragment = $this->laidOut($grid, $index, $fragment);
                    $fragment = $fragment->with(bounds: new Rect($fragment->bounds->x, $fragment->bounds->y, $fragment->bounds->width, $areaItemHeight), children: $host->stretchedChildren($boxes[$index], $fragment, $areaItemHeight));
                }
            } else {
                $fragment = $this->laidOut($grid, $index, $fragment);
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
        }

        return $children;
    }

    /**
     * @param array<int, float> $sizes
     * @param array<int, float> $spaces The free space before each track
     *
     * @return array<int, float>
     */
    private static function trackOffsets(array $sizes, array $spaces): array
    {
        $offsets = [];
        $offset = 0.0;
        foreach ($sizes as $index => $size) {
            $offsets[$index] = $offset += $spaces[$index];
            $offset += $size;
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

    /** @return array<int, array{float, float}> */
    private function subgridContributions(FormattingContextHostInterface $host, Box $box, int $span, float $width, array $inherited, int $depth = 0): array
    {
        $children = array_values(array_filter($box->children, static fn (Box $child): bool => 'none' !== $child->display && !Box::isAbsolutelyPositioned($child->style)));
        $children = FlexGeometry::ordered($children);
        $placed = GridGeometry::place(array_column($children, 'style'), $span, str_contains($box->style['grid-auto-flow'] ?? '', 'dense'), str_contains($box->style['grid-auto-flow'] ?? '', 'column'), 1, $columnLead, $rowLead, true);
        $contributions = [];
        foreach ($placed as $index => [, $column, , $childSpan]) {
            $child = $children[$index];
            if ($depth < 8 && self::isSubgrid($child, 'grid-template-columns')) {
                foreach ($this->subgridContributions($host, $child, $childSpan, $width, $box->style, $depth + 1) as $offset => [$preferred, $minimum]) {
                    $at = $column + $offset;
                    $contributions[$at] = [max($contributions[$at][0] ?? 0.0, $preferred), max($contributions[$at][1] ?? 0.0, $minimum)];
                }
            } elseif (1 === $childSpan) {
                $font = $this->units->font($child->style, $box->style ?: $inherited);
                $margin = $this->units->edges($child->style, 'margin', $width, $font);
                $padding = $host->padding($child, $child->style, $width, $font);
                $border = $this->units->borders($child->style, $width, $font);
                $minimum = $host->minimumWidth($child, $font) + $margin[1] + $margin[3] + $padding[1] + $padding[3] + $border[1] + $border[3];
                $contributions[$column] = [max($contributions[$column][0] ?? 0.0, $host->inlineOuterWidth($child, $width, $font)), max($contributions[$column][1] ?? 0.0, $minimum)];
            }
        }

        return array_filter($contributions, static fn (int $column): bool => $column < $span, \ARRAY_FILTER_USE_KEY);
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
        if ('auto' !== ($style['width'] ?? 'auto') || 'auto' !== ($style['height'] ?? 'auto') || 'horizontal-tb' !== ($style['writing-mode'] ?? 'horizontal-tb') || isset($style['contain']) || isset($style['content-visibility'])) {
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
