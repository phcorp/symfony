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

use Symfony\Component\Tui\Ansi\AnsiUtils;

/**
 * @internal
 */
final class TextMarkers
{
    public const SCALED_PREFIX = '_pi:s;';

    /**
     * The marker of the text of a line drawn larger by the terminal, with the text sizing protocol of kitty (OSC 66):
     * zero-width, it is followed by the spaces that keep its room; the ScreenWriter draws the text there once the
     * lines are written, as the erasing of the rows it covers would take it away.
     */
    public static function scaled(string $line, int $scale): string
    {
        // Its colors and attributes kept, each run of text in a sequence of its own; links are dropped
        $payload = '';
        foreach (preg_split('/(\x1b\[[0-9;:]*m)/', (string) preg_replace('/\x1b\][^\x07\x1b]*(?:\x07|\x1b\\\\)|\x1b_[^\x07]*\x07/', '', $line), -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (str_starts_with($part, "\x1b[")) {
                $payload .= $part;
                continue;
            }
            // Text only, in pieces short enough for one sequence
            foreach (mb_str_split((string) preg_replace('/[\x00-\x1f\x7f]/', '', $part), 32) as $piece) {
                $payload .= "\x1b]66;s={$scale};{$piece}\x07";
            }
        }

        return self::SCALED_PREFIX.base64_encode($payload."\x1b[0m")."\x07";
    }

    /** @return iterable<array{int, string, int}> */
    public static function scaledPayloads(string $line): iterable
    {
        for ($at = 0; false !== $at = strpos($line, self::SCALED_PREFIX, $at); $at = $end + 1) {
            $start = $at + \strlen(self::SCALED_PREFIX);
            if (false === $end = strpos($line, "\x07", $start)) {
                break;
            }
            if (false !== $payload = base64_decode(substr($line, $start, $end - $start), true)) {
                yield [AnsiUtils::visibleWidth(substr($line, 0, $at)), $payload, preg_match('/\x1b\]66;s=(\d)/', $payload, $match) ? (int) $match[1] : 1];
            }
        }
    }

    public static function unscaledPayload(string $payload): string
    {
        return preg_replace('/\\x1b\\]66;s=[1-4];([^\\x07]*)\\x07/', '$1', $payload) ?? $payload;
    }

    public static function insert(string $line, int $column, string $marker): string
    {
        [$before, $after] = self::splitAround($line, $column, 0);

        return $before.$marker.$after;
    }

    /**
     * The columns of a line before a range and after it, like AnsiUtils::sliceToWidth() for each, in one pass: the part before
     * padded to the start of the range, the part after with the codes before it, for what is drawn over the range.
     *
     * @return array{string, string}
     */
    public static function splitAround(string $line, int $from, int $length): array
    {
        $to = $from + max(0, $length);
        // Fast path: pure printable ASCII maps one byte to one column
        if (!str_contains($line, "\x1b") && preg_match('/^[\x20-\x7E]*+$/', $line)) {
            return [str_pad(substr($line, 0, max(0, $from)), max(0, $from)), (string) substr($line, $to)];
        }
        $before = '';
        $beforeWidth = 0;
        $after = '';
        // The codes met before the part after it starts, which its text is drawn in: the colors and attributes since
        // the last reset, the last link, and the others, so that they do not pile up as overlays are drawn one by one
        $codes = '';
        $link = '';
        $other = '';
        $started = false;
        $col = 0;
        $i = 0;
        $len = \strlen($line);
        while ($i < $len) {
            if ("\x1b" === $line[$i]) {
                if ('[' === ($line[$i + 1] ?? '') && ($j = $i + 2 + strspn($line, '0123456789:;<=>?', $i + 2)) < $len && \ord($line[$j]) >= 0x40 && \ord($line[$j]) <= 0x7E) {
                    $code = substr($line, $i, $j + 1 - $i);
                    $i = $j + 1;
                } else {
                    $ansi = AnsiUtils::extractAnsiCode($line, $i);
                    $code = null !== $ansi ? $ansi['code'] : "\x1b";
                    $i += null !== $ansi ? $ansi['length'] : 1;
                }
                // Once the part after has text, its codes as they are; before, folded with those carried to it
                if ($started) {
                    $after .= $code;
                } else {
                    if (str_ends_with($code, 'm') && str_starts_with($code, "\x1b[")) {
                        $codes = preg_match('/^\x1b\[0*(?:;|m)/', $code) ? $code : $codes.$code;
                    } elseif (str_starts_with($code, "\x1b]8;")) {
                        $link = $code;
                    } else {
                        $other .= $code;
                    }
                    if ($col < $from) {
                        $before .= $code;
                    }
                }
                continue;
            }
            if (false === $textEnd = strpos($line, "\x1b", $i)) {
                $textEnd = $len;
            }
            $segment = substr($line, $i, $textEnd - $i);
            $i = $textEnd;
            if (preg_match('/^[\x20-\x7E]*+$/', $segment)) {
                $end = $col + \strlen($segment);
                if ($col < $from) {
                    $before .= substr($segment, 0, min($end, $from) - $col);
                    $beforeWidth += min($end, $from) - $col;
                }
                if ($end > $to) {
                    $after .= $other.$link.$codes.substr($segment, max($to, $col) - $col);
                    $codes = $link = $other = '';
                    $started = true;
                }
                $col = $end;
                continue;
            }
            $graphemes = grapheme_str_split($segment);
            foreach (false !== $graphemes ? $graphemes : str_split($segment) as $grapheme) {
                $width = false === $graphemes ? 1 : ("\t" === $grapheme ? AnsiUtils::TAB_WIDTH : AnsiUtils::graphemeWidth($grapheme));
                $cellEnd = $col + $width;
                if (0 === $width) {
                    if ($started) {
                        $after .= $grapheme;
                    } elseif ($col < $from) {
                        $before .= $grapheme;
                    }
                    continue;
                }
                // The part before: whole cells in it, the columns of one straddling its end as spaces
                if ($col < $from) {
                    $inside = min($cellEnd, $from) - $col;
                    $before .= $cellEnd <= $from ? $grapheme : str_repeat(' ', $inside);
                    $beforeWidth += $inside;
                }
                // The part after: likewise, from the end of the range
                if ($cellEnd > $to) {
                    $after .= $other.$link.$codes.($col >= $to ? $grapheme : str_repeat(' ', $cellEnd - $to));
                    $codes = $link = $other = '';
                    $started = true;
                }
                $col = $cellEnd;
            }
        }
        if ($beforeWidth < $from) {
            $before .= str_repeat(' ', $from - $beforeWidth);
        }
        // Codes at the end, past the range, without text after them, like a link closed
        if (!$started && $col >= $to) {
            $after .= $other.$link.$codes;
        }

        return [$before, $after];
    }
}
