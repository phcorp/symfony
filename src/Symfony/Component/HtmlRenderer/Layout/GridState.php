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

use Symfony\Component\HtmlRenderer\Font\FontStyle;

/**
 * The tracks and items of a grid container shared by the steps of its layout.
 *
 * In a vertical grid, columns run along the block axis: widths are heights and heights are widths.
 *
 * @internal
 */
final class GridState
{
    public bool $verticalGrid = false;
    public bool $autoInline = false;
    public bool $autoBlock = false;
    public bool $inlineReverse = false;
    public bool $blockReverse = false;
    public float $columnRoom = 0.0;
    public float $rowRoom = 0.0;
    public float $columnGap = 0.0;
    public float $rowGap = 0.0;
    /** The content height of the container, null when it is indefinite */
    public ?float $definiteHeight = null;
    /** @var array<string, mixed>|null The tracks a parent grid gives to this subgrid */
    public ?array $inheritedTracks = null;
    /** @var array{float, float}|null The parts of the vertical padding of this subgrid that it places its content without */
    public ?array $unplacedPadding = null;
    /** Whether this subgrid places its columns as it was first measured, see GridLayout::placesColumnsAsMeasured() */
    public bool $columnsAsMeasured = false;
    /** @var list<array{kind: string, size: float, minimum: float, maximum?: ?float, stretch: bool, content?: string, minimumContent?: ?string}>|null */
    public ?array $autoInlineTracks = null;
    /** @var array<string, list<int>> */
    public array $autoInlineLines = [];
    /** @var list<array{kind: string, size: float, minimum: float, maximum?: ?float, stretch: bool, content?: string, minimumContent?: ?string, fixedMaximum?: bool}> The columns, those of a subgrid with whether the columns of its parent have fixed maximums */
    public array $columns = [];
    /** @var list<array{kind: string, size: float, minimum: float, maximum?: ?float, stretch: bool, content?: string, minimumContent?: ?string}> */
    public array $rows = [];
    /** @var list<array{int, int, int, int}> The row, column, row span and column span of each item */
    public array $placed = [];
    public int $columnCount = 0;
    public int $rowCount = 0;
    /** @var array<int, float> */
    public array $blockIntrinsic = [];
    public bool $blockNeedsContent = false;
    /** @var list<float> */
    public array $widths = [];
    /** @var list<float> */
    public array $heights = [];
    /**
     * @var array<int, float> How far below zero each column that a subgrid takes from its parent is, when its edges are
     *                        larger than the track: like Chrome, its items have an empty area, and the next lines come
     *                        back by as much
     */
    public array $columnDeficits = [];
    /** @var array<int, float> The same for rows */
    public array $rowDeficits = [];
    /** @var array<int, array{float, float, float, float}> */
    public array $itemMargins = [];
    /** @var array<int, float|null> */
    public array $itemWidths = [];
    /** @var array<int, bool> */
    public array $percentageEdges = [];
    /** @var array<int, Box> The items with a percentage height, which the rows are sized without */
    public array $percentageHeights = [];
    /**
     * Whether items of an aspect ratio are stretched along its rows: its intrinsic widths lay its other items out in their
     * columns, and the layouts of the grids around it lay it out again, which share the placements of its items.
     */
    public bool $ratioRows = false;
    /** Whether its rows of a percentage were automatic, as those of a grid of an automatic height are while its rows size it */
    public bool $autoPercentageRows = false;
    /** @var array<int, float> How much more than the rows they size the metrics of row subgrids need once the rows size again: the percentages of their edges */
    public array $percentageEdgeMetrics = [];
    /** The explicit rows its first sizing repeated */
    public int $explicitRows = 0;
    /** The implicit rows placed before its explicit ones */
    public int $rowLead = 0;
    /** @var array<int, \Closure(): Fragment> The layouts of the items whose placements only sized them */
    public array $sized = [];

    /**
     * @param list<Box>             $boxes
     * @param array<string, string> $style
     */
    public function __construct(
        public readonly Box $owner,
        public readonly array $boxes,
        public readonly float $width,
        public readonly float $height,
        public readonly array $style,
        public readonly FontStyle $font,
        public readonly bool $verticalWriting,
    ) {
    }
}
