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

use Symfony\Component\HtmlRenderer\Form\ControlValue;
use Symfony\Component\HtmlRenderer\Form\SelectOptions;
use Symfony\Component\HtmlRenderer\Html\Details;
use Symfony\Component\HtmlRenderer\Html\LanguageDirection;
use Symfony\Component\HtmlRenderer\Html\Namespaces;

/**
 * @internal
 */
final class ElementDefaults
{
    public static function apply(array &$values, \Dom\Element $element, \WeakMap $elementStates, string $direction): void
    {
        $values['color'] ??= 'CanvasText';
        $values['direction'] ??= $direction;
        [, $values['direction']] = LanguageDirection::resolve(['dir' => $element->getAttribute('dir') ?? ''], '', $values['direction'], 'auto' === strtolower(trim($element->getAttribute('dir') ?? '')) ? (($elementStates[$element] ?? [])['value'] ?? (\in_array($element->localName, ['input', 'textarea'], true) ? ControlValue::initial($element) : $element->textContent)) : null);
        $tag = strtolower($element->localName);
        if ('rt' === $tag) {
            $values['font-size'] = '50%';
        }
        $values['list-style-type'] ??= 'disc';
        $values['list-style-position'] ??= 'outside';
        if ('ol' === $tag) {
            $values['list-style-type'] = 'decimal';
        } elseif (\in_array($tag, ['ul', 'menu', 'dir'], true)) {
            $level = self::listLevel($element);
            $values['list-style-type'] = 0 === $level ? 'disc' : (1 === $level ? 'circle' : 'square');
        } elseif ('summary' === $tag) {
            $values['list-style-type'] = 'details' === $element->parentElement?->localName && $element->parentElement->hasAttribute('open') ? 'disclosure-open' : 'disclosure-closed';
        }
        $values['display'] = match (true) {
            \in_array($tag, ['option', 'optgroup'], true) && null !== ($select = $element->closest('select')) && (SelectOptions::isListBox($select) || (($elementStates[$select] ?? [])['picker-open'] ?? false)) && !$element->hasAttribute('hidden') => 'block',
            $element->hasAttribute('hidden'), \in_array($tag, ['head', 'style', 'script', 'link', 'meta', 'title', 'template', 'datalist', 'option', 'optgroup', 'rp'], true), Namespaces::HTML === $element->namespaceURI && \in_array($tag, ['area', 'base', 'param', 'noembed', 'noframes'], true) => 'none',
            \in_array($tag, ['html', 'body', 'div', 'p', 'section', 'article', 'aside', 'header', 'footer', 'main', 'nav', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'form', 'fieldset', 'pre', 'blockquote', 'details', 'figure', 'figcaption', 'hr', 'address'], true) => 'block',
            Namespaces::HTML === $element->namespaceURI && \in_array($tag, ['dl', 'dt', 'dd', 'menu', 'dir', 'search', 'hgroup'], true) => 'block',
            'dialog' === $tag => $element->hasAttribute('open') ? 'block' : 'none',
            'li' === $tag => 'list-item',
            'summary' === $tag => 'details' === $element->parentElement?->localName && $element === Details::summary($element->parentElement) ? 'list-item' : 'block',
            'table' === $tag => 'table',
            'caption' === $tag => 'table-caption',
            'col' === $tag => 'table-column',
            'colgroup' === $tag => 'table-column-group',
            'ruby' === $tag => 'ruby',
            'rb' === $tag => 'ruby-base',
            'rt' === $tag => 'ruby-text',
            'rtc' === $tag => 'ruby-text-container',
            'tr' === $tag => 'table-row',
            'thead' === $tag => 'table-header-group',
            'tbody' === $tag => 'table-row-group',
            'tfoot' === $tag => 'table-footer-group',
            \in_array($tag, ['td', 'th'], true) => 'table-cell',
            \in_array($tag, ['input', 'textarea', 'button', 'select', 'progress', 'meter', 'svg', 'canvas', 'video', 'marquee'], true) => 'inline-block',
            default => 'inline',
        };
    }

    /**
     * The border style that the defaults of a form control give it when no stylesheet sets one, see ControlBoxes::controlStyle().
     *
     * @param array<string, string> $values
     */
    public static function defaultBorderStyle(\Dom\Element $node, array $values): string
    {
        if (Namespaces::HTML !== $node->namespaceURI || !\in_array($node->localName, ['input', 'textarea', 'select', 'button'], true)) {
            return 'none';
        }
        $type = 'input' === $node->localName ? strtolower($node->getAttribute('type') ?? 'text') : '';

        return 'image' === $type || 'none' === ($values['appearance'] ?? 'auto') && \in_array($type, ['checkbox', 'radio'], true) ? 'none' : 'solid';
    }

    /**
     * How many lists hold a list, up to the two from which its default marker no longer changes: the walk stops there, so
     * that nested lists do not read every element around them.
     */
    public static function listLevel(\Dom\Element $element): int
    {
        $level = 0;
        for ($ancestor = $element->parentElement; null !== $ancestor && $level < 2; $ancestor = $ancestor->parentElement) {
            if (\in_array($ancestor->localName, ['ol', 'ul', 'menu', 'dir'], true)) {
                ++$level;
            }
        }

        return $level;
    }

    /**
     * What the defaults of an element read beyond the element and its parent: the depth of a list, or whether the select
     * of an option shows its options.
     */
    public static function context(\Dom\Element $element, \WeakMap $elementStates): mixed
    {
        return match (strtolower($element->localName)) {
            'ul', 'menu' => self::listLevel($element),
            'option', 'optgroup' => null === ($select = $element->closest('select')) ? null : [SelectOptions::isListBox($select), ($elementStates[$select] ?? [])['picker-open'] ?? false],
            default => null,
        };
    }
}
