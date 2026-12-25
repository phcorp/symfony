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
 * kerning between them shortens (or widens) the first one and moves everything after it, the inline boxes around them
 * included.
 *
 * @internal
 */
final class InlineKerning
{
    /**
     * @param list<Fragment>                                            $fragments The fragments of a left-to-right line, in order
     * @param \Closure(Fragment): (array{FontStyle, int|string}|null)   $font      The font of a text and its key, null when it is not kerned
     * @param \Closure(string, string, string, FontStyle): (float|null) $kerning   How much longer a text is between two graphemes of one run than alone
     * @param \Closure(Fragment, float, float): Fragment                $translate
     * @param \Closure(\Dom\Text): string                               $runText   The normalized data of a text, see LayoutUnits::runText()
     *
     * @return list<Fragment>
     */
    public static function apply(array $fragments, \Closure $font, \Closure $kerning, \Closure $translate, \Closure $runText): array
    {
        $leaves = [];
        foreach ($fragments as $fragment) {
            self::collect($fragment, [], $leaves);
        }
        $count = \count($leaves);
        $fonts = [];
        $joined = [];
        for ($index = 1; $index < $count; ++$index) {
            [$first, $firstPath] = $leaves[$index - 1];
            [$second, $secondPath] = $leaves[$index];
            if (null === $first || null === $second || abs($second->bounds->x - $first->bounds->x - $first->bounds->width) > 1e-6 || !self::sameBaseline($firstPath, $secondPath)) {
                continue;
            }
            // Nor do the texts on each side of the edge of a box of another direction, as of an isolated box, which
            // the algorithm puts in runs apart
            if (($first->style['direction'] ?? 'ltr') !== ($second->style['direction'] ?? 'ltr')) {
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
        $broken = self::broken($leaves, $runText);
        $kerned = new \WeakMap();
        $gaps = [];
        $total = 0.0;
        for ($index = 0; $index < $count; ++$index) {
            $before = isset($joined[$index]);
            $after = isset($joined[$index + 1]);
            if (!$before && !$after) {
                continue;
            }
            $fragment = $leaves[$index][0];
            $node = $fragment->node;
            // The part of a text that a line break cuts is shaped again on its own, apart from the texts beside it
            $previous = $before && !($node !== $leaves[$index - 1][0]?->node && isset($broken[$node])) && preg_match('/\X$/u', (string) $leaves[$index - 1][0]?->text, $match) ? $match[0] : '';
            $next = $after && !($node !== $leaves[$index + 1][0]?->node && isset($broken[$node])) && preg_match('/^\X/u', (string) $leaves[$index + 1][0]?->text, $match) ? $match[0] : '';
            if ('' === $previous && '' === $next) {
                continue;
            }
            if (null === $delta = $kerning($previous, (string) $fragment->text, $next, $fonts[$index][0])) {
                return $fragments;
            }
            // The line of an inline box is aligned again in the line around it
            $kerned[$fragment] = $delta;
            if (0.0 !== $delta -= (float) ($fragment->style['-renderer-run-kerning'] ?? 0.0)) {
                $total += $delta;
                $gaps[] = [$fragment->bounds->x + $fragment->bounds->width, $total];
            }
        }
        if (!$gaps) {
            return $fragments;
        }
        $shift = static function (float $x) use ($gaps): float {
            $low = 0;
            $high = \count($gaps);
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                $gaps[$middle][0] <= $x + 4 * \PHP_FLOAT_EPSILON * max(1.0, abs($x)) ? $low = $middle + 1 : $high = $middle;
            }

            return 0 === $low ? 0.0 : $gaps[$low - 1][1];
        };
        $replace = static function (Fragment $fragment) use (&$replace, $shift, $translate, $kerned): Fragment {
            $dx = $shift($fragment->bounds->x);
            if (null !== $fragment->text || null !== $fragment->image || null !== $fragment->content || !self::inline($fragment)) {
                $growth = null !== $fragment->text ? $shift($fragment->bounds->x + $fragment->bounds->width) - $dx : 0.0;
                if (0.0 === $growth) {
                    return 0.0 === $dx ? $fragment : $translate($fragment, $dx, 0.0);
                }
                $children = [];
            } else {
                $growth = $shift($fragment->bounds->x + $fragment->bounds->width) - $dx;
                $children = array_map($replace, $fragment->children);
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

        $fragments = array_map($replace, $fragments);
        // The closure holds itself: release it without the cycle collector
        $replace = null;

        return $fragments;
    }

    /**
     * Finds the texts that a line break cuts, which start on an earlier line or go on to a later one.
     *
     * @param list<array{Fragment|null, list<Fragment>}> $leaves
     * @param \Closure(\Dom\Text): string                $runText
     *
     * @return \WeakMap<\Dom\Node, true>
     */
    private static function broken(array $leaves, \Closure $runText): \WeakMap
    {
        /** @var \WeakMap<\Dom\Text, string> $texts */
        $texts = new \WeakMap();
        foreach ($leaves as [$leaf]) {
            if ($leaf?->node instanceof \Dom\Text) {
                $texts[$leaf->node] = ($texts[$leaf->node] ?? '').$leaf->text;
            }
        }
        /** @var \WeakMap<\Dom\Node, true> $broken */
        $broken = new \WeakMap();
        foreach ($texts as $node => $text) {
            if ($runText($node) !== LayoutUnits::normalizeRunText(str_replace("\u{00AD}", '', $text))) {
                $broken[$node] = true;
            }
        }

        return $broken;
    }

    /**
     * Lists the leaves of a fragment in order: its texts with the inline boxes around them, and null for what ends a run.
     *
     * @param list<Fragment>                             $path
     * @param list<array{Fragment|null, list<Fragment>}> $leaves
     */
    private static function collect(Fragment $fragment, array $path, array &$leaves): void
    {
        if (null !== $fragment->text) {
            // An empty text holds no glyph between its neighbors
            if ('' !== $fragment->text) {
                $leaves[] = [$fragment, $path];
            }

            return;
        }
        if (null !== $fragment->image || null !== $fragment->content || !self::inline($fragment) || null !== $fragment->transform || null !== $fragment->topLayer) {
            $leaves[] = [null, []];

            return;
        }
        $path[] = $fragment;
        foreach ($fragment->children as $child) {
            self::collect($child, $path, $leaves);
        }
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
