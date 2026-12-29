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

use Symfony\Component\HtmlRenderer\Css\ColorScheme;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\CurrentColor;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Paint\BorderImageSource;

/**
 * @internal
 */
final class TableLayout
{
    private const MAX_COLLAPSED_POSITIONS = 5000;
    /** The most columns of a table: the cells past them are left out */
    private const MAX_COLUMNS = 1000;
    private const FONT_PROPERTIES = ['font-family' => true, 'font-size' => true, 'font-weight' => true, 'font-style' => true, 'font-variant-caps' => true, 'font-variant-numeric' => true, 'font-variant-position' => true, 'line-height' => true, 'letter-spacing' => true, 'word-spacing' => true, 'direction' => true];

    private \SplObjectStorage $tableStructures;
    private \SplObjectStorage $collapsedTables;
    private \SplObjectStorage $collapsedWidths;
    /** @var list<array{array, array, float, list<array{float, string, string}>}> The last borders resolved, most recent first: cells share their styles */
    private array $lastBorders = [];

    public function __construct(private readonly LayoutUnits $units, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly string $preferredColorScheme, private readonly LayoutBudget $budget, private readonly PlacementMemo $placements = new PlacementMemo())
    {
        $this->reset();
    }

    public function reset(): void
    {
        $this->tableStructures = new \SplObjectStorage();
        $this->collapsedTables = new \SplObjectStorage();
        $this->collapsedWidths = new \SplObjectStorage();
        $this->lastBorders = [];
    }

    /**
     * The used border widths of a box of a table with collapsed borders.
     *
     * @return array{float, float, float, float}|null
     */
    public function collapsedBorders(Box $box): ?array
    {
        return $this->collapsedWidths[$box] ?? null;
    }

    /**
     * The numbers of table structures and of tables with collapsed borders built in this pass.
     *
     * @return array{int, int}
     */
    public function tableCounts(): array
    {
        return [\count($this->tableStructures), \count($this->collapsedTables)];
    }

