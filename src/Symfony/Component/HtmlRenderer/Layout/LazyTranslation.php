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

use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Paint\Transform;

/**
 * Copies of fragments moved by an offset, built the first time something reads them.
 *
 * Scrolling moves every fragment of a scroll container, though a frame reads only those in view: a copy left unread costs
 * nothing, and what it copies stays known so that painters can tell where its subtree lies without building it.
 *
 * @internal
 */
final class LazyTranslation
{
    private static ?\ReflectionClass $class = null;
    private static ?\Closure $initializer = null;
    private static ?\Closure $translator = null;
    /** @var \WeakMap<Fragment, array{Fragment, float, float}>|null */
    private static ?\WeakMap $sources = null;
    /**
     * The callables that move the children of the copies not built yet, when they are not the default one.
     *
     * @var \WeakMap<Fragment, \Closure(Fragment, float, float, bool): Fragment>|null
     */
    private static ?\WeakMap $translators = null;
    /** @var \WeakMap<Fragment, true>|null The copies not built yet whose children are in a fixed containing block */
    private static ?\WeakMap $childrenFixed = null;

    /**
     * Moves a fragment and its subtree by a scroll offset, leaving out top layers and, unless the subtree is in a fixed
     * containing block, fixed boxes.
     */
    public static function translate(Fragment $fragment, float $x, float $y, bool $localFixed = false): Fragment
    {
        if (!self::moves($fragment, $localFixed)) {
            return $fragment;
        }

        // A static callable: a copy that held an object holding the copy could only be freed by the garbage collector
        return self::create($fragment, $x, $y, $localFixed, self::$translator ??= self::translate(...));
    }

    public static function moves(Fragment $fragment, bool $localFixed): bool
    {
        return null === $fragment->topLayer && ($localFixed || 'fixed' !== ($fragment->style['position'] ?? 'static'));
    }

    /**
     * @param bool                                             $localFixed Whether the source is in a fixed containing block
     * @param \Closure(Fragment, float, float, bool): Fragment $translate  Moves a child of the source and its subtree
     */
    public static function create(Fragment $source, float $x, float $y, bool $localFixed, \Closure $translate): Fragment
    {
        $copy = (self::$class ??= new \ReflectionClass(Fragment::class))->newLazyGhost(self::$initializer ??= self::initialize(...));
        self::$sources ??= new \WeakMap();
        self::$sources[$copy] = [$source, $x, $y];
        if ($translate !== self::$translator) {
            self::$translators ??= new \WeakMap();
            self::$translators[$copy] = $translate;
        }
        if ($source->children && ($localFixed || Containment::fixed($source->style))) {
            self::$childrenFixed ??= new \WeakMap();
            self::$childrenFixed[$copy] = true;
        }

        return $copy;
    }

    public static function build(Fragment $copy): void
    {
        self::$class?->initializeLazyObject($copy);
    }

    /**
     * Tells whether something read a fragment: one that is no copy of this class always is, or is built when read.
     */
    public static function isBuilt(Fragment $fragment): bool
    {
        return !isset(self::$sources[$fragment]) || !self::$class?->isUninitializedLazyObject($fragment);
    }

    /**
     * Returns the fragment that is no copy which a copy moves, and by how much, or null for a fragment that copies none.
     *
     * A copy of a copy, as when the layout of a frame comes from that of the last one, moves the fragment that the last
     * copy moves by both offsets: reading that fragment builds no copy.
     *
     * @return array{Fragment, float, float}|null
     */
    public static function of(Fragment $fragment): ?array
    {
        if (null === $entry = self::$sources[$fragment] ?? null) {
            return null;
        }
        [$source, $x, $y] = $entry;
        while (null !== $next = self::$sources[$source] ?? null) {
            [$source, $nextX, $nextY] = $next;
            $x += $nextX;
            $y += $nextY;
        }

        return [$source, $x, $y];
    }

    /**
     * Returns the sum of the largest offsets of each copy between a fragment and the one that is no copy it moves: the
     * coordinates of a copy of a copy add them one after the other, with rounding bounded by these operands.
     */
    public static function offsetReach(Fragment $fragment): float
    {
        $reach = 0.0;
        while (null !== $entry = self::$sources[$fragment] ?? null) {
            [$fragment, $x, $y] = $entry;
            $reach += max(abs($x), abs($y));
        }

        return $reach;
    }

    /**
     * Returns the fragment that is no copy which a fragment moves, or the fragment itself.
     */
    public static function origin(Fragment $fragment): Fragment
    {
        return self::of($fragment)[0] ?? $fragment;
    }

