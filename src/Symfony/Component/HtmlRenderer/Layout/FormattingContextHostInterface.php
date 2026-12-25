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
    /** @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $floats */
    public function place(Box $box, float $x, float $y, float $availableWidth, float $availableHeight, array $inherited, ?float $forcedWidth = null, array $floats = [], ?float $forcedHeight = null, ?float $containingWidth = null, float $inlineAdvance = 0.0, ?float $edgePercentageBase = null): Fragment;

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

    public function intrinsicWidth(Box $box, FontStyle $font, ?array &$paragraphMeasurement = null, float $inlineAdvance = 0.0, ?float $inlineBase = null): float;

    public function minimumWidth(Box $box, FontStyle $font, ?array &$paragraphMeasurement = null, float $inlineAdvance = 0.0, ?float $inlineBase = null, ?array &$indentMinimum = null): float;

    /** @return array{float, float, float, float} */
    public function padding(Box $box, array $style, float $base, FontStyle $font): array;

    /** @param list<Box> $boxes */
    public function recordReadingFlow(Box $owner, array $boxes): void;

    public function trimBoundary(Box $box, bool $end, string $whiteSpace = 'normal'): Box;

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

    public function intrinsicChildContribution(Box $child, FontStyle $font, ?float $base, bool $minimum, float $inlineAdvance = 0.0, ?float $edgeBase = null, ?float $inlineBase = null, ?float $inflexibleBasis = null, ?array &$indentMinimum = null): float;
}
