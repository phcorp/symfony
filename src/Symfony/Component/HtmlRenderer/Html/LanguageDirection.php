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

use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LogicException;

/** @internal */
final class LanguageDirection
{
    public static function resolve(array $attributes, string $language, string $direction, ?string $text = null): array
    {
        if (isset($attributes['lang'])) {
            $language = trim($attributes['lang']);
        }
        $own = strtolower(trim($attributes['dir'] ?? ''));
        if ('auto' === $own && null !== $text && class_exists(\IntlChar::class)) {
            foreach (mb_str_split($text) as $character) {
                $bidi = \IntlChar::charDirection($character);
                if (\in_array($bidi, [\IntlChar::CHAR_DIRECTION_LEFT_TO_RIGHT, \IntlChar::CHAR_DIRECTION_RIGHT_TO_LEFT, \IntlChar::CHAR_DIRECTION_RIGHT_TO_LEFT_ARABIC], true)) {
                    $own = \IntlChar::CHAR_DIRECTION_LEFT_TO_RIGHT === $bidi ? 'ltr' : 'rtl';
                    break;
                }
            }
        }

        return [$language, \in_array($own, ['ltr', 'rtl'], true) ? $own : $direction];
    }

    public static function attributes(string $language, string $direction): array
    {
        $attributes = [];
        if ('' !== $language) {
            $attributes[Selector::LANG_ATTRIBUTE] = $language;
        }
        if ('rtl' === $direction) {
            $attributes[Selector::DIR_ATTRIBUTE] = 'rtl';
        }

        return $attributes;
    }

    /** @param iterable<string> $chunks */
    public static function firstStrong(iterable $chunks): ?string
    {
        $pcre = version_compare(explode(' ', \PCRE_VERSION, 2)[0], '10.40', '>=');
        $intl = !$pcre && class_exists(\IntlChar::class);
        $isolates = 0;
        foreach ($chunks as $chunk) {
            if (1 !== preg_match('//u', $chunk)) {
                throw new InvalidArgumentException('Paragraph text must contain valid UTF-8.');
            }
            if ('' === $chunk) {
                continue;
            }
            if (!$pcre && !$intl) {
                throw new LogicException('Plaintext direction requires PCRE2 10.40 or the intl extension.');
            }
            $offset = 0;
            $pattern = $pcre ? '/[\\p{bc:L}\\p{bc:R}\\p{bc:AL}\\p{bc:B}\\x{2066}-\\x{2069}]/u' : '/./us';
            while (preg_match($pattern, $chunk, $match, \PREG_OFFSET_CAPTURE, $offset)) {
                [$character, $start] = $match[0];
                $offset = $start + \strlen($character);
                if ($pcre ? preg_match('/\\p{bc:B}/u', $character) : \IntlChar::CHAR_DIRECTION_BLOCK_SEPARATOR === \IntlChar::charDirection($character)) {
                    return null;
                }
                if (\in_array($character, ["\u{2066}", "\u{2067}", "\u{2068}"], true)) {
                    ++$isolates;
                } elseif ("\u{2069}" === $character) {
                    $isolates = max(0, $isolates - 1);
                } elseif (0 === $isolates) {
                    if ($pcre) {
                        return preg_match('/\\p{bc:L}/u', $character) ? 'ltr' : 'rtl';
                    }
                    $bidi = \IntlChar::charDirection($character);
                    if (\in_array($bidi, [\IntlChar::CHAR_DIRECTION_LEFT_TO_RIGHT, \IntlChar::CHAR_DIRECTION_RIGHT_TO_LEFT, \IntlChar::CHAR_DIRECTION_RIGHT_TO_LEFT_ARABIC], true)) {
                        return \IntlChar::CHAR_DIRECTION_LEFT_TO_RIGHT === $bidi ? 'ltr' : 'rtl';
                    }
                }
            }
        }

        return null;
    }
}
