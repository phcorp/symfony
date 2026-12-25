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
 * The metrics of a laid-out frame, which remember the elements a frame looked up in them.
 *
 * @internal
 *
 * @extends \SplObjectStorage<\Dom\Element, array<string, mixed>>
 */
final class ContainerMap extends \SplObjectStorage
{
    /** @var array<int, array{object, array<string, array<string, true>|true>|true}> What was looked up: whole entries, or some of their values or parts of values */
    private array $read = [];
    /** @var array<string, array<int, \Dom\Element|false>> The nearest element each test accepted, from every element passed */
    private array $nearest = [];
    private int $nearestEntries = 0;

    /**
     * @param ContainerMetrics|null $metrics What gives the entries when something reads them, instead of those stored
     */
    public function __construct(private ?ContainerMetrics $metrics = null)
    {
    }

    public function offsetExists(mixed $object): bool
    {
        $this->read[spl_object_id($object)] = [$object, true];

        return null !== $this->entry($object);
    }

    public function offsetGet(mixed $object): mixed
    {
        $this->read[spl_object_id($object)] = [$object, true];

        return $this->entry($object) ?? parent::offsetGet($object);
    }

    /**
     * One value of an element's entry, or one part of that value, null when it has none: what a frame reads of every
     * element, which a container query changing the rest of its entry must not make it read again.
     */
    public function value(\Dom\Element $element, string $key, ?string $part = null): mixed
    {
        $id = spl_object_id($element);
        $keys = $this->read[$id][1] ?? [];
        if (true !== $keys && true !== ($keys[$key] ?? null)) {
            $keys[$key] = null === $part ? true : [$part => true] + ($keys[$key] ?? []);
            $this->read[$id] = [$element, $keys];
        }
        $value = $this->valueOf($element, $key);

        return null === $part ? $value : ($value[$part] ?? null);
    }

    /**
     * The nearest of an element and the elements around it that a test of the values of their entries accepts. The map
     * remembers the answer under the key of the test for every element passed, which the next walks through them take:
     * they would read the same values again, which the map already counts as looked up. It keeps at most four answers per
     * element it looked up: many tests through deep trees then walk again rather than take memory for each test and each
     * element.
     *
     * @param \Closure(\Dom\Element): bool $accepts
     */
    public function nearest(?\Dom\Element $element, string $key, \Closure $accepts): ?\Dom\Element
    {
        $passed = [];
        $found = null;
        for (; null !== $element; $element = $element->parentElement) {
            $id = spl_object_id($element);
            if (isset($this->nearest[$key][$id])) {
                $found = $this->nearest[$key][$id] ?: null;
                break;
            }
            $passed[] = $id;
            if ($accepts($element)) {
                $found = $element;
                break;
            }
        }
        if (($this->nearestEntries += \count($passed)) <= 4 * \count($this->read)) {
            foreach ($passed as $id) {
                $this->nearest[$key][$id] = $found ?? false;
            }
        }

        return $found;
    }

    /**
     * Whether the metrics a later layout gave hold what this frame looked up: drawn with them, it would come out the same.
     */
    public function readsTheSameIn(self $next): bool
    {
        foreach ($this->read as [$object, $keys]) {
            if (true === $keys) {
                if (ContainerMetrics::values($this->entry($object)) !== ContainerMetrics::values($next->entry($object))) {
                    return false;
                }
                continue;
            }
            foreach ($keys as $key => $parts) {
                $before = $this->valueOf($object, $key);
                $after = $next->valueOf($object, $key);
                foreach (true === $parts ? [null] : array_keys($parts) as $part) {
                    $old = null === $part ? $before : $before[$part] ?? null;
                    $new = null === $part ? $after : $after[$part] ?? null;
                    if ((null !== $old || null !== $new) && ContainerMetrics::values($old) !== ContainerMetrics::values($new)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * Stores the entries of every element, to go through them.
     */
    public function complete(): void
    {
        if (null !== $this->metrics) {
            $this->addAll($this->metrics->all());
            $this->metrics = null;
        }
    }

    /**
     * Counts what a frame looked up in another map as looked up in this one, for a frame that takes what that one gave
     * because this one holds it the same.
     */
    public function addReadsOf(self $map): void
    {
        if (!$this->read) {
            $this->read = $map->read;

            return;
        }
        foreach ($map->read as $id => [$object, $keys]) {
            $own = $this->read[$id][1] ?? [];
            if (true !== $own && true !== $keys) {
                foreach ($keys as $key => $parts) {
                    $own[$key] = true === $parts || true === ($own[$key] ?? null) ? true : $parts + ($own[$key] ?? []);
                }
            }
            $this->read[$id] = [$object, true === $keys ? true : $own];
        }
    }

    private function entry(object $object): mixed
    {
        if (null !== $this->metrics) {
            return $object instanceof \Dom\Element ? $this->metrics->entry($object) : null;
        }

        return parent::offsetExists($object) ? parent::offsetGet($object) : null;
    }

    private function valueOf(\Dom\Element $element, string $key): mixed
    {
        return null !== $this->metrics ? $this->metrics->value($element, $key) : ($this->entry($element)[$key] ?? null);
    }
}
