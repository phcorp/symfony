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
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Geometry\Rect;

/**
 * @internal
 */
final class BlockFlowState
{
    public float $lineHeight = 0.0;
    public float $inlineX = 0.0;
    public float $inlineStart;
    public float $floatLineShift = 0.0;
    public float $flowLineWidth;
    public float $lastFloatTop;
    public float $ownFloatBottom;
    /** @var list<int> */
    public array $initialIndices = [];
    public float $lineStart = 0.0;
    public float $lineEnd = 0.0;
    /** @var list<Box> */
    public array $boxes = [];
    /** @var list<int> */
    public array $inlineGroup = [];
    /** @var array<int, float> */
    public array $inlineOffsets = [];
    /** @var array<int, array{float, float}> */
    public array $inlineMargins = [];
    public bool $indentFirst = true;
    public bool $indentForced = false;
    /** @var \SplObjectStorage<Box, true> */
    public \SplObjectStorage $inlineParts;
    public ?bool $mergesParts = null;
    public bool $mergedLine = false;
    public ?array $inlineRunContext = null;
    public bool $inlineRunContextChecked = false;
    /** @var array{float, float, float}|null */
    public ?array $floatLineMetrics = null;
    public ?FontStyle $floatLineFont = null;
    /** @var array{float, float, TextMetrics}|null */
    public ?array $floatLineStrut = null;
    public float $markerHeight = 0.0;
    public ?int $markerIndex = null;
    public ?int $markerContentIndex = null;
    public ?MarginStrut $pendingMargin = null;
    public float $marginBase = 0.0;
    public bool $bottomMarginSeparated = false;
    public bool $lastMarginCollapsed = false;
    public bool $usedClearance = false;
    public int $staticIndex = 0;
    public ?Rect $staticPoint = null;
    public bool $firstMarginSeparated = false;
    public ?MarginStrut $usedClearanceMargin = null;

    /**
     * @param array<string, string>                                                                                                                                  $style
     * @param list<Fragment>                                                                                                                                         $children
     * @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $activeFloats
     * @param list<Box|array{Box, Rect}>                                                                                                                             $positioned
     * @param array{float, float, bool}|null                                                                                                                         $indent
     * @param array<string, mixed>                                                                                                                                   $marginInfo
     */
    public function __construct(
        public array $style,
        public array $children,
        public float $contentHeight,
        public array $activeFloats,
        public array $positioned,
        public float $innerX,
        public float $innerY,
        public float $innerWidth,
        public Box $box,
        public FontStyle $font,
        public ?array $indent,
        public array $marginInfo,
        public bool $root,
    ) {
        $this->inlineParts = new \SplObjectStorage();
        $this->inlineStart = $innerX;
        $this->flowLineWidth = $innerWidth;
        $this->lastFloatTop = $this->ownFloatBottom = $innerY;
    }
}
