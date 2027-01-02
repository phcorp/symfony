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

use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Paint\Transform;

/**
 * Copies of fragments moved on the lines of inline boxes, built the first time something reads them.
 *
 * The lines of an inline box move what they hold, and the lines of each inline box around it move it again: copying a
 * subtree at each level would copy each fragment once per level around it. A copy that nothing read yet is moved again
 * by keeping the fragment it copies and the offsets, which building it adds one after the other, as copying it at each
 * level would: the coordinates are the same to the last bit.
 *
 * Each instance moves the copies of one layout pass, and gives them what the engine and its placements know of the
 * fragments they copy: the copies refer to it weakly, as its maps may hold them.
 *
 * @internal
 */
final class LineTranslation
{
    private static ?\ReflectionClass $class = null;
    private static ?\Closure $initializer = null;
    /**
     * The copies not built yet: the fragment each copies, the offsets it moves it by, how far they move it vertically
     * (see PlacementMemo::translated()) and the instance that moved it.
     *
     * @var \WeakMap<Fragment, array{Fragment, list<array{float, float}>, float, \WeakReference<self>}>|null
     */
    private static ?\WeakMap $pending = null;

    /** @var \WeakReference<self> */
    private \WeakReference $self;

    /**
     * @param \SplObjectStorage<Fragment, mixed> $positionedBoxes The maps whose entries the copies of fragments get, as LayoutEngine::translate() gives them
     * @param \WeakMap<Fragment, mixed>          $anchorSources
     * @param \WeakMap<Fragment, float>          $centeredOffsets
     */
    public function __construct(
        private readonly \SplObjectStorage $positionedBoxes,
        private readonly \WeakMap $anchorSources,
        private readonly \WeakMap $centeredOffsets,
        private readonly PlacementMemo $placements,
        private readonly LayoutBudget $budget,
    ) {
        $this->self = \WeakReference::create($this);
    }

    /**
     * Whether this instance writes to these maps.
     *
     * @param \SplObjectStorage<Fragment, mixed> $positionedBoxes
     * @param \WeakMap<Fragment, mixed>          $anchorSources
     * @param \WeakMap<Fragment, float>          $centeredOffsets
     */
    public function writesTo(\SplObjectStorage $positionedBoxes, \WeakMap $anchorSources, \WeakMap $centeredOffsets, PlacementMemo $placements, LayoutBudget $budget): bool
    {
        return $positionedBoxes === $this->positionedBoxes && $anchorSources === $this->anchorSources && $centeredOffsets === $this->centeredOffsets && $placements === $this->placements && $budget === $this->budget;
    }

    /**
     * Moves a fragment and its subtree as LayoutEngine::translate() does.
     */
    public function translate(Fragment $fragment, float $x, float $y): Fragment
    {
        // Counted with the copies that building the ones moved before made, so that nested cut boxes stop their layout
        if (--$this->budget->lineCopies < 0) {
            throw new LengthException('Moving the inline boxes of lines exceeds the copy limit.');
        }
        $reach = self::reach($y);
        if (!isset(self::$pending[$fragment]) && !$fragment->children) {
            return $this->copy($fragment, [[$x, $y]]);
        }

        return $this->defer($fragment, [[$x, $y]], $reach);
    }

    /**
     * The fragment that a copy not built yet moves, and how far it moves it vertically (see PlacementMemo::translated()),
     * or null for a fragment that is no such copy: what is known of it holds for the copy, which reading it would build.
     *
     * @return array{Fragment, float}|null
     */
    public static function source(Fragment $fragment): ?array
    {
        return null === ($entry = self::$pending[$fragment] ?? null) ? null : [$entry[0], $entry[2]];
    }

    /**
     * How far an offset moves a fragment vertically, as PlacementMemo::translated() takes it: infinite unless the sums
     * with it are exact.
     */
    public static function reach(float $y): float
    {
        return self::onGrid($y) ? abs($y) : \INF;
    }

    /**
     * Whether a coordinate and its sums with others like it are exact: multiples of 2^-16 below 2^36, of which sums stay
     * exact below 2^37, and no negative zero, which a sum with zero turns positive.
     */
    public static function onGrid(float $value): bool
    {
        $scaled = $value * 65536.0;

        return $scaled === floor($scaled) && abs($value) < 68719476736.0 && (0.0 !== $value || 0.0 < fdiv(1.0, $value));
    }

