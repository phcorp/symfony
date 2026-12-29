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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\Html\BoxReuse;
use Symfony\Component\HtmlRenderer\Html\Namespaces;
use Symfony\Component\HtmlRenderer\Html\ShadowRendering;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Layout\ListMarkerMetricsInterface;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;

/**
 * @internal
 */
final class RenderingFrame
{
    /** PHP's default number of possible roots that starts a collection of cycles, and the step by which it adapts it */
    private const COLLECTION_STEP = 10000;

    /** The possible roots that start a collection after a frame, adapted like PHP's own threshold */
    private static int $collectionThreshold = self::COLLECTION_STEP;

    private ?LayoutEngine $layout = null;
    /** The layout of the passes that answer container queries and scroll controls, which retains their flow apart from that of the first pass */
    private ?LayoutEngine $passLayout = null;
    /** The work its last layout counted, which tests bound */
    public private(set) ?Layout\LayoutBudget $budget = null;
    private ?string $layoutKey = null;
    private ?Layout\PlacementReuse $placements = null;
    private ?BoxReuse $boxes = null;
    private bool $computing = false;
    private bool $hasComputed = false;
    private ?array $preparedWitness = null;
    private int $preparedGeneration = 0;
    private bool $reusePrepared = false;
    private bool $prepareCascade = false;
    private ?array $scrollStyleCache = null;
    private ?array $scrollStyleWitness = null;
    /** @var array<int, array{array, ?Layout\ContainerMap, ?Timeline, ?Timeline, \SplObjectStorage, array}> What each pass of a frame with container queries or scroll controls resolved, by pass */
    private array $passStyleCache = [];
    private bool $scrollOnlyDirty = false;
    private bool $clockOnlyDirty = false;
    /** The revision of the document of the frame being computed */
    private ?string $revision = null;

    /**
     * @param bool $retainFirstFrame Whether the first computation already keeps work for the next ones
     */
    public function __construct(private readonly bool $retainFlow = false, private readonly bool $retainFirstFrame = true)
    {
    }

    /**
     * @param ?string $revision The revision of the document and of the identity of its nodes, which the styles kept for
     *                          later ticks and scroll frames are compared by: none keeps no styles
     */
    public function compute(\Dom\HTMLDocument $document, RenderingContext $context, array $states, ?Timeline $timeline = null, float $time = 0, ?ResourceCollection $resources = null, ?StyleResolver $resolver = null, ?\Closure $embedded = null, ?array $view = null, ?bool $preparedTick = null, ?string $revision = null): RenderingResult
    {
        // A frame builds large graphs of objects that stay alive: collecting cycles while they grow walks them again and
        // again, so cycles are collected once the frame is done. As PHP does, a collection that frees few cycles makes the
        // next one wait for more possible roots than it found, and one that frees many brings the threshold back down
        if ($gc = gc_enabled()) {
            gc_disable();
        }
        try {
            return $this->computeFrame($document, $context, $states, $timeline, $time, $resources, $resolver, $embedded, $view, $preparedTick, $revision);
        } finally {
            if ($gc) {
                gc_enable();
                if (($roots = gc_status()['roots']) >= self::$collectionThreshold) {
                    self::$collectionThreshold = gc_collect_cycles() < 100
                        ? min(max(self::$collectionThreshold, $roots) + self::COLLECTION_STEP, 1_000_000_000)
                        : max(self::$collectionThreshold - self::COLLECTION_STEP, self::COLLECTION_STEP);
                }
            }
        }
    }

