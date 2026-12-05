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

/** @internal Relative painting geometry of a fieldset with a rendered legend. */
final class FieldsetGeometry
{
    public function __construct(public readonly float $borderTop, public readonly float $legendLeft, public readonly float $legendWidth)
    {
        if (!is_finite($borderTop) || !is_finite($legendLeft) || !is_finite($legendWidth) || $borderTop < 0 || $legendWidth < 0) {
            throw new InvalidArgumentException('Fieldset painting geometry must be finite with non-negative inset and width.');
        }
    }

    public function getBorderBox(Rect $bounds): Rect
    {
        return new Rect($bounds->x, $bounds->y + $this->borderTop, $bounds->width, max(0.0, $bounds->height - $this->borderTop));
    }
}
