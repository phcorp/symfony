<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Session;

use Symfony\Component\HtmlRenderer\Layout\ScrollSnapGeometry;
use Symfony\Component\HtmlRenderer\RenderingResult;

/** @internal */
final class ScrollController
{
    /** @var \SplObjectStorage<\Dom\Element, array{float|string, float|string}> */
    private \SplObjectStorage $offsets;
    /** @var \SplObjectStorage<\Dom\Element, list<string>> */
    private \SplObjectStorage $directions;
    /** @var \WeakMap<\Dom\Element, array{from: array{float, float}, target: array{float, float}, start: float, revision: ?string, context: int}>|null */
    private ?\WeakMap $smooth = null;
    private ?RenderingResult $previous = null;
    private ?string $revision = null;
    private float $time = 0.0;
    private int $generation = 0;
    private bool $reduceMotion = false;
    /** @var list<array{\Dom\Element, array, float}> */
    private array $samples = [];

    public function __construct(private readonly Composition $composition)
    {
        $this->offsets = new \SplObjectStorage();
        $this->directions = new \SplObjectStorage();
    }

    public function beginFrame(?RenderingResult $previous, ?string $revision, float $time, int $generation, bool $reduceMotion): void
    {
        $this->previous = $previous;
        $this->revision = $revision;
        $this->time = $time;
        $this->generation = $generation;
        $this->reduceMotion = $reduceMotion;
        $this->samples = [];
    }

    public function contribute(\Dom\Element $element, array &$state): void
    {
        if (isset($this->offsets[$element])) {
            [$state['scroll-x'], $state['scroll-y']] = $this->offsets[$element];
            $state['scroll-direction'] = $this->directions[$element] ?? [];
        }
        if (null !== $this->previous && null !== $previousScroll = $this->previous->getScrollGeometry($element)) {
            $snapType = $this->previous->getComputedStyle($element)['scroll-snap-type'] ?? 'none';
            if ($previousScroll->maxX > $previousScroll->minX && ScrollSnapGeometry::mode($snapType, false)) {
                $state['scroll-snap-x'] = $previousScroll->offsetX;
            }
            if ($previousScroll->maxY > 0 && ScrollSnapGeometry::mode($snapType, true)) {
                $state['scroll-snap-y'] = $previousScroll->offsetY;
            }
        }
        if (null !== $motion = $this->smooth[$element] ?? null) {
            $progress = $this->progress($motion, $this->time, $this->generation, $this->reduceMotion, $this->revision);
            $state['scroll-x'] = \sprintf('%.17H', $motion['target'][0]);
            $state['scroll-y'] = \sprintf('%.17H', $motion['target'][1]);
            $state['scroll-from-x'] = $state['scroll-snap-x'] = \sprintf('%.17H', $motion['from'][0]);
            $state['scroll-from-y'] = $state['scroll-snap-y'] = \sprintf('%.17H', $motion['from'][1]);
            $state['scroll-progress'] = \sprintf('%.17H', $progress);
            $this->samples[] = [$element, $motion, $progress];
        }
    }

    /** @return list<array{\Dom\Element, array, float}> */
    public function takeSamples(): array
    {
        $samples = $this->samples;
        $this->samples = [];
        $this->previous = null;

        return $samples;
    }

    /** @param list<array{\Dom\Element, array, float}> $samples */
    public function endFrame(RenderingResult $result, array $samples): void
    {
        foreach ($this->offsets as $element) {
            $geometry = $result->getScrollGeometry($element);
            $used = null === $geometry ? [0.0, 0.0] : [$geometry->offsetX, $geometry->offsetY];
            $this->offsets[$element] = isset($this->smooth[$element]) || \is_string($this->offsets[$element][0]) ? array_map(static fn (float $value): string => \sprintf('%.17H', $value), $used) : $used;
        }
        foreach ($samples as [$element, $motion, $progress]) {
            if (($this->smooth[$element] ?? null) === $motion && ($progress >= 1.0 || null === $result->getScrollGeometry($element))) {
                $this->cancelSmooth($element);
            }
        }
    }

    public function motion(\Dom\Element $element): ?array
    {
        return $this->smooth[$element] ?? null;
    }

    /**
     * @param array{float, float} $offset
     * @param array{float, float} $previous
     */
    public function apply(\Dom\Element $element, array $offset, array $previous, ?array $motion, bool $smooth, float $time, ?string $revision, int $generation): void
    {
        $directions = $this->directions[$element] ?? [];
        if ($offset[0] !== $previous[0]) {
            $directions = array_values(array_diff($directions, ['left', 'right']));
            $directions[] = $offset[0] > $previous[0] ? 'right' : 'left';
        }
        if ($offset[1] !== $previous[1]) {
            $directions = array_values(array_diff($directions, ['top', 'bottom']));
            $directions[] = $offset[1] > $previous[1] ? 'bottom' : 'top';
        }
        $this->directions[$element] = $directions;
        if ($smooth) {
            $this->smooth ??= new \WeakMap();
            $this->smooth[$element] = ['from' => $previous, 'target' => $offset, 'start' => $time, 'revision' => $revision, 'context' => $generation];
            $this->offsets[$element] = $previous;
        } else {
            $precise = null !== $motion || \is_string(($this->offsets[$element] ?? [null])[0]);
            $this->cancelSmooth($element);
            $this->offsets[$element] = $precise ? array_map(static fn (float $value): string => \sprintf('%.17H', $value), $offset) : $offset;
        }
    }

    public function progress(array $motion, float $time, int $generation, bool $reduceMotion, ?string $revision = null): float
    {
        if ($motion['context'] !== $generation || null !== $revision && $motion['revision'] !== $revision || $reduceMotion) {
            return 1.0;
        }
        $progress = max(0.0, min(1.0, ($time - $motion['start']) / .15));

        return 1.0 - (1.0 - $progress) ** 2;
    }

    public function isScrolling(float $time, int $generation, bool $reduceMotion): bool
    {
        $scrolling = false;
        foreach ($this->smooth ?? [] as $element => $motion) {
            if (!$this->composition->containsElement($element)) {
                $this->cancelSmooth($element);
            } elseif ($this->progress($motion, $time, $generation, $reduceMotion) < 1.0) {
                $scrolling = true;
            }
        }

        return $scrolling;
    }

    public function cancelSmooth(\Dom\Element $element): bool
    {
        if (!isset($this->smooth[$element])) {
            return false;
        }
        unset($this->smooth[$element]);
        if (0 === \count($this->smooth)) {
            $this->smooth = null;
        }

        return true;
    }

    public function pruneDetached(): void
    {
        foreach ([$this->offsets, $this->directions] as $storage) {
            $detached = [];
            foreach ($storage as $element) {
                if (!$this->composition->containsElement($element)) {
                    $detached[] = $element;
                }
            }
            foreach ($detached as $element) {
                unset($storage[$element]);
            }
        }
    }
}
