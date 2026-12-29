<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer;

use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Css\ComputedValues;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\Event\WheelEvent;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Form\ControlState;
use Symfony\Component\HtmlRenderer\Form\NumberStepper;
use Symfony\Component\HtmlRenderer\Form\NumericControl;
use Symfony\Component\HtmlRenderer\Form\SelectOptions;
use Symfony\Component\HtmlRenderer\Form\Submission;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Html\ComposedTree;
use Symfony\Component\HtmlRenderer\Html\EmbeddedDocument;
use Symfony\Component\HtmlRenderer\Html\Namespaces;
use Symfony\Component\HtmlRenderer\Html\ReadingFlow;
use Symfony\Component\HtmlRenderer\Html\SelectMarkup;
use Symfony\Component\HtmlRenderer\Html\TreeScope;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LazyTranslation;
use Symfony\Component\HtmlRenderer\Layout\ScrollbarGeometry;
use Symfony\Component\HtmlRenderer\Layout\ScrollGeometry;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\Transform;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Session\Composition;
use Symfony\Component\HtmlRenderer\Session\ContextVariants;
use Symfony\Component\HtmlRenderer\Session\EmbeddedLink;
use Symfony\Component\HtmlRenderer\Session\EventDispatcher;
use Symfony\Component\HtmlRenderer\Session\FormState;
use Symfony\Component\HtmlRenderer\Session\Navigation;
use Symfony\Component\HtmlRenderer\Session\PickerController;
use Symfony\Component\HtmlRenderer\Session\ScrollController;
use Symfony\Component\HtmlRenderer\Session\TopLayer;
use Symfony\Component\HtmlRenderer\Text\TextSelection;

/**
 * @experimental
 */
final class RenderSession
{
    private const FOCUS_CANDIDATES = 'input, textarea, select, button, a[href], area[href], [tabindex], summary, details, iframe';

    private bool $timeOnlyDirty = false;
    private int $invalidationGeneration = 0;
    private bool $notifyingInvalidation = false;
    /** Null means no pointer-down gesture is active. */
    private ?bool $pointerDownConsumed = null;
    /** @var array<int, array{\Dom\Element, ?string, bool, \Dom\Node}> */
    private array $detailsState = [];
    /** @var array<int, array{\Dom\Element, string, string, string}> */
    private array $liveRegions = [];
    private bool $liveRegionsPending = false;
    private bool $notifyingLiveRegions = false;
    private bool $updatingInterest = false;
    private int $listenerSequence = 0;
    private array $invalidationListeners = [];
    /** @var array<int, \Closure(self): void> */
    private array $frameListeners = [];
    private bool $preparingFrame = false;
    private readonly int $maxTextBytes;
    private Timeline $timeline;
    private ResourceCollection $resources;
    /** @var \SplObjectStorage<\Dom\Element, array{source: string, attributes: array{string, string}, session: self, context-generation: int, reservation: object, unsubscribe: \Closure, result?: RenderingResult}> */
    private \SplObjectStorage $embedded;
    private EmbeddedLink $link;
    private ?\Dom\Element $embeddedPointer = null;
    private ?array $pressedScrollControl = null;
    /** @var array{element: \Dom\Element, vertical: bool, grab: float, track: Rect, matrix: ?array}|null The scrollbar thumb being dragged, and where it was grabbed past its start */
    private ?array $scrollbarDrag = null;
    private ?StyleResolver $resolver = null;
    private ?RenderingFrame $frame = null;
    private bool $retainFirstFrame = true;
    private int $contextGeneration = 0;
    private float $time = 0.0;
    private ?\WeakMap $marquees = null;
    /** @var \WeakMap<Fragment, bool>|null */
    private static ?\WeakMap $marqueeHolders = null;
    private ?RenderingResult $result = null;
    private ?string $revision = null;
    private bool $initialScrollApplied = false;
    private bool $autofocusProcessed = false;
    private ?\Dom\Element $focused = null;
    private ?\Dom\Element $hovered = null;
    private ?\Dom\Element $pressed = null;
    /** @var array{float, float}|null */
    private ?array $activationPoint = null;
    /** @var array{float, float}|null */
    private ?array $submitterPoint = null;
    /** @var array{\Dom\Element, int}|null */
    private ?array $keyboardPress = null;
    private bool $releasingKey = false;
    private ?\Dom\Element $selectionTarget = null;
    private int $selectionAnchor = 0;
    private ?\Dom\Element $rangeTarget = null;
    private string $rangeStartValue = '';
    private \SplObjectStorage $states;
    private \SplObjectStorage $userAgentStyles;

    private ?Hyphenation\CachedHyphenator $cachedHyphenator = null;
    private ?RenderingContext $hyphenationContext = null;
    private readonly ComposedTree $tree;
    private readonly Composition $composition;
    private readonly TopLayer $topLayer;
    private readonly ScrollController $scrolling;
    private readonly FormState $form;
    // Created on first use: a page that nothing interacts with never loads them
    private ?EventDispatcher $events = null;
    private ?Navigation $navigation = null;
    private ?PickerController $picker = null;

    /**
     * @internal Use HtmlRenderer::createSession()
     */
    public function __construct(private readonly \Dom\HTMLDocument $document, private RenderingContext $context, private readonly int $maxBytes = 4194304, ?int $maxTextBytes = null, ?SelectMarkup $selectMarkup = null)
    {
        $this->maxTextBytes = $maxTextBytes ?? $maxBytes;
        if ($maxBytes <= 0 || $this->maxTextBytes <= 0) {
            throw new InvalidArgumentException('Document and text size limits must be positive.');
        }
        $this->states = new \SplObjectStorage();
        $this->userAgentStyles = new \SplObjectStorage();
        $this->timeline = new Timeline();
        $this->resources = new ResourceCollection($context->resourceLoader);
        $this->embedded = new \SplObjectStorage();
        $this->link = EmbeddedLink::root($maxBytes);
        $this->tree = new ComposedTree();
        // Through a weak reference: the composition the session holds would otherwise hold the session, which then outlives
        // its last use until cycles are collected, with all it renders
        $session = \WeakReference::create($this);
        $this->composition = new Composition($document, $this->tree, static fn (\Dom\Document $document) => $session->get()?->resources->releaseDocument($document), $this->maxTextBytes, $selectMarkup);
        $this->topLayer = new TopLayer($this->composition);
        $this->scrolling = new ScrollController($this->composition);
        $this->form = new FormState($document, $this->composition, $this->maxTextBytes);
        if (null !== $document->querySelector('input[type="radio" i]')) {
            $this->serializedDocument();
            $this->form->normalizeRadios();
        }
    }

    public function getDocument(): \Dom\HTMLDocument
    {
        return $this->document;
    }

    public function getContext(): RenderingContext
    {
        return $this->context;
    }

    public function setContext(RenderingContext $context): void
    {
        ++$this->contextGeneration;
        $this->frame = null;
        if ($this->context->hyphenator !== $context->hyphenator) {
            $this->cachedHyphenator = null;
        }
        $this->hyphenationContext = null;
        if ($this->context->resourceLoader !== $context->resourceLoader) {
            $this->resources = new ResourceCollection($context->resourceLoader);
        }
        if (ContextVariants::styleInputsDiffer($this->context, $context)) {
            $this->resolver = null;
        }
        $this->context = $context;
        $this->invalidate();
    }

    public function advance(float $seconds): void
    {
        if (!is_finite($seconds) || $seconds < 0 || !is_finite($this->time + $seconds)) {
            throw new InvalidArgumentException('Elapsed time must be finite and non-negative.');
        }
        if ($seconds > 0) {
            $this->time += $seconds;
            foreach ($this->embedded as $frame) {
                $this->embedded[$frame]['session']->advance($seconds);
            }
            $this->invalidateResult(true);
        }
    }

    public function onInvalidation(\Closure $listener): \Closure
    {
        $id = ++$this->listenerSequence;
        $this->invalidationListeners[$id] = $listener;

        return function () use ($id): void { unset($this->invalidationListeners[$id]); };
    }

    /**
     * Calls the listener before each new frame the session computes, once it has taken in the changes of the document,
     * so a host can derive element states and user agent styles from the document only when they may change.
     *
     * The listener receives the session. It may call setState() and setUserAgentStyle(), but must not change the
     * document nor render it.
     *
     * @param \Closure(self): void $listener
     *
     * @return \Closure(): void Removes the listener
     */
    public function onBeforeFrame(\Closure $listener): \Closure
    {
        $id = ++$this->listenerSequence;
        $this->frameListeners[$id] = $listener;

        return function () use ($id): void { unset($this->frameListeners[$id]); };
    }

    public function invalidate(): void
    {
        $this->invalidateResult(false);
    }

    /**
     * Renders a session that is not rendered again: its first frame keeps no work for later frames.
     *
     * @internal
     */
    public function renderOnce(): RenderingResult
    {
        $this->retainFirstFrame = false;
        $this->frame = null;

        return $this->render();
    }

    public function render(): RenderingResult
    {
        if (null !== $this->link->owner && null !== $this->link->host) {
            $this->link->owner->refreshEmbeddedContext($this->link->host, $this);
        }
        $this->pruneLayers();
        $this->pruneCaptures();
        $this->updateInterest();
        $serialized = $this->serializedDocument();
        $this->refreshEmbeddedSessions(\strlen($serialized));
        $revision = $this->composition->refresh($this->composition->sourceRevision($serialized))['revision'];
        if ($revision !== $this->revision) {
            $this->form->normalizeRadios();
            [$this->detailsState, $normalized] = Html\Details::normalize($this->composition->sourceRoots(), $this->detailsState);
            if ($normalized) {
                $serialized = $this->document->saveHtml();
                $revision = $this->composition->refresh($this->composition->sourceRevision($serialized))['revision'];
            }
        }

        if ($this->navigation?->pruneTextTargets()) {
            $this->invalidate();
        }
        $result = $this->result;
        if ($revision !== $this->revision || null === $result) {
            if ($this->frameListeners && !$this->preparingFrame) {
                $this->preparingFrame = true;
                try {
                    foreach ($this->frameListeners as $listener) {
                        $listener($this);
                    }
                } finally {
                    $this->preparingFrame = false;
                }
            }
            if (null !== $root = $this->document->documentElement) {
                Html\IdAttributes::mark($root);
            }
            $this->pruneDetachedState();
            $this->getFocusedElement();
            $this->form->beginFrame();
            $navigation = $this->navigation?->beginFrame() ? $this->navigation : null;
            $this->scrolling->beginFrame($this->result, $revision, $this->time, $this->contextGeneration, $this->reducedMotion());
            $states = $this->elementStates($navigation);
            $this->form->endFrame();
            $scrollSamples = $this->scrolling->takeSamples();
            $generation = $this->invalidationGeneration;
            $this->result =
                $result = ($this->frame ??= new RenderingFrame(true, $this->retainFirstFrame))->compute(
                    $this->document,
                    $this->layoutContext(),
                    $states,
                    $this->timeline,
                    $this->time,
                    $this->resources,
                    $this->resolver ??= RenderingFrame::styleResolver($this->context, $this->resources),
                    $this->renderEmbedded(...),
                    $this->composition->view(),
                    null === $this->link->owner ? $this->timeOnlyDirty : null,
                    $revision,
                );
            $this->refreshMarquees($result);
            $this->timeOnlyDirty = false;
            $this->liveRegionsPending = true;
            $this->scrolling->endFrame($result, $scrollSamples);
            $this->revision = $generation === $this->invalidationGeneration ? $revision : null;
            if (null === $this->revision) {
                $this->notifyInvalidation();
            }
        }

        if (null === $this->link->owner && !$this->autofocusProcessed && $this->processInitialFocus($result)) {
            return $this->render();
        }

        if (!$this->initialScrollApplied) {
            $this->initialScrollApplied = true;
            foreach ($this->composition->elements('*') as $element) {
                if ('nearest' === ($result->getComputedStyle($element)['scroll-initial-target'] ?? 'none') && $result->hasBounds($element)) {
                    $this->scrollIntoView($element);

                    return $this->render();
                }
            }
        }

        if ($this->liveRegionsPending && !$this->notifyingLiveRegions) {
            $this->notifyLiveRegions($result, $serialized);
        }

        return $result;
    }

    private function pruneCaptures(): void
    {
        foreach (['hovered', 'pressed', 'selectionTarget', 'rangeTarget'] as $capture) {
            if (null !== $this->$capture && (!$this->containsElement($this->$capture))) {
                $this->$capture = null;
            }
        }
        if (null !== $this->keyboardPress && !$this->containsElement($this->keyboardPress[0])) {
            $this->keyboardPress = null;
        }
    }

    /** Charges the document size to the shared budget, then renders the embedded documents, dropping those over budget. */
    private function refreshEmbeddedSessions(int $bytes): void
    {
        if (0 === $this->link->depth) {
            $this->link->budget->setRootBytes($bytes);
        } elseif (null !== $this->link->reservation && !$this->link->budget->resize($this->link->reservation, $bytes)) {
            throw new LengthException('The embedded documents exceed the aggregate document size limit.');
        }
        $this->pruneEmbedded();
        foreach ($this->embedded as $frame) {
            $entry = $this->embedded[$frame];
            if (!$this->link->budget->allows($entry['reservation'])) {
                $this->forgetEmbedded($frame);
                $this->invalidate();

                continue;
            }
            if (!$this->refreshEmbeddedContext($frame, $entry['session'])) {
                continue;
            }
            if (($entry['result'] ?? null) !== $entry['session']->render()) {
                $this->invalidate();
            }
        }
    }

    private function pruneDetachedState(): void
    {
        $this->form->pruneDetached();
        $this->picker?->pruneDetached();
        $this->composition->pruneDetached($this->states);
        $this->composition->pruneDetached($this->userAgentStyles);
        $this->topLayer->pruneDetached();
        $this->scrolling->pruneDetached();
        $this->events?->prune($this->form->controlEventTargets());
    }

    /**
     * The interaction states the cascade matches against, like focus, hover, open layers or form values.
     *
     * @return list<array{\Dom\Element, array}>
     */
    private function elementStates(?Navigation $navigation): array
    {
        $states = [];
        foreach ($this->composition->elements('*') as $element) {
            if ('dialog' === $element->localName && $element->hasAttribute('open')) {
                $this->topLayer->watchOpenDialog($element);
            }
            $state = array_keys($this->states[$element] ?? []);
            if ('marquee' === $element->localName && Namespaces::HTML === $element->namespaceURI) {
                $this->marquees ??= new \WeakMap();
                $motion = $this->marquees[$element] ?? ['start' => $this->time, 'running' => false];
                $this->marquees[$element] = $motion;
                $state['marquee-time'] = \sprintf('%.17H', $this->time - $motion['start']);
            }
            $navigation?->contributeText($element, $state);

            if (null !== $invoker = $this->topLayer->invoker($element)) {
                if ($this->containsElement($invoker) && TreeScope::root($invoker) === TreeScope::root($element)) {
                    $state['anchor'] = $invoker;
                } else {
                    $this->topLayer->forgetInvoker($element);
                }
            }
            if ($this->topLayer->hasInterestAnchor($element)) {
                $state['anchor'] = $this->topLayer->interestAnchor($element);
            }
            if (false !== $layer = $this->topLayer->index($element)) {
                if (!$this->picker()->contributeLayer($element, $layer, $state)) {
                    $state['top-layer'] = $layer;
                    $state[] = $this->topLayer->isModal($element) ? 'modal' : 'popover-open';
                }
            }
            $navigation?->contributeLink($element, $state);
            if ($element === $this->focused) {
                $state[] = 'focus';
                $type = strtolower($element->getAttribute('type') ?? 'text');
                if (ControlState::isTextControl($element, $type)) {
                    [$anchor, $caret] = $this->form->editor($element)->getSelection();
                    $state['selection'] = new TextSelection($anchor, $caret);
                    if (null !== $completion = $this->picker()->activeCompletion($element)) {
                        $state['completion'] = $completion;
                    }
                }
            }
            if (null !== $this->pressed && ($element === $this->pressed || !self::isHtmlArea($this->pressed) && $this->tree->contains($element, $this->pressed)) || $element === ($this->keyboardPress[0] ?? null)) {
                $state[] = 'active';
            }
            if ($element === $this->hovered) {
                $state[] = 'hover';
            }
            if (isset($this->userAgentStyles[$element])) {
                $state['user-agent-styles'] = $this->userAgentStyles[$element];
            }
            $this->form->contribute($element, $state);
            $this->picker?->contributeOption($element, $this->focused, $state);
            $this->form->contributeChecked($element, $state);
            $this->scrolling->contribute($element, $state);
            $this->form->contributeRadioGroup($element, $state);
            if ($state) {
                $states[] = [$element, $state];
            }
        }

        return $states;
    }

    /**
     * Inspects the current composition without computing styles or layout.
     *
     * @return iterable<array{\Dom\Element, ?\Dom\Element}> The elements of the document, with their parents in the composed tree (slotted elements have their slot as parent), in tree order
     */
    public function getComposedElements(): iterable
    {
        if (null !== $this->composition->roots() || null !== $this->document->querySelector('template[shadowrootmode]')) {
            $this->composition->refresh($this->composition->sourceRevision($this->serializedDocument()));
        }
        $view = $this->composition->view();
        foreach (($view['document'] ?? $this->document)->querySelectorAll('*') as $visual) {
            $element = null === $view ? $visual : $view['owners'][$visual];
            if (!$this->containsElement($element)) {
                continue;
            }
            $parent = null === $view ? $element->parentElement : ($view['parents'][$element] ?? null);

            yield [$element, $parent instanceof \Dom\Element ? $parent : null];
        }
    }

