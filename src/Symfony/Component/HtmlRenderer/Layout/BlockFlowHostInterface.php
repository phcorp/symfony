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
interface BlockFlowHostInterface extends FormattingContextHostInterface
{
    public function marginFormattingRoot(Box $box, array $style, FontStyle $font, float $width): bool;

    /**
     * The width a box of an automatic width that shrinks to fit takes from its aspect ratio and its height, if it has
     * them.
     *
     * @param array<string, string> $style
     */
    public function autoAspectRatioWidth(Box $box, array $style, FontStyle $font, float $base): ?float;

    /**
     * @param float|null $percentageBase The height percentage heights of the box resolve against, null where it is indefinite
     * @param int        $depth          The depth of the margin chain above the box, collapsing stops at 64
     * @param bool       $independent    Whether the margins of the box stay out of its parent's, like those of flex and grid items
     */
    public function collapsedMargins(Box $box, float $availableWidth, FontStyle $font, ?float $percentageBase, int $depth = 0, bool $independent = false, ?float $forcedWidth = null): array;

    /** @return array{box: Box, raise: float, exclusion: float, side: string, offset: float, width: float, height: float, align: bool}|null */
    public function initialLetterBox(Box $box, FontStyle $bodyFont, array $inherited): ?array;

    /**
     * @param (\Closure(): float)|null                  $joined     The width of the content after the box that it joins
     * @param array{float, float, bool, 3?: float}|null $indent     The text indent of the lines of the block container
     * @param float|null                                $moveRoom   Set to the room the parts were cut for when the first word of the box does not fit the room of its first line, so that the box moves to the next line where it can break before it
     * @param bool                                      $exact      Whether to cut the parts for the room of the first line even when the box is known not to fit it
     * @param list<array{side: string, bounds: Rect}>   $floats     The floats beside the lines of the box, from the start of the content box of the block container at the top of the first line
     * @param float|null                                $lineRoom   The room of the line the first room was taken from, when the floats beside it did not narrow it
     * @param bool                                      $preceded   Whether content precedes the box on its first line, so that the line can break before it
     * @param float                                     $lineHeight The height of the lines the box is cut on beside the floats
     * @param bool                                      $follows    Whether content more than the edges of empty boxes precedes the box on its first line, which keeps the collapsible spaces it starts with
     *
     * @return list<Box>|null
     */
    public function decoratedInlineParts(Box $box, float $width, float $firstRoom, array $inherited, float $percentageBase, bool $indefiniteHeight, ?\Closure $joined = null, ?array $indent = null, ?float &$moveRoom = null, bool $exact = false, array $floats = [], ?float $lineRoom = null, bool $preceded = false, float $lineHeight = 0.0, bool $follows = false): ?array;

    /**
     * A text of a box with soft hyphens where the line may hyphenate it, and without those where it may not.
     */
    public function hyphenatedText(string $text, Box $box): string;

    /**
     * Whether an inline box is cut into one part per line, as decoratedInlineParts() cuts it.
     *
     * @param array<string, string> $inherited
     */
    public function cutsDecoratedInline(Box $box, float $width, array $inherited): bool;

    /**
     * How far the annotations of the pairs at the start and end of a ruby box may overhang the texts beside it, from its
     * pairs laid out once in the pass: none for a box that holds boxes out of its lines, which its placement would place.
     *
     * @param array<string, string> $inherited
     *
     * @return array{float, float}
     */
    public function rubyOverhangs(Box $box, float $width, array $inherited): array;

    /**
     * The fragment laid out already for a part of a decorated inline box cut at its lines, or for its end edges.
     */
    public function cutPart(Box $box): ?Fragment;

    public function floatShape(array $style, FontStyle $font, Fragment $fragment, Rect $outer, array $margin, array $border, array $padding, float $base, bool $imageBacked): ?FloatShapeGeometry;

    /**
     * Places a child of a block flow, and takes the floats escaping it and the bottom margin its clearance separated.
     *
     * @param list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}> $floats
     *
     * @return array{Fragment, list<array{side: string, bounds: Rect, initial-letter?: true, shape?: FloatShapeGeometry, shape-gap?: float, shape-quantize?: \Closure(float): float}>|null, MarginStrut|null}
     */
    public function placeInFlow(Box $box, float $x, float $y, float $availableWidth, float $availableHeight, array $inherited, array $floats, float $containingWidth, float $inlineAdvance, bool $indefiniteHeight): array;

    /**
     * Stops the current layout pass with a ScrollbarGuess, which the engine catches to start the pass again with the scrollbar.
     */
    public function guessScrollbar(int $key): never;
}
