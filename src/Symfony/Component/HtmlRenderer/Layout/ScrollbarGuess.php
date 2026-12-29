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
 * Stops a layout pass once the children of a scroll container without its vertical scrollbar reach past its height.
 *
 * The layout engine catches it and starts the pass again with the scrollbar;
 * it never leaves the engine: it is control flow, not an error, so it does not
 * implement the ExceptionInterface of the component. It is thrown only while
 * LayoutEngine::layout() places the root inside the try that catches it.
 *
 * @internal
 */
final class ScrollbarGuess extends \RuntimeException
{
    public function __construct(public readonly int $key)
    {
        parent::__construct('A scroll container overflows before its last child.');
    }
}
