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
 * Ends an anchor pass that would read a subtree it left to a layer that does not lay it out again: the pass starts over
 * without leaving any. It never leaves AnchorLayout.
 *
 * @internal
 */
final class AnchorPassRestart extends \RuntimeException
{
}
