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

    /** @var \SplObjectStorage<\Dom\Node, null>|false|null The nodes of the subtrees the painted order left out, or false when one has none */
    private \SplObjectStorage|false|null $prunedNodes = null;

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

        return ($this->keptOrder = [$kept, null !== $this->paintedSteps && $this->paints($this->paintedSteps, $kept) ? $this->paintedSteps : PaintOrder::build($this->layout, true, $kept)])[1];
    }

    /**
     * Whether the painted order already holds every step of these nodes: none of the subtrees it left out holds a fragment
     * of them, as a subtree only holds fragments of the node of its root and of the descendants of that node.
     *
     * @param list<array<string, mixed>>         $steps
     * @param \SplObjectStorage<\Dom\Node, null> $nodes
     */
    private function paints(array $steps, \SplObjectStorage $nodes): bool
    {
        if (null === $this->prunedNodes) {
            $this->prunedNodes = new \SplObjectStorage();
            foreach ($steps as $step) {
                if ('pruned' !== $step['type']) {
                    continue;
                }
                // An anonymous box can hold fragments of any node
                if (null === $node = $step['fragment']->node) {
                    $this->prunedNodes = false;
                    break;
                }
                $this->prunedNodes[$node] = null;
            }
        }
        if (false === $this->prunedNodes) {
            return false;
        }
        foreach ($nodes as $node) {
            if (isset($this->prunedNodes[$node])) {
                return false;
            }
            // Text right in a shadow root has no element that leads to its host, which is then not among the nodes
            if (!$node instanceof \Dom\Element && !$node instanceof \Dom\Document && !$node instanceof \Dom\DocumentFragment && null === $node->parentElement) {
                return false;
            }
        }

        return true;
    }
}
