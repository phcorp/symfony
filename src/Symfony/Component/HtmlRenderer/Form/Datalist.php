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

use Symfony\Component\HtmlRenderer\Html\TreeScope;

/** @internal */
final class Datalist
{
    public static function completion(\Dom\Element $input, string $value, ?array $suggestions = null): ?string
    {
        return self::supports($input) ? self::suffix($value, self::values($input, $suggestions)) : null;
    }

    public static function hasSource(\Dom\Element $input, ?array $suggestions = null): bool
    {
        return 'http://www.w3.org/1999/xhtml' === $input->namespaceURI && self::supports($input) && (null !== $suggestions || 'http://www.w3.org/1999/xhtml' === self::source($input)?->namespaceURI);
    }

    /** @return list<string> */
    public static function matches(\Dom\Element $input, string $value, ?array $suggestions = null, bool $all = false): array
    {
        if (!self::hasSource($input, $suggestions)) {
            return [];
        }
        $matches = $seen = [];
        foreach (self::values($input, $suggestions) as $suggestion) {
            if ('' !== trim($suggestion) && $suggestion !== $value && !isset($seen[$suggestion]) && ($all || '' === $value || false !== mb_stripos($suggestion, $value))) {
                $matches[] = $suggestion;
                $seen[$suggestion] = true;
            }
        }

        return $matches;
    }

    public static function suffix(string $value, array $suggestions): ?string
    {
        if ('' === $value) {
            return null;
        }
        $length = mb_strlen($value);
        foreach ($suggestions as $suggestion) {
            if (mb_strlen($suggestion) > $length && 0 === mb_stripos($suggestion, $value)) {
                return mb_substr($suggestion, $length);
            }
        }

        return null;
    }

    private static function supports(\Dom\Element $input): bool
    {
        return 'input' === $input->localName && \in_array(strtolower($input->getAttribute('type') ?? 'text'), ['text', 'search', 'tel', 'url', 'email', 'number', 'file', 'color'], true);
    }

    private static function source(\Dom\Element $input): ?\Dom\Element
    {
        $list = TreeScope::getElementById($input, $input->getAttribute('list') ?? '');

        return null !== $list && 'datalist' === $list->localName ? $list : null;
    }

    /** @return list<string> */
    private static function values(\Dom\Element $input, ?array $suggestions): array
    {
        if (null !== $suggestions) {
            return $suggestions;
        }
        $list = self::source($input);

        return null === $list ? [] : array_map(SelectOptions::value(...), SelectOptions::options($list));
    }
}