    private function computeFrame(\Dom\HTMLDocument $document, RenderingContext $context, array $states, ?Timeline $timeline, float $time, ?ResourceCollection $resources, ?StyleResolver $resolver, ?\Closure $embedded, ?array $view, ?bool $preparedTick, ?string $revision): RenderingResult
    {
        if ($this->computing) {
            $this->discardPreparedCascade();

            return (new self())->compute($document, $context, $states, $timeline, $time, $resources, $resolver, $embedded, $view);
        }
        $this->computing = true;
        $this->revision = $revision;
        $this->clockOnlyDirty = true === $preparedTick;
        $generation = ++$this->preparedGeneration;
        $witness = true !== $preparedTick || !($timeline?->hasPendingFrames($time) ?? false) ? null : $this->preparedInputs($document, $context, $states, $resources, $resolver, $view, $revision);
        $this->prepareCascade = null !== $witness;
        $this->reusePrepared = true === $preparedTick && null !== $witness && $this->preparedWitness === $witness;
        $this->preparedWitness = null;
        $this->scrollStyleWitness = $this->scrollStyleInputs($document, $context, $states, $resources, $resolver, $view, $revision);
        try {
            $resources ??= new ResourceCollection($context->resourceLoader);
            $resources->beginFrame();
            try {
                $result = $this->render($document, $context, $states, $timeline, $time, $resources, $resolver, $embedded, $view);
            } finally {
                $resources->endFrame();
            }
            $this->hasComputed = true;
            // A document that changes during the frame, through a callback of the host, gets another revision in the next one
            if ($generation !== $this->preparedGeneration || null === $this->scrollStyleWitness) {
                $this->scrollStyleCache = null;
                $this->passStyleCache = [];
            }
            if ($generation === $this->preparedGeneration && null !== $witness && $resolver->isPreparedFor($document) && !$resolver->hasContainerQueries() && !$resolver->hasScrollControls() && !$timeline->hasScrollAnimations() && !$timeline->hasLayoutTransitions()) {
                $this->preparedWitness = $witness;
            }

            return $result;
        } catch (\Throwable $error) {
            $this->layout = $this->passLayout = null;
            $this->placements = null;
            $this->discardPreparedCascade();
            throw $error;
        } finally {
            $this->reusePrepared = false;
            $this->prepareCascade = false;
            $this->computing = false;
            $this->revision = null;
            $this->scrollStyleWitness = null;
            $this->scrollOnlyDirty = false;
            $this->clockOnlyDirty = false;
        }
    }

    public static function styleResolver(RenderingContext $context, ResourceCollection $resources): StyleResolver
    {
        return new StyleResolver($resources, $context->defaultFont, $context->textMeasurer, $context->mediaFeatures, $context->userAgentStylesheet, $context->colors, $context->colorLookup, null, $context->layoutMetrics, $context->allowUnitlessLengths);
    }

    /** @internal */
    public function discardPreparedCascade(bool $timeOnly = false, bool $scrollOnly = false): void
    {
        $this->scrollOnlyDirty = $scrollOnly;
        if (!$scrollOnly && (!$timeOnly || $this->computing)) {
            $this->scrollStyleCache = null;
            $this->passStyleCache = [];
        }
        if ($timeOnly && !$this->computing) {
            return;
        }
        ++$this->preparedGeneration;
        $this->preparedWitness = null;
        $this->reusePrepared = false;
    }

