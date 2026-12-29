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

use Symfony\Component\HtmlRenderer\Html\BoxBuilder;

/**
 * @internal
 */
final class FlowWitness
{
    private const MAX_FLOW_NODES = 40000;
    private const MAX_FLOW_BYTES = 33554432;
    /** Blocks nested deeper are hashed with the block around them, as box reuse builds them again anyway */
    private const MAX_WITNESS_DEPTH = 256;
    /** The scroll hints a retained flow takes again from the boxes of each frame: its witness hashes their presence, not their values */
    private const OFFSET_HINTS = [BoxBuilder::SCROLL_HINTS['scroll-x'], BoxBuilder::SCROLL_HINTS['scroll-y'], BoxBuilder::SCROLL_HINTS['scroll-from-x'], BoxBuilder::SCROLL_HINTS['scroll-from-y'], BoxBuilder::SCROLL_HINTS['scroll-progress']];
    /** @var \WeakMap<Box, array{string, int, int, int, array<string, array<string, string>>, list<Box>}|false> */
    private \WeakMap $subtreeWitnesses;
    /** @var array{?\WeakReference<\Dom\Document>, ?string}|null */
    private ?array $witnessScope = null;
    /** @var array<string, array{string, int}|false> The digests and sizes of the styles a witness has met, or false for those that keep a flow from being retained */
    private array $witnessStyles = [];
    /** The totals of the shared subtrees of unchanged placements: nodes, text bytes, flow bytes, serialization work and style pool entries */
    private ?\WeakMap $sharedSubtrees = null;
    /** @var \WeakMap<Fragment, float> The nodes and bytes of the subtrees with children of the flows small enough to retain, as bytes * (MAX_FLOW_NODES + 1) + nodes: a float holds it exactly on 32-bit platforms too */
    private \WeakMap $flowTotals;

    public function __construct()
    {
        $this->subtreeWitnesses = new \WeakMap();
        $this->flowTotals = new \WeakMap();
    }

    /** @return array{key: string, offsets: array<string, array<string, string>>}|null */
    public function witness(Box $root, float $width, float $height): ?array
    {
        // Every box records the base URL of its node, which the document can change without changing any node
        $document = $root->node?->ownerDocument;
        if (null === $this->witnessScope || $this->witnessScope[0]?->get() !== $document || $this->witnessScope[1] !== $root->node?->baseURI) {
            $this->subtreeWitnesses = new \WeakMap();
            $this->witnessScope = [null === $document ? null : \WeakReference::create($document), $root->node?->baseURI];
        }
        try {
            $witness = $this->subtreeWitness($root, 0);
        } finally {
            $this->witnessStyles = [];
        }
        if (false === $witness) {
            return null;
        }
        // Each block keeps the scroll offsets of its own boxes, which a block nested deep would otherwise repeat at every level
        $offsets = [];
        $blocks = [$witness];
        while ($blocks) {
            [, , , , $blockOffsets, $nested] = array_pop($blocks);
            foreach ($blockOffsets as $role => $offset) {
                if (isset($offsets[$role]) && $offsets[$role] !== $offset) {
                    return null;
                }
                $offsets[$role] = $offset;
            }
            foreach ($nested as $block) {
                $blocks[] = $this->subtreeWitnesses[$block];
            }
        }

        $key = hash_init('sha256');
        hash_update($key, pack('dd', $width, $height).$witness[0]);

        return ['key' => hash_final($key), 'offsets' => $offsets];
    }

