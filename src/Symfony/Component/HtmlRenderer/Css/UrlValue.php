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

use Symfony\Component\HtmlRenderer\Resource\UrlResolver;

/** @internal */
final class UrlValue
{
    public static function resolve(string $value, string $base): string
    {
        $offset = 0;
        $chunks = [];
        while (null !== $at = ValueTokenizer::findOutsideStrings($value, '/(?<![\w-])(?:url|(?:-webkit-)?image-set)\(/i', $offset, $offset)) {
            $open = strpos($value, '(', $at);
            try {
                $end = ValueTokenizer::closingParenthesis($value, $open);
            } catch (\InvalidArgumentException) {
                break;
            }
            $token = substr($value, $at, $end - $at + 1);
            if (0 === strcasecmp(substr($value, $at, $open - $at), 'url')) {
                $reference = ImageSource::url($token);
                $replacement = null === $reference || $reference === ($resolved = UrlResolver::resolve($reference, $base)) ? $token : 'url('.self::quote($resolved).')';
            } else {
                $options = Selector::splitTopLevel(substr($value, $open + 1, $end - $open - 1));
                foreach ($options as &$option) {
                    $option = preg_replace_callback('/^(\s*)(["\'])((?:\x5c.|(?!\2).)*)\2/s', static fn (array $match): string => $match[1].self::quote(UrlResolver::resolve(GeneratedContent::unescape($match[3]), $base)), $option);
                    $option = self::resolve($option, $base);
                }
                unset($option);
                $replacement = substr($value, $at, $open - $at + 1).implode(', ', $options).')';
            }
            $chunks[] = substr($value, $offset, $at - $offset);
            $chunks[] = $replacement;
            $offset = $end + 1;
        }

        $chunks[] = substr($value, $offset);

        return implode('', $chunks);
    }

    private static function quote(string $value): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }
}
