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
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Paint\Transform;

/**
 * Gives the texts of a line that continue one shaped run their advances in that run, as browsers shape it whole.
 *
 * Two texts continue one run when they touch, with nothing but inline element boundaries between them, no margin, border
 * or padding, and have the same font, with no letter spacing, on the same baseline, in boxes of the same direction. The
 * parts of one text on a line already have the widths it has whole (BlockFlowLayout::textItemPart()), but under device
 * metrics, which measure them apart. The kerning between them shortens (or widens) the first one and moves everything
 * after it on its line, the inline boxes around them included. An inline box laid out on lines of its own holds the
 * texts of several lines, each kerned apart. The first text of a line after a wrap may lose its kerning with the text
 * after it (reshaped()).
 *
 * @internal
 */
final class InlineKerning
{
    // The format characters the shaper passes over, as a zero-width space or a joiner, but a soft hyphen, which may show
    // a hyphen
    private const FORMAT = '[^\P{Cf}\x{AD}]';

    /**
     * Whether two texts are parts of one text: those of one node and pseudo-element, as InlineFormatting::continues() joins
     * them, which the line measures whole (BlockFlowLayout::textItemPart()) but under device metrics. LineKerning, which
     * measures the lines before they are laid out, joins texts by the same rule.
     */
    public static function partsOfOneText(?\Dom\Node $node, ?string $pseudoElement, ?\Dom\Node $otherNode, ?string $otherPseudoElement): bool
    {
        return null !== $node && $node === $otherNode && $pseudoElement === $otherPseudoElement;
    }

