<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Css;

/** @internal */
final class ListOrdinals
{
    /**
     * The ordinal of a list item, or of a ::before or ::after that is a list item of its own. Like Chrome, an item
     * counts in the nearest ol, ul or menu around it, among the items of that list's subtree in tree order (a ::before
     * after its element, an ::after after its element's contents), the contents of nested lists left out. With no list
     * around it, an element counts among its siblings, and a pseudo-element among its element's items.
     *
     * @param \SplObjectStorage<\Dom\Element, array<string, string>> $styles
     * @param \Closure(\Dom\Element, string): bool                   $listItem Whether a ::before or ::after is a list item
     * @param 'before'|'after'|null                                  $pseudo
     */
    public static function of(\Dom\Element $element, array &$cache, \SplObjectStorage $styles, \Closure $listItem, ?string $pseudo = null): int
    {
        $cache['ordinals'] ??= new \SplObjectStorage();
        if (null !== $ordinal = ($cache['ordinals'][$element] ?? [])[$pseudo ?? ''] ?? null) {
            return $ordinal;
        }
        $start = null !== $pseudo ? $element : $element->parentElement;
        if (null === $start) {
            return is_numeric($element->getAttribute('value')) ? CounterState::clamp((int) $element->getAttribute('value')) : 1;
        }
        $list = self::enclosingList($start, $cache) ?? $start;
        $cache['next'] ??= new \SplObjectStorage();
        if (!$cache['next']->offsetExists($list)) {
            $cache['next'][$list] = self::number($list, $cache['ordinals'], $styles, $listItem);
        }

        // What is not an item counts after them all
        return ($cache['ordinals'][$element] ?? [])[$pseudo ?? ''] ?? $cache['next'][$list];
    }

    /**
     * The list-item counter directives that Chrome adds to an element's own: an ol, ul or menu resets it, as its first
     * marker would count, and an li that is a list item counts it in its list's direction. An author's directive on
     * list-item takes precedence.
     *
     * @return array<string, array<string, int>>
     */
    public static function counterDirectives(\Dom\Element $element, array $style, array &$cache): array
    {
        if (self::isList($element)) {
            $reversed = self::reversed($element);
            // Unlike its first marker, the counter of a reversed list without a start counts down from 0, not from its number of items
            $start = 'ol' === $element->localName && is_numeric($element->getAttribute('start')) ? (int) $element->getAttribute('start') : (int) !$reversed;

            return ['counter-reset' => ['list-item' => CounterState::clamp($reversed ? $start + 1 : $start - 1)]];
        }
        if ('li' !== $element->localName || !str_contains($style['display'] ?? '', 'list-item') || null === $element->parentElement) {
            return [];
        }
        $list = self::enclosingList($element->parentElement, $cache);

        return ['counter-increment' => ['list-item' => null !== $list && self::reversed($list) ? -1 : 1]];
    }

    /**
     * Numbers the items of a list and returns the ordinal after them.
     *
     * @param \SplObjectStorage<\Dom\Element, array<string, int>>    $ordinals
     * @param \SplObjectStorage<\Dom\Element, array<string, string>> $styles
     * @param \Closure(\Dom\Element, string): bool                   $listItem
     */
    private static function number(\Dom\Element $list, \SplObjectStorage $ordinals, \SplObjectStorage $styles, \Closure $listItem): int
    {
        $items = $listItem($list, 'before') ? [[$list, 'before']] : [];
        if (self::isList($list)) {
            self::collect($list, $items, $styles, $listItem);
        } else {
            for ($child = $list->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
                if (self::isItem($child, $styles)) {
                    $items[] = [$child, ''];
                }
            }
        }
        if ($listItem($list, 'after')) {
            $items[] = [$list, 'after'];
        }
        $reversed = self::reversed($list);
        $step = $reversed ? -1 : 1;
        $start = $reversed ? \count($items) : 1;
        if ('ol' === $list->localName && is_numeric($list->getAttribute('start'))) {
            $start = CounterState::clamp((int) $list->getAttribute('start'));
        }
        // Like Chrome, the first item counts from the start less a step, not clamped
        $ordinal = $start - $step;
        foreach ($items as [$item, $name]) {
            $style = '' === $name ? $styles[$item] ?? [] : [];
            if (null !== $set = CounterState::parse($style['counter-set'] ?? 'none', 0)['list-item'] ?? null) {
                $ordinal = $set;
            } elseif ('' === $name && 'li' === $item->localName && is_numeric($item->getAttribute('value'))) {
                $ordinal = CounterState::clamp((int) $item->getAttribute('value'));
            } else {
                $ordinal = CounterState::clamp($ordinal + (CounterState::parse($style['counter-increment'] ?? 'none', 1, true)['list-item'] ?? $step));
            }
            // The items are kept with their ordinals, so that their ids stay theirs while the cascade runs
            $ordinals[$item] = ($ordinals[$item] ?? []) + [$name => $ordinal];
        }

        return CounterState::clamp($ordinal + $step);
    }

    /**
     * Collects the items of a list's subtree in tree order, without going into nested lists or elements not displayed.
     *
     * @param list<array{\Dom\Element, string}>                      $items
     * @param \SplObjectStorage<\Dom\Element, array<string, string>> $styles
     * @param \Closure(\Dom\Element, string): bool                   $listItem
     */
    private static function collect(\Dom\Element $list, array &$items, \SplObjectStorage $styles, \Closure $listItem): void
    {
        $node = $list->firstElementChild;
        while (null !== $node) {
            if (self::isItem($node, $styles)) {
                $items[] = [$node, ''];
            }
            $open = 'none' !== (($styles[$node] ?? [])['display'] ?? null) && !self::isList($node);
            if ($open && $listItem($node, 'before')) {
                $items[] = [$node, 'before'];
            }
            if ($open && null !== $node->firstElementChild) {
                $node = $node->firstElementChild;
                continue;
            }
            // Leaving an element adds its ::after, then goes to the next element in tree order
            while (null !== $node) {
                if ('none' !== (($styles[$node] ?? [])['display'] ?? null) && !self::isList($node) && $listItem($node, 'after')) {
                    $items[] = [$node, 'after'];
                }
                if (null !== $node->nextElementSibling) {
                    $node = $node->nextElementSibling;
                    break;
                }
                $node = $node->parentElement;
                if ($node === $list) {
                    $node = null;
                }
            }
        }
    }

    /**
     * The nearest list at or above an element, memoized for every element on the way so that deep trees stay linear.
     */
    private static function enclosingList(\Dom\Element $element, array &$cache): ?\Dom\Element
    {
        $cache['lists'] ??= new \SplObjectStorage();
        $lists = $cache['lists'];
        $path = [];
        for ($node = $element; null !== $node && !$lists->offsetExists($node) && !self::isList($node); $node = $node->parentElement) {
            $path[] = $node;
        }
        if (null !== $node && $lists->offsetExists($node)) {
            $node = $lists[$node];
        }
        foreach ($path as $element) {
            $lists[$element] = $node;
        }

        return $node;
    }

    private static function isList(\Dom\Element $element): bool
    {
        return \in_array($element->localName, ['ol', 'ul', 'menu'], true);
    }

    private static function reversed(\Dom\Element $list): bool
    {
        return 'ol' === $list->localName && null !== $list->getAttribute('reversed');
    }

    /**
     * @param \SplObjectStorage<\Dom\Element, array<string, string>> $styles
     */
    private static function isItem(\Dom\Element $element, \SplObjectStorage $styles): bool
    {
        return str_contains(($styles[$element] ?? [])['display'] ?? ('li' === $element->localName ? 'list-item' : ''), 'list-item');
    }
}