    /**
     * Whether the element belongs to the document and takes part in its composed tree; the methods taking an element
     * of this document require it.
     */
    public function containsElement(\Dom\Element $element): bool
    {
        return $this->composition->containsElement($element);
    }

    /** Cached session/source inspection; call render() to apply native layout mutations. */
    public function getEmbeddedSession(\Dom\Element $frame): ?self
    {
        if (!$this->containsElement($frame) || 'iframe' !== strtolower($frame->localName)) {
            if (isset($this->embedded[$frame])) {
                $this->forgetEmbedded($frame);
                $this->invalidate();
            }

            return null;
        }
        $entry = $this->embedded[$frame] ?? null;
        if (null !== $this->revision && null !== $entry && $entry['attributes'] === self::embeddedSourceSignature($frame)) {
            return $entry['session'];
        }
        $this->render();

        return ($this->embedded[$frame] ?? [])['session'] ?? null;
    }

    /**
     * The sessions of the embedded documents already loaded, without creating sessions, rendering or loading documents.
     *
     * @return iterable<array{\Dom\Element, self}> The iframe elements and the sessions of their documents
     */
    public function getEmbeddedSessions(): iterable
    {
        foreach ($this->embedded as $frame) {
            $entry = $this->embedded[$frame];
            if ($this->containsElement($frame) && $entry['attributes'] === self::embeddedSourceSignature($frame)) {
                yield [$frame, $entry['session']];
            }
        }
    }

    /** The document session that owns the deepest focused element. */
    public function getFocusedSession(): self
    {
        $element = $this->getFocusedElement();

        return null !== $element && isset($this->embedded[$element]) ? $this->embedded[$element]['session']->getFocusedSession() : $this;
    }

    /**
     * Sets a host-maintained element state without changing document attributes.
     */
    /** @param string|list<string> $texts */
    public function highlight(string $name, string|array $texts, bool $matchCase = false): void
    {
        $this->navigation()->highlight($name, (array) $texts, $matchCase);
        $this->invalidate();
    }

    public function removeHighlight(string $name): void
    {
        $this->navigation()->highlight($name, null);
        $this->invalidate();
    }

    public function setState(\Dom\Element $element, string $state, bool $enabled = true): void
    {
        if (
            !$this->containsElement($element)
            || !preg_match('/^[a-z][a-z0-9-]*$/D', $state)
            || \in_array(
                $state,
                [
                    'default',
                    'target',
                    'visited',
                    'active',
                    'focus',
                    'focus-visible',
                    'focus-within',
                    'hover',
                    'checked',
                    'enabled',
                    'disabled',
                    'required',
                    'optional',
                    'read-only',
                    'read-write',
                    'valid',
                    'invalid',
                    'user-valid',
                    'user-invalid',
                    'placeholder-shown',
                    'in-range',
                    'out-of-range',
                    'modal',
                    'popover-open',
                    'picker-active',
                ],
                true,
            )
        ) {
            throw new InvalidArgumentException('The state must be a host-maintained name on an element in this document.');
        }
        $states = $this->states[$element] ?? [];
        if (isset($states[$state]) === $enabled) {
            return;
        }
        if ($enabled) {
            $states[$state] = true;
        } else {
            unset($states[$state]);
        }
        if ($states) {
            $this->states[$element] = $states;
        } else {
            unset($this->states[$element]);
        }
        $this->invalidate();
    }

    /**
     * Supplies host UA declarations while keeping author CSS authoritative.
     *
     * @param array<string, string> $properties
     */
    public function setUserAgentStyle(\Dom\Element $element, array $properties, ?string $pseudoElement = null): void
    {
        if (!$this->containsElement($element) || null !== $pseudoElement && !preg_match('/^[a-z][a-z0-9-]*$/D', $pseudoElement)) {
            throw new InvalidArgumentException('The style target must be connected to this document and its pseudo-element must be a resolved role name.');
        }
        $normalized = [];
        foreach ($properties as $property => $value) {
            if (!\is_string($property) || !\is_string($value) || !preg_match('/^(?:--[a-z0-9_-]+|-?[a-z][a-z0-9_-]*)$/iD', $property)) {
                throw new InvalidArgumentException('UA declarations require CSS property names and string values.');
            }
            $property = str_starts_with($property, '--') ? $property : strtolower($property);
            unset($normalized[$property]);
            $normalized[$property] = $value;
        }
        $role = $pseudoElement ?? '';
        $styles = $this->userAgentStyles[$element] ?? [];
        if (($styles[$role] ?? []) === $normalized) {
            return;
        }
        if ($normalized) {
            $styles[$role] = $normalized;
        } else {
            unset($styles[$role]);
        }
        if ($styles) {
            $this->userAgentStyles[$element] = $styles;
        } else {
            unset($this->userAgentStyles[$element]);
        }
        $this->invalidate();
    }

    public function on(string $type, \Closure $listener, ?\Dom\Element $element = null): \Closure
    {
        return $this->events()->on($type, $listener, $element);
    }

    public function dispatch(DocumentEvent $event): void
    {
        $this->events()->dispatch($event);
    }

    public function focus(?\Dom\Element $element, bool $requireVisible = false): void
    {
        $this->focusElement($element, $requireVisible);
    }

    public function getFocusedElement(): ?\Dom\Element
    {
        $this->pruneLayers();
        if (null !== $this->focused && (!$this->containsElement($this->focused) || (ControlState::isDisabled($this->focused) || $this->isBlocked($this->focused)))) {
            $this->focus(null);
        }

        return $this->focused;
    }

    /** Focuses the first eligible element whose accesskey contains the given character. */
    public function focusAccessKey(string $key): bool
    {
        if (1 !== preg_match('/^.$/usD', $key) || str_contains("\t\n\f\r ", $key)) {
            return false;
        }
        $key = mb_strtolower($key, 'UTF-8');
        if (null === $target = $this->accessKeyTarget($key)) {
            return false;
        }
        [$owner, $element, $frames] = $target;
        foreach ($frames as $index => [$parent, $frame]) {
            if (!$parent->containsElement($frame) || !$parent->focusCandidate($frame, $parent->render())) {
                return true;
            }
            $parent->focus($frame);
            if ($parent->getFocusedElement() !== $frame || $parent->getEmbeddedSession($frame) !== ($frames[$index + 1][0] ?? $owner)) {
                return true;
            }
        }
        if ($owner->containsElement($element) && $owner->focusCandidate($element, $owner->render())) {
            $owner->focus($element);
        }

        return true;
    }

    public function focusNext(bool $backward = false, bool $wrap = true): bool
    {
        $wrap = $wrap || null !== $this->topLayer->activeModal();
        $focused = $this->getFocusedElement();
        if (null !== $focused && isset($this->embedded[$focused]) && $this->embedded[$focused]['session']->focusNext($backward, false)) {
            return true;
        }
        $elements = [];
        $result = $this->render();
        foreach ($this->focusCandidates($result) as $element) {
            $tabIndex = $element->getAttribute('tabindex');
            if (!(null !== $tabIndex && is_numeric($tabIndex) && (int) $tabIndex < 0)) {
                // Early native DOM versions can return the same element for multiple selector branches.
                $elements[spl_object_id($element)] = $element;
            }
        }
        $readingFlows = $result->getReadingFlows();
        if (null !== $readingFlows) {
            $elements = ReadingFlow::order(array_values($elements), $readingFlows, $this->tree->parent(...), $result->getComputedStyle(...));
        } else {
            usort($elements, static function (\Dom\Element $a, \Dom\Element $b): int {
                $left = max(0, (int) $a->getAttribute('tabindex'));
                $right = max(0, (int) $b->getAttribute('tabindex'));

                return (0 === $left ? \PHP_INT_MAX : $left) <=> (0 === $right ? \PHP_INT_MAX : $right);
            });
        }
        if (!$elements) {
            $this->focus(null);

            return false;
        }
        $index = array_search($this->getFocusedElement(), $elements, true);
        $next = false === $index ? ($backward ? \count($elements) - 1 : 0) : $index + ($backward ? -1 : 1);
        if (!$wrap && ($next < 0 || $next >= \count($elements))) {
            return false;
        }
        $target = $elements[($next + \count($elements)) % \count($elements)];
        $this->focus($target);
        if (isset($this->embedded[$target])) {
            $child = $this->embedded[$target]['session'];
            $child->focus(null);
            $child->focusNext($backward, false);
        }

        return true;
    }

    public function isAnimating(): bool
    {
        foreach ($this->marquees ?? [] as $element => $motion) {
            if ($motion['running'] && $this->containsElement($element)) {
                return true;
            }
        }
        if ($this->scrolling->isScrolling($this->time, $this->contextGeneration, $this->reducedMotion())) {
            return true;
        }
        if ($this->timeline->hasPendingFrames($this->time)) {
            return true;
        }
        foreach ($this->embedded as $frame) {
            if ($this->embedded[$frame]['session']->isAnimating()) {
                return true;
            }
        }

        return false;
    }

    public function select(\Dom\Element $select, array $values, bool $dispatch = true): void
    {
        if (!$this->composition->ownsSourceNode($select) || 'select' !== $select->localName || !array_all($values, static fn ($value): bool => \is_string($value))) {
            throw new InvalidArgumentException('Selection requires a select element and string values.');
        }
        if ($dispatch && ControlState::isDisabled($select)) {
            return;
        }
        if ($dispatch) {
            $options = [];
            foreach (SelectOptions::options($select) as $option) {
                if (\in_array(SelectOptions::value($option), $values, true)) {
                    $options[] = $option;
                    if (!$select->hasAttribute('multiple')) {
                        break;
                    }
                }
            }
        } else {
            $options = SelectOptions::selected($select, $values);
        }
        $this->setSelectedOptions($select, $options, $dispatch);
    }

    public function getSelectedValues(\Dom\Element $select): array
    {
        if (!$this->composition->ownsSourceNode($select) || 'select' !== $select->localName) {
            throw new InvalidArgumentException('The selection target must be a select in this document.');
        }

        return $this->form->selectedValues($select);
    }

    public function isChecked(\Dom\Element $element): bool
    {
        if (!$this->composition->ownsSourceNode($element)) {
            throw new InvalidArgumentException('The control must belong to this document.');
        }

        return $this->form->isChecked($element);
    }

    public function getValue(\Dom\Element $element): string
    {
        if (!$this->composition->ownsSourceNode($element)) {
            throw new InvalidArgumentException('The control must belong to this document.');
        }

        return $this->form->value($element);
    }

    /**
     * The value of the control as the user edits it, before value sanitization: the text typed into a color or number
     * input that is not a valid value yet, for instance. The value of a select is its sanitized value.
     */
    public function getEditedValue(\Dom\Element $element): string
    {
        if (!$this->composition->ownsSourceNode($element)) {
            throw new InvalidArgumentException('The control must belong to this document.');
        }

        return $this->form->editedValue($element);
    }

    /**
     * Overrides native datalist suggestions; null restores the document's list.
     *
     * @param list<string>|null $suggestions
     */
    public function setSuggestions(\Dom\Element $input, ?array $suggestions): void
    {
        if (!$this->containsElement($input) || 'input' !== $input->localName) {
            throw new InvalidArgumentException('The suggestion target must be an input in this document.');
        }
        if ($this->picker()->setSuggestions($input, $suggestions)) {
            $this->invalidate();
        }
    }

    public function getCompletion(\Dom\Element $input): ?string
    {
        if ($input->ownerDocument !== $this->document || 'input' !== $input->localName) {
            throw new InvalidArgumentException('The completion target must be an input in this document.');
        }

        return $this->picker()->completion($input);
    }

    public function handleTextInput(string $text): void
    {
        $element = $this->userInputTarget();
        if (null === $element) {
            return;
        }
        $result = $this->render();
        if ($this->userInputTarget() !== $element) {
            return;
        }
        if ($this->isBlocked($element, null, $result)) {
            $this->focus(null);

            return;
        }
        $this->setValue($element, $text, true);
    }

    public function setValue(\Dom\Element $element, string $text, bool $dispatch = false): void
    {
        $this->setTextValue($element, $text, $dispatch, true);
    }

    public function setChecked(\Dom\Element $element, bool $checked, bool $dispatch = false): void
    {
        $type = strtolower($element->getAttribute('type') ?? 'text');
        if (!$this->composition->ownsSourceNode($element) || 'input' !== $element->localName || !\in_array($type, ['checkbox', 'radio'], true)) {
            throw new InvalidArgumentException('The checked target must be a checkbox or radio input in this document.');
        }
        if ($dispatch && (ControlState::isDisabled($element) || $this->isBlocked($element))) {
            return;
        }
        $this->form->setChecked($element, $checked);
        $this->invalidate();
        if ($dispatch) {
            $this->form->markInteracted($element);
            $this->events()->dispatchSource(new DocumentEvent('change', $element));
        }
    }

    public function getTextSelection(\Dom\Element $element): array
    {
        return $this->form->editor($element)->getSelection();
    }

    public function setTextSelection(\Dom\Element $element, int $anchor, int $focus): void
    {
        $editor = $this->form->editor($element);
        $before = $editor->getSelection();
        $editor->setSelection($anchor, $focus);
        if ($before === $editor->getSelection()) {
            return;
        }
        $this->invalidate();
        $this->events()->dispatchSource(new DocumentEvent('selectionchange', $element));
    }

    /** Returns false when the host may handle the key, null when the document owns it, or a form submission. */
    public function handleKey(KeyboardEvent $key): FormSubmission|false|null
    {
        return $this->processKey($key, true);
    }

    /** Returns false when focus navigation reaches the document boundary. */
    public function handleTab(bool $backward = false, bool $wrap = true): bool
    {
        return false !== $this->processKey(new KeyboardEvent('Tab', null, $backward), $wrap);
    }

    public function handlePointerAt(float $x, float $y, bool $activate = false): ?\Dom\Element
    {
        $hit = $this->render()->getHitWitness($x, $y);
        $element = $hit['element'] ?? null;
        $this->updatePointer($element);
        if ($activate && null !== $element) {
            if (\is_string($hit['suggestion'] ?? null)) {
                $this->commitSuggestion($element, $hit['suggestion']);
            } elseif (null !== ($hit['control'] ?? null)) {
                $this->activateScrollControl($hit['control']);
            } elseif (null === ($hit['axis'] ?? null)) {
                $this->activate($element, $x, $y);
            }
        }

        return $element;
    }

    /** Returns whether at least one document scroll offset changed. */
    public function handleWheel(WheelEvent $wheel): bool
    {
        return $this->wheel($wheel)[0];
    }

    public function handlePointer(PointerEvent $pointer): ?FormSubmission
    {
        if ('up' !== $pointer->type) {
            return $this->routePointer($pointer);
        }
        try {
            return $this->routePointer($pointer);
        } finally {
            // A release ends what the press forwarded into a frame, whichever way it went
            $this->releaseEmbeddedPointer();
        }
    }

    private function routePointer(PointerEvent $pointer): ?FormSubmission
    {
        $pointerDownConsumed = $this->pointerDownConsumed;
        if ('up' === $pointer->type) {
            $this->pointerDownConsumed = null;
        }
        if (null !== $this->scrollbarDrag && $this->dragScrollbar($pointer)) {
            return null;
        }
        $hit = $this->render()->getHitWitness($pointer->x, $pointer->y);
        $scrollbar = null !== ($hit['axis'] ?? null);
        $control = $hit['control'] ?? null;
        $suggestion = $hit['suggestion'] ?? null;
        $mapImage = $hit['image-map'] ?? null;
        $element = $hit['element'] ?? null;
        $this->updatePointer($element);
        if ('down' === $pointer->type && $this->beginPointerDown($pointer, $mapImage ?? $element)) {
            return null;
        }
        $ordinary = !$scrollbar && null === $control && !\is_string($suggestion) && null === $this->picker()->pressedSuggestion() && null === $this->embeddedPointer && (null === $element || !isset($this->embedded[$element])) && null === $this->rangeTarget && null === $this->selectionTarget;
        $target = $element ?? $this->document->documentElement;
        $this->dispatch($event = new DocumentEvent('pointer'.$pointer->type, $target, ['pointer' => $pointer]));
        if ($event->isDefaultPrevented() || 0 !== $pointer->button) {
            if (0 === $pointer->button && $ordinary) {
                if ('down' === $pointer->type) {
                    $this->capturePointerPress($element, $mapImage);
                } elseif ('up' === $pointer->type) {
                    return $this->releasePointerClick($element, $mapImage, $pointerDownConsumed, $pointer->x, $pointer->y);
                }
            }
            if ('up' === $pointer->type) {
                $this->pressedScrollControl = null;
                $this->releasePress();
            }

            return null;
        }
        if (\is_string($suggestion) || null !== $this->picker()->pressedSuggestion()) {
            $this->pointerOnSuggestion($pointer, $element, $suggestion);

            return null;
        }
        if (null !== $control || null !== $this->pressedScrollControl) {
            $this->pointerOnScrollControl($pointer, $control);

            return null;
        }
        if ($scrollbar && 'move' !== $pointer->type) {
            // A press stops a smooth scroll, and may start one by paging that its release keeps
            if (null !== $element && 'down' === $pointer->type) {
                $this->scrolling->cancelSmooth($element);
                if (\is_array($bar = $hit['bar'] ?? null)) {
                    $this->pressScrollbar($element, 'y' === $hit['axis'], $bar);
                }
            }
            $this->releasePress();
            $this->releaseEmbeddedPointer();
            $this->invalidate();

            return null;
        }
        $frame = $this->embeddedPointer ?? (null !== $element && isset($this->embedded[$element]) ? $element : null);
        if (null !== $frame && isset($this->embedded[$frame]) && $this->containsElement($frame) && $frame->ownerDocument === $this->document && !$this->isBlocked($frame) && null !== $point = $this->render()->getContentPoint($frame, $pointer->x, $pointer->y, null !== $this->embeddedPointer)) {
            return $this->forwardPointer($frame, $pointer, $point);
        }
        if ('up' === $pointer->type) {
            $this->releaseEmbeddedPointer();
        }
        if ('down' === $pointer->type) {
            $this->pressPointer($pointer, $element, $mapImage);
        }
        if ('move' === $pointer->type || 'up' === $pointer->type) {
            $this->dragPointer($pointer);
        }
        if ('up' === $pointer->type) {
            return $this->releasePointerClick($element, $mapImage, $pointerDownConsumed, $pointer->x, $pointer->y);
        }

        return null;
    }