    /**
     * @param bool                           $definiteHeight Whether the table has a height of its own, against which the cells give the
     *                                                       percentage heights of their children the heights of their rows
     * @param (\Closure(float): ?float)|null $targetHeight   The content height the table takes from its height, its aspect ratio
     *                                                       or its minimum height, given its content width, that its rows grow to fill
     */
    public function table(FormattingContextHostInterface $host, Box $table, float $x, float $y, float $width, float $height, array $style, FontStyle $font, bool $definiteHeight, ?\Closure $targetHeight = null): array
    {
        ['groups' => $groups, 'rows' => $rows, 'cells' => $cells, 'columns' => $columns] = $this->tableStructure($host, $table);
        if (!$rows) {
            return [[], 0.0, 0.0];
        }
        // Like Chrome, rows and their groups in source order keep the reading order of what is in them
        foreach ([...array_filter(array_column($groups, 'box')), ...$rows] as $part) {
            if ('source-order' === ($part->style['reading-flow'] ?? 'normal')) {
                $host->recordReadingFlow($part, $part->children);
            }
        }
        [$gapX, $gapY, $edgeX, $edgeY] = $this->spacing($style, $width, $font);
        if (null === $sized = $this->columnWidths($host, $table, $cells, $columns, max(0.0, $width - 2 * $edgeX), $style, $font, $gapX)) {
            return [[], 0.0, 0.0];
        }
        [$widths, $columns] = $sized;
        $widths = $this->units->distribute($widths, false);
        $tableWidth = array_sum($widths) + $gapX * ($columns - 1);
        $target = null === $targetHeight ? null : $targetHeight($tableWidth + 2 * $edgeX);
        // Like Chrome, a percentage height of a row or a cell is one of the height of the table inside its spacing, and none
        // in a table of an automatic height
        $percentBase = null === $target ? null : $target - 2 * $edgeY;
        $sized = static fn (string $value): bool => !\in_array($value, ['auto', ''], true) && (null !== $percentBase || !str_contains($value, '%'));
        $rowMetrics = $fixed = [];
        foreach ($rows as $rowIndex => $row) {
            $rowMetrics[] = ['row' => $rowIndex, 'span' => 1, 'height' => $sized($row->style['height'] ?? 'auto') ? max(0.0, $this->units->length($row->style['height'], $percentBase ?? 0.0, $font, 'height', true) ?? 0.0) : 0.0];
            if ($sized($row->style['height'] ?? 'auto')) {
                $fixed[$rowIndex] = true;
            }
        }
        $cellWidths = [];
        foreach ($cells as &$cell) {
            $cellWidth = $cellWidths[] = array_sum(\array_slice($widths, $cell['column'], $cell['span'])) + $gapX * ($cell['span'] - 1);
            // Like Chrome, the height of a cell only makes its row taller: its content aligns in the room that leaves.
            // It is placed once, at its content height, so that nested tables are not placed once per height
            $specified = $cell['box']->style['height'] ?? 'auto';
            $sizedCell = $sized($specified);
            if ($sizedCell && 1 === $cell['rowSpan']) {
                $fixed[$cell['row']] = true;
            }
            $copy = static function () use ($host, $cell, $specified): Box {
                $box = $host->copiedBox($cell['box'], $cell['box']->with(array_replace($cell['box']->style, ['margin' => '0'])));

                return \in_array($specified, ['auto', ''], true) ? $box : $host->copiedBox($box, $box->with(array_replace($box->style, ['height' => 'auto'])));
            };
            // Like Chrome, a cell with a height of its own or in a table with one is placed again at the height of its rows,
            // which the percentage heights of its children resolve against: only its placements are kept, the others are
            // placed once per placement of the table
            if (($definiteHeight || $sizedCell) && self::holdsPercentageHeights($cell['box'])) {
                $box = $this->placements->copy($cell['box'], 'cell', $copy);
                $cell['fragment'] = $fragment = $this->placedCell($host, $box, $cellWidth, $height, $style, null);
                $cell['restricted'] = [$box, $cellWidth];
            } else {
                $box = $copy();
                $cell['fragment'] = $fragment = $host->place($box, 0.0, 0.0, $cellWidth, $height, $style, false, $cellWidth);
            }
            $rowHeight = $fragment->bounds->height;
            if ($sizedCell && null !== $length = $this->units->length($specified, $percentBase ?? 0.0, $this->units->font($box->style, $style), 'height', true)) {
                $chrome = $fragment->bounds->height - $fragment->getContentBox()->height;
                // Like Chrome, a percentage height of a cell, and any in quirks mode, holds its padding and its borders whatever
                // its box-sizing
                $rowHeight = max($rowHeight, $host->quirksMode() || str_contains($specified, '%') || 'border-box' === ($box->style['box-sizing'] ?? 'content-box') ? max($length, $chrome) : $length + $chrome);
            }
            $rowMetrics[] = ['row' => $cell['row'], 'span' => $cell['rowSpan'], 'height' => $rowHeight];
        }
        unset($cell);
        // Like Chrome, the cells aligned on the baseline of a row, those spanning rows from it included, put their
        // first lines on one baseline, which can make the row taller
        $rowBaselines = [];
        foreach ($cells as $index => $cell) {
            // Like Chrome, a cell with no vertical-align of its own, like an anonymous cell, is aligned on the baseline
            if (!\in_array($cell['box']->style['vertical-align'] ?? 'baseline', ['top', 'middle', 'bottom'], true)) {
                $fragment = $cell['fragment'];
                $cellFont = $this->units->font($cell['box']->style, $style);
                $cells[$index]['baseline'] = $this->lineBreakBaseline($cell['box'], $fragment, $cellFont, $this->collapsedWidths[$cell['box']] ?? null) ?? LineMetrics::firstBaselineOffset($fragment) ?? $fragment->bounds->height - $this->units->edges($fragment->style, 'padding', $cellWidths[$index], $cellFont)[2] - $this->units->borders($fragment->style, $cellWidths[$index], $cellFont)[2];
                $rowBaselines[$cell['row']] = max($rowBaselines[$cell['row']] ?? 0.0, $cells[$index]['baseline']);
            }
        }
        foreach ($cells as $cell) {
            // Like Chrome, a cell over several rows sets the baseline of the first one, but moving it down to that
            // baseline makes no row taller
            if (isset($cell['baseline']) && 1 === $cell['rowSpan']) {
                $rowMetrics[] = ['row' => $cell['row'], 'span' => $cell['rowSpan'], 'height' => $rowBaselines[$cell['row']] - $cell['baseline'] + $cell['fragment']->bounds->height];
            }
        }
        $heights = TableGeometry::rows($rowMetrics, \count($rows), $gapY, $fixed);
        if (null !== $target) {
            $heights = TableGeometry::grow($heights, \array_map(static fn (array $group): int => \count($group['rows']), $groups), $fixed, $target - 2 * $edgeY - array_sum($heights) - $gapY * max(0, \count($rows) - 1));
        }
        $heights = $this->units->distribute($heights, true);
        [$collapsed, $rowY, $offset] = self::rowOffsets($groups, $heights, $gapY);
        $x += $edgeX;
        $y += $edgeY;
        $rowChildren = array_fill(0, \count($rows), []);
        $columnBackgrounds = [];
        $columnBoxes = $this->tableColumnBoxes($table);
        foreach ($cells as $cell) {
            $fragment = $cell['fragment'];
            $cellX = array_sum(\array_slice($widths, 0, $cell['column'])) + $gapX * $cell['column'];
            $spanVisible = \count(array_filter(\array_slice($collapsed, $cell['row'], $cell['rowSpan']), static fn (bool $hidden): bool => !$hidden));
            $cellHeight = $collapsed[$cell['row']] ? 0.0 : array_sum(\array_slice($heights, $cell['row'], $cell['rowSpan'])) + $gapY * max(0, $spanVisible - 1);
            $contentHeight = $fragment->bounds->height;
            if (isset($cell['restricted']) && $cellHeight > $contentHeight) {
                $fragment = $this->placedCell($host, $cell['restricted'][0], $cell['restricted'][1], $height, $style, $cellHeight);
                $contentHeight = (float) $fragment->style['-renderer-cell-content-height'];
            }
            $fragment = $host->translate($fragment, $x + $cellX, $y + $rowY[$cell['row']]);
            // Like Chrome, a cell has the backgrounds of the column it starts in, and of its group, over all its width
            foreach ($columnBoxes[$cell['column']] ?? [] as $part) {
                if (!$collapsed[$cell['row']] && 'transparent' !== ($background = $part->style['background-color'] ?? 'transparent')) {
                    $columnBackgrounds[] = new Fragment(null, new Rect($fragment->bounds->x, $fragment->bounds->y, $fragment->bounds->width, $cellHeight), ['background-color' => $background, 'color' => $part->style['color'] ?? $style['color'] ?? 'black']);
                }
            }
            $extra = max(0.0, $cellHeight - $contentHeight);
            $align = $cell['box']->style['vertical-align'] ?? 'baseline';
            $shift = match ($align) {
                'top' => 0.0,
                'bottom' => $extra,
                'middle' => $extra / 2,
                default => $rowBaselines[$cell['row']] - $cell['baseline'],
            };
            $rowChildren[$cell['row']][] = $this->cellFragment($host, $cell['box'], $fragment, $cellHeight, $shift, $collapsed[$cell['row']], $style);
        }
        $rowFragments = [];
        foreach ($rows as $index => $row) {
            $rowFragments[] = $this->partFragment($row, new Rect($x, $y + $rowY[$index], $tableWidth, $heights[$index]), $rowChildren[$index], $style, $collapsed[$index]);
        }
        $children = $columnBackgrounds;
        $index = 0;
        foreach ($groups as $group) {
            $count = \count($group['rows']);
            $fragments = \array_slice($rowFragments, $index, $count);
            if (null === $group['box']) {
                array_push($children, ...$fragments);
            } elseif ($fragments) {
                $children[] = $this->partFragment(
                    $group['box'],
                    new Rect(
                        $x,
                        $y + $rowY[$index],
                        $tableWidth,
                        array_sum(\array_slice($heights, $index, $count)) + $gapY * max(0, \count(array_filter(\array_slice($collapsed, $index, $count), static fn (bool $hidden): bool => !$hidden)) - 1),
                    ),
                    $fragments,
                    $style,
                );
            }
            $index += $count;
        }

        $source = $host->boxOrigin($table);
        if (isset($this->collapsedTables[$source])) {
            array_push($children, ...$this->collapsedSegments($this->collapsedTables[$source], $widths, $heights, $x, $y));
        }

        return [$children, $offset + 2 * $edgeY, $tableWidth + 2 * $edgeX];
    }

    /**
     * A cell placed at the origin, at its content height or at the height of its rows: once per pass for each size, so that
     * the tables nested in it, placed again at each height their own cells take, do not place their cells again.
     *
     * @param array<string, string> $style The style of the table
     */
    private function placedCell(FormattingContextHostInterface $host, Box $box, float $width, float $availableHeight, array $style, ?float $height): Fragment
    {
        $key = 'cell '.$width.' '.$height.($this->placements->availableHeightFree($box) ? '' : ' '.$availableHeight);

        return $this->placements->placement($box, $key, false, static fn (): Fragment => $host->place($box, 0.0, 0.0, $width, $availableHeight, $style, false, $width, [], $height));
    }

