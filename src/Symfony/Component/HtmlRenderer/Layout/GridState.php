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
    /** @var array<string, mixed>|null The tracks a parent grid gives to this subgrid */
    public ?array $inheritedTracks = null;
    /** @var list<array{kind: string, size: float, minimum: float, maximum?: ?float, stretch: bool, content?: string}>|null */
    public ?array $autoInlineTracks = null;
    /** @var array<string, list<int>> */
    public array $autoInlineLines = [];
    /** @var list<array{kind: string, size: float, minimum: float, maximum?: ?float, stretch: bool, content?: string}> */
    public array $columns = [];
    /** @var list<array{kind: string, size: float, minimum: float, maximum?: ?float, stretch: bool, content?: string}> */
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
    /** @var array<int, array{float, float, float, float}> */
    public array $itemMargins = [];
    /** @var array<int, float|null> */
    public array $itemWidths = [];
    /** @var array<int, bool> */
    public array $percentageEdges = [];
    /** @var array<int, Box> The items with a percentage height, which the rows are sized without */
    public array $percentageHeights = [];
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
