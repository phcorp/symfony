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
 * Per-element principal dimensions and the actual scrolling viewport, measured when something reads them.
 *
 * The fragments of an element lie in those of its ancestors: those of one element are found walking no others, until
 * so many were read that walking every fragment once costs less.
 *
 * @internal
 */
final class ContainerMetrics
{
    private const WALKS = 16;

    /** @var \SplObjectStorage<\Dom\Element, array<string, mixed>|null> The entries of the elements walked, without whether they are current targets */
    private \SplObjectStorage $walked;
    /** @var \SplObjectStorage<\Dom\Element, array<string, mixed>|null> */
    private \SplObjectStorage $entries;
    /** @var \SplObjectStorage<\Dom\Element, ScrollGeometry> */
    private \SplObjectStorage $ports;
    /** @var \SplObjectStorage<\Dom\Element, \SplObjectStorage<\Dom\Element, true>> The targets of the scroll marker groups of the elements walked */
    private \SplObjectStorage $groups;
    /** @var \SplObjectStorage<\Dom\Element, true>|null The elements whose style places a scroll marker group */
    private ?\SplObjectStorage $owners = null;
    /** @var \SplObjectStorage<\Dom\Element, array<string, mixed>>|null The entries of every element, once all fragments were walked */
    private ?\SplObjectStorage $all = null;
    private int $walks = 0;

    /**
     * @param \SplObjectStorage<\Dom\Element, array<string, string>>   $styles
     * @param \SplObjectStorage<\Dom\Element, array<array-key, mixed>> $states
     */
    private function __construct(private readonly \SplObjectStorage $styles, private readonly Fragment $root, private readonly \SplObjectStorage $states)
    {
        $this->walked = new \SplObjectStorage();
        $this->entries = new \SplObjectStorage();
        $this->ports = new \SplObjectStorage();
        $this->groups = new \SplObjectStorage();
    }