    /**
     * @param list<Fragment>                                            $fragments The fragments of a left-to-right line, in order; those of an inline box laid out on its own lines hold the texts of all of them
     * @param \Closure(Fragment): (array{FontStyle, int|string}|null)   $font      The font of a text and its key, null when it is not kerned
     * @param \Closure(string, string, string, FontStyle): (float|null) $kerning   How much longer a text is between two graphemes of one run than alone
     * @param \Closure(string, FontStyle): float                        $width     The width of a text laid out as one run
     * @param \Closure(Fragment, float, float): Fragment                $translate
     * @param \Closure(\Dom\Text): string                               $runText   The normalized data of a text, see LayoutUnits::runText()
     * @param \Closure(Fragment): array{bool, bool}                     $edges     Whether an inline box has a margin, border or padding at its start side and at its end side
     * @param bool                                                      $whole     Whether the parts of one text on the line have the widths of their text whole, which device metrics leave apart
     * @param array{Fragment, list<Fragment>}|null                      $before    The last text of the line before, with the inline boxes around it, when a wrap ends that line
     *
     * @return list<Fragment>
     */
    public static function apply(array $fragments, \Closure $font, \Closure $kerning, \Closure $width, \Closure $translate, \Closure $runText, \Closure $edges, bool $whole, ?array $before = null): array
    {
        $leaves = [];
        /** @var \WeakMap<Fragment, array{int, int}> $lines */
        $lines = new \WeakMap();
        $line = 0;
        $last = null;
        foreach ($fragments as $fragment) {
            self::collect($fragment, [], $leaves, $lines, $line, $last);
        }
        $count = \count($leaves);
        $fonts = [];
        $joined = [];
        for ($index = 1; $index < $count; ++$index) {
            [$first, $firstPath, $firstLine] = $leaves[$index - 1];
            [$second, $secondPath, $secondLine] = $leaves[$index];
            if (null === $first || null === $second || $firstLine !== $secondLine || abs(self::flowX($second, $secondPath) - self::flowX($first, $firstPath) - $first->bounds->width) > 1e-6 || !self::sameBaseline($firstPath, $secondPath)) {
                continue;
            }
            // Nor do the texts on each side of the edge of a box of another direction, as of an isolated box, which
            // the algorithm puts in runs apart, nor the parts of one text, which the line measures as their text whole
            if (($first->style['direction'] ?? 'ltr') !== ($second->style['direction'] ?? 'ltr') || $whole && self::partsOfOneText($first->node, $first->pseudoElement, $second->node, $second->pseudoElement)) {
                continue;
            }
            $fonts[$index - 1] ??= self::font($first, $font);
            $fonts[$index] ??= self::font($second, $font);
            if (false !== $fonts[$index - 1] && false !== $fonts[$index] && $fonts[$index - 1][1] === $fonts[$index][1]) {
                $joined[$index] = true;
            }
        }
        if (!$joined) {
            return $fragments;
        }
        [$apart, $afterSpace, $breaks] = self::cuts($leaves, $runText);
        [$behind, $ahead] = self::contexts($leaves, $joined);
        // A leaf of format characters alone takes no share of the kerning around it: the next part of its text takes
        // the share of its first glyph with the text before
        for ($index = 1; $index < $count; ++$index) {
            if (isset($joined[$index]) && !isset($joined[$index + 1]) && self::formatOnly((string) $leaves[$index][0]?->text) && self::continues($leaves, $joined, $index + 1)) {
                $fonts[$index + 1] = $fonts[$index];
                $joined[$index + 1] = true;
            }
        }
        $alone = self::reshaped($leaves, $joined, $fonts, $font, $width, $edges, $before, $apart, $afterSpace);
        $reshapedEnds = self::reshapedEnds($leaves, $fonts, $font, $width, $breaks);
        $kerned = new \WeakMap();
        $gaps = [];
        for ($index = 0; $index < $count; ++$index) {
            $joinsPrevious = isset($joined[$index]) && !isset($reshapedEnds[$index]);
            $joinsNext = isset($joined[$index + 1]) && !isset($alone[$index]);
            if (!$joinsPrevious && !$joinsNext) {
                continue;
            }
            $fragment = $leaves[$index][0];
            $node = $fragment->node;
            // The part of a text that a line break cuts at no space kerns with the text beside it as the words that stand
            // for it there do (cuts())
            $cut = null !== $node ? $apart[$node] ?? null : null;
            $previous = $joinsPrevious && (null === $cut || $node === $leaves[$index - 1][0]?->node || null !== $cut[0]) ? $behind[$index - 1] : '';
            $next = $joinsNext && (null === $cut || $node === $leaves[$index + 1][0]?->node || null !== $cut[1]) ? $ahead[$index + 1] : '';
            if ('' === $previous && '' === $next) {
                continue;
            }
            if (null === $cut) {
                $delta = $kerning($previous, (string) $fragment->text, $next, $fonts[$index][0]);
            } else {
                $startShare = '' === $previous ? 0.0 : $kerning($previous, $cut[0] ?? (string) $fragment->text, '', $fonts[$index][0]);
                $endShare = '' === $next ? 0.0 : $kerning('', $cut[1] ?? (string) $fragment->text, $next, $fonts[$index][0]);
                $delta = null === $startShare || null === $endShare ? null : $startShare + $endShare;
            }
            if (null === $delta) {
                return $fragments;
            }
            // The line of an inline box is aligned again in the line around it
            $kerned[$fragment] = $delta;
            if (0.0 !== $delta -= (float) ($fragment->style['-renderer-run-kerning'] ?? 0.0)) {
                $lineGaps = $leaves[$index][2];
                $gaps[$lineGaps][] = [self::flowX($fragment, $leaves[$index][1]) + $fragment->bounds->width, ($gaps[$lineGaps][\count($gaps[$lineGaps] ?? []) - 1][1] ?? 0.0) + $delta];
            }
        }
        if (!$gaps) {
            return $fragments;
        }
        // Each line moves what follows its kerned texts on it
        $shift = static function (float $x, int $line) use ($gaps): float {
            $low = 0;
            $high = \count($gaps[$line] ?? []);
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                $gaps[$line][$middle][0] <= $x + 4 * \PHP_FLOAT_EPSILON * max(1.0, abs($x)) ? $low = $middle + 1 : $high = $middle;
            }

            return 0 === $low ? 0.0 : $gaps[$line][$low - 1][1];
        };
        // Gaps are where the texts are in the flow, before the relatively positioned boxes around them move them
        $replace = static function (Fragment $fragment, float $outer = 0.0) use (&$replace, $shift, $translate, $kerned, $lines): Fragment {
            $offset = $outer + InlineFormatting::relativeX($fragment);
            $x = $fragment->bounds->x - $offset;
            [$first, $last] = $lines[$fragment] ?? [0, 0];
            $dx = $shift($x, $first);
            if (null !== $fragment->text || null !== $fragment->image || null !== $fragment->content || !self::inline($fragment)) {
                $growth = null !== $fragment->text ? $shift($x + $fragment->bounds->width, $last) - $dx : 0.0;
                if (0.0 === $growth) {
                    return 0.0 === $dx ? $fragment : $translate($fragment, $dx, 0.0);
                }
                $children = [];
            } else {
                $growth = $shift($x + $fragment->bounds->width, $last) - $dx;
                $children = \array_map(static fn (Fragment $child): Fragment => $replace($child, $offset), $fragment->children);
                if (0.0 === $dx && 0.0 === $growth && $children === $fragment->children) {
                    return $fragment;
                }
            }
            $bounds = new Rect($fragment->bounds->x + $dx, $fragment->bounds->y, max(0.0, $fragment->bounds->width + $growth), $fragment->bounds->height);
            $style = isset($kerned[$fragment]) ? ['-renderer-run-kerning' => \sprintf('%.17H', $kerned[$fragment])] + $fragment->style : $fragment->style;

            return new Fragment(
                $fragment->node,
                $bounds,
                $style,
                $fragment->text,
                $children,
                $fragment->image,
                null === $fragment->transform ? null : Transform::moved($fragment->transform, $dx, 0),
                $fragment->backgrounds,
                $fragment->run,
                $fragment->pseudoElement,
                $fragment->topLayer,
                $fragment->scroll?->moved($dx, 0),
                $fragment->borderImage,
                $fragment->anchor,
                $fragment->content,
                $fragment->surfaceBackground,
                $fragment->outline,
                $fragment->shadows,
                $fragment->fieldset,
                $fragment->clip,
                $fragment->mask,
                $fragment->paintOrder,
            );
        };

