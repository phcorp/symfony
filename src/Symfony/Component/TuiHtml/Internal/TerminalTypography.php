<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Internal;

use Symfony\Component\HtmlRenderer\Font\FontStyle;

/** @internal Existing terminal glyph approximations, separate from CSS interpretation. */
final class TerminalTypography
{
    private const FRACTIONS = '#(?<![\d/])(\d+)/(\d+)(?![\d/])#';

    /** @return array{text: string, boundaries: list<int>|null, atomic: list<int>|null} */
    public static function apply(string $text, FontStyle $font): array
    {
        if ('normal' === $font->variantCaps && 'normal' === $font->variantNumeric && 'normal' === $font->variantPosition) {
            return ['text' => $text, 'boundaries' => null, 'atomic' => null];
        }
        $boundaries = $atomic = null;
        $numeric = preg_split('/\s+/', $font->variantNumeric) ?: [];
        if (\in_array('diagonal-fractions', $numeric, true)) {
            $edits = [];
            $original = $text;
            $text = self::fractionText($text, $edits);
            if ($edits) {
                $boundaries = [0];
                $byte = $display = $edit = 0;
                // Stream graphemes so combining marks at an edited byte boundary remain with their source glyph.
                while (preg_match('/\\G\\X/u', $original, $match, 0, $byte)) {
                    $next = $byte + \strlen($match[0]);
                    $current = $edits[$edit] ?? null;
                    if (null !== $current && $next > $current[0] && $byte < $current[0] + $current[1]) {
                        if ($next >= $current[0] + $current[1]) {
                            ++$display;
                            ++$edit;
                        }
                    } else {
                        ++$display;
                    }
                    $boundaries[] = $display;
                    $byte = $next;
                }
                $atomic = [0];
                for ($i = 1; $i < \count($boundaries); ++$i) {
                    if ($boundaries[$i] !== $boundaries[$i - 1]) {
                        $atomic[] = $i;
                    }
                }
            }
        }
        if (\in_array('ordinal', $numeric, true)) {
            $text = self::ordinal($text);
        }
        if (\in_array('slashed-zero', $numeric, true)) {
            $text = self::slashedZero($text);
        }
        $caps = str_replace('petite', 'small', $font->variantCaps);
        if ('all-small-caps' === $caps) {
            $text = mb_strtolower($text);
        }
        if (\in_array($caps, ['small-caps', 'all-small-caps'], true)) {
            $text = self::smallCaps($text);
        }
        if (\in_array($font->variantPosition, ['super', 'sub'], true)) {
            $text = ScriptText::convert($text, $font->variantPosition);
        }

        return ['text' => $text, 'boundaries' => $boundaries, 'atomic' => $atomic];
    }

    public static function smallCaps(string $text): string
    {
        static $map = null;
        $map ??= array_combine(mb_str_split('abcdefghijklmnopqrstuvwxyz'), mb_str_split('ᴀʙᴄᴅᴇꜰɢʜɪᴊᴋʟᴍɴᴏᴘǫʀꜱᴛᴜᴠᴡxʏᴢ'));

        return strtr($text, $map);
    }

    public static function fractions(string $text): string
    {
        return self::fractionText($text);
    }

    public static function ordinal(string $text): string
    {
        return preg_replace_callback('/(?<=\d)(?:st|nd|rd|th|er|re|e|o|a)(?![\p{L}\d])/u', static fn (array $m): string => ScriptText::convert($m[0], 'super'), $text) ?? $text;
    }

    public static function slashedZero(string $text): string
    {
        return str_replace('0', '0̸', $text);
    }

    /** @param list<array{int, int}>|null $edits Original byte offsets and ASCII source lengths of contractions */
    private static function fractionText(string $text, ?array &$edits = null): string
    {
        static $vulgar = ['1/2' => '½', '1/3' => '⅓', '2/3' => '⅔', '1/4' => '¼', '3/4' => '¾', '1/5' => '⅕', '2/5' => '⅖', '3/5' => '⅗', '4/5' => '⅘', '1/6' => '⅙', '5/6' => '⅚', '1/7' => '⅐', '1/8' => '⅛', '3/8' => '⅜', '5/8' => '⅝', '7/8' => '⅞', '1/9' => '⅑', '1/10' => '⅒', '0/3' => '↉'];
        $mapped = null !== $edits;
        $count = 0;

        return preg_replace_callback(self::FRACTIONS, static function (array $m) use (&$edits, $mapped, $vulgar): string {
            $source = $mapped ? $m[0][0] : $m[0];
            $numerator = $mapped ? $m[1][0] : $m[1];
            $denominator = $mapped ? $m[2][0] : $m[2];
            if (isset($vulgar[$source])) {
                if ($mapped) {
                    $edits[] = [$m[0][1], \strlen($source)];
                }

                return $vulgar[$source];
            }

            return ScriptText::convert($numerator, 'super').'⁄'.ScriptText::convert($denominator, 'sub');
        }, $text, -1, $count, $mapped ? \PREG_OFFSET_CAPTURE : 0) ?? $text;
    }
}
