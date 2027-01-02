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

/** @internal */
final class TextEmphasis
{
    public static function parse(string $value): array
    {
        $keyword = strtolower(trim($value));
        if (\in_array($keyword, ['initial', 'inherit', 'unset', 'revert', 'revert-layer'], true)) {
            return ['text-emphasis-style' => $keyword, 'text-emphasis-color' => $keyword];
        }
        $style = [];
        $color = 'currentcolor';
        foreach (ValueTokenizer::split($value) as $part) {
            if (preg_match('/^(?:none|filled|open|dot|circle|double-circle|triangle|sesame)$/i', $part) || preg_match('/^["\']/', $part)) {
                $style[] = $part;
            } else {
                $color = $part;
            }
        }

        return ['text-emphasis-style' => [] !== $style ? implode(' ', $style) : 'none', 'text-emphasis-color' => $color];
    }

    public static function mark(string $style): ?string
    {
        $style = trim($style);
        if ('' === $style || 'none' === strtolower($style)) {
            return null;
        }
        if (preg_match('/^(["\'])(.*)\1$/s', $style, $match)) {
            $text = GeneratedContent::unescape($match[2]);

            return preg_match('/\X/u', $text, $grapheme) ? $grapheme[0] : null;
        }
        $words = \array_map('strtolower', ValueTokenizer::split($style));
        $open = \in_array('open', $words, true);
        $shape = array_values(array_diff($words, ['filled', 'open']))[0] ?? 'circle';

        return match ($shape) {
            'dot' => $open ? '◦' : '•',
            'circle' => $open ? '○' : '●',
            'double-circle' => $open ? '◎' : '◉',
            'triangle' => $open ? '△' : '▲',
            'sesame' => $open ? '﹆' : '﹅',
            default => null,
        };
    }

    public static function receivesMark(string $grapheme): bool
    {
        if (preg_match('/^[\s\p{Z}\p{Cc}\p{Cf}\p{Cn}]/u', $grapheme)) {
            return false;
        }

        return !preg_match('/^\p{P}/u', $grapheme) || preg_match('/^[#%&@§¶؉؊٪‰‱⁊⁋⁓〽﹟﹠﹪﹫＃％＆＠]/u', $grapheme);
    }
}
