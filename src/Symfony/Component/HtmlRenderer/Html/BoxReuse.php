<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Html;

use Symfony\Component\HtmlRenderer\Layout\Box;

/**
 * Keeps the boxes of plain block subtrees from one build to the next.
 *
 * A subtree is kept with a print of everything its build read from the document: its nodes, their attributes,
 * texts and comments, computed styles and states. It is reused while the print matches. Subtrees whose boxes depend on the
 * rest of the document or change it for what follows, such as form controls, built-in replaced elements, list
 * items, counters, generated content or anchored boxes, are never kept. Host replaced content is kept while the
 * callback returns the same object.
 *
 * @internal
 */
final class BoxReuse
{
    private const OPAQUE = ['input', 'textarea', 'select', 'button', 'option', 'optgroup', 'datalist', 'img', 'svg', 'video', 'audio', 'object', 'embed', 'iframe', 'canvas', 'details', 'summary', 'progress', 'meter', 'q', 'dialog', 'slot', 'template'];
    private const COUNTERS = ['counter-reset', 'counter-increment', 'counter-set'];
    /** The values the print or the reads of one kept subtree may hold */
    public const MAX_ENTRY_VALUES = 8192;
    /** The values all prints and reads kept by one build may hold */
    private const MAX_VALUES = 131072;
    /** The values the prints of one build may visit, since nested blocks visit the nodes they share again */
    private const MAX_VISITS = 131072;

    private \WeakMap $kept;
    private \WeakMap $next;
    private ?array $key = null;
    /** @var array{string, \SplObjectStorage<\Dom\Element, array<string, string>>, \SplObjectStorage<\Dom\Element, array<array-key, mixed>>}|null The revision of the document, the styles and the states the last build was given */
    private ?array $source = null;
    /** @var \WeakMap<\Dom\Element, true>|null The elements holding one whose state changed since the last build, when nothing else did */
    private ?\WeakMap $changed = null;
    private int $budget = self::MAX_VALUES;
    private int $visits = self::MAX_VISITS;

    public function __construct()
    {
        $this->kept = new \WeakMap();
        $this->next = new \WeakMap();
    }

    /**
     * Starts a build; boxes kept by an earlier build with other inputs are dropped.
     *
     * @param array{string, \SplObjectStorage<\Dom\Element, array<string, string>>, \SplObjectStorage<\Dom\Element, array<array-key, mixed>>}|null $source The revision of the document, the styles and the states of the build
     */
    public function begin(array $key, ?array $source = null): void
    {
        if ($key !== $this->key) {
            $this->kept = new \WeakMap();
        }
        $this->changed = null;
        if (null !== $source && null !== $this->source && $key === $this->key && $source[0] === $this->source[0] && $source[1] === $this->source[1]) {
            $this->changed = self::changedStates($this->source[2], $source[2]);
        }
        $this->source = $source;
        $this->key = $key;
        $this->next = new \WeakMap();
        $this->budget = self::MAX_VALUES;
        $this->visits = self::MAX_VISITS;
    }

    /**
     * Ends a build; only the subtrees built or reused by it stay kept.
     */
    public function end(): void
    {
        $this->kept = $this->next;
        $this->next = new \WeakMap();
    }

    public function find(\Dom\Element $element): ?array
    {
        return $this->kept[$element] ?? null;
    }

    /**
     * Whether the subtree of an element holds the nodes, styles and states the last build found: the document has the
     * same revision, the styles are the same and no state in the subtree changed, so its print matches.
     */
    public function unchanged(\Dom\Element $element): bool
    {
        return null !== $this->changed && !isset($this->changed[$element]);
    }

    /**
     * @param array{box: Box, inherited: array, depth: int, print: list<mixed>, reads: list<array>, fragments: int, alternatives: int} $entry
     */
    public function keep(\Dom\Element $element, array $entry): void
    {
        $size = \count($entry['print']) + \count($entry['reads']);
        if ($size <= $this->budget) {
            $this->budget -= $size;
            $this->next[$element] = $entry;
        }
    }