    /** Starts a press: clears the previous one and lets a press outside an open layer dismiss it, which consumes it. */
    private function beginPointerDown(PointerEvent $pointer, ?\Dom\Element $target): bool
    {
        $this->pointerDownConsumed = false;
        $this->pressedScrollControl = null;
        $this->releasePress();
        $this->picker()->releaseSuggestion();
        $this->invalidate();
        $modal = $this->topLayer->activeModal();
        if (0 === $pointer->button && $this->dismissOutside($target)) {
            $this->pointerDownConsumed = true;
            if (null !== $modal && $this->topLayer->activeModal() === $modal && $this->focusCandidate($modal, $this->render())) {
                $this->focus($modal);
            }

            return true;
        }

        return false;
    }

    private function pointerOnSuggestion(PointerEvent $pointer, ?\Dom\Element $element, mixed $suggestion): void
    {
        if (null === $owner = $this->picker()->suggestionOwner()) {
            return;
        }
        $valid = $element === $owner && \is_string($suggestion) && $this->eligibleSuggestionInput($owner) && \in_array($suggestion, $this->picker()->suggestionMatches($owner), true);
        if ('down' === $pointer->type && $valid) {
            $this->pressed = $owner;
            $this->selectionTarget = $this->rangeTarget = null;
            $this->picker()->pressSuggestion($suggestion);
            $this->invalidate();
        } elseif ('move' === $pointer->type && $valid && $this->picker()->setActiveSuggestion($suggestion)) {
            $this->invalidate();
        } elseif ('up' === $pointer->type) {
            $pressed = $this->picker()->releaseSuggestion();
            $this->releasePress();
            if ($valid && $pressed === $suggestion) {
                $this->commitSuggestion($owner, $suggestion);
            }
        }
    }

    private function pointerOnScrollControl(PointerEvent $pointer, ?array $control): void
    {
        $this->releasePress();
        $this->releaseEmbeddedPointer();
        if ('down' === $pointer->type && null !== $control && !$control['disabled'] && $this->containsElement($control['element'])) {
            $this->pressedScrollControl = $control;
        } elseif ('up' === $pointer->type) {
            $pressed = $this->pressedScrollControl;
            $this->pressedScrollControl = null;
            if (null !== $control && null !== $pressed && $pressed['element'] === $control['element'] && $pressed['action'] === $control['action'] && ($pressed['target'] ?? null) === ($control['target'] ?? null)) {
                $this->activateScrollControl($control);
            }
        }
    }

    /** @param array{float, float} $point */
    private function forwardPointer(\Dom\Element $frame, PointerEvent $pointer, array $point): ?FormSubmission
    {
        if ('down' === $pointer->type) {
            $this->focus($frame);
            $this->embeddedPointer = $frame;
        }
        if (!$this->containsElement($frame) || !isset($this->embedded[$frame]) || $this->isBlocked($frame)) {
            $this->releaseEmbeddedPointer();

            return null;
        }
        $submission = $this->embedded[$frame]['session']->handlePointer(new PointerEvent($pointer->type, $point[0], $point[1], $pointer->button, $pointer->shift));
        if ('up' === $pointer->type) {
            $this->releaseEmbeddedPointer();
        }

        return $submission;
    }

    /** Captures the press, focuses its target, and starts dragging a range thumb or a text selection. */
    private function pressPointer(PointerEvent $pointer, ?\Dom\Element $element, ?\Dom\Element $mapImage): void
    {
        $this->capturePointerPress($element, $mapImage);
        try {
            $this->focusPointerTarget($element, $mapImage);
        } catch (\Throwable $e) {
            $this->releasePress();
            $this->invalidate();

            throw $e;
        }
        if ($this->pressed === $element && null !== $element && $this->canPressPointerTarget($element, $mapImage)) {
            $type = strtolower($element->getAttribute('type') ?? 'text');
            if ('input' === $element->localName && 'range' === $type && !$element->hasAttribute('readonly')) {
                $this->rangeTarget = $element;
                $this->rangeStartValue = $this->getValue($element);
                $this->rangeAt($element, $pointer->x);
            }
            if (ControlState::isTextControl($element, $type)) {
                $position = $this->render()->getTextPosition($element, $pointer->x, $pointer->y) ?? 0;
                $this->selectionAnchor = $pointer->shift ? $this->form->editor($element)->getSelection()[0] : $position;
                $this->selectionTarget = $element;
                $this->setTextSelection($element, $this->selectionAnchor, $position);
            }
        }
    }

    private function dragPointer(PointerEvent $pointer): void
    {
        if (null !== $selection = $this->selectionTarget) {
            if ($this->containsElement($selection) && !ControlState::isDisabled($selection) && !$this->isBlocked($selection)) {
                $position = $this->render()->getTextPosition($selection, $pointer->x, $pointer->y, true);
                if (null !== $position) {
                    $this->setTextSelection($selection, $this->selectionAnchor, $position);
                }
            }
        }
        if (null !== $this->rangeTarget) {
            $range = $this->rangeTarget;
            if ($this->containsElement($range) && !ControlState::isDisabled($range) && !$this->isBlocked($range) && !$range->hasAttribute('readonly')) {
                $this->rangeAt($range, $pointer->x);
                if ('up' === $pointer->type) {
                    $this->dispatchRangeChange($range, $this->rangeStartValue);
                }
            }
        }
    }

    public function activate(\Dom\Element $element, ?float $x = null, ?float $y = null): ?FormSubmission
    {
        $source = null === $x && null === $y && !$this->containsElement($element) && $this->composition->ownsSourceNode($element);
        if ($source) {
            foreach ($this->events()->path($element, true) ?? [] as $ancestor) {
                if ($ancestor?->hasAttribute('inert')) {
                    return null;
                }
            }
        }

        return $this->activateElement($element, $x, $y, !$source);
    }

    public function navigate(string $fragment): bool
    {
        if (\strlen($fragment) > $this->maxTextBytes) {
            throw new LengthException('The fragment exceeds the configured text size limit.');
        }
        $fragment = ltrim(trim($fragment), '#');
        $patterns = [];
        if (false !== $directive = strpos($fragment, ':~:')) {
            $patterns = Text\FragmentDirective::patterns(substr($fragment, $directive + 3));
            $fragment = substr($fragment, 0, $directive);
        }
        if ($this->navigation()->clearTextTargets()) {
            $this->invalidate();
        }
        $textTarget = null;
        $textStart = null;
        $textElement = null;
        if ($patterns) {
            $this->navigation()->discoverTextSources(true);
            $this->invalidate();
            try {
                [$textTarget, $textStart, $textElement] = $this->navigation()->findTextTargets($this->render()->getTextSources(), $patterns);
            } finally {
                $this->navigation()->discoverTextSources(false);
                $this->invalidate();
            }
        }
        $id = rawurldecode($fragment);
        $target = $textElement ?? ('' === $id ? null : TreeScope::getElementById($this->document, $id));
        if ('' !== $id && null === $target && null !== $root = $this->document->documentElement) {
            Html\IdAttributes::mark($root);
            $target = TreeScope::getElementById($this->document, $id);
        }
        if ($this->navigation()->setTarget($target)) {
            $this->invalidate();
        }
        if (null !== $textTarget) {
            // Like Chrome, the top of the line where the match starts goes to the block center
            $this->reveal($textTarget, 'center', $this->textLineTop($textTarget, ...$textStart));

            return true;
        }
        if (null === $target) {
            $this->render();

            return false;
        }
        $this->reveal($target, 'start');
        if (\in_array($target->localName, ['input', 'textarea', 'select', 'button', 'a'], true) || $target->hasAttribute('tabindex')) {
            if (!ControlState::isDisabled($target) && !$this->isBlocked($target)) {
                $this->focus($target);
            }
        }

        return true;
    }

    public function getTarget(): ?\Dom\Element
    {
        return $this->navigation()->target();
    }

    public function setVisitedLinks(iterable $hrefs): void
    {
        if ($this->navigation()->setVisited($hrefs)) {
            $this->invalidate();
        }
    }

    public function markVisited(string $href): void
    {
        if ($this->navigation()->markVisited($href)) {
            $this->invalidate();
        }
    }

    public function getVisitedLinks(): array
    {
        return $this->navigation()->visitedLinks();
    }

    /**
     * Scrolls enclosing ports just enough to reveal the element or its editing caret.
     */
    public function scrollIntoView(\Dom\Element $element, bool $caret = false): void
    {
        if (!$this->containsElement($element)) {
            throw new InvalidArgumentException('The scroll target must be connected to this document.');
        }
        if ($caret) {
            $this->revealCaret($element);
        } else {
            $this->reveal($element);
        }
    }

    public function scroll(\Dom\Element $element, float $x, float $y): void
    {
        $this->requestScroll($element, $x, $y, true);
    }

    /**
     * Returns the current used offset in document units.
     *
     * @return array{float, float}
     */
    public function getScroll(\Dom\Element $element): array
    {
        if (!$this->containsElement($element)) {
            throw new InvalidArgumentException('The scroll target must belong to this document.');
        }
        $geometry = $this->render()->getScrollGeometry($element);

        return null === $geometry ? [0.0, 0.0] : [$geometry->offsetX, $geometry->offsetY];
    }

    public function reset(\Dom\Element $form): void
    {
        if (!$this->composition->ownsSourceNode($form) || 'form' !== $form->localName) {
            throw new InvalidArgumentException('The reset target must be a form in this document.');
        }
        $this->events()->dispatchSource($event = new DocumentEvent('reset', $form));
        if ($event->isDefaultPrevented()) {
            return;
        }
        $this->form->reset($form);
        $this->invalidate();
    }

    public function submit(\Dom\Element $form, ?\Dom\Element $submitter = null): ?FormSubmission
    {
        $submitterPoint = $this->submitterPoint;
        $this->submitterPoint = null;
        if (!$this->composition->ownsSourceNode($form) || 'form' !== $form->localName) {
            throw new InvalidArgumentException('The submission target must be a form in this document.');
        }
        if (null !== $submitter && (!$this->composition->ownsSourceNode($submitter) || ControlState::formOwner($submitter) !== $form || ControlState::isDisabled($submitter) || !Submission::isSubmitButton($submitter))) {
            throw new InvalidArgumentException('The submitter must be an enabled submit button associated with this form.');
        }
        $this->form->markSubmitted($form);
        $this->invalidate();
        [$invalid, $values] = $this->form->submission($form, $submitter, $submitterPoint);
        if (null !== $invalid) {
            if ($this->containsElement($invalid) && !$this->isBlocked($invalid)) {
                $this->focus($invalid);
            }

            return null;
        }

        [$action, $method] = Submission::settings($form, $submitter);
        $submission = new FormSubmission($form, $action, $method, $values, $submitter);
        $this->events()->dispatchSource($event = new DocumentEvent('submit', $form, ['submission' => $submission]));

        if ($event->isDefaultPrevented() || !$this->composition->ownsSourceNode($form) || !$this->embeddedConnected()) {
            return null;
        }
        if ('dialog' === $submission->method) {
            if (null !== $dialog = $form->closest('dialog')) {
                $this->close($dialog, $submitter?->getAttribute('value') ?? '');
            }

            return null;
        }

        return $submission;
    }

    public function show(\Dom\Element $dialog): void
    {
        $this->openDialog($dialog, false);
    }

    public function showModal(\Dom\Element $dialog): void
    {
        $this->openDialog($dialog, true);
    }

    public function close(\Dom\Element $dialog, ?string $returnValue = null): void
    {
        $this->assertDialog($dialog);
        if (!$dialog->hasAttribute('open')) {
            return;
        }
        if (null === $state = $this->beforeToggle($dialog, false)) {
            return;
        }
        if (!$state['connected'] || !$state['open']) {
            return;
        }
        $previous = $this->topLayer->forgetModal($dialog);
        $this->removeLayer($dialog);
        $dialog->removeAttribute('open');
        if (null !== $returnValue) {
            $this->topLayer->setReturnValue($dialog, $returnValue);
        }
        if (null !== $previous && $this->containsElement($previous) && !ControlState::isDisabled($previous) && !$this->isBlocked($previous)) {
            $this->focus($previous);
        } elseif (null !== $this->focused && $this->tree->contains($dialog, $this->focused)) {
            $this->focus(null);
        }
        if (!$this->containsElement($dialog)) {
            return;
        }
        $this->dispatch(new DocumentEvent('toggle', $dialog, ['oldState' => 'open', 'newState' => 'closed']));
        if ($this->containsElement($dialog)) {
            $this->dispatch(new DocumentEvent('close', $dialog, ['returnValue' => $this->getReturnValue($dialog)]));
        }
    }

    public function requestClose(\Dom\Element $dialog, ?string $returnValue = null): void
    {
        $this->assertDialog($dialog);
        if (!$dialog->hasAttribute('open')) {
            return;
        }
        $this->dispatch($event = new DocumentEvent('cancel', $dialog));
        if (!$event->isDefaultPrevented() && $this->containsElement($dialog)) {
            $this->close($dialog, $returnValue);
        }
    }

    public function getReturnValue(\Dom\Element $dialog): string
    {
        $this->assertDialog($dialog);

        return $this->topLayer->returnValue($dialog);
    }

    public function showPopover(\Dom\Element $popover): void
    {
        $this->openPopover($popover, null);
    }

    public function hidePopover(\Dom\Element $popover): void
    {
        if (!$this->containsElement($popover)) {
            throw new InvalidArgumentException('The popover must belong to this document.');
        }
        if (!$popover->hasAttribute('popover') || !$this->topLayer->has($popover) || $this->topLayer->isModal($popover)) {
            return;
        }
        if (null === $state = $this->beforeToggle($popover, false)) {
            return;
        }
        if (!$state['connected']) {
            $this->removeLayer($popover);

            return;
        }
        foreach ($this->topLayer->all() as $open) {
            if ($open !== $popover && !$this->topLayer->isModal($open) && $this->tree->contains($popover, $open)) {
                'select' === $open->localName ? $this->hidePicker($open) : $this->hidePopover($open);
            }
        }
        $this->removeLayer($popover);
        if ($this->containsElement($popover)) {
            $this->dispatch(new DocumentEvent('toggle', $popover, ['oldState' => 'open', 'newState' => 'closed']));
        }
    }

    public function togglePopover(\Dom\Element $popover): void
    {
        $this->topLayer->has($popover) ? $this->hidePopover($popover) : $this->showPopover($popover);
    }

    public function showPicker(\Dom\Element $select): void
    {
        $input = 'input' === $select->localName;
        if (!$this->containsElement($select) || ($input ? !$this->eligibleSuggestionInput($select) : ('select' !== $select->localName || SelectOptions::isListBox($select) || ControlState::isDisabled($select) || $this->isBlocked($select)))) {
            throw new InvalidArgumentException('The picker target must be an interactive single-select or suggestion input in this document.');
        }
        if ($this->topLayer->has($select)) {
            return;
        }
        $matches = $input ? $this->picker()->suggestionMatches($select) : [];
        $all = $input && !$matches;
        if ($all) {
            $matches = $this->picker()->suggestionMatches($select, true);
        }
        if ($input && !$matches) {
            return;
        }
        foreach ($this->topLayer->all() as $layer) {
            if ($this->picker()->isPickerLayer($layer)) {
                $this->hidePicker($layer);
            }
        }
        try {
            $this->focusElement($select, false, function () use ($select, $input, $matches, $all): void {
                $this->picker()->open($select, $input, $matches, $all);
                $this->invalidate();
            });
        } catch (\Throwable $error) {
            $this->removeLayer($select);
            throw $error;
        }
        if ($this->getFocusedElement() !== $select || !$this->containsElement($select) || ControlState::isDisabled($select) || !$this->topLayer->has($select) || $input && !$this->eligibleSuggestionInput($select)) {
            if ($this->containsElement($select)) {
                $this->hidePicker($select);
            } else {
                $this->removeLayer($select);
            }

            return;
        }
        if ($input && $this->picker()->isSuggestionPicker($select)) {
            $this->revealSuggestion($select, null);
        } elseif (null !== $option = $this->picker()->activeOption($select)) {
            $this->revealPickerOption($select, $option);
        }
        $this->dispatch(new DocumentEvent('toggle', $select, ['oldState' => 'closed', 'newState' => 'open']));
    }