    /**
     * A placed cell at the height of its rows, its content moved down by its vertical alignment.
     */
    private function cellFragment(FormattingContextHostInterface $host, Box $cell, Fragment $fragment, float $height, float $shift, bool $collapsed, array $tableStyle): Fragment
    {
        $cellStyle = $fragment->style;
        $backgrounds = $fragment->backgrounds;
        // empty-cells: hide, in a separate table: a cell without content keeps its room and draws no border nor background
        if ('hide' === ($cell->style['empty-cells'] ?? 'show') && 'collapse' !== ($tableStyle['border-collapse'] ?? 'separate') && self::isEmptyTableCell($cell)) {
            $cellStyle = array_replace($cellStyle, ['background-color' => 'transparent', 'background-image' => 'none', 'border-top-style' => 'none', 'border-right-style' => 'none', 'border-bottom-style' => 'none', 'border-left-style' => 'none']);
            unset($cellStyle['background'], $cellStyle['border-style']);
            $backgrounds = [];
        }

        return new Fragment(
            $fragment->node,
            new Rect($fragment->bounds->x, $fragment->bounds->y, $fragment->bounds->width, $height),
            $cellStyle,
            null,
            \array_map(static fn (Fragment $child): Fragment => $host->translate(
                $child,
                0.0,
                $shift,
            ), $fragment->children),
            $fragment->image,
            $fragment->transform,
            $backgrounds,
            $fragment->run,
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
            $collapsed ? new Rect(0.0, 0.0, 0.0, 0.0) : $fragment->clip,
            $fragment->mask,
            $fragment->paintOrder,
        );
    }

    /**
     * The fragment of a row or row group, which a collapsed row clips away.
     *
     * @param list<Fragment> $children
     */
    private function partFragment(Box $part, Rect $bounds, array $children, array $tableStyle, bool $collapsed = false): Fragment
    {
        return new Fragment(
            $part->node,
            $bounds,
            $this->tablePartStyle($part, $tableStyle),
            null,
            $children,
            null,
            null,
            [],
            null,
            $part->pseudoElement,
            $part->topLayer,
            null,
            null === $part->borderImage ? null : new BorderImageSource($part->borderImage),
            $part->anchor,
            null,
            null,
            null,
            null,
            null,
            $collapsed ? new Rect(0.0, 0.0, 0.0, 0.0) : null,
        );
    }

    /**
     * The width of the columns of a table when its content decides it, as for floats and other shrink-to-fit boxes: their
     * preferred widths, or the narrowest they can be, with the spacing between them and around them. Null when a fixed
     * layout sizes the columns from the table's width, or when the table has no cells.
     *
     * @param array<string, string> $style
     */
    public function intrinsicWidth(FormattingContextHostInterface $host, Box $table, array $style, FontStyle $font, bool $minimum): ?float
    {
        if ('fixed' === ($style['table-layout'] ?? 'auto')) {
            return null;
        }
        // The cells hold the halves of the borders they win, as in layout
        if ('collapse' === ($style['border-collapse'] ?? 'separate')) {
            $this->collapsedTable($host, $table, $style, $this->units->viewportWidth, $font);
        }
        ['cells' => $cells, 'columns' => $columns] = $this->tableStructure($host, $table);
        [$gapX, , $edgeX] = $this->spacing($style, $this->units->viewportWidth, $font);
        if (!$cells || null === $sized = $this->columnWidths($host, $table, $cells, $columns, $this->units->viewportWidth, $style, $font, $gapX, $minimum ? 0.0 : \PHP_FLOAT_MAX)) {
            return null;
        }

        return array_sum($sized[0]) + $gapX * max(0, $sized[1] - 1) + 2 * $edgeX;
    }

    /**
     * The horizontal and vertical border spacing, none in the collapsing border model, between the cells and then between
     * the outer cells and the table's edges, which layout metrics may narrow (border-spacing-edge).
     *
     * @param array<string, string> $style
     *
     * @return array{float, float, float, float}
     */
    private function spacing(array $style, float $width, FontStyle $font): array
    {
        if ('collapse' === ($style['border-collapse'] ?? 'separate')) {
            return [0.0, 0.0, 0.0, 0.0];
        }
        $spacing = preg_split('/\s+/', trim($style['border-spacing'] ?? '0')) ?: ['0'];
        $gapX = max(0.0, $this->units->length($spacing[0], $width, $font, 'border-spacing') ?? 0.0);
        $gapY = max(0.0, $this->units->length($spacing[1] ?? $spacing[0], $width, $font, 'border-spacing', true) ?? 0.0);

        return [$gapX, $gapY, $this->layoutMetrics?->constrainLength($gapX, 'border-spacing-edge', false, $font) ?? $gapX, $this->layoutMetrics?->constrainLength($gapY, 'border-spacing-edge', true, $font) ?? $gapY];
    }