    /**
     * @param \WeakMap<\Dom\Element, list<array{Box, array, Fragment, float}>>|null $placementReuse
     * @param \WeakMap<Fragment, true>                                              $placementRoots
     */
    public function flowSize(Fragment &$root, ?\WeakMap $placementReuse, \WeakMap $placementRoots): bool
    {
        $stack = [$root];
        $nodes = $bytes = 0;
        // The fragments with children being walked, with the totals and the stack height before their subtree, and those walked, kept once the flow is
        $open = $walked = $walkedTotals = [];
        while (true) {
            // A subtree is walked once the stack is back to its height: its totals are what was added since
            while ($open && \count($stack) === $open[\count($open) - 1][3]) {
                [$parent, $openNodes, $openBytes] = array_pop($open);
                $walked[] = $parent;
                $walkedTotals[] = ($bytes - $openBytes) * (self::MAX_FLOW_NODES + 1.0) + $nodes - $openNodes;
            }
            if (!$stack) {
                break;
            }
            $fragment = array_pop($stack);
            if (null !== $shared = $this->sharedSubtrees[$fragment] ?? null) {
                $nodes += $shared[0];
                $bytes += $shared[2];
                if ($nodes > self::MAX_FLOW_NODES) {
                    return false;
                }
                if ($bytes > self::MAX_FLOW_BYTES) {
                    unset($stack);

                    return $this->shareFlowStyles($root, $placementReuse, $placementRoots);
                }
                continue;
            }
            // Fragments are readonly, so a subtree walked before adds up the same totals, whenever no limit can be reached in it
            if (null !== $totals = $this->flowTotals[$fragment] ?? null) {
                $subtreeNodes = (int) fmod($totals, self::MAX_FLOW_NODES + 1);
                $subtreeBytes = (int) (($totals - $subtreeNodes) / (self::MAX_FLOW_NODES + 1));
                if ($nodes + $subtreeNodes + \count($stack) <= self::MAX_FLOW_NODES && $bytes + $subtreeBytes <= self::MAX_FLOW_BYTES) {
                    $nodes += $subtreeNodes;
                    $bytes += $subtreeBytes;

                    continue;
                }
            }
            if (++$nodes > self::MAX_FLOW_NODES || \count($stack) + \count($fragment->children) > self::MAX_FLOW_NODES - $nodes) {
                return false;
            }
            $before = $bytes;
            $bytes += \strlen($fragment->text ?? '') + 256;
            foreach ($fragment->style as $key => $value) {
                $bytes += \strlen($key) + \strlen($value) + 64;
            }
            if (null !== $fragment->image || null !== $fragment->content || null !== $fragment->run && (null !== $fragment->run->caretPositions || null !== $fragment->run->sourceOffsets || null !== $fragment->run->selection)) {
                return false;
            }
            if ($bytes > self::MAX_FLOW_BYTES) {
                unset($stack);

                return $this->shareFlowStyles($root, $placementReuse, $placementRoots);
            }
            if ($fragment->children) {
                $open[] = [$fragment, $nodes - 1, $before, \count($stack)];
                foreach (array_reverse($fragment->children) as $child) {
                    $stack[] = $child;
                }
            }
        }
        foreach ($walked as $index => $fragment) {
            $this->flowTotals[$fragment] = $walkedTotals[$index];
        }

        return true;
    }

    /**
     * @param non-empty-array<string, array<string, string>> $flowOffsets The scroll hints of the boxes, by node and pseudo-element
     */
    public static function flowFragment(Fragment $fragment, array $flowOffsets): Fragment
    {
        if (null === $fragment->node) {
            return $fragment;
        }
        $offsets = $flowOffsets[spl_object_id($fragment->node).':'.($fragment->pseudoElement ?? '')] ?? null;
        if (null === $offsets && !isset($fragment->style[self::OFFSET_HINTS[0]], $fragment->style[self::OFFSET_HINTS[1]])) {
            return $fragment;
        }
        $style = $fragment->style;
        foreach (self::OFFSET_HINTS as $hint) {
            if (\array_key_exists($hint, $style)) {
                if (null === $offset = $offsets[$hint] ?? null) {
                    unset($style[$hint]);
                } else {
                    $style[$hint] = $offset;
                }
            }
        }

        return $style === $fragment->style
            ? $fragment
            : new Fragment(
                $fragment->node,
                $fragment->bounds,
                $style,
                $fragment->text,
                $fragment->children,
                $fragment->image,
                $fragment->transform,
                $fragment->backgrounds,
                $fragment->run,
                $fragment->pseudoElement,
                $fragment->topLayer,
                $fragment->scroll,
                $fragment->borderImage,
                $fragment->anchor,
                $fragment->content,
                $fragment->surfaceBackground,
                $fragment->outline,
                $fragment->shadows,
                $fragment->fieldset,
                $fragment->clip,
                $fragment->mask,
                $fragment->paintOrder,
            );
    }

