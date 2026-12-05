<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Widget\Figlet;

use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Exception\InvalidArgumentException;
use Symfony\Component\Tui\Render\Compositor;
use Symfony\Component\Tui\Style\Color;

/**
 * Renders text using a FIGlet font.
 *
 * Concatenates the ASCII art for each character horizontally, line by line.
 * Strips trailing whitespace from each line and removes blank trailing lines.
 *
 * When a color is provided, each line is wrapped with the foreground ANSI
 * escape code. Since trailing whitespace is already stripped, the colored
 * output is safe for use with the {@see Compositor}
 * in transparent mode: spaces at the end of lines won't carry styling that
 * would prevent lower layers from showing through.
 *
 * @experimental
 *
 * @internal
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class FigletRenderer
{
    public function __construct(
        private FigletFont $font,
    ) {
    }

    /**
     * Render a string as FIGlet ASCII art.
     *
     * @param string|int|Color|null $color          Optional foreground color applied to each line
     * @param list<int>|null        $caretPositions Optional source-grapheme advances in terminal columns
     *
     * @return string[] One entry per output line
     */
    public function render(string $text, string|int|Color|null $color = null, int $letterSpacing = 0, int $wordSpacing = 0, bool $trim = true, ?array &$caretPositions = null): array
    {
        if ($letterSpacing < 0 || $wordSpacing < 0 || $letterSpacing > 1000 || $wordSpacing > 1000) {
            throw new InvalidArgumentException('FIGlet spacing must be between zero and 1000 columns.');
        }
        $track = null !== $caretPositions;
        if ($track) {
            $caretPositions = [0];
        }
        if ('' === $text) {
            return [];
        }

        $height = $this->font->getHeight();
        $outputLines = array_fill(0, $height, '');

        $spacingAt = $boundaries = [];
        $widths = $track ? array_fill(0, $height, 0) : [];
        if ($letterSpacing > 0 || $track) {
            $offset = 0;
            foreach (grapheme_str_split($text) ?: [] as $grapheme) {
                if ($offset > 0) {
                    $spacingAt[$offset] = true;
                }
                $offset += mb_strlen($grapheme);
                $boundaries[$offset] = true;
            }
        }
        $gapCells = 0;
        // The advance of the last grapheme grows with the spacing before the next one, so it is kept apart until then
        $carets = [];
        $caret = 0;

        // Build output by appending each character's art horizontally
        $length = mb_strlen($text);
        for ($i = 0; $i < $length; ++$i) {
            $char = mb_substr($text, $i, 1);
            $codepoint = mb_ord($char);
            $charLines = $this->font->getCharacter($codepoint);

            $before = isset($spacingAt[$i]) ? $letterSpacing : 0;
            $after = ' ' === $char ? $wordSpacing : 0;
            $gapCells += ($before + $after) * $height;
            if ($gapCells > 1000000) {
                throw new \LengthException('FIGlet spacing exceeds the additional cell budget.');
            }
            if ($track && $before > 0) {
                $caret += $before;
            }
            $gap = $before + $after;
            $before = $before > 0 ? str_repeat(' ', $before) : '';
            $after = $after > 0 ? str_repeat(' ', $after) : '';
            for ($row = 0; $row < $height; ++$row) {
                $outputLines[$row] .= $before.$charLines[$row].$after;
                if ($track) {
                    $widths[$row] += $gap + AnsiUtils::visibleWidth($charLines[$row]);
                }
            }
            if ($track && isset($boundaries[$i + 1])) {
                $carets[] = $caret;
                $caret = $widths ? max($widths) : 0;
            }
        }

        if ($track) {
            $caretPositions = [...$carets, $caret];
        }

        if ($trim) {
            // Strip trailing whitespace from each line
            $outputLines = array_map('rtrim', $outputLines);

            // Remove blank trailing lines
            while ($outputLines && '' === end($outputLines)) {
                array_pop($outputLines);
            }
        }

        if (null !== $color) {
            $fgCode = Color::from($color)->toForegroundCode();
            $outputLines = array_map(
                static fn (string $line) => '' !== $line ? $fgCode.$line."\x1b[0m" : $line,
                $outputLines,
            );
        }

        return $outputLines;
    }
}