    /**
     * @param \SplObjectStorage<\Dom\Element, array<string, string>>   $styles
     * @param \SplObjectStorage<\Dom\Element, array<array-key, mixed>> $states
     */
    public static function collect(\SplObjectStorage $styles, Fragment $root, \SplObjectStorage $states): ContainerMap
    {
        return new ContainerMap(new self($styles, $root, $states));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function entry(\Dom\Element $element): ?array
    {
        if (null === $this->all && $this->walks >= self::WALKS) {
            $this->all = $this->all();
        }
        if (null !== $this->all) {
            return $this->all[$element] ?? null;
        }
        if (!$this->entries->offsetExists($element)) {
            $entry = $this->walk($element);
            if (null !== $current = $this->current($element)) {
                $entry ??= ['style' => []];
                $entry['target-current'] = $current;
            }
            $this->entries[$element] = $entry;
        }

        return $this->entries[$element];
    }

    /**
     * One value of an element's entry: its style and whether it is a current target need no layout away from marker groups.
     */
    public function value(\Dom\Element $element, string $key): mixed
    {
        if ('style' === $key && $this->styles->offsetExists($element)) {
            return $this->styles[$element];
        }
        if ('target-current' === $key && !$this->grouped($element)) {
            return null;
        }

        return $this->entry($element)[$key] ?? null;
    }

    /**
     * @return \SplObjectStorage<\Dom\Element, array<string, mixed>>
     */
    public function all(): \SplObjectStorage
    {
        if (null !== $this->all) {
            return $this->all;
        }
        /** @var \SplObjectStorage<\Dom\Element, array<string, mixed>> $all */
        $all = new \SplObjectStorage();
        foreach ($this->styles as $element) {
            $all[$element] = ['style' => $this->styles[$element]];
        }
        [$entries, $groups, $ports, $snapped] = $this->fragments(null);
        $all->addAll($entries);
        foreach ($snapped as $target) {
            $entry = $all[$target] ?? ['style' => []];
            $entry['scroll']['snapped'] = $snapped[$target];
            $all[$target] = $entry;
        }
        $current = self::targets($groups, $ports, static fn (\Dom\Element $target): ?array => ($all[$target] ?? [])['bounds'] ?? null);
        foreach ($current as $target) {
            $entry = $all[$target] ?? ['style' => []];
            $entry['target-current'] = $current[$target];
            $all[$target] = $entry;
        }

        return $all;
    }

    /**
     * The entry of an element without whether it is a current target, walking the fragments that hold those of the
     * element and its ancestors, whose entries come with it.
     *
     * @return array<string, mixed>|null
     */
    private function walk(\Dom\Element $element): ?array
    {
        if (!$this->walked->offsetExists($element)) {
            ++$this->walks;
            [$entries, $groups, $ports, $snapped] = $this->fragments($element);
            for ($ancestor = $element; null !== $ancestor && !$this->walked->offsetExists($ancestor); $ancestor = $ancestor->parentElement) {
                $entry = $entries[$ancestor] ?? ($this->styles->offsetExists($ancestor) ? ['style' => $this->styles[$ancestor]] : null);
                if ($snapped->offsetExists($ancestor)) {
                    $entry ??= ['style' => []];
                    $entry['scroll']['snapped'] = $snapped[$ancestor];
                }
                $this->walked[$ancestor] = $entry;
                if ($ports->offsetExists($ancestor)) {
                    $this->ports[$ancestor] = $ports[$ancestor];
                }
                if ($groups->offsetExists($ancestor)) {
                    $this->groups[$ancestor] = $groups[$ancestor];
                }
            }
        }

        return $this->walked[$element];
    }

    /**
     * Whether an element is the current target of a scroll marker group, which only an element or its ancestors own.
     */
    private function current(\Dom\Element $element): ?bool
    {
        if (!$this->grouped($element)) {
            return null;
        }
        $this->walk($element);
        /** @var \SplObjectStorage<\Dom\Element, \SplObjectStorage<\Dom\Element, true>> $groups */
        $groups = new \SplObjectStorage();
        for ($owner = $element; null !== $owner; $owner = $owner->parentElement) {
            if ($this->groups->offsetExists($owner) && $this->groups[$owner]->offsetExists($element)) {
                $groups[$owner] = $this->groups[$owner];
            }
        }
        $targets = 0;
        foreach ($groups as $owner) {
            $targets += \count($groups[$owner]);
        }
        // A target walks to its own fragments: past the walks left, one walk of every fragment costs less
        if ($this->walks + $targets > self::WALKS) {
            $this->all = $this->all();

            return ($this->all[$element] ?? [])['target-current'] ?? null;
        }
        $current = self::targets($groups, $this->ports, fn (\Dom\Element $target): ?array => $this->walk($target)['bounds'] ?? null);

        return $current[$element] ?? null;
    }

    private function grouped(\Dom\Element $element): bool
    {
        if (null === $this->owners) {
            $this->owners = new \SplObjectStorage();
            foreach ($this->styles as $owner) {
                if (\in_array($this->styles[$owner]['scroll-marker-group'] ?? 'none', ['before', 'after'], true)) {
                    $this->owners[$owner] = true;
                }
            }
        }
        for ($owner = $this->owners->count() ? $element : null; null !== $owner; $owner = $owner->parentElement) {
            if ($this->owners->offsetExists($owner)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Walks the fragments, with an element those alone that may hold its own or its ancestors'.
     *
     * @return array{\SplObjectStorage<\Dom\Element, array<string, mixed>>, \SplObjectStorage<\Dom\Element, \SplObjectStorage<\Dom\Element, true>>, \SplObjectStorage<\Dom\Element, ScrollGeometry>, \SplObjectStorage<\Dom\Element, list<string>>}
     */
    private function fragments(?\Dom\Element $element): array
    {
        $styles = $this->styles;
        $states = $this->states;
        /** @var \SplObjectStorage<\Dom\Element, array<string, mixed>> $entries */
        $entries = new \SplObjectStorage();
        /** @var \SplObjectStorage<\Dom\Element, \SplObjectStorage<\Dom\Element, true>> $groups */
        $groups = new \SplObjectStorage();
        /** @var \SplObjectStorage<\Dom\Element, ScrollGeometry> $ports */
        $ports = new \SplObjectStorage();
        /** @var \SplObjectStorage<\Dom\Element, list<string>> $snapped */
        $snapped = new \SplObjectStorage();
        // The copies that scrolling leaves unread stay unbuilt: their metrics are those of the fragments they move, moved
        LazyTranslation::walk($this->root, static function (Fragment $fragment, array $moves) use ($element, $styles, $states, $entries, $groups, $ports, $snapped): bool {
            $node = $fragment->node;
            if (null !== $element && null !== $node && !$node->contains($element)) {
                return false;
            }
            if (!$node instanceof \Dom\Element || null !== $fragment->pseudoElement) {
                if ($node instanceof \Dom\Element && 'scroll-marker-group' === $fragment->pseudoElement) {
                    /** @var \SplObjectStorage<\Dom\Element, true> $targets */
                    $targets = new \SplObjectStorage();
                    LazyTranslation::walk($fragment, static function (Fragment $marker) use ($targets): bool {
                        if ($marker->node instanceof \Dom\Element && 'scroll-marker' === $marker->pseudoElement) {
                            $targets[$marker->node] = true;
                        }

                        return true;
                    });
                    $groups[$node] = $targets;
                }

                return true;
            }
            $scroll = null === $fragment->scroll ? null : LazyTranslation::shiftScroll($fragment->scroll, $moves);
            if (!$entries->offsetExists($node)) {
                $bounds = LazyTranslation::shift($fragment->bounds, $moves);
                $content = Fragment::contentBox($fragment->style, $scroll->port ?? Fragment::paddingBox($fragment->style, $bounds));
                $entry = ['style' => $styles[$node] ?? []];
                $entry['bounds'] = [$bounds->x, $bounds->y, $bounds->width, $bounds->height];
                $entry['width'] = $content->width;
                $entry['height'] = $content->height;
                // Transitions to and from keywords alone read it
                if (isset($fragment->style['transition']) || isset($fragment->style['transition-duration'])) {
                    $allowKeywords = 'allow-keywords' === ($fragment->style['interpolate-size'] ?? '');
                    if ($allowKeywords && isset($fragment->style['-renderer-intrinsic-height'])) {
                        $intrinsic = (float) $fragment->style['-renderer-intrinsic-height'];
                    } else {
                        $intrinsic = 0.0;
                        foreach (LazyTranslation::children($fragment, $moves) as [$child, $childMoves]) {
                            if (!Box::isAbsolutelyPositioned($child->style)) {
                                $childBounds = LazyTranslation::shift($child->bounds, $childMoves);
                                $intrinsic = max($intrinsic, $childBounds->y + $childBounds->height - $content->y);
                            }
                        }
                    }
                    if ($allowKeywords && 'border-box' === ($fragment->style['box-sizing'] ?? '')) {
                        $intrinsic += $bounds->height - $content->height;
                    }
                    $entry['intrinsic-height'] = $intrinsic;
                }
                $entry['scroll'] = self::scrollState($node, $fragment->style, $scroll, $states);
                $entries[$node] = $entry;
            } elseif (null !== $scroll) {
                $entry = $entries[$node];
                $entry['scroll'] = self::scrollState($node, $fragment->style, $scroll, $states);
                $entries[$node] = $entry;
            }
            if (null !== $scroll) {
                $ports[$node] = $scroll;
                foreach ($scroll->snapped as $axis => $targets) {
                    foreach ($targets as $target) {
                        $axes = $snapped[$target] ?? [];
                        $axes[] = $axis;
                        $snapped[$target] = array_values(array_unique($axes));
                    }
                }
            }

            return true;
        });

        return [$entries, $groups, $ports, $snapped];
    }

    /**
     * Whether each target of the scroll marker groups is the current one.
     *
     * @param \SplObjectStorage<\Dom\Element, \SplObjectStorage<\Dom\Element, true>> $groups
     * @param \SplObjectStorage<\Dom\Element, ScrollGeometry>                        $ports
     * @param \Closure(\Dom\Element): ?array                                         $bounds
     *
     * @return \SplObjectStorage<\Dom\Element, bool>
     */
    private static function targets(\SplObjectStorage $groups, \SplObjectStorage $ports, \Closure $bounds): \SplObjectStorage
    {
        /** @var \SplObjectStorage<\Dom\Element, bool> $current */
        $current = new \SplObjectStorage();
        foreach ($groups as $owner) {
            if (!$ports->offsetExists($owner)) {
                continue;
            }
            $scroll = $ports[$owner];
            $horizontal = $scroll->maxX > $scroll->minX;
            $starts = $targets = [];
            foreach ($groups[$owner] as $target) {
                $targets[] = $target;
                $box = $bounds($target);
                $starts[] = null === $box ? null : ($horizontal ? $box[0] - $scroll->port->x + $scroll->offsetX - $scroll->minX : $box[1] - $scroll->port->y + $scroll->offsetY);
            }
            $index = ScrollMarkerGeometry::current($starts, $horizontal ? $scroll->offsetX - $scroll->minX : $scroll->offsetY, $horizontal ? $scroll->port->width + $scroll->maxX - $scroll->minX : $scroll->port->height + $scroll->maxY, $horizontal ? $scroll->port->width : $scroll->port->height);
            foreach ($targets as $position => $target) {
                $current[$target] = $position === $index;
            }
        }

        return $current;
    }

    /**
     * @param array<string, string>                                    $style
     * @param \SplObjectStorage<\Dom\Element, array<array-key, mixed>> $states
     */
    private static function scrollState(\Dom\Element $element, array $style, ?ScrollGeometry $scroll, \SplObjectStorage $states): array
    {
        $scrollState = ['scrollable' => [], 'scrolled' => ($states[$element] ?? [])['scroll-direction'] ?? []];
        if (isset($style['-renderer-stuck'])) {
            $scrollState['stuck'] = explode(' ', $style['-renderer-stuck']);
        }
        if (null !== $scroll) {
            $scrollState += [
                'port-x' => $scroll->port->x,
                'port-y' => $scroll->port->y,
                'client-width' => $scroll->port->width,
                'client-height' => $scroll->port->height,
                'content-width' => $scroll->port->width + $scroll->maxX - $scroll->minX,
                'content-height' => $scroll->port->height + $scroll->maxY,
                'offset-x' => $scroll->offsetX - $scroll->minX,
                'start-offset-x' => $scroll->rightToLeft
                    ? $scroll->maxX - $scroll->offsetX
                    : $scroll->offsetX - $scroll->minX,
                'offset-y' => $scroll->offsetY,
            ];
            foreach (['left' => $scroll->offsetX > $scroll->minX, 'right' => $scroll->offsetX < $scroll->maxX, 'top' => $scroll->offsetY > 0, 'bottom' => $scroll->offsetY < $scroll->maxY] as $side => $available) {
                if ($available) {
                    $scrollState['scrollable'][] = $side;
                }
            }
        }

        return $scrollState;
    }

    public static function fingerprint(ContainerMap $containers): string
    {
        $containers->complete();
        $values = [];
        foreach ($containers as $element) {
            $values[] = [spl_object_id($element), self::values($containers->getInfo())];
        }

        return hash('xxh128', serialize($values));
    }

    /**
     * The value with its floats and strings told apart exactly, -0.0 from 0.0 and '1' from 1.
     */
    public static function values(mixed $value): mixed
    {
        if (\is_float($value)) {
            return 'f'.pack('E', $value);
        }
        if (\is_string($value)) {
            return 's'.$value;
        }
        if (\is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::values($item);
            }
        }

        return $value;
    }
}
