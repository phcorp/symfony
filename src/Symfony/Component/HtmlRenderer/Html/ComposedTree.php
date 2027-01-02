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

use Symfony\Component\HtmlRenderer\Css\GeneratedContent;
use Symfony\Component\HtmlRenderer\RenderingResult;

/** @internal */
final class ComposedTree
{
    public function __construct(private ?\SplObjectStorage $parents = null)
    {
    }

    public function setParents(?\SplObjectStorage $parents): void
    {
        $this->parents = $parents;
    }

    public function parent(\Dom\Element $element): ?\Dom\Element
    {
        if (null === $this->parents) {
            return $element->parentElement;
        }
        $parent = $this->parents[$element] ?? null;

        return $parent instanceof \Dom\Element ? $parent : null;
    }

    public function contains(\Dom\Element $ancestor, \Dom\Element $element): bool
    {
        for ($depth = 0; null !== $element && $depth <= 512; ++$depth, $element = $this->parent($element)) {
            if ($ancestor === $element) {
                return true;
            }
        }

        return false;
    }

    public function isInert(\Dom\Element $element, ?RenderingResult $result = null): bool
    {
        for ($depth = 0; null !== $element && $depth <= 512; ++$depth, $element = $this->parent($element)) {
            if ($element->hasAttribute('inert')) {
                return true;
            }
            if (null !== $result) {
                $value = trim($result->getComputedStyle($element)['interactivity'] ?? 'auto', " \t\r\n\f");
                $value = str_replace("\r\n", "\n", $value);
                if (!str_contains($value, "\v") && 'inert' === strtolower(GeneratedContent::unescape($value))) {
                    return true;
                }
            }
        }

        return false;
    }
}
