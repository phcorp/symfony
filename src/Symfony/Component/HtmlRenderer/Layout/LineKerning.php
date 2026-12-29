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

use Symfony\Component\HtmlRenderer\Font\FontStyle;

/**
 * Tells the line breaker how much the texts of a line change in the shaped runs that they continue across inline
 * element boundaries, as InlineKerning gives them once the line is laid out and as the max-content width counts them:
 * content that fits its line once kerned is not wrapped for the width it has measured apart.
 *
 * Each text takes its advance between the last grapheme of the text before it and the first of the text after it,
 * when they continue one run; the last text of the line so far has no text after it yet. A run ends at null, which
 * stands for what is not a text, and at an inline box edge, margin, border or padding, or a shift off the baseline.
 *
 * A leaf is a text with its font, the key of its font, its node, whether it starts and ends where the data of its node
 * does, whether it holds whole words, and its pseudo-element. Only parts of whole words kern: the parts of one text, as
 * InlineKerning::partsOfOneText() tells them, kern each other only under device metrics, which measure them apart, and a
 * part continues the text of another node only on a side it shares with its node.
 *
 * Each box is summed up once per layout, from the sums of the boxes it holds: its first and last texts, with whether
 * an edge ends the run between them and its sides, how much its texts change between themselves, the grapheme after
 * its first text when they change it, and the grapheme before its last text with its change. The tail of a line is its
 * last text, with whether an edge ends the run after it, the grapheme before it and its change.
 *
 * @phpstan-type Leaf array{0: string, 1: FontStyle, 2: int|string, 5: \Dom\Node|null, 6: bool, 7: bool, 8: bool, 9: string|null, ...}
 * @phpstan-type Text array{Leaf|null, bool}
 * @phpstan-type Sum array{Text, Text, bool, float, string|null, string, float}
 * @phpstan-type Tail array{Text, string, float}
 *
 * @internal
 */
final class LineKerning
{
    /** @var \WeakMap<Box, array{Sum|null}> */
    private \WeakMap $sums;
    /** @var \WeakMap<BlockFlowState, array{int|null, float, Tail|null}> The first fragment of the line of each flow, the change of the texts put on it and the last of them */
    private \WeakMap $lines;

    /**
     * @param \Closure(Box, FontStyle): (array{0: 'text', 1: Leaf|null, 2: array{Box, bool, bool}|null, 3?: float}|array{'break'}|array{'box', array{Box, bool, bool}, list<array{Box, FontStyle}>}|null) $itemOf  What a box gives the runs of its line
     * @param \Closure(Box, array<string, string>): FontStyle                                                                                                                                             $fontOf  The font of a box from the style it inherits
     * @param \Closure(string, string, string, FontStyle): (float|null)                                                                                                                                   $kerning How much longer a text is between two graphemes of one run than alone
     * @param bool                                                                                                                                                                                        $whole   Whether the parts of one text on a line have the widths of their text whole, which device metrics leave apart
     */
    public function __construct(
        private readonly \Closure $itemOf,
        private readonly \Closure $fontOf,
        private readonly \Closure $kerning,
        private readonly bool $whole,
    ) {
        $this->sums = new \WeakMap();
        $this->lines = new \WeakMap();
    }

    /**
     * The change of the line once the boxes from $start to before $end are put on it, after what it holds.
     *
     * @param list<Box> $boxes
     */
    public function change(BlockFlowState $state, array $boxes, int $start, int $end): float
    {
        $cursor = $this->cursor($state);
        for ($index = $start; $index < $end; ++$index) {
            $cursor = $this->advance($cursor, $boxes[$index], $state->style);
        }

        return $cursor[0];
    }

    /**
     * The change of the line so far and its last text, to advance over the boxes that would follow on it.
     *
     * @return array{float, Tail|null}
     */
    public function cursor(BlockFlowState $state): array
    {
        $line = $this->line($state);

        return [$line[1], $line[2]];
    }

    /**
     * The change of the texts of a box between themselves, which its own lines give it.
     *
     * @param array<string, string> $inherited
     */
    public function inside(Box $box, array $inherited): float
    {
        return $this->advance([0.0, null], $box, $inherited)[0];
    }

    /**
     * Puts a box on the line; one laid out on its own lines leaves only its last one there, whose texts are not followed.
     */
    public function commit(BlockFlowState $state, Box $box, bool $crossed): void
    {
        $line = $this->line($state);
        $this->lines[$state] = [$line[0], ...$crossed ? [0.0, null] : $this->advance([$line[1], $line[2]], $box, $state->style)];
    }

