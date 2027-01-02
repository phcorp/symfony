<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Layout;

use Symfony\Component\HtmlRenderer\Text\LineBreaks;

/**
 * A ruby pair cut into the words of its base and of its annotation, which Chrome breaks a pair too wide for its line at.
 *
 * The pair is cut once, and each line takes the words that fit it from where the line before stopped, so that breaking
 * a pair over many lines reads each of its words once per line it ends, not each word left.
 *
 * @internal
 */
final class RubyColumn
{
    /** Like Chrome, a pair whose base has no more letters, and whose annotation no more than ANNOTATION_LETTERS, stays whole */
    private const BASE_LETTERS = 4;
    private const ANNOTATION_LETTERS = 8;

    /**
     * @param list<array{Box, float, float, bool}> $base           The parts of the base: the box, its width, its width without the
     *                                                             spaces it ends with, and whether a line may break after it
     * @param list<array{Box, float, float, bool}> $annotation     The parts of the annotation, alike
     * @param list<float>                          $baseEnds       The width of the parts of the base up to each one, and its whole width
     * @param list<float>                          $annotationEnds
     * @param \Closure(Box): Box                   $end            A part that ends a line, without the spaces it ends with
     */
    private function __construct(
        private readonly Box $pair,
        private readonly array $base,
        private readonly array $annotation,
        private readonly array $baseEnds,
        private readonly array $annotationEnds,
        private readonly \Closure $end,
    ) {
    }

    /**
     * The words of a pair, or null when Chrome keeps it whole: without an annotation, with few letters, or with a base or
     * an annotation it cannot cut.
     *
     * @param \Closure(Box): ?list<Box> $split   Cuts a box into its parts at the opportunities to break a line, null when it cannot
     * @param \Closure(Box): float      $measure The width of a part on a line
     * @param \Closure(Box): Box        $trim    A part without the spaces it ends with, to be measured
     * @param \Closure(Box): Box        $end     A part that ends a line, without the spaces it ends with
     */
    public static function cut(Box $pair, \Closure $split, \Closure $measure, \Closure $trim, \Closure $end): ?self
    {
        if (!self::breakable($pair)) {
            return null;
        }
        $base = self::words($pair->children[0]->children, $split, $measure, $trim);
        $annotation = self::words($pair->children[1]->children[0]->children, $split, $measure, $trim);
        if (null === $base || null === $annotation || !$base) {
            return null;
        }

        return new self($pair, $base, $annotation, self::ends($base), self::ends($annotation), $end);
    }

    /**
     * Whether Chrome may break a pair inside, where its line wraps: one with an annotation, and with more letters in its
     * base or in its annotation than it keeps whole.
     */
    public static function breakable(Box $pair): bool
    {
        if (2 !== \count($pair->children) || 'ruby-text' !== $pair->children[1]->display || 1 !== \count($pair->children[1]->children)) {
            return false;
        }

        return self::letters($pair->children[0]->children) > self::BASE_LETTERS || self::letters($pair->children[1]->children[0]->children) > self::ANNOTATION_LETTERS;
    }

    /**
     * Like Chrome, breaks the pair from the given words of its base and annotation for the room left on the line: the base
     * takes the share of the room its width has in the width of the pair, as many of its words as fit there, and the
     * annotation as many of its own as fit its share; a pair whose part on the line is still too wide is broken again with
     * the base narrower than that part, once.
     *
     * @return array{Box, int, int, float}|null The part of the pair on the line, where the rest starts in the base and the
     *                                          annotation, and the width of the part; null when the base fits whole
     */
    public function break(int $baseStart, int $annotationStart, float $room): ?array
    {
        $baseWidth = $this->baseEnds[\count($this->base)] - $this->baseEnds[$baseStart];
        $annotationWidth = $this->annotationEnds[\count($this->annotation)] - $this->annotationEnds[$annotationStart];
        $width = $this->width($baseStart, $annotationStart);
        if ($width <= 0.0) {
            return null;
        }
        $baseEnd = self::fill($this->base, $this->baseEnds, $baseStart, $room * $baseWidth / $width);
        if ($baseEnd === \count($this->base)) {
            return null;
        }
        $annotationEnd = self::fill($this->annotation, $this->annotationEnds, $annotationStart, $room * $annotationWidth / $width);
        $taken = $this->taken($this->base, $this->baseEnds, $baseStart, $baseEnd);
        if (LayoutUnits::overflowsLine(max($taken, $this->taken($this->annotation, $this->annotationEnds, $annotationStart, $annotationEnd)), $room)) {
            // Like Chrome, the base is broken again narrower than its part, and the annotation by the share that part has
            $narrower = self::fill($this->base, $this->baseEnds, $baseStart, $taken - 1 / 64);
            if ($narrower > $baseStart && $narrower < $baseEnd) {
                $baseEnd = $narrower;
                $annotationEnd = self::fill($this->annotation, $this->annotationEnds, $annotationStart, $annotationWidth * $this->taken($this->base, $this->baseEnds, $baseStart, $baseEnd) / $baseWidth);
            }
        }

        $width = max($this->taken($this->base, $this->baseEnds, $baseStart, $baseEnd), $this->taken($this->annotation, $this->annotationEnds, $annotationStart, $annotationEnd));

        return [$this->piece($baseStart, $baseEnd, $annotationStart, $annotationEnd), $baseEnd, $annotationEnd, $width];
    }