    /**
     * Measures the cells, keeping their widths in $cells, and sizes the columns from them, unless the table has none.
     *
     * @param list<array{box: Box, column: int, span: int, row: int, rowSpan: int, width?: float, minimum?: float}> $cells
     * @param array<string, string>                                                                                 $style
     *
     * @return array{list<float>, int}|null The column widths and count
     */
    private function columnWidths(FormattingContextHostInterface $host, Box $table, array &$cells, int $columns, float $width, array $style, FontStyle $font, float $gapX, ?float $budget = null): ?array
    {
        // Measuring a table's content neither stretches nor narrows its columns to a width
        $stretch = null === $budget && 'auto' !== ($table->style['width'] ?? 'auto');
        $budget ??= $width;
        $columnWidths = $this->tableColumnWidths($table, $width);
        $fixed = 'fixed' === ($style['table-layout'] ?? 'auto') && null !== $this->units->length($style['width'] ?? 'auto', $width, $font, 'width');
        $specified = [];
        $given = [];
        foreach ($columnWidths as $column => $size) {
            if (null !== $size) {
                $specified[$column] = true;
                $given[$column] = max(0.0, $size);
            }
        }
        $columns = max($columns, \count($columnWidths));
        $constraints = [];
        foreach ($cells as &$entry) {
            $cell = $entry['box'];
            $column = $entry['column'];
            $span = $entry['span'];
            $rowIndex = $entry['row'];
            $cellFont = $this->units->font($cell->style, $style);
            $padding = $host->padding($cell, $cell->style, $width, $cellFont);
            $borders = $this->collapsedWidths[$cell] ?? $this->units->borders($cell->style, $width, $cellFont);
            $decoration = $padding[1] + $padding[3] + $borders[1] + $borders[3];
            $declared = $this->units->length($cell->style['width'] ?? 'auto', $width, $cellFont, 'width');
            $percent = null !== $declared && str_ends_with(trim($cell->style['width'] ?? ''), '%');
            if (null !== $declared && (!$percent || $fixed)) {
                for ($i = $column; $i < $column + $span; ++$i) {
                    $specified[$i] = true;
                }
                if ($fixed && 0 === $rowIndex) {
                    $open = array_values(array_filter(range($column, $column + $span - 1), static fn (int $at): bool => !isset($given[$at])));
                    $left = $declared + $decoration - $gapX * ($span - 1) - array_sum(array_intersect_key($given, array_flip(range($column, $column + $span - 1))));
                    foreach ($open as $at) {
                        $given[$at] = max(0.0, $left / \count($open));
                    }
                }
            }
            $entry['minimum'] = $fixed ? 0.0 : $host->minimumWidth($cell, $cellFont) + $decoration;
            // Like Chrome, a cell of fixed width prefers that width, or its minimum; a percentage resolves against the width
            // of the columns, not against the containing block
            $natural = $fixed ? 0.0 : (null !== $declared && !$percent ? max($entry['minimum'], $declared + $decoration) : $host->intrinsicWidth($cell, $cellFont) + $decoration);
            $entry['width'] = $natural;
            $constraints[] = ['column' => $column, 'span' => $span, 'width' => $natural, 'minimum' => $entry['minimum'], 'fixed' => null !== $declared && !$percent] + ($percent && !$fixed ? ['percent' => $this->units->length($cell->style['width'], 100.0, $cellFont, 'width', false, false) ?? 0.0] : []);
        }
        unset($entry);
        if (0 === $columns) {
            return null;
        }
        if ($fixed) {
            $widths = TableGeometry::fixedColumns($columns, max(0.0, $budget - $gapX * ($columns - 1)), $given);
        } else {
            foreach ($given as $column => $size) {
                $constraints[] = ['column' => $column, 'span' => 1, 'width' => $size, 'minimum' => 0.0, 'fixed' => true];
            }
            $widths = TableGeometry::columns($constraints, $columns, $budget, $gapX, $stretch, $specified, $this->units->sharesLayoutUnits());
        }

        return [$widths, $columns];
    }

    /**
     * @param list<float> $heights The row heights, set to zero for collapsed rows
     *
     * @return array{list<bool>, list<float>, float} Whether each row is collapsed, the offset of each row, and the height of them all
     */
    private static function rowOffsets(array $groups, array &$heights, float $gapY): array
    {
        $collapsed = [];
        foreach ($groups as $group) {
            $groupCollapsed = 'collapse' === ($group['box']?->style['visibility'] ?? 'visible');
            foreach ($group['rows'] as $row) {
                $collapsed[] = $groupCollapsed || 'collapse' === ($row->style['visibility'] ?? 'visible');
            }
        }
        $rowY = [];
        $offset = 0.0;
        $visibleRows = 0;
        foreach ($heights as $index => $rowHeight) {
            if (!$collapsed[$index] && $visibleRows++) {
                $offset += $gapY;
            }
            $rowY[$index] = $offset;
            if ($collapsed[$index]) {
                $heights[$index] = 0.0;
            } else {
                $offset += $rowHeight;
            }
        }

        return [$collapsed, $rowY, $offset];
    }

    public function collapsedTable(FormattingContextHostInterface $host, Box $table, array $style, float $width, FontStyle $font): array
    {
        $source = $host->boxOrigin($table);
        if (isset($this->collapsedTables[$source])) {
            $model = $this->collapsedTables[$source];
            // Another box of the table, like the grid of a table with captions laid out again at its minimum width, has its own
            // anonymous rows and cells: they keep the borders of those at their places
            if ($model['table'] !== $table && !isset($this->tableStructures[$table])) {
                $structure = $this->tableStructures[$table] = $this->tableStructure($host, $table);
                foreach ($structure['cells'] as $index => $cell) {
                    $this->collapsedWidths[$cell['box']] ??= $this->collapsedWidths[$model['cells'][$index] ?? $cell['box']] ?? [0.0, 0.0, 0.0, 0.0];
                }
                foreach ($structure['groups'] as $group) {
                    foreach (null === $group['box'] ? $group['rows'] : [$group['box'], ...$group['rows']] as $part) {
                        $this->collapsedWidths[$part] ??= [0.0, 0.0, 0.0, 0.0];
                    }
                }
            }

            return $model;
        }
        $structure = $this->tableStructure($host, $table);
        $columns = max($structure['columns'], \count($this->tableColumnWidths($table, $width)));
        $rows = \count($structure['rows']);
        if ($rows * $columns > self::MAX_COLLAPSED_POSITIONS) {
            throw new LengthException('A collapsed table exceeds the border grid position limit.');
        }
        $this->tableStructures[$table] = $structure;
        $owners = $bounds = $sides = [];
        $candidates = new \SplObjectStorage();
        $register = fn (Box $box, int $origin, int $row, int $column) => $candidates[$box] = $this->borderCandidates($box, $origin, $row, $column, $width, $style);
        $register($table, 0, 0, 0);
        $groupAt = [];
        $at = 0;
        foreach ($structure['groups'] as $group) {
            $count = \count($group['rows']);
            if (null !== $group['box']) {
                $register($group['box'], 3, $at, 0);
                $this->collapsedWidths[$group['box']] = [0.0, 0.0, 0.0, 0.0];
            }
            foreach ($group['rows'] as $offset => $row) {
                $register($row, 4, $at + $offset, 0);
                $this->collapsedWidths[$row] = [0.0, 0.0, 0.0, 0.0];
                $groupAt[$at + $offset] = [$group['box'], $at, $at + $count];
            }
            $at += $count;
        }
        foreach ($structure['cells'] as $index => $cell) {
            $register($cell['box'], 5, $cell['row'], $cell['column']);
            $bounds[] = [$cell['row'], $cell['column'], $cell['rowSpan'], $cell['span']];
            [$top, $right, $bottom, $left] = $candidates[$cell['box']];
            $sides[] = [$top['width'] > 0, $right['width'] > 0, $bottom['width'] > 0, $left['width'] > 0];
            for ($row = $cell['row']; $row < $cell['row'] + $cell['rowSpan']; ++$row) {
                for ($column = $cell['column']; $column < $cell['column'] + $cell['span']; ++$column) {
                    $owners[$row][$column] = $index;
                }
            }
        }
        $columnAt = $this->columnParts($table, $columns, $register);
        $grid = new CollapsedBorderGrid($owners, $bounds, $sides, array_fill(0, $rows, [false, false, false, false]), [false, false, false, false], $columns);
        $edge = static fn (Box $box, int $side): array => $candidates[$box][$side];
        $cellEdge = static function (?int $row, int $column, int $side) use ($owners, $structure, $edge): array {
            if (null === $row || !isset($owners[$row][$column])) {
                return [];
            }
            $cell = $structure['cells'][$owners[$row][$column]];
            $onSide = match ($side) {
                0 => $row === $cell['row'],
                1 => $cell['column'] + $cell['span'] === $column + 1,
                2 => $cell['row'] + $cell['rowSpan'] === $row + 1,
                default => $column === $cell['column'],
            };

            return $onSide ? [$edge($cell['box'], $side)] : [];
        };
        $rtl = 'rtl' === ($style['direction'] ?? 'ltr');
        $horizontal = $this->horizontalWinners($grid, $structure, $groupAt, $columnAt, $table, $edge, $cellEdge, $rows, $columns, $rtl);
        $vertical = $this->verticalWinners($grid, $structure, $groupAt, $columnAt, $table, $edge, $cellEdge, $rows, $columns, $rtl);
        $this->recordCollapsedWidths($source, $structure['cells'], $horizontal, $vertical, $rows, $columns);

        return $this->collapsedTables[$source] = ['horizontal' => $horizontal, 'vertical' => $vertical, 'table' => $table, 'cells' => array_column($structure['cells'], 'box')];
    }