    /**
     * Hashes what the flow of a box subtree is laid out from: the boxes, and the nodes under the node of the box.
     *
     * Each block of an element in the subtree is hashed apart, and kept for as long as the box lives. Boxes are readonly,
     * and a box reaches a later build only when the build finds unchanged everything it was built from, nodes, attributes,
     * texts and styles of the subtree included, so a kept hash stays that of its subtree.
     *
     * @return array{string, int, int, int, array<string, array<string, string>>, list<Box>}|false The hash, the counts of nodes and boxes, the bytes, the scroll offsets of the boxes outside nested blocks and the nested blocks of the subtree, or false when its flow cannot be retained
     */
    private function subtreeWitness(Box $box, int $depth): array|false
    {
        if (null !== $known = $this->subtreeWitnesses[$box] ?? null) {
            return $known;
        }
        $hash = hash_init('sha256');
        // The hash takes the records in chunks, as one call per record costs more than the hashing
        $records = '';
        $nodes = $boxes = $bytes = 0;
        $offsets = $styles = $blocks = $nested = [];
        $stack = [$box];
        while ($stack) {
            $current = array_pop($stack);
            if ($current !== $box && $depth < self::MAX_WITNESS_DEPTH && 'block' === $current->display && null === $current->pseudoElement && $current->node instanceof \Dom\Element) {
                if (false === $block = $this->subtreeWitness($current, $depth + 1)) {
                    return $this->subtreeWitnesses[$box] = false;
                }
                $nodes += $block[1];
                $boxes += $block[2];
                $bytes += $block[3];
                if ($nodes > self::MAX_FLOW_NODES || $boxes > self::MAX_FLOW_NODES || $bytes > self::MAX_FLOW_BYTES) {
                    return $this->subtreeWitnesses[$box] = false;
                }
                $nested[] = $current;
                // The nodes of the block are in its hash, which the walk of the nodes below takes in their place
                $blocks[spl_object_id($current->node)][] = $block[0];
                $records .= serialize(['block', $block[0]]);
                continue;
            }
            // The counts include those of nested blocks, which the stack holds once each: it is bounded on its own
            if (++$boxes > self::MAX_FLOW_NODES || \count($stack) + \count($current->children) > self::MAX_FLOW_NODES) {
                return $this->subtreeWitnesses[$box] = false;
            }
            $style = $current->style;
            if ($current->hasUnretainableParts()
                || !\in_array($current->display, ['block', 'inline', 'none'], true)) {
                return $this->subtreeWitnesses[$box] = false;
            }
            $base = $current->node?->baseURI;
            $bytes += \strlen($base ?? '');
            if ($bytes > self::MAX_FLOW_BYTES) {
                return $this->subtreeWitnesses[$box] = false;
            }
            $owner = null === $current->node ? null : spl_object_id($current->node);
            if (null !== $owner) {
                $role = $owner.':'.($current->pseudoElement ?? '');
                $offset = [];
                foreach (self::OFFSET_HINTS as $hint) {
                    if (\array_key_exists($hint, $style)) {
                        $offset[$hint] = $style[$hint];
                        $style[$hint] = '';
                    }
                }
                if (isset($offsets[$role]) && $offsets[$role] !== $offset) {
                    return $this->subtreeWitnesses[$box] = false;
                }
                $offsets[$role] = $offset;
            }
            $attributes = [];
            if ($current->node instanceof \Dom\Element) {
                if (\in_array($current->node->localName, ['iframe', 'object', 'embed', 'input', 'textarea', 'select', 'button', 'video', 'audio', 'canvas'], true)) {
                    return $this->subtreeWitnesses[$box] = false;
                }
                foreach ($current->node->attributes as $attribute) {
                    $bytes += \strlen($attribute->namespaceURI ?? '') + \strlen($attribute->name) + \strlen($attribute->value) + 64;
                    if ($bytes > self::MAX_FLOW_BYTES) {
                        return $this->subtreeWitnesses[$box] = false;
                    }
                    $attributes[] = [$attribute->namespaceURI, $attribute->name, $attribute->value];
                }
            }
            // Boxes share few distinct styles: each is checked and digested once per witness, and referred to by its number
            // within a block once the block has met its digest
            $serializedStyle = serialize($style);
            if (!isset($this->witnessStyles[$serializedStyle])) {
                $this->witnessStyles[$serializedStyle] = $this->witnessStyle($style, $serializedStyle);
            }
            if (false === $known = $this->witnessStyles[$serializedStyle]) {
                return $this->subtreeWitnesses[$box] = false;
            }
            [$digest, $styleBytes] = $known;
            if (!isset($styles[$digest])) {
                $styles[$digest] = \count($styles);
                $records .= serialize($digest);
            }
            $styleNumber = $styles[$digest];
            $bytes += \strlen($current->text ?? '') + \strlen($current->display) + \strlen($current->pseudoElement ?? '') + 256 + $styleBytes;
            if ($bytes > self::MAX_FLOW_BYTES) {
                return $this->subtreeWitnesses[$box] = false;
            }
            $records .= serialize([$owner, $current->display, $styleNumber, $current->text, $current->pseudoElement, \count($current->children), $attributes, $base]);
            if (\strlen($records) > 65536) {
                hash_update($hash, $records);
                $records = '';
            }
            foreach (array_reverse($current->children) as $child) {
                $stack[] = $child;
            }
        }

        $stack = null === $box->node ? [] : [$box->node];
        while ($stack) {
            $node = array_pop($stack);
            // A nested block on the node of this one, as some elements have, holds all the nodes below
            if (null !== $block = $blocks[spl_object_id($node)] ?? null) {
                $records .= serialize(['block', $block]);
                continue;
            }
            if (++$nodes > self::MAX_FLOW_NODES) {
                return $this->subtreeWitnesses[$box] = false;
            }
            $bytes += \strlen($node->nodeName) + \strlen($node instanceof \Dom\CharacterData ? $node->data : '') + 128;
            if ($bytes > self::MAX_FLOW_BYTES) {
                return $this->subtreeWitnesses[$box] = false;
            }
            $records .= serialize([$node->nodeType, $node->nodeName, $node->childNodes->length, $node instanceof \Dom\CharacterData ? $node->data : null]);
            if ($node instanceof \Dom\Element) {
                foreach ($node->attributes as $attribute) {
                    $bytes += \strlen($attribute->namespaceURI ?? '') + \strlen($attribute->name) + \strlen($attribute->value) + 64;
                    if ($bytes > self::MAX_FLOW_BYTES) {
                        return $this->subtreeWitnesses[$box] = false;
                    }
                    $records .= serialize([$attribute->namespaceURI, $attribute->name, $attribute->value]);
                }
            }
            $records .= ';';
            if (\strlen($records) > 65536) {
                hash_update($hash, $records);
                $records = '';
            }
            for ($child = $node->lastChild; null !== $child; $child = $child->previousSibling) {
                if (\count($stack) >= self::MAX_FLOW_NODES) {
                    return $this->subtreeWitnesses[$box] = false;
                }
                $stack[] = $child;
            }
        }
        hash_update($hash, $records);

        return $this->subtreeWitnesses[$box] = [hash_final($hash, true), $nodes, $boxes, $bytes, $offsets, $nested];
    }

