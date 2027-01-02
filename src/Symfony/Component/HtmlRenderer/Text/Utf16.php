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

/** @internal */
final class Utf16
{
    public static function length(string $text): int
    {
        return preg_match_all('/./us', $text) + preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $text);
    }

    public static function truncate(string $text, int $length): string
    {
        preg_match_all('/./us', $text, $characters);
        $bytes = 0;
        foreach ($characters[0] as $character) {
            $size = \strlen($character);
            $length -= $size > 3 ? 2 : 1;
            if ($length < 0) {
                break;
            }
            $bytes += $size;
        }

        return substr($text, 0, $bytes);
    }
}