    /**
     * Moves a cursor past a box.
     *
     * @param array{float, Tail|null} $cursor
     * @param array<string, string>   $inherited
     *
     * @return array{float, Tail|null}
     */
    public function advance(array $cursor, Box $box, array $inherited): array
    {
        if (null === $sum = $this->sum($box, ($this->fontOf)($box, $inherited))) {
            return $cursor;
        }
        $tail = $cursor[1] ?? [[null, true], '', 0.0];
        $sum = $this->join([[null, true], $tail[0], false, $cursor[0], null, $tail[1], $tail[2]], $sum);

        return [$sum[3], [$sum[1], $sum[5], $sum[6]]];
    }

    /**
     * The last text of a box and the first of the box after it, when they continue one run.
     *
     * @return array{Leaf, Leaf}|null
     */
    public function across(Box $before, FontStyle $beforeFont, Box $after, FontStyle $afterFont): ?array
    {
        if (null === $first = $this->sum($before, $beforeFont)) {
            return null;
        }
        if (null === $second = $this->sum($after, $afterFont)) {
            return null;
        }
        if (null === $last = $first[1][0]) {
            return null;
        }
        if (null === $next = $second[0][0]) {
            return null;
        }

        return $this->continues($first[1], $second[0]) ? [$last, $next] : null;
    }

    /**
     * @return Sum|null
     */
    private function sum(Box $box, FontStyle $font): ?array
    {
        if (null !== $sum = $this->sums[$box] ?? null) {
            return $sum[0];
        }
        $item = ($this->itemOf)($box, $font);
        if (null === $item) {
            $sum = null;
        } elseif ('break' === $item[0]) {
            $sum = [[null, true], [null, true], true, 0.0, null, '', 0.0];
        } elseif ('text' === $item[0]) {
            $sum = [[$item[1], $item[2][1] ?? false], [$item[1], $item[2][2] ?? false], true, $item[3] ?? 0.0, null, '', 0.0];
        } else {
            $sum = null;
            foreach ($item[2] as [$child, $childFont]) {
                if (null !== $childSum = $this->sum($child, $childFont)) {
                    $sum = null === $sum ? $childSum : $this->join($sum, $childSum);
                }
            }
            // The edges of the box end the runs through its sides
            if (null !== $sum) {
                $sum[0][1] = $sum[0][1] || $item[1][1];
                $sum[1][1] = $sum[1][1] || $item[1][2];
            }
        }
        $this->sums[$box] = [$sum];

        return $sum;
    }

    /**
     * Sums up two boxes one after the other.
     *
     * @param Sum $first
     * @param Sum $second
     *
     * @return Sum
     */
    private function join(array $first, array $second): array
    {
        [$last, $previous, $own] = [$first[1], $first[5], $first[6]];
        $change = $first[3] + $second[3];
        $firstNext = $first[4];
        if (!$this->continues($last, $second[0])) {
            return [$first[0], $second[1], false, $change, $firstNext, $second[5], $second[6]];
        }
        /** @var Leaf $text */
        $text = $last[0];
        /** @var Leaf $next */
        $next = $second[0][0];
        // The last text of the first now has one after it
        $grapheme = InlineKerning::firstGrapheme($next[0]);
        $change += $this->kerning($previous, $text[0], $grapheme, $text[1]) - $own;
        if ($first[2]) {
            $firstNext = $grapheme;
        }
        // And the first text of the second one before it
        $before = InlineKerning::lastGrapheme($text[0]);
        $alone = null === $second[4] ? 0.0 : $this->kerning('', $next[0], $second[4], $next[1]);
        $joined = $this->kerning($before, $next[0], $second[4] ?? '', $next[1]);
        $change += $joined - $alone;

        return $second[2] ? [$first[0], $second[1], false, $change, $firstNext, $before, $joined] : [$first[0], $second[1], false, $change, $firstNext, $second[5], $second[6]];
    }

    /**
     * Whether a text continues the run of the text before it.
     *
     * @param Text $before
     * @param Text $after
     */
    private function continues(array $before, array $after): bool
    {
        [$first, $second] = [$before[0], $after[0]];
        if (null === $first || null === $second || $before[1] || $after[1] || $first[2] !== $second[2] || !$first[8] || !$second[8]) {
            return false;
        }

        return InlineKerning::partsOfOneText($first[5], $first[9], $second[5], $second[9]) ? !$this->whole : $first[7] && $second[6];
    }

    private function kerning(string $previous, string $text, string $next, FontStyle $font): float
    {
        return '' === $previous && '' === $next ? 0.0 : ($this->kerning)($previous, $text, $next, $font) ?? 0.0;
    }

    /**
     * The line of a flow, started again when the flow starts a new one.
     *
     * @return array{int|null, float, Tail|null}
     */
    private function line(BlockFlowState $state): array
    {
        $line = $state->inlineGroup[0] ?? null;
        $current = $this->lines[$state] ?? null;
        if (null === $current || $line !== $current[0]) {
            return $this->lines[$state] = [$line, 0.0, null];
        }

        return $current;
    }
}