    /**
     * @param array<string, string> $style
     *
     * @return array{string, int}|false The digest and the size of a style, or false when it keeps a flow from being retained
     */
    private function witnessStyle(array $style, string $serializedStyle): array|false
    {
        // The scroll hints left out of the style take no part in these checks
        if ('static' !== ($style['position'] ?? 'static') || 'none' !== ($style['float'] ?? 'none')
            || 'none' !== ($style['transform'] ?? 'none') || 'none' !== ($style['box-shadow'] ?? 'none') || 'none' !== ($style['text-shadow'] ?? 'none')
            || 'none' !== ($style['animation-name'] ?? 'none') || 'none' !== ($style['animation'] ?? 'none') || 'none' !== ($style['transition'] ?? 'none') || 'none' !== ($style['transition-property'] ?? 'none')
            || 'none' !== ($style['filter'] ?? 'none') || '1' !== ($style['opacity'] ?? '1') || 'none' !== ($style['contain'] ?? 'none') || isset($style['-renderer-atomic-inline'])) {
            return false;
        }
        $styleBytes = 0;
        foreach ($style as $key => $value) {
            $styleBytes += \strlen($key) + \strlen($value) + 64;
        }
        $digest = hash_init('sha256');
        hash_update($digest, $serializedStyle);

        return [hash_final($digest, true), $styleBytes];
    }