    private function render(\Dom\HTMLDocument $document, RenderingContext $context, array $states, ?Timeline $timeline = null, float $time = 0, ?ResourceCollection $resources = null, ?StyleResolver $resolver = null, ?\Closure $embedded = null, ?array $view = null): RenderingResult
    {
        $resolver ??= self::styleResolver($context, $resources);
        $visualDocument = $view['document'] ?? $document;
        if (null === $visualDocument->documentElement) {
            return new RenderingResult($document, new \SplObjectStorage(), new Layout\Fragment(null, new Geometry\Rect(0.0, 0.0, $context->width, $context->height)), new Paint\DisplayList(), $context->textMeasurer, null, $context->layoutMetrics, $view['parents'] ?? null);
        }
        if (null !== $view) {
            $mappedStates = [];
            foreach ($states as [$element, $state]) {
                if (!isset($view['mirrors'][$element])) {
                    continue;
                }
                if (isset($state['anchor'])) {
                    $state['anchor'] = $view['mirrors'][$state['anchor']] ?? null;
                }
                if (isset($state['target-texts'])) {
                    $state['target-texts'] = \array_map(static fn (array $target): array => [$target[0], \array_map(static fn (\Dom\Text $node): \Dom\Text => $view['mirrors'][$node], $target[1])], array_values(array_filter($state['target-texts'], static fn (array $target): bool => array_all($target[1], static fn (\Dom\Text $node): bool => isset($view['mirrors'][$node])))));
                }
                $mappedStates[] = [$view['mirrors'][$element], $state];
            }
            $states = $mappedStates;
        }
        $timeline?->setActiveElements($view['mirrors'] ?? null);
        $modal = null;
        $modalOrder = -1;
        /** @var \SplObjectStorage<\Dom\Element, array<array-key, mixed>> $stateMap */
        $stateMap = new \SplObjectStorage();
        foreach ($states as [$element, $state]) {
            $stateMap[$element] = $state;
            if (\in_array('modal', $state, true) && ($state['top-layer'] ?? -1) > $modalOrder) {
                $modal = $element;
                $modalOrder = $state['top-layer'];
            }
        }
        $trial = null === $timeline ? null : clone $timeline;
        [$styles, $fragment, $canvas, $textSources, $readingFlows] = $this->frame($visualDocument, $context, $states, $trial, $time, $resources, $resolver, $stateMap, null, $view);
        if ($resolver->hasContainerQueries() || $resolver->hasScrollControls() || ($trial?->hasScrollAnimations() ?? false) || ($trial?->hasLayoutTransitions() ?? false)) {
            $base = [$styles, $fragment, $canvas, $trial, $textSources, $readingFlows];
            $containers = Layout\ContainerMetrics::collect($styles, $fragment, $stateMap);
            $seen = [];
            $stable = false;
            for ($pass = 0; $pass < 8; ++$pass) {
                $trial = null === $timeline ? null : clone $timeline;
                [$styles, $fragment, $canvas, $textSources, $readingFlows] = $this->frame($visualDocument, $context, $states, $trial, $time, $resources, $resolver, $stateMap, $containers, $view, $pass + 1);
                $next = Layout\ContainerMetrics::collect($styles, $fragment, $stateMap);
                // A frame that finds what it looked up unchanged in the layout it gave would draw the same again
                if ($containers->readsTheSameIn($next)) {
                    $stable = true;
                    break;
                }
                $seen[Layout\ContainerMetrics::fingerprint($containers)] = true;
                if (isset($seen[Layout\ContainerMetrics::fingerprint($next)])) {
                    break;
                }
                $containers = $next;
            }
            if (!$stable) {
                [$styles, $fragment, $canvas, $trial, $textSources, $readingFlows] = $base;
            }
        } else {
            $this->passLayout = null;
        }
        if (null !== $timeline) {
            $timeline->adopt($trial);
        }

        if (null !== $view) {
            if (null !== $readingFlows) {
                $mapped = new \SplObjectStorage();
                foreach ($readingFlows as $owner) {
                    $items = [];
                    foreach ($readingFlows[$owner] as $item) {
                        $items[] = $view['owners'][$item];
                    }
                    $mapped[$view['owners'][$owner]] = $items;
                }
                $readingFlows = $mapped;
            }
            $textSources = \array_map(static fn (array $source): array => [$view['owners'][$source[0]], $source[1], \array_map(static fn (array $text): array => [$view['owners'][$text[0]], $text[1], $text[2], $text[3]], $source[2])], $textSources);
            $styles = ShadowRendering::styles($styles, $view['owners']);
            $fragment = ShadowRendering::fragment($fragment, $view['owners']);
            if (null !== $canvas) {
                $canvas['fragment'] = ShadowRendering::fragment($canvas['fragment'], $view['owners']);
            }
            $modal = null === $modal ? null : $view['owners'][$modal];
        }

        $painter = new Painter($context->textMeasurer, $embedded, $context->layoutMetrics, 'dark' === ($context->mediaFeatures['prefers-color-scheme'] ?? 'light') ? 'dark' : 'light');
        $displayList = $painter->paint($fragment, $canvas);

        return new RenderingResult($document, $styles, $fragment, $displayList, $context->textMeasurer, $modal, $context->layoutMetrics, $view['parents'] ?? null, $textSources, $readingFlows, $painter->getPaintedSteps(), new Geometry\Rect(0.0, 0.0, $context->width, $context->height), $painter->getTruncatedTexts());
    }