    public function hidePicker(\Dom\Element $select): void
    {
        if (!$this->containsElement($select) || !\in_array($select->localName, ['select', 'input'], true)) {
            throw new InvalidArgumentException('The picker target must be a select or input in this document.');
        }
        if (!$this->topLayer->has($select)) {
            return;
        }
        $this->picker()->close($select);
        $this->removeLayer($select);
        $this->dispatch(new DocumentEvent('toggle', $select, ['oldState' => 'open', 'newState' => 'closed']));
    }

    /** @return array{string, string} */
    private static function embeddedSourceSignature(\Dom\Element $frame): array
    {
        return $frame->hasAttribute('srcdoc') ? ['srcdoc', $frame->getAttribute('srcdoc')] : ['src', trim($frame->getAttribute('src') ?? '')];
    }

    private function pruneEmbedded(): void
    {
        $removed = [];
        foreach ($this->embedded as $frame) {
            if (!$this->containsElement($frame) || $this->embedded[$frame]['attributes'] !== self::embeddedSourceSignature($frame)) {
                $removed[] = $frame;
            }
        }
        foreach ($removed as $frame) {
            $this->forgetEmbedded($frame);
        }
    }

    private function forgetEmbedded(\Dom\Element $frame): void
    {
        $entry = $this->embedded[$frame] ?? null;
        if (null === $entry) {
            return;
        }
        unset($this->embedded[$frame]);
        ($entry['unsubscribe'])();
        if ($this->embeddedPointer === $frame) {
            $this->releaseEmbeddedPointer();
        }
        $child = $entry['session'];
        $child->linkTo($child->link->detached());
        $child->focus(null);
        $frames = iterator_to_array($child->embedded, false);
        foreach ($frames as $nested) {
            $child->forgetEmbedded($nested);
        }
        $this->resources->releaseDocument($child->document);
        $child->adoptResources(new ResourceCollection($child->context->resourceLoader));
        $child->linkTo(EmbeddedLink::root($child->maxBytes));
        $child->invalidate();
    }

    private function embeddedContext(float $width, float $height): RenderingContext
    {
        // The embedded document scrolls its own viewport, as every document does
        return ContextVariants::embedded($this->context, $width, $height, $this->context->userAgentStylesheet);
    }

    private function renderEmbedded(Fragment $fragment): ?DisplayList
    {
        $frame = $fragment->node;
        if (!$frame instanceof \Dom\Element) {
            return null;
        }
        $viewport = $fragment->getContentBox();
        if ($this->link->depth >= 3 || $viewport->width <= 0 || $viewport->height <= 0 || null === $source = EmbeddedDocument::read($frame, $this->resources->load(...))) {
            $this->forgetEmbedded($frame);

            return null;
        }
        $base = EmbeddedDocument::baseUrl($frame);
        $fingerprint = hash('xxh128', $base."\0".$source);
        $entry = $this->embedded[$frame] ?? null;
        if (null !== $entry && !$this->link->budget->allows($entry['reservation'])) {
            $this->forgetEmbedded($frame);
            $entry = null;
        }
        if (null === $entry || $entry['source'] !== $fingerprint) {
            if (null !== $entry) {
                $this->forgetEmbedded($frame);
                $entry = null;
            }
            if (null === $reservation = $this->link->budget->reserve(\strlen($source))) {
                return null;
            }
            $child = new HtmlRenderer($this->maxTextBytes)->createSession($source, $this->embeddedContext($viewport->width, $viewport->height));
            $child->document->documentURI = $base;
            $child->adoptResources($this->resources);
            $child->linkTo($this->link->child($this, $frame, $reservation), $this->time);
            $entry = ['source' => $fingerprint, 'attributes' => self::embeddedSourceSignature($frame), 'session' => $child, 'context-generation' => $this->contextGeneration, 'reservation' => $reservation, 'unsubscribe' => $child->onInvalidation($this->invalidate(...))];
            $this->embedded[$frame] = $entry;
        }
        $child = $entry['session'];
        if (!$this->refreshEmbeddedContext($frame, $child, $viewport)) {
            return null;
        }
        $result = $child->render();
        $entry = $this->ownedEmbeddedEntry($frame, $child);
        if (null === $entry) {
            return null;
        }
        $entry['result'] = $result;
        $this->embedded[$frame] = $entry;

        return $result->getDisplayList();
    }

    /** Returns false when the document did not consume the key. */
    private function processKey(KeyboardEvent $key, bool $wrapFocus): FormSubmission|false|null
    {
        $element = $this->getFocusedElement();
        if (null !== $element) {
            $result = $this->render();
            $element = $this->getFocusedElement();
            if (null !== $element && $this->isBlocked($element, null, $result)) {
                $this->focus(null);
                $element = $this->getFocusedElement();
            }
        }
        if ('up' === $key->phase && (null === $element || $this->releasingKey)) {
            return null === $element ? false : null;
        }
        $accessKey = $key->alt && !$key->control && !$key->meta;
        if (null === $element) {
            return $this->processDocumentKey($key, $wrapFocus, $accessKey);
        }
        if (isset($this->embedded[$element])) {
            return $this->forwardKey($element, $key, $wrapFocus);
        }
        if ('up' === $key->phase) {
            return $this->releaseKeyboard($element, $key);
        }
        $suggestionWasOpen = $this->picker()->isSuggestionPicker($element);
        $suggestionValue = $suggestionWasOpen ? $this->picker()->activeSuggestion() : null;
        $this->dispatch($event = new DocumentEvent('keydown', $element, ['key' => $key]));
        if ($event->isDefaultPrevented()) {
            return null;
        }
        $result = $this->render();
        if ($this->getFocusedElement() !== $element || !$this->containsElement($element) || ControlState::isDisabled($element) || $this->isBlocked($element, null, $result)) {
            return null;
        }
        if ($accessKey && $this->focusAccessKey($key->key)) {
            return null;
        }
        if ('Escape' === $key->key && $this->dismissLayer()) {
            return null;
        }
        if (\in_array($key->key, ['Tab', 'ArrowRight'], true) && !$key->shift && !$key->control && !$key->alt && !$key->meta && !$element->hasAttribute('readonly') && null !== $completion = $this->picker()->activeCompletion($element)) {
            $key = new KeyboardEvent('', $completion);
        }
        if ('Tab' === $key->key) {
            return $this->focusNext($key->shift, $wrapFocus) ? null : false;
        }
        $type = strtolower($element->getAttribute('type') ?? 'text');
        if ($suggestionWasOpen && 'Enter' === $key->key) {
            if (null !== $suggestionValue) {
                $this->commitSuggestion($element, $suggestionValue);
            }

            return null;
        }
        if ($this->eligibleSuggestionInput($element) && !$key->control && !$key->meta && $this->processSuggestionKey($element, $key, $type)) {
            return null;
        }
        if ('select' === $element->localName && $this->processSelectKey($element, $key)) {
            return null;
        }
        if ('Enter' === $key->key && 'textarea' !== $element->localName) {
            if (\in_array($element->localName, ['button', 'a', 'area', 'summary', 'details'], true) || \in_array($type, ['button', 'submit', 'reset', 'image'], true)) {
                return $this->activate($element);
            }
            if (\in_array($element->localName, ['input', 'select'], true) && null !== $form = ControlState::formOwner($element)) {
                return $this->submitImplicitly($form);
            }
        }
        if (\in_array($key->key, ['Space', ' '], true) && (\in_array($element->localName, ['button', 'summary', 'details'], true) || 'input' === $element->localName && \in_array($type, ['checkbox', 'radio', 'button', 'submit', 'reset'], true))) {
            if ('down' === $key->phase) {
                $this->keyboardPress = [$element, $this->invalidationGeneration];
                $this->invalidate();

                return null;
            }

            return $this->activate($element);
        }
        if ('input' === $element->localName && 'range' === $type && !$element->hasAttribute('readonly') && \in_array($key->key, ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'PageUp', 'PageDown'], true)) {
            $this->stepRange($element, $key);

            return null;
        }
        if ('input' === $element->localName && 'number' === $type && \in_array($key->key, ['ArrowUp', 'ArrowDown'], true) && !$element->hasAttribute('readonly')) {
            $this->stepNumber($element, $key);

            return null;
        }
        if ('input' === $element->localName && 'radio' === $type && \in_array($key->key, ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'], true)) {
            $this->moveRadio($element, $key);

            return null;
        }
        if ('textarea' === $element->localName && \in_array($key->key, ['PageUp', 'PageDown'], true) && !$key->control && !$key->alt && !$key->meta) {
            $this->pageTextarea($element, $key);

            return null;
        }
        if (ControlState::isTextControl($element, $type)) {
            $this->editText($element, $key);
            if (\in_array($key->key, ['ArrowLeft', 'ArrowRight'], true)) {
                return null;
            }
        }
        if (\in_array($key->key, ['PageUp', 'PageDown', 'ArrowLeft', 'ArrowRight'], true) && !('input' === $element->localName && 'range' === $type)) {
            return $this->scrollKeyboard($key, $element) ? null : false;
        }

        return null;
    }

    /** Keys with no focused element: access keys, light dismiss, sequential focus and page scrolling. */
    private function processDocumentKey(KeyboardEvent $key, bool $wrapFocus, bool $accessKey): ?false
    {
        if ($accessKey && $this->focusAccessKey($key->key)) {
            return null;
        }
        if ('Escape' === $key->key && $this->dismissLayer()) {
            return null;
        }
        if ('Tab' === $key->key) {
            return $this->focusNext($key->shift, $wrapFocus) ? null : false;
        } elseif (\in_array($key->key, ['PageUp', 'PageDown', 'ArrowLeft', 'ArrowRight'], true)) {
            return $this->scrollKeyboard($key) ? null : false;
        }

        return false;
    }

    private function forwardKey(\Dom\Element $element, KeyboardEvent $key, bool $wrapFocus): FormSubmission|false|null
    {
        $child = $this->embedded[$element]['session'];
        if ('Tab' === $key->key && 'up' !== $key->phase) {
            return $child->handleTab($key->shift, false) || $this->focusNext($key->shift, $wrapFocus) ? null : false;
        }

        $submission = $child->processKey($key, true);
        if (false !== $submission) {
            return $submission;
        }

        return 'up' === $key->phase ? false : ($this->scrollKeyboard($key, $element) ? null : false);
    }

    /** Returns whether the key opened or moved through the suggestions of a text field. */
    private function processSuggestionKey(\Dom\Element $element, KeyboardEvent $key, string $type): bool
    {
        if ('ArrowDown' === $key->key && $key->alt) {
            $this->showPicker($element);

            return true;
        }
        if ($this->picker()->isSuggestionPicker($element) && \in_array($key->key, ['ArrowUp', 'ArrowDown'], true)) {
            if (null !== $active = $this->picker()->moveSuggestion($element, 'ArrowUp' === $key->key)) {
                $this->invalidate();
                $this->revealSuggestion($element, $active);
            }

            return true;
        }
        if ('ArrowDown' === $key->key && 'number' !== $type) {
            $this->showPicker($element);

            return true;
        }

        return false;
    }

    /** Returns whether the key opened, moved through or picked from a drop-down, or selected options of a list box. */
    private function processSelectKey(\Dom\Element $element, KeyboardEvent $key): bool
    {
        if (!SelectOptions::isListBox($element)) {
            $open = $this->topLayer->has($element);
            if (\in_array($key->key, ['Enter', 'Space', ' '], true)) {
                if ($open) {
                    if ($element->hasAttribute('multiple')) {
                        // Toggles the option and closes the picker, as a click on it does
                        if (null !== $option = $this->picker()->activeOption($element)) {
                            $this->activate($option);
                        }
                        if ($this->containsElement($element) && $this->topLayer->has($element)) {
                            $this->hidePicker($element);
                        }

                        return true;
                    }
                    if (null !== $option = $this->picker()->activeOption($element)) {
                        $this->setSelectedOptions($element, [$option]);
                    }
                    if (!$this->containsElement($element)) {
                        return true;
                    }
                    $this->hidePicker($element);
                } else {
                    $this->showPicker($element);
                }

                return true;
            }
            if (!$open && 'ArrowDown' === $key->key) {
                $this->showPicker($element);

                return true;
            }
            if ($open && \in_array($key->key, ['ArrowUp', 'ArrowDown', 'Home', 'End', 'PageUp', 'PageDown', 'ArrowLeft', 'ArrowRight'], true)) {
                if (null !== $option = $this->picker()->moveOption($element, $key->key, $this->render(...))) {
                    $this->invalidate();
                    $this->revealPickerOption($element, $option);
                }

                return true;
            }
        }
        if ($element->hasAttribute('multiple') && \in_array($key->key, ['Space', ' '], true)) {
            $options = SelectOptions::options($element);
            $active = $this->picker()->activeOption($element) ?? ($this->form->selectedOptions($element)[0] ?? ($options[0] ?? null));
            if (null !== $active && \in_array($active, $options, true)) {
                $this->activate($active);
            }

            return true;
        }
        if (\in_array($key->key, ['ArrowUp', 'ArrowDown', 'Home', 'End'], true) || SelectOptions::isListBox($element) && \in_array($key->key, ['PageUp', 'PageDown', 'ArrowLeft', 'ArrowRight'], true)) {
            $this->moveSelection($element, $key);

            return true;
        }

        return false;
    }

    private function moveSelection(\Dom\Element $element, KeyboardEvent $key): void
    {
        $options = SelectOptions::options($element);
        if ($options) {
            $selectedOptions = $this->form->selectedOptions($element);
            $active = $this->picker()->activeOption($element) ?? ($selectedOptions[0] ?? null);
            $index = array_search($active, $options, true);
            if (false === $index && !$element->hasAttribute('multiple') && null !== $active && $element->contains($active) && $selectedOptions && \in_array($key->key, ['ArrowUp', 'ArrowDown'], true)) {
                $adjacent = null;
                $direction = 'ArrowUp' === $key->key ? \Dom\Node::DOCUMENT_POSITION_PRECEDING : \Dom\Node::DOCUMENT_POSITION_FOLLOWING;
                foreach ($options as $candidateIndex => $option) {
                    if ($active->compareDocumentPosition($option) & $direction) {
                        $adjacent = $candidateIndex;
                        if ('ArrowDown' === $key->key) {
                            break;
                        }
                    }
                }
                if (null === $adjacent) {
                    return;
                }
                $index = 'ArrowUp' === $key->key ? $adjacent + 1 : $adjacent - 1;
            }
            $index = false === $index ? 0 : $index;
            if (!$element->hasAttribute('multiple') && !$selectedOptions && \in_array($key->key, ['ArrowUp', 'ArrowDown'], true)) {
                $index = 'ArrowUp' === $key->key ? \count($options) : -1;
            }
            $index = match ($key->key) {
                'Home' => 0,
                'End' => \count($options) - 1,
                'ArrowUp' => max(0, $index - 1),
                'PageUp', 'ArrowLeft' => $this->picker()->pageOptionIndex($element, $options, $index, true, false, $this->render()),
                'PageDown', 'ArrowRight' => $this->picker()->pageOptionIndex($element, $options, $index, false, false, $this->render()),
                default => min(\count($options) - 1, $index + 1),
            };
            $this->picker()->setActiveOption($element, $options[$index]);
            $this->invalidate();
            if (!$element->hasAttribute('multiple') || $key->shift) {
                $selected = $element->hasAttribute('multiple') && $key->shift ? $this->form->selectedOptions($element) : [];
                if (!\in_array($options[$index], $selected, true)) {
                    $selected[] = $options[$index];
                }
                $this->setSelectedOptions($element, $selected);
            }
            if ($this->containsElement($element) && $this->containsElement($options[$index]) && $element->contains($options[$index])) {
                $this->scrollIntoView($options[$index]);
            }
        }
    }

    /** Submits the form of a field on Enter through its default button, unless several fields block implicit submission. */
    private function submitImplicitly(\Dom\Element $form): ?FormSubmission
    {
        $buttons = Submission::defaultButtons(Submission::controls($form, 'button, input'));
        if (null !== $button = $buttons['buttons'][spl_object_id($form)] ?? null) {
            return ControlState::isDisabled($button) ? null : $this->activateElement($button, null, null, false);
        }
        $blocking = 0;
        foreach (Submission::controls($form, 'input') as $field) {
            if (Submission::blocksImplicitSubmission($field) && ++$blocking > 1) {
                return null;
            }
        }

        return $this->submit($form);
    }

    private function stepRange(\Dom\Element $element, KeyboardEvent $key): void
    {
        $model = NumericControl::range($element, $this->getValue($element));
        $direction = \in_array($key->key, ['ArrowDown', 'ArrowLeft', 'PageDown'], true) ? -1 : 1;
        if (\in_array($key->key, ['ArrowLeft', 'ArrowRight'], true) && 'rtl' === ($this->render()->getComputedStyle($element)['direction'] ?? 'ltr')) {
            $direction *= -1;
        }
        $step = $model['step'] ?: $model['max'] / 100 - $model['min'] / 100;
        $amount = \in_array($key->key, ['PageUp', 'PageDown'], true) ? max($step, $model['max'] / 10 - $model['min'] / 10) : $step;
        $value = match ($key->key) {
            'Home' => $model['min'],
            'End' => $model['max'],
            default => $model['value'] + $direction * $amount,
        };
        if (is_finite($value)) {
            $value = NumberStepper::constrain($value, $model['min'], $model['max'], $model['step'], $model['base']);
            if ($value !== $model['value']) {
                $this->handleTextInput(NumberStepper::format($value, $model['step'], $model['base']));
                $this->dispatchRangeChange($element);
            }
        }
    }