    /**
     * The bytes of the fragments of a flow before their styles, shared subtrees by their totals, or null when the flow
     * passes the node or byte limits or holds an image, replaced content or a text run with carets, offsets or a selection.
     */
    private function flowBytes(Fragment $root): ?int
    {
        $stack = [$root];
        $nodes = $bytes = 0;
        while ($stack) {
            $fragment = array_pop($stack);
            if (null !== $shared = $this->sharedSubtrees[$fragment] ?? null) {
                $nodes += $shared[0];
                $bytes += $shared[1];
                if ($nodes > self::MAX_FLOW_NODES || $bytes > self::MAX_FLOW_BYTES) {
                    return null;
                }
                continue;
            }
            if (++$nodes > self::MAX_FLOW_NODES || \count($stack) + \count($fragment->children) > self::MAX_FLOW_NODES - $nodes
                || null !== $fragment->image || null !== $fragment->content || null !== $fragment->run && (null !== $fragment->run->caretPositions || null !== $fragment->run->sourceOffsets || null !== $fragment->run->selection)) {
                return null;
            }
            $bytes += \strlen($fragment->text ?? '') + 256;
            if ($bytes > self::MAX_FLOW_BYTES) {
                return null;
            }
            foreach (array_reverse($fragment->children) as $child) {
                $stack[] = $child;
            }
        }

        return $bytes;
    }