        $fragments = \array_map(static fn (Fragment $fragment): Fragment => $replace($fragment), $fragments);
        // The closure holds itself: release it without the cycle collector
        $replace = null;

        return $fragments;
    }

    /**
     * The last text of the fragments of a line, with the inline boxes around it, null when something else ends the line.
     *
     * @param list<Fragment> $fragments
     *
     * @return array{Fragment, list<Fragment>}|null
     */
    public static function lastText(array $fragments): ?array
    {
        /** @var \WeakMap<Fragment, array{int, int}> $lines */
        $lines = new \WeakMap();
        $line = 0;
        for ($index = \count($fragments) - 1; $index >= 0; --$index) {
            $leaves = [];
            $last = null;
            self::collect($fragments[$index], [], $leaves, $lines, $line, $last);
            if ($leaves) {
                $leaf = $leaves[\count($leaves) - 1];

                return null === $leaf[0] ? null : [$leaf[0], $leaf[1]];
            }
        }

        return null;
    }

    /**
     * Finds the first texts of lines that a wrap reshapes apart from the text after them.
     *
     * Chrome shapes the text of a paragraph before it breaks it into lines, and shapes again the start of a line whose
     * first glyph kerns with the space of the wrap before it, from the start of the line to the first offset between
     * graphemes that do not kern. When no such offset is left in the first text of the line, that text is shaped apart
     * from the text after it, which keeps its share of their kerning. A line that starts after a break at no space keeps
     * its kerning, as does a line that ends at the space of a wrap, and a text cut at no space (cuts()).
     *
     * @param list<array{Fragment|null, list<Fragment>, int}>         $leaves
     * @param array<int, true>                                        $joined
     * @param array<int, array{FontStyle, int|string}|false>          $fonts
     * @param \Closure(Fragment): (array{FontStyle, int|string}|null) $font
     * @param \Closure(string, FontStyle): float                      $width
     * @param \Closure(Fragment): array{bool, bool}                   $edges
     * @param array{Fragment, list<Fragment>}|null                    $before
     * @param \WeakMap<\Dom\Node, array{string|null, string|null}>    $apart
     * @param \WeakMap<\Dom\Node, true>                               $afterSpace
     *
     * @return array<int, true> The leaves that lose their kerning with the text after them
     */
    private static function reshaped(array $leaves, array $joined, array $fonts, \Closure $font, \Closure $width, \Closure $edges, ?array $before, \WeakMap $apart, \WeakMap $afterSpace): array
    {
        $alone = [];
        $count = \count($leaves);
        for ($start = 0; $start < $count; $start = $end + 1) {
            // The leaves of one line, from $start to $end
            $end = $start;
            while ($end + 1 < $count && $leaves[$end + 1][2] === $leaves[$start][2]) {
                ++$end;
            }
            $group = self::group($leaves, $start, $end);
            $tail = $start > 0 ? $leaves[$start - 1] : $before;
            $node = $leaves[$start][0]?->node;
            // The space of the wrap hangs at the end of the line before, or was trimmed from a part of the same text
            if (isset($joined[$group + 1]) && null !== $tail && null !== $tail[0] && null !== $node && !isset($apart[$node]) && (str_ends_with((string) $tail[0]->text, ' ') || isset($afterSpace[$node])) && self::continuesAcross($tail, $leaves[$start], $font, $edges)) {
                $text = self::text($leaves, $start, $group);
                if (self::kernsThrough(' '.$text, $fonts[$group][0], $width)) {
                    $alone[$group] = true;
                }
            }
        }

        return $alone;
    }

    /**
     * Finds the texts that lose their kerning with the text before them, as Chrome reshapes the end of a line broken at
     * a zero-width space from the break back to the first offset between graphemes that do not kern: a text that starts
     * on the line and whose graphemes all kern up to the one after the break is shaped apart from the text before it.
     *
     * @param list<array{Fragment|null, list<Fragment>, int}>         $leaves
     * @param array<int, array{FontStyle, int|string}|false>          $fonts
     * @param \Closure(Fragment): (array{FontStyle, int|string}|null) $font
     * @param \Closure(string, FontStyle): float                      $width
     * @param \WeakMap<\Dom\Node, string>                             $breaks
     *
     * @return array<int, true>
     */
    private static function reshapedEnds(array $leaves, array $fonts, \Closure $font, \Closure $width, \WeakMap $breaks): array
    {
        $reshaped = [];
        foreach ($leaves as $index => [$leaf, , $line]) {
            $node = $leaf?->node;
            if (null === $node || !isset($breaks[$node]) || $node === ($leaves[$index + 1][0] ?? null)?->node && $line === $leaves[$index + 1][2]) {
                continue;
            }
            for ($start = $index; $start > 0 && $node === $leaves[$start - 1][0]?->node && $line === $leaves[$start - 1][2]; --$start) {
            }
            $fonts[$index] ??= self::font($leaf, $font);
            $text = preg_replace('/^'.self::FORMAT.'+/u', '', self::text($leaves, $start, $index)).$breaks[$node];
            if (false !== $fonts[$index] && self::kernsThrough($text, $fonts[$index][0], $width)) {
                $reshaped += array_fill_keys(range($start, $index), true);
            }
        }

        return $reshaped;
    }

    /**
     * Finds the texts that a line break cuts, which start on an earlier line or go on to a later one: those cut at no
     * space, as at a hyphen or between two letters, and those whose part on the line starts after a space.
     *
     * Like Chrome, the part of a text cut at no space keeps its kerning with the text on its other side, which shapes
     * the same as the words of the text from that side to the first space after the cut: those words stand for the part
     * there. A part cut on both sides, or whose text another one makes up, is shaped apart from the texts beside it.
     *
     * @param list<array{Fragment|null, list<Fragment>, int}> $leaves
     * @param \Closure(\Dom\Text): string                     $runText
     *
     * @return array{\WeakMap<\Dom\Node, array{string|null, string|null}>, \WeakMap<\Dom\Node, true>, \WeakMap<\Dom\Node, string>} The texts cut at no space, with the words that stand for their part at its start and at its end, the texts whose part starts after a space, and the texts whose part on the line starts them and ends at a zero-width space, with the grapheme after the break
     */
    private static function cuts(array $leaves, \Closure $runText): array
    {
        // The parts of a text on the lines of an inline box laid out on lines of its own are cut at spaces when they
        // make up the text with spaces between them
        /** @var \WeakMap<\Dom\Text, array<int, string>> $texts */
        $texts = new \WeakMap();
        foreach ($leaves as [$leaf, , $line]) {
            if ($leaf?->node instanceof \Dom\Text) {
                $parts = $texts[$leaf->node] ?? [];
                $parts[$line] = ($parts[$line] ?? '').$leaf->text;
                $texts[$leaf->node] = $parts;
            }
        }
        /** @var \WeakMap<\Dom\Node, array{string|null, string|null}> $apart */
        $apart = new \WeakMap();
        /** @var \WeakMap<\Dom\Node, true> $afterSpace */
        $afterSpace = new \WeakMap();
        /** @var \WeakMap<\Dom\Node, string> $breaks */
        $breaks = new \WeakMap();
        foreach ($texts as $node => $parts) {
            $whole = $runText($node);
            $part = LayoutUnits::normalizeRunText(str_replace("\u{00AD}", '', implode(' ', $parts)));
            if ($whole === $part) {
                continue;
            }
            $end = '' !== $part && !str_contains($whole, "\u{00AD}") ? \strlen($whole) - \strlen($part) : -1;
            if ($end > 0 && str_ends_with($whole, $part) && ' ' === $whole[$end - 1]) {
                $afterSpace[$node] = true;
            } elseif (!($end > 0 && str_starts_with($whole, $part) && ' ' === $whole[\strlen($part)])) {
                $apart[$node] = self::standIns($node->data, implode(' ', $parts), $end);
                if ($end > 0 && str_ends_with($part, "\u{200B}") && str_starts_with($whole, $part)) {
                    $breaks[$node] = self::firstGrapheme(substr($whole, \strlen($part)));
                }
            }
        }

        return [$apart, $afterSpace, $breaks];
    }

    /**
     * The words of a text, from its start or up to its end, that stand for its part cut at no space by a line break.
     *
     * @return array{string|null, string|null}
     */
    private static function standIns(string $data, string $part, int $end): array
    {
        $data = trim((string) preg_replace('/[\t\n\r\f ]+/', ' ', $data));
        $part = trim((string) preg_replace('/[\t\n\r\f ]+/', ' ', $part));
        if ($end <= 0 || '' === $part || str_contains($data, "\u{00AD}") || \strlen($data) !== \strlen($part) + $end) {
            return [null, null];
        }
        if (str_starts_with($data, $part)) {
            return [substr($data, 0, strpos($data, ' ', \strlen($part)) ?: \strlen($data)), null];
        }
        if (str_ends_with($data, $part)) {
            return [null, substr($data, (int) strrpos(' '.substr($data, 0, $end), ' '))];
        }

        return [null, null];
    }

    /**
     * The last leaf from $from up to $limit that holds a part of the same text.
     *
     * @param list<array{Fragment|null, list<Fragment>, int}> $leaves
     */
    private static function group(array $leaves, int $from, int $limit): int
    {
        $leaf = $leaves[$from][0];
        while (null !== $leaf && $from !== $limit && null !== ($other = $leaves[$from + 1][0]) && self::partsOfOneText($leaf->node, $leaf->pseudoElement, $other->node, $other->pseudoElement)) {
            ++$from;
        }

        return $from;
    }

    /**
     * @param list<array{Fragment|null, list<Fragment>, int}> $leaves
     */
    private static function text(array $leaves, int $from, int $to): string
    {
        $text = '';
        for ($index = $from; $index <= $to; ++$index) {
            $text .= $leaves[$index][0]?->text;
        }

        return $text;
    }

    /**
     * Whether a text continues the run of the last text of the line before it: same font and direction, and no edge of
     * the inline boxes between them, which keep both on one baseline.
     *
     * @param array{Fragment|null, list<Fragment>, int}|array{Fragment, list<Fragment>} $tail
     * @param array{Fragment|null, list<Fragment>, int}                                 $text
     * @param \Closure(Fragment): (array{FontStyle, int|string}|null)                   $font
     * @param \Closure(Fragment): array{bool, bool}                                     $edges
     */
    private static function continuesAcross(array $tail, array $text, \Closure $font, \Closure $edges): bool
    {
        if (null === $tail[0] || null === $text[0] || false === $tailFont = self::font($tail[0], $font)) {
            return false;
        }
        if (false === $textFont = self::font($text[0], $font)) {
            return false;
        }
        if ($tailFont[1] !== $textFont[1] || ($tail[0]->style['direction'] ?? 'ltr') !== ($text[0]->style['direction'] ?? 'ltr')) {
            return false;
        }
        // The parts of an inline box on two lines are fragments of one box
        $common = 0;
        while (isset($tail[1][$common], $text[1][$common]) && $tail[1][$common]->node === $text[1][$common]->node && $tail[1][$common]->pseudoElement === $text[1][$common]->pseudoElement) {
            ++$common;
        }
        foreach ([[\array_slice($tail[1], $common), 1], [\array_slice($text[1], $common), 0]] as [$boxes, $side]) {
            foreach ($boxes as $box) {
                if ($edges($box)[$side] || 'baseline' !== ($box->style['vertical-align'] ?? 'baseline') || isset($box->style['-renderer-baseline-shift'])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether every two graphemes next to each other in a text kern, as the widths of the words and spaces that hold
     * them tell: a text and its parts are each rounded up to a layout unit, which leaves a difference under two of them
     * to rounding.
     *
     * @param \Closure(string, FontStyle): float $width
     */
    private static function kernsThrough(string $text, FontStyle $font, \Closure $width): bool
    {
        // A soft hyphen breaks the text where it is reshaped with its hyphen
        // Format characters, as a zero-width space, go with the grapheme before them, which kerns through them
        if (str_contains($text, "\u{00AD}") || !preg_match_all('/\X'.self::FORMAT.'*/u', $text, $matches)) {
            return false;
        }
        $graphemes = $matches[0];
        $kerns = static function (string $pair, string $first, string $second) use ($font, $width): bool {
            $change = $width($pair, $font) - $width($first, $font) - $width($second, $font);

            return $change <= -2 / 64 - 1e-9 || $change >= 1 / 64 + 1e-9;
        };
        $word = '';
        foreach ($graphemes as $index => $grapheme) {
            $previous = $graphemes[$index - 1] ?? null;
            if (' ' === $grapheme) {
                // The last grapheme of a word with the space after it
                if ('' !== $word && !$kerns($word.' ', $word, ' ')) {
                    return false;
                }
                $word = '';
            } elseif (' ' === $previous) {
                // The first grapheme of a word with the space before it
                $next = $grapheme;
                for ($after = $index + 1; isset($graphemes[$after]) && ' ' !== $graphemes[$after]; ++$after) {
                    $next .= $graphemes[$after];
                }
                if (!$kerns(' '.$next, ' ', $next)) {
                    return false;
                }
                $word = $grapheme;
            } else {
                if (null !== $previous && !$kerns($previous.$grapheme, $previous, $grapheme)) {
                    return false;
                }
                $word .= $grapheme;
            }
        }

        return true;
    }

    /**
     * Where a leaf is in the flow of its line, before the relatively positioned boxes around it move it.
     *
     * @param list<Fragment> $path
     */
    private static function flowX(Fragment $leaf, array $path): float
    {
        $x = $leaf->bounds->x - InlineFormatting::relativeX($leaf);
        foreach ($path as $box) {
            $x -= InlineFormatting::relativeX($box);
        }

        return $x;
    }

    /**
     * The graphemes each leaf gives as context to the text before it and to the text after it: a leaf of format
     * characters alone, as a zero-width space that a line break opportunity puts apart, passes on the grapheme of the
     * leaf beyond it in its run, which the shaper kerns through it.
     *
     * @param list<array{Fragment|null, list<Fragment>, int}> $leaves
     * @param array<int, true>                                $joined
     *
     * @return array{array<int, string>, array<int, string>} The last graphemes and the first graphemes, by leaf
     */
    private static function contexts(array $leaves, array $joined): array
    {
        $count = \count($leaves);
        $behind = $ahead = [];
        for ($index = 0; $index < $count; ++$index) {
            $text = (string) $leaves[$index][0]?->text;
            $behind[$index] = self::formatOnly($text) && self::continues($leaves, $joined, $index) ? preg_replace('/'.self::FORMAT.'+$/u', '', $behind[$index - 1]).$text : self::lastGrapheme($text);
        }
        for ($index = $count - 1; $index >= 0; --$index) {
            $text = (string) $leaves[$index][0]?->text;
            $ahead[$index] = self::formatOnly($text) && self::continues($leaves, $joined, $index + 1) ? $text.preg_replace('/^(?:'.self::FORMAT.'|\p{M})+/u', '', $ahead[$index + 1]) : self::firstGrapheme($text);
        }

        return [$behind, $ahead];
    }

    private static function formatOnly(string $text): bool
    {
        return '' !== $text && preg_match('/^'.self::FORMAT.'+$/u', $text);
    }

    /**
     * Whether a leaf continues the run of the leaf before it: joined to it, or the next part of its text on its line.
     *
     * @param list<array{Fragment|null, list<Fragment>, int}> $leaves
     * @param array<int, true>                                $joined
     */
    private static function continues(array $leaves, array $joined, int $index): bool
    {
        if (isset($joined[$index])) {
            return true;
        }
        $first = $leaves[$index - 1][0] ?? null;
        $second = $leaves[$index][0] ?? null;

        return null !== $first && null !== $second && $leaves[$index - 1][2] === $leaves[$index][2] && self::partsOfOneText($first->node, $first->pseudoElement, $second->node, $second->pseudoElement);
    }

    /**
     * The first grapheme of a text, with the format characters (zero-width space, joiners...) and marks before it,
     * which the shaper passes over: a glyph kerns with the one after them.
     */
    public static function firstGrapheme(string $text): string
    {
        return preg_match('/^(?:'.self::FORMAT.'|\p{M})*\X/u', $text, $match) ? $match[0] : '';
    }

    /**
     * The last grapheme of a text, with the format characters after it.
     */
    public static function lastGrapheme(string $text): string
    {
        return preg_match('/\X'.self::FORMAT.'*$/u', $text, $match) ? $match[0] : '';
    }

    /**
     * Lists the leaves of a fragment in order: its texts with the inline boxes around them and their line, and null for
     * what ends a run. A leaf that starts left of the last one and below it starts the next line of an inline box laid
     * out on its own lines; each fragment keeps the first and the last line it spans.
     *
     * @param list<Fragment>                                  $path
     * @param list<array{Fragment|null, list<Fragment>, int}> $leaves
     * @param \WeakMap<Fragment, array{int, int}>             $lines
     */
    private static function collect(Fragment $fragment, array $path, array &$leaves, \WeakMap $lines, int &$line, ?Fragment &$last): void
    {
        $leaf = null !== $fragment->text || null !== $fragment->image || null !== $fragment->content || !self::inline($fragment) || null !== $fragment->transform || null !== $fragment->topLayer;
        if ($leaf) {
            if (null !== $last && ($fragment->bounds->x <= $last->bounds->x || $fragment->bounds->x < $last->bounds->x + $last->bounds->width) && $fragment->bounds->y >= $last->bounds->y + $last->bounds->height) {
                ++$line;
            }
            $last = $fragment;
            $lines[$fragment] = [$line, $line];
        }
        if (null !== $fragment->text) {
            // An empty text holds no glyph between its neighbors
            if ('' !== $fragment->text) {
                $leaves[] = [$fragment, $path, $line];
            }

            return;
        }
        if ($leaf) {
            $leaves[] = [null, [], $line];

            return;
        }
        $first = $line;
        $path[] = $fragment;
        // Like Chrome, a marker is isolated: its text is shaped apart from the text around it
        $marker = 'marker' === $fragment->pseudoElement;
        if ($marker) {
            $leaves[] = [null, [], $line];
        }
        foreach ($fragment->children as $child) {
            self::collect($child, $path, $leaves, $lines, $line, $last);
        }
        if ($marker) {
            $leaves[] = [null, [], $line];
        }
        $lines[$fragment] = [$first, $line];
    }

    /**
     * @param \Closure(Fragment): (array{FontStyle, int|string}|null) $font
     *
     * @return array{FontStyle, int|string}|false
     */
    private static function font(Fragment $fragment, \Closure $font): array|false
    {
        if ('' === $fragment->text || null !== $fragment->run?->caretPositions || str_contains((string) $fragment->text, "\t")) {
            return false;
        }

        return $font($fragment) ?? false;
    }

    private static function inline(Fragment $fragment): bool
    {
        return 'inline' === ($fragment->style['display'] ?? 'inline') && '1' !== ($fragment->style['-renderer-atomic-inline'] ?? null) && '1' !== ($fragment->style['-renderer-replaced'] ?? null);
    }

    /**
     * Whether the inline boxes that one text closes and the other opens leave both on one baseline.
     *
     * @param list<Fragment> $first
     * @param list<Fragment> $second
     */
    private static function sameBaseline(array $first, array $second): bool
    {
        $common = 0;
        while (isset($first[$common], $second[$common]) && $first[$common] === $second[$common]) {
            ++$common;
        }
        foreach ([\array_slice($first, $common), \array_slice($second, $common)] as $boxes) {
            foreach ($boxes as $box) {
                if ('baseline' !== ($box->style['vertical-align'] ?? 'baseline') || isset($box->style['-renderer-baseline-shift'])) {
                    return false;
                }
            }
        }

        return true;
    }
}
