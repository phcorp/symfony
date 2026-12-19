<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Text;

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;

/**
 * @internal
 */
final class LineBreaks
{
    private const IDEOGRAPHS = '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Bopomofo}]/u';

    /**
     * @param list<string>          $tokens
     * @param array<int, true>|null $allowed Logical boundaries in the source with soft hyphens removed
     *
     * @return list<string>
     */
    public static function atomicTokens(array $tokens, ?array $allowed): array
    {
        if (null === $allowed || \count($tokens) < 2) {
            return $tokens;
        }
        $result = [];
        $pending = '';
        $boundary = 0;
        foreach ($tokens as $token) {
            $pending .= $token;
            $boundary += self::graphemeCount(str_replace("\u{00AD}", '', $token));
            if (isset($allowed[$boundary])) {
                $result[] = $pending;
                $pending = '';
            }
        }
        if ('' !== $pending) {
            if ($result && '' === str_replace("\u{00AD}", '', $pending)) {
                $result[\count($result) - 1] .= $pending;
            } else {
                $result[] = $pending;
            }
        }

        return $result;
    }

    /**
     * Cuts tokens between preserved spaces, after each of which white-space: break-spaces may break a line.
     *
     * @param list<string> $tokens
     *
     * @return list<string>
     */
    public static function breakSpaces(array $tokens): array
    {
        $parts = [];
        foreach ($tokens as $token) {
            array_push($parts, ...(str_contains($token, '  ') ? preg_split('/(?<= )(?= )/', $token) ?: [$token] : [$token]));
        }

        return $parts;
    }

    public static function tokens(string $text, string $wordBreak = 'normal'): array
    {
        if ('break-all' !== $wordBreak && ('keep-all' === $wordBreak || !self::isIdeographic($text)) && !str_contains($text, "\u{00A0}") && !str_contains($text, "\u{202F}") && !str_contains($text, "\u{2060}")) {
            // After spaces, and after hyphens before a letter or an opening bracket, or before a digit after a letter or a
            // digit, as in browsers: a minus sign stays with its number
            return preg_split('/(?<=[ \t\r\n])(?=[^ \t\r\n])|(?<=[\-\x{2010}])(?=[\p{L}(\[{])|(?<=[\p{L}\p{N}][\-\x{2010}])(?=\p{N})/u', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $graphemes = self::graphemes($text);
        $tokens = [];
        $current = '';
        for ($index = 0, $count = \count($graphemes); $index < $count; ++$index) {
            $grapheme = $graphemes[$index];
            $current .= $grapheme;
            if ($index + 1 >= $count) {
                continue;
            }
            $next = $graphemes[$index + 1];
            $space = \in_array($grapheme, [' ', "\t", "\r", "\n", "\r\n"], true);
            $nextSpace = \in_array($next, [' ', "\t", "\r", "\n", "\r\n"], true);
            $joined = \in_array($grapheme, ["\u{00A0}", "\u{202F}", "\u{2060}"], true) || \in_array($next, ["\u{00A0}", "\u{202F}", "\u{2060}"], true);
            if (!$joined && ($space && !$nextSpace || !$space && !$nextSpace && ('break-all' === $wordBreak || ('-' === $grapheme || "\u{2010}" === $grapheme) && (preg_match('/^[\p{L}(\[{]/u', $next) || $index > 0 && preg_match('/^\p{N}/u', $next) && preg_match('/^[\p{L}\p{N}]/u', $graphemes[$index - 1])) || 'keep-all' !== $wordBreak && (self::isIdeographic($grapheme) || self::isIdeographic($next))))) {
                $tokens[] = $current;
                $current = '';
            }
        }
        if ('' !== $current) {
            $tokens[] = $current;
        }

        return $tokens;
    }

    /**
     * @return list<string>
     */
    public static function graphemes(string $text): array
    {
        if (false === preg_match_all('/\X/u', $text, $matches)) {
            throw new InvalidArgumentException('Text must be valid UTF-8.');
        }

        return $matches[0];
    }

    public static function graphemeCount(string $text): int
    {
        if (false === $count = preg_match_all('/\X/u', $text)) {
            throw new InvalidArgumentException('Text must be valid UTF-8.');
        }

        return $count;
    }

    public static function isIdeographic(string $text): bool
    {
        return (bool) preg_match(self::IDEOGRAPHS, $text);
    }
}
