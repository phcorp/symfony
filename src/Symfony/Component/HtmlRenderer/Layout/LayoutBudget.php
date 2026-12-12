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
 * The work one layout may still do, shared by the engine and its formatting contexts.
 *
 * @internal
 */
final class LayoutBudget
{
    public int $justificationFragments;
    public int $inlineFragments;
    public float $imageShapeWork;
    public int $shapeFitWork;

    public function __construct()
    {
        $this->reset();
    }

    public function reset(): void
    {
        $this->justificationFragments = 100000;
        $this->inlineFragments = 100000;
        $this->imageShapeWork = 16777216.0;
        $this->shapeFitWork = 16777216;
    }
}
