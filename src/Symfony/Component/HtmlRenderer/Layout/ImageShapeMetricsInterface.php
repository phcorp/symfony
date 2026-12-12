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
 * Optional device sizing and sampling of an image exclusion shape.
 *
 * @experimental
 */
interface ImageShapeMetricsInterface extends LayoutMetricsInterface
{
    /**
     * Sizes and padding use document units. Sizes must be finite and positive, padding finite and non-negative.
     * Sampling dimensions are positive integers whose product does not exceed 2,000,000.
     * Null padding retains circular shape-margin growth; explicit padding requests rectangular growth on the two physical axes.
     * A null result requests rectangular float exclusion without loading the image.
     *
     * @return array{size: array{float, float}, sampling: array{positive-int, positive-int}, padding: array{float, float}|null}|null
     */
    public function imageShapeMetrics(float $contentWidth, float $contentHeight, float $shapeMargin, bool $forcedColors): ?array;
}
