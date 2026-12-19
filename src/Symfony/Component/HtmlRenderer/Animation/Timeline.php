<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Animation;

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;

/**
 * Retains document animation state while the embedding runtime advances time.
 *
 * @internal
 */
final class Timeline
{
    private \WeakMap $elements;
    /** The elements whose state can make a frame pending: the others are skipped by the document-wide queries */
    private \WeakMap $lively;
    private ?\SplObjectStorage $activeElements = null;

    /**
     * @param (\Closure(array): array<Animation>)|null               $definitions
     * @param (\Closure(string, string, float, string): string)|null $between
     * @param (\Closure(string, string): string)|null                $add
     * @param (\Closure(string, string): bool)|null                  $interpolable
     * @param (\Closure(array, float): float)|null                   $ease
     * @param (\Closure(float): float)|null                          $progress
     */
    public function __construct(
        private readonly ?\Closure $definitions = null,
        private readonly ?\Closure $between = null,
        private readonly ?\Closure $add = null,
        private readonly ?\Closure $interpolable = null,
        private readonly ?\Closure $ease = null,
        private readonly ?\Closure $progress = null,
    ) {
        $this->elements = new \WeakMap();
        $this->lively = new \WeakMap();
    }

    /** An explicit active-document snapshot also permits hosted native fragment elements. */
    public function setActiveElements(?\SplObjectStorage $elements): void
    {
        if ($this->activeElements === $elements) {
            return;
        }
        $this->activeElements = $elements;
        foreach ($this->elements as $element => $running) {
            if (!$this->isActive($element)) {
                $this->store($element, null);
            }
        }
    }

    public function __clone()
    {
        $this->elements = clone $this->elements;
        $this->lively = clone $this->lively;
    }

    public function adopt(self $trial): void
    {
        $this->elements = clone $trial->elements;
        $this->lively = clone $trial->lively;
        $this->activeElements = $trial->activeElements;
    }

    /** Whether another timeline holds the same states for the same elements. */
    public function hasTheStateOf(self $other): bool
    {
        if ($this->activeElements !== $other->activeElements || \count($this->elements) !== \count($other->elements)) {
            return false;
        }
        foreach ($this->elements as $element => $state) {
            if (($other->elements[$element] ?? null) !== $state) {
                return false;
            }
        }

        return true;
    }

    /** Whether no element runs animations or transitions, or follows the scroll or the layout: the time changes nothing. */
    public function isSettled(): bool
    {
        return 0 === \count($this->lively);
    }

