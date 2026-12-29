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
 * Device constraints applied to document geometry and used lengths.
 *
 * Measurements must remain stable for the duration of one layout computation.
 *
 * @experimental
 */
interface LayoutMetricsInterface
{
    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float;

    /**
     * @param float  $length   Evaluated length; valid CSS math may produce an infinity for device range constraints
     * @param string $property A CSS length or formatting purpose, such as inline-border-top-width,
     *                         broken-image-border-top-width (a border width of a broken image of a given size, which
     *                         shows its clipped alternative text in place of the image), percentage-inset
     *                         (after expression evaluation), range-travel-width (the finite, non-negative horizontal
     *                         distance between the first and last distinct range input samples), scroll-center-offset
     *                         (a scroll offset that centers a target), border-spacing-edge (the border spacing between
     *                         the outer cells of a separated table and its edges), float-margin-box (the unconstrained
     *                         margin box of a float with percentages that does not fit beside other floats; a smaller
     *                         result narrows its margins, then its width), ruby-annotation-offset (the distance from the
     *                         top of a ruby base to that of its annotation, or to the emphasis marks beyond it),
     *                         ruby-justification (the space a ruby run spread over a wider one shares between its
     *                         characters; the rest goes to its edges), or monospace-font-size (the medium size of the
     *                         generic monospace family, given the default font)
     */
    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float;

    /** Additional finite, non-negative inline-start padding reserved for an outside marker group. */
    public function outsideMarkerGutter(float $naturalGroupWidth): float;

    /** Finite, non-negative thickness in document units; zero leaves the scrollport unobstructed. */
    public function scrollbarThickness(bool $vertical, bool $thin = false): float;

    /**
     * @param list<float> $lengths
     *
     * @return list<float>
     */
    public function distribute(array $lengths, bool $vertical): array;
}