    private function stepNumber(\Dom\Element $element, KeyboardEvent $key): void
    {
        $min = is_numeric($element->getAttribute('min')) ? (float) $element->getAttribute('min') : null;
        $max = is_numeric($element->getAttribute('max')) ? (float) $element->getAttribute('max') : null;
        $original = $this->getValue($element);
        $current = is_numeric($original) ? (float) $original : 0.0;
        $step = is_numeric($element->getAttribute('step')) && (float) $element->getAttribute('step') > 0 ? (float) $element->getAttribute('step') : 1.0;
        $base = $min ?? (is_numeric($element->getAttribute('value')) ? (float) $element->getAttribute('value') : 0.0);
        $value = NumberStepper::next($current, $step, $min, $max, 'ArrowUp' === $key->key ? 1 : -1, $base);
        if (null !== $value && $value !== $current) {
            $this->setTextValue($element, NumberStepper::format($value, $step, $base), true, false);
            $this->dispatch(new DocumentEvent('change', $element));
        }
    }

    private function moveRadio(\Dom\Element $element, KeyboardEvent $key): void
    {
        $group = array_values(array_filter(FormState::radioGroup($element) ?? [], static fn (\Dom\Element $radio): bool => !ControlState::isDisabled($radio)));
        if ($group) {
            $index = array_search($element, $group, true);
            $index = ((false === $index ? 0 : $index) + (\in_array($key->key, ['ArrowLeft', 'ArrowUp'], true) ? -1 : 1) + \count($group)) % \count($group);
            $this->activate($group[$index]);
        }
    }

    private function pageTextarea(\Dom\Element $element, KeyboardEvent $key): void
    {
        $editor = $this->form->editor($element);
        $before = $editor->getSelection();
        $result = $this->render();
        $height = $result->getScrollGeometry($element)?->port->height ?? ($result->getBounds($element)[0]->height ?? 0.0);
        $fontMetrics = $this->context->textMeasurer->measure('M', $this->context->defaultFont);
        $row = $fontMetrics->ascent + $fontMetrics->descent;
        $pages = $row > 0 ? $height / $row : 1.0;
        $lines = $pages >= \PHP_INT_MAX ? \PHP_INT_MAX : max(1, (int) floor($pages));
        $editor->moveLines('PageUp' === $key->key ? -$lines : $lines, $key->shift);
        if ($before !== $editor->getSelection()) {
            $this->invalidate();
            if ($this->containsElement($element)) {
                $this->dispatch(new DocumentEvent('selectionchange', $element));
            }
        }
        if ($this->containsElement($element) && !$this->isBlocked($element)) {
            $this->revealCaret($element);
        }
    }

    private function editText(\Dom\Element $element, KeyboardEvent $key): void
    {
        $editor = $this->form->editor($element);
        $before = $editor->getSelection();
        $maxLength = trim($element->getAttribute('maxlength') ?? '');
        $edited = $editor->key($key, 'textarea' === $element->localName, $element->hasAttribute('readonly'), ctype_digit($maxLength) ? (int) $maxLength : null);
        if ($edited) {
            $this->invalidate();
            $this->form->commitEditor($element, $editor);
            $this->dispatch(new DocumentEvent('input', $element, ['value' => $this->form->value($element)]));
        }
        if ($before !== $editor->getSelection()) {
            $this->invalidate();
            if ($this->containsElement($element)) {
                $this->dispatch(new DocumentEvent('selectionchange', $element));
            }
        }
        if ($edited) {
            $this->refreshSuggestionPicker($element);
        }
        if (($edited || $before !== $editor->getSelection()) && $this->containsElement($element) && $this->getFocusedElement() === $element && !$this->isBlocked($element)) {
            $this->revealCaret($element);
        }
    }

    /** @return array{bool, float, float} Changed offsets and unconsumed axis deltas. */
    private function wheel(WheelEvent $wheel): array
    {
        if (0.0 === $wheel->deltaX && 0.0 === $wheel->deltaY || $wheel->x < 0 || $wheel->y < 0 || $wheel->x >= $this->context->width || $wheel->y >= $this->context->height) {
            return [false, 0.0, 0.0];
        }
        $result = $this->render();
        // Over the canvas, past every box, the wheel scrolls the viewport
        $target = $result->getElementAt($wheel->x, $wheel->y) ?? $this->document->documentElement;
        if (null === $target || $this->isBlocked($target)) {
            return [false, $wheel->deltaX, $wheel->deltaY];
        }
        $changed = false;
        $deltaX = $wheel->deltaX;
        $deltaY = $wheel->deltaY;
        if (isset($this->embedded[$target]) && null !== $point = $result->getContentPoint($target, $wheel->x, $wheel->y)) {
            [$changed, $deltaX, $deltaY] = $this->embedded[$target]['session']->wheel(new WheelEvent($point[0], $point[1], $deltaX, $deltaY));
        } else {
            $this->dispatch($event = new DocumentEvent('wheel', $target, ['wheel' => $wheel]));
            if ($event->isDefaultPrevented() || !$this->containsElement($target) || $this->isBlocked($target)) {
                return [false, 0.0, 0.0];
            }
        }
        if ($this->picker()->isSuggestionPicker($target) && $this->eligibleSuggestionInput($target)) {
            $result = $this->render();
            $choice = $result->getHitWitness($wheel->x, $wheel->y)['suggestion'] ?? null;
            $geometry = $result->getScrollGeometry($target, 'picker');
            if (\is_string($choice) && \in_array($choice, $this->picker()->suggestionMatches($target), true) && null !== $geometry) {
                $offset = max(0.0, min($geometry->maxY, $geometry->offsetY + $deltaY));
                $consumed = $offset - $geometry->offsetY;
                if (0.0 !== $consumed) {
                    $this->picker()->setScroll($target, $offset);
                    $this->invalidate();
                    $deltaY -= $consumed;
                    $changed = true;
                }
            }
        }
        [$scrolled, $deltaX, $deltaY] = $this->scrollChain($target, $deltaX, $deltaY);

        return [$changed || $scrolled, $deltaX, $deltaY];
    }

    private function scrollKeyboard(KeyboardEvent $key, ?\Dom\Element $target = null): bool
    {
        if ($key->control || $key->alt || $key->meta || $key->shift || !\in_array($key->key, ['PageUp', 'PageDown', 'ArrowLeft', 'ArrowRight'], true)) {
            return false;
        }
        $vertical = \in_array($key->key, ['PageUp', 'PageDown'], true);
        $direction = \in_array($key->key, ['PageUp', 'ArrowLeft'], true) ? -1.0 : 1.0;
        if (null === $target) {
            $result = $this->render();
            $axis = $vertical ? 'y' : 'x';
            // The first port that can move along the axis: the viewport comes first, though a page that fits leaves the keys to the ports inside it
            foreach ($this->composition->elements('*') as $element) {
                if (null !== ($geometry = $result->getScrollGeometry($element)) && ($vertical ? $geometry->maxY : $geometry->maxX - $geometry->minX) > 0 && \in_array($this->scrollOverflow($element, $result, $axis), ['auto', 'scroll'], true) && $this->interactionVisible($element, $result) && !$this->isBlocked($element)) {
                    $target = $element;
                    break;
                }
            }
        }

        if (null === $target) {
            return false;
        }
        [$changed, $remainingX, $remainingY] = $this->scrollChain($target, $vertical ? 0.0 : $direction, $vertical ? $direction : 0.0, true);

        return $changed || 0.0 === ($vertical ? $remainingY : $remainingX);
    }

    private function revealCaret(\Dom\Element $element): void
    {
        for ($container = $element; null !== $container; $container = $this->tree->parent($container)) {
            if (!$this->containsElement($element) || !$this->containsElement($container)) {
                break;
            }
            if (null !== $offset = $this->render()->getScrollOffsetToReveal($element, $container, true)) {
                $this->scroll($container, $offset[0], $offset[1]);
            }
        }
        if (null !== $this->link->owner) {
            $this->revealEmbeddedBounds($this->render()->getViewportBounds($element, null, true));
        }
    }

    /** @return array{bool, float, float} */
    private function scrollChain(\Dom\Element $target, float $deltaX, float $deltaY, bool $keyboard = false): array
    {
        $changed = false;
        for ($container = $target; null !== $container && (0.0 !== $deltaX || 0.0 !== $deltaY); $container = $this->tree->parent($container)) {
            if (!$this->containsElement($container) || $this->isBlocked($container)) {
                break;
            }
            $result = $this->render();
            $geometry = $result->getScrollGeometry($container);
            if (null === $geometry) {
                continue;
            }
            $style = $result->getComputedStyle($container);
            $offset = [$geometry->offsetX, $geometry->offsetY];
            $before = $offset;
            foreach (['x' => &$deltaX, 'y' => &$deltaY] as $axis => &$delta) {
                if (0.0 === $delta || ('x' === $axis ? $geometry->port->width : $geometry->port->height) <= 0 || !\in_array($this->scrollOverflow($container, $result, $axis), ['auto', 'scroll'], true)) {
                    continue;
                }
                $index = 'x' === $axis ? 0 : 1;
                $maximum = 'x' === $axis ? $geometry->maxX : $geometry->maxY;
                $amount = $keyboard ? $delta * $this->keyboardScrollStep($geometry, 'y' === $axis) : $delta;
                $offset[$index] = max('x' === $axis ? $geometry->minX : 0.0, min($maximum, $offset[$index] + $amount));
                if ($offset[$index] !== $before[$index] || \in_array($style['overscroll-behavior-'.$axis] ?? $style['overscroll-behavior'] ?? 'auto', ['contain', 'none'], true)) {
                    $delta = 0.0;
                }
            }
            unset($delta);
            if ($offset !== $before) {
                $this->requestScroll($container, $offset[0], $offset[1], $keyboard);
                $changed = true;
            } elseif (!$keyboard && $this->scrolling->cancelSmooth($container)) {
                $this->invalidate();
                $changed = true;
            }
        }

        return [$changed, $deltaX, $deltaY];
    }

    /**
     * The overflow along an axis that user scrolling follows: the root element scrolls the viewport, with the overflow
     * that propagates to it, and the body whose overflow went there scrolls nothing itself.
     */
    private function scrollOverflow(\Dom\Element $element, RenderingResult $result, string $axis): string
    {
        $root = $element->ownerDocument->documentElement;
        if (null !== $root && ($element === $root || 'body' === $element->localName)) {
            $body = ComputedValues::viewportBody($root);
            if ($element === $root || $element === $body) {
                $bodyStyle = null === $body ? null : $result->getComputedStyle($body);
                [$x, $y, $fromBody] = ComputedValues::viewportOverflow($result->getComputedStyle($root), null === $bodyStyle || \in_array($bodyStyle['display'] ?? 'inline', ['none', 'contents'], true) ? null : $bodyStyle);
                if ($element === $root) {
                    return 'x' === $axis ? $x : $y;
                }
                if ($fromBody) {
                    return 'visible';
                }
            }
        }
        $style = $result->getComputedStyle($element);

        return $style['overflow-'.$axis] ?? $style['overflow'] ?? 'visible';
    }

    private function keyboardScrollStep(ScrollGeometry $geometry, bool $vertical): float
    {
        $metrics = $this->context->textMeasurer->measure('M', $this->context->defaultFont);
        $unit = $vertical ? $metrics->ascent + $metrics->descent : $metrics->width;
        $extent = $vertical ? $geometry->port->height : $geometry->port->width;
        $step = $vertical ? max($unit, $extent - $unit) : max($unit, min(4 * $unit, $extent / 4));

        return max(0.0, $this->context->layoutMetrics?->constrainLength($step, 'keyboard-scroll-step', $vertical) ?? $step);
    }

    private function invokeCommand(\Dom\Element $source): void
    {
        $target = TreeScope::getElementById($source, $source->getAttribute('commandfor'));
        if (null === $target) {
            return;
        }
        $command = $source->getAttribute('command') ?? '';
        $custom = str_starts_with($command, '--');
        if (!$custom && !\in_array($command = strtolower($command), ['show-modal', 'close', 'request-close', 'show-popover', 'hide-popover', 'toggle-popover'], true)) {
            return;
        }
        $this->dispatch($event = new DocumentEvent('command', $target, ['command' => $command, 'source' => $source]));
        if ($custom || $event->isDefaultPrevented() || !$this->containsElement($target) || !$this->containsElement($source) || ControlState::isDisabled($source) || $this->isBlocked($source)) {
            return;
        }
        if ('dialog' === $target->localName) {
            match ($command) {
                'show-modal' => $this->showModal($target),
                'close' => $this->close($target),
                'request-close' => $this->requestClose($target),
                default => null,
            };
        }
        if ($target->hasAttribute('popover')) {
            match ($command) {
                'show-popover' => $this->openPopover($target, $source),
                'hide-popover' => $this->hidePopover($target),
                'toggle-popover' => $this->topLayer->has($target) ? $this->hidePopover($target) : $this->openPopover($target, $source),
                default => null,
            };
        }
    }

    private function revealPickerOption(\Dom\Element $select, \Dom\Element $option): void
    {
        if ($this->picker()->revealOption($select, $option, $this->render())) {
            $this->invalidate();
        }
    }

    private function dispatchRangeChange(\Dom\Element $range, ?string $previousValue = null): void
    {
        if (!$this->containsElement($range) || ControlState::isDisabled($range) || $this->isBlocked($range) || $range->hasAttribute('readonly') || 'range' !== strtolower($range->getAttribute('type') ?? '')) {
            return;
        }
        if (null !== $previousValue && $previousValue === $this->getValue($range)) {
            return;
        }
        $this->dispatch(new DocumentEvent('change', $range));
    }

    /**
     * @return array{connected: bool, open: bool, popover: bool, layered: bool}
     */
    private function overlayState(\Dom\Element $element): array
    {
        $connected = $this->containsElement($element);

        return [
            'connected' => $connected,
            'open' => $connected && $element->hasAttribute('open'),
            'popover' => $connected && $element->hasAttribute('popover'),
            'layered' => $connected && $this->topLayer->has($element),
        ];
    }

    /**
     * @return array{connected: bool, open: bool, popover: bool, layered: bool}|null the current state after listeners, or null when the transition was rejected
     */
    private function beforeToggle(\Dom\Element $element, bool $opening): ?array
    {
        if (!$this->topLayer->beginTransition($element)) {
            return null;
        }
        try {
            $this->dispatch($event = new DocumentEvent('beforetoggle', $element, ['oldState' => $opening ? 'closed' : 'open', 'newState' => $opening ? 'open' : 'closed']));

            return $opening && $event->isDefaultPrevented() ? null : $this->overlayState($element);
        } finally {
            $this->topLayer->endTransition($element);
        }
    }

    private function openDialog(\Dom\Element $dialog, bool $modal): void
    {
        $this->assertDialog($dialog);
        if (!$this->containsElement($dialog)) {
            throw new InvalidArgumentException('The dialog must be connected.');
        }
        if ($this->topLayer->isModal($dialog) || !$modal && $dialog->hasAttribute('open')) {
            return;
        }
        $wasOpen = $dialog->hasAttribute('open');
        if (!$wasOpen) {
            if (null === ($state = $this->beforeToggle($dialog, true)) || !$state['connected'] || $state['open']) {
                return;
            }
        }
        $previous = $this->getFocusedElement();
        $dialog->setAttribute('open', '');
        if ($modal) {
            $this->topLayer->markModal($dialog, $previous);
            $this->removeLayer($dialog);
            $this->topLayer->push($dialog);
        }
        $this->topLayer->registerCloseWatcher($dialog, true);
        foreach (array_reverse($this->topLayer->all()) as $open) {
            if ($open !== $dialog && $this->containsElement($open) && $open->hasAttribute('popover') && !$this->topLayer->isModal($open) && 'manual' !== TopLayer::popoverMode($open) && !$this->tree->contains($open, $dialog)) {
                $this->hidePopover($open);
            }
        }
        if (!$this->containsElement($dialog) || !$dialog->hasAttribute('open')) {
            $this->topLayer->forgetCloseWatcher($dialog);

            return;
        }
        $this->invalidate();
        $target = $dialog->querySelector('[autofocus]:not([disabled]), input:not([type="hidden"]):not([disabled]), button:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href], [tabindex]');
        $autofocus = $dialog->querySelector('[autofocus]:not([disabled])');
        $target = $autofocus ?? $target ?? $dialog;
        if (!ControlState::isDisabled($target) && !$this->isBlocked($target)) {
            $this->focus($target);
        }
        if (!$wasOpen) {
            $this->dispatch(new DocumentEvent('toggle', $dialog, ['oldState' => 'closed', 'newState' => 'open']));
        }
    }

    private function assertDialog(\Dom\Element $dialog): void
    {
        if (!$this->containsElement($dialog) || 'dialog' !== $dialog->localName) {
            throw new InvalidArgumentException('The target must be a dialog in this document.');
        }
    }

