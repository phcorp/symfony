<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Form;

use Symfony\Component\HtmlRenderer\Html\Namespaces;
use Symfony\Component\HtmlRenderer\Html\TreeScope;

/** @internal */
final class ControlState
{
    public static function isTextControl(\Dom\Element $element, string $inputType): bool
    {
        return 'textarea' === $element->localName || 'input' === $element->localName && !\in_array($inputType, ['hidden', 'checkbox', 'radio', 'button', 'submit', 'reset', 'image', 'range'], true);
    }

    public static function isButton(\Dom\Element $element): bool
    {
        return Namespaces::HTML === $element->namespaceURI && ('button' === $element->localName || 'input' === $element->localName && \in_array(strtolower($element->getAttribute('type') ?? 'text'), ['button', 'submit', 'reset'], true));
    }

    public static function formOwner(\Dom\Element $element): ?\Dom\Element
    {
        if (!$element->hasAttribute('form')) {
            return $element->closest('form');
        }
        $owner = TreeScope::getElementById($element, $element->getAttribute('form'));

        return null !== $owner && 'form' === strtolower($owner->localName) ? $owner : null;
    }

    public static function radioValidity(\Dom\Node|iterable $elements, ?\Closure $checked = null): \SplObjectStorage
    {
        $result = new \SplObjectStorage();
        foreach (self::radioGroups($elements, $checked) as $group) {
            foreach ($group['elements'] as $element) {
                $result[$element] = !$group['required'] || $group['checked'];
            }
        }

        return $result;
    }

    /**
     * @param \Dom\Node|iterable<\Dom\Element> $elements
     *
     * @return array<string, array{owner: \Dom\Node, name: string, required: bool, checked: bool, elements: list<\Dom\Element>}>
     */
    public static function radioGroups(\Dom\Node|iterable $elements, ?\Closure $checked = null): array
    {
        $scopes = [];
        if ($elements instanceof \Dom\Document || $elements instanceof \Dom\DocumentFragment || $elements instanceof \Dom\Element) {
            $root = TreeScope::root($elements);
            $scopes[spl_object_id($root)] = $root;
        } elseif ($elements instanceof \Dom\Node) {
            return [];
        } else {
            foreach ($elements as $element) {
                $root = TreeScope::root($element);
                $scopes[spl_object_id($root)] = $root;
            }
        }
        $groups = [];
        foreach ($scopes as $root) {
            if (!$root instanceof \Dom\Document && !$root instanceof \Dom\DocumentFragment && !$root instanceof \Dom\Element) {
                continue;
            }
            $inputs = $root instanceof \Dom\Element && 'input' === $root->localName ? [$root, ...$root->querySelectorAll('input')] : $root->querySelectorAll('input');
            foreach ($inputs as $element) {
                if (Namespaces::HTML !== $element->namespaceURI || 'radio' !== strtolower($element->getAttribute('type') ?? '')) {
                    continue;
                }
                $owner = self::formOwner($element) ?? $root;
                $name = $element->getAttribute('name') ?? '';
                $key = spl_object_id($owner).':'.('' === $name ? 'node:'.spl_object_id($element) : 'name:'.$name);
                $groups[$key] ??= ['owner' => $owner, 'name' => $name, 'required' => false, 'checked' => false, 'elements' => []];
                $groups[$key]['required'] = $groups[$key]['required'] || $element->hasAttribute('required');
                $groups[$key]['checked'] = $groups[$key]['checked'] || (null !== $checked ? $checked($element) : $element->hasAttribute('checked'));
                $groups[$key]['elements'][] = $element;
            }
        }

        return $groups;
    }

    public static function isInert(\Dom\Element $element): bool
    {
        for ($ancestor = $element; null !== $ancestor; $ancestor = $ancestor->parentElement) {
            if ($ancestor->hasAttribute('inert')) {
                return true;
            }
        }

        return false;
    }

    public static function isDisabled(\Dom\Element $element): bool
    {
        $tagName = strtolower($element->localName);
        if (!\in_array($tagName, ['button', 'input', 'select', 'textarea', 'fieldset', 'option', 'optgroup'], true)) {
            return false;
        }
        if ($element->hasAttribute('disabled')) {
            return true;
        }
        if ('option' === $tagName && 'optgroup' === $element->parentElement?->localName && $element->parentElement->hasAttribute('disabled')) {
            return true;
        }
        for ($child = $element, $ancestor = $element->parentElement; null !== $ancestor; $child = $ancestor, $ancestor = $ancestor->parentElement) {
            if ('fieldset' !== strtolower($ancestor->localName) || !$ancestor->hasAttribute('disabled')) {
                continue;
            }
            $legend = null;
            for ($candidate = $ancestor->firstElementChild; null !== $candidate; $candidate = $candidate->nextElementSibling) {
                if ('legend' === strtolower($candidate->localName)) {
                    $legend = $candidate;
                    break;
                }
            }
            if ($child !== $legend) {
                return true;
            }
        }

        return false;
    }
}