    /**
     * @param \WeakMap<\Dom\Element, list<array{Box, array, Fragment, float}>>|null $placementReuse
     * @param \WeakMap<Fragment, true>                                              $placementRoots
     */
    private function shareFlowStyles(Fragment &$root, ?\WeakMap $placementReuse, \WeakMap $placementRoots): bool
    {
        if (null === $bytes = $this->flowBytes($root)) {
            return false;
        }

        $stack = [$root];
        $order = $styles = $pool = $own = [];
        // Repeated styles need a serialization work limit even when their shared data fits.
        $remainingWork = self::MAX_FLOW_BYTES;
        while ($stack) {
            $fragment = array_pop($stack);
            if (null !== $shared = $this->sharedSubtrees[$fragment] ?? null) {
                if ($shared[3] > $remainingWork) {
                    return false;
                }
                $remainingWork -= $shared[3];
                foreach ($shared[4] as $key => [$cost, $style]) {
                    if (isset($pool[$key])) {
                        if ($pool[$key] !== $style) {
                            return false;
                        }
                    } else {
                        if (($bytes += $cost) > self::MAX_FLOW_BYTES) {
                            return false;
                        }
                        $pool[$key] = $style;
                    }
                }
                $order[] = $fragment;
                continue;
            }
            $cost = 0;
            $work = 32;
            foreach ($fragment->style as $key => $value) {
                if (!\is_string($value) || null !== \ReflectionReference::fromArrayElement($fragment->style, $key)) {
                    return false;
                }
                $size = \strlen($key) + \strlen($value);
                $cost += $size + 64;
                $work += $size + 32;
                if ($cost > self::MAX_FLOW_BYTES || $work > $remainingWork) {
                    return false;
                }
            }
            $remainingWork -= $work;
            // The pool compares the arrays it shares, so a fast hash is enough
            $key = hash('xxh128', serialize($fragment->style), true);
            if (isset($pool[$key])) {
                if ($pool[$key] !== $fragment->style) {
                    return false;
                }
            } else {
                if (($bytes += $cost) > self::MAX_FLOW_BYTES) {
                    return false;
                }
                $pool[$key] = $fragment->style;
            }
            $styles[spl_object_id($fragment)] = $pool[$key];
            $own[spl_object_id($fragment)] = [\strlen($fragment->text ?? '') + 256, $cost, $work, $key];
            $order[] = $fragment;
            foreach (array_reverse($fragment->children) as $child) {
                $stack[] = $child;
            }
        }

        // Count each style once only after rebuilding the retained graph with shared arrays.
        $replacements = [];
        foreach (array_reverse($order) as $fragment) {
            if (isset($this->sharedSubtrees[$fragment])) {
                $replacements[spl_object_id($fragment)] = $fragment;
                continue;
            }
            $children = \array_map(static fn (Fragment $child): Fragment => $replacements[spl_object_id($child)], $fragment->children);
            $replacements[spl_object_id($fragment)] = new Fragment(
                $fragment->node,
                $fragment->bounds,
                $styles[spl_object_id($fragment)],
                $fragment->text,
                $children,
                $fragment->image,
                $fragment->transform,
                $fragment->backgrounds,
                $fragment->run,
                $fragment->pseudoElement,
                $fragment->topLayer,
                $fragment->scroll,
                $fragment->borderImage,
                $fragment->anchor,
                $fragment->content,
                $fragment->surfaceBackground,
                $fragment->outline,
                $fragment->shadows,
                $fragment->fieldset,
                $fragment->clip,
                $fragment->mask,
                $fragment->paintOrder,
            );
        }
        $root = $replacements[spl_object_id($root)];
        $this->sharedSubtrees ??= new \WeakMap();
        $totals = [];
        foreach (array_reverse($order) as $fragment) {
            $id = spl_object_id($fragment);
            if (isset($this->sharedSubtrees[$fragment])) {
                $totals[$id] = $this->sharedSubtrees[$fragment];
                continue;
            }
            [$text, $cost, $work, $key] = $own[$id];
            $total = [1, $text, $text + $cost, $work, [$key => [$cost, $styles[$id]]]];
            foreach ($fragment->children as $child) {
                $childTotal = $totals[spl_object_id($child)];
                $total[0] += $childTotal[0];
                $total[1] += $childTotal[1];
                $total[2] += $childTotal[2];
                $total[3] += $childTotal[3];
                $total[4] += $childTotal[4];
            }
            $totals[$id] = $total;
        }
        $placementReuse ??= new \WeakMap();
        foreach ($placementReuse as $node => $placements) {
            foreach ($placements as $index => $placement) {
                if (null !== $replacement = $replacements[spl_object_id($placement[2])] ?? null) {
                    $placements[$index][2] = $replacement;
                    if (isset($placementRoots[$placement[2]])) {
                        $placementRoots[$replacement] = true;
                    }
                    // The next frames add up the shared subtree of an unchanged placement instead of walking it
                    $this->sharedSubtrees[$replacement] ??= $totals[spl_object_id($placement[2])];
                }
            }
            $placementReuse[$node] = $placements;
        }

        return true;
    }
}
