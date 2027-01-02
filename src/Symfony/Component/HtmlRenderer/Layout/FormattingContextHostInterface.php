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
use Symfony\Component\HtmlRenderer\Geometry\Rect;

/**
 * @internal
 */
interface FormattingContextHostInterface
{
    /**
     * Every caller tells whether the height of the containing block it places the box in is indefinite: a flex or grid
     * container tells whether its own content height is, a grid area, a table and the viewport are definite, and a caption
     * keeps it indefinite, as in Chrome. The anonymous boxes, the inline boxes and, in quirks mode, the blocks of an
     * automatic height pass it on to the percentage heights of their children.
     *
     * @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $floats
     */
    public function place(Box $box, float $x, float $y, float $availableWidth, float $availableHeight, array $inherited, bool $indefiniteHeight, ?float $forcedWidth = null, array $floats = [], ?float $forcedHeight = null, ?float $containingWidth = null, float $inlineAdvance = 0.0, ?float $edgePercentageBase = null): Fragment;

    /** @param (\Closure(Fragment): Fragment)|null $childTransform */
    public function translate(Fragment $fragment, float $x, float $y, ?\Closure $childTransform = null): Fragment;

    /**
     * Moves a fragment as translate() does, on a line of an inline box, which the lines of the inline boxes around it move
     * again: the copies are built when read, see LineTranslation.
     */
    public function translateOnInlineLine(Fragment $fragment, float $x, float $y): Fragment;

    /**
     * The children of a box stretched to another height: those of a button stay in its middle.
     *
     * @return list<Fragment>
     */
    public function stretchedChildren(Box $box, Fragment $fragment, float $height): array;

    public function copiedBox(Box $source, Box $copy): Box;

    /**
     * @param array<string, string> $style
     */
    public function floatFormattingRoot(Box $box, array $style, FontStyle $font, float $width): bool;

    public function isPositioned(Fragment $fragment): bool;

    /**
     * Moves the placeholder of a positioned box as translate() does, the box starting or ending at its static position.
     */
    public function movePlaceholder(Fragment $placeholder, float $x, bool $end): Fragment;

    /**
     * Moves the placeholders of the positioned boxes in the inline boxes of a line of a block to that line, where they keep
     * their static positions whatever the alignment of those boxes: those below the children at the given indices that
     * their style marks as holding them. An inline-level one goes to the top of the line; like Chrome, a block-level one
     * where the lines of the block start, below the line when content of the line went before it, as do the block-level
     * ones of the block that content of the line went before.
     *
     * @param list<int>                                       $indices
     * @param \Closure(Fragment, array<string, string>): bool $precedes Whether an item of a line, in a box of the given style, puts content on it
     * @param bool                                            $wraps    Whether the line ends where it wraps, with more of the block on the next line
     */
    public function moveHeldStaticPositions(BlockFlowState $state, array $indices, float $lineTop, \Closure $precedes, bool $wraps = false): void;

    public function intrinsicWidth(Box $box, FontStyle $font, ?array &$paragraphMeasurement = null, float $inlineAdvance = 0.0, ?float $inlineBase = null): float;

    public function minimumWidth(Box $box, FontStyle $font, ?array &$paragraphMeasurement = null, float $inlineAdvance = 0.0, ?float $inlineBase = null, ?array &$indentMinimum = null): float;

    /** @return array{float, float, float, float} */
    public function padding(Box $box, array $style, float $base, FontStyle $font): array;

    /**
     * The border widths a box adds to its content: those that fall outside a table with collapsed borders.
     *
     * @param array<string, string> $style
     *
     * @return array{float, float, float, float}
     */
    public function outerBorders(Box $box, array $style, float $base, FontStyle $font): array;

    /** @param list<Box> $boxes */
    public function recordReadingFlow(Box $owner, array $boxes): void;

    /**
     * @param bool $dropped Whether the spaces are dropped as they overflow the line, see InlineFormatting::endsBeforeDroppedSpace()
     */
    public function trimBoundary(Box $box, bool $end, string $whiteSpace = 'normal', bool $dropped = false): Box;

    /**
     * The box without its collapsible spaces at a boundary, as trimBoundary(), to be measured only: the same copy in
     * each measurement of a layout pass.
     */
    public function measuredBoundary(Box $box, bool $end, string $whiteSpace = 'normal'): Box;

    public function indentFlexBox(Box $box, array $parent): Box;

    public function boxOrigin(Box $box): Box;

    /**
     * @return array{0: Box, 1: array<string, string>}|null The box an anchor-positioned fragment was placed from, and its inherited styles
     */
    public function anchorSource(Fragment $fragment): ?array;

    public function keepAnchorSource(Fragment $from, Fragment $to): void;

    /**
     * Lays out an anchored box again in its layer. With $deferNested, the anchored boxes nested in it that their own layers
     * lay out again are placed without their subtrees, see isDeferredLayer().
     */
    public function positionAnchored(Box $box, array $inherited, Rect $bounds, array $layer, ?Rect $reference, bool $deferNested = false): Fragment;

    /**
     * Whether a fragment is an anchored box placed without its subtree, which only its own layer may read.
     */
    public function isDeferredLayer(Fragment $fragment): bool;

    /**
     * How many anchored boxes were placed without their subtrees so far.
     */
    public function deferredLayerCount(): int;

    public function inlineOuterWidth(Box $box, float $width, FontStyle $font, float $inlineAdvance = 0.0): float;

    /**
     * The style of a box with its min-content, max-content and fit-content minimum and maximum widths replaced by the widths
     * of its content they name, which LayoutUnits::constrain() applies as lengths; a fit-content one fits the room given.
     * With $content, the size they limit is the min-content (true) or the max-content (false) width of the box, which only
     * a max-content minimum, or a min-content maximum, changes: the others are not measured.
     *
     * @param array<string, string> $style
     *
     * @return array<string, string>
     */
    public function intrinsicWidthLimits(Box $box, array $style, FontStyle $font, float $available, ?bool $content = null): array;

    public function intrinsicChildContribution(Box $child, FontStyle $font, ?float $base, bool $minimum, float $inlineAdvance = 0.0, ?float $edgeBase = null, ?float $inlineBase = null, ?float $inflexibleBasis = null, ?array &$indentMinimum = null): float;

    /**
     * Whether the document laid out is in quirks mode.
     */
    public function quirksMode(): bool;
}
