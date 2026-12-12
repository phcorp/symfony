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

/**
 * The native terminal profile inserts N-1 gaps and ignores negative spacing.
 *
 * @experimental
 *
 * @internal
 */
final class TerminalSpacing
{
    private const BUDGET = 8 * 1024 * 1024;

    public static function cells(float $pixels, float $cellWidth): int
    {
        return max(0, CellQuantization::quantize($pixels / $cellWidth, true));
    }

    /** @return array{text: string, boundaries: list<int>} */
    public static function expand(string $text, int $letters, int $words, bool $leadingSpace = false): array
    {
        $graphemes = grapheme_str_split($text) ?: [];
        $boundaries = [];
        $gaps = 0;
        $previousImage = false;
        foreach ($graphemes as $index => $grapheme) {
            $image = 1 === preg_match('/^[\x{100000}-\x{10FFFF}]$/u', $grapheme);
            if ($index > 0 && (!$image || !$previousImage)) {
                ++$gaps;
            }
            $previousImage = $image;
        }
        [$letters, $words] = self::clamp(\strlen($text), $gaps, substr_count($text, ' '), $letters, $words, $leadingSpace);
        $gap = $gaps > 0 ? str_repeat(' ', $letters) : '';
        $word = str_repeat(' ', 1 + $words);
        $output = $leadingSpace ? $word : '';
        $position = $leadingSpace ? \strlen($word) : 0;
        $previousImage = false;
        foreach ($graphemes as $index => $grapheme) {
            $image = 1 === preg_match('/^[\x{100000}-\x{10FFFF}]$/u', $grapheme);
            if ($index > 0 && (!$image || !$previousImage)) {
                $output .= $gap;
                $position += \strlen($gap);
            }
            $boundaries[] = $position;
            $output .= ' ' === $grapheme ? $word : $grapheme;
            $position += ' ' === $grapheme ? \strlen($word) : 1;
            $previousImage = $image;
        }
        $boundaries[] = $position;

        return ['text' => $output, 'boundaries' => $boundaries];
    }

    /**
     * @return array{length: int, boundaries: list<int>}|null
     */
    public static function advances(string $text, int $letters, int $words): ?array
    {
        if (!preg_match('/^[\x20-\x7E]+$/D', $text)) {
            return null;
        }
        $length = \strlen($text);
        [$letters, $words] = self::clamp($length, $length - 1, substr_count($text, ' '), $letters, $words, false);
        $gap = $letters;
        $boundaries = [];
        $position = 0;
        for ($index = 0; $index < $length; ++$index) {
            if ($index > 0) {
                $position += $gap;
            }
            $boundaries[] = $position;
            $position += ' ' === $text[$index] ? 1 + $words : 1;
        }
        $boundaries[] = $position;

        return ['length' => $position, 'boundaries' => $boundaries];
    }

    /**
     * @return array{int, int}
     */
    private static function clamp(int $length, int $gaps, int $spaces, int $letters, int $words, bool $leadingSpace): array
    {
        $fits = static fn (int $letters, int $words): bool => $length + $gaps * $letters + $spaces * $words + ($leadingSpace ? 1 + $words : 0) <= self::BUDGET;
        if ($fits($letters, $words)) {
            return [$letters, $words];
        }
        $low = 0;
        $high = max($letters, $words);
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($fits(min($letters, $middle), min($words, $middle))) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return [min($letters, $low), min($words, $low)];
    }
}
