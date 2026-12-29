<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Paint;

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Geometry\Rect;

/** @internal Outline rings do not contribute to layout or scrolling extents. */
final class OutlineGeometry
{
    /**
     * @param bool $ring Whether the outline is the ring Chrome draws for an auto outline, across the edge one pixel out of
     *                   the offsets given, with rounded corners
     */
    public function __construct(public readonly float $widthX, public readonly float $widthY, public readonly float $offsetX, public readonly float $offsetY, public readonly bool $ring = false)
    {
        if (!is_finite($widthX) || !is_finite($widthY) || !is_finite($offsetX) || !is_finite($offsetY) || $widthX < 0 || $widthY < 0) {
            throw new InvalidArgumentException('Outline geometry requires finite offsets and non-negative finite widths.');
        }
    }

    /**
     * The outer edge of the outline of a box. Like Chrome's, a negative offset moves it in no further than the middle of
     * the box, and an auto ring goes around no box that its offset leaves empty.
     */
    public static function outer(Rect $borderBox, float $widthX, float $widthY, float $offsetX, float $offsetY, bool $ring = false): ?Rect
    {
        $edge = $ring ? 1.0 : 0.0;
        $offsetX = max($offsetX + $edge, -floor($borderBox->width / 2)) - $edge;
        $offsetY = max($offsetY + $edge, -floor($borderBox->height / 2)) - $edge;
        if ($ring && ($borderBox->width + 2 * ($offsetX + $edge) <= 0 || $borderBox->height + 2 * ($offsetY + $edge) <= 0)) {
            return null;
        }
        $distanceX = $widthX + $offsetX;
        $distanceY = $widthY + $offsetY;
        $width = $borderBox->width + 2 * $distanceX;
        $height = $borderBox->height + 2 * $distanceY;

        return $width > 0 && $height > 0 ? new Rect($borderBox->x - $distanceX, $borderBox->y - $distanceY, $width, $height) : null;
    }
}
