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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\Event\WheelEvent;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Form\ConstraintValidator;
use Symfony\Component\HtmlRenderer\Form\ControlState;
use Symfony\Component\HtmlRenderer\Form\ControlValue;
use Symfony\Component\HtmlRenderer\Form\NumberStepper;
use Symfony\Component\HtmlRenderer\Form\NumericControl;
use Symfony\Component\HtmlRenderer\Form\SelectOptions;
use Symfony\Component\HtmlRenderer\Form\Submission;
use Symfony\Component\HtmlRenderer\Html\EmbeddedDocument;
use Symfony\Component\HtmlRenderer\Html\EmbeddedDocumentBudget;
use Symfony\Component\HtmlRenderer\Html\ReadingFlow;
use Symfony\Component\HtmlRenderer\Html\SelectMarkup;
use Symfony\Component\HtmlRenderer\Html\ShadowRoots;
use Symfony\Component\HtmlRenderer\Html\TreeScope;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\ScrollGeometry;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Text\TextEditor;
use Symfony\Component\HtmlRenderer\Text\TextSelection;

/**
 * @experimental
 */
final class RenderSession
{
    private const FOCUS_CANDIDATES = 'input, textarea, select, button, a[href], area[href], [tabindex], summary, details, iframe';

    private array $listeners = [];
    private array $highlights = [];
    private array $textTargets = [];
    private bool $discoverTextSources = false;
    private bool $timeOnlyDirty = false;
    private int $invalidationGeneration = 0;
    private bool $notifyingInvalidation = false;
    private array $visited = [];
    private ?\Dom\Element $target = null;
    private array $topLayers = [];
    /** @var \SplObjectStorage<\Dom\Element, bool> */
    private \SplObjectStorage $closeWatchers;
    /** Null means no pointer-down gesture is active. */
    private ?bool $pointerDownConsumed = null;
    /** @var array<int, array{\Dom\Element, ?string, bool, \Dom\Node}> */
    private array $detailsState = [];
    /** @var array<int, array{\Dom\Element, string, string, string}> */
    private array $liveRegions = [];
    private bool $liveRegionsPending = false;
    private bool $notifyingLiveRegions = false;
    private \SplObjectStorage $popoverInvokers;
    private \SplObjectStorage $interestShown;
    private \SplObjectStorage $interestActive;
    private bool $updatingInterest = false;
    private \SplObjectStorage $modalFocus;
    private \SplObjectStorage $returnValues;
    private \SplObjectStorage $overlayTransitions;
    private int $listenerSequence = 0;
    private array $invalidationListeners = [];
    private readonly int $maxTextBytes;
    private Timeline $timeline;
    private ResourceCollection $resources;
    /** @var \SplObjectStorage<\Dom\Element, array{source: string, attributes: array{string, string}, session: self, context-generation: int, reservation: object, unsubscribe: \Closure, result?: RenderingResult}> */
    private \SplObjectStorage $embedded;
    private EmbeddedDocumentBudget $embeddedBudget;
    private int $embeddedDepth = 0;
    private ?\Dom\Element $embeddedPointer = null;
    private ?array $pressedScrollControl = null;
    private ?\Dom\Element $embeddedHost = null;
    private ?self $embeddedOwner = null;
    private ?object $embeddedReservation = null;
    private ?StyleResolver $resolver = null;
    private ?RenderingFrame $frame = null;
    private bool $retainFirstFrame = true;
    private int $contextGeneration = 0;
    private ?ShadowRoots $shadowRoots = null;
    private ?array $shadowView = null;
    private ?string $shadowSourceRevision = null;
    private ?string $shadowRevision = null;
    private float $time = 0.0;
    private ?\WeakMap $marquees = null;
    private ?RenderingResult $result = null;
    private ?string $revision = null;
    private ?array $sourceNodes = null;
    private int $sourceIdentityRevision = 0;
    private bool $initialScrollApplied = false;
    private bool $autofocusProcessed = false;
    private ?\Dom\Element $focused = null;
    private ?\Dom\Element $hovered = null;
    private ?\Dom\Element $pressed = null;
    /** @var array{\Dom\Element, int}|null */
    private ?array $keyboardPress = null;
    private bool $releasingKey = false;
    private ?\Dom\Element $selectionTarget = null;
    private int $selectionAnchor = 0;
    private ?\Dom\Element $rangeTarget = null;
    private string $rangeStartValue = '';
    private \SplObjectStorage $suggestions;
    private \SplObjectStorage $values;
    private \SplObjectStorage $checked;
    /** @var array<int, array{\Dom\Element, string, bool, \Dom\Node, ?\Dom\Element, bool, bool}> */
    private array $radioState = [];
    /** @var array<int, array{\Dom\Element, int}> */
    private array $controlEventTargets = [];
    private \SplObjectStorage $selections;
    private \SplObjectStorage $editors;
    private \SplObjectStorage $scroll;
    /** @var \WeakMap<\Dom\Element, array{from: array{float, float}, target: array{float, float}, start: float, revision: ?string, context: int}>|null */
    private ?\WeakMap $smoothScroll = null;
    private \SplObjectStorage $scrollDirections;
    private \SplObjectStorage $states;
    private \SplObjectStorage $userAgentStyles;
    private \SplObjectStorage $interacted;
    private \SplObjectStorage $pickerOptions;
    private \SplObjectStorage $pickerScroll;
    /** @var array{owner: \Dom\Element, active: string, all: bool, pressed: ?string}|null */
    private ?array $suggestionPicker = null;

    private ?Hyphenation\CachedHyphenator $cachedHyphenator = null;
    private ?RenderingContext $hyphenationContext = null;

