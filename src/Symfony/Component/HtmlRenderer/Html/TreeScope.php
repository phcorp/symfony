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
final class TreeScope
{
    public static function root(\Dom\Node $node): \Dom\Node
    {
        return $node->getRootNode();
    }

    /**
     * The elements, their attributes and the nodes of a class of character data under a node, in document order. A walk:
     * libxml2 sorts the result of an XPath query in quadratic time when a parent holds many comments.
     *
     * @param class-string<\Dom\CharacterData> $data
     *
     * @return list<\Dom\Node>
     */
    public static function sourceNodes(\Dom\Node $root, string $data): array
    {
        $nodes = [];
        for ($node = $root->firstChild; null !== $node;) {
            if ($node instanceof \Dom\Element) {
                $nodes[] = $node;
                foreach ($node->attributes as $attribute) {
                    $nodes[] = $attribute;
                }
            } elseif ($node instanceof $data) {
                $nodes[] = $node;
            }
            if (null !== $child = $node->firstChild) {
                $node = $child;

                continue;
            }
            while (null === $node->nextSibling) {
                if ($root === $node = $node->parentNode) {
                    break 2;
                }
            }
            $node = $node->nextSibling;
        }

        return $nodes;
    }

    public static function getElementById(\Dom\Node $origin, string $id): ?\Dom\Element
    {
        if ('' === $id) {
            return null;
        }
        $root = self::root($origin);
        if ($root instanceof \Dom\Document && null !== $element = $root->getElementById($id)) {
            return $element;
        }
        if (!$root instanceof \Dom\Document && !$root instanceof \Dom\Element && !$root instanceof \Dom\DocumentFragment) {
            return null;
        }
        if ($root instanceof \Dom\Element && $root->getAttribute('id') === $id) {
            return $root;
        }
        foreach ($root->querySelectorAll('[id]') as $element) {
            if ($element->getAttribute('id') === $id) {
                return $element;
            }
        }

        return null;
    }
}
