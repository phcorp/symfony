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
 * Optional device allocation of margins around an independently constrained size.
 *
 * @experimental
 */
interface MarginBoxMetricsInterface extends LayoutMetricsInterface
{
    /**
     * Sizes and margins use document units. Sizes must be finite and positive; margins must be finite and non-negative.
     * The used size remains unchanged.
     * Margin pairs follow increasing physical coordinates: left/right or top/bottom.
     *
     * @param array{float, float} $preferredMargins
     * @param array{float, float} $usedMargins
     *
     * @return array{float, float} Finite, non-negative used margins
     */
    public function constrainMarginBox(float $preferredSize, float $usedSize, array $preferredMargins, array $usedMargins, bool $vertical): array;
}
