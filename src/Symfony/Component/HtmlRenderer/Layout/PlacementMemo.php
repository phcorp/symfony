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

/**
 * The placements of boxes in one pass of a layout, shared by the formatting contexts that place a box several times.
 *
 * A flex or grid container can be laid out again at each size it takes, as a stretched item is, and lays out its
 * items again each time: a box placed again with the same key takes its earlier placement, so that nested containers
 * place each box once per distinct key rather than once per size of each of their ancestors.
 *
 * The key holds every input of the placement besides the box: available, forced and definite sizes, and a prefix
 * telling the callers' placements apart. The style a box inherits is that of its parent, the same for every
 * placement of the box. Placements are at the origin, and callers translate them, unless the key holds their position.
 * A pass with other scrollbars places its boxes anew.
 *
 * @internal
 */
final class PlacementMemo
{
    /** @var \WeakMap<Box, array<string, array{Fragment, bool}>>|null The placements, and whether each is the layout of its box */
    private ?\WeakMap $placements = null;
    private bool $sizing = false;
    private int $skipped = 0;
    /** @var \WeakMap<Box, bool>|null */
    private ?\WeakMap $availableHeightFree = null;
    /** @var \WeakMap<Box, Box>|null */
    private ?\WeakMap $autoHeights = null;
    /** @var \WeakMap<Box, array<string, Box>>|null */
    private ?\WeakMap $copies = null;
    /**
     * The baselines of the last lines of fragments, false for none: alone when moving the fragment changes none of it,
     * or with the index of the child it comes from, false for more, and once known, the largest coordinate it depends
     * on, see baselineReach().
     *
     * @var \WeakMap<Fragment, float|false|array{0: float|false, 1: int|false, 2?: float}>|null
     */
    private ?\WeakMap $lineBaselines = null;
    /** @var \WeakMap<Box, bool>|null Whether inline boxes hold no content */
    private ?\WeakMap $contentless = null;
    /** @var \WeakMap<Fragment, bool>|null Whether fragments are or hold atomic inlines */
    private ?\WeakMap $atomicHolders = null;
    /** @var \WeakMap<Box, array<string, array{list<Box>|null, bool}>>|null The parts of decorated inline boxes by their inputs, and whether their first word does not fit */
    private ?\WeakMap $decoratedParts = null;
    /** @var \WeakMap<Box, array<string, float>>|null The largest rooms of the first line at which decorated inline boxes were cut again from the start of a line, by their other inputs */
    private ?\WeakMap $decoratedRecuts = null;
    /** @var \WeakMap<Box, bool>|null Whether inline boxes split into parts that all join, see unbroken() */
    private ?\WeakMap $unbroken = null;
    /** @var \WeakMap<\Dom\Element, float>|null How far the floats that a multi-column box pushes to its next column move down, by their element */
    private ?\WeakMap $pushedFloats = null;

    /**
     * Forgets the placements of the previous pass.
     */
    public function reset(): void
    {
        $this->placements = $this->autoHeights = $this->copies = $this->lineBaselines = $this->contentless = $this->atomicHolders = $this->decoratedParts = $this->decoratedRecuts = $this->unbroken = $this->pushedFloats = null;
        $this->sizing = false;
        $this->skipped = 0;
    }

    /**
     * @param string               $key   What the placement depends on besides the box: the sizes it is given
     * @param \Closure(): Fragment $place
     */
    public function placement(Box $box, string $key, \Closure $place): Fragment
    {
        $this->placements ??= new \WeakMap();
        $known = $this->placements[$box][$key] ?? null;
        if (null !== $known && ($known[1] || $this->sizing)) {
            $this->skipped += (int) !$known[1];

            return $known[0];
        }
        $skipped = $this->skipped;
        $fragment = $place();
        // The placement can have placed the box at other sizes in the meantime
        $shared = $this->placements[$box] ?? [];
        if (!($shared[$key][1] ?? false)) {
            $shared[$key] = [$fragment, $skipped === $this->skipped];
            $this->placements[$box] = $shared;
        }

        return $fragment;
    }

