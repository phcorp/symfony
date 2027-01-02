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

/** @internal */
final class Details
{
    /** @return iterable<\Dom\Element> */
    public static function group(\Dom\Element $details): iterable
    {
        $name = $details->getAttribute('name');
        $root = TreeScope::root($details);
        if (null === $name || '' === $name || !$root instanceof \Dom\Document && !$root instanceof \Dom\DocumentFragment && !$root instanceof \Dom\Element) {
            return;
        }
        foreach ($root->querySelectorAll('details') as $other) {
            if (Namespaces::HTML === $other->namespaceURI && $other->getAttribute('name') === $name) {
                yield $other;
            }
        }
    }

    /**
     * @param iterable<\Dom\Document|\Dom\DocumentFragment>             $roots
     * @param array<int, array{\Dom\Element, ?string, bool, \Dom\Node}> $previous
     *
     * @return array{array<int, array{\Dom\Element, ?string, bool, \Dom\Node}>, bool}
     */
    public static function normalize(iterable $roots, array $previous): array
    {
        $members = [];
        $changed = false;
        foreach ($roots as $root) {
            $groups = [];
            foreach ($root->querySelectorAll('details') as $details) {
                if (Namespaces::HTML !== $details->namespaceURI) {
                    continue;
                }
                $name = $details->getAttribute('name');
                $open = $details->hasAttribute('open');
                $members[] = [$details, $root];
                if (!$open || null === $name || '' === $name) {
                    continue;
                }
                $old = $previous[spl_object_id($details)] ?? null;
                $priority = null !== $old && $old[1] === $name && $old[3] === $root ? ($old[2] ? 1 : 2) : 0;
                $groups[$name][] = [$details, $priority];
            }
            foreach ($groups as $group) {
                $winner = $group[0];
                foreach ($group as $member) {
                    if ($member[1] > $winner[1]) {
                        $winner = $member;
                    }
                }
                foreach ($group as [$details]) {
                    if ($details !== $winner[0]) {
                        $details->removeAttribute('open');
                        $changed = true;
                    }
                }
            }
        }

        if (!$members) {
            return [[], $changed];
        }
        $next = [];
        foreach ($members as [$details, $root]) {
            // Keeping the element in its record leases the native PHP wrapper identity.
            $next[spl_object_id($details)] = [$details, $details->getAttribute('name'), $details->hasAttribute('open'), $root];
        }

        return [$next, $changed];
    }

    /**
     * Whether a node is the summary of a <details>, its first <summary> child: unlike a comparison with summary(), which
     * walks the children before it, this walks back to the <summary> before it only, so asking it of every child of a
     * <details> takes linear time.
     */
    public static function isSummary(\Dom\Element $details, \Dom\Node $node): bool
    {
        if (!$node instanceof \Dom\Element || $node->parentNode !== $details || 'summary' !== $node->localName) {
            return false;
        }
        for ($sibling = $node->previousElementSibling; null !== $sibling; $sibling = $sibling->previousElementSibling) {
            if ('summary' === $sibling->localName) {
                return false;
            }
        }

        return true;
    }

    public static function summary(\Dom\Element $details): ?\Dom\Element
    {
        for ($child = $details->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
            if ('summary' === $child->localName) {
                return $child;
            }
        }

        return null;
    }
}