    public function __construct(private readonly \Dom\HTMLDocument $document, private RenderingContext $context, private readonly int $maxBytes = 4194304, ?int $maxTextBytes = null, private readonly ?SelectMarkup $selectMarkup = null)
    {
        $this->maxTextBytes = $maxTextBytes ?? $maxBytes;
        if ($maxBytes <= 0 || $this->maxTextBytes <= 0) {
            throw new InvalidArgumentException('Document and text size limits must be positive.');
        }
        $this->popoverInvokers = new \SplObjectStorage();
        $this->interestShown = new \SplObjectStorage();
        $this->interestActive = new \SplObjectStorage();
        $this->modalFocus = new \SplObjectStorage();
        $this->closeWatchers = new \SplObjectStorage();
        $this->returnValues = new \SplObjectStorage();
        $this->overlayTransitions = new \SplObjectStorage();
        $this->suggestions = new \SplObjectStorage();
        $this->values = new \SplObjectStorage();
        $this->checked = new \SplObjectStorage();
        $this->selections = new \SplObjectStorage();
        $this->editors = new \SplObjectStorage();
        $this->scroll = new \SplObjectStorage();
        $this->scrollDirections = new \SplObjectStorage();
        $this->states = new \SplObjectStorage();
        $this->userAgentStyles = new \SplObjectStorage();
        $this->interacted = new \SplObjectStorage();
        $this->pickerOptions = new \SplObjectStorage();
        $this->pickerScroll = new \SplObjectStorage();
        $this->timeline = new Timeline();
        $this->resources = new ResourceCollection($context->resourceLoader);
        $this->embedded = new \SplObjectStorage();
        $this->embeddedBudget = new EmbeddedDocumentBudget($maxBytes);
        if (null !== $document->querySelector('input[type="radio" i]')) {
            if (\strlen($document->saveHtml()) > $maxBytes) {
                throw new LengthException('The document exceeds the configured size limit.');
            }
            $this->normalizeRadios();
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
        if ($this->context->resourceLoader !== $context->resourceLoader || $this->context->layoutMetrics !== $context->layoutMetrics || $this->context->defaultFont !== $context->defaultFont || $this->context->textMeasurer !== $context->textMeasurer || $this->context->mediaFeatures !== $context->mediaFeatures || $this->context->userAgentStylesheet !== $context->userAgentStylesheet || $this->context->colors !== $context->colors || $this->context->colorLookup !== $context->colorLookup || $this->context->allowUnitlessLengths !== $context->allowUnitlessLengths) {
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
        if (null !== $this->embeddedOwner && null !== $this->embeddedHost) {
            $this->embeddedOwner->refreshEmbeddedContext($this->embeddedHost, $this);
        }
        $this->pruneLayers();
        foreach (['hovered', 'pressed', 'selectionTarget', 'rangeTarget'] as $capture) {
            if (null !== $this->$capture && (!$this->containsElement($this->$capture))) {
                $this->$capture = null;
            }
        }
        if (null !== $this->keyboardPress && !$this->containsElement($this->keyboardPress[0])) {
            $this->keyboardPress = null;
        }
        $this->updateInterest();
        $serialized = $this->document->saveHtml();
        if (\strlen($serialized) > $this->maxBytes) {
            throw new LengthException('The document exceeds the configured size limit.');
        }
        if (0 === $this->embeddedDepth) {
            $this->embeddedBudget->setRootBytes(\strlen($serialized));
        } elseif (null !== $this->embeddedReservation && !$this->embeddedBudget->resize($this->embeddedReservation, \strlen($serialized))) {
            throw new LengthException('The embedded documents exceed the aggregate document size limit.');
        }
        $this->pruneEmbedded();
        foreach ($this->embedded as $frame) {
            $entry = $this->embedded[$frame];
            if (!$this->embeddedBudget->allows($entry['reservation'])) {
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
        $revision = $this->refreshShadowView($this->sourceRevision($serialized))['revision'];
        if ($revision !== $this->revision) {
            $roots = [$this->document];
            if (null !== $this->shadowView) {
                foreach ($this->shadowView['roots'] as $host) {
                    $roots[] = $this->shadowView['roots'][$host];
                }
            }
            $this->normalizeRadios();
            [$this->detailsState, $normalized] = Html\Details::normalize($roots, $this->detailsState);
            if ($normalized) {
                $serialized = $this->document->saveHtml();
                $revision = $this->refreshShadowView($this->sourceRevision($serialized))['revision'];
            }
        }

        $targets = array_values(array_filter($this->textTargets, fn (array $target): bool => array_all($target[1], fn (\Dom\Text $node): bool => $node->ownerDocument === $this->document && ($node->isConnected || ($this->shadowRoots?->isActiveNode($node, $this->document) ?? false)))));
        if ($targets !== $this->textTargets) {
            $this->textTargets = $targets;
            $this->invalidate();
        }
        $result = $this->result;
        if ($revision !== $this->revision || null === $result) {
            if (null !== $root = $this->document->documentElement) {
                Html\IdAttributes::mark($root);
            }
            foreach ([$this->values, $this->checked, $this->selections, $this->editors, $this->interacted] as $storage) {
                $detached = [];
                foreach ($storage as $element) {
                    if (!$this->ownsSourceElement($element) && !($storage === $this->checked && isset($this->controlEventTargets[spl_object_id($element)]))) {
                        $detached[] = $element;
                    }
                }
                foreach ($detached as $element) {
                    unset($storage[$element]);
                }
            }
            foreach ([$this->suggestions, $this->scroll, $this->scrollDirections, $this->states, $this->userAgentStyles, $this->returnValues, $this->pickerOptions, $this->pickerScroll, $this->interestShown, $this->interestActive, $this->popoverInvokers] as $storage) {
                $detached = [];
                foreach ($storage as $element) {
                    if (!$this->containsElement($element)) {
                        $detached[] = $element;
                    }
                }
                foreach ($detached as $element) {
                    unset($storage[$element]);
                }
            }
            $this->pruneEventListeners();
            $this->getFocusedElement();
            $states = [];
            $selectedOptions = new \SplObjectStorage();
            foreach ($this->elements('select') as $select) {
                $selected = new \SplObjectStorage();
                foreach ($this->selectedOptions($select) as $option) {
                    $selected[$option] = true;
                }
                foreach ($select->querySelectorAll('option') as $option) {
                    $selectedOptions[$option] = isset($selected[$option]);
                }
            }
            $targetOwners = null;
            if ($this->textTargets) {
                $targetOwners = new \SplObjectStorage();
                foreach ($this->textTargets as [, $nodes]) {
                    foreach ($nodes as $node) {
                        for ($owner = $node->parentElement; null !== $owner; $owner = $owner->parentElement) {
                            if (isset($targetOwners[$owner])) {
                                break;
                            }
                            $targetOwners[$owner] = true;
                        }
                    }
                }
            }
            $scrollSamples = null;
            $visitedBase = $this->visited ? Resource\UrlResolver::baseOf($this->document) : '';
            foreach ($this->elements('*') as $element) {
                if ('dialog' === $element->localName && $element->hasAttribute('open') && !isset($this->closeWatchers[$element])) {
                    $this->closeWatchers[$element] = true;
                }
                $state = array_keys($this->states[$element] ?? []);
                if ('marquee' === $element->localName && 'http://www.w3.org/1999/xhtml' === $element->namespaceURI) {
                    $this->marquees ??= new \WeakMap();
                    $motion = $this->marquees[$element] ?? ['start' => $this->time, 'running' => false];
                    $this->marquees[$element] = $motion;
                    $state['marquee-time'] = \sprintf('%.17H', $this->time - $motion['start']);
                }
                if ($element === $this->document->documentElement && $this->highlights) {
                    $state['highlights'] = $this->highlights;
                }
                if ($element === $this->document->documentElement && ($this->discoverTextSources || $this->textTargets)) {
                    $state['collect-text-sources'] = true;
                    $state['target-texts'] = $this->textTargets;
                }
                if (null !== $targetOwners && isset($targetOwners[$element])) {
                    $state['active-pseudo-elements'][] = 'target-text';
                }

                if (isset($this->popoverInvokers[$element])) {
                    $invoker = $this->popoverInvokers[$element];
                    if ($this->containsElement($invoker) && TreeScope::root($invoker) === TreeScope::root($element)) {
                        $state['anchor'] = $invoker;
                    } else {
                        unset($this->popoverInvokers[$element]);
                    }
                }
                if (isset($this->interestShown[$element])) {
                    $state['anchor'] = $this->interestShown[$element];
                }
                if (false !== $layer = array_search($element, $this->topLayers, true)) {
                    if ('select' === $element->localName || $this->isSuggestionPicker($element)) {
                        $state['picker-open'] = true;
                        $state['picker-layer'] = $layer;
                        $state['picker-scroll-y'] = $this->pickerScroll[$element] ?? 0.0;
                        if ($this->isSuggestionPicker($element)) {
                            $state['picker-items'] = $this->suggestionMatches($element);
                            $state['picker-active-value'] = $this->suggestionPicker['active'];
                        }
                    } else {
                        $state['top-layer'] = $layer;
                        $state[] = isset($this->modalFocus[$element]) ? 'modal' : 'popover-open';
                    }
                }
                if ($element === $this->getTarget()) {
                    $state[] = 'target';
                }
                if ($this->visited && \in_array($element->localName, ['a', 'area'], true)) {
                    $href = trim($element->getAttribute('href') ?? '');
                    if ('' !== $href && (isset($this->visited[$href]) || isset($this->visited[Resource\UrlResolver::resolve($href, $visitedBase)]))) {
                        $state[] = 'visited';
                    }
                }
                if ($element === $this->focused) {
                    $state[] = 'focus';
                    $type = strtolower($element->getAttribute('type') ?? 'text');
                    if (ControlState::isTextControl($element, $type)) {
                        [$anchor, $caret] = $this->editor($element)->getSelection();
                        $state['selection'] = new TextSelection($anchor, $caret);
                        if (null !== $completion = $this->activeCompletion($element)) {
                            $state['completion'] = $completion;
                        }
                    }
                }
                if (null !== $this->pressed && ($element === $this->pressed || !('area' === $this->pressed->localName && 'http://www.w3.org/1999/xhtml' === $this->pressed->namespaceURI) && $this->composedContains($element, $this->pressed)) || $element === ($this->keyboardPress[0] ?? null)) {
                    $state[] = 'active';
                }
                if ($element === $this->hovered) {
                    $state[] = 'hover';
                }
                if (isset($this->userAgentStyles[$element])) {
                    $state['user-agent-styles'] = $this->userAgentStyles[$element];
                }
                if (isset($this->interacted[$element])) {
                    $state['user-interacted'] = true;
                }
                if (isset($this->values[$element])) {
                    $state['value'] = $this->values[$element];
                } elseif ('input' === $element->localName && \in_array(strtolower($element->getAttribute('type') ?? ''), ['file', 'color'], true)) {
                    $state['value'] = $this->getValue($element);
                }
                if ('select' === $element->localName) {
                    $options = $this->selectedOptions($element);
                    $state['value'] = isset($options[0]) ? SelectOptions::value($options[0]) : '';
                    $state['selection-labels'] = array_map(SelectOptions::label(...), $options);
                    $state['selected-values'] = array_map(SelectOptions::value(...), $options);
                }
                if ('option' === $element->localName && null !== $select = $element->closest('select')) {
                    if (($this->pickerOptions[$select] ?? null) === $element && ($this->focused === $select || !SelectOptions::isListBox($select))) {
                        $state[] = 'picker-active';
                    }
                }
                if (isset($selectedOptions[$element])) {
                    $state['checked'] = $selectedOptions[$element];
                }
                if (isset($this->checked[$element])) {
                    $state['checked'] = $this->checked[$element];
                }
                if (isset($this->scroll[$element])) {
                    [$state['scroll-x'], $state['scroll-y']] = $this->scroll[$element];
                    $state['scroll-direction'] = $this->scrollDirections[$element] ?? [];
                }
                if (null !== $this->result && null !== $previousScroll = $this->result->getScrollGeometry($element)) {
                    $snapType = $this->result->getComputedStyle($element)['scroll-snap-type'] ?? 'none';
                    if ($previousScroll->maxX > 0 && Layout\ScrollSnapGeometry::mode($snapType, false)) {
                        $state['scroll-snap-x'] = $previousScroll->offsetX;
                    }
                    if ($previousScroll->maxY > 0 && Layout\ScrollSnapGeometry::mode($snapType, true)) {
                        $state['scroll-snap-y'] = $previousScroll->offsetY;
                    }
                }
                if (null !== $motion = $this->smoothScroll[$element] ?? null) {
                    $progress = $this->scrollProgress($motion, $revision);
                    $state['scroll-x'] = \sprintf('%.17H', $motion['target'][0]);
                    $state['scroll-y'] = \sprintf('%.17H', $motion['target'][1]);
                    $state['scroll-from-x'] = $state['scroll-snap-x'] = \sprintf('%.17H', $motion['from'][0]);
                    $state['scroll-from-y'] = $state['scroll-snap-y'] = \sprintf('%.17H', $motion['from'][1]);
                    $state['scroll-progress'] = \sprintf('%.17H', $progress);
                    $scrollSamples[] = [$element, $motion, $progress];
                }
                if (isset($this->radioState[spl_object_id($element)])) {
                    $state['radio-group-checked'] = $this->radioState[spl_object_id($element)][6];
                }
                if ($state) {
                    $states[] = [$element, $state];
                }
            }
            $generation = $this->invalidationGeneration;
            $this->result = $result = ($this->frame ??= new RenderingFrame(true, $this->retainFirstFrame))->compute($this->document, $this->layoutContext(), $states, $this->timeline, $this->time, $this->resources, $this->resolver ??= new StyleResolver($this->resources, $this->context->defaultFont, $this->context->textMeasurer, $this->context->mediaFeatures, $this->context->userAgentStylesheet, $this->context->colors, $this->context->colorLookup, null, $this->context->layoutMetrics, $this->context->allowUnitlessLengths), $this->renderEmbedded(...), $this->shadowView, null === $this->embeddedOwner ? $this->timeOnlyDirty : null);
            $this->refreshMarquees($result);
            $this->timeOnlyDirty = false;
            $this->liveRegionsPending = true;
            foreach ($this->scroll as $element) {
                $geometry = $result->getScrollGeometry($element);
                $used = null === $geometry ? [0.0, 0.0] : [$geometry->offsetX, $geometry->offsetY];
                $this->scroll[$element] = isset($this->smoothScroll[$element]) || \is_string($this->scroll[$element][0]) ? array_map(static fn (float $value): string => \sprintf('%.17H', $value), $used) : $used;
            }
            foreach ($scrollSamples ?? [] as [$element, $motion, $progress]) {
                if (($this->smoothScroll[$element] ?? null) === $motion && ($progress >= 1.0 || null === $result->getScrollGeometry($element))) {
                    $this->cancelSmoothScroll($element);
                }
            }
            $this->revision = $generation === $this->invalidationGeneration ? $revision : null;
            if (null === $this->revision) {
                $this->notifyInvalidation();
            }
        }

        if (null === $this->embeddedOwner && !$this->autofocusProcessed && $this->processInitialFocus($result)) {
            return $this->render();
        }

        if (!$this->initialScrollApplied) {
            $this->initialScrollApplied = true;
            foreach ($this->elements('*') as $element) {
                if ('nearest' === ($result->getComputedStyle($element)['scroll-initial-target'] ?? 'none') && $result->getBounds($element)) {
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

    /**
     * Inspects the current composition without computing styles or layout.
     *
     * @return iterable<array{\Dom\Element, ?\Dom\Element}> Native source elements and composed parents in preorder
     *
     * @internal
     */
    public function getComposedElements(): iterable
    {
        if (null !== $this->shadowRoots || null !== $this->document->querySelector('template[shadowrootmode]')) {
            $serialized = $this->document->saveHtml();
            if (\strlen($serialized) > $this->maxBytes) {
                throw new LengthException('The document exceeds the configured size limit.');
            }
            $this->refreshShadowView($this->sourceRevision($serialized));
        }
        $view = $this->shadowView;
        foreach (($view['document'] ?? $this->document)->querySelectorAll('*') as $visual) {
            $element = null === $view ? $visual : $view['owners'][$visual];
            if (!$this->containsElement($element)) {
                continue;
            }
            $parent = null === $view ? $element->parentElement : ($view['parents'][$element] ?? null);

            yield [$element, $parent instanceof \Dom\Element ? $parent : null];
        }
    }

    /** @internal Tests current source ownership and active native composition membership. */
    public function containsElement(\Dom\Element $element): bool
    {
        if ($element->ownerDocument !== $this->document) {
            return false;
        }
        if (null === $this->shadowView) {
            return $element->isConnected;
        }
        if (!$this->shadowRoots->isActiveNode($element, $this->document)) {
            return false;
        }
        $view = $this->shadowView;
        if (!isset($view['mirrors'][$element])) {
            $view = $this->refreshShadowView($this->sourceRevision($this->document->saveHtml()))['view'];
        }

        return null === $view ? $element->isConnected : isset($view['mirrors'][$element]);
    }

    /** @return iterable<\Dom\Element> */
    private function elements(string $selector): iterable
    {
        if (null === $this->shadowView) {
            return $this->document->querySelectorAll($selector);
        }
        $elements = [];
        foreach ($this->shadowView['document']->querySelectorAll($selector) as $element) {
            $elements[] = $this->shadowView['owners'][$element];
        }

        return $elements;
    }

    private function composedParent(\Dom\Element $element): ?\Dom\Element
    {
        if (null === $this->shadowView) {
            return $element->parentElement;
        }
        $parent = $this->shadowView['parents'][$element] ?? null;

        return $parent instanceof \Dom\Element ? $parent : null;
    }

    private function composedContains(\Dom\Element $ancestor, \Dom\Element $element): bool
    {
        for ($depth = 0; null !== $element && $depth <= 512; ++$depth, $element = $this->composedParent($element)) {
            if ($ancestor === $element) {
                return true;
            }
        }

        return false;
    }

    private function isInert(\Dom\Element $element, ?RenderingResult $result = null): bool
    {
        for ($depth = 0; null !== $element && $depth <= 512; ++$depth, $element = $this->composedParent($element)) {
            if ($element->hasAttribute('inert')) {
                return true;
            }
            if (null !== $result) {
                $value = trim($result->getComputedStyle($element)['interactivity'] ?? 'auto', " \t\r\n\f");
                $value = str_replace("\r\n", "\n", $value);
                if (!str_contains($value, "\v") && 'inert' === strtolower(Css\GeneratedContent::unescape($value))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array{revision: string, view: ?array} */
    private function refreshShadowView(string $sourceRevision): array
    {
        if (null === $this->shadowRoots) {
            if ($this->shadowSourceRevision === $sourceRevision || null === $this->document->querySelector('template[shadowrootmode]')) {
                $this->shadowSourceRevision = $sourceRevision;

                return ['revision' => $sourceRevision, 'view' => $this->shadowView];
            }
            $this->shadowRoots = new ShadowRoots($this->maxTextBytes, $this->selectMarkup);
        }
        $revision = hash('xxh128', $sourceRevision."\0".$this->shadowRoots->getFingerprint());
        if ($revision !== $this->shadowRevision) {
            $view = $this->shadowRoots->createView($this->document);
            if (null !== $this->shadowView) {
                $this->resources->releaseDocument($this->shadowView['document']);
            }
            $this->shadowView = $view['depths'] ? $view : null;
            $this->shadowRevision = hash('xxh128', $sourceRevision."\0".$view['fingerprint']);
            if (null === $this->shadowView) {
                $this->shadowRoots = null;
                $this->shadowRevision = null;
            }
        }
        $this->shadowSourceRevision = $sourceRevision;

        return ['revision' => $this->shadowRevision ?? $sourceRevision, 'view' => $this->shadowView];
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
     * Inspects known, prepared embeddings without creating sessions, rendering or invoking providers.
     *
     * @internal
     *
     * @return iterable<array{\Dom\Element, self}>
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
        ($entry['unsubscribe'])();
        if ($this->embeddedPointer === $frame) {
            $this->embeddedPointer = null;
        }
        $child = $entry['session'];
        $child->embeddedHost = null;
        $child->embeddedOwner = null;
        $child->embeddedReservation = null;
        $child->focus(null);
        $frames = iterator_to_array($child->embedded, false);
        foreach ($frames as $nested) {
            $child->forgetEmbedded($nested);
        }
        $this->resources->releaseDocument($child->document);
        $child->resources = new ResourceCollection($child->context->resourceLoader);
        $child->resolver = null;
        $child->embeddedDepth = 0;
        $child->embeddedBudget = new EmbeddedDocumentBudget($child->maxBytes);
        $child->invalidate();
        unset($this->embedded[$frame]);
    }

    private function embeddedContext(float $width, float $height): RenderingContext
    {
        $context = $this->context->withViewport($width, $height);
        $viewportStyle = "html{height:100vh;overflow:auto}\n";
        $documentStyle = $context->userAgentStylesheet ?? Css\HtmlUserAgent::DOCUMENT;
        $stylesheet = str_starts_with($documentStyle, $viewportStyle) ? $documentStyle : $viewportStyle.$documentStyle;

        return new RenderingContext($width, $height, $context->textMeasurer, $context->resourceLoader, $context->layoutMetrics, $context->defaultFont, $context->mediaFeatures, $stylesheet, $context->colors, $context->hyphenator, $context->replacedContentResolver, $context->colorLookup, $context->allowUnitlessLengths, $context->stableMeasurements);
    }

    private function renderEmbedded(Fragment $fragment): ?DisplayList
    {
        $frame = $fragment->node;
        if (!$frame instanceof \Dom\Element) {
            return null;
        }
        $viewport = $fragment->getContentBox();
        if ($this->embeddedDepth >= 3 || $viewport->width <= 0 || $viewport->height <= 0 || null === $source = EmbeddedDocument::read($frame, $this->resources->load(...))) {
            $this->forgetEmbedded($frame);

            return null;
        }
        $fingerprint = hash('xxh128', $source);
        $entry = $this->embedded[$frame] ?? null;
        if (null !== $entry && !$this->embeddedBudget->allows($entry['reservation'])) {
            $this->forgetEmbedded($frame);
            $entry = null;
        }
        if (null === $entry || $entry['source'] !== $fingerprint) {
            if (null !== $entry) {
                $this->forgetEmbedded($frame);
                $entry = null;
            }
            if (null === $reservation = $this->embeddedBudget->reserve(\strlen($source))) {
                return null;
            }
            $child = new HtmlRenderer($this->maxTextBytes)->createSession($source, $this->embeddedContext($viewport->width, $viewport->height));
            $child->resources = $this->resources;
            $child->embeddedBudget = $this->embeddedBudget;
            $child->embeddedDepth = $this->embeddedDepth + 1;
            $child->embeddedHost = $frame;
            $child->embeddedOwner = $this;
            $child->embeddedReservation = $reservation;
            $child->time = $this->time;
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

    /**
     * Sets a host-maintained element state without changing document attributes.
     */
    /** @param string|list<string> $texts */
    public function highlight(string $name, string|array $texts, bool $matchCase = false): void
    {
        $this->highlights = Text\HighlightRanges::register($this->highlights, $name, (array) $texts, $matchCase);
        $this->invalidate();
    }

    public function removeHighlight(string $name): void
    {
        $this->highlights = Text\HighlightRanges::register($this->highlights, $name, null);
        $this->invalidate();
    }

    public function setState(\Dom\Element $element, string $state, bool $enabled = true): void
    {
        if (!$this->containsElement($element) || !preg_match('/^[a-z][a-z0-9-]*$/D', $state) || \in_array($state, ['default', 'target', 'visited', 'active', 'focus', 'focus-visible', 'focus-within', 'hover', 'checked', 'enabled', 'disabled', 'required', 'optional', 'read-only', 'read-write', 'valid', 'invalid', 'user-valid', 'user-invalid', 'placeholder-shown', 'in-range', 'out-of-range', 'modal', 'popover-open', 'picker-active'], true)) {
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
        if (null !== $element && !$this->ownsSourceElement($element)) {
            throw new InvalidArgumentException('The listener target must belong to this document.');
        }
        $id = ++$this->listenerSequence;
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
        $this->dispatchEvent($event, false);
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
        $wrap = $wrap || null !== $this->activeModal();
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
            $elements = ReadingFlow::order(array_values($elements), $readingFlows, $this->composedParent(...), $result->getComputedStyle(...));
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
        $scrolling = false;
        foreach ($this->smoothScroll ?? [] as $element => $motion) {
            if (!$this->containsElement($element)) {
                $this->cancelSmoothScroll($element);
            } elseif ($this->scrollProgress($motion) < 1.0) {
                $scrolling = true;
            }
        }
        if ($scrolling) {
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
        if (!$this->ownsSourceElement($select) || 'select' !== $select->localName || !array_all($values, static fn ($value): bool => \is_string($value))) {
            throw new InvalidArgumentException('Selection requires a select element and string values.');
        }
        if ($dispatch && ControlState::isDisabled($select)) {
            return;
        }
        $this->setSelectedOptions($select, SelectOptions::selected($select, $values), $dispatch);
    }

    public function getSelectedValues(\Dom\Element $select): array
    {
        if (!$this->ownsSourceElement($select) || 'select' !== $select->localName) {
            throw new InvalidArgumentException('The selection target must be a select in this document.');
        }

        return array_map(SelectOptions::value(...), $this->selectedOptions($select));
    }

    public function isChecked(\Dom\Element $element): bool
    {
        if (!$this->ownsSourceElement($element)) {
            throw new InvalidArgumentException('The control must belong to this document.');
        }

        return $this->checked[$element] ?? $element->hasAttribute('checked');
    }

    public function getValue(\Dom\Element $element): string
    {
        if (!$this->ownsSourceElement($element)) {
            throw new InvalidArgumentException('The control must belong to this document.');
        }

        if ('select' === $element->localName) {
            return $this->getSelectedValues($element)[0] ?? '';
        }

        $value = $this->values[$element] ?? ControlValue::initial($element);
        if ('input' === $element->localName && 'range' === strtolower($element->getAttribute('type') ?? 'text')) {
            $model = NumericControl::range($element, $value);

            return NumberStepper::format($model['value'], $model['step'], $model['min']);
        }

        return $value;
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
        if (null !== $suggestions) {
            if (\count($suggestions) > 2000) {
                throw new LengthException('An input cannot retain more than 2000 suggestions.');
            }
            $bytes = 0;
            $owned = [];
            foreach ($suggestions as $suggestion) {
                if (!\is_string($suggestion) || 1 !== preg_match('//u', $suggestion)) {
                    throw new InvalidArgumentException('Suggestions must be valid UTF-8 strings.');
                }
                if (\strlen($suggestion) > $this->maxTextBytes - $bytes) {
                    throw new LengthException('Suggestions exceed the configured text size limit.');
                }
                $bytes += \strlen($suggestion);
                $owned[] = $suggestion;
            }
            $suggestions = $owned;
        }
        if ($suggestions === ($this->suggestions[$input] ?? null)) {
            return;
        }
        if (null === $suggestions) {
            unset($this->suggestions[$input]);
        } else {
            $this->suggestions[$input] = $suggestions;
        }
        $this->invalidate();
    }

    public function getCompletion(\Dom\Element $input): ?string
    {
        if ($input->ownerDocument !== $this->document || 'input' !== $input->localName) {
            throw new InvalidArgumentException('The completion target must be an input in this document.');
        }

        return Form\Datalist::completion($input, $this->getValue($input), $this->suggestions[$input] ?? null);
    }

    private function activeCompletion(\Dom\Element $input): ?string
    {
        if ('input' !== $input->localName || null === $completion = $this->getCompletion($input)) {
            return null;
        }
        $value = $this->getValue($input);
        $maxLength = trim($input->getAttribute('maxlength') ?? '');
        if (ctype_digit($maxLength) && mb_strlen($value) >= (int) $maxLength || \strlen($value) + \strlen($completion) > $this->maxTextBytes) {
            return null;
        }
        [$anchor, $caret] = $this->editor($input)->getSelection();

        return $anchor === $caret && $caret === preg_match_all('/\\X/u', $this->getValue($input)) ? $completion : null;
    }

    public function input(string $text): void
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
        if (!$this->ownsSourceElement($element) || 'input' !== $element->localName || !\in_array($type, ['checkbox', 'radio'], true)) {
            throw new InvalidArgumentException('The checked target must be a checkbox or radio input in this document.');
        }
        if ($dispatch && (ControlState::isDisabled($element) || $this->isBlocked($element))) {
            return;
        }
        if ('radio' === $type) {
            foreach (ControlState::radioGroups([$element]) as $group) {
                if (!\in_array($element, $group['elements'], true)) {
                    continue;
                }
                $automaticallyUnchecked = [];
                if ($checked) {
                    foreach ($group['elements'] as $radio) {
                        if ($radio !== $element && $this->isChecked($radio)) {
                            $automaticallyUnchecked[spl_object_id($radio)] = true;
                        }
                        $this->checked[$radio] = $radio === $element;
                    }
                } else {
                    $this->checked[$element] = false;
                }
                $groupChecked = array_any($group['elements'], $this->isChecked(...));
                foreach ($group['elements'] as $radio) {
                    $id = spl_object_id($radio);
                    $old = $this->radioState[$id] ?? null;
                    $this->radioState[$id] = [$radio, $radio->getAttribute('name') ?? '', $radio->hasAttribute('checked'), TreeScope::root($radio), ControlState::formOwner($radio), $radio === $element || ($old[5] ?? false) || isset($automaticallyUnchecked[$id]), $groupChecked];
                }
                break;
            }
        } else {
            $this->checked[$element] = $checked;
        }
        $this->invalidate();
        if ($dispatch) {
            $this->interacted[$element] = true;
            $this->dispatchSourceEvent(new DocumentEvent('change', $element));
        }
    }

    public function getTextSelection(\Dom\Element $element): array
    {
        return $this->editor($element)->getSelection();
    }

    public function setTextSelection(\Dom\Element $element, int $anchor, int $focus): void
    {
        $editor = $this->editor($element);
        $before = $editor->getSelection();
        $editor->setSelection($anchor, $focus);
        if ($before === $editor->getSelection()) {
            return;
        }
        $this->invalidate();
        $this->dispatchSourceEvent(new DocumentEvent('selectionchange', $element));
    }

    /** Returns false when the host may handle the key, null when the document owns it, or a form submission. */
    public function key(KeyboardEvent $key): FormSubmission|false|null
    {
        return $this->processKey($key, true);
    }

    /** Returns false when focus navigation reaches the document boundary. */
    public function tab(bool $backward = false, bool $wrap = true): bool
    {
        return false !== $this->processKey(new KeyboardEvent('Tab', null, $backward), $wrap);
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
        if (isset($this->embedded[$element])) {
            $child = $this->embedded[$element]['session'];
            if ('Tab' === $key->key && 'up' !== $key->phase) {
                return $child->tab($key->shift, false) || $this->focusNext($key->shift, $wrapFocus) ? null : false;
            }

            $submission = $child->processKey($key, true);
            if (false !== $submission) {
                return $submission;
            }

            return 'up' === $key->phase ? false : ($this->scrollKeyboard($key, $element) ? null : false);
        }
        if ('up' === $key->phase) {
            return $this->releaseKeyboard($element, $key);
        }
        $suggestionWasOpen = $this->isSuggestionPicker($element);
        $suggestionValue = $suggestionWasOpen ? $this->suggestionPicker['active'] : null;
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
        if (\in_array($key->key, ['Tab', 'ArrowRight'], true) && !$key->shift && !$key->control && !$key->alt && !$key->meta && !$element->hasAttribute('readonly') && null !== $completion = $this->activeCompletion($element)) {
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
        if ($this->eligibleSuggestionInput($element) && !$key->control && !$key->meta) {
            if ('ArrowDown' === $key->key && $key->alt) {
                $this->showPicker($element);

                return null;
            }
            if ($this->isSuggestionPicker($element) && \in_array($key->key, ['ArrowUp', 'ArrowDown'], true)) {
                $matches = $this->suggestionMatches($element);
                if ($matches) {
                    $index = array_search($this->suggestionPicker['active'], $matches, true);
                    $index = false === $index ? 0 : $index;
                    $index = ($index + ('ArrowUp' === $key->key ? -1 : 1) + \count($matches)) % \count($matches);
                    $this->suggestionPicker['active'] = $matches[$index];
                    $this->invalidate();
                    $this->revealSuggestion($element, $matches[$index]);
                }

                return null;
            }
            if ('ArrowDown' === $key->key && 'number' !== $type) {
                $this->showPicker($element);

                return null;
            }
        }
        if ('select' === $element->localName && !SelectOptions::isListBox($element)) {
            $open = \in_array($element, $this->topLayers, true);
            if (\in_array($key->key, ['Enter', 'Space', ' '], true)) {
                if ($open) {
                    if (null !== $option = $this->pickerOptions[$element] ?? null) {
                        $this->setSelectedOptions($element, [$option]);
                    }
                    if (!$this->containsElement($element)) {
                        return null;
                    }
                    $this->hidePicker($element);
                } else {
                    $this->showPicker($element);
                }

                return null;
            }
            if (!$open && 'ArrowDown' === $key->key) {
                $this->showPicker($element);

                return null;
            }
            if ($open && \in_array($key->key, ['ArrowUp', 'ArrowDown', 'Home', 'End', 'PageUp', 'PageDown', 'ArrowLeft', 'ArrowRight'], true)) {
                $options = SelectOptions::options($element);
                if ($options) {
                    $index = array_search($this->pickerOptions[$element] ?? null, $options, true);
                    $index = false === $index ? 0 : $index;
                    $index = match ($key->key) {
                        'Home' => 0,
                        'End' => \count($options) - 1,
                        'ArrowUp' => ($index - 1 + \count($options)) % \count($options),
                        'PageUp', 'ArrowLeft' => $this->pageOptionIndex($element, $options, $index, true, true),
                        'PageDown', 'ArrowRight' => $this->pageOptionIndex($element, $options, $index, false, true),
                        default => ($index + 1) % \count($options),
                    };
                    $this->pickerOptions[$element] = $options[$index];
                    $this->invalidate();
                    $this->revealPickerOption($element, $options[$index]);
                }

                return null;
            }
        }
        if ('select' === $element->localName && $element->hasAttribute('multiple') && \in_array($key->key, ['Space', ' '], true)) {
            $options = SelectOptions::options($element);
            $active = $this->pickerOptions[$element] ?? ($this->selectedOptions($element)[0] ?? ($options[0] ?? null));
            if (null !== $active && \in_array($active, $options, true)) {
                $this->activate($active);
            }

            return null;
        }
        if ('Enter' === $key->key && 'textarea' !== $element->localName) {
            if (\in_array($element->localName, ['button', 'a', 'area', 'summary', 'details'], true) || \in_array($type, ['button', 'submit', 'reset', 'image'], true)) {
                return $this->activate($element);
            }
            if (\in_array($element->localName, ['input', 'select'], true) && null !== $form = ControlState::formOwner($element)) {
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
        }
        if (\in_array($key->key, ['Space', ' '], true) && (\in_array($element->localName, ['button', 'summary', 'details'], true) || 'input' === $element->localName && \in_array($type, ['checkbox', 'radio', 'button', 'submit', 'reset'], true))) {
            if ('down' === $key->phase) {
                $this->keyboardPress = [$element, $this->invalidationGeneration];
                $this->invalidate();

                return null;
            }

            return $this->activate($element);
        }
        if ('select' === $element->localName && (\in_array($key->key, ['ArrowUp', 'ArrowDown', 'Home', 'End'], true) || SelectOptions::isListBox($element) && \in_array($key->key, ['PageUp', 'PageDown', 'ArrowLeft', 'ArrowRight'], true))) {
            $options = SelectOptions::options($element);
            if ($options) {
                $index = array_search($this->pickerOptions[$element] ?? ($this->selectedOptions($element)[0] ?? null), $options, true);
                $index = false === $index ? 0 : $index;
                $index = match ($key->key) {
                    'Home' => 0,
                    'End' => \count($options) - 1,
                    'ArrowUp' => max(0, $index - 1),
                    'PageUp', 'ArrowLeft' => $this->pageOptionIndex($element, $options, $index, true),
                    'PageDown', 'ArrowRight' => $this->pageOptionIndex($element, $options, $index, false),
                    default => min(\count($options) - 1, $index + 1),
                };
                $this->pickerOptions[$element] = $options[$index];
                $this->invalidate();
                if (!$element->hasAttribute('multiple') || $key->shift) {
                    $selected = $element->hasAttribute('multiple') && $key->shift ? $this->selectedOptions($element) : [];
                    if (!\in_array($options[$index], $selected, true)) {
                        $selected[] = $options[$index];
                    }
                    $this->setSelectedOptions($element, $selected);
                }
                if ($this->containsElement($element) && $this->containsElement($options[$index]) && $element->contains($options[$index])) {
                    $this->scrollIntoView($options[$index]);
                }
            }

            return null;
        }
        if ('input' === $element->localName && 'range' === $type && !$element->hasAttribute('readonly') && \in_array($key->key, ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'PageUp', 'PageDown'], true)) {
            $model = NumericControl::range($element, $this->getValue($element));
            $direction = \in_array($key->key, ['ArrowDown', 'ArrowLeft', 'PageDown'], true) ? -1 : 1;
            if (\in_array($key->key, ['ArrowLeft', 'ArrowRight'], true) && 'rtl' === ($this->render()->getComputedStyle($element)['direction'] ?? 'ltr')) {
                $direction *= -1;
            }
            $amount = \in_array($key->key, ['PageUp', 'PageDown'], true) ? max($model['step'], $model['max'] / 10 - $model['min'] / 10) : $model['step'];
            $value = match ($key->key) {
                'Home' => $model['min'],
                'End' => $model['max'],
                default => $model['value'] + $direction * $amount,
            };
            if (is_finite($value)) {
                $value = NumberStepper::constrain($value, $model['min'], $model['max'], $model['step']);
                if ($value !== $model['value']) {
                    $this->input(NumberStepper::format($value, $model['step'], $model['min']));
                    $this->dispatchRangeChange($element);
                }
            }

            return null;
        }
        if ('input' === $element->localName && 'number' === $type && \in_array($key->key, ['ArrowUp', 'ArrowDown'], true) && !$element->hasAttribute('readonly')) {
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

            return null;
        }
        if ('input' === $element->localName && 'radio' === $type && \in_array($key->key, ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'], true)) {
            $group = [];
            foreach ($this->elements('input') as $radio) {
                if ('radio' === strtolower($radio->getAttribute('type') ?? '') && $radio->getAttribute('name') === $element->getAttribute('name') && ControlState::formOwner($radio) === ControlState::formOwner($element) && TreeScope::root($radio) === TreeScope::root($element) && !ControlState::isDisabled($radio)) {
                    $group[] = $radio;
                }
            }
            if ($group) {
                $index = array_search($element, $group, true);
                $index = ((false === $index ? 0 : $index) + (\in_array($key->key, ['ArrowLeft', 'ArrowUp'], true) ? -1 : 1) + \count($group)) % \count($group);
                $this->activate($group[$index]);
            }

            return null;
        }
        if ('textarea' === $element->localName && \in_array($key->key, ['PageUp', 'PageDown'], true) && !$key->control && !$key->alt && !$key->meta) {
            $editor = $this->editor($element);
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

            return null;
        }
        if (ControlState::isTextControl($element, $type)) {
            $editor = $this->editor($element);
            $before = $editor->getSelection();
            $maxLength = trim($element->getAttribute('maxlength') ?? '');
            $edited = $editor->key($key, 'textarea' === $element->localName, $element->hasAttribute('readonly'), ctype_digit($maxLength) ? (int) $maxLength : null);
            if ($edited) {
                $this->invalidate();
                $this->interacted[$element] = true;
                $this->values[$element] = $editor->getText();
                $this->dispatch(new DocumentEvent('input', $element, ['value' => $editor->getText()]));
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
            if (\in_array($key->key, ['ArrowLeft', 'ArrowRight'], true)) {
                return null;
            }
        }
        if (\in_array($key->key, ['PageUp', 'PageDown', 'ArrowLeft', 'ArrowRight'], true) && !('input' === $element->localName && 'range' === $type)) {
            return $this->scrollKeyboard($key, $element) ? null : false;
        }

        return null;
    }

    public function pointer(float $x, float $y, bool $activate = false): ?\Dom\Element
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

    /** @return array{bool, float, float} Changed offsets and unconsumed axis deltas. */
    private function wheel(WheelEvent $wheel): array
    {
        if (0.0 === $wheel->deltaX && 0.0 === $wheel->deltaY || $wheel->x < 0 || $wheel->y < 0 || $wheel->x >= $this->context->width || $wheel->y >= $this->context->height) {
            return [false, 0.0, 0.0];
        }
        $result = $this->render();
        $target = $result->hitTest($wheel->x, $wheel->y);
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
        if ($this->isSuggestionPicker($target) && $this->eligibleSuggestionInput($target)) {
            $result = $this->render();
            $choice = $result->getHitWitness($wheel->x, $wheel->y)['suggestion'] ?? null;
            $geometry = $result->getScrollGeometry($target, 'picker');
            if (\is_string($choice) && \in_array($choice, $this->suggestionMatches($target), true) && null !== $geometry) {
                $offset = max(0.0, min($geometry->maxY, $geometry->offsetY + $deltaY));
                $consumed = $offset - $geometry->offsetY;
                if (0.0 !== $consumed) {
                    $this->pickerScroll[$target] = $offset;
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
            foreach ($this->elements('*') as $element) {
                $style = $result->getComputedStyle($element);
                $axis = $vertical ? 'y' : 'x';
                if (null !== $result->getScrollGeometry($element) && \in_array($style['overflow-'.$axis] ?? $style['overflow'] ?? 'visible', ['auto', 'scroll'], true) && $this->interactionVisible($element, $result) && !$this->isBlocked($element)) {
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

    /** @param list<\Dom\Element> $options */
    private function pageOptionIndex(\Dom\Element $select, array $options, int $index, bool $backward, bool $picker = false): int
    {
        $result = $this->render();
        $geometry = $result->getScrollGeometry($select, $picker ? 'picker' : null);
        $visible = [];
        if (null !== $geometry) {
            foreach ($options as $position => $option) {
                $bounds = $result->getBounds($option)[0] ?? null;
                if (null !== $bounds && $bounds->y >= $geometry->port->y - 1e-9 && $bounds->y + $bounds->height <= $geometry->port->y + $geometry->port->height + 1e-9) {
                    $visible[] = $position;
                }
            }
        }
        $next = $visible ? ($backward ? min($visible) - 1 : max($visible) + 1) : $index + ($backward ? -1 : 1);

        return max(0, min(\count($options) - 1, $next));
    }

    private function revealCaret(\Dom\Element $element): void
    {
        for ($container = $element; null !== $container; $container = $this->composedParent($container)) {
            if (!$this->containsElement($element) || !$this->containsElement($container)) {
                break;
            }
            if (null !== $offset = $this->render()->getScrollOffsetToReveal($element, $container, true)) {
                $this->scroll($container, $offset[0], $offset[1]);
            }
        }
        if (null !== $this->embeddedOwner) {
            $this->revealEmbeddedBounds($this->render()->getViewportBounds($element, null, true));
        }
    }

    /** @return array{bool, float, float} */
    private function scrollChain(\Dom\Element $target, float $deltaX, float $deltaY, bool $keyboard = false): array
    {
        $changed = false;
        for ($container = $target; null !== $container && (0.0 !== $deltaX || 0.0 !== $deltaY); $container = $this->composedParent($container)) {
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
                if (0.0 === $delta || ('x' === $axis ? $geometry->port->width : $geometry->port->height) <= 0 || !\in_array($style['overflow-'.$axis] ?? $style['overflow'] ?? 'visible', ['auto', 'scroll'], true)) {
                    continue;
                }
                $index = 'x' === $axis ? 0 : 1;
                $maximum = 'x' === $axis ? $geometry->maxX : $geometry->maxY;
                $amount = $keyboard ? $delta * $this->keyboardScrollStep($geometry, 'y' === $axis) : $delta;
                $offset[$index] = max(0.0, min($maximum, $offset[$index] + $amount));
                if ($offset[$index] !== $before[$index] || \in_array($style['overscroll-behavior-'.$axis] ?? $style['overscroll-behavior'] ?? 'auto', ['contain', 'none'], true)) {
                    $delta = 0.0;
                }
            }
            unset($delta);
            if ($offset !== $before) {
                $this->requestScroll($container, $offset[0], $offset[1], $keyboard);
                $changed = true;
            } elseif (!$keyboard && $this->cancelSmoothScroll($container)) {
                $this->invalidate();
                $changed = true;
            }
        }

        return [$changed, $deltaX, $deltaY];
    }

    private function keyboardScrollStep(ScrollGeometry $geometry, bool $vertical): float
    {
        $metrics = $this->context->textMeasurer->measure('M', $this->context->defaultFont);
        $unit = $vertical ? $metrics->ascent + $metrics->descent : $metrics->width;
        $extent = $vertical ? $geometry->port->height : $geometry->port->width;
        $step = $vertical ? max($unit, $extent - $unit) : max($unit, min(4 * $unit, $extent / 4));

        return max(0.0, $this->context->layoutMetrics?->constrainLength($step, 'keyboard-scroll-step', $vertical) ?? $step);
    }

    public function handlePointer(PointerEvent $pointer): ?FormSubmission
    {
        $pointerDownConsumed = $this->pointerDownConsumed;
        if ('up' === $pointer->type) {
            $this->pointerDownConsumed = null;
        }
        $hit = $this->render()->getHitWitness($pointer->x, $pointer->y);
        $scrollbar = null !== ($hit['axis'] ?? null);
        $control = $hit['control'] ?? null;
        $suggestion = $hit['suggestion'] ?? null;
        $mapImage = $hit['image-map'] ?? null;
        $element = $hit['element'] ?? null;
        $this->updatePointer($element);
        if ('down' === $pointer->type) {
            $this->pointerDownConsumed = false;
            $this->pressedScrollControl = null;
            $this->pressed = $this->selectionTarget = $this->rangeTarget = null;
            if (null !== $this->suggestionPicker) {
                $this->suggestionPicker['pressed'] = null;
            }
            $this->invalidate();
            $modal = $this->activeModal();
            if (0 === $pointer->button && $this->dismissOutside($mapImage ?? $element)) {
                $this->pointerDownConsumed = true;
                if (null !== $modal && $this->activeModal() === $modal && $this->focusCandidate($modal, $this->render())) {
                    $this->focus($modal);
                }

                return null;
            }
        }
        $ordinary = !$scrollbar && null === $control && !\is_string($suggestion) && null === ($this->suggestionPicker['pressed'] ?? null) && null === $this->embeddedPointer && (null === $element || !isset($this->embedded[$element])) && null === $this->rangeTarget && null === $this->selectionTarget;
        $target = $element ?? $this->document->documentElement;
        $this->dispatch($event = new DocumentEvent('pointer'.$pointer->type, $target, ['pointer' => $pointer]));
        if ($event->isDefaultPrevented() || 0 !== $pointer->button) {
            if (0 === $pointer->button && $ordinary) {
                if ('down' === $pointer->type) {
                    $this->capturePointerPress($element, $mapImage);
                } elseif ('up' === $pointer->type) {
                    return $this->releasePointerClick($element, $mapImage, $pointerDownConsumed);
                }
            }
            if ('up' === $pointer->type) {
                $this->pressedScrollControl = null;
                $this->pressed = $this->selectionTarget = $this->rangeTarget = null;
            }

            return null;
        }
        if (\is_string($suggestion) || null !== ($this->suggestionPicker['pressed'] ?? null)) {
            if (null === $this->suggestionPicker) {
                return null;
            }
            $owner = $this->suggestionPicker['owner'];
            $valid = $element === $owner && \is_string($suggestion) && $this->eligibleSuggestionInput($owner) && \in_array($suggestion, $this->suggestionMatches($owner), true);
            if ('down' === $pointer->type && $valid) {
                $this->pressed = $owner;
                $this->selectionTarget = $this->rangeTarget = null;
                $this->suggestionPicker['pressed'] = $suggestion;
                $this->suggestionPicker['active'] = $suggestion;
                $this->invalidate();
            } elseif ('move' === $pointer->type && $valid && $this->suggestionPicker['active'] !== $suggestion) {
                $this->suggestionPicker['active'] = $suggestion;
                $this->invalidate();
            } elseif ('up' === $pointer->type) {
                $pressed = $this->suggestionPicker['pressed'];
                $this->suggestionPicker['pressed'] = null;
                $this->pressed = $this->selectionTarget = $this->rangeTarget = null;
                if ($valid && $pressed === $suggestion) {
                    $this->commitSuggestion($owner, $suggestion);
                }
            }

            return null;
        }
        if (null !== $control || null !== $this->pressedScrollControl) {
            $this->pressed = $this->selectionTarget = $this->rangeTarget = $this->embeddedPointer = null;
            if ('down' === $pointer->type && null !== $control && !$control['disabled'] && $this->containsElement($control['element'])) {
                $this->pressedScrollControl = $control;
            } elseif ('up' === $pointer->type) {
                $pressed = $this->pressedScrollControl;
                $this->pressedScrollControl = null;
                if (null !== $control && null !== $pressed && $pressed['element'] === $control['element'] && $pressed['action'] === $control['action'] && ($pressed['target'] ?? null) === ($control['target'] ?? null)) {
                    $this->activateScrollControl($control);
                }
            }

            return null;
        }
        if ($scrollbar && 'move' !== $pointer->type) {
            if (null !== $element) {
                $this->cancelSmoothScroll($element);
            }
            $this->pressed = $this->selectionTarget = $this->rangeTarget = $this->embeddedPointer = null;
            $this->invalidate();

            return null;
        }
        $frame = $this->embeddedPointer ?? (null !== $element && isset($this->embedded[$element]) ? $element : null);
        if (null !== $frame && isset($this->embedded[$frame]) && $this->containsElement($frame) && $frame->ownerDocument === $this->document && !$this->isBlocked($frame)) {
            $point = $this->render()->getContentPoint($frame, $pointer->x, $pointer->y, null !== $this->embeddedPointer);
            if (null !== $point) {
                if ('down' === $pointer->type) {
                    $this->focus($frame);
                    $this->embeddedPointer = $frame;
                }
                if (!$this->containsElement($frame) || !isset($this->embedded[$frame]) || $this->isBlocked($frame)) {
                    $this->embeddedPointer = null;

                    return null;
                }
                $submission = $this->embedded[$frame]['session']->handlePointer(new PointerEvent($pointer->type, $point[0], $point[1], $pointer->button, $pointer->shift));
                if ('up' === $pointer->type) {
                    $this->embeddedPointer = null;
                }

                return $submission;
            }
        }
        if ('up' === $pointer->type) {
            $this->embeddedPointer = null;
        }
        if ('down' === $pointer->type) {
            $this->capturePointerPress($element, $mapImage);
            try {
                $this->focusPointerTarget($element, $mapImage);
            } catch (\Throwable $e) {
                $this->pressed = $this->selectionTarget = $this->rangeTarget = null;
                $this->invalidate();

                throw $e;
            }
        }
        if ('down' === $pointer->type && $this->pressed === $element && null !== $element && $this->canPressPointerTarget($element, $mapImage)) {
            $type = strtolower($element->getAttribute('type') ?? 'text');
            if ('input' === $element->localName && 'range' === $type && !$element->hasAttribute('readonly')) {
                $this->rangeTarget = $element;
                $this->rangeStartValue = $this->getValue($element);
                $this->rangeAt($element, $pointer->x);
            }
            if (ControlState::isTextControl($element, $type)) {
                $position = $this->render()->getTextPosition($element, $pointer->x, $pointer->y) ?? 0;
                $this->selectionAnchor = $pointer->shift ? $this->editor($element)->getSelection()[0] : $position;
                $this->selectionTarget = $element;
                $this->setTextSelection($element, $this->selectionAnchor, $position);
            }
        }
        if (\in_array($pointer->type, ['move', 'up'], true) && null !== $selection = $this->selectionTarget) {
            if ($this->containsElement($selection) && !ControlState::isDisabled($selection) && !$this->isBlocked($selection)) {
                $position = $this->render()->getTextPosition($selection, $pointer->x, $pointer->y, true);
                if (null !== $position) {
                    $this->setTextSelection($selection, $this->selectionAnchor, $position);
                }
            }
        }
        if (null !== $this->rangeTarget && \in_array($pointer->type, ['move', 'up'], true)) {
            $range = $this->rangeTarget;
            if ($this->containsElement($range) && !ControlState::isDisabled($range) && !$this->isBlocked($range) && !$range->hasAttribute('readonly')) {
                $this->rangeAt($range, $pointer->x);
                if ('up' === $pointer->type) {
                    $this->dispatchRangeChange($range, $this->rangeStartValue);
                }
            }
        }
        if ('up' === $pointer->type) {
            return $this->releasePointerClick($element, $mapImage, $pointerDownConsumed);
        }

        return null;
    }

    public function activate(\Dom\Element $element, ?float $x = null, ?float $y = null): ?FormSubmission
    {
        $source = null === $x && null === $y && !$this->containsElement($element) && $this->ownsSourceElement($element);
        if ($source) {
            foreach ($this->eventPath($element, true) ?? [] as $ancestor) {
                if ($ancestor?->hasAttribute('inert')) {
                    return null;
                }
            }
        }

        return $this->activateElement($element, $x, $y, !$source);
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
                'toggle-popover' => \in_array($target, $this->topLayers, true) ? $this->hidePopover($target) : $this->openPopover($target, $source),
                default => null,
            };
        }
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
        if ($this->textTargets) {
            $this->textTargets = [];
            $this->invalidate();
        }
        $textTarget = null;
        $textStart = null;
        $textElement = null;
        if ($patterns) {
            $this->discoverTextSources = true;
            $this->invalidate();
            try {
                $sources = $this->render()->getTextSources();
                foreach ($patterns as $pattern) {
                    $first = null;
                    foreach ($sources as [$owner, $source, $texts]) {
                        if (!preg_match($pattern, $source, $match, \PREG_OFFSET_CAPTURE)) {
                            continue;
                        }
                        [$text, $offset] = $match[1];
                        $nodes = [];
                        $position = null;
                        foreach ($texts as [$node, $raw, $start, $order]) {
                            if ($start < $offset + \strlen($text) && $start + \strlen($raw) > $offset) {
                                $nodes[] = $node;
                                $position ??= [$order, max(0, $offset - $start), $raw];
                            }
                        }
                        if ($nodes && (null === $first || $position < $first[0])) {
                            $first = [$position, $owner, $nodes];
                        }
                    }
                    if (null !== $first) {
                        $this->textTargets[] = [$pattern, $first[2]];
                        if (null === $textTarget) {
                            $textTarget = $first[1];
                            $textStart = [$first[2][0], $first[0][2], $first[0][1]];
                            $common = $this->shadowView['mirrors'][$first[2][0]] ?? $first[2][0];
                            foreach ($first[2] as $node) {
                                $mirror = $this->shadowView['mirrors'][$node] ?? $node;
                                while (null !== $common && !$common->contains($mirror)) {
                                    $common = $common->parentNode;
                                }
                            }
                            $textElement = null === $common ? null : ($this->shadowView['owners'][$common] ?? $common);
                            if (null !== $textElement && !$textElement instanceof \Dom\Element) {
                                $textElement = $textElement->parentElement;
                            }
                        }
                    }
                }
            } finally {
                $this->discoverTextSources = false;
                $this->invalidate();
            }
        }
        $id = rawurldecode($fragment);
        $target = $textElement ?? ('' === $id ? null : TreeScope::getElementById($this->document, $id));
        if ('' !== $id && null === $target && null !== $root = $this->document->documentElement) {
            Html\IdAttributes::mark($root);
            $target = TreeScope::getElementById($this->document, $id);
        }
        if ($this->target !== $target) {
            $this->target = $target;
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
        if (null !== $this->target && (!$this->containsElement($this->target))) {
            $this->target = null;
        }

        return $this->target;
    }

    public function setVisitedLinks(iterable $hrefs): void
    {
        $visited = [];
        foreach ($hrefs as $href) {
            if (!\is_string($href)) {
                throw new InvalidArgumentException('Visited links must be strings.');
            }
            if ('' !== $href = trim($href)) {
                $visited[$href] = true;
            }
        }
        if ($visited !== $this->visited) {
            $this->visited = $visited;
            $this->invalidate();
        }
    }

    public function markVisited(string $href): void
    {
        $href = trim($href);
        if ('' !== $href && !isset($this->visited[$href])) {
            $this->visited[$href] = true;
            $this->invalidate();
        }
    }

    public function getVisitedLinks(): array
    {
        return array_map('strval', array_keys($this->visited));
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
        if (!$this->ownsSourceElement($form) || 'form' !== $form->localName) {
            throw new InvalidArgumentException('The reset target must be a form in this document.');
        }
        $this->dispatchSourceEvent($event = new DocumentEvent('reset', $form));
        if ($event->isDefaultPrevented()) {
            return;
        }
        foreach (Submission::controls($form, 'input, textarea, select') as $element) {
            if (ControlState::formOwner($element) !== $form) {
                continue;
            }
            foreach ([$this->values, $this->checked, $this->selections, $this->editors, $this->interacted] as $storage) {
                unset($storage[$element]);
            }
        }
        foreach ($this->radioState as $id => $radio) {
            if (ControlState::formOwner($radio[0]) === $form) {
                $this->radioState[$id][5] = false;
            }
        }
        $this->normalizeRadios();
        $this->invalidate();
    }

    public function submit(\Dom\Element $form, ?\Dom\Element $submitter = null): ?FormSubmission
    {
        if (!$this->ownsSourceElement($form) || 'form' !== $form->localName) {
            throw new InvalidArgumentException('The submission target must be a form in this document.');
        }
        if (null !== $submitter && (!$this->ownsSourceElement($submitter) || ControlState::formOwner($submitter) !== $form || ControlState::isDisabled($submitter) || !Submission::isSubmitButton($submitter))) {
            throw new InvalidArgumentException('The submitter must be an enabled submit button associated with this form.');
        }
        foreach (Submission::controls($form, 'input, textarea, select') as $element) {
            if (ControlState::formOwner($element) === $form && !ControlState::isDisabled($element)) {
                $this->interacted[$element] = true;
            }
        }
        $this->invalidate();
        $values = [];
        $radioValidity = ControlState::radioValidity(Submission::controls($form, 'input'), $this->isChecked(...));
        foreach (Submission::controls($form) as $element) {
            $owner = ControlState::formOwner($element);
            if ($owner !== $form || ControlState::isDisabled($element)) {
                continue;
            }
            $type = \in_array($element->localName, ['input', 'button'], true) ? strtolower($element->getAttribute('type') ?? '') : '';
            if (\in_array($type, ['reset', 'button'], true) || Submission::isSubmitButton($element) && $element !== $submitter) {
                continue;
            }
            $value = $this->getValue($element);
            if (!$form->hasAttribute('novalidate') && !$submitter?->hasAttribute('formnovalidate')) {
                $valid = ConstraintValidator::control($element, $value, $this->isChecked($element), 'select' === $element->localName ? $this->getSelectedValues($element) : null, $radioValidity[$element] ?? null)[0];
                if (!$valid) {
                    if ($this->containsElement($element) && !$this->isBlocked($element)) {
                        $this->focus($element);
                    }

                    return null;
                }
            }
            if (\in_array($type, ['checkbox', 'radio'])) {
                if (!$this->isChecked($element)) {
                    continue;
                }
                $value = $element->getAttribute('value') ?? 'on';
            }
            if ('select' === $element->localName) {
                $selected = $this->getSelectedValues($element);
                if (!$selected) {
                    continue;
                }
                $value = $element->hasAttribute('multiple') ? $selected : $selected[0];
            }
            foreach (Submission::values($element, $value, $submitter) as $name => $submitted) {
                if (isset($values[$name])) {
                    $values[$name] = [...(array) $values[$name], ...(array) $submitted];
                } else {
                    $values[$name] = $submitted;
                }
            }
        }

        [$action, $method] = Submission::settings($form, $submitter);
        $submission = new FormSubmission($form, $action, $method, $values, $submitter);
        $this->dispatchSourceEvent($event = new DocumentEvent('submit', $form, ['submission' => $submission]));

        if ($event->isDefaultPrevented() || !$this->ownsSourceElement($form) || !$this->embeddedConnected()) {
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
        $previous = $this->modalFocus[$dialog] ?? null;
        unset($this->modalFocus[$dialog]);
        $this->removeLayer($dialog);
        $dialog->removeAttribute('open');
        if (null !== $returnValue) {
            $this->returnValues[$dialog] = $returnValue;
        }
        if (null !== $previous && $this->containsElement($previous) && !ControlState::isDisabled($previous) && !$this->isBlocked($previous)) {
            $this->focus($previous);
        } elseif (null !== $this->focused && $this->composedContains($dialog, $this->focused)) {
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

        return $this->returnValues[$dialog] ?? '';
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
        if (!$popover->hasAttribute('popover') || !\in_array($popover, $this->topLayers, true) || isset($this->modalFocus[$popover])) {
            return;
        }
        if (null === $state = $this->beforeToggle($popover, false)) {
            return;
        }
        if (!$state['connected']) {
            $this->removeLayer($popover);

            return;
        }
        foreach ($this->topLayers as $open) {
            if ($open !== $popover && !isset($this->modalFocus[$open]) && $this->composedContains($popover, $open)) {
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
        \in_array($popover, $this->topLayers, true) ? $this->hidePopover($popover) : $this->showPopover($popover);
    }

    public function showPicker(\Dom\Element $select): void
    {
        $input = 'input' === $select->localName;
        if (!$this->containsElement($select) || ($input ? !$this->eligibleSuggestionInput($select) : ('select' !== $select->localName || SelectOptions::isListBox($select) || ControlState::isDisabled($select) || $this->isBlocked($select)))) {
            throw new InvalidArgumentException('The picker target must be an interactive single-select or suggestion input in this document.');
        }
        if (\in_array($select, $this->topLayers, true)) {
            return;
        }
        $matches = $input ? $this->suggestionMatches($select) : [];
        $all = $input && !$matches;
        if ($all) {
            $matches = $this->suggestionMatches($select, true);
        }
        if ($input && !$matches) {
            return;
        }
        foreach ($this->topLayers as $layer) {
            if ('select' === $layer->localName || $this->isSuggestionPicker($layer)) {
                $this->hidePicker($layer);
            }
        }
        try {
            $this->focusElement($select, false, function () use ($select, $input, $matches, $all): void {
                if ($input) {
                    $this->suggestionPicker = ['owner' => $select, 'active' => $matches[0], 'all' => $all, 'pressed' => null];
                } else {
                    $options = SelectOptions::options($select);
                    if ($options) {
                        $this->pickerOptions[$select] = $this->selectedOptions($select)[0] ?? $options[0];
                    }
                }
                $this->pickerScroll[$select] = 0.0;
                $this->registerCloseWatcher($select, false);
                $this->topLayers[] = $select;
                $this->invalidate();
            });
        } catch (\Throwable $error) {
            $this->removeLayer($select);
            throw $error;
        }
        if ($this->getFocusedElement() !== $select || !$this->containsElement($select) || ControlState::isDisabled($select) || !\in_array($select, $this->topLayers, true) || $input && !$this->eligibleSuggestionInput($select)) {
            if ($this->containsElement($select)) {
                $this->hidePicker($select);
            } else {
                $this->removeLayer($select);
            }

            return;
        }
        if ($input && $this->isSuggestionPicker($select)) {
            $this->revealSuggestion($select, $this->suggestionPicker['active']);
        } elseif (null !== $option = $this->pickerOptions[$select] ?? null) {
            $this->revealPickerOption($select, $option);
        }
        $this->dispatch(new DocumentEvent('toggle', $select, ['oldState' => 'closed', 'newState' => 'open']));
    }

    public function hidePicker(\Dom\Element $select): void
    {
        if (!$this->containsElement($select) || !\in_array($select->localName, ['select', 'input'], true)) {
            throw new InvalidArgumentException('The picker target must be a select or input in this document.');
        }
        if (!\in_array($select, $this->topLayers, true)) {
            return;
        }
        unset($this->pickerOptions[$select], $this->pickerScroll[$select]);
        $this->removeLayer($select);
        $this->dispatch(new DocumentEvent('toggle', $select, ['oldState' => 'open', 'newState' => 'closed']));
    }

    private function revealPickerOption(\Dom\Element $select, \Dom\Element $option): void
    {
        $result = $this->render();
        $this->revealPickerBounds($select, $result, $result->getBounds($option)[0] ?? null);
    }

    private function revealPickerBounds(\Dom\Element $select, RenderingResult $result, ?Geometry\Rect $bounds): void
    {
        $geometry = $result->getScrollGeometry($select, 'picker');
        if (null === $geometry || null === $bounds) {
            return;
        }
        $offset = $geometry->offsetY;
        if ($bounds->y < $geometry->port->y) {
            $offset -= $geometry->port->y - $bounds->y;
        } elseif ($bounds->y + $bounds->height > $geometry->port->y + $geometry->port->height) {
            $offset += $bounds->y + $bounds->height - $geometry->port->y - $geometry->port->height;
        }
        $offset = max(0.0, min($geometry->maxY, $offset));
        if ($offset !== ($this->pickerScroll[$select] ?? 0.0)) {
            $this->pickerScroll[$select] = $offset;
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
            'layered' => $connected && \in_array($element, $this->topLayers, true),
        ];
    }

    /**
     * @return array{connected: bool, open: bool, popover: bool, layered: bool}|null the current state after listeners, or null when the transition was rejected
     */
    private function beforeToggle(\Dom\Element $element, bool $opening): ?array
    {
        if (isset($this->overlayTransitions[$element])) {
            return null;
        }
        $this->overlayTransitions[$element] = true;
        try {
            $this->dispatch($event = new DocumentEvent('beforetoggle', $element, ['oldState' => $opening ? 'closed' : 'open', 'newState' => $opening ? 'open' : 'closed']));

            return $opening && $event->isDefaultPrevented() ? null : $this->overlayState($element);
        } finally {
            unset($this->overlayTransitions[$element]);
        }
    }

    private function openDialog(\Dom\Element $dialog, bool $modal): void
    {
        $this->assertDialog($dialog);
        if (!$this->containsElement($dialog)) {
            throw new InvalidArgumentException('The dialog must be connected.');
        }
        if (isset($this->modalFocus[$dialog]) || !$modal && $dialog->hasAttribute('open')) {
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
            $this->modalFocus[$dialog] = $previous;
            $this->removeLayer($dialog);
            $this->topLayers[] = $dialog;
        }
        $this->registerCloseWatcher($dialog, true);
        foreach (array_reverse($this->topLayers) as $open) {
            if ($open !== $dialog && $this->containsElement($open) && $open->hasAttribute('popover') && !isset($this->modalFocus[$open]) && 'manual' !== $this->popoverMode($open) && !$this->composedContains($open, $dialog)) {
                $this->hidePopover($open);
            }
        }
        if (!$this->containsElement($dialog) || !$dialog->hasAttribute('open')) {
            unset($this->closeWatchers[$dialog]);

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

    private function activeModal(): ?\Dom\Element
    {
        foreach (array_reverse($this->topLayers) as $layer) {
            if (isset($this->modalFocus[$layer]) && $this->containsElement($layer) && $layer->hasAttribute('open')) {
                return $layer;
            }
        }

        return null;
    }

    private function embeddedConnected(): bool
    {
        if (null === $this->embeddedOwner) {
            return true;
        }
        $host = $this->embeddedHost;

        return null !== $host && $this->embeddedOwner->containsElement($host) && $host->ownerDocument === $this->embeddedOwner->document && ($this->embeddedOwner->embedded[$host]['session'] ?? null) === $this && $this->embeddedOwner->embedded[$host]['attributes'] === self::embeddedSourceSignature($host) && !$this->embeddedOwner->isBlocked($host);
    }

    private function isBlocked(\Dom\Element $element, ?\Dom\Element $mapImage = null, ?RenderingResult $result = null): bool
    {
        if ('area' === $element->localName && 'http://www.w3.org/1999/xhtml' === $element->namespaceURI) {
            if (null !== $mapImage && (!$this->containsElement($mapImage) || !\in_array($element, Html\ImageMap::areas($mapImage), true))) {
                return true;
            }
            if (null === $element = $mapImage ?? Html\ImageMap::image($element)) {
                return true;
            }
        }

        return !$this->embeddedConnected() || $this->isInert($element, $result) || null !== ($modal = $this->activeModal()) && !$this->composedContains($modal, $element);
    }

    private function dismissOutside(?\Dom\Element $target): bool
    {
        if ('area' === $target?->localName && 'http://www.w3.org/1999/xhtml' === $target->namespaceURI) {
            $target = Html\ImageMap::image($target);
        }
        foreach (array_reverse($this->topLayers) as $layer) {
            if (null !== $target && $this->composedContains($layer, $target)) {
                break;
            }
            if ('select' === $layer->localName || $this->isSuggestionPicker($layer)) {
                $this->hidePicker($layer);

                continue;
            }
            if (isset($this->modalFocus[$layer])) {
                if ('any' === strtolower($layer->getAttribute('closedby') ?? '')) {
                    $this->requestClose($layer);
                }

                return true;
            }
            if ('manual' !== $this->popoverMode($layer) && (null === $target || null === $layer->id || $target->getAttribute('popovertarget') !== $layer->id)) {
                $this->hidePopover($layer);
            }
        }

        return false;
    }

    private function dismissLayer(): bool
    {
        $this->pruneCloseWatchers();
        $this->rememberOpenDialogs();
        foreach (array_reverse(iterator_to_array($this->closeWatchers, false)) as $layer) {
            if (true === $this->closeWatchers[$layer]) {
                $modal = isset($this->modalFocus[$layer]);
                $mode = strtolower($layer->getAttribute('closedby') ?? '');
                $close = $modal ? 'none' !== $mode : \in_array($mode, ['any', 'closerequest'], true);
                if ($close) {
                    $this->requestClose($layer);
                }

                return $modal || $close;
            }
            if ('select' === $layer->localName || $this->isSuggestionPicker($layer)) {
                $this->hidePicker($layer);

                return true;
            }
            if ('manual' !== $this->popoverMode($layer)) {
                $this->hidePopover($layer);

                return true;
            }
        }

        return false;
    }

    private function popoverMode(\Dom\Element $element): string
    {
        $mode = strtolower($element->getAttribute('popover') ?? 'auto');

        return \in_array($mode, ['manual', 'hint'], true) ? $mode : 'auto';
    }

    private function removeLayer(\Dom\Element $element): void
    {
        unset($this->closeWatchers[$element]);
        unset($this->popoverInvokers[$element]);
        if ($this->isSuggestionPicker($element)) {
            $this->suggestionPicker = null;
        }
        $this->topLayers = array_values(array_filter($this->topLayers, static fn (\Dom\Element $layer): bool => $layer !== $element));
        $this->invalidate();
    }

    private function isInterested(\Dom\Element $element): bool
    {
        return $this->containsElement($element) && (null !== $this->focused && $this->containsElement($this->focused) && $this->composedContains($element, $this->focused) || null !== $this->hovered && $this->containsElement($this->hovered) && $this->composedContains($element, $this->hovered));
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
            foreach ($this->elements('[interestfor]') as $invoker) {
                if (!$this->isInterested($invoker) || $this->isBlocked($invoker)) {
                    continue;
                }
                $target = TreeScope::getElementById($invoker, trim($invoker->getAttribute('interestfor')));
                if (null === $target || !$target->hasAttribute('popover') || $target === $invoker || $this->isBlocked($target)) {
                    continue;
                }
                $active[$invoker] = $target;
                if (($this->interestActive[$invoker] ?? null) !== $target && !\in_array($target, $this->topLayers, true)) {
                    $this->showPopover($target);
                }
                if ($this->containsElement($target) && \in_array($target, $this->topLayers, true)) {
                    $this->interestShown[$target] = $invoker;
                    if ($this->isInterested($invoker)) {
                        $wanted[$target] = true;
                    }
                }
            }
            $this->interestActive = $active;
            $kept = new \SplObjectStorage();
            foreach ($this->interestShown as $target) {
                if (!$this->containsElement($target) || !$target->hasAttribute('popover')) {
                    continue;
                }
                if (!isset($wanted[$target]) && !$this->isInterested($target)) {
                    $this->hidePopover($target);
                }
                if (\in_array($target, $this->topLayers, true)) {
                    $anchor = $this->interestShown[$target];
                    $kept[$target] = null !== $anchor && $this->containsElement($anchor) ? $anchor : null;
                }
            }
            $this->interestShown = $kept;
        } finally {
            $this->updatingInterest = false;
        }
    }

    private function pruneLayers(): void
    {
        foreach ($this->modalFocus as $dialog) {
            $previous = $this->modalFocus[$dialog];
            if (null !== $previous && (!$this->containsElement($previous))) {
                $this->modalFocus[$dialog] = null;
            }
        }
        foreach ($this->topLayers as $layer) {
            if ($this->isSuggestionPicker($layer)) {
                if (!$this->eligibleSuggestionInput($layer) || !$matches = $this->suggestionMatches($layer)) {
                    unset($this->pickerScroll[$layer]);
                    $this->removeLayer($layer);

                    continue;
                }
                if (!\in_array($this->suggestionPicker['active'], $matches, true)) {
                    $this->suggestionPicker['active'] = $matches[0];
                }
                if (!\in_array($this->suggestionPicker['pressed'], $matches, true)) {
                    $this->suggestionPicker['pressed'] = null;
                }

                continue;
            }
            if (!$this->containsElement($layer) || ('select' === $layer->localName ? (ControlState::isDisabled($layer) || SelectOptions::isListBox($layer)) : (isset($this->modalFocus[$layer]) ? !$layer->hasAttribute('open') : !$layer->hasAttribute('popover')))) {
                unset($this->modalFocus[$layer], $this->pickerOptions[$layer], $this->pickerScroll[$layer]);
                $this->removeLayer($layer);
            }
        }
        $this->pruneCloseWatchers();
    }

    private function activationTarget(\Dom\Element $element): \Dom\Element
    {
        if ('http://www.w3.org/1999/xhtml' === $element->namespaceURI && 'details' === $element->localName && null === $this->summary($element)) {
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
        $value = NumberStepper::constrain($model['min'] * (1 - $fraction) + $model['max'] * $fraction, $model['min'], $model['max'], $model['step']);
        if ($value !== $model['value']) {
            $this->input(NumberStepper::format($value, $model['step'], $model['min']));
        }
    }

    private function setSelectedOptions(\Dom\Element $select, array $options, bool $dispatch = true): void
    {
        $this->selections[$select] = $options;
        $this->invalidate();
        if ($dispatch) {
            $this->interacted[$select] = true;
            $this->dispatchSourceEvent(new DocumentEvent('change', $select, ['values' => $this->getSelectedValues($select)]));
        }
    }

    private function selectedOptions(\Dom\Element $select): array
    {
        if (!isset($this->selections[$select])) {
            return SelectOptions::selected($select);
        }
        $selected = new \SplObjectStorage();
        foreach ($this->selections[$select] as $option) {
            $selected[$option] = true;
        }
        $result = [];
        foreach (SelectOptions::options($select) as $option) {
            if (isset($selected[$option])) {
                $result[] = $option;
                if (!$select->hasAttribute('multiple')) {
                    break;
                }
            }
        }

        return $result;
    }

    private function summary(\Dom\Element $details): ?\Dom\Element
    {
        return Html\Details::summary($details);
    }

    private function editor(\Dom\Element $element): TextEditor
    {
        if ($element->ownerDocument !== $this->document || !\in_array($element->localName, ['input', 'textarea'], true)) {
            throw new InvalidArgumentException('The editing target must be a text control in this document.');
        }
        $value = $this->getValue($element);
        if (!isset($this->editors[$element]) || $this->editors[$element]->getText() !== $value) {
            $this->editors[$element] = new TextEditor($value, $this->maxTextBytes);
            if (!isset($this->values[$element])) {
                $this->editors[$element]->setSelection(0, 0);
            }
        }

        return $this->editors[$element];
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
            if (!$this->containsElement($element) || !$this->containsElement($target) || $this->isBlocked($element) || $this->isBlocked($target) || !$this->composedContains($element, $target)) {
                return false;
            }
            $this->dispatch($event = new DocumentEvent('click', $target, ['scroll-marker' => $element]));
            if ($event->isDefaultPrevented() || !$this->containsElement($element) || !$this->containsElement($target) || $this->isBlocked($element) || $this->isBlocked($target) || !$this->composedContains($element, $target) || null === $offset = $this->render()->getScrollOffsetToReveal($target, $element, false, ['start', 'start'])) {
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

    private function sourceRevision(string $serialized): string
    {
        $nodes = [];
        foreach ((new \Dom\XPath($this->document))->query('descendant::node()', $this->document) as $node) {
            if ($node instanceof \Dom\Element || $node instanceof \Dom\Text) {
                $nodes[] = $node;
            }
            if ($node instanceof \Dom\Element) {
                foreach ($node->attributes as $attribute) {
                    $nodes[] = $attribute;
                }
            }
        }
        if (null !== $this->sourceNodes && $this->sourceNodes !== $nodes) {
            ++$this->sourceIdentityRevision;
        }
        $this->sourceNodes = $nodes;
        $revision = hash('xxh128', $serialized."\0".$this->sourceIdentityRevision);
        $base = Resource\UrlResolver::baseOf($this->document);

        return '' === $base || 'about:blank' === $base ? $revision : hash('xxh128', $revision."\0".$base);
    }

    private function activateElement(\Dom\Element $element, ?float $x, ?float $y, bool $focus, ?\Dom\Element $mapImage = null, bool $physical = false): ?FormSubmission
    {
        if ((null === $x) !== (null === $y) || null !== $x && (!is_finite($x) || !is_finite($y))) {
            if (!($focus ? $this->containsElement($element) : $this->ownsSourceElement($element)) || ControlState::isDisabled($element) || $this->isBlocked($element, $mapImage)) {
                return null;
            }
            $target = $this->activationTarget($element);
            if (ControlState::isDisabled($target) || $this->isBlocked($target, $mapImage)) {
                return null;
            }
            throw new InvalidArgumentException('Pointer activation requires two finite document coordinates.');
        }
        $result = $this->render();
        if (!($focus ? $this->containsElement($element) : $this->ownsSourceElement($element)) || (ControlState::isDisabled($element) || $this->isBlocked($element, $mapImage, $result))) {
            return null;
        }
        $origin = $element;
        $element = $this->activationTarget($element);
        if (ControlState::isDisabled($element) || $this->isBlocked($element, $mapImage, $result)) {
            return null;
        }
        $type = strtolower($element->getAttribute('type') ?? 'text');
        if (null !== $x && ControlState::isTextControl($element, $type)) {
            $this->focus($element);
            $result = $this->render();
            $position = $result->getTextPosition($element, $x, $y);
            if ($this->getFocusedElement() === $element && ($focus ? $this->containsElement($element) : $this->ownsSourceElement($element)) && !(ControlState::isDisabled($element) || $this->isBlocked($element, $mapImage, $result)) && null !== $position) {
                $this->setTextSelection($element, $position, $position);
            }
        }
        if ('http://www.w3.org/1999/xhtml' === $element->namespaceURI && 'input' === $element->localName && \in_array($type, ['checkbox', 'radio'], true)) {
            return $this->activateCheckable($origin, $element, $focus, $physical);
        }
        $labelDetails = 'label' === $element->localName && null !== ($details = $origin->closest('details')) && 'http://www.w3.org/1999/xhtml' === $details->namespaceURI && $element->contains($details);
        $event = new DocumentEvent('click', $origin);
        $focus ? $this->dispatch($event) : $this->dispatchSourceEvent($event);
        if ($event->isDefaultPrevented()) {
            return null;
        }
        $result = $this->render();
        if (!($focus ? $this->containsElement($element) : $this->ownsSourceElement($element)) || ControlState::isDisabled($element) || $this->isBlocked($element, $mapImage, $result)) {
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
                    $this->pickerOptions[$select] = $element;
                }
                $options = $this->selectedOptions($select);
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
        if ($focus && !$physical && null === $mapImage && $this->getFocusedElement() !== $element || !($focus ? $this->containsElement($element) : $this->ownsSourceElement($element)) || (ControlState::isDisabled($element) || $this->isBlocked($element, $mapImage, $result))) {
            return null;
        }
        if ('select' === $element->localName && !SelectOptions::isListBox($element)) {
            \in_array($element, $this->topLayers, true) ? $this->hidePicker($element) : $this->showPicker($element);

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
                        $this->dispatchSourceEvent(new DocumentEvent('toggle', $other, ['open' => false, 'oldState' => 'open', 'newState' => 'closed']));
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

        return $this->activateDefaultBehavior($element, $type);
    }

    private function openPopover(\Dom\Element $popover, ?\Dom\Element $source): void
    {
        if (!$this->containsElement($popover) || !$popover->hasAttribute('popover')) {
            throw new InvalidArgumentException('The popover must be a connected element with a popover attribute in this document.');
        }
        if (\in_array($popover, $this->topLayers, true)) {
            return;
        }
        if (null === ($state = $this->beforeToggle($popover, true)) || !$state['connected'] || !$state['popover'] || $state['layered']) {
            return;
        }
        $mode = $this->popoverMode($popover);
        foreach ($this->topLayers as $open) {
            if ($open->hasAttribute('popover') && !isset($this->modalFocus[$open]) && !$this->composedContains($open, $popover) && ('auto' === $mode && \in_array($this->popoverMode($open), ['auto', 'hint'], true) || 'hint' === $mode && 'hint' === $this->popoverMode($open))) {
                $this->hidePopover($open);
            }
        }
        $state = $this->overlayState($popover);
        if (!$state['connected'] || !$state['popover'] || $state['layered']) {
            return;
        }
        if (null !== $source && $this->containsElement($source) && TreeScope::root($source) === TreeScope::root($popover)) {
            $this->popoverInvokers[$popover] = $source;
        }
        $this->registerCloseWatcher($popover, false);
        $this->topLayers[] = $popover;
        $this->invalidate();
        $this->dispatch(new DocumentEvent('toggle', $popover, ['oldState' => 'closed', 'newState' => 'open']));
    }

    private function rememberDetails(\Dom\Element $details): void
    {
        $this->detailsState[spl_object_id($details)] = [$details, $details->getAttribute('name'), $details->hasAttribute('open'), TreeScope::root($details)];
    }

    private function ownsSourceElement(\Dom\Element $element): bool
    {
        return $element->ownerDocument === $this->document && ($element->isConnected || ($this->shadowRoots?->isActiveNode($element, $this->document) ?? false));
    }

    private function dispatchSourceEvent(DocumentEvent $event): void
    {
        $this->dispatchEvent($event, true);
    }

    private function dispatchEvent(DocumentEvent $event, bool $source): void
    {
        $path = $this->eventPath($event->target, $source);
        if (null === $path) {
            throw new InvalidArgumentException('The event target must belong to this document.');
        }
        $this->dispatchOnPath($event, $path);
    }

    /** @return list<\Dom\Element|null>|null */
    private function eventPath(\Dom\Element $target, bool $source): ?array
    {
        if (null !== $this->shadowView) {
            $this->refreshShadowView($this->sourceRevision($this->document->saveHtml()));
        }
        if (!($source ? $this->ownsSourceElement($target) : $this->containsElement($target))) {
            return null;
        }
        $path = [];
        for ($element = $target; null !== $element; $element = $source && null !== $this->shadowView && !isset($this->shadowView['parents'][$element]) ? $element->parentElement : $this->composedParent($element)) {
            $path[] = $element;
        }
        $path[] = null;

        return $path;
    }

    /** @param list<\Dom\Element|null> $path */
    private function dispatchOnPath(DocumentEvent $event, array $path): void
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

    private function layoutContext(): RenderingContext
    {
        $context = $this->context;
        if (null === $context->hyphenator) {
            return $context;
        }
        $this->cachedHyphenator ??= new Hyphenation\CachedHyphenator($context->hyphenator);

        return $this->hyphenationContext ??= new RenderingContext($context->width, $context->height, $context->textMeasurer, $context->resourceLoader, $context->layoutMetrics, $context->defaultFont, $context->mediaFeatures, $context->userAgentStylesheet, $context->colors, $this->cachedHyphenator, $context->replacedContentResolver, $context->colorLookup, $context->allowUnitlessLengths, $context->stableMeasurements);
    }

    private function interactionVisible(\Dom\Element $element, RenderingResult $result): bool
    {
        if (\in_array($result->getComputedStyle($element)['visibility'] ?? 'visible', ['hidden', 'collapse'], true)) {
            return false;
        }
        for ($ancestor = $element; null !== $ancestor; $ancestor = $this->composedParent($ancestor)) {
            $style = $result->getComputedStyle($ancestor);
            if ('none' === ($style['display'] ?? '') || 'collapse' === ($style['visibility'] ?? '') && \in_array($style['display'] ?? '', ['table-row', 'table-row-group', 'table-header-group', 'table-footer-group'], true)) {
                return false;
            }
        }

        return true;
    }

    private function setTextValue(\Dom\Element $element, string $text, bool $dispatch, bool $openSuggestions): void
    {
        if (!$this->ownsSourceElement($element) || !\in_array($element->localName, ['input', 'textarea'], true) || 'input' === $element->localName && \in_array(strtolower($element->getAttribute('type') ?? 'text'), ['checkbox', 'radio', 'button', 'submit', 'reset', 'image'], true)) {
            throw new InvalidArgumentException('The value target must be a text-value input or textarea in this document.');
        }
        if (\strlen($text) > $this->maxTextBytes) {
            throw new LengthException('The edited value exceeds the configured size limit.');
        }
        if (1 !== preg_match('//u', $text)) {
            throw new InvalidArgumentException('The edited value must be valid UTF-8.');
        }
        if ('input' === $element->localName && 'range' === strtolower($element->getAttribute('type') ?? 'text')) {
            $model = NumericControl::range($element, $text);
            $text = NumberStepper::format($model['value'], $model['step'], $model['min']);
        }
        $changed = $this->getValue($element) !== $text;
        $this->values[$element] = $text;
        if ($changed) {
            unset($this->editors[$element]);
            $this->invalidate();
        }
        if ($dispatch) {
            $this->interacted[$element] = true;
            $this->invalidate();
            $this->dispatchSourceEvent(new DocumentEvent('input', $element, ['value' => $text]));
        }
        if ($dispatch && $openSuggestions) {
            $this->refreshSuggestionPicker($element);
        }
    }

    /**
     * @psalm-assert-if-true !null $this->suggestionPicker
     */
    private function isSuggestionPicker(\Dom\Element $input): bool
    {
        return ($this->suggestionPicker['owner'] ?? null) === $input;
    }

    private function eligibleSuggestionInput(\Dom\Element $input): bool
    {
        return $this->containsElement($input) && Form\Datalist::hasSource($input, $this->suggestions[$input] ?? null) && !$input->hasAttribute('readonly') && !ControlState::isDisabled($input) && !$this->isBlocked($input);
    }

    /** @return list<string> */
    private function suggestionMatches(\Dom\Element $input, bool $all = false): array
    {
        return Form\Datalist::matches($input, $this->getValue($input), $this->suggestions[$input] ?? null, $all || $this->isSuggestionPicker($input) && $this->suggestionPicker['all']);
    }

    private function refreshSuggestionPicker(\Dom\Element $input): void
    {
        if ($this->focused !== $input || !$this->eligibleSuggestionInput($input)) {
            return;
        }
        if ($this->isSuggestionPicker($input)) {
            $this->suggestionPicker['all'] = false;
            $this->suggestionPicker['pressed'] = null;
            $matches = $this->suggestionMatches($input);
            if (!$matches) {
                $this->hidePicker($input);
            } else {
                $this->suggestionPicker['active'] = $matches[0];
                $this->pickerScroll[$input] = 0.0;
                $this->invalidate();
            }
        } elseif ($this->suggestionMatches($input)) {
            $this->showPicker($input);
        }
    }

    private function commitSuggestion(\Dom\Element $input, string $value): void
    {
        if (!$this->isSuggestionPicker($input)) {
            return;
        }
        if ($this->getFocusedElement() !== $input || !$this->eligibleSuggestionInput($input) || !\in_array($value, $this->suggestionMatches($input), true)) {
            if ($this->containsElement($input)) {
                $this->hidePicker($input);
            }

            return;
        }
        $this->setTextValue($input, $value, true, false);
        if ($this->containsElement($input) && $this->isSuggestionPicker($input)) {
            $this->hidePicker($input);
        }
        if ($this->getFocusedElement() === $input && $this->eligibleSuggestionInput($input) && $this->getValue($input) === $value) {
            $this->dispatchSourceEvent(new DocumentEvent('change', $input, ['value' => $value]));
        }
    }

    private function revealSuggestion(\Dom\Element $input, string $value): void
    {
        $result = $this->render();
        $pending = [$result->getLayout()];
        while ($pending) {
            $fragment = array_pop($pending);
            if ($fragment->node === $input && 'suggestion' === $fragment->pseudoElement && ($fragment->style['-renderer-suggestion-value'] ?? null) === $value) {
                $this->revealPickerBounds($input, $result, $fragment->bounds);

                return;
            }
            foreach ($fragment->children as $child) {
                $pending[] = $child;
            }
        }
    }

    /** @return iterable<\Dom\Element> */
    private function focusCandidates(RenderingResult $result, ?string $attribute = null): iterable
    {
        foreach ($this->elements(self::FOCUS_CANDIDATES) as $element) {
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
            foreach ($this->elements('iframe') as $frame) {
                $child = ($this->embedded[$frame] ?? [])['session'] ?? null;
                if (null === $child) {
                    continue;
                }
                $eligible = !$applied && $this->containsElement($frame) && !ControlState::isDisabled($frame) && !$this->isBlocked($frame) && $this->interactionVisible($frame, $result) && $result->getBounds($frame);
                if ($child->processInitialFocus($eligible ? $child->render() : null)) {
                    $applied = true;
                    $current = $this->render();
                    if ($this->containsElement($frame) && (($this->embedded[$frame] ?? [])['session'] ?? null) === $child && !ControlState::isDisabled($frame) && !$this->isBlocked($frame) && $this->interactionVisible($frame, $current) && $current->getBounds($frame) && null !== $child->getFocusedElement()) {
                        $this->focus($frame);
                    }
                }
            }
        }

        return $applied;
    }

    private function notifyLiveRegions(RenderingResult $result, string $serialized): void
    {
        if (!$this->embeddedConnected() || null === $this->shadowView && !str_contains($serialized, 'aria-live') && !str_contains($serialized, 'role=')) {
            $this->liveRegions = [];
            $this->liveRegionsPending = false;

            return;
        }
        [$next, $events] = Html\LiveRegions::update($this->document, $result, $this->liveRegions, $this->maxTextBytes, $this->shadowView);
        $this->liveRegions = $next;
        $this->liveRegionsPending = false;
        if (!$events) {
            return;
        }
        $this->notifyingLiveRegions = true;
        try {
            foreach ($events as [$element, $previous, $text, $politeness]) {
                $path = $this->eventPath($element, false);
                if (!$this->embeddedConnected() || null === $path || Html\LiveRegions::politeness($element) !== $politeness || array_any($path, static fn (?\Dom\Element $ancestor): bool => null !== $ancestor && ($ancestor->hasAttribute('inert') || 'true' === strtolower(trim($ancestor->getAttribute('aria-hidden') ?? ''))))) {
                    continue;
                }
                $this->dispatchOnPath(new DocumentEvent('liveregionchange', $element, ['previousText' => $previous, 'text' => $text, 'politeness' => $politeness]), $path);
            }
        } finally {
            $this->notifyingLiveRegions = false;
        }
    }

    private function normalizeRadios(): void
    {
        $roots = [$this->document];
        if (null !== $this->shadowView) {
            foreach ($this->shadowView['roots'] as $host) {
                $roots[] = $this->shadowView['roots'][$host];
            }
        }
        $next = [];
        foreach ($roots as $root) {
            foreach (ControlState::radioGroups($root) as $group) {
                $winner = null;
                $priority = -1;
                foreach ($group['elements'] as $radio) {
                    $old = $this->radioState[spl_object_id($radio)] ?? null;
                    $attribute = $radio->hasAttribute('checked');
                    $checked = $this->checked[$radio] ?? $attribute;
                    if (null !== $old && !$old[5] && $old[2] !== $attribute) {
                        $checked = $attribute;
                    }
                    $this->checked[$radio] = $checked;
                    if (!$checked) {
                        continue;
                    }
                    $current = null === $old || $old[1] !== $group['name'] || $old[3] !== $root || $old[4] !== ControlState::formOwner($radio) || !$old[5] && $old[2] !== $attribute ? 1 : 0;
                    if ($current >= $priority) {
                        $winner = $radio;
                        $priority = $current;
                    }
                }
                foreach ($group['elements'] as $radio) {
                    $id = spl_object_id($radio);
                    $old = $this->radioState[$id] ?? null;
                    $automaticallyUnchecked = $radio !== $winner && $this->checked[$radio];
                    $this->checked[$radio] = $radio === $winner;
                    $next[$id] = [$radio, $group['name'], $radio->hasAttribute('checked'), $root, ControlState::formOwner($radio), ($old[5] ?? false) || $automaticallyUnchecked, null !== $winner];
                }
            }
        }
        $this->radioState = $next;
    }

    private function pruneEventListeners(): void
    {
        foreach ($this->listeners as $type => $listeners) {
            foreach ($listeners as $id => [$element]) {
                if (null === $element || $this->ownsSourceElement($element)) {
                    continue;
                }
                foreach ($this->controlEventTargets as [$target]) {
                    if ($element->contains($target)) {
                        continue 2;
                    }
                }
                unset($this->listeners[$type][$id]);
            }
        }
    }

    private function activateCheckable(\Dom\Element $origin, \Dom\Element $element, bool $focus, bool $physical = false): ?FormSubmission
    {
        $id = spl_object_id($element);
        if (isset($this->controlEventTargets[$id])) {
            return null;
        }
        $this->synchronizeActivationRadios();
        $checked = $this->isChecked($element);
        $radio = null;
        $type = strtolower($element->getAttribute('type') ?? '');
        if ('radio' === $type) {
            foreach (ControlState::radioGroups([$element]) as $group) {
                if (!\in_array($element, $group['elements'], true)) {
                    continue;
                }
                foreach ($group['elements'] as $member) {
                    if ($this->isChecked($member)) {
                        $radio = $member;
                        break;
                    }
                }
                break;
            }
        }
        $this->controlEventTargets[$id] = [$element, 1];
        try {
            if ('checkbox' === $type || !$checked) {
                $this->setChecked($element, 'radio' === $type || !$checked);
            } else {
                $this->radioState[$id][5] = true;
            }
            if (!($focus ? $this->containsElement($origin) : $this->ownsSourceElement($origin))) {
                return null;
            }
            $event = new DocumentEvent('click', $origin);
            $focus ? $this->dispatch($event) : $this->dispatchSourceEvent($event);
            $this->synchronizeActivationRadios();
            $type = strtolower($element->getAttribute('type') ?? '');
            if ('radio' === $type && isset($this->radioState[$id])) {
                $this->radioState[$id][5] = true;
            }
            if ($event->isDefaultPrevented()) {
                if ($this->ownsSourceElement($element)) {
                    if ('checkbox' === $type) {
                        $this->setChecked($element, $checked);
                    } elseif ('radio' === $type) {
                        if (null === $radio) {
                            $this->setChecked($element, false);
                        } else {
                            foreach (ControlState::radioGroups([$element]) as $group) {
                                if (\in_array($element, $group['elements'], true) && \in_array($radio, $group['elements'], true)) {
                                    $this->setChecked($radio, true);
                                    break;
                                }
                            }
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
            if ($this->ownsSourceElement($element) && ('checkbox' === $type || 'radio' === $type && !$checked && $this->isChecked($element))) {
                $this->dispatchCheckedEvents($element);
            }
            if (!($focus ? $this->containsElement($element) : $this->ownsSourceElement($element)) || ControlState::isDisabled($element) || $this->isBlocked($element)) {
                return null;
            }

            return $this->activateDefaultBehavior($element, strtolower($element->getAttribute('type') ?? ''));
        } finally {
            $this->releaseControlTarget($element);
        }
    }

    private function dispatchCheckedEvents(\Dom\Element $element): void
    {
        $this->interacted[$element] = true;
        $this->invalidate();
        $id = spl_object_id($element);
        $entry = $this->controlEventTargets[$id] ?? [$element, 0];
        ++$entry[1];
        $this->controlEventTargets[$id] = $entry;
        try {
            $this->dispatchSourceEvent(new DocumentEvent('input', $element, ['value' => $this->getValue($element)]));
            $path = $this->eventPath($element, true);
            if (null === $path) {
                $path = [];
                for ($target = $element; null !== $target; $target = $target->parentElement) {
                    $path[] = $target;
                }
            }
            $this->dispatchOnPath(new DocumentEvent('change', $element), $path);
        } finally {
            $this->releaseControlTarget($element);
        }
    }

    private function releaseControlTarget(\Dom\Element $element): void
    {
        $id = spl_object_id($element);
        if (0 === --$this->controlEventTargets[$id][1]) {
            unset($this->controlEventTargets[$id]);
            if (!$this->ownsSourceElement($element)) {
                unset($this->checked[$element], $this->radioState[$id]);
            }
        }
        $this->pruneEventListeners();
    }

    private function synchronizeActivationRadios(): void
    {
        $serialized = $this->document->saveHtml();
        if (\strlen($serialized) > $this->maxBytes) {
            throw new LengthException('The document exceeds the configured size limit.');
        }
        $this->refreshShadowView($this->sourceRevision($serialized));
        $this->normalizeRadios();
    }

    private function activateDefaultBehavior(\Dom\Element $element, string $type): ?FormSubmission
    {
        if (\in_array($element->localName, ['button', 'input'], true) && $element->hasAttribute('commandfor')) {
            $this->invokeCommand($element);

            return null;
        }
        if (\in_array($element->localName, ['button', 'input'], true) && $element->hasAttribute('popovertarget')) {
            if (null !== $target = TreeScope::getElementById($element, $element->getAttribute('popovertarget'))) {
                if ($target->hasAttribute('popover')) {
                    match (strtolower($element->getAttribute('popovertargetaction') ?? 'toggle')) {
                        'show' => $this->openPopover($target, $element),
                        'hide' => $this->hidePopover($target),
                        default => \in_array($target, $this->topLayers, true) ? $this->hidePopover($target) : $this->openPopover($target, $element),
                    };
                }
            }

            return null;
        }
        if (\in_array($element->localName, ['button', 'input'], true) && 'reset' === $type && null !== $form = ControlState::formOwner($element)) {
            $this->reset($form);

            return null;
        }
        if (('button' === $element->localName && !\in_array($type, ['button', 'reset'], true) || 'input' === $element->localName && \in_array($type, ['submit', 'image'], true)) && null !== $form = ControlState::formOwner($element)) {
            return $this->submit($form, $element);
        }

        return null;
    }

    private function refreshEmbeddedContext(\Dom\Element $frame, self $child, ?Geometry\Rect $viewport = null): bool
    {
        if (null !== $this->embeddedOwner && null !== $this->embeddedHost) {
            $this->embeddedOwner->refreshEmbeddedContext($this->embeddedHost, $this);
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
            $child->resources = $this->resources;
            $child->resolver = null;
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

        return null !== $entry && $entry['session'] === $child && $child->embeddedOwner === $this && $child->embeddedHost === $frame && $this->containsElement($frame) && $entry['attributes'] === self::embeddedSourceSignature($frame) ? $entry : null;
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
    private function reveal(\Dom\Element $element, string $block = 'nearest', ?Geometry\Rect $contentBounds = null): void
    {
        if ('nearest' !== $block) {
            if (!$this->containsElement($element)) {
                throw new InvalidArgumentException('The scroll target must be connected to this document.');
            }
            $result = $this->render();
            for ($ancestor = $element; null !== $ancestor; $ancestor = $this->composedParent($ancestor)) {
                if ('horizontal-tb' !== strtolower($result->getComputedStyle($ancestor)['writing-mode'] ?? 'horizontal-tb')) {
                    $block = 'nearest';
                    $contentBounds = null;
                    break;
                }
            }
        }
        $alignment = ['nearest', $block];
        for ($container = $this->composedParent($element); null !== $container; $container = $this->composedParent($container)) {
            if (null !== $offset = $this->render()->getScrollOffsetToReveal($element, $container, false, $alignment, $contentBounds)) {
                $this->scroll($container, $offset[0], $offset[1]);
            }
        }
        $this->revealEmbeddedBounds($this->render()->getViewportBounds($element));
    }

    private function revealEmbeddedBounds(?Geometry\Rect $bounds): void
    {
        $session = $this;
        while (null !== $bounds && null !== $owner = $session->embeddedOwner) {
            $host = $session->embeddedHost;
            if (null === $host || null === $owner->ownedEmbeddedEntry($host, $session)) {
                break;
            }
            for ($container = $owner->composedParent($host); null !== $container; $container = $owner->composedParent($container)) {
                if (null !== $offset = $owner->render()->getScrollOffsetToReveal($host, $container, false, ['nearest', 'nearest'], $bounds)) {
                    $owner->scroll($container, $offset[0], $offset[1]);
                }
            }
            $bounds = $owner->render()->getViewportBounds($host, $bounds);
            $session = $owner;
        }
    }

    private function requestScroll(\Dom\Element $element, float $x, float $y, bool $allowSmooth): void
    {
        if ($element->ownerDocument !== $this->document || !is_finite($x) || !is_finite($y)) {
            throw new InvalidArgumentException('Invalid scroll target or coordinates.');
        }
        $result = $this->render();
        $geometry = $result->getScrollGeometry($element);
        $offset = null === $geometry ? [0.0, 0.0] : [max(0.0, min($geometry->maxX, $x)), max(0.0, min($geometry->maxY, $y))];
        $previous = $this->getScroll($element);
        $motion = $this->smoothScroll[$element] ?? null;
        if ($allowSmooth && null !== $motion && $motion['target'] === $offset) {
            return;
        }
        if ($offset !== $previous || null !== $motion) {
            $directions = $this->scrollDirections[$element] ?? [];
            if ($offset[0] !== $previous[0]) {
                $directions = array_values(array_diff($directions, ['left', 'right']));
                $directions[] = $offset[0] > $previous[0] ? 'right' : 'left';
            }
            if ($offset[1] !== $previous[1]) {
                $directions = array_values(array_diff($directions, ['top', 'bottom']));
                $directions[] = $offset[1] > $previous[1] ? 'bottom' : 'top';
            }
            $this->scrollDirections[$element] = $directions;
            $smooth = $allowSmooth && $offset !== $previous && 'reduce' !== ($this->context->mediaFeatures['prefers-reduced-motion'] ?? null) && 'smooth' === strtolower(trim($result->getComputedStyle($element)['scroll-behavior'] ?? 'auto'));
            if ($smooth) {
                $this->smoothScroll ??= new \WeakMap();
                $this->smoothScroll[$element] = ['from' => $previous, 'target' => $offset, 'start' => $this->time, 'revision' => $this->revision, 'context' => $this->contextGeneration];
                $this->scroll[$element] = $previous;
            } else {
                $precise = null !== $motion || \is_string(($this->scroll[$element] ?? [null])[0]);
                $this->cancelSmoothScroll($element);
                $this->scroll[$element] = $precise ? array_map(static fn (float $value): string => \sprintf('%.17H', $value), $offset) : $offset;
            }
            $this->invalidateResult(false, true);
            $this->dispatch(new DocumentEvent('scroll', $element, ['x' => $offset[0], 'y' => $offset[1]]));
        }
    }

    private function scrollProgress(array $motion, ?string $revision = null): float
    {
        if ($motion['context'] !== $this->contextGeneration || null !== $revision && $motion['revision'] !== $revision || 'reduce' === ($this->context->mediaFeatures['prefers-reduced-motion'] ?? null)) {
            return 1.0;
        }
        $progress = max(0.0, min(1.0, ($this->time - $motion['start']) / .15));

        return 1.0 - (1.0 - $progress) ** 2;
    }

    private function cancelSmoothScroll(\Dom\Element $element): bool
    {
        if (!isset($this->smoothScroll[$element])) {
            return false;
        }
        unset($this->smoothScroll[$element]);
        if (0 === \count($this->smoothScroll)) {
            $this->smoothScroll = null;
        }

        return true;
    }

    private function focusCandidate(\Dom\Element $element, RenderingResult $result): bool
    {
        $host = $this->embeddedHost;
        if (null !== $this->embeddedOwner) {
            if (null === $host || !$this->embeddedOwner->focusCandidate($host, $this->embeddedOwner->render())) {
                return false;
            }
            $result = $this->render();
        }

        if ('details' === $element->localName && null !== $this->summary($element) || 'summary' === $element->localName && ('details' !== $element->parentElement?->localName || $this->summary($element->parentElement) !== $element)) {
            return false;
        }
        $visual = 'area' === $element->localName ? Html\ImageMap::image($element) : $element;

        return null !== $visual && $this->containsElement($element) && $this->interactionVisible($visual, $result) && $result->getBounds($visual) && !(ControlState::isDisabled($element) || $this->isBlocked($element, null, $result) || $this->isBlocked($visual, null, $result)) && 'hidden' !== $element->getAttribute('type');
    }

    private function focusPointerTarget(?\Dom\Element $element, ?\Dom\Element $mapImage): void
    {
        $result = $this->render();
        if (null !== $element && !$this->isBlocked($element, $mapImage, $result)) {
            for ($candidate = $element; null !== $candidate; $candidate = $this->composedParent($candidate)) {
                if ($candidate->matches(self::FOCUS_CANDIDATES) && $this->focusCandidate($candidate, $result)) {
                    $this->focusElement($candidate, false, null, false);

                    return;
                }
            }
        }
        $modal = null !== $element && $this->isBlocked($element, $mapImage, $result) ? null : $this->activeModal();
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

    private function releasePointerClick(?\Dom\Element $element, ?\Dom\Element $mapImage, ?bool $pointerDownConsumed): ?FormSubmission
    {
        $pressed = $this->pressed;
        $this->pressed = $this->selectionTarget = $this->rangeTarget = null;
        $this->invalidate();
        if (false === $pointerDownConsumed) {
            $this->dismissNonModalOutside($pressed, $element);
        }
        if (null !== $pressed && null !== $element) {
            $action = $this->activationTarget($pressed);
            if ($element === $pressed || $this->activationTarget($element) === $action) {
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
        if (null !== $this->shadowView) {
            $this->refreshShadowView($this->sourceRevision($this->document->saveHtml()));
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
            if (null !== $previous && $this->containsElement($previous) && ('select' === $previous->localName || $this->isSuggestionPicker($previous))) {
                $this->hidePicker($previous);
            }
            $this->focused = $element;
            if (null !== $element && 'select' === $element->localName && SelectOptions::isListBox($element)) {
                $options = SelectOptions::options($element);
                if (!\in_array($this->pickerOptions[$element] ?? null, $options, true)) {
                    $active = $this->selectedOptions($element)[0] ?? ($options[0] ?? null);
                    if (null !== $active) {
                        $this->pickerOptions[$element] = $active;
                    }
                }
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

    private function rememberOpenDialogs(): void
    {
        foreach ($this->elements('dialog[open]') as $dialog) {
            if (!isset($this->closeWatchers[$dialog])) {
                $this->closeWatchers[$dialog] = true;
            }
        }
    }

    private function registerCloseWatcher(\Dom\Element $element, bool $isDialog): void
    {
        $this->rememberOpenDialogs();
        unset($this->closeWatchers[$element]);
        $this->closeWatchers[$element] = $isDialog;
    }

    private function pruneCloseWatchers(): void
    {
        $stale = [];
        foreach ($this->closeWatchers as $element) {
            if (!$this->containsElement($element) || true === $this->closeWatchers[$element] && !$element->hasAttribute('open')) {
                $stale[] = $element;
            }
        }
        foreach ($stale as $element) {
            unset($this->closeWatchers[$element]);
        }
    }

    private function topmostDialog(): ?\Dom\Element
    {
        foreach (array_reverse(iterator_to_array($this->closeWatchers, false)) as $element) {
            if (true === $this->closeWatchers[$element]) {
                return $element;
            }
        }

        return null;
    }

    private function dismissNonModalOutside(?\Dom\Element $pressed, ?\Dom\Element $element): void
    {
        $this->pruneCloseWatchers();
        $this->rememberOpenDialogs();
        $dialog = $this->topmostDialog();
        if (null === $dialog || isset($this->modalFocus[$dialog]) || 'any' !== strtolower($dialog->getAttribute('closedby') ?? '')) {
            return;
        }
        foreach ([$pressed, $element] as $target) {
            if ('area' === $target?->localName && 'http://www.w3.org/1999/xhtml' === $target->namespaceURI) {
                $target = Html\ImageMap::image($target);
            }
            if (null !== $target && $this->composedContains($dialog, $target)) {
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
        foreach ($this->elements('iframe') as $frame) {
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
            array_push($pending, ...$fragment->children);
        }
        $this->marquees = $active;
    }

    /**
     * Returns an empty rectangle at the top of the glyphs on the line holding the given byte of the text, relative to the element's content box.
     */
    private function textLineTop(\Dom\Element $element, \Dom\Text $node, string $text, int $offset): ?Geometry\Rect
    {
        $node = $this->shadowView['mirrors'][$node] ?? $node;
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
        if (null === $box || null === $line) {
            return null;
        }
        $size = (float) ($line->style['font-size'] ?? $line->bounds->height);

        return new Geometry\Rect($line->bounds->x - $box->x, $line->bounds->y + ($line->bounds->height - $size) / 2 - $box->y, 0.0, 0.0);
    }
}