    public function apply(\Dom\Element $element, array $values, array $keyframes, float $time, array $importantProperties = [], array $startingValues = [], ?\Closure $scrollProgress = null, ?\Closure $transitionEnds = null, string $role = ''): array
    {
        if (!is_finite($time) || $time < 0) {
            throw new InvalidArgumentException('Animation time must be finite and nonnegative.');
        }
        if (!$this->isActive($element)) {
            $this->store($element, null);

            return $values;
        }
        if ('none' === ($values['display'] ?? 'inline')) {
            $this->forget($element, '' === $role ? null : $role);

            return $values;
        }
        $owner = $this->elements[$element] ?? [];
        $previous = '' === $role ? (isset($owner['targets']) ? $owner : null) : ($owner['roles'][$role] ?? null);
        if (null === $previous && $startingValues) {
            $previous = ['targets' => $startingValues, 'current' => $startingValues, 'transitions' => [], 'animations' => []];
        }
        $targets = $values;
        $transition = Transition::fromDeclarations($values);
        $transitions = $previous['transitions'] ?? [];
        $current = $previous['current'] ?? [];
        $layout = false;
        foreach ($transitions as $property => $running) {
            if (null === $transition?->of($property)) {
                unset($transitions[$property]);
                continue;
            }
            $current[$property] = $this->transitionValue($running, $time, $property);
        }
        if (null !== $previous && null !== $transition) {
            foreach (array_keys($values + $previous['targets']) as $property) {
                if (str_starts_with($property, 'animation') || str_starts_with($property, 'transition') || str_starts_with($property, '--html-')) {
                    continue;
                }
                $value = $values[$property] ?? self::initialTransitionValue($property);
                $before = $previous['targets'][$property] ?? self::initialTransitionValue($property);
                if (null === $value || null === $before || $before === $value) {
                    continue;
                }
                $timing = $transition->of($property);
                $from = $current[$property] ?? $before;
                $end = $value;
                $intrinsic = null !== $timing && \in_array($property, ['height', 'min-height', 'max-height', 'block-size', 'min-block-size', 'max-block-size'], true) && ('allow-keywords' === ($values['interpolate-size'] ?? '') && (SizeInterpolation::intrinsic($from) || SizeInterpolation::intrinsic($end)) || null !== SizeInterpolation::calculation($from) || null !== SizeInterpolation::calculation($end));
                if ($intrinsic) {
                    $layout = true;
                    if (null !== $transitionEnds) {
                        [$from, $end] = $transitionEnds($property, $from, $end, $values);
                    }
                }
                if (null === $timing || !$timing[3] && !(null !== $this->interpolable ? ($this->interpolable)($from, $end) : Interpolation::isInterpolable($from, $end, $property)) || \count($transitions) >= 256 && !isset($transitions[$property])) {
                    unset($transitions[$property]);
                    continue;
                }
                $factor = 1.0;
                $reversingStart = $from;
                $running = $transitions[$property] ?? null;
                if (null !== $running && ($running['reversing-start'] ?? $running['from']) === $end) {
                    $progress = max(0.0, min(1.0, ($time - $running['start'] - $running['delay']) / $running['duration']));
                    $eased = $progress > 0.0 && $progress < 1.0 ? ($this->ease ?? Easing::evaluate(...))($running['timing'], $progress) : $progress;
                    $oldFactor = $running['reversing-factor'] ?? 1.0;
                    $factor = min(1.0, abs($eased * $oldFactor + (1.0 - $oldFactor)));
                    $reversingStart = $running['to'];
                }
                $duration = $timing[0] * $factor;
                if (0.0 === $duration) {
                    unset($transitions[$property]);
                    continue;
                }
                $transitions[$property] = ['from' => $from, 'to' => $end, 'start' => $time, 'duration' => $duration, 'delay' => $timing[1] < 0 ? $timing[1] * $factor : $timing[1], 'timing' => $timing[2], 'layout' => $intrinsic, 'reversing-start' => $reversingStart, 'reversing-factor' => $factor];
            }
        }
        $animations = [];
        $applied = [];
        $scrollDriven = false;
        foreach (($this->definitions ?? Animation::listFromDeclarations(...))($values) as $name => $definition) {
            if (!isset($keyframes[$definition->name])) {
                continue;
            }
            $running = $previous['animations'][$name] ?? null;
            if (null === $running || !self::sameDefinition($running['definition'], $definition)) {
                $running = ['definition' => $definition, 'elapsed' => 0.0, 'time' => $time];
            } else {
                if (!$running['definition']->paused) {
                    $running['elapsed'] += max(0.0, $time - $running['time']);
                }
                $running['definition'] = $definition;
                $running['time'] = $time;
            }
            if ($definition->isScrollDriven()) {
                $scrollDriven = true;
                $fraction = null !== $scrollProgress ? $scrollProgress($definition) : null;
                $progress = null !== $fraction && is_finite($fraction) ? $definition->progressAt($fraction) : null;
            } else {
                $progress = $definition->progress($running['elapsed']);
            }
            if (null !== $progress) {
                $animated = $definition->valuesAt($keyframes[$definition->name], null !== $this->progress ? ($this->progress)($progress) : $progress, $values, $this->between ?? Interpolation::between(...), $this->add ?? Interpolation::add(...));
                foreach ($animated as $property => $value) {
                    if (!\in_array($property, $importantProperties, true)) {
                        $values[$property] = $value;
                        $applied[$property] = true;
                    }
                }
            }
            $animations[$name] = $running;
        }
        foreach ($transitions as $property => $running) {
            if ($time >= $running['start'] + $running['delay'] + $running['duration']) {
                unset($transitions[$property]);
                continue;
            }
            $values[$property] = $this->transitionValue($running, $time, $property);
            $applied[$property] = true;
        }
        $state = ['targets' => $targets, 'current' => $values, 'transitions' => $transitions, 'animations' => $animations, 'applied' => array_keys($applied), 'scroll' => $scrollDriven, 'layout' => $layout || array_any($transitions, static fn (array $running): bool => $running['layout'] ?? false)];

        if ('' === $role) {
            if (isset($owner['roles'])) {
                $state['roles'] = $owner['roles'];
            }
            $this->store($element, $state);
        } else {
            $owner['roles'][$role] = $state;
            $this->store($element, $owner);
        }

        return $values;
    }

    /** @return list<string> */
    public function getAppliedProperties(\Dom\Element $element, string $role = ''): array
    {
        $state = $this->elements[$element] ?? [];

        return $this->isActive($element) ? ('' === $role ? ($state['applied'] ?? []) : ($state['roles'][$role]['applied'] ?? [])) : [];
    }

