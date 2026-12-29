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

use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Html\ComposedTree;

/** @internal */
final class EventDispatcher
{
    /** @var array<string, array<int, array{?\Dom\Element, \Closure}>> */
    private array $listeners = [];
    private int $sequence = 0;

    public function __construct(private readonly Composition $composition, private readonly ComposedTree $tree)
    {
    }

    public function on(string $type, \Closure $listener, ?\Dom\Element $element = null): \Closure
    {
        if (null !== $element && !$this->composition->ownsSourceNode($element)) {
            throw new InvalidArgumentException('The listener target must belong to this document.');
        }
        $id = ++$this->sequence;
        $this->listeners[$type][$id] = [$element, $listener];

        return function () use ($type, $id): void {
            unset($this->listeners[$type][$id]);
            if (!($this->listeners[$type] ?? [])) {
                unset($this->listeners[$type]);
            }
        };
    }

    public function dispatch(DocumentEvent $event): void
    {
        $this->dispatchFrom($event, false);
    }

    public function dispatchSource(DocumentEvent $event): void
    {
        $this->dispatchFrom($event, true);
    }

    /** @return list<\Dom\Element|null>|null */
    public function path(\Dom\Element $target, bool $source): ?array
    {
        if (null !== $this->composition->view()) {
            $this->composition->refreshDocument();
        }
        if (!($source ? $this->composition->ownsSourceNode($target) : $this->composition->containsElement($target))) {
            return null;
        }
        $view = $this->composition->view();
        $path = [];
        for ($element = $target; null !== $element; $element = $source && null !== $view && !isset($view['parents'][$element]) ? $element->parentElement : $this->tree->parent($element)) {
            $path[] = $element;
        }
        $path[] = null;

        return $path;
    }

    /** @param list<\Dom\Element|null> $path */
    public function dispatchOnPath(DocumentEvent $event, array $path): void
    {
        foreach ($path as $element) {
            foreach ($this->listeners[$event->type] ?? [] as [$target, $listener]) {
                if ($target === $element) {
                    $listener($event);
                }
            }
            if ($event->isPropagationStopped()) {
                break;
            }
        }
    }

    /**
     * @param array<int, array{\Dom\Element, int}> $controlEventTargets
     */
    public function prune(array $controlEventTargets): void
    {
        foreach ($this->listeners as $type => $listeners) {
            foreach ($listeners as $id => [$element]) {
                if (null === $element || $this->composition->ownsSourceNode($element)) {
                    continue;
                }
                foreach ($controlEventTargets as [$target]) {
                    if ($element->contains($target)) {
                        continue 2;
                    }
                }
                unset($this->listeners[$type][$id]);
            }
        }
    }

    private function dispatchFrom(DocumentEvent $event, bool $source): void
    {
        $path = $this->path($event->target, $source);
        if (null === $path) {
            throw new InvalidArgumentException('The event target must belong to this document.');
        }
        $this->dispatchOnPath($event, $path);
    }
}