    /**
     * @param list<array{float, float}> $moves
     */
    private function defer(Fragment $fragment, array $moves, float $reach): Fragment
    {
        $pending = self::$pending ??= new \WeakMap();
        if (null !== $known = $pending[$fragment] ?? null) {
            [$source, $before, $beforeReach] = $known;
            $entry = [$source, [...$before, ...$moves], $beforeReach + $reach, $this->self];
        } else {
            $entry = [$fragment, $moves, $reach, $this->self];
        }
        // A static callable, and a weak reference to the instance, whose maps may hold the copy
        $copy = (self::$class ??= new \ReflectionClass(Fragment::class))->newLazyGhost(self::$initializer ??= self::build(...));
        $pending[$copy] = $entry;
        $this->copied($fragment, $copy);
        $this->placements->translated($fragment, $copy, $reach);

        return $copy;
    }

    /**
     * Copies a leaf, which finds again at once what the placements know of it.
     *
     * @param list<array{float, float}> $moves
     */
    private function copy(Fragment $fragment, array $moves): Fragment
    {
        $copy = self::moved($fragment, $moves, []);
        $this->copied($fragment, $copy);

        return $copy;
    }

    /**
     * Gives a copy the entries of the fragment it copies in the maps of the engine.
     */
    private function copied(Fragment $fragment, Fragment $copy): void
    {
        if (isset($this->positionedBoxes[$fragment])) {
            $this->positionedBoxes[$copy] = $this->positionedBoxes[$fragment];
        }
        if (isset($this->anchorSources[$fragment])) {
            $this->anchorSources[$copy] = $this->anchorSources[$fragment];
        }
        if (isset($this->centeredOffsets[$fragment])) {
            $this->centeredOffsets[$copy] = $this->centeredOffsets[$fragment];
        }
    }

    /**
     * Builds a copy, whose children are copies not built yet, but for leaves: as defer() and copy() make them, inline.
     *
     * The placements are given what they know of the copies that lines move, which the lines around them look for, not
     * of their children: a baseline that comes from a child holds for the copy without it.
     */
    private static function build(Fragment $copy): void
    {
        $pending = self::$pending ??= new \WeakMap();
        [$source, $moves, $reach, $reference] = $pending[$copy];
        unset($pending[$copy]);
        // Without the instance, the layout pass that moved the copy is over, and what it knew is read no more
        $translation = $reference->get();
        // A copy may be read after its layout, by painters, which nothing stops: the next copy that the layout moves checks
        // the budget instead
        if (null !== $translation) {
            $translation->budget->lineCopies -= \count($source->children);
        }
        $children = [];
        foreach ($source->children as $child) {
            if (null !== $known = $pending[$child] ?? null) {
                $children[] = $childCopy = self::$class->newLazyGhost(self::$initializer);
                $pending[$childCopy] = [$known[0], [...$known[1], ...$moves], $known[2] + $reach, $reference];
            } elseif ($child->children) {
                $children[] = $childCopy = self::$class->newLazyGhost(self::$initializer);
                $pending[$childCopy] = [$child, $moves, $reach, $reference];
            } else {
                $children[] = $childCopy = self::moved($child, $moves, []);
            }
            if (null === $translation) {
                continue;
            }
            if (isset($translation->positionedBoxes[$child])) {
                $translation->positionedBoxes[$childCopy] = $translation->positionedBoxes[$child];
            }
            if (isset($translation->anchorSources[$child])) {
                $translation->anchorSources[$childCopy] = $translation->anchorSources[$child];
            }
            if (isset($translation->centeredOffsets[$child])) {
                $translation->centeredOffsets[$childCopy] = $translation->centeredOffsets[$child];
            }
        }
        self::moved($source, $moves, $children, $copy);
    }

    /**
     * @param list<array{float, float}> $moves
     * @param list<Fragment>            $children
     */
    private static function moved(Fragment $fragment, array $moves, array $children, ?Fragment $into = null): Fragment
    {
        $bounds = $fragment->bounds;
        $x = $bounds->x;
        $y = $bounds->y;
        $transform = $fragment->transform;
        $scroll = $fragment->scroll;
        foreach ($moves as [$dx, $dy]) {
            $x += $dx;
            $y += $dy;
            if (null !== $transform) {
                $transform = Transform::moved($transform, $dx, $dy);
            }
            $scroll = $scroll?->moved($dx, $dy);
        }
        $arguments = [
            $fragment->node,
            new Rect($x, $y, $bounds->width, $bounds->height),
            $fragment->style,
            $fragment->text,
            $children,
            $fragment->image,
            $transform,
            $fragment->backgrounds,
            $fragment->run,
            $fragment->pseudoElement,
            $fragment->topLayer,
            $scroll,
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
        ];
        if (null === $into) {
            return new Fragment(...$arguments);
        }
        $into->__construct(...$arguments);

        return $into;
    }
}