    /**
     * The part of the pair from the given words of its base and annotation to its end, built once it fits its line: a rest
     * broken again is only where it starts, so that each line copies its own words, not all those left.
     */
    public function rest(int $baseStart, int $annotationStart): Box
    {
        return $this->piece($baseStart, \count($this->base), $annotationStart, \count($this->annotation));
    }

    /**
     * The width of the part of the pair from the given words of its base and annotation on.
     */
    public function width(int $baseStart, int $annotationStart): float
    {
        return max($this->baseEnds[\count($this->base)] - $this->baseEnds[$baseStart], $this->annotationEnds[\count($this->annotation)] - $this->annotationEnds[$annotationStart]);
    }

    /**
     * @param list<Box>                 $children
     * @param \Closure(Box): ?list<Box> $split
     * @param \Closure(Box): float      $measure
     * @param \Closure(Box): Box        $trim
     *
     * @return list<array{Box, float, float, bool}>|null
     */
    private static function words(array $children, \Closure $split, \Closure $measure, \Closure $trim): ?array
    {
        $parts = [];
        foreach ($children as $child) {
            if (null === $childParts = $split($child)) {
                return null;
            }
            array_push($parts, ...$childParts);
        }
        $words = [];
        foreach ($parts as $index => $part) {
            $words[] = [$part, $measure($part), $measure($trim($part)), !isset($parts[$index + 1]) || !InlineFormatting::joins($part, $parts[$index + 1])];
        }

        return $words;
    }

    /**
     * @param list<array{Box, float, float, bool}> $words
     *
     * @return list<float>
     */
    private static function ends(array $words): array
    {
        $ends = [0.0];
        foreach ($words as $index => $word) {
            $ends[] = $ends[$index] + $word[1];
        }

        return $ends;
    }

    /**
     * @param list<Box> $boxes
     */
    private static function letters(array $boxes): int
    {
        return array_sum(\array_map(self::textLength(...), $boxes));
    }

    private static function textLength(Box $box): int
    {
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->data : null);
        if (null !== $text) {
            return LineBreaks::graphemeCount((string) preg_replace('/[\t\r\n\f ]+/', ' ', $text));
        }
        // An atomic inline is one object replacement character
        if (!$box->children || InlineFormatting::atomicInline($box)) {
            return 1;
        }

        return self::letters($box->children);
    }

    /**
     * Where the words from the given one on that fit the width end, as a line takes them: after the last break opportunity
     * that fits, without the spaces it ends with, or after the first one when none fits.
     *
     * @param list<array{Box, float, float, bool}> $words
     * @param list<float>                          $ends
     */
    private static function fill(array $words, array $ends, int $start, float $width): int
    {
        $end = null;
        for ($index = $start; isset($words[$index]); ++$index) {
            if (!$words[$index][3]) {
                continue;
            }
            if (null !== $end && LayoutUnits::overflowsLine($ends[$index] - $ends[$start] + $words[$index][2], $width)) {
                break;
            }
            $end = $index + 1;
        }

        return $end ?? \count($words);
    }

    /**
     * The width of the words from the first to before the last given, without the spaces they end with.
     *
     * @param list<array{Box, float, float, bool}> $words
     * @param list<float>                          $ends
     */
    private function taken(array $words, array $ends, int $start, int $end): float
    {
        return $end <= $start ? 0.0 : $ends[$end - 1] - $ends[$start] + $words[$end - 1][2];
    }

    private function piece(int $baseStart, int $baseEnd, int $annotationStart, int $annotationEnd): Box
    {
        [$base, $text] = $this->pair->children;
        $style = $this->pair->style;
        // The line breaks after a part, which ends the base and the annotation without the spaces after them
        if ($baseEnd < \count($this->base)) {
            $style['-renderer-ruby-break'] = '1';
        }

        $base = $base->with(children: $this->boxes($this->base, $baseStart, $baseEnd));

        // Like Chrome, the base of the parts after the annotation ends goes on without one
        return $this->pair->with($style, $annotationStart === $annotationEnd ? [$base] : [
            $base,
            $text->with(children: [$text->children[0]->with(children: $this->boxes($this->annotation, $annotationStart, $annotationEnd))]),
        ]);
    }

    /**
     * The boxes of the given words, without the spaces after the last when the line breaks there, those of one text as one.
     *
     * @param list<array{Box, float, float, bool}> $words
     *
     * @return list<Box>
     */
    private function boxes(array $words, int $start, int $end): array
    {
        $boxes = array_column(\array_slice($words, $start, $end - $start), 0);
        if ($boxes && $end < \count($words)) {
            $boxes[\count($boxes) - 1] = ($this->end)($boxes[\count($boxes) - 1]);
        }
        // Like Chrome, the words of a text are laid out as one run, kerned across their spaces
        $runs = [];
        foreach ($boxes as $index => $box) {
            if ($index > 0 && InlineFormatting::continues($boxes[$index - 1], $box)) {
                $runs[\count($runs) - 1][] = $box;
            } else {
                $runs[] = [$box];
            }
        }

        return \array_map(InlineFormatting::merge(...), $runs);
    }
}