    public function getState(\Dom\Element $element): ?array
    {
        return $this->elements[$element] ?? null;
    }

    /** Gives an element the settled state that another element with the same style got. */
    public function adoptState(\Dom\Element $element, ?array $state): void
    {
        $this->store($element, $state);
    }

    /** Tells whether the element runs animations or transitions, or follows the scroll or the layout. */
    public function isLively(\Dom\Element $element): bool
    {
        return isset($this->lively[$element]);
    }

    public function hasLayoutTransitions(): bool
    {
        foreach ($this->lively as $element => $state) {
            if ($this->isActive($element) && (($state['layout'] ?? false) || array_any($state['roles'] ?? [], static fn (array $role): bool => $role['layout'] ?? false))) {
                return true;
            }
        }

        return false;
    }

    public function hasScrollAnimation(\Dom\Element $element, string $role = ''): bool
    {
        $state = $this->elements[$element] ?? [];

        return $this->isActive($element) && ('' === $role ? ($state['scroll'] ?? false) : ($state['roles'][$role]['scroll'] ?? false));
    }

    public function hasScrollAnimations(): bool
    {
        foreach ($this->lively as $element => $state) {
            if ($this->isActive($element) && (($state['scroll'] ?? false) || array_any($state['roles'] ?? [], static fn (array $role): bool => $role['scroll'] ?? false))) {
                return true;
            }
        }

        return false;
    }

    public function forget(\Dom\Element $element, ?string $role = null): void
    {
        if (null === $role) {
            $this->store($element, null);

            return;
        }
        $state = $this->elements[$element] ?? [];
        unset($state['roles'][$role]);
        if (empty($state['roles'])) {
            unset($state['roles']);
        }
        $this->store($element, $state ?: null);
    }

    public function retainPseudoElements(\Dom\Element $element, array $roles): void
    {
        $wanted = array_fill_keys($roles, true);
        foreach (($this->elements[$element] ?? [])['roles'] ?? [] as $role => $_) {
            if (!isset($wanted[$role])) {
                $this->forget($element, $role);
            }
        }
    }

    public function hasPendingFrames(float $time): bool
    {
        foreach ($this->lively as $element => $state) {
            if (!$this->isActive($element)) {
                $this->store($element, null);
                continue;
            }
            if (self::statePending($state, $time)) {
                return true;
            }
            foreach ($state['roles'] ?? [] as $role) {
                if (self::statePending($role, $time)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isActive(\Dom\Element $element): bool
    {
        return null === $this->activeElements ? $element->isConnected : isset($this->activeElements[$element]);
    }

    private function store(\Dom\Element $element, ?array $state): void
    {
        if (null === $state) {
            unset($this->elements[$element], $this->lively[$element]);

            return;
        }
        $this->elements[$element] = $state;
        if (self::lively($state) || array_any($state['roles'] ?? [], self::lively(...))) {
            $this->lively[$element] = $state;
        } else {
            unset($this->lively[$element]);
        }
    }

    private static function lively(array $state): bool
    {
        return ($state['transitions'] ?? []) || ($state['animations'] ?? []) || ($state['scroll'] ?? false) || ($state['layout'] ?? false);
    }

    private static function statePending(array $state, float $time): bool
    {
        foreach ($state['transitions'] ?? [] as $transition) {
            if ($time < $transition['start'] + $transition['delay'] + $transition['duration']) {
                return true;
            }
        }
        foreach ($state['animations'] ?? [] as $running) {
            $definition = $running['definition'];
            if (!$definition->paused && !$definition->isScrollDriven() && $definition->isRunning($running['elapsed'] + max(0.0, $time - $running['time']))) {
                return true;
            }
        }

        return false;
    }

    private function transitionValue(array $transition, float $time, string $property): string
    {
        $progress = ($time - $transition['start'] - $transition['delay']) / $transition['duration'];
        if ($progress <= 0) {
            return $transition['from'];
        }
        if ($progress >= 1) {
            return $transition['to'];
        }

        return ($this->between ?? Interpolation::between(...))($transition['from'], $transition['to'], ($this->ease ?? Easing::evaluate(...))($transition['timing'], $progress), $property);
    }

    private static function sameDefinition(Animation $before, Animation $after): bool
    {
        $a = get_object_vars($before);
        $b = get_object_vars($after);
        unset($a['paused'], $b['paused']);

        return $a === $b;
    }

    private static function initialTransitionValue(string $property): ?string
    {
        return match ($property) {
            'background-color' => 'transparent',
            'opacity' => '1',
            default => null,
        };
    }
}