    /**
     * @param \SplObjectStorage<\Dom\Element, array<array-key, mixed>> $stateMap
     */
    private function frame(\Dom\HTMLDocument $document, RenderingContext $context, array $states, ?Timeline $timeline, float $time, ResourceCollection $resources, StyleResolver $resolver, \SplObjectStorage $stateMap, ?Layout\ContainerMap $containers = null, ?array $view = null, int $pass = 0): array
    {
        $stable = $context->stableMeasurements || $context->textMeasurer instanceof Font\MonospaceTextMeasurer && null === $context->layoutMetrics;
        $resolver->reuseComputedStyles($this->retainFlow && $stable ? $this : null);
        $styles = null === $containers && ($this->scrollOnlyDirty || $this->clockOnlyDirty) && null !== $this->scrollStyleWitness && ($this->scrollStyleCache[0] ?? null) === $this->scrollStyleWitness
            ? $this->scrollStyleCache[1]
            : $this->cachedPassStyles($pass, $containers, $timeline, $resolver);
        if (null === $styles) {
            // A pass that container queries or scroll controls follow is kept with what it read and the timeline it found
            $keep = null !== $this->scrollStyleWitness && ($resolver->hasContainerQueries() || $resolver->hasScrollControls()) && ($timeline?->isSettled() ?? true);
            $before = $keep && null !== $timeline ? clone $timeline : null;
            $styles = null === $containers && $this->reusePrepared && null !== $timeline && $resolver->isPreparedFor($document)
                ? $resolver->resolvePrepared($timeline, $time)
                : $resolver->resolve($document, $context->width, $context->height, $states, $timeline, $time, $containers, null, $view['owners'] ?? null, $view['depths'] ?? [], null, $this->prepareCascade && null === $containers && null === $view);
            if ($keep && ($resolver->hasContainerQueries() || $resolver->hasScrollControls()) && ($timeline?->isSettled() ?? true)) {
                $this->passStyleCache[$pass] = [$this->scrollStyleWitness, $containers, $before, null === $timeline ? null : clone $timeline, $styles, $resolver->getOutputs()];
            } else {
                unset($this->passStyleCache[$pass]);
            }
            $this->scrollStyleCache = null !== $this->scrollStyleWitness && null === $containers && !$resolver->hasContainerQueries() && !$resolver->hasScrollControls() && !($timeline?->hasPendingFrames($time) ?? false) && !($timeline?->hasScrollAnimations() ?? false) && !($timeline?->hasLayoutTransitions() ?? false) ? [$this->scrollStyleWitness, $styles] : null;
        }
        $this->reusePrepared = false;
        $replacedContentResolver = $context->replacedContentResolver;
        if (null !== $replacedContentResolver && null !== $view) {
            $sourceResolver = $replacedContentResolver;
            $replacedContentResolver = static fn (\Dom\Element $element, array $style) => $sourceResolver($view['owners'][$element], $style);
        }
        $resolution = $context->mediaFeatures['resolution'] ?? 1.0;
        $resolution = (\is_int($resolution) || \is_float($resolution)) && is_finite($resolution) && $resolution > 0 ? (float) $resolution : 1.0;
        $markerAscent = $context->layoutMetrics instanceof ListMarkerMetricsInterface && $context->layoutMetrics->textSymbolMarkers() ? null : static function (array $style) use ($context): float {
            $measurer = $context->textMeasurer;

            return $measurer->measure('', new FontStyle($style['font-family'] ?? $context->defaultFont->family, (float) ($style['font-size'] ?? $context->defaultFont->size), (float) ($style['line-height'] ?? 0.0), (int) ($style['font-weight'] ?? 400), $style['direction'] ?? 'ltr', $style['font-style'] ?? 'normal'))->ascent;
        };
        $builder = new BoxBuilder($styles, $resolver, $resources, $stateMap, $replacedContentResolver, null, null, null === $view ? $document : $view['owners'][$document], $context->allowUnitlessLengths, $resolution, $view['owners'] ?? null, static fn (string $query): bool => $resolver->matchesMediaQuery($query, $context->width, $context->height), $context->width, $markerAscent);
        $reuse = $this->retainFlow && null === $view ? $this->boxes ??= new BoxReuse() : null;
        // The viewport only reaches responsive images, which are never kept
        $reuse?->begin([$document, $resolver, $resources, $context->replacedContentResolver, $context->allowUnitlessLengths, $resolution], null === $this->revision ? null : [$this->revision, $styles, $stateMap]);
        $builder->reuseBoxes($reuse);
        try {
            $root = $builder->build($document->documentElement);
        } finally {
            $reuse?->end();
        }
        // Running animations, container queries and scroll controls keep the layout: what they change reaches placements
        // through the styles and states they are compared by
        $key = $this->retainFlow && ($this->retainFirstFrame || $this->hasComputed) && $stable && null === $view && null === $context->hyphenator && null === $context->colorLookup ? $this->contextKey($context, $resources) : null;
        if (null === $key || $this->layoutKey !== $key) {
            $this->layout = $this->passLayout = null;
            $this->placements = null;
        }
        $this->layoutKey = $key;
        $forcedColors = $context->mediaFeatures['forced-colors'] ?? 'none';
        $forcedColors = \is_array($forcedColors) ? ($forcedColors['value'] ?? null) : $forcedColors;
        $layout = (null === $containers ? $this->layout : $this->passLayout) ?? new LayoutEngine(
            $context->textMeasurer,
            $context->layoutMetrics,
            $context->colors,
            'dark' === ($context->mediaFeatures['prefers-color-scheme'] ?? 'light') ? 'dark' : 'light',
            $context->hyphenator,
            $context->colorLookup,
            $resources,
            null !== $key,
            $context->allowUnitlessLengths,
            $resolution,
            'active' === $forcedColors,
        );
        if (null !== $key) {
            if (null === $containers) {
                $this->layout = $layout;
            } else {
                $this->passLayout = $layout;
            }
            $layout->reusePlacements($this->placements ??= new Layout\PlacementReuse());
        }
        $fragment = $layout->layout($root, $context->width, $context->height);
        $this->budget = $layout->budget();
        $canvas = null;
        $element = $document->documentElement;
        if (null !== $element && 'none' !== ($styles[$element]['display'] ?? 'block')) {
            $source = $element;
            $style = $styles[$element];
            $color = Css\ColorValue::parse($style['background-color'] ?? 'transparent');
            $noImages = array_all(Css\Selector::splitTopLevel($style['background-image'] ?? 'none'), static fn (string $image): bool => 'none' === strtolower(trim($image)));
            if ('html' === $element->localName && Namespaces::HTML === $element->namespaceURI && $noImages && \is_array($color) && 0.0 === $color[1]) {
                for ($child = $element->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
                    if ('body' === $child->localName && Namespaces::HTML === $child->namespaceURI) {
                        $bodyStyle = $styles[$child] ?? [];
                        if ('none' === strtolower(trim($style['contain'] ?? 'none')) && 'none' === strtolower(trim($bodyStyle['contain'] ?? 'none'))) {
                            $source = $child;
                            $style = $bodyStyle;
                            $color = Css\ColorValue::parse($style['background-color'] ?? 'transparent');
                            $noImages = array_all(Css\Selector::splitTopLevel($style['background-image'] ?? 'none'), static fn (string $image): bool => 'none' === strtolower(trim($image)));
                        }
                        break;
                    }
                }
            }
            if ('none' !== ($style['display'] ?? 'block') && (!$noImages || !\is_array($color) || 0.0 !== $color[1])) {
                if ($resolver->getCascadeRecord($source)['normal-line-height'] ?? false) {
                    $style['line-height'] = 'normal';
                }
                $canvas = ['fragment' => $layout->canvasBackground($fragment, $source, $style), 'bounds' => new Geometry\Rect(0.0, 0.0, $context->width, $context->height)];
            }
        }

        if (!$layout->hasRetainedFlow()) {
            if ($this->layout === $layout) {
                $this->layout = null;
            } elseif ($this->passLayout === $layout) {
                $this->passLayout = null;
            }
        }

        return [$styles, $fragment, $canvas, $builder->getTextSources(), $layout->getReadingFlows()];
    }

