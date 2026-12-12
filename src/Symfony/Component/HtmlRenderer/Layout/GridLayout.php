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

/**
 * @internal
 */
final class GridLayout
{
    private \SplObjectStorage $subgridTracks;

    public function __construct(private readonly LayoutUnits $units, private readonly ?LayoutMetricsInterface $layoutMetrics)
    {
        $this->subgridTracks = new \SplObjectStorage();
    }

    public function reset(): void
    {
        $this->subgridTracks = new \SplObjectStorage();
    }

    /**
     * The number of subgrids given tracks by their parent grid in this pass.
     */
    public function subgridCount(): int
    {
        return \count($this->subgridTracks);
    }

    public function grid(FormattingContextHost $host, Box $owner, array $boxes, float $x, float $y, float $width, float $height, array $style, FontStyle $font, float $verticalChrome, float $gutterBlock = 0.0, ?float $usedContentHeight = null, array $positioned = [], bool $autoWidthAllowed = false, ?ViewportGuess $pastViewport = null): array
    {
        if (!$boxes) {
            return [[], 0.0, null];
        }
        $grid = $this->gridState($owner, FlexGeometry::ordered($boxes), $width, $height, $style, $font, $usedContentHeight, $autoWidthAllowed);
        $this->placeItems($host, $grid, $positioned);
        $this->columnWidths($host, $grid);
        $definiteHeight = $grid->verticalGrid ? ($grid->autoBlock ? null : $width) : FlexGeometry::definiteHeight($this->units, $style, $height, $font, $verticalChrome, $gutterBlock, $usedContentHeight);
        // A grid as tall as its rows is past the viewport as soon as they are
        [$measured, $rowMetrics, $deferHorizontal] = $this->measureItems($host, $grid, $usedContentHeight, null === $definiteHeight && !$grid->verticalGrid && !$grid->verticalWriting ? $pastViewport : null);
        $this->rowHeights($host, $grid, $rowMetrics, $definiteHeight);
        $contentHeight = array_sum($grid->heights) + $grid->rowGap * max(0, $grid->rowCount - 1);
        $children = $this->arrangeItems($host, $grid, $measured, $deferHorizontal, $x, $y, $definiteHeight ?? $contentHeight, $contentHeight);

        return [$children, $grid->verticalGrid ? $grid->columnRoom : ($definiteHeight ?? $contentHeight), $grid->verticalGrid && $grid->autoBlock ? $contentHeight : null];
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
        if (isset($grid->inheritedTracks['columns']) && !isset($style['column-gap']) && !isset($style['gap'])) {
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
        $closedEmptyItems = $emptyItems && !array_any($boxes, static fn (Box $item): bool => isset($item->style['aspect-ratio']) || array_any(['width', 'height', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left'], static fn (string $property): bool => str_contains($item->style[$property] ?? '', '%')) || array_any(['min-width', 'max-width', 'min-height', 'max-height'], static fn (string $property): bool => !\in_array(strtolower(trim($item->style[$property] ?? 'auto')), ['auto', 'none'], true)));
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
    private function placeItems(FormattingContextHost $host, GridState $grid, array $positioned): void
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
        $placed = $grid->placed = GridGeometry::place(GridGeometry::namedStyles(array_column($grid->boxes, 'style'), $areas, $columnLines, $rowLines, $explicitColumns, $explicitRows), $explicitColumns, str_contains($style['grid-auto-flow'] ?? '', 'dense'), str_contains($style['grid-auto-flow'] ?? '', 'column'), $explicitRows, $columnLead, $rowLead, isset($inherited['columns']), isset($inherited['row-span']));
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
     * @param list<array{kind: string, size: float, minimum: float, stretch: bool}> $tracks
     * @param list<array{kind: string, size: float, minimum: float, stretch: bool}> $autoTracks
     *
     * @return list<array{kind: string, size: float, minimum: float, stretch: bool}>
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
     * Sizes the columns from the contributions of the items they hold.
     */
    private function columnWidths(FormattingContextHost $host, GridState $grid): void
    {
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
    }

    /**
     * Lays the items out in their columns, and returns them with the heights they need from their rows.
     *
     * @return array{array<int, Fragment>, list<array{row: int, span: int, height: float}>, bool}
     */
    private function measureItems(FormattingContextHost $host, GridState $grid, ?float $usedContentHeight, ?ViewportGuess $pastViewport = null): array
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
            $justify = $box->style['justify-self'] ?? $style['justify-items'] ?? 'stretch';
            $forced = 'auto' === ($box->style['width'] ?? 'auto') ? (\in_array($justify, ['normal', 'stretch'], true) ? $availableItemWidth : max(0.0, min($areaWidth, $host->inlineOuterWidth($box, $width, $itemFont)) - $margin[1] - $margin[3])) : null;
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
            $alignment = $box->style['align-self'] ?? 'auto';
            $alignment = 'auto' === $alignment ? $style['align-items'] ?? 'normal' : $alignment;
            $measured[$index] = null !== $pastViewport && $margin[0] >= 0.0 && \in_array($alignment, ['normal', 'stretch', 'start', 'self-start', 'flex-start'], true) ? $pastViewport->placeItem($place) : $place();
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
    private function rowHeights(FormattingContextHost $host, GridState $grid, array $rowMetrics, ?float $definiteHeight): void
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
    private function arrangeItems(FormattingContextHost $host, GridState $grid, array $measured, bool $deferHorizontal, float $x, float $y, float $blockRoom, float $contentHeight): array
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
        $columnOffsets = self::trackOffsets($widths, $columnSpaces);
        $rowOffsets = self::trackOffsets($heights, $rowSpaces);
        $children = [];
        foreach ($grid->placed as $index => [$row, $column, $rowSpan, $columnSpan]) {
            $margin = $grid->itemMargins[$index];
            $areaWidth = array_sum(\array_slice($widths, $column, $columnSpan)) + array_sum(\array_slice($columnSpaces, $column + 1, $columnSpan - 1));
            $areaHeight = array_sum(\array_slice($heights, $row, $rowSpan)) + array_sum(\array_slice($rowSpaces, $row + 1, $rowSpan - 1));
            if ($verticalGrid) {
                $box = $boxes[$index];
                $justify = $box->style['justify-self'] ?? $style['justify-items'] ?? 'stretch';
                $align = $box->style['align-self'] ?? $style['align-items'] ?? 'stretch';
                $forcedWidth = null;
                if ('auto' === ($box->style['width'] ?? 'auto')) {
                    $forcedWidth = \in_array($align, ['normal', 'stretch'], true) ? max(0.0, $areaHeight - $margin[1] - $margin[3]) : max(0.0, min($areaHeight, $host->inlineOuterWidth($box, $grid->width, $this->units->font($box->style, $style))) - $margin[1] - $margin[3]);
                }
                $forcedHeight = 'auto' === ($box->style['height'] ?? 'auto') && \in_array($justify, ['normal', 'stretch'], true) ? max(0.0, $areaWidth - $margin[0] - $margin[2]) : null;
                $fragment = $host->place($box, 0.0, 0.0, $areaHeight, $areaWidth, $style, $forcedWidth, [], $forcedHeight, null, 0.0, $grid->percentageEdges[$index] ? $areaWidth : null);
            } else {
                $fragment = $deferHorizontal ? $host->place($boxes[$index], 0.0, 0.0, $areaWidth, $areaHeight, $style, $grid->itemWidths[$index]) : $measured[$index];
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
            $justify = $boxes[$index]->style['justify-self'] ?? $style['justify-items'] ?? 'stretch';
            $align = $boxes[$index]->style['align-self'] ?? $style['align-items'] ?? 'stretch';
            $dx = match ($justify) {
                'center' => ($areaWidth - $fragment->bounds->width - $margin[1] - $margin[3]) / 2,
                'end', 'right', 'flex-end' => $areaWidth - $fragment->bounds->width - $margin[1] - $margin[3],
                default => 0.0,
            };
            $dy = match ($align) {
                'center' => ($areaHeight - $fragment->bounds->height - $margin[0] - $margin[2]) / 2,
                'end', 'flex-end' => $areaHeight - $fragment->bounds->height - $margin[0] - $margin[2],
                default => 0.0,
            };
            if (!$verticalGrid && \in_array($align, ['normal', 'stretch'], true) && 'auto' === ($boxes[$index]->style['height'] ?? 'auto')) {
                $areaItemHeight = max(0.0, $areaHeight - $margin[0] - $margin[2]);
                $fragment = new Fragment($fragment->node, new Rect($fragment->bounds->x, $fragment->bounds->y, $fragment->bounds->width, $areaItemHeight), $fragment->style, $fragment->text, $host->stretchedChildren($boxes[$index], $fragment, $areaItemHeight), $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
            }
            if ($verticalGrid || $grid->inlineReverse) {
                $inlineSize = $verticalGrid ? $fragment->bounds->height + $margin[0] + $margin[2] : $fragment->bounds->width + $margin[1] + $margin[3];
                $blockSize = $verticalGrid ? $fragment->bounds->width + $margin[1] + $margin[3] : $fragment->bounds->height + $margin[0] + $margin[2];
                $inlineOffset = self::gridAlignment($justify, $areaWidth - $inlineSize, $grid->inlineReverse);
                $blockOffset = self::gridAlignment($align, $areaHeight - $blockSize, $grid->blockReverse);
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

    private function gridHeightContribution(FormattingContextHost $host, Box $box, FontStyle $font, float $base, array $edges, bool $ignorePercentage = false): float
    {
        [$padding, $border] = $edges;
        $chrome = $padding[0] + $padding[2] + $border[0] + $border[2];
        $value = $box->style['height'] ?? 'auto';
        $specified = $ignorePercentage && str_contains($value, '%') ? null : $this->units->length($value, $base, $font, 'height', true);
        $size = 0.0;
        if (null !== $specified) {
            $size = $this->units->constrain($specified + (LayoutUnits::includesChrome($box->style, 'height') ? 0.0 : $chrome), $box->style, 'height', $base, $font, $chrome);
        } elseif (!$box->children && null === $box->text && null === $box->image && null === $box->replacedContent) {
            $size = $this->units->constrain(($host->containedSize($box->style, true, $base, $font) ?? 0.0) + $chrome, $box->style, 'height', $base, $font, $chrome);
        }

        return $size;
    }

    /** @return array<int, array{float, float}> */
    private function subgridContributions(FormattingContextHost $host, Box $box, int $span, float $width, array $inherited, int $depth = 0): array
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

    private static function isSubgrid(Box $box, string $tracks): bool
    {
        return \in_array($box->display, ['grid', 'inline-grid'], true) && 'subgrid' === trim($box->style[$tracks] ?? '');
    }

    private static function gridAlignment(string $alignment, float $free, bool $reverse): float
    {
        return match (strtolower($alignment)) {
            'center' => $free / 2,
            'end', 'flex-end' => $free,
            'left' => $reverse ? $free : 0.0,
            'right' => $reverse ? 0.0 : $free,
            default => 0.0,
        };
    }
}
