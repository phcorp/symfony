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

/** @internal */
final class TopLayer
{
    /** @var list<\Dom\Element> */
    private array $layers = [];
    /** @var \SplObjectStorage<\Dom\Element, bool> */
    private \SplObjectStorage $closeWatchers;
    /** @var \SplObjectStorage<\Dom\Element, ?\Dom\Element> */
    private \SplObjectStorage $modalFocus;
    /** @var \SplObjectStorage<\Dom\Element, \Dom\Element> */
    private \SplObjectStorage $invokers;
    /** @var \SplObjectStorage<\Dom\Element, ?\Dom\Element> */
    private \SplObjectStorage $interestShown;
    /** @var \SplObjectStorage<\Dom\Element, \Dom\Element> */
    private \SplObjectStorage $interestActive;
    /** @var \SplObjectStorage<\Dom\Element, string> */
    private \SplObjectStorage $returnValues;
    /** @var \SplObjectStorage<\Dom\Element, true> */
    private \SplObjectStorage $transitions;

    public function __construct(private readonly Composition $composition)
    {
        $this->closeWatchers = new \SplObjectStorage();
        $this->modalFocus = new \SplObjectStorage();
        $this->invokers = new \SplObjectStorage();
        $this->interestShown = new \SplObjectStorage();
        $this->interestActive = new \SplObjectStorage();
        $this->returnValues = new \SplObjectStorage();
        $this->transitions = new \SplObjectStorage();
    }

    /** @return list<\Dom\Element> */
    public function all(): array
    {
        return $this->layers;
    }

    public function has(\Dom\Element $element): bool
    {
        return \in_array($element, $this->layers, true);
    }

    public function index(\Dom\Element $element): int|false
    {
        return array_search($element, $this->layers, true);
    }

    public function push(\Dom\Element $element): void
    {
        $this->layers[] = $element;
    }

    public function remove(\Dom\Element $element): void
    {
        unset($this->closeWatchers[$element], $this->invokers[$element]);
        $this->layers = array_values(array_filter($this->layers, static fn (\Dom\Element $layer): bool => $layer !== $element));
    }

    public function isModal(\Dom\Element $element): bool
    {
        return isset($this->modalFocus[$element]);
    }

    public function markModal(\Dom\Element $dialog, ?\Dom\Element $previousFocus): void
    {
        $this->modalFocus[$dialog] = $previousFocus;
    }

    public function forgetModal(\Dom\Element $dialog): ?\Dom\Element
    {
        $previous = $this->modalFocus[$dialog] ?? null;
        unset($this->modalFocus[$dialog]);

        return $previous;
    }

    public function activeModal(): ?\Dom\Element
    {
        foreach (array_reverse($this->layers) as $layer) {
            if (isset($this->modalFocus[$layer]) && $this->composition->containsElement($layer) && $layer->hasAttribute('open')) {
                return $layer;
            }
        }

        return null;
    }

    public function pruneModalFocus(): void
    {
        foreach ($this->modalFocus as $dialog) {
            $previous = $this->modalFocus[$dialog];
            if (null !== $previous && (!$this->composition->containsElement($previous))) {
                $this->modalFocus[$dialog] = null;
            }
        }
    }

    public static function popoverMode(\Dom\Element $element): string
    {
        $mode = strtolower($element->getAttribute('popover') ?? 'auto');

        return \in_array($mode, ['manual', 'hint'], true) ? $mode : 'auto';
    }

    public function returnValue(\Dom\Element $dialog): string
    {
        return $this->returnValues[$dialog] ?? '';
    }

    public function setReturnValue(\Dom\Element $dialog, string $returnValue): void
    {
        $this->returnValues[$dialog] = $returnValue;
    }

    public function beginTransition(\Dom\Element $element): bool
    {
        if (isset($this->transitions[$element])) {
            return false;
        }
        $this->transitions[$element] = true;

        return true;
    }

    public function endTransition(\Dom\Element $element): void
    {
        unset($this->transitions[$element]);
    }

    public function setInvoker(\Dom\Element $popover, \Dom\Element $invoker): void
    {
        $this->invokers[$popover] = $invoker;
    }

    public function invoker(\Dom\Element $popover): ?\Dom\Element
    {
        return $this->invokers[$popover] ?? null;
    }

    public function forgetInvoker(\Dom\Element $popover): void
    {
        unset($this->invokers[$popover]);
    }

    public function interestAnchor(\Dom\Element $popover): ?\Dom\Element
    {
        return $this->interestShown[$popover] ?? null;
    }

    public function hasInterestAnchor(\Dom\Element $popover): bool
    {
        return isset($this->interestShown[$popover]);
    }

    public function interestTarget(\Dom\Element $invoker): ?\Dom\Element
    {
        return $this->interestActive[$invoker] ?? null;
    }

    public function showInterest(\Dom\Element $popover, \Dom\Element $invoker): void
    {
        $this->interestShown[$popover] = $invoker;
    }

    public function setInterestTargets(\SplObjectStorage $active): void
    {
        $this->interestActive = $active;
    }

    /** @return list<\Dom\Element> */
    public function interestPopovers(): array
    {
        return iterator_to_array($this->interestShown, false);
    }

    public function keepInterest(\SplObjectStorage $kept): void
    {
        $this->interestShown = $kept;
    }

    public function watchOpenDialog(\Dom\Element $dialog): void
    {
        if (!isset($this->closeWatchers[$dialog])) {
            $this->closeWatchers[$dialog] = true;
        }
    }

    public function rememberOpenDialogs(): void
    {
        foreach ($this->composition->elements('dialog[open]') as $dialog) {
            $this->watchOpenDialog($dialog);
        }
    }

    public function registerCloseWatcher(\Dom\Element $element, bool $isDialog): void
    {
        $this->rememberOpenDialogs();
        unset($this->closeWatchers[$element]);
        $this->closeWatchers[$element] = $isDialog;
    }

    public function forgetCloseWatcher(\Dom\Element $element): void
    {
        unset($this->closeWatchers[$element]);
    }

    public function pruneCloseWatchers(): void
    {
        $stale = [];
        foreach ($this->closeWatchers as $element) {
            if (!$this->composition->containsElement($element) || true === $this->closeWatchers[$element] && !$element->hasAttribute('open')) {
                $stale[] = $element;
            }
        }
        foreach ($stale as $element) {
            unset($this->closeWatchers[$element]);
        }
    }

    /** @return list<array{\Dom\Element, bool}> */
    public function closeWatchersFromTop(): array
    {
        $watchers = [];
        foreach (array_reverse(iterator_to_array($this->closeWatchers, false)) as $element) {
            $watchers[] = [$element, $this->closeWatchers[$element]];
        }

        return $watchers;
    }

    public function topmostDialog(): ?\Dom\Element
    {
        foreach (array_reverse(iterator_to_array($this->closeWatchers, false)) as $element) {
            if (true === $this->closeWatchers[$element]) {
                return $element;
            }
        }

        return null;
    }

    public function pruneDetached(): void
    {
        foreach ([$this->returnValues, $this->interestShown, $this->interestActive, $this->invokers] as $storage) {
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
