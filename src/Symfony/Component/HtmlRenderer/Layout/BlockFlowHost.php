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
interface BlockFlowHost extends FormattingContextHost
{
    public function marginFormattingRoot(Box $box, array $style, FontStyle $font, float $width): bool;

    /**
     * @param int  $depth       The depth of the margin chain above the box, collapsing stops at 64
     * @param bool $independent Whether the margins of the box stay out of its parent's, like those of flex and grid items
     */
    public function collapsedMargins(Box $box, float $availableWidth, FontStyle $font, int $depth = 0, bool $independent = false, ?float $forcedWidth = null): array;

    /** @return array{box: Box, raise: float, exclusion: float, side: string, offset: float, width: float, height: float, align: bool}|null */
    public function initialLetterBox(Box $box, FontStyle $bodyFont, array $inherited): ?array;

    /** @return list<Box>|null */
    public function decoratedInlineParts(Box $box, float $width, float $firstRoom, array $inherited): ?array;

    public function floatShape(array $style, FontStyle $font, Fragment $fragment, Rect $outer, array $margin, array $border, array $padding, float $base, bool $imageBacked): ?FloatShapeGeometry;

    /**
     * Places a child of a block flow, and takes the floats escaping it and the bottom margin its clearance separated.
     *
     * @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $floats
     *
     * @return array{Fragment, list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}>|null, MarginStrut|null}
     */
    public function placeInFlow(Box $box, float $x, float $y, float $availableWidth, float $availableHeight, array $inherited, array $floats, float $containingWidth, float $inlineAdvance, bool $indefiniteHeight): array;

    public function guessScrollbar(int $key): never;
}