    /**
     * The winning border of each horizontal boundary of a collapsed table's grid, by row and column.
     *
     * @param array{groups: list<array{box: Box|null, rows: list<Box>}>, rows: list<Box>, cells: list<array{box: Box, column: int, span: int, row: int, rowSpan: int}>, columns: int} $structure
     * @param array<int, array{?Box, int, int}>                                                                                                                                       $groupAt
     * @param array<int, array{Box, int, int, ?Box, int, int}>                                                                                                                        $columnAt
     * @param \Closure(Box, int): array<string, mixed>                                                                                                                                $edge
     * @param \Closure(?int, int, int): list<array<string, mixed>>                                                                                                                    $cellEdge
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function horizontalWinners(CollapsedBorderGrid $grid, array $structure, array $groupAt, array $columnAt, Box $table, \Closure $edge, \Closure $cellEdge, int $rows, int $columns, bool $rtl): array
    {
        $winners = [];
        for ($row = 0; $row <= $rows; ++$row) {
            for ($column = 0; $column < $columns; ++$column) {
                $above = $row > 0 ? $row - 1 : null;
                $below = $row < $rows ? $row : null;
                if (!$grid->horizontalBoundary($above, $below, $column)) {
                    continue;
                }
                $pool = [...$cellEdge($above, $column, 2), ...$cellEdge($below, $column, 0)];
                foreach ([[$above, 2], [$below, 0]] as [$index, $side]) {
                    if (null !== $index) {
                        $pool[] = $edge($structure['rows'][$index], $side);
                        [$group, $start, $end] = $groupAt[$index];
                        if (null !== $group && (0 === $side ? $row === $start : $row === $end)) {
                            $pool[] = $edge($group, $side);
                        }
                    }
                }
                if (0 === $row || $rows === $row) {
                    $side = 0 === $row ? 0 : 2;
                    $pool[] = $edge($table, $side);
                    if (isset($columnAt[$column])) {
                        $pool[] = $edge($columnAt[$column][0], $side);
                        if (null !== $columnAt[$column][3]) {
                            $pool[] = $edge($columnAt[$column][3], $side);
                        }
                    }
                }
                if (null !== $winner = CollapsedBorderGrid::winner($pool, $rtl)) {
                    $winner['halves'] = CollapsedBorderGrid::halves($winner['width'], true, $this->layoutMetrics);
                    $winners[$row][$column] = $winner;
                }
            }
        }

        return $winners;
    }

    /**
     * The winning border of each vertical boundary of a collapsed table's grid, by row and column.
     *
     * @param array{groups: list<array{box: Box|null, rows: list<Box>}>, rows: list<Box>, cells: list<array{box: Box, column: int, span: int, row: int, rowSpan: int}>, columns: int} $structure
     * @param array<int, array{?Box, int, int}>                                                                                                                                       $groupAt
     * @param array<int, array{Box, int, int, ?Box, int, int}>                                                                                                                        $columnAt
     * @param \Closure(Box, int): array<string, mixed>                                                                                                                                $edge
     * @param \Closure(?int, int, int): list<array<string, mixed>>                                                                                                                    $cellEdge
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function verticalWinners(CollapsedBorderGrid $grid, array $structure, array $groupAt, array $columnAt, Box $table, \Closure $edge, \Closure $cellEdge, int $rows, int $columns, bool $rtl): array
    {
        $winners = [];
        for ($row = 0; $row < $rows; ++$row) {
            for ($column = 0; $column <= $columns; ++$column) {
                if (!$grid->verticalBoundary($row, $column)) {
                    continue;
                }
                $pool = [...$cellEdge($row, $column - 1, 1), ...$cellEdge($row, $column, 3)];
                foreach ([[$column - 1, 1], [$column, 3]] as [$index, $side]) {
                    if (isset($columnAt[$index])) {
                        [$col, $start, $end, $group, $groupStart, $groupEnd] = $columnAt[$index];
                        if (1 === $side ? $column === $end : $column === $start) {
                            $pool[] = $edge($col, $side);
                        }
                        if (null !== $group && (1 === $side ? $column === $groupEnd : $column === $groupStart)) {
                            $pool[] = $edge($group, $side);
                        }
                    }
                }
                if (0 === $column || $columns === $column) {
                    $side = 0 === $column ? 3 : 1;
                    $pool[] = $edge($table, $side);
                    $pool[] = $edge($structure['rows'][$row], $side);
                    if (null !== $groupAt[$row][0]) {
                        $pool[] = $edge($groupAt[$row][0], $side);
                    }
                }
                if (null !== $winner = CollapsedBorderGrid::winner($pool, $rtl)) {
                    $winner['halves'] = CollapsedBorderGrid::halves($winner['width'], false, $this->layoutMetrics);
                    $winners[$row][$column] = $winner;
                }
            }
        }

        return $winners;
    }

    /**
     * The four borders a table part proposes for the collapsed border grid, with where it stands to break ties.
     *
     * @param array<string, string> $style
     *
     * @return list<array{width: float, style: string, color: string, origin: int, row: int, column: int}>
     */
    private function borderCandidates(Box $box, int $origin, int $row, int $column, float $width, array $style): array
    {
        $cellStyle = $box->style;
        $sides = null;
        foreach ($this->lastBorders as [$lastStyle, $lastParent, $lastWidth, $lastSides]) {
            if ($width === $lastWidth && $cellStyle === $lastStyle && $style === $lastParent) {
                $sides = $lastSides;
                break;
            }
        }
        if (null === $sides) {
            $font = $this->units->font($cellStyle, $style);
            $widths = $this->units->borders($cellStyle, $width, $font);
            $scheme = ColorScheme::used($cellStyle['color-scheme'] ?? 'normal', $this->preferredColorScheme);
            $sides = [];
            foreach (['top', 'right', 'bottom', 'left'] as $side => $name) {
                $color = CurrentColor::replace($cellStyle['border-'.$name.'-color'] ?? $cellStyle['border-color'] ?? 'currentcolor', $cellStyle['color'] ?? $style['color'] ?? 'black');
                $resolved = ColorValue::parse($color, $scheme, fn (string $value) => $this->units->colorAlias($value, $scheme));
                $sides[] = [$widths[$side], $cellStyle['border-'.$name.'-style'] ?? $cellStyle['border-style'] ?? 'solid', \is_array($resolved) ? ColorValue::stringify($resolved) : 'black'];
            }
            array_unshift($this->lastBorders, [$cellStyle, $style, $width, $sides]);
            if (\count($this->lastBorders) > 8) {
                array_pop($this->lastBorders);
            }
        }
        $edges = [];
        foreach ($sides as [$sideWidth, $sideStyle, $color]) {
            $edges[] = ['width' => $sideWidth, 'style' => $sideStyle, 'color' => $color, 'origin' => $origin, 'row' => $row, 'column' => $column];
        }

        return $edges;
    }