    /**
     * The placement of a box that sizes it, inside which the flex and grid containers keep the placements of their
     * stretched items at their automatic heights: laying them out again at the heights they are stretched to would lay
     * out the subtree of a box once per height of each of its ancestors, when the size of the box does not depend on it.
     *
     * $exact tells whether the placement is the layout of the box, or only has its size; a box whose placement was not
     * exact is placed again with placement() and the same key, where it is used whole.
     *
     * @param \Closure(): Fragment $place
     *
     * @param-out bool $exact
     */
    public function sizing(Box $box, string $key, \Closure $place, ?bool &$exact = null): Fragment
    {
        $sizing = $this->sizing;
        $skipped = $this->skipped;
        $this->sizing = true;
        try {
            $fragment = $this->placement($box, $key, $place);
        } finally {
            $this->sizing = $sizing;
        }
        $exact = $skipped === $this->skipped;
        // A placement that is the layout of its box only sized its items
        if (!$sizing) {
            $this->skipped = $skipped;
        }

        return $fragment;
    }

    /**
     * A placement that is the layout of its box even where boxes are only sized: one whose baseline places it, which the
     * placements of the stretched items it holds move. The items it sizes are sized again.
     *
     * @param \Closure(): Fragment $place
     */
    public function layout(\Closure $place): Fragment
    {
        $sizing = $this->sizing;
        $this->sizing = false;
        try {
            return $place();
        } finally {
            $this->sizing = $sizing;
        }
    }

    /**
     * Whether the container placed keeps the placement of a stretched item at its automatic height, as it does while
     * it is only sized; the placement of the container is then not its layout.
     */
    public function keepsStretched(): bool
    {
        if (!$this->sizing) {
            return false;
        }
        ++$this->skipped;

        return true;
    }

    /**
     * Whether the boxes placed are only sized.
     */
    public function isSizing(): bool
    {
        return $this->sizing;
    }

    /**
     * How many placements of stretched items were kept at their automatic heights in the placements being sized: one
     * changing tells a placement that is not the layout of its box.
     */
    public function keptStretched(): int
    {
        return $this->skipped;
    }

    /**
     * The copy of a box at an automatic height that a container lays out in its place, the same in each of its
     * placements so that they share the placements of the copy.
     *
     * @param \Closure(): Box $copy
     */
    public function autoHeight(Box $box, \Closure $copy): Box
    {
        $this->autoHeights ??= new \WeakMap();

        return $this->autoHeights[$box] ??= $copy();
    }

    /**
     * The copy of a box that is measured in its place, the same in each measurement of the pass so that the measurements
     * of a copy, and of the copies nested in it, are shared: a box copied anew at each level of the inline boxes around
     * it, with the boxes nested in it, would be measured once per level.
     *
     * @param string          $key  How the box is copied
     * @param \Closure(): Box $copy
     */
    public function copy(Box $box, string $key, \Closure $copy): Box
    {
        $this->copies ??= new \WeakMap();
        if (null !== $known = $this->copies[$box][$key] ?? null) {
            return $known;
        }
        $copied = $copy();
        $this->copies[$box] = [$key => $copied] + ($this->copies[$box] ?? []);

        return $copied;
    }

    /**
     * The baseline of the last line of a fragment, found once: the line of each inline box around a fragment looks for it,
     * which would walk the boxes nested in it once per box around them.
     *
     * @param \Closure(int|false|null&): ?float $find Also tells what the baseline depends on besides the fragment: null for
     *                                                nothing that moving it changes, the index of the child it comes from,
     *                                                or false for more
     */
    public function lineBaseline(Fragment $fragment, \Closure $find): ?float
    {
        if (null === $entry = $this->lineBaselines[$fragment] ?? null) {
            $via = null;
            $offset = $find($via) ?? false;
            /** @var int|false|null $via */
            $map = $this->lineBaselines ??= new \WeakMap();
            $map[$fragment] = $entry = null === $via ? $offset : [$offset, $via];
        }
        if (\is_array($entry)) {
            $entry = $entry[0];
        }

        return false === $entry ? null : $entry;
    }

