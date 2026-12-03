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

/** @internal */
final class ControlValue
{
    public static function initial(\Dom\Element $element): string
    {
        if ('textarea' === $element->localName) {
            return $element->textContent ?? '';
        }
        if ('select' === $element->localName) {
            $selected = SelectOptions::selected($element);

            return isset($selected[0]) ? SelectOptions::value($selected[0]) : '';
        }
        $type = 'input' === $element->localName ? strtolower($element->getAttribute('type') ?? 'text') : '';

        return match ($type) {
            'file' => '',
            'color' => strtolower(trim($element->getAttribute('value') ?? '#000000')),
            default => $element->getAttribute('value') ?? '',
        };
    }

    public static function displayLabel(\Dom\Element $element): ?string
    {
        if ('button' === $element->localName) {
            return $element->textContent;
        }
        if ('input' !== $element->localName) {
            return null;
        }
        $type = strtolower($element->getAttribute('type') ?? 'text');
        if (!\in_array($type, ['submit', 'reset', 'button', 'image'], true)) {
            return null;
        }

        return ('image' === $type ? $element->getAttribute('alt') : null) ?? $element->getAttribute('value') ?? match ($type) {
            'submit','image' => 'Submit',
            'reset' => 'Reset',
            default => '',
        };
    }

    public static function supportsPlaceholder(\Dom\Element $element): bool
    {
        return 'textarea' === $element->localName || 'input' === $element->localName && \in_array(strtolower($element->getAttribute('type') ?? 'text'), ['text', 'search', 'tel', 'url', 'email', 'password', 'number', 'file', 'color'], true);
    }

    /**
     * Returns an explicit input size or textarea cols preference.
     */
    public static function preferredCharacters(\Dom\Element $element): ?int
    {
        if ('http://www.w3.org/1999/xhtml' !== $element->namespaceURI) {
            return null;
        }
        if ('textarea' === $element->localName) {
            return self::positiveInteger($element->getAttribute('cols'));
        }
        if ('input' !== $element->localName || null === $value = $element->getAttribute('size')) {
            return null;
        }
        if (\in_array(strtolower($element->getAttribute('type') ?? 'text'), ['hidden', 'date', 'month', 'week', 'time', 'datetime-local', 'number', 'range', 'color', 'checkbox', 'radio', 'file', 'submit', 'image', 'reset', 'button'], true)) {
            return null;
        }

        return self::positiveInteger($value);
    }

    public static function colorSwatch(string $value): ?string
    {
        return 1 === preg_match('/^#[0-9a-f]{6}$/iD', $value) ? strtolower($value) : null;
    }

    private static function positiveInteger(?string $value): ?int
    {
        if (null === $value || !preg_match('/^[\t\n\f\r ]*\+?([0-9]+)/', $value, $match)) {
            return null;
        }
        $digits = ltrim($match[1], '0');
        if ('' === $digits || \strlen($digits) > 10 || 10 === \strlen($digits) && strcmp($digits, '2147483647') > 0) {
            return null;
        }

        return (int) $digits;
    }
}