    /**
     * Registers the columns and column groups of a collapsed table, and finds which covers each column.
     *
     * @param \Closure(Box, int, int, int): mixed $register
     *
     * @return array<int, array{Box, int, int, ?Box, int, int}> The column, its first and end columns, then the same for its group
     */
    private function columnParts(Box $table, int $columns, \Closure $register): array
    {
        $columnAt = [];
        $at = 0;
        foreach ($table->children as $columnGroup) {
            if (!\in_array($columnGroup->display, ['table-column', 'table-column-group'], true)) {
                continue;
            }
            $children = 'table-column-group' === $columnGroup->display ? array_filter($columnGroup->children, static fn (Box $box): bool => 'table-column' === $box->display) : [];
            $first = $at;
            foreach ($children ?: [$columnGroup] as $column) {
                $span = min(1000, max(1, self::tableSpan($column, 'span')));
                $register($column, 'table-column' === $column->display ? 2 : 1, 0, $at);
                for ($offset = 0; $offset < $span && $at + $offset < $columns; ++$offset) {
                    $columnAt[$at + $offset] = [$column, $at, min($columns, $at + $span), null, 0, 0];
                }
                $at += $span;
            }
            if ($children) {
                $register($columnGroup, 1, 0, $first);
                for ($column = $first; $column < min($at, $columns); ++$column) {
                    $columnAt[$column][3] = $columnGroup;
                    $columnAt[$column][4] = $first;
                    $columnAt[$column][5] = min($at, $columns);
                }
            }
        }

        return $columnAt;
    }

    /**
     * Keeps the half of each winning border that falls inside each cell, and outside the table, as their used border widths.
     */
    private function recordCollapsedWidths(Box $source, array $cells, array $horizontal, array $vertical, int $rows, int $columns): void
    {
        foreach ($cells as $cell) {
            $used = [0.0, 0.0, 0.0, 0.0];
            for ($column = $cell['column']; $column < $cell['column'] + $cell['span']; ++$column) {
                $used[0] = max($used[0], $horizontal[$cell['row']][$column]['halves'][1] ?? 0.0);
                $used[2] = max($used[2], $horizontal[$cell['row'] + $cell['rowSpan']][$column]['halves'][0] ?? 0.0);
            }
            for ($row = $cell['row']; $row < $cell['row'] + $cell['rowSpan']; ++$row) {
                $used[3] = max($used[3], $vertical[$row][$cell['column']]['halves'][1] ?? 0.0);
                $used[1] = max($used[1], $vertical[$row][$cell['column'] + $cell['span']]['halves'][0] ?? 0.0);
            }
            $this->collapsedWidths[$cell['box']] = $used;
        }
        $outer = [0.0, 0.0, 0.0, 0.0];
        foreach ($horizontal[0] ?? [] as $border) {
            $outer[0] = max($outer[0], $border['halves'][0]);
        }
        foreach ($horizontal[$rows] ?? [] as $border) {
            $outer[2] = max($outer[2], $border['halves'][1]);
        }
        $outer[3] = $vertical[0][0]['halves'][0] ?? 0.0;
        $outer[1] = $vertical[0][$columns]['halves'][1] ?? 0.0;
        $this->collapsedWidths[$source] = $outer;
    }

    private function tableChildren(FormattingContextHostInterface $host, array $children): array
    {
        $out = $row = $cell = [];
        $flushCell = static function (array &$row, array &$cell): void {
            if ($cell) {
                $row[] = new Box(null, 'table-cell', [], $cell);
                $cell = [];
            }
        };
        $flushRow = static function (array &$out, array &$row, array &$cell) use ($flushCell): void {
            $flushCell($row, $cell);
            if ($row) {
                $out[] = new Box(null, 'table-row', [], $row);
                $row = [];
            }
        };
        foreach ($children as $child) {
            if ('none' === $child->display || LayoutEngine::marginWhitespace($child) || null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style)) {
                continue;
            }
            if (\in_array($child->display, ['table-row', 'table-row-group', 'table-header-group', 'table-footer-group', 'table-caption', 'table-column', 'table-column-group'], true)) {
                $flushRow($out, $row, $cell);
                $out[] = $child;
            } elseif ('table-cell' === $child->display) {
                $flushCell($row, $cell);
                $row[] = $child;
            } else {
                $cell[] = $child;
            }
        }
        $flushRow($out, $row, $cell);