    private function embeddedConnected(): bool
    {
        if (null === $this->link->owner) {
            return true;
        }
        $host = $this->link->host;

        return null !== $host && $this->link->owner->containsElement($host) && $host->ownerDocument === $this->link->owner->document && ($this->link->owner->embedded[$host]['session'] ?? null) === $this && $this->link->owner->embedded[$host]['attributes'] === self::embeddedSourceSignature($host) && !$this->link->owner->isBlocked($host);
    }

    private function isBlocked(\Dom\Element $element, ?\Dom\Element $mapImage = null, ?RenderingResult $result = null): bool
    {
        if (self::isHtmlArea($element)) {
            if (null !== $mapImage && (!$this->containsElement($mapImage) || !\in_array($element, Html\ImageMap::areas($mapImage), true))) {
                return true;
            }
            if (null === $element = $mapImage ?? Html\ImageMap::image($element)) {
                return true;
            }
        }

        return !$this->embeddedConnected() || $this->tree->isInert($element, $result) || null !== ($modal = $this->topLayer->activeModal()) && !$this->tree->contains($modal, $element);
    }

    private function dismissOutside(?\Dom\Element $target): bool
    {
        $target = self::mapTarget($target);
        foreach (array_reverse($this->topLayer->all()) as $layer) {
            if (null !== $target && $this->tree->contains($layer, $target)) {
                break;
            }
            if ($this->picker()->isPickerLayer($layer)) {
                $this->hidePicker($layer);

                continue;
            }
            if ($this->topLayer->isModal($layer)) {
                if ('any' === strtolower($layer->getAttribute('closedby') ?? '')) {
                    $this->requestClose($layer);
                }

                return true;
            }
            if ('manual' !== TopLayer::popoverMode($layer) && (null === $target || null === $layer->id || $target->getAttribute('popovertarget') !== $layer->id)) {
                $this->hidePopover($layer);
            }
        }

        return false;
    }

    private function dismissLayer(): bool
    {
        $this->topLayer->pruneCloseWatchers();
        $this->topLayer->rememberOpenDialogs();
        foreach ($this->topLayer->closeWatchersFromTop() as [$layer, $isDialog]) {
            if (true === $isDialog) {
                $modal = $this->topLayer->isModal($layer);
                $mode = strtolower($layer->getAttribute('closedby') ?? '');
                $close = $modal ? 'none' !== $mode : \in_array($mode, ['any', 'closerequest'], true);
                if ($close) {
                    $this->requestClose($layer);
                }

                return $modal || $close;
            }
            if ($this->picker()->isPickerLayer($layer)) {
                $this->hidePicker($layer);

                return true;
            }
            if ('manual' !== TopLayer::popoverMode($layer)) {
                $this->hidePopover($layer);

                return true;
            }
        }

        return false;
    }

    private function removeLayer(\Dom\Element $element): void
    {
        $this->topLayer->remove($element);
        $this->picker()->forgetLayer($element);
        $this->invalidate();
    }

    private function isInterested(\Dom\Element $element): bool
    {
        return $this->containsElement($element) && (null !== $this->focused && $this->containsElement($this->focused) && $this->tree->contains($element, $this->focused) || null !== $this->hovered && $this->containsElement($this->hovered) && $this->tree->contains($element, $this->hovered));
    }

    private function updateInterest(): void
    {
        if ($this->updatingInterest) {
            return;
        }
        $this->updatingInterest = true;
        try {
            $active = new \SplObjectStorage();
            $wanted = new \SplObjectStorage();
            foreach ($this->composition->elements('[interestfor]') as $invoker) {
                if (!$this->isInterested($invoker) || $this->isBlocked($invoker)) {
                    continue;
                }
                $target = TreeScope::getElementById($invoker, trim($invoker->getAttribute('interestfor')));
                if (null === $target || !$target->hasAttribute('popover') || $target === $invoker || $this->isBlocked($target)) {
                    continue;
                }
                $active[$invoker] = $target;
                if ($this->topLayer->interestTarget($invoker) !== $target && !$this->topLayer->has($target)) {
                    $this->showPopover($target);
                }
                if ($this->containsElement($target) && $this->topLayer->has($target)) {
                    $this->topLayer->showInterest($target, $invoker);
                    if ($this->isInterested($invoker)) {
                        $wanted[$target] = true;
                    }
                }
            }
            $this->topLayer->setInterestTargets($active);
            $kept = new \SplObjectStorage();
            foreach ($this->topLayer->interestPopovers() as $target) {
                if (!$this->containsElement($target) || !$target->hasAttribute('popover')) {
                    continue;
                }
                if (!isset($wanted[$target]) && !$this->isInterested($target)) {
                    $this->hidePopover($target);
                }
                if ($this->topLayer->has($target)) {
                    $anchor = $this->topLayer->interestAnchor($target);
                    $kept[$target] = null !== $anchor && $this->containsElement($anchor) ? $anchor : null;
                }
            }
            $this->topLayer->keepInterest($kept);
        } finally {
            $this->updatingInterest = false;
        }
    }

    private function pruneLayers(): void
    {
        $this->topLayer->pruneModalFocus();
        foreach ($this->topLayer->all() as $layer) {
            if ($this->picker()->isSuggestionPicker($layer)) {
                if (!$this->picker()->refreshSuggestionLayer($layer, $this->eligibleSuggestionInput($layer))) {
                    $this->removeLayer($layer);
                }

                continue;
            }
            if (!$this->containsElement($layer) || ('select' === $layer->localName ? (ControlState::isDisabled($layer) || SelectOptions::isListBox($layer)) : ($this->topLayer->isModal($layer) ? !$layer->hasAttribute('open') : !$layer->hasAttribute('popover')))) {
                $this->topLayer->forgetModal($layer);
                $this->picker()->close($layer);
                $this->removeLayer($layer);
            }
        }
        $this->topLayer->pruneCloseWatchers();
    }

    private function activationTarget(\Dom\Element $element): \Dom\Element
    {
        if (Namespaces::HTML === $element->namespaceURI && 'details' === $element->localName && null === $this->summary($element)) {
            return $element;
        }

        return $element->closest('a[href], area[href], button, input, textarea, select, label, summary, option') ?? $element;
    }

    private function rangeAt(\Dom\Element $element, float $x): void
    {
        $result = $this->render();
        $bounds = $result->getBounds($element, 'track')[0] ?? $result->getBounds($element)[0] ?? null;
        if (null === $bounds || $bounds->width <= 0) {
            return;
        }
        $travel = $this->context->layoutMetrics?->constrainLength($bounds->width, 'range-travel-width', false) ?? $bounds->width;
        if (!is_finite($travel) || $travel < 0) {
            throw new InvalidArgumentException('Range travel must be finite and nonnegative.');
        }
        if (0.0 === $travel) {
            return;
        }
        $fraction = max(0.0, min(1.0, ($x - $bounds->x) / $travel));
        if ('rtl' === ($result->getComputedStyle($element)['direction'] ?? 'ltr')) {
            $fraction = 1 - $fraction;
        }
        $model = NumericControl::range($element, $this->getValue($element));
        $value = NumberStepper::constrain($model['min'] * (1 - $fraction) + $model['max'] * $fraction, $model['min'], $model['max'], $model['step'], $model['base']);
        if ($value !== $model['value']) {
            $this->handleTextInput(NumberStepper::format($value, $model['step'], $model['base']));
        }
    }

    private function setSelectedOptions(\Dom\Element $select, array $options, bool $dispatch = true): void
    {
        $this->form->setSelectedOptions($select, $options);
        $this->invalidate();
        if ($dispatch) {
            $this->form->markInteracted($select);
            $this->events()->dispatchSource(new DocumentEvent('change', $select, ['values' => $this->getSelectedValues($select)]));
        }
    }

    private function summary(\Dom\Element $details): ?\Dom\Element
    {
        return Html\Details::summary($details);
    }

    private function updatePointer(?\Dom\Element $element): void
    {
        if ($this->hovered !== $element) {
            $this->hovered = $element;
            $this->invalidate();
        }
        $this->updateInterest();
    }

    private function activateScrollControl(array $control): bool
    {
        $element = $control['element'];
        $direction = $control['action'];
        if ('marker' === $direction) {
            $target = $control['target'];
            if (!$this->containsElement($element) || !$this->containsElement($target) || $this->isBlocked($element) || $this->isBlocked($target) || !$this->tree->contains($element, $target)) {
                return false;
            }
            $this->dispatch($event = new DocumentEvent('click', $target, ['scroll-marker' => $element]));
            if ($event->isDefaultPrevented() || !$this->containsElement($element) || !$this->containsElement($target) || $this->isBlocked($element) || $this->isBlocked($target) || !$this->tree->contains($element, $target) || null === $offset = $this->render()->getScrollOffsetToReveal($target, $element, false, ['start', 'start'])) {
                return false;
            }
            $this->scroll($element, $offset[0], $offset[1]);

            return true;
        }
        if (!$this->containsElement($element) || $this->isBlocked($element) || !Html\ScrollControls::available($this->render()->getScrollGeometry($element), $direction)) {
            return false;
        }
        $this->dispatch($event = new DocumentEvent('click', $element, ['scroll-button' => $direction]));
        if ($event->isDefaultPrevented() || !$this->containsElement($element) || $this->isBlocked($element) || null === $geometry = $this->render()->getScrollGeometry($element)) {
            return false;
        }
        $vertical = \in_array($direction, ['up', 'down'], true);
        $page = Html\ScrollControls::pageSize($vertical ? $geometry->port->height : $geometry->port->width);
        $page = $this->context->layoutMetrics?->constrainLength($page, 'scroll-control-page', $vertical) ?? $page;
        $sign = \in_array($direction, ['up', 'left'], true) ? -1 : 1;
        $this->scroll($element, $geometry->offsetX + ($vertical ? 0.0 : $sign * $page), $geometry->offsetY + ($vertical ? $sign * $page : 0.0));

        return true;
    }

    private function activateElement(\Dom\Element $element, ?float $x, ?float $y, bool $focus, ?\Dom\Element $mapImage = null, bool $physical = false): ?FormSubmission
    {
        $point = null === $x ? $this->activationPoint : [$x, $y];
        $this->activationPoint = null;
        if ((null === $x) !== (null === $y) || null !== $x && (!is_finite($x) || !is_finite($y))) {
            if (!($focus ? $this->containsElement($element) : $this->composition->ownsSourceNode($element)) || ControlState::isDisabled($element) || $this->isBlocked($element, $mapImage)) {
                return null;
            }
            $target = $this->activationTarget($element);
            if (ControlState::isDisabled($target) || $this->isBlocked($target, $mapImage)) {
                return null;
            }
            throw new InvalidArgumentException('Pointer activation requires two finite document coordinates.');
        }
        $result = $this->render();
        if (!($focus ? $this->containsElement($element) : $this->composition->ownsSourceNode($element)) || (ControlState::isDisabled($element) || $this->isBlocked($element, $mapImage, $result))) {
            return null;
        }
        $origin = $element;
        $element = $this->activationTarget($element);
        if (ControlState::isDisabled($element) || $this->isBlocked($element, $mapImage, $result)) {
            return null;
        }
        $type = strtolower($element->getAttribute('type') ?? 'text');
        $imagePoint = null !== $point && 'input' === $element->localName && 'image' === $type ? $result->getContentPoint($element, $point[0], $point[1], true) : null;
        if (null !== $x && ControlState::isTextControl($element, $type)) {
            $this->focus($element);
            $result = $this->render();
            $position = $result->getTextPosition($element, $x, $y);
            if ($this->getFocusedElement() === $element && ($focus ? $this->containsElement($element) : $this->composition->ownsSourceNode($element)) && !(ControlState::isDisabled($element) || $this->isBlocked($element, $mapImage, $result)) && null !== $position) {
                $this->setTextSelection($element, $position, $position);
            }
        }
        if (Namespaces::HTML === $element->namespaceURI && 'input' === $element->localName && \in_array($type, ['checkbox', 'radio'], true)) {
            return $this->activateCheckable($origin, $element, $focus, $physical);
        }
        $labelDetails = 'label' === $element->localName && null !== ($details = $origin->closest('details')) && Namespaces::HTML === $details->namespaceURI && $element->contains($details);
        $event = new DocumentEvent('click', $origin);
        $focus ? $this->dispatch($event) : $this->events()->dispatchSource($event);
        if ($event->isDefaultPrevented()) {
            return null;
        }
        $result = $this->render();
        if (!($focus ? $this->containsElement($element) : $this->composition->ownsSourceNode($element)) || ControlState::isDisabled($element) || $this->isBlocked($element, $mapImage, $result)) {
            return null;
        }
        if ('label' === $element->localName) {
            if ($labelDetails) {
                return null;
            }
            $id = $element->getAttribute('for');
            $control = null !== $id ? TreeScope::getElementById($element, $id) : $element->querySelector('button, input:not([type="hidden"]), select, textarea');
            if (null !== $control && \in_array($control->localName, ['button', 'input', 'select', 'textarea'], true)) {
                if ($physical) {
                    if ($control->matches(self::FOCUS_CANDIDATES) && $this->focusCandidate($control, $this->render())) {
                        $this->focus($control);
                    }

                    return $this->activateElement($control, null, null, true, null, true);
                }

                return $this->activate($control);
            }

            return null;
        }
        if ('option' === $element->localName && null !== $select = $element->closest('select')) {
            if (!ControlState::isDisabled($select) && !$this->isBlocked($select) && \in_array($element, SelectOptions::options($select), true)) {
                if (SelectOptions::isListBox($select)) {
                    $this->picker()->setActiveOption($select, $element);
                }
                $options = $this->form->selectedOptions($select);
                $options = $select->hasAttribute('multiple') ? (\in_array($element, $options, true) ? array_values(array_filter($options, static fn (\Dom\Element $option): bool => $option !== $element)) : [...$options, $element]) : [$element];
                $this->setSelectedOptions($select, $options);
                if (!$this->containsElement($select)) {
                    return null;
                }
                $this->hidePicker($select);
                if ($this->containsElement($select) && !ControlState::isDisabled($select) && !$this->isBlocked($select)) {
                    $this->focus($select);
                }
            }

            return null;
        }
        if ($focus && !$physical && (null === $mapImage || !$this->isBlocked($element, null, $result))) {
            $this->focus($element);
        }
        $result = $this->render();
        if ($focus && !$physical && null === $mapImage && $this->getFocusedElement() !== $element || !($focus ? $this->containsElement($element) : $this->composition->ownsSourceNode($element)) || (ControlState::isDisabled($element) || $this->isBlocked($element, $mapImage, $result))) {
            return null;
        }
        if ('select' === $element->localName && !SelectOptions::isListBox($element)) {
            $this->topLayer->has($element) ? $this->hidePicker($element) : $this->showPicker($element);

            return null;
        }
        if (\in_array($element->localName, ['a', 'area'], true) && '' !== $href = $element->getAttribute('href') ?? '') {
            if (str_starts_with(trim($href), '#')) {
                $this->navigate($href);
                $this->markVisited($href);
            } else {
                $href = Resource\UrlResolver::resolve($href, Resource\UrlResolver::baseOf($element));
                $this->dispatch($event = new DocumentEvent('link', $element, ['href' => $href, 'target' => $element->getAttribute('target'), 'download' => $element->getAttribute('download')]));
                if (!$event->isDefaultPrevented()) {
                    $this->markVisited($href);
                }
            }

            return null;
        }
        $details = 'summary' === $element->localName && 'details' === $element->parentElement?->localName ? $element->parentElement : ('details' === $element->localName && null === $this->summary($element) ? $element : null);
        if (null !== $details && ('details' === $element->localName || $this->summary($details) === $element)) {
            $wasOpen = $details->hasAttribute('open');
            if ($wasOpen) {
                $details->removeAttribute('open');
            } else {
                foreach (Html\Details::group($details) as $other) {
                    if ($other !== $details && $other->hasAttribute('open')) {
                        $other->removeAttribute('open');
                        $this->rememberDetails($other);
                        $this->events()->dispatchSource(new DocumentEvent('toggle', $other, ['open' => false, 'oldState' => 'open', 'newState' => 'closed']));
                        if (!$this->containsElement($details)) {
                            return null;
                        }
                    }
                }
                $details->setAttribute('open', '');
            }
            $this->rememberDetails($details);
            $open = $details->hasAttribute('open');
            $this->dispatch(new DocumentEvent('toggle', $details, ['open' => $open, 'oldState' => $wasOpen ? 'open' : 'closed', 'newState' => $open ? 'open' : 'closed']));

            return null;
        }
        $type = strtolower($element->getAttribute('type') ?? '');
        if ('input' === $element->localName && \in_array($type, ['checkbox', 'radio'], true) && ('checkbox' === $type || !$this->isChecked($element))) {
            $this->setChecked($element, 'radio' === $type || !$this->isChecked($element));
            $this->dispatchCheckedEvents($element);
        }

        return $this->activateDefaultBehavior($element, $type, $imagePoint);
    }