    /**
     * Walks a subtree in document order and passes each fragment with a node, its pseudo-element and its bounds, as reading
     * the subtree would give them, without building its copies: those of a copy come from the fragment it moves.
     *
     * @param \Closure(\Dom\Node, ?string, Rect): mixed $visit   True ends the walk
     * @param (\Closure(Fragment): bool)|null           $descend Whether to walk the children of a fragment, all of them without it
     *
     * @return Rect|null The bounds the walk ended on
     */
    public static function walkBounds(Fragment $root, \Closure $visit, ?\Closure $descend = null): ?Rect
    {
        $found = null;
        self::walk($root, static function (Fragment $fragment, array $moves) use ($visit, $descend, &$found): ?bool {
            if (null !== $fragment->node) {
                $bounds = self::shift($fragment->bounds, $moves);
                if (true === $visit($fragment->node, $fragment->pseudoElement, $bounds)) {
                    $found = $bounds;

                    return null;
                }
            }

            return null === $descend || $descend($fragment);
        });

        return $found;
    }

    /**
     * Walks a subtree in document order without building its copies: each fragment comes as the one a copy moves, with
     * the moves that copies of it make, the innermost first, as shift() and children() take them.
     *
     * @param \Closure(Fragment, list<array{float, float, bool}>, ?Fragment): ?bool $visit Whether to walk the children, null to end the walk; it also gets the parent
     */
    public static function walk(Fragment $root, \Closure $visit): void
    {
        $stack = [[...self::resolve($root), null]];
        while ($stack) {
            [$fragment, $moves, $parent] = array_pop($stack);
            $descend = $visit($fragment, $moves, $parent);
            if (null === $descend) {
                return;
            }
            if ($descend) {
                foreach (array_reverse(self::children($fragment, $moves)) as [$child, $childMoves]) {
                    $stack[] = [$child, $childMoves, $fragment];
                }
            }
        }
    }

    /**
     * The children of a fragment that copies move, with the moves of each.
     *
     * @param list<array{float, float, bool}> $moves
     *
     * @return list<array{Fragment, list<array{float, float, bool}>}>
     */
    public static function children(Fragment $fragment, array $moves): array
    {
        $children = [];
        foreach ($fragment->children as $child) {
            [$child, $inner] = self::resolve($child);
            // Each copy moves a child as translate() does, unless the child stays where it is; whether the children are
            // in a fixed containing block is as in create()
            foreach ($moves as [$x, $y, $childrenFixed]) {
                if (self::moves($child, $childrenFixed)) {
                    $inner[] = [$x, $y, $child->children && ($childrenFixed || Containment::fixed($child->style))];
                }
            }
            $children[] = [$child, $inner];
        }

        return $children;
    }

    /**
     * A rectangle moved as copies move it, one offset after the other.
     *
     * @param list<array{float, float, bool}> $moves
     */
    public static function shift(Rect $rect, array $moves): Rect
    {
        foreach ($moves as [$x, $y]) {
            $rect = new Rect($rect->x + $x, $rect->y + $y, $rect->width, $rect->height);
        }

        return $rect;
    }

    /**
     * Scroll geometry moved as copies move it.
     *
     * @param list<array{float, float, bool}> $moves
     */
    public static function shiftScroll(ScrollGeometry $scroll, array $moves): ScrollGeometry
    {
        foreach ($moves as [$x, $y]) {
            $scroll = $scroll->moved($x, $y);
        }

        return $scroll;
    }

    private static function resolve(Fragment $fragment): array
    {
        // Another lazy fragment, such as a LineTranslation copy, is built when read
        if (!self::$class?->isUninitializedLazyObject($fragment) || !isset(self::$sources[$fragment])) {
            return [$fragment, []];
        }
        // A copy whose children another callable moves is built, so that its subtree is what reading it gives
        if (isset(self::$translators[$fragment])) {
            self::build($fragment);

            return [$fragment, []];
        }
        [$source, $x, $y] = self::$sources[$fragment];

        return [$source, [[$x, $y, isset(self::$childrenFixed[$fragment])]]];
    }

    private static function initialize(Fragment $copy): void
    {
        [$fragment, $x, $y] = self::$sources[$copy];
        $translate = self::$translators[$copy] ?? (self::$translator ??= self::translate(...));
        $childrenFixed = isset(self::$childrenFixed[$copy]);
        // A built copy no longer needs the engine that moves its children
        unset(self::$translators[$copy], self::$childrenFixed[$copy]);
        $children = [];
        foreach ($fragment->children as $child) {
            $children[] = $translate($child, $x, $y, $childrenFixed);
        }
        $bounds = $fragment->bounds;
        $copy->__construct(
            $fragment->node,
            new Rect($bounds->x + $x, $bounds->y + $y, $bounds->width, $bounds->height),
            $fragment->style,
            $fragment->text,
            $children,
            $fragment->image,
            null === $fragment->transform ? null : Transform::moved($fragment->transform, $x, $y),
            $fragment->backgrounds,
            $fragment->run,
            $fragment->pseudoElement,
            $fragment->topLayer,
            $fragment->scroll?->moved($x, $y),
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
    }
}