    /**
     * Gives a moved copy of a fragment what is known of the fragment that moving it changes none of.
     *
     * Its baseline is the same sums of the differences between coordinates that all move by the same offsets: when these
     * sums are exact, the differences are the same to the last bit.
     *
     * @param float $reach How far the offsets move the copy vertically, infinite unless LineTranslation::onGrid()
     */
    public function translated(Fragment $fragment, Fragment $copy, float $reach): void
    {
        $holders = $this->atomicHolders;
        if (null !== $holders && null !== $holds = $holders[$fragment] ?? null) {
            $holders[$copy] = $holds;
        }
        $baselines = $this->lineBaselines;
        if (null === $baselines || null === $entry = $baselines[$fragment] ?? null) {
            return;
        }
        if (\is_array($entry)) {
            if (false === $entry[1] || ($baseReach = $this->baselineReach($fragment, $baselines)) + $reach >= 68719476736.0) {
                return;
            }
            $entry = [$entry[0], $entry[1], $baseReach + $reach];
        }
        $baselines[$copy] = $entry;
    }

    /**
     * The largest coordinate that the known baseline of a fragment depends on, kept with it: 0 for none, infinite unless
     * all are LineTranslation::onGrid().
     *
     * @param \WeakMap<Fragment, float|false|array{0: float|false, 1: int|false, 2?: float}> $baselines
     */
    private function baselineReach(Fragment $fragment, \WeakMap $baselines): float
    {
        $entry = $baselines[$fragment] ?? null;
        if (!\is_array($entry)) {
            return 0.0;
        }
        if (isset($entry[2])) {
            return $entry[2];
        }
        $reach = \INF;
        // The fragment was read to find its baseline, and the child it comes from too
        if (false !== $entry[1] && LineTranslation::onGrid($top = $fragment->bounds->y) && LineTranslation::onGrid($childTop = ($child = $fragment->children[$entry[1]])->bounds->y)) {
            $reach = max(abs($top), abs($childTop), $this->baselineReach($child, $baselines));
        }
        $entry[2] = $reach;
        $baselines[$fragment] = $entry;

        return $reach;
    }

    /**
     * Whether an inline box holds no content, found once for the same reason.
     *
     * @param \Closure(): bool $find
     */
    public function contentless(Box $box, \Closure $find): bool
    {
        $this->contentless ??= new \WeakMap();

        return $this->contentless[$box] ??= $find();
    }

    /**
     * Whether an inline box was found to split into parts that all join, with nothing that tells them apart on a line:
     * found for a box, it holds for the boxes in it, so that the levels nested in a box are not each split again to be
     * found so, which would split them as many times as the levels around them.
     */
    public function unbroken(Box $box): bool
    {
        return true === ($this->unbroken[$box] ?? null);
    }

    /**
     * Whether an inline box was found to split into parts that all join or not, or null when it was not tested: a box is
     * tested once a pass.
     */
    public function testedUnbroken(Box $box): ?bool
    {
        return $this->unbroken[$box] ?? null;
    }

    /**
     * Remembers an inline box that splits into parts that do not all join.
     */
    public function keepBroken(Box $box): void
    {
        $unbroken = $this->unbroken ??= new \WeakMap();
        $unbroken[$box] = false;
    }

    /**
     * Remembers inline boxes that split into parts that all join.
     *
     * @param iterable<Box> $boxes
     */
    public function keepUnbroken(iterable $boxes): void
    {
        $unbroken = $this->unbroken ??= new \WeakMap();
        foreach ($boxes as $box) {
            $unbroken[$box] = true;
        }
    }

    /**
     * The parts of a decorated inline box, cut at the lines of its content once per inputs in a pass, and whether its first
     * word does not fit the room of its first line.
     *
     * A box whose first word does not fit after the content before it is cut again from the start of a line, and the
     * boxes nested in it are cut again with it: without this, each level of nested boxes doubled the cuts of the boxes in it.
     *
     * @param string                                  $key What the parts depend on besides the box: the width, the room of the first line and the inherited style
     * @param \Closure(): array{list<Box>|null, bool} $cut
     *
     * @return array{list<Box>|null, bool}
     */
    public function decoratedParts(Box $box, string $key, \Closure $cut): array
    {
        $this->decoratedParts ??= new \WeakMap();
        if (\array_key_exists($key, $known = $this->decoratedParts[$box] ?? [])) {
            return $known[$key];
        }
        $parts = $cut();
        // The cut can have cut the box with other inputs in the meantime
        $map = $this->decoratedParts ??= new \WeakMap();
        $map[$box] = [$key => $parts] + ($map[$box] ?? []);

        return $parts;
    }

