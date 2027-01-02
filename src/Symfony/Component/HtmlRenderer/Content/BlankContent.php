<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Content;

use Symfony\Component\HtmlRenderer\Paint\DisplayList;

/**
 * Content of a natural size that draws nothing, like a <canvas> that no script draws on or a <video> that plays
 * nothing. A canvas has the aspect ratio of its natural size; a video has none, so a height or width set alone
 * leaves the other dimension natural, unless its style gives it an aspect ratio: then it fills the box that ratio shapes.
 *
 * @internal
 */
final class BlankContent implements ReplacedContentInterface
{
    public function __construct(private readonly float $width, private readonly float $height, private readonly bool $ratio, private readonly bool $fills = false)
    {
    }

    public function getIntrinsicSize(): IntrinsicSize
    {
        return new IntrinsicSize($this->width, $this->width, $this->height, $this->ratio && $this->width > 0 && $this->height > 0 ? $this->width / $this->height : null);
    }

    public function layout(float $width, float $availableHeight): ContentLayout
    {
        // Without a ratio, it fills the height it is given, its natural one at most unless it fills its box
        return new ContentLayout($this->ratio && $this->height > 0 && $this->width > 0 ? $width * $this->height / $this->width : ($this->fills ? $availableHeight : min($this->height, $availableHeight)), new DisplayList());
    }
}