    private function openPopover(\Dom\Element $popover, ?\Dom\Element $source): void
    {
        if (!$this->containsElement($popover) || !$popover->hasAttribute('popover')) {
            throw new InvalidArgumentException('The popover must be a connected element with a popover attribute in this document.');
        }
        if ($this->topLayer->has($popover)) {
            return;
        }
        if (null === ($state = $this->beforeToggle($popover, true)) || !$state['connected'] || !$state['popover'] || $state['layered']) {
            return;
        }
        $mode = TopLayer::popoverMode($popover);
        foreach ($this->topLayer->all() as $open) {
            if ($open->hasAttribute('popover') && !$this->topLayer->isModal($open) && !$this->tree->contains($open, $popover) && ('auto' === $mode && \in_array(TopLayer::popoverMode($open), ['auto', 'hint'], true) || 'hint' === $mode && 'hint' === TopLayer::popoverMode($open))) {
                $this->hidePopover($open);
            }
        }
        $state = $this->overlayState($popover);
        if (!$state['connected'] || !$state['popover'] || $state['layered']) {
            return;
        }
        if (null !== $source && $this->containsElement($source) && TreeScope::root($source) === TreeScope::root($popover)) {
            $this->topLayer->setInvoker($popover, $source);
        }
        $this->topLayer->registerCloseWatcher($popover, false);
        $this->topLayer->push($popover);
        $this->invalidate();
        $this->dispatch(new DocumentEvent('toggle', $popover, ['oldState' => 'closed', 'newState' => 'open']));
    }

    private function rememberDetails(\Dom\Element $details): void
    {
        $this->detailsState[spl_object_id($details)] = [$details, $details->getAttribute('name'), $details->hasAttribute('open'), TreeScope::root($details)];
    }

    private function layoutContext(): RenderingContext
    {
        $context = $this->context;
        if (null === $context->hyphenator) {
            return $context;
        }
        $this->cachedHyphenator ??= new Hyphenation\CachedHyphenator($context->hyphenator);

        return $this->hyphenationContext ??= ContextVariants::hyphenated($context, $this->cachedHyphenator);
    }

    private function interactionVisible(\Dom\Element $element, RenderingResult $result): bool
    {
        if (\in_array($result->getComputedStyle($element)['visibility'] ?? 'visible', ['hidden', 'collapse'], true)) {
            return false;
        }
        for ($ancestor = $element; null !== $ancestor; $ancestor = $this->tree->parent($ancestor)) {
            $style = $result->getComputedStyle($ancestor);
            if ('none' === ($style['display'] ?? '') || 'collapse' === ($style['visibility'] ?? '') && \in_array($style['display'] ?? '', ['table-row', 'table-row-group', 'table-header-group', 'table-footer-group'], true)) {
                return false;
            }
        }

        return true;
    }

    private function setTextValue(\Dom\Element $element, string $text, bool $dispatch, bool $openSuggestions): void
    {
        if ($this->form->setText($element, $text, $dispatch)) {
            $this->invalidate();
        }
        if ($dispatch) {
            $this->form->markInteracted($element);
            $this->invalidate();
            $this->events()->dispatchSource(new DocumentEvent('input', $element, ['value' => $this->form->value($element)]));
        }
        if ($dispatch && $openSuggestions) {
            $this->refreshSuggestionPicker($element);
        }
    }

    private function eligibleSuggestionInput(\Dom\Element $input): bool
    {
        return $this->containsElement($input) && $this->picker()->hasSuggestionSource($input) && !$input->hasAttribute('readonly') && !ControlState::isDisabled($input) && !$this->isBlocked($input);
    }

    private function refreshSuggestionPicker(\Dom\Element $input): void
    {
        if ($this->focused !== $input || !$this->eligibleSuggestionInput($input)) {
            return;
        }
        if ($this->picker()->isSuggestionPicker($input)) {
            if (!$this->picker()->restartSuggestions($input)) {
                $this->hidePicker($input);
            } else {
                $this->invalidate();
            }
        } elseif ($this->picker()->suggestionMatches($input)) {
            $this->showPicker($input);
        }
    }

    private function commitSuggestion(\Dom\Element $input, string $value): void
    {
        if (!$this->picker()->isSuggestionPicker($input)) {
            return;
        }
        if ($this->getFocusedElement() !== $input || !$this->eligibleSuggestionInput($input) || !\in_array($value, $this->picker()->suggestionMatches($input), true)) {
            if ($this->containsElement($input)) {
                $this->hidePicker($input);
            }

            return;
        }
        $this->setTextValue($input, $value, true, false);
        if ($this->containsElement($input) && $this->picker()->isSuggestionPicker($input)) {
            $this->hidePicker($input);
        }
        if ($this->getFocusedElement() === $input && $this->eligibleSuggestionInput($input) && $this->form->rawValue($input) === $value) {
            $this->events()->dispatchSource(new DocumentEvent('change', $input, ['value' => $value]));
        }
    }

    private function revealSuggestion(\Dom\Element $input, ?string $value): void
    {
        if ($this->picker()->revealSuggestion($input, $value, $this->render())) {
            $this->invalidate();
        }
    }

    /** @return iterable<\Dom\Element> */
    private function focusCandidates(RenderingResult $result, ?string $attribute = null): iterable
    {
        foreach ($this->composition->elements(self::FOCUS_CANDIDATES) as $element) {
            if (null !== $attribute && !$element->hasAttribute($attribute)) {
                continue;
            }
            if ($this->focusCandidate($element, $result)) {
                yield $element;
            }
        }
    }

    private function processInitialFocus(?RenderingResult $result): bool
    {
        if ($this->autofocusProcessed) {
            return false;
        }
        $this->autofocusProcessed = true;
        if (null === $result || null !== $this->getFocusedElement()) {
            foreach ($this->embedded as $frame) {
                $this->embedded[$frame]['session']->processInitialFocus(null);
            }

            return false;
        }
        $applied = false;
        foreach ($this->focusCandidates($result, 'autofocus') as $element) {
            $applied = true;
            $this->focus($element);
            break;
        }
        if ($this->embedded->count()) {
            foreach ($this->composition->elements('iframe') as $frame) {
                $child = ($this->embedded[$frame] ?? [])['session'] ?? null;
                if (null === $child) {
                    continue;
                }
                $eligible = !$applied && $this->containsElement($frame) && !ControlState::isDisabled($frame) && !$this->isBlocked($frame) && $this->interactionVisible($frame, $result) && $result->hasBounds($frame);
                if ($child->processInitialFocus($eligible ? $child->render() : null)) {
                    $applied = true;
                    $current = $this->render();
                    if ($this->containsElement($frame) && (($this->embedded[$frame] ?? [])['session'] ?? null) === $child && !ControlState::isDisabled($frame) && !$this->isBlocked($frame) && $this->interactionVisible($frame, $current) && $current->hasBounds($frame) && null !== $child->getFocusedElement()) {
                        $this->focus($frame);
                    }
                }
            }
        }

        return $applied;
    }

    private function notifyLiveRegions(RenderingResult $result, string $serialized): void
    {
        if (!$this->embeddedConnected() || null === $this->composition->view() && !str_contains($serialized, 'aria-live') && !str_contains($serialized, 'role=')) {
            $this->liveRegions = [];
            $this->liveRegionsPending = false;

            return;
        }
        [$next, $events] = Html\LiveRegions::update($this->document, $result, $this->liveRegions, $this->maxTextBytes, $this->composition->view());
        $this->liveRegions = $next;
        $this->liveRegionsPending = false;
        if (!$events) {
            return;
        }
        $this->notifyingLiveRegions = true;
        try {
            foreach ($events as [$element, $previous, $text, $politeness]) {
                $path = $this->events()->path($element, false);
                if (!$this->embeddedConnected() || null === $path || Html\LiveRegions::politeness($element) !== $politeness || array_any($path, static fn (?\Dom\Element $ancestor): bool => null !== $ancestor && ($ancestor->hasAttribute('inert') || 'true' === strtolower(trim($ancestor->getAttribute('aria-hidden') ?? ''))))) {
                    continue;
                }
                $this->events()->dispatchOnPath(new DocumentEvent('liveregionchange', $element, ['previousText' => $previous, 'text' => $text, 'politeness' => $politeness]), $path);
            }
        } finally {
            $this->notifyingLiveRegions = false;
        }
    }

    private function activateCheckable(\Dom\Element $origin, \Dom\Element $element, bool $focus, bool $physical = false): ?FormSubmission
    {
        if ($this->form->isControlEventTarget($element)) {
            return null;
        }
        $this->synchronizeActivationRadios();
        $checked = $this->isChecked($element);
        $radio = null;
        $type = strtolower($element->getAttribute('type') ?? '');
        if ('radio' === $type) {
            foreach (FormState::radioGroup($element) ?? [] as $member) {
                if ($this->isChecked($member)) {
                    $radio = $member;
                    break;
                }
            }
        }
        $this->form->retainControlEventTarget($element);
        try {
            if ('checkbox' === $type || !$checked) {
                $this->setChecked($element, 'radio' === $type || !$checked);
            } else {
                $this->form->markRadioChecked($element, false);
            }
            if (!($focus ? $this->containsElement($origin) : $this->composition->ownsSourceNode($origin))) {
                return null;
            }
            $event = new DocumentEvent('click', $origin);
            $focus ? $this->dispatch($event) : $this->events()->dispatchSource($event);
            $this->synchronizeActivationRadios();
            $type = strtolower($element->getAttribute('type') ?? '');
            if ('radio' === $type) {
                $this->form->markRadioChecked($element, true);
            }
            if ($event->isDefaultPrevented()) {
                if ($this->composition->ownsSourceNode($element)) {
                    if ('checkbox' === $type) {
                        $this->setChecked($element, $checked);
                    } elseif ('radio' === $type) {
                        if (null === $radio) {
                            $this->setChecked($element, false);
                        } elseif (\in_array($radio, FormState::radioGroup($element) ?? [], true)) {
                            $this->setChecked($radio, true);
                        }
                    }
                }

                return null;
            }
            if ($focus && !$physical) {
                $result = $this->render();
                if ($this->containsElement($element) && !ControlState::isDisabled($element) && !$this->isBlocked($element, null, $result)) {
                    $this->focus($element);
                }
            }
            $type = strtolower($element->getAttribute('type') ?? '');
            if ($this->composition->ownsSourceNode($element) && ('checkbox' === $type || 'radio' === $type && !$checked && $this->isChecked($element))) {
                $this->dispatchCheckedEvents($element);
            }
            if (!($focus ? $this->containsElement($element) : $this->composition->ownsSourceNode($element)) || ControlState::isDisabled($element) || $this->isBlocked($element)) {
                return null;
            }

            return $this->activateDefaultBehavior($element, strtolower($element->getAttribute('type') ?? ''));
        } finally {
            $this->releaseControlTarget($element);
        }
    }

    private function dispatchCheckedEvents(\Dom\Element $element): void
    {
        $this->form->markInteracted($element);
        $this->invalidate();
        $this->form->retainControlEventTarget($element);
        try {
            $this->events()->dispatchSource(new DocumentEvent('input', $element, ['value' => $this->getValue($element)]));
            $path = $this->events()->path($element, true);
            if (null === $path) {
                $path = [];
                for ($target = $element; null !== $target; $target = $target->parentElement) {
                    $path[] = $target;
                }
            }
            $this->events()->dispatchOnPath(new DocumentEvent('change', $element), $path);
        } finally {
            $this->releaseControlTarget($element);
        }
    }

    private function releaseControlTarget(\Dom\Element $element): void
    {
        $this->form->releaseControlEventTarget($element);
        $this->events()->prune($this->form->controlEventTargets());
    }

    private function synchronizeActivationRadios(): void
    {
        $this->composition->refresh($this->composition->sourceRevision($this->serializedDocument()));
        $this->form->normalizeRadios();
    }

    /**
     * @param array{float, float}|null $imagePoint
     */
    private function activateDefaultBehavior(\Dom\Element $element, string $type, ?array $imagePoint = null): ?FormSubmission
    {
        if (!\in_array($element->localName, ['button', 'input'], true)) {
            return null;
        }
        if (null !== $form = ControlState::formOwner($element)) {
            if (Submission::isSubmitButton($element)) {
                $this->submitterPoint = $imagePoint;

                return $this->submit($form, $element);
            }
            if ('reset' === $type) {
                $this->reset($form);

                return null;
            }
            if ('button' === $element->localName && 'button' !== $type) {
                return null;
            }
        }
        if ($element->hasAttribute('commandfor')) {
            $this->invokeCommand($element);

            return null;
        }
        if (null !== $id = $element->getAttribute('popovertarget')) {
            $target = TreeScope::getElementById($element, $id);
            if ($target?->hasAttribute('popover')) {
                match (strtolower($element->getAttribute('popovertargetaction') ?? 'toggle')) {
                    'show' => $this->openPopover($target, $element),
                    'hide' => $this->hidePopover($target),
                    default => $this->topLayer->has($target) ? $this->hidePopover($target) : $this->openPopover($target, $element),
                };
            }
        }

        return null;
    }

    private function refreshEmbeddedContext(\Dom\Element $frame, self $child, ?Rect $viewport = null): bool
    {
        if (null !== $this->link->owner && null !== $this->link->host) {
            $this->link->owner->refreshEmbeddedContext($this->link->host, $this);
        }
        $entry = $this->ownedEmbeddedEntry($frame, $child);
        if (null === $entry) {
            return false;
        }
        $generation = $this->contextGeneration;
        $revoked = ($entry['context-generation'] ?? -1) !== $generation;
        if (null === $viewport) {
            if (!$revoked) {
                return true;
            }
            $context = $this->embeddedContext($child->context->width, $child->context->height);
        } else {
            $context = $this->embeddedContext($viewport->width, $viewport->height);
        }
        if ($revoked || $child->context != $context) {
            $entry['context-generation'] = $generation;
            $this->embedded[$frame] = $entry;
            $child->setContext($context);
        }
        if (null === $this->ownedEmbeddedEntry($frame, $child)) {
            return false;
        }
        if ($generation !== $this->contextGeneration) {
            return $this->refreshEmbeddedContext($frame, $child, $viewport);
        }
        if ($child->resources !== $this->resources) {
            $child->adoptResources($this->resources);
            $child->invalidate();
            if (null === $this->ownedEmbeddedEntry($frame, $child)) {
                return false;
            }
            if ($generation !== $this->contextGeneration) {
                return $this->refreshEmbeddedContext($frame, $child, $viewport);
            }
        }

        return true;
    }

    /** @return array{source: string, attributes: array{string, string}, session: self, context-generation: int, reservation: object, unsubscribe: \Closure, result?: RenderingResult}|null */
    private function ownedEmbeddedEntry(\Dom\Element $frame, self $child): ?array
    {
        $entry = $this->embedded[$frame] ?? null;

        return null !== $entry && $entry['session'] === $child && $child->link->owner === $this && $child->link->host === $frame && $this->containsElement($frame) && $entry['attributes'] === self::embeddedSourceSignature($frame) ? $entry : null;
    }

    private function notifyInvalidation(): void
    {
        if ($this->notifyingInvalidation) {
            return;
        }
        $this->notifyingInvalidation = true;
        try {
            foreach ($this->invalidationListeners as $listener) {
                $listener();
            }
        } finally {
            $this->notifyingInvalidation = false;
        }
    }

    private function invalidateResult(bool $timeOnly, bool $scrollOnly = false): void
    {
        ++$this->invalidationGeneration;
        $this->frame?->discardPreparedCascade($timeOnly, $scrollOnly);
        if (!$timeOnly) {
            $this->timeOnlyDirty = false;
        } elseif (null !== $this->revision) {
            $this->timeOnlyDirty = true;
        }
        if (null === $this->revision) {
            return;
        }
        $this->revision = null;
        $this->notifyInvalidation();
    }

    /**
     * @param "nearest"|"start"|"center" $block
     */
    private function reveal(\Dom\Element $element, string $block = 'nearest', ?Rect $contentBounds = null): void
    {
        if ('nearest' !== $block) {
            if (!$this->containsElement($element)) {
                throw new InvalidArgumentException('The scroll target must be connected to this document.');
            }
            $result = $this->render();
            for ($ancestor = $element; null !== $ancestor; $ancestor = $this->tree->parent($ancestor)) {
                if ('horizontal-tb' !== strtolower($result->getComputedStyle($ancestor)['writing-mode'] ?? 'horizontal-tb')) {
                    $block = 'nearest';
                    $contentBounds = null;
                    break;
                }
            }
        }
        $alignment = ['nearest', $block];
        for ($container = $this->tree->parent($element); null !== $container; $container = $this->tree->parent($container)) {
            if (null !== $offset = $this->render()->getScrollOffsetToReveal($element, $container, false, $alignment, $contentBounds)) {
                $this->scroll($container, $offset[0], $offset[1]);
            }
        }
        $this->revealEmbeddedBounds($this->render()->getViewportBounds($element));
    }

    private function revealEmbeddedBounds(?Rect $bounds): void
    {
        $session = $this;
        while (null !== $bounds && null !== $owner = $session->link->owner) {
            $host = $session->link->host;
            if (null === $host || null === $owner->ownedEmbeddedEntry($host, $session)) {
                break;
            }
            for ($container = $owner->tree->parent($host); null !== $container; $container = $owner->tree->parent($container)) {
                if (null !== $offset = $owner->render()->getScrollOffsetToReveal($host, $container, false, ['nearest', 'nearest'], $bounds)) {
                    $owner->scroll($container, $offset[0], $offset[1]);
                }
            }
            $bounds = $owner->render()->getViewportBounds($host, $bounds);
            $session = $owner;
        }
    }