    /**
     * The styles a pass resolved in an earlier frame that only scrolled or ticked since, when what it read of the
     * containers holds the same and the timeline is in the same settled state: the resolver and the timeline are given
     * back what that resolution left them, and the containers count as read the same.
     *
     * @return \SplObjectStorage<\Dom\Element, array<string, string>>|null
     */
    private function cachedPassStyles(int $pass, ?Layout\ContainerMap $containers, ?Timeline $timeline, StyleResolver $resolver): ?\SplObjectStorage
    {
        if (!($this->scrollOnlyDirty || $this->clockOnlyDirty) || null === $this->scrollStyleWitness || null === $entry = $this->passStyleCache[$pass] ?? null) {
            return null;
        }
        [$witness, $read, $before, $after, $styles, $outputs] = $entry;
        if ($witness !== $this->scrollStyleWitness || (null === $read ? null !== $containers : null === $containers || !$read->readsTheSameIn($containers)) || (null === $before ? null !== $timeline : null === $timeline || !$timeline->hasTheStateOf($before))) {
            return null;
        }
        $resolver->adoptOutputs($outputs);
        if (null !== $after) {
            $timeline->adopt($after);
        }
        if (null !== $read) {
            $containers->addReadsOf($read);
        }

        return $styles;
    }

    private function contextKey(RenderingContext $context, ResourceCollection $resources): ?string
    {
        $values = [$context->width, $context->height, spl_object_id($context->textMeasurer), null === $context->layoutMetrics ? null : spl_object_id($context->layoutMetrics), get_object_vars($context->defaultFont), $context->mediaFeatures, $context->colors, spl_object_id($context->resourceLoader), spl_object_id($resources), $context->allowUnitlessLengths];
        $stack = [[null, $values]];
        $hash = hash_init('sha256');
        $bytes = $nodes = 0;
        while ($stack) {
            [$key, $value] = array_pop($stack);
            if (++$nodes > 4096) {
                return null;
            }
            $bytes += \is_string($key) ? \strlen($key) : 8;
            if ($bytes > 1048576) {
                return null;
            }
            hash_update($hash, serialize($key));
            if (\is_array($value)) {
                if (\count($stack) + \count($value) > 4096 - $nodes) {
                    return null;
                }
                hash_update($hash, 'a'.\count($value).':');
                foreach (array_reverse($value, true) as $key => $item) {
                    $stack[] = [$key, $item];
                }
            } elseif (\is_string($value)) {
                $bytes += \strlen($value);
                if ($bytes > 1048576) {
                    return null;
                }
                hash_update($hash, serialize($value));
            } elseif (\is_float($value)) {
                hash_update($hash, 'f'.pack('E', $value));
            } elseif (null === $value || \is_scalar($value)) {
                hash_update($hash, serialize($value));
            } else {
                return null;
            }
        }

        return hash_final($hash);
    }

