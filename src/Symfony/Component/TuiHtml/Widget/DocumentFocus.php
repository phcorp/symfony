<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Widget;

use Symfony\Component\HtmlRenderer\RenderSession;
use Symfony\Component\TuiHtml\Content\NativeContentRegistry;

/**
 * @internal
 */
final class DocumentFocus
{
    private ?\Dom\Element $lastFocused = null;
    private array $lastEmbeddedFocus = [];

    public function __construct(
        private readonly RenderSession $session,
        private readonly ?NativeContentRegistry $nativeContent,
    ) {
    }

    public function remember(): void
    {
        $this->lastFocused = $this->session->getFocusedElement();
        $this->rememberEmbedded();
    }

    public function focusDocument(bool $focused, bool $restoreRemembered): void
    {
        if (!$focused || null !== $this->session->getFocusedElement()) {
            return;
        }
        if (!$restoreRemembered) {
            $this->session->focusNext();

            return;
        }
        try {
            if (null !== $this->lastFocused && $this->session->containsElement($this->lastFocused)) {
                $this->session->focus($this->lastFocused, true);
                $this->restoreEmbedded();
            } else {
                $this->session->focusNext();
            }
        } catch (\InvalidArgumentException) {
            $this->session->focusNext();
        }
    }

    public function synchronizeNative(bool $focused): void
    {
        if (null === $this->nativeContent) {
            return;
        }
        $owner = $this->session->getFocusedSession();
        $element = $owner->getFocusedElement();
        if ($this->nativeContent->synchronizeFocus($focused && null !== $element && $owner->containsElement($element) ? $element : null)) {
            $this->session->invalidate();
        }
    }

    private function rememberEmbedded(): void
    {
        $this->lastEmbeddedFocus = [];
        $owner = $this->session;
        for ($depth = 0; $depth < 3; ++$depth) {
            $host = $owner->getFocusedElement();
            if (null === $host || 'iframe' !== $host->localName) {
                break;
            }
            $child = $owner->getEmbeddedSession($host);
            $target = $child?->getFocusedElement();
            if (null === $target) {
                break;
            }
            $this->lastEmbeddedFocus[] = [\WeakReference::create($owner), \WeakReference::create($host), \WeakReference::create($child), \WeakReference::create($target)];
            $owner = $child;
        }
    }

    private function restoreEmbedded(): void
    {
        $owner = $this->session;
        foreach ($this->lastEmbeddedFocus as [$savedOwner, $savedHost, $savedChild, $savedTarget]) {
            $host = $savedHost->get();
            $child = $savedChild->get();
            $target = $savedTarget->get();
            if (
                $savedOwner->get() !== $owner
                || !$host instanceof \Dom\Element
                || !$child instanceof RenderSession
                || !$target instanceof \Dom\Element
                || !$owner->containsElement($host)
                || $host->ownerDocument !== $owner->getDocument()
                || $host !== $owner->getFocusedElement()
                || $child !== $owner->getEmbeddedSession($host)
                || !$child->containsElement($target)
                || $target->ownerDocument !== $child->getDocument()
            ) {
                break;
            }
            try {
                $child->focus($target, true);
            } catch (\InvalidArgumentException) {
                break;
            }
            if ($child->getFocusedElement() !== $target) {
                break;
            }
            $owner = $child;
        }
        $this->lastEmbeddedFocus = [];
        $active = $this->session->getFocusedSession();
        if ($active !== $this->session && null === $active->getFocusedElement()) {
            $active->focusNext();
        }
    }
}
