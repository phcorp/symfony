<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Result;

use Symfony\Component\HtmlRenderer\Html\ComposedTree;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Paint\PaintOrder;

/** @internal */
final class PaintStepIndex
{
    /** @var array{\SplObjectStorage<\Dom\Node, null>, list<array<string, mixed>>}|null The nodes kept by the paint order that steps are looked for in, and that order */
    private ?array $keptOrder = null;
    private ?array $prunedOrder = null;

    /**
     * @param list<array<string, mixed>>|null $paintedSteps
     */
    public function __construct(private readonly Fragment $layout, private readonly ?array $paintedSteps, private readonly ComposedTree $tree, private readonly bool $composed)
    {
    }

    /** @return list<array<string, mixed>> */
    public function painted(): array
    {
        return $this->paintedSteps ?? $this->prunedOrder ??= PaintOrder::build($this->layout, true);
    }

    /**
     * Returns a paint order with the subtrees outside the clips left out, as scrolling leaves them unbuilt, except those
     * that hold these nodes or their ancestors, so that the steps of the nodes and of the containers around them are
     * those of the whole order.
     *
     * @param array<\Dom\Node> $nodes
     *
     * @return list<array<string, mixed>>
     */
    public function keeping(array $nodes): array
    {
        if (null !== $this->keptOrder && array_all($nodes, fn (\Dom\Node $node): bool => isset($this->keptOrder[0][$node]))) {
            return $this->keptOrder[1];
        }
        /** @var \SplObjectStorage<\Dom\Node, null> $kept */
        $kept = null === $this->keptOrder ? new \SplObjectStorage() : clone $this->keptOrder[0];
        foreach ($nodes as $node) {
            // Scroll containers around a node are its ancestors in the document, and in the tree that shadow roots compose
            for ($ancestor = $node; null !== $ancestor && !isset($kept[$ancestor]); $ancestor = $ancestor->parentNode) {
                $kept[$ancestor] = null;
            }
            for ($element = $node instanceof \Dom\Element ? $node : $node->parentElement; $this->composed && null !== $element; $element = $this->tree->parent($element)) {
                $kept[$element] = null;
            }
        }

        return ($this->keptOrder = [$kept, PaintOrder::build($this->layout, true, $kept)])[1];
    }
}