    /**
     * A press on a thumb drags it, one on its track pages toward the press.
     *
     * @param array{track: Rect, thumb: Rect, ratio: float, point: array{float, float}, matrix: ?array} $bar
     */
    private function pressScrollbar(\Dom\Element $element, bool $vertical, array $bar): void
    {
        if (null === $geometry = $this->render()->getScrollGeometry($element)) {
            return;
        }
        $offset = $vertical ? $geometry->offsetY : $geometry->offsetX;
        $at = $bar['point'][$vertical ? 1 : 0];
        $start = $vertical ? $bar['thumb']->y : $bar['thumb']->x;
        $end = $start + ($vertical ? $bar['thumb']->height : $bar['thumb']->width);
        if ($at >= $start && $at < $end) {
            // Grabbed past where the thumb exactly is, not the cell it is painted at
            $exact = ($vertical ? $bar['track']->y : $bar['track']->x) + ($bar['ratio'] > 0.0 ? ($offset - ($vertical ? 0.0 : $geometry->minX)) / $bar['ratio'] : 0.0);
            $this->scrollbarDrag = ['element' => $element, 'vertical' => $vertical, 'grab' => $at - $exact, 'track' => $bar['track'], 'matrix' => $bar['matrix']];

            return;
        }
        $page = $vertical ? $geometry->port->height : $geometry->port->width;
        $offset += $at < $start ? -$page : $page;
        $this->requestScroll($element, $vertical ? $geometry->offsetX : $offset, $vertical ? $offset : $geometry->offsetY, true);
    }

    /**
     * Ends what a press forwarded into an embedded document started, when its release does not reach it.
     *
     * @internal
     */
    public function cancelPointerDrag(): void
    {
        $this->scrollbarDrag = null;
        $this->releaseEmbeddedPointer();
    }

    private function releaseEmbeddedPointer(): void
    {
        $frame = $this->embeddedPointer;
        $this->embeddedPointer = null;
        if (null !== $frame && isset($this->embedded[$frame])) {
            $this->embedded[$frame]['session']->cancelPointerDrag();
        }
    }

    /** Moves the dragged thumb with the pointer until it is released, wherever the pointer goes. */
    private function dragScrollbar(PointerEvent $pointer): bool
    {
        ['element' => $element, 'vertical' => $vertical, 'grab' => $grab, 'track' => $track, 'matrix' => $matrix] = $this->scrollbarDrag;
        if ('down' === $pointer->type || !$this->containsElement($element)) {
            $this->scrollbarDrag = null;

            return false;
        }
        if ('up' === $pointer->type) {
            $this->scrollbarDrag = null;

            return true;
        }
        // The thumb moves along its bar, in the coordinates of the transformed scroller
        $point = null === $matrix ? [$pointer->x, $pointer->y] : Transform::inversePoint($matrix, $pointer->x, $pointer->y);
        if (null !== $point && null !== $geometry = $this->render()->getScrollGeometry($element)) {
            // The thumb stays under the point it was grabbed by, at the scale of the content as it is now, along the track
            // as it is now, which the other bar can shorten
            $port = $geometry->port;
            $track = $vertical ? new Rect($track->x, $port->y, $track->width, $port->height) : new Rect($port->x, $port->y + $port->height, $port->width, $track->height);
            [, $ratio] = ScrollbarGeometry::thumb($track, $geometry, $vertical, $this->context->layoutMetrics);
            $offset = ($point[$vertical ? 1 : 0] - $grab - ($vertical ? $track->y : $track->x)) * $ratio + ($vertical ? 0.0 : $geometry->minX);
            $this->requestScroll($element, $vertical ? $geometry->offsetX : $offset, $vertical ? $offset : $geometry->offsetY, false);
        }

        return true;
    }

    private function requestScroll(\Dom\Element $element, float $x, float $y, bool $allowSmooth): void
    {
        if ($element->ownerDocument !== $this->document || !is_finite($x) || !is_finite($y)) {
            throw new InvalidArgumentException('Invalid scroll target or coordinates.');
        }
        $result = $this->render();
        $geometry = $result->getScrollGeometry($element);
        $offset = null === $geometry ? [0.0, 0.0] : [max($geometry->minX, min($geometry->maxX, $x)), max(0.0, min($geometry->maxY, $y))];
        $previous = $this->getScroll($element);
        $motion = $this->scrolling->motion($element);
        if ($allowSmooth && null !== $motion && $motion['target'] === $offset) {
            return;
        }
        if ($offset !== $previous || null !== $motion) {
            $smooth = $allowSmooth && $offset !== $previous && !$this->reducedMotion() && 'smooth' === strtolower(trim($result->getComputedStyle($element)['scroll-behavior'] ?? 'auto'));
            $this->scrolling->apply($element, $offset, $previous, $motion, $smooth, $this->time, $this->revision, $this->contextGeneration);
            $this->invalidateResult(false, true);
            $this->dispatch(new DocumentEvent('scroll', $element, ['x' => $offset[0], 'y' => $offset[1]]));
        }
    }

    private function focusCandidate(\Dom\Element $element, RenderingResult $result): bool
    {
        $host = $this->link->host;
        if (null !== $this->link->owner) {
            if (null === $host || !$this->link->owner->focusCandidate($host, $this->link->owner->render())) {
                return false;
            }
            $result = $this->render();
        }

        if ('details' === $element->localName && null !== $this->summary($element) || 'summary' === $element->localName && ('details' !== $element->parentElement?->localName || $this->summary($element->parentElement) !== $element)) {
            return false;
        }
        $visual = 'area' === $element->localName ? Html\ImageMap::image($element) : $element;

        return null !== $visual && $this->containsElement($element) && $this->interactionVisible($visual, $result) && $result->hasBounds($visual) && !(ControlState::isDisabled($element) || $this->isBlocked($element, null, $result) || $this->isBlocked($visual, null, $result)) && 'hidden' !== $element->getAttribute('type');
    }

    private function focusPointerTarget(?\Dom\Element $element, ?\Dom\Element $mapImage): void
    {
        $result = $this->render();
        if (null !== $element && !$this->isBlocked($element, $mapImage, $result)) {
            for ($candidate = $element; null !== $candidate; $candidate = $this->tree->parent($candidate)) {
                if ($candidate->matches(self::FOCUS_CANDIDATES) && $this->focusCandidate($candidate, $result)) {
                    $this->focusElement($candidate, false, null, false);

                    return;
                }
            }
        }
        $modal = null !== $element && $this->isBlocked($element, $mapImage, $result) ? null : $this->topLayer->activeModal();
        $this->focus(null !== $modal && $this->focusCandidate($modal, $result) ? $modal : null);
    }

    private function canPressPointerTarget(?\Dom\Element $element, ?\Dom\Element $mapImage): bool
    {
        return null !== $element && $this->containsElement($element) && !ControlState::isDisabled($this->activationTarget($element)) && !$this->isBlocked($element, $mapImage);
    }

    private function capturePointerPress(?\Dom\Element $element, ?\Dom\Element $mapImage): void
    {
        if ($this->canPressPointerTarget($element, $mapImage)) {
            $this->pressed = $element;
            $this->invalidate();
        }
    }

    private function releasePointerClick(?\Dom\Element $element, ?\Dom\Element $mapImage, ?bool $pointerDownConsumed, float $x, float $y): ?FormSubmission
    {
        $pressed = $this->pressed;
        $this->releasePress();
        $this->invalidate();
        if (false === $pointerDownConsumed) {
            $this->dismissNonModalOutside($pressed, $element);
        }
        if (null !== $pressed && null !== $element) {
            $action = $this->activationTarget($pressed);
            if ($element === $pressed || $this->activationTarget($element) === $action) {
                $this->activationPoint = [$x, $y];

                return $this->activateElement(null === $mapImage ? ($element === $pressed ? $pressed : $action) : $element, null, null, true, $mapImage, true);
            }
        }

        return null;
    }

    private function releaseKeyboard(\Dom\Element $element, KeyboardEvent $key): ?FormSubmission
    {
        $space = \in_array($key->key, ['Space', ' '], true);
        $capture = $this->keyboardPress;
        $released = false;
        $this->releasingKey = true;
        try {
            $this->dispatch($event = new DocumentEvent('keyup', $element, ['key' => $key]));
        } finally {
            try {
                if ($space && null !== $capture && $capture === $this->keyboardPress) {
                    $this->keyboardPress = null;
                    $released = true;
                    $this->invalidate();
                }
            } finally {
                $this->releasingKey = false;
            }
        }
        if ($released && null === $this->keyboardPress && !$event->isDefaultPrevented() && $capture[0] === $element && $this->getFocusedElement() === $element && $this->containsElement($element) && !ControlState::isDisabled($element) && !$this->isBlocked($element)) {
            return $this->activate($element);
        }

        return null;
    }

    private function userInputTarget(): ?\Dom\Element
    {
        $element = $this->getFocusedElement();
        if (null === $element || !\in_array($element->localName, ['input', 'textarea'], true) || $element->hasAttribute('readonly') || 'input' === $element->localName && \in_array(strtolower($element->getAttribute('type') ?? 'text'), ['checkbox', 'radio', 'button', 'submit', 'reset', 'image'], true)) {
            return null;
        }

        return $element;
    }

    private function focusElement(?\Dom\Element $element, bool $requireVisible, ?\Closure $beforeFocus = null, bool $revealCaret = true): void
    {
        if (null !== $this->composition->view()) {
            $this->composition->refreshDocument();
        }
        if (null !== $element && (!$this->containsElement($element) || ControlState::isDisabled($element) || $this->isBlocked($element))) {
            throw new InvalidArgumentException('The focused element must be connected, enabled and interactive in this document.');
        }
        if (null !== $element && ($element !== $this->focused || $requireVisible || null !== $beforeFocus)) {
            $result = $this->render();
            if (!$this->containsElement($element) || ControlState::isDisabled($element) || $this->isBlocked($element, null, $result) || $requireVisible && !$this->focusCandidate($element, $result)) {
                throw new InvalidArgumentException('The focused element must be connected, enabled and interactive in this document.');
            }
        }
        if (null !== $beforeFocus) {
            $beforeFocus();
            if (null !== $element && (!$this->containsElement($element) || ControlState::isDisabled($element) || $this->isBlocked($element))) {
                throw new InvalidArgumentException('The focused element must be connected, enabled and interactive in this document.');
            }
        }
        if ($element !== $this->focused) {
            $this->keyboardPress = null;
            $previous = $this->focused;
            if (null !== $previous && isset($this->embedded[$previous])) {
                $this->embedded[$previous]['session']->focus(null);
            }
            if (null !== $previous && $this->containsElement($previous) && $this->picker()->isPickerLayer($previous)) {
                $this->hidePicker($previous);
            }
            $this->focused = $element;
            if (null !== $element && 'select' === $element->localName && SelectOptions::isListBox($element)) {
                $this->picker()->activateListBox($element);
            }
            $this->invalidate();
            if (null !== $previous && $this->containsElement($previous)) {
                $this->dispatch(new DocumentEvent('blur', $previous));
            }
            if (null !== $element && $this->containsElement($element)) {
                $this->dispatch(new DocumentEvent('focus', $element));
                if ($this->focused === $element && $this->containsElement($element)) {
                    $this->scrollIntoView($element);
                    $result = $this->render();
                    if ($this->focused === $element && (!$this->containsElement($element) || ControlState::isDisabled($element) || $this->isBlocked($element, null, $result))) {
                        $this->focus(null);
                    } elseif ($revealCaret && $this->focused === $element && ControlState::isTextControl($element, strtolower($element->getAttribute('type') ?? 'text'))) {
                        $this->revealCaret($element);
                    }
                }
            }
        }
        $this->updateInterest();
    }

    private function dismissNonModalOutside(?\Dom\Element $pressed, ?\Dom\Element $element): void
    {
        $this->topLayer->pruneCloseWatchers();
        $this->topLayer->rememberOpenDialogs();
        $dialog = $this->topLayer->topmostDialog();
        if (null === $dialog || $this->topLayer->isModal($dialog) || 'any' !== strtolower($dialog->getAttribute('closedby') ?? '')) {
            return;
        }
        foreach ([$pressed, $element] as $target) {
            $target = self::mapTarget($target);
            if (null !== $target && $this->tree->contains($dialog, $target)) {
                return;
            }
        }
        $this->requestClose($dialog);
    }

    /** @return array{self, \Dom\Element, list<array{self, \Dom\Element}>}|null */
    private function accessKeyTarget(string $key): ?array
    {
        $result = $this->render();
        foreach ($this->focusCandidates($result, 'accesskey') as $element) {
            foreach (preg_split('/[\t\n\f\r ]+/', $element->getAttribute('accesskey') ?? '', -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                if (1 === preg_match('/^.$/usD', $token) && mb_strtolower($token, 'UTF-8') === $key) {
                    return [$this, $element, []];
                }
            }
        }
        foreach ($this->composition->elements('iframe') as $frame) {
            if (!$this->focusCandidate($frame, $result)) {
                continue;
            }
            $child = $this->getEmbeddedSession($frame);
            if (null !== $child && null !== $target = $child->accessKeyTarget($key)) {
                array_unshift($target[2], [$this, $frame]);

                return $target;
            }
        }

        return null;
    }

    private function refreshMarquees(RenderingResult $result): void
    {
        if (null === $this->marquees) {
            return;
        }
        $active = new \WeakMap();
        $pending = [$result->getLayout()];
        while ($pending) {
            $fragment = array_pop($pending);
            if ($fragment->node instanceof \Dom\Element && isset($this->marquees[$fragment->node]) && isset($fragment->style['-renderer-marquee-running'])) {
                $active[$fragment->node] = array_replace($this->marquees[$fragment->node], ['running' => '1' === $fragment->style['-renderer-marquee-running']]);
            }
            foreach ($fragment->children as $child) {
                // A copy is read only when the fragment it moves holds a marquee: asking that leaves the copy unbuilt
                if (null === ($translation = LazyTranslation::of($child)) || self::holdsMarquee($translation[0])) {
                    $pending[] = $child;
                }
            }
        }
        $this->marquees = $active;
    }

    private static function holdsMarquee(Fragment $fragment): bool
    {
        $holders = self::$marqueeHolders ??= new \WeakMap();

        return $holders[$fragment] ??= isset($fragment->style['-renderer-marquee-running']) || array_any($fragment->children, static fn (Fragment $child): bool => self::holdsMarquee(LazyTranslation::origin($child)));
    }

    /**
     * Returns an empty rectangle at the top of the glyphs on the line holding the given byte of the text, relative to the element's content box.
     */
    private function textLineTop(\Dom\Element $element, \Dom\Text $node, string $text, int $offset): ?Rect
    {
        $node = $this->composition->view()['mirrors'][$node] ?? $node;
        $grapheme = preg_match_all('/\X/u', substr($text, 0, $offset)) ?: 0;
        $box = null;
        $line = null;
        $cursor = 0;
        $walk = static function (Fragment $fragment) use (&$walk, &$box, &$line, &$cursor, $element, $node, $text, $offset, $grapheme): void {
            if (null === $box && $fragment->node === $element && null === $fragment->pseudoElement) {
                $box = $fragment->getContentBox();
            }
            if (null !== $box && $fragment->node === $node && null !== $fragment->text) {
                $at = strpos($text, $fragment->text, $cursor);
                $cursor = false === $at ? $cursor + \strlen($fragment->text) : $at + \strlen($fragment->text);
                if (null === $fragment->run ? $cursor > $offset : $fragment->run->end > $grapheme) {
                    $line = $fragment;

                    return;
                }
            }
            foreach ($fragment->children as $child) {
                if (null === $line) {
                    $walk($child);
                }
            }
        };
        $walk($this->render()->getLayout());
        // The closure holds itself: release it without the cycle collector
        $walk = null;
        if (null === $box || null === $line) {
            return null;
        }
        $size = (float) ($line->style['font-size'] ?? $line->bounds->height);

        return new Rect($line->bounds->x - $box->x, $line->bounds->y + ($line->bounds->height - $size) / 2 - $box->y, 0.0, 0.0);
    }

    private function serializedDocument(): string
    {
        return Html\DocumentSize::serialize($this->document, $this->maxBytes);
    }

    private function releasePress(): void
    {
        $this->pressed = $this->selectionTarget = $this->rangeTarget = null;
    }

    private static function isHtmlArea(?\Dom\Element $element): bool
    {
        return 'area' === $element?->localName && Namespaces::HTML === $element->namespaceURI;
    }

    private static function mapTarget(?\Dom\Element $element): ?\Dom\Element
    {
        return self::isHtmlArea($element) ? Html\ImageMap::image($element) : $element;
    }

    private function reducedMotion(): bool
    {
        return 'reduce' === ($this->context->mediaFeatures['prefers-reduced-motion'] ?? null);
    }

    private function linkTo(EmbeddedLink $link, ?float $time = null): void
    {
        $this->link = $link;
        if (null !== $time) {
            $this->time = $time;
        }
    }

    private function adoptResources(ResourceCollection $resources): void
    {
        $this->resources = $resources;
        $this->resolver = null;
    }

    private function events(): EventDispatcher
    {
        return $this->events ??= new EventDispatcher($this->composition, $this->tree);
    }

    private function navigation(): Navigation
    {
        return $this->navigation ??= new Navigation($this->document, $this->composition);
    }

    private function picker(): PickerController
    {
        return $this->picker ??= new PickerController($this->composition, $this->form, $this->topLayer, $this->maxTextBytes);
    }
}