    /**
     * Keeps the subtrees kept inside a reused one, which its build did not visit.
     *
     * @param list<mixed> $print
     */
    public function keepInside(\Dom\Element $element, array $print): void
    {
        foreach ($print as $value) {
            if ($value instanceof \Dom\Element && $value !== $element && null !== $entry = $this->kept[$value] ?? null) {
                $this->keep($value, $entry);
            }
        }
    }

    /**
     * @param \SplObjectStorage<\Dom\Element, array<string, string>>   $styles
     * @param \SplObjectStorage<\Dom\Element, array<array-key, mixed>> $states
     *
     * @return list<mixed>|null The print, or null when the subtree cannot be kept
     */
    public function fingerprint(\Dom\Element $root, \SplObjectStorage $styles, \SplObjectStorage $states): ?array
    {
        return $this->walk($root, $styles, $states, null, min($this->budget, self::MAX_ENTRY_VALUES));
    }

    /**
     * @param \SplObjectStorage<\Dom\Element, array<string, string>>   $styles
     * @param \SplObjectStorage<\Dom\Element, array<array-key, mixed>> $states
     * @param list<mixed>                                              $print
     */
    public function matches(\Dom\Element $root, \SplObjectStorage $styles, \SplObjectStorage $states, array $print): bool
    {
        return null !== $this->walk($root, $styles, $states, $print, \count($print));
    }

    /**
     * @param \SplObjectStorage<\Dom\Element, array<string, string>>   $styles
     * @param \SplObjectStorage<\Dom\Element, array<array-key, mixed>> $states
     * @param list<mixed>|null                                         $stored
     */
    private function walk(\Dom\Element $root, \SplObjectStorage $styles, \SplObjectStorage $states, ?array $stored, int $limit): ?array
    {
        $print = [];
        $index = 0;
        $count = null === $stored ? 0 : \count($stored);
        $stack = [$root];
        while ($stack) {
            $node = array_pop($stack);
            if (--$this->visits < 0) {
                return null;
            }
            $values = [$node];
            if ($node instanceof \Dom\Element) {
                if (Namespaces::HTML !== $node->namespaceURI || \in_array($node->localName, self::OPAQUE, true)) {
                    return null;
                }
                $style = $styles[$node] ?? null;
                foreach (self::COUNTERS as $property) {
                    if (isset($style[$property]) && 'none' !== $style[$property] && 'none' !== strtolower(trim($style[$property]))) {
                        return null;
                    }
                }
                $values[] = $style;
                $values[] = $states[$node] ?? null;
                foreach ($node->attributes as $attribute) {
                    $values[] = $attribute->namespaceURI."\0".$attribute->name."\0".$attribute->value;
                }
                $children = $node->childNodes;
                $values[] = $children->length;
                for ($child = $node->lastChild; null !== $child; $child = $child->previousSibling) {
                    $stack[] = $child;
                }
            } elseif ($node instanceof \Dom\CharacterData) {
                // Comments too: the layout retained for unchanged nodes takes them, as it takes everything the subtree holds
                $values[] = $node->data;
            }
            if (null === $stored) {
                if (\count($print) + \count($values) > $limit) {
                    return null;
                }
                array_push($print, ...$values);
                continue;
            }
            foreach ($values as $value) {
                if ($index >= $count || $stored[$index++] !== $value) {
                    return null;
                }
            }
        }

        if (null !== $stored && $index !== $count) {
            return null;
        }

        return $print;
    }

    /**
     * @param \SplObjectStorage<\Dom\Element, array<array-key, mixed>> $previous
     * @param \SplObjectStorage<\Dom\Element, array<array-key, mixed>> $current
     *
     * @return \WeakMap<\Dom\Element, true>
     */
    private static function changedStates(\SplObjectStorage $previous, \SplObjectStorage $current): \WeakMap
    {
        /** @var \WeakMap<\Dom\Element, true> $changed */
        $changed = new \WeakMap();
        foreach ([$previous, $current] as $states) {
            foreach ($states as $element) {
                if (($previous[$element] ?? null) !== ($current[$element] ?? null)) {
                    for ($node = $element; null !== $node && !isset($changed[$node]); $node = $node->parentElement) {
                        $changed[$node] = true;
                    }
                }
            }
        }

        return $changed;
    }
}
