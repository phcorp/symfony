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

/** @internal */
final class SelectOptions
{
    public static function isListBox(\Dom\Element $select): bool
    {
        return $select->hasAttribute('multiple') || self::displaySize($select) > 1;
    }

    public static function displaySize(\Dom\Element $select): int
    {
        return ControlValue::positiveInteger($select->getAttribute('size'), 4294967295) ?? ($select->hasAttribute('multiple') ? 4 : 1);
    }

    public static function options(\Dom\Element $select): array
    {
        $options = [];
        foreach ($select->querySelectorAll('option') as $option) {
            $group = 'optgroup' === strtolower($option->parentElement->localName ?? '') ? $option->parentElement : null;
            if (!$option->hasAttribute('disabled') && !$option->hasAttribute('hidden') && !$group?->hasAttribute('disabled')) {
                $options[] = $option;
            }
        }

        return $options;
    }

    public static function value(\Dom\Element $option): string
    {
        return $option->getAttribute('value') ?? self::text($option);
    }

    public static function label(\Dom\Element $option): string
    {
        $label = $option->getAttribute('label') ?? '';

        return '' !== $label ? $label : self::text($option);
    }

    public static function selected(\Dom\Element $select, ?array $values = null): array
    {
        $options = $select->querySelectorAll('option');
        $multiple = $select->hasAttribute('multiple');
        $selected = [];
        foreach ($options as $option) {
            if (null === $values ? $option->hasAttribute('selected') : \in_array(self::value($option), $values, true)) {
                if (!$multiple && null === $values) {
                    $selected = [$option];
                } else {
                    $selected[] = $option;
                    if (!$multiple) {
                        break;
                    }
                }
            }
        }
        if (!$selected && null === $values && !self::isListBox($select)) {
            foreach ($options as $option) {
                if (!$option->hasAttribute('disabled') && !('optgroup' === $option->parentElement?->localName && $option->parentElement->hasAttribute('disabled'))) {
                    $selected[] = $option;
                    break;
                }
            }
        }

        return $selected;
    }

    private static function text(\Dom\Element $option): string
    {
        $text = '';
        for ($node = $option->firstChild; null !== $node;) {
            if ($node instanceof \Dom\Text) {
                $text .= $node->data;
            }
            if (null !== $node->firstChild && !($node instanceof \Dom\Element && 'script' === $node->localName && \in_array($node->namespaceURI, [Namespaces::HTML, 'http://www.w3.org/2000/svg'], true))) {
                $node = $node->firstChild;
                continue;
            }
            while ($node !== $option && null === $node->nextSibling) {
                $node = $node->parentNode;
            }
            $node = $node === $option ? null : $node->nextSibling;
        }

        return trim(preg_replace('/[\\t\\r\\n\\f ]+/', ' ', $text), ' ');
    }
}