        return $out;
    }

    /** @return list<float|null> */
    private function tableColumnWidths(Box $table, float $width): array
    {
        $widths = [];
        foreach ($table->children as $child) {
            if (!\in_array($child->display, ['table-column', 'table-column-group'], true)) {
                continue;
            }
            $columns = 'table-column-group' === $child->display ? array_filter($child->children, static fn (Box $column): bool => 'table-column' === $column->display) : [];
            foreach ($columns ?: [$child] as $column) {
                $span = min(1000, max(1, self::tableSpan($column, 'span')));
                $size = $this->units->length($column->style['width'] ?? 'auto', $width, $this->units->font($column->style, $table->style), 'width');
                array_push($widths, ...array_fill(0, min($span, 1000 - \count($widths)), $size));
            }
        }

        return $widths;
    }

    /** @return array<int, list<Box>> The column of each index, after its group when it has one */
    private function tableColumnBoxes(Box $table): array
    {
        $boxes = [];
        foreach ($table->children as $child) {
            if (!\in_array($child->display, ['table-column', 'table-column-group'], true)) {
                continue;
            }
            $columns = 'table-column-group' === $child->display ? array_filter($child->children, static fn (Box $column): bool => 'table-column' === $column->display) : [];
            foreach ($columns ?: [$child] as $column) {
                $parts = $columns ? [$child, $column] : [$column];
                $boxes = [...$boxes, ...array_fill(0, min(max(1, self::tableSpan($column, 'span')), 1000 - \count($boxes)), $parts)];
            }
        }

        return $boxes;
    }

    /** @return list<Fragment> */
    private function collapsedSegments(array $model, array $widths, array $heights, float $x, float $y): array
    {
        $columns = [0.0];
        foreach ($widths as $width) {
            $columns[] = $columns[array_key_last($columns)] + $width;
        }
        $rows = [0.0];
        foreach ($heights as $height) {
            $rows[] = $rows[array_key_last($rows)] + $height;
        }
        $joins = static fn (int $row, int $column): string => implode('', [($model['vertical'][$row - 1][$column]['width'] ?? 0) > 0 ? '1' : '0', ($model['horizontal'][$row][$column]['width'] ?? 0) > 0 ? '1' : '0', ($model['vertical'][$row][$column]['width'] ?? 0) > 0 ? '1' : '0', ($model['horizontal'][$row][$column - 1]['width'] ?? 0) > 0 ? '1' : '0']);
        $offset = static function (?array $first, ?array $second = null): float {
            $border = ($first['width'] ?? 0) >= ($second['width'] ?? 0) ? $first : $second;

            return null === $border ? 0.0 : ($border['halves'][1] - $border['halves'][0]) / 2;
        };
        $segments = [];
        foreach (['horizontal', 'vertical'] as $axis) {
            foreach ($model[$axis] as $row => $line) {
                foreach ($line as $column => $border) {
                    if ($border['width'] <= 0) {
                        continue;
                    }
                    $horizontal = 'horizontal' === $axis;
                    if ($horizontal) {
                        $start = $columns[$column] + $offset($model['vertical'][$row - 1][$column] ?? null, $model['vertical'][$row][$column] ?? null);
                        $end = $columns[$column + 1] + $offset($model['vertical'][$row - 1][$column + 1] ?? null, $model['vertical'][$row][$column + 1] ?? null);
                        $bounds = new Rect($x + $start, $y + $rows[$row] + $offset($border), max(0.0, $end - $start), 0.0);
                    } else {
                        $start = $rows[$row] + $offset($model['horizontal'][$row][$column - 1] ?? null, $model['horizontal'][$row][$column] ?? null);
                        $end = $rows[$row + 1] + $offset($model['horizontal'][$row + 1][$column - 1] ?? null, $model['horizontal'][$row + 1][$column] ?? null);
                        $bounds = new Rect($x + $columns[$column] + $offset($border), $y + $start, 0.0, max(0.0, $end - $start));
                    }
                    // A line height measures no font for it when it is positioned
                    $segments[] = new Fragment(null, $bounds, ['line-height' => '0', 'color' => $border['color'], 'border-style' => match ($border['style']) {
                        'inset' => 'ridge', 'outset' => 'groove', default => $border['style'],
                    }, '-renderer-line-width' => (string) $border['width'], '-renderer-line-axis' => $horizontal ? 'x' : 'y', '-renderer-line-start' => $joins($row, $column), '-renderer-line-end' => $joins($row + ($horizontal ? 0 : 1), $column + ($horizontal ? 1 : 0))], null, [], null, null, [], null, 'table-border');
                }
            }
        }

        return $segments;
    }

    private function tablePartStyle(Box $box, array $tableStyle): array
    {
        // An anonymous row has the font of its table
        if (null === $box->node && [] === $box->style) {
            return array_intersect_key($tableStyle, self::FONT_PROPERTIES);
        }
        if (!isset($this->collapsedWidths[$box])) {
            return $box->style;
        }
        $style = $box->style;
        $style['-renderer-collapsed-border'] = '1';
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $style['border-'.$side.'-width'] = '0px';
        }

        return $style;
    }

    /** @return array{groups: list<array{box: Box|null, rows: list<Box>}>, rows: list<Box>, cells: list<array{box: Box, column: int, span: int, row: int, rowSpan: int}>, columns: int} */
    private function tableStructure(FormattingContextHostInterface $host, Box $table): array
    {
        if (isset($this->tableStructures[$table])) {
            return $this->tableStructures[$table];
        }
        $groups = [];
        foreach ($this->tableChildren($host, $table->children) as $child) {
            if ('none' === $child->display) {
                continue;
            }
            $tag = $child->node instanceof \Dom\Element ? strtolower($child->node->localName) : '';
            if ('table-row' === $child->display || 'tr' === $tag) {
                $last = array_key_last($groups);
                if (null === $last || null !== $groups[$last]['box']) {
                    $groups[] = ['box' => null, 'rows' => []];
                    $last = array_key_last($groups);
                }
                $groups[$last]['rows'][] = $child;
            } elseif (\in_array($child->display, ['table-row-group', 'table-header-group', 'table-footer-group'], true) || \in_array($tag, ['thead', 'tbody', 'tfoot'], true)) {
                // What is not a row in a group is in anonymous rows, like CSS
                $rows = array_values(array_filter($this->tableChildren($host, $child->children), static fn (Box $row): bool => 'none' !== $row->display && ('table-row' === $row->display || $row->node instanceof \Dom\Element && 'tr' === strtolower($row->node->localName))));
                $groups[] = ['box' => $child, 'rows' => $rows];
            }
        }
        $roles = [];
        foreach ($groups as $index => $group) {
            $node = $group['box']?->node;
            $display = $group['box']?->display;
            $header = 'table-header-group' === $display || $node instanceof \Dom\Element && 'thead' === $node->localName;
            $footer = 'table-footer-group' === $display || $node instanceof \Dom\Element && 'tfoot' === $node->localName;
            $roles[$index] = $header ? ($footer ? 'both' : 'header') : ($footer ? 'footer' : 'row');
        }
        if (null !== $order = TableGeometry::groupOrder($roles)) {
            $groups = \array_map(static fn (int $index): array => $groups[$index], $order);
        }
        $rows = $ends = [];
        foreach ($groups as $group) {
            $end = \count($rows) + \count($group['rows']);
            foreach ($group['rows'] as $row) {
                $rows[] = $row;
                $ends[] = $end;
            }
        }
        if (!$rows) {
            return ['groups' => [], 'rows' => [], 'cells' => [], 'columns' => 0];
        }
        $cells = $taken = [];
        $columns = $probes = 0;
        foreach ($rows as $rowIndex => $row) {
            $column = 0;
            foreach (self::rowCells($row) as $cell) {
                $span = min(1000, max(1, self::tableSpan($cell, 'colspan')));
                $available = 0;
                $from = $column;
                for ($probe = $column; $probe < self::MAX_COLUMNS; ++$probe) {
                    if (isset($taken[$rowIndex][$probe])) {
                        $available = 0;
                        $column = $probe + 1;
                    } elseif (++$available >= $span) {
                        break;
                    }
                }
                // The columns probed, the one it stopped at included
                $probes += max(0, min($probe + 1, self::MAX_COLUMNS) - $from);
                if ($column >= self::MAX_COLUMNS || 0 === $available) {
                    break;
                }
                $span = min($span, $available);
                $rowSpan = self::tableSpan($cell, 'rowspan');
                $rowSpan = min(100, $ends[$rowIndex] - $rowIndex, 0 === $rowSpan ? $ends[$rowIndex] - $rowIndex : max(1, $rowSpan));
                if ('collapse' === ($table->style['border-collapse'] ?? 'separate') && \count($rows) * max($columns, $column + $span) > self::MAX_COLLAPSED_POSITIONS) {
                    throw new LengthException('A collapsed table exceeds the border grid position limit.');
                }
                for ($below = 1; $below < $rowSpan; ++$below) {
                    for ($i = 0; $i < $span; ++$i) {
                        $taken[$rowIndex + $below][$column + $i] = true;
                    }
                }
                $cells[] = ['box' => $cell, 'column' => $column, 'span' => $span, 'row' => $rowIndex, 'rowSpan' => $rowSpan];
                $column += $span;
                $columns = max($columns, $column);
            }
        }
        $this->budget->tableProbes += $probes;

        return ['groups' => $groups, 'rows' => $rows, 'cells' => $cells, 'columns' => $columns];
    }

    /**
     * The baseline of a first line that holds only a line break, which leaves no fragment, from the top of the fragment
     * of the box or of the block it starts in.
     *
     * @param array{float, float, float, float}|null $borders
     */
    private function lineBreakBaseline(Box $box, Fragment $fragment, FontStyle $font, ?array $borders = null): ?float
    {
        foreach ($box->children as $child) {
            if ('none' === $child->display || null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style) || 'none' !== ($child->style['float'] ?? 'none') || LayoutEngine::marginWhitespace($child)) {
                continue;
            }
            $top = ($borders ?? $this->units->borders($fragment->style, $fragment->bounds->width, $font))[0] + $this->units->edges($fragment->style, 'padding', $fragment->bounds->width, $font)[0];
            if ('line-break' === $child->display) {
                return $top + LineMetrics::textBaseline($font, $this->units->measureText('', $font));
            }
            if (!\in_array($child->display, ['block', 'list-item', 'flow-root'], true) || null === $child->node) {
                return null;
            }
            foreach ($fragment->children as $inner) {
                if ($inner->node === $child->node && null === $inner->pseudoElement) {
                    $offset = $this->lineBreakBaseline($child, $inner, $this->units->font($child->style, $box->style));

                    return null === $offset ? null : $inner->bounds->y - $fragment->bounds->y + $offset;
                }
            }

            return null;
        }

        return null;
    }

    /**
     * The cells of a row, what is not a cell in anonymous cells, like CSS.
     *
     * @return list<Box>
     */
    private static function rowCells(Box $row): array
    {
        $groups = [];
        foreach ($row->children as $child) {
            if ('none' === $child->display) {
                continue;
            }
            if ('table-cell' === $child->display && null === $child->topLayer && !Box::isAbsolutelyPositioned($child->style)) {
                $groups[] = $child;
            } elseif (\is_array(end($groups))) {
                $groups[array_key_last($groups)][] = $child;
            } elseif (!LayoutEngine::marginWhitespace($child)) {
                $groups[] = [$child];
            }
        }

        return \array_map(static function (Box|array $group): Box {
            if ($group instanceof Box) {
                return $group;
            }
            // Positioned children, which nothing else places, keep a static position at the top of the row
            $positioned = !array_any($group, static fn (Box $child): bool => null === $child->topLayer && !Box::isAbsolutelyPositioned($child->style));

            return new Box(null, 'table-cell', $positioned ? ['vertical-align' => 'top'] : [], $group);
        }, $groups);
    }

    private static function tableSpan(Box $box, string $attribute): int
    {
        return $box->tableSpans[$attribute] ?? ($box->node instanceof \Dom\Element ? (int) ($box->node->getAttribute($attribute) ?? 1) : 1);
    }

    /**
     * Whether children of a cell have percentage heights, which resolve against its height when it has a definite one.
     */
    private static function holdsPercentageHeights(Box $cell): bool
    {
        return array_any($cell->children, static fn (Box $child): bool => str_contains($child->style['height'] ?? '', '%') || str_contains($child->style['min-height'] ?? '', '%') || str_contains($child->style['max-height'] ?? '', '%'));
    }

    private static function isEmptyTableCell(Box $cell): bool
    {
        foreach ($cell->children as $child) {
            if ('none' === $child->display || Box::isAbsolutelyPositioned($child->style)) {
                continue;
            }
            $text = $child->text ?? ($child->node instanceof \Dom\Text ? $child->node->textContent : null);
            if (null === $text || $child->children || '' !== trim($text, " \t\n\r\f") || \in_array($child->style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true)) {
                return false;
            }
        }

        return true;
    }
}
