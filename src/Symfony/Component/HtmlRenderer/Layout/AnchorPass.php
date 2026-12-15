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
    /** @var array<string, \Dom\Node|null> The layers placed without their subtrees, which they lay out again, and their nodes */
    public array $deferred = [];
    /**
     * What each fragment path holds, in a tree of the paths: the layer keys and the elements collected at the path, and
     * the paths inside it, so that a subtree laid out again forgets what was collected in it without reading the rest.
     *
     * @var array{0: array<string, true>, 1: array<int, \Dom\Element>, 2: array<int, array>}
     */
    public array $collected = [[], [], []];
    // How many of them the last collection met
    public int $deferredMet = 0;
    // Whether a layer laid out again left any
    public bool $deferredAny = false;
    /**
     * The fragments put in the tree by path, in a tree of the paths: the copies of the fragments around them are made
     * once, at the end of the pass.
     *
     * @var array{0: Fragment|null, 1: array<int, array>}
     */
    public array $replaced = [null, []];

    public function __construct(
        public readonly FormattingContextHostInterface $host,
        public Fragment $root,
        public readonly float $initialOverflowHeight,
        public readonly bool $deferNested = false,
    ) {
        $this->anchors = new \SplObjectStorage();
        $this->owners = new \SplObjectStorage();
        $this->principalPaths = new \SplObjectStorage();
    }
}
