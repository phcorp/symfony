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
    /** Whether the last line, in quirks mode, holds atomic inlines and no text, so that a line break leaves its height */
    public bool $strutless = false;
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
    /** @var \WeakMap<Box, Box|false>|null The box with content before each inline box without content, false for none */
    public ?\WeakMap $contentBefore = null;
    /** @var array<int, float> */
    public array $inlineOffsets = [];
    /** @var array<int, array{float, float}> */
    public array $inlineMargins = [];
    /** @var array<int, array{float, float}> The left and right margins of the items of the line */
    public array $inlineSideMargins = [];
    public bool $indentFirst = true;
    public bool $indentForced = false;
    /** @var \SplObjectStorage<Box, true> */
    public \SplObjectStorage $inlineParts;
    public ?bool $mergesParts = null;
    /** @var \WeakMap<Box, array{Box, int, bool, float}>|null The first parts of decorated inline boxes whose first word does not fit their line: the box, its number of parts, whether they were cut for that line and where the line had put content when they were */
    public ?\WeakMap $decoratedMoves = null;
    /** @var \WeakMap<Box, true>|null The decorated inline boxes that stay on a line that cannot break before them, cut for its room */
    public ?\WeakMap $decoratedStays = null;
    /** @var \WeakMap<Box, array{Box, int}>|null The first parts of decorated inline boxes cut for the room after the content they join: the box and its number of parts */
    public ?\WeakMap $joinedCuts = null;
    public bool $mergedLine = false;
    /**
     * @var array{float, list<Box>, array{string, array<string, string>}|float|false|null}|null The offset of the parts of one text
     *                                                                                          that went on the line one after another, those parts and the advance of their text: its first part until a second one comes, false
     *                                                                                          when they hold no text
     */
    public ?array $partRun = null;
    /** @var array{int, int|null}|null The index of the box placed again at the start of the line a wrap before it started, beside floats that went below that line, and that of the box before the parts it merges then, if any */
    public ?array $restart = null;
    /** @var list<string> The last units of the bidirectional algorithm on the lines of the paragraph so far */
    public array $bidiContext = [];
    /** The number of children after the last line put in visual order */
    public int $bidiContextEnd = 0;
    /** @var array{units: list<string>, texts: \WeakMap<\Dom\Node, int>, ends: \WeakMap<\Dom\Node, int>, read: \WeakMap<\Dom\Node, int>}|null The units of the inline content of the block, which its lines read ahead of them */
    public ?array $bidiParagraph = null;
    /** @var array{float, float, float}|null */
    public ?array $floatLineMetrics = null;
    /**
     * The floats that go below the line being laid out, placed once it is: each takes the bottom of the line.
     *
     * @var list<\Closure(float): void>
     */
    public array $deferredFloats = [];
    public ?FontStyle $floatLineFont = null;
    /** @var array{float, float, TextMetrics}|null */
    public ?array $floatLineStrut = null;
    public float $markerHeight = 0.0;
    public ?int $markerIndex = null;
    public ?int $markerContentIndex = null;
    public ?MarginStrut $pendingMargin = null;
    public float $marginBase = 0.0;
    public bool $bottomMarginSeparated = false;
    /** The pending margins that restarted after an empty box with clearance, which an empty box that clears restarts again */
    public ?MarginStrut $clearedStrut = null;
    public bool $lastMarginCollapsed = false;
    public bool $usedClearance = false;
    public int $staticIndex = 0;
    public ?Rect $staticPoint = null;
    public bool $firstMarginSeparated = false;
    /** Whether the flow is that of a quirky container in quirks mode: a body or a table cell, which drops quirky margins at its edges */
    public bool $quirkyContainer = false;
    /** Whether the flow of a quirky container has placed no content yet, so that it drops the quirky margins it meets */
    public bool $quirkyStart = false;
    public ?MarginStrut $usedClearanceMargin = null;
    /** Whether the box holds its floats as a formatting root that its own style does not make one, like a flex or grid item */
    public bool $holdsFloats = false;
    /** How the texts of the line change in the shaped runs they continue, when the text measurer tells */
    public ?LineKerning $kerning = null;

    /**
     * @param array<string, string>                                                                                                                                  $style
     * @param list<Fragment>                                                                                                                                         $children
     * @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $activeFloats
     * @param list<Box|array{Box, Rect}>                                                                                                                             $positioned
     * @param array{float, float, bool, 3?: float}|null                                                                                                              $indent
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
        // The top of the border box of the box, where the margins of its children start when they do not collapse with its own
        public float $top = 0.0,
    ) {
        $this->inlineParts = new \SplObjectStorage();
        $this->inlineStart = $innerX;
        $this->flowLineWidth = $innerWidth;
        $this->lastFloatTop = $this->ownFloatBottom = $innerY;
    }
}
