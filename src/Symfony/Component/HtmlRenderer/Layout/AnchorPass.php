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
 * The state of one anchor positioning pass over a laid out tree.
 *
 * @internal
 */
final class AnchorPass
{
    /** @var array<string, array<string, mixed>> The anchored and picker layers, by stable key */
    public array $layers = [];
    /** @var array<string, int> 1 while a layer is being placed, 2 once placed */
    public array $states = [];
    // The transformed bounds, owning layer key and principal fragment path of each element
    public \SplObjectStorage $anchors;
    public \SplObjectStorage $owners;
    public \SplObjectStorage $principalPaths;

    public function __construct(
        public readonly FormattingContextHost $host,
        public Fragment $root,
        public readonly float $initialOverflowHeight,
    ) {
        $this->anchors = new \SplObjectStorage();
        $this->owners = new \SplObjectStorage();
        $this->principalPaths = new \SplObjectStorage();
    }
}