    private function preparedInputs(\Dom\HTMLDocument $document, RenderingContext $context, array $states, ?ResourceCollection $resources, ?StyleResolver $resolver, ?array $view, ?string $revision, int $maxEntries = 4096): ?array
    {
        if (null === $revision || !$this->retainFlow || null !== $view || null !== $context->hyphenator || null === $resources || null === $resolver || !($context->stableMeasurements || $context->textMeasurer instanceof Font\MonospaceTextMeasurer && null === $context->layoutMetrics) || null !== $document->querySelector('iframe, frame')) {
            return null;
        }
        $entries = 0;
        $bytes = 0;
        foreach ($states as $index => [$element, $state]) {
            if (null !== \ReflectionReference::fromArrayElement($states, $index) || null !== \ReflectionReference::fromArrayElement($states[$index], 0) || null !== \ReflectionReference::fromArrayElement($states[$index], 1) || !self::scalars($state, $entries, $bytes, $maxEntries)) {
                return null;
            }
            // Box generation consumes built-in motion time independently of CSS matching.
            if ('marquee' === $element->localName && Namespaces::HTML === $element->namespaceURI && \array_key_exists('marquee-time', $state)) {
                unset($state['marquee-time']);
                $states[$index] = [$element, $state];
            }
        }
        if (!self::scalars($context->mediaFeatures, $entries, $bytes, $maxEntries) || !self::scalars($context->colors, $entries, $bytes, $maxEntries)) {
            return null;
        }

        return [$document, $context, $resources, $resolver, $document->documentURI, $revision, $states];
    }

    /**
     * Whether a value holds only scalars within the entry and byte budgets, so it can be compared from one frame to the next.
     */
    private static function scalars(mixed $value, int &$entries, int &$bytes, int $maxEntries, int $depth = 0): bool
    {
        if (++$entries > $maxEntries || $depth > 16 || \is_object($value) || \is_resource($value)) {
            return false;
        }
        if (\is_string($value)) {
            $bytes += \strlen($value);
        }
        if ($bytes > 1024 * 1024) {
            return false;
        }
        if (\is_array($value)) {
            foreach ($value as $key => $part) {
                if (null !== \ReflectionReference::fromArrayElement($value, $key) || !self::scalars($key, $entries, $bytes, $maxEntries, $depth + 1) || !self::scalars($part, $entries, $bytes, $maxEntries, $depth + 1)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function scrollStyleInputs(\Dom\HTMLDocument $document, RenderingContext $context, array $states, ?ResourceCollection $resources, ?StyleResolver $resolver, ?array $view, ?string $revision): ?array
    {
        if (null !== $context->colorLookup || null === $inputs = $this->preparedInputs($document, $context, $states, $resources, $resolver, $view, $revision, 32768)) {
            return null;
        }
        $states = [];
        foreach ($inputs[6] as [$element, $state]) {
            // Scrolling changes the scroll states, which only reach the boxes and the scroll-state queries of the passes
            $state = array_diff_key($state, BoxBuilder::SCROLL_HINTS, ['scroll-direction' => true]);
            if ($state) {
                $states[] = [$element, $state];
            }
        }
        $inputs[6] = $states;

        return $inputs;
    }
}