    /**
     * The largest room of the first line at which a decorated inline box was cut again from the start of a line, as its
     * first word did not fit: with no more room, it would be too.
     *
     * @param string $inputs The width and the inherited style it was cut with
     */
    public function decoratedRecut(Box $box, string $inputs): float
    {
        return $this->decoratedRecuts[$box][$inputs] ?? -\INF;
    }

    /**
     * Remembers that a decorated inline box was cut again from the start of a line at that room of the first line.
     */
    public function recutDecorated(Box $box, string $inputs, float $room): void
    {
        $recuts = $this->decoratedRecuts ??= new \WeakMap();
        $known = $recuts[$box] ?? [];
        $known[$inputs] = max($room, $known[$inputs] ?? -\INF);
        $recuts[$box] = $known;
    }

    /**
     * How far a float moves down to the next column of the multi-column box being laid out, or null when it stays: a float
     * on a line goes below that line instead.
     */
    public function pushedFloat(Box $box): ?float
    {
        return null === $box->pseudoElement && $box->node instanceof \Dom\Element ? $this->pushedFloats[$box->node] ?? null : null;
    }

    /**
     * Pushes the float of an element down by that much more, to the next column of the multi-column box being laid out.
     */
    public function pushFloat(\Dom\Element $element, float $by): void
    {
        $pushed = $this->pushedFloats ??= new \WeakMap();
        $pushed[$element] = ($pushed[$element] ?? 0.0) + $by;
    }

    /**
     * Forgets the floats pushed to the next column, once the multi-column box that pushed them is laid out.
     *
     * @param iterable<\Dom\Element> $elements
     */
    public function releaseFloats(iterable $elements): void
    {
        foreach ($elements as $element) {
            unset($this->pushedFloats[$element]);
        }
    }

    /**
     * Whether a fragment is or holds an atomic inline, found once for the same reason.
     *
     * @param \Closure(): bool $find
     */
    public function holdsAtomic(Fragment $fragment, \Closure $find): bool
    {
        $this->atomicHolders ??= new \WeakMap();

        return $this->atomicHolders[$fragment] ??= $find();
    }

    /**
     * Whether the layout of a box ignores the height available to it where its container does not set its height: as
     * availableHeightFree(), and its own height is not a percentage of that height either.
     */
    public function heightFree(Box $box): bool
    {
        return !str_contains($box->style['height'] ?? '', '%') && !str_contains($box->style['block-size'] ?? '', '%') && $this->availableHeightFree($box);
    }

    /**
     * Whether the layout of a box at an automatic height ignores the height available to it: the percentages in it
     * either resolve against a box inside it or stay indefinite, so that its placements need no key for that height.
     */
    public function availableHeightFree(Box $box): bool
    {
        $availableHeightFree = $this->availableHeightFree ??= new \WeakMap();
        if (null !== $known = $availableHeightFree[$box] ?? null) {
            return $known;
        }
        $free = true;
        foreach ($box->style as $property => $value) {
            if ('height' !== $property && str_contains($value, '%') && preg_match('/^(?:(?:min-|max-)?(?:height|block-size)|top|bottom|inset(?:-block)?(?:-start|-end)?|flex-basis|grid-(?:template|auto)-rows|aspect-ratio)$/', $property)) {
                $free = false;
                break;
            }
        }
        // The percentage heights of the items of a grid resolve against their areas, inside it
        $parent = \in_array($box->display, ['block', 'flow-root', 'list-item', 'inline-block', 'flex', 'inline-flex', 'grid', 'inline-grid'], true) && 'horizontal-tb' === ($box->style['writing-mode'] ?? 'horizontal-tb');
        foreach ($free ? $box->children : [] as $child) {
            if (str_contains($child->style['height'] ?? '', '%') && (!$parent || Box::isAbsolutelyPositioned($child->style)) || !$this->availableHeightFree($child)) {
                $free = false;
                break;
            }
        }

        return $availableHeightFree[$box] = $free;
    }
}
