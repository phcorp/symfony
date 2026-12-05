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

use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;

/**
 * A resolved alpha image mask, relative to its owner's border box.
 *
 * A null image masks the group completely; an absent descriptor leaves it unmasked.
 *
 * @internal
 */
final class MaskGeometry
{
    /** @param array{x: array, y: array} $pattern */
    public function __construct(public readonly ?ImageResource $image, public readonly Rect $clip, public readonly array $pattern)
    {
    }
}
