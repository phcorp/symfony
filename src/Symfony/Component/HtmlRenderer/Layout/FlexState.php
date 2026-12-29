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

/**
 * The axes and items of a flex container shared by the steps of its layout.
 *
 * @internal
 */
final class FlexState
{
    public readonly bool $column;
    public readonly bool $horizontalWriting;
    public readonly bool $reverse;
    public readonly bool $physicalReverse;
    public float $gap = 0.0;
    public float $crossGap = 0.0;
    public ?float $definiteHeight = null;
    public ?float $mainRoom = null;
    /** Set while the items can reach past the viewport */
    public ?ViewportGuess $pastViewport = null;
    /** @var list<array{basis: float, innerBasis: float, minimum: float, maximum: ?float, grow: float, shrink: float}> */
    public array $metrics = [];
    /** @var array<int, array{float, float, float, float}> */
    public array $margins = [];
    /** @var list<array{bool, bool}> Whether each item has an automatic margin before and after it on the main axis */
    public array $autoMargins = [];
    /** @var array<int, array{bool, bool}> */
    public array $autoCrossMargins = [];
    /** @var array<int, float|null> The widths of the items of a column container that do not stretch */
    public array $crossWidths = [];
    /** @var array<int, float> The aspect ratios of the items of a column container whose widths follow their heights */
    public array $crossRatios = [];
    /** @var list<list<int>> */
    public array $lines = [[]];
    /** @var array<int, Fragment> */
    public array $measured = [];
    /** @var array<int, Fragment> The placements of column items at their natural heights, without margins */
    public array $naturals = [];
    /** @var array<int, true> The items measured at an automatic height in a placement shared by nested items */
    public array $measuredFrom = [];
    /** @var array<int, \Closure(): Fragment> The layouts of the items whose placements only sized them */
    public array $sized = [];
    /** @var array<int, float> */
    public array $mainSizes = [];
    /** @var array<int, float> The baseline of each line of items aligned by their baselines, from the line's cross start */
    public array $lineBaselines = [];

    /**
     * @param list<Box>             $boxes
     * @param array<string, string> $style
     */
    public function __construct(
        public readonly array $boxes,
        public readonly array $style,
        public readonly float $width,
        public readonly float $height,
    ) {
        $this->column = str_starts_with($style['flex-direction'] ?? 'row', 'column');
        $this->horizontalWriting = 'horizontal-tb' === ($style['writing-mode'] ?? 'horizontal-tb');
        $this->reverse = str_ends_with($style['flex-direction'] ?? 'row', 'reverse');
        $this->physicalReverse = $this->reverse !== (!$this->column && 'rtl' === ($style['direction'] ?? 'ltr'));
    }
}
