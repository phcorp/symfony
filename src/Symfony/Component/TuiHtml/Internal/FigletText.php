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

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Widget\Figlet\FigletFont;
use Symfony\Component\Tui\Widget\Figlet\FigletRenderer;

/** @internal */
final class FigletText
{
    /** @var \WeakMap<FigletFont, bool>|null */
    private static ?\WeakMap $asciiCoverage = null;

    public static function render(FigletFont $font, string $text, int $letterSpacing = 0, int $wordSpacing = 0, bool $trim = true, ?array &$caretPositions = null): array
    {
        $renderer = new FigletRenderer($font);
        if ($font->getHeight() < 1) {
            return $renderer->render($text, null, $letterSpacing, $wordSpacing, $trim, $caretPositions);
        }
        if (preg_match('/^[\x20-\x7e]*$/D', $text)) {
            self::$asciiCoverage ??= new \WeakMap();
            if (!isset(self::$asciiCoverage[$font])) {
                $complete = true;
                for ($code = 32; $code <= 126; ++$code) {
                    if (!$font->hasCharacter($code)) {
                        $complete = false;
                        break;
                    }
                }
                self::$asciiCoverage[$font] = $complete;
            }
            if (self::$asciiCoverage[$font]) {
                return $renderer->render($text, null, $letterSpacing, $wordSpacing, $trim, $caretPositions);
            }
        }
        if (false === preg_match_all('/\X/u', $text, $matches)) {
            throw new InvalidArgumentException('FIGlet text must be valid UTF-8.');
        }
        $graphemes = $matches[0];
        $missing = false;
        foreach ($graphemes as $grapheme) {
            if (!self::supported($font, $grapheme)) {
                $missing = true;
                break;
            }
        }
        if (!$missing) {
            return $renderer->render($text, null, $letterSpacing, $wordSpacing, $trim, $caretPositions);
        }
        if ($letterSpacing < 0 || $wordSpacing < 0 || $letterSpacing > 1000 || $wordSpacing > 1000) {
            throw new InvalidArgumentException('FIGlet spacing must be between zero and 1000 columns.');
        }
        $height = $font->getHeight();
        if (((\count($graphemes) - 1) * $letterSpacing + substr_count($text, ' ') * $wordSpacing) * $height > 1000000) {
            throw new LengthException('FIGlet spacing exceeds the additional cell budget.');
        }
        $track = null !== $caretPositions;
        if ($track) {
            $caretPositions = [0];
        }
        $rows = array_fill(0, $height, '');
        $widths = array_fill(0, $height, 0);
        for ($index = 0; $index < \count($graphemes);) {
            $gap = $index > 0 ? $letterSpacing : 0;
            $at = max($widths);
            if ($track && $gap > 0) {
                $caretPositions[\count($caretPositions) - 1] += $gap;
            }
            if (self::supported($font, $graphemes[$index])) {
                $chunk = '';
                do {
                    $chunk .= $graphemes[$index++];
                } while (isset($graphemes[$index]) && self::supported($font, $graphemes[$index]));
                $advances = $track ? [] : null;
                $drawn = $renderer->render($chunk, null, $letterSpacing, $wordSpacing, false, $advances);
                foreach ($rows as $row => $line) {
                    $rows[$row] .= str_repeat(' ', $gap).$drawn[$row];
                    $widths[$row] += $gap + AnsiUtils::visibleWidth($drawn[$row]);
                }
                if ($track) {
                    foreach (\array_slice($advances, 1) as $advance) {
                        $caretPositions[] = $at + $gap + $advance;
                    }
                }
            } else {
                $glyph = $graphemes[$index++];
                $extra = ' ' === $glyph ? $wordSpacing : 0;
                $width = AnsiUtils::visibleWidth($glyph) + $extra;
                $glyphRow = preg_match('/^\p{P}+$/u', $glyph) ? 0 : max(0, min($height - 1, $font->getBaseline() - 1));
                foreach ($rows as $row => $line) {
                    $rows[$row] .= str_repeat(' ', $at - $widths[$row] + $gap).($row === $glyphRow ? $glyph.str_repeat(' ', $extra) : str_repeat(' ', $width));
                    $widths[$row] = $at + $gap + $width;
                }
                if ($track) {
                    $caretPositions[] = $at + $gap + $width;
                }
            }
        }
        if ($trim) {
            $rows = array_map('rtrim', $rows);
            while ($rows && '' === end($rows)) {
                array_pop($rows);
            }
        }

        return $rows;
    }

    private static function supported(FigletFont $font, string $grapheme): bool
    {
        foreach (mb_str_split($grapheme) as $character) {
            if (!$font->hasCharacter(mb_ord($character))) {
                return false;
            }
        }

        return true;
    }
}
