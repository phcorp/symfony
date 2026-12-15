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
 * Lets the items of a flex or grid container in the flow of the root stop the pass that has no viewport scrollbar
 * once they reach past the viewport.
 *
 * @internal
 */
final class ViewportGuess
{
    /**
     * @param \Closure(float): void $reached Called with how far the items reach below the content top
     * @param \Closure(bool): void  $arm     Lets the next item placed stop the pass from its own flow, or not
     */
    public function __construct(private readonly \Closure $reached, private readonly \Closure $arm)
    {
    }

    public function reached(float $extent): void
    {
        ($this->reached)($extent);
    }

    /**
     * Places an item that is measured at the top of the container and placed at or below it: content past the viewport
     * while measured is past it once placed, so its own flow can stop the pass.
     *
     * @param \Closure(): Fragment $place
     */
    public function placeItem(\Closure $place): Fragment
    {
        ($this->arm)(true);
        try {
            return $place();
        } finally {
            // A placement reused whole never reaches the box that takes the flag
            ($this->arm)(false);
        }
    }
}
