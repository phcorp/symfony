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
    /** How many boxes of the line's inline group BlockFlowLayout::contentlessLine() found empty, and whether it found one with content */
    public int $contentlessBoxes = 0;
    public bool $lineHasContent = false;
    /** The room for ruby annotations above the next line, or below the last one when negative: null before the first line */
    public ?float $annotationSpace = null;
    /** Where the last line that made room for ruby annotations, or the last block, ends */
    public float $annotationEnd = 0.0;
    /** Whether the lines of the box make room for ruby annotations, found at its first line */
    public ?bool $annotated = null;
    /** @var array{float, float}|null Where the content before the box ends, past the margins collapsed before it, and the space under it, which ruby annotations may rise into */
    public ?array $annotationFloor = null;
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
    /** @var \WeakMap<Box, array{RubyColumn, int, int}>|null The rests of ruby pairs broken at the end of a line, which start the next one: the words of the pair, and where the rest starts in its base and annotation */
    public ?\WeakMap $rubyRests = null;
    /** Whether the lines hold ruby boxes, whose pairs may break: there are none to look for else */
    public ?bool $holdsRuby = null;
    /** @var array{Fragment, Fragment, int, list<Fragment|null>, float}|null The first and last items of the line its leaves were found for, how many it had, those leaves, and how far the annotations among them overhang one another's texts */
    public ?array $lineOverhangs = null;
    public bool $mergedLine = false;
    /**
     * @var array{float, list<Box>, array{string, string}|false|null}|null The offset of the parts of one text that went on the line
     *                                                                     one after another, those parts, and their text and that of the last of them, false when they hold no text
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
    /** @var array{0: float, 1: float, 2: float, 3?: bool}|null */
    public ?array $floatLineMetrics = null;
    /** @var array{line: array{0: float, 1: float, 2: float, 3?: bool}, groups: array<array{0: string, 1: float, 2: float, 3?: float, 4?: float, 5?: float, 6?: bool}>, alignments: list<string>, reach: array{float, float}, pending: list<array{Fragment, array{float, float, float, string, float, float, float, float, float}}>, strut: bool}|null How BlockFlowLayout::extendedLine() estimates that line */
    public ?array $floatLineEstimate = null;
    /**
     * The floats that go below the line being laid out, placed once it is: each takes the bottom of the line.
     *
     * @var list<\Closure(float): void>
     */
    public array $deferredFloats = [];
    public ?FontStyle $floatLineFont = null;
    /** @var array{float, float, TextMetrics}|null */
    public ?array $floatLineStrut = null;
    /** The height the percentage heights of the boxes resolve against, and whether it is indefinite */
    public float $percentageBase = 0.0;
    public bool $indefiniteHeight = false;
    public float $markerHeight = 0.0;
    public ?int $markerIndex = null;
    public ?int $markerContentIndex = null;
    /** Whether the line being aligned is the only content of an item after its outside marker, which keeps it a line */
    public bool $markerLine = false;
    public ?MarginStrut $pendingMargin = null;
    public float $marginBase = 0.0;
    public bool $bottomMarginSeparated = false;
    /** The pending margins that restarted after an empty box with clearance, which an empty box that clears restarts again */
    public ?MarginStrut $clearedStrut = null;
    public bool $lastMarginCollapsed = false;
    public bool $usedClearance = false;
    public int $staticIndex = 0;
    /**
     * The static positions that the alignment of a line moves: for the positioned boxes in a line, the index of the first
     * child after them, whether the line had begun before them and the shift that floats had given the line then, by
     * their index in the positioned boxes.
     *
     * @var array<int, array{int, bool, float}>
     */
    public array $staticAnchors = [];
    /**
     * The block-level positioned boxes that content of the line in progress went before, by their index in the positioned
     * boxes: like Chrome, their static positions are below that line, which its alignment tells how tall it is.
     *
     * @var list<int>
     */
    public array $precededStatics = [];
    /**
     * The block-level positioned boxes that ended the last line after text whose collapsible space that line dropped as
     * it overflowed, when the line wrapped, in a line the bidirectional algorithm reorders: like Chrome, the break goes
     * before them, and the next line holds them first, below it when content of it goes before them in its visual order.
     * The bottom of that last line, their indices in the positioned boxes, the boxes of those held by its items, the units
     * of the text before them and the index of the first item of that line.
     *
     * @var array{float, list<int>, list<Box>, list<string>, int}|null
     */
    public ?array $carriedStatics = null;
    /**
     * The block-level positioned boxes on the line in progress of an inline box, by their index in the positioned boxes:
     * its alignment tells them how tall that line is, for the line of the block around it (see moveHeldStaticPositions()).
     *
     * @var list<int>
     */
    public array $lineStatics = [];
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
    /** @var array{Fragment, list<Fragment>}|null The last text of the line before, with the inline boxes around it, when a wrap ended that line */
    public ?array $kerningTail = null;

    /**
     * @param array<string, string>                                                                                                                                  $style
     * @param list<Fragment>                                                                                                                                         $children
     * @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $activeFloats
     * @param list<Box|array{0: Box, 1: Rect, 2?: bool, 3?: bool, 4?: bool, 5?: float}>                                                                              $positioned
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
