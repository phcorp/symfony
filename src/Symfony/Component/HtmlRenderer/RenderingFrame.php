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
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\Html\BoxReuse;
use Symfony\Component\HtmlRenderer\Html\Namespaces;
use Symfony\Component\HtmlRenderer\Html\ShadowRendering;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;

/**
 * @internal
 */
final class RenderingFrame
{
    private ?LayoutEngine $layout = null;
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
    private bool $scrollOnlyDirty = false;
    private bool $clockOnlyDirty = false;

    /**
     * @param bool $retainFirstFrame Whether the first computation already keeps work for the next ones
     */
    public function __construct(private readonly bool $retainFlow = false, private readonly bool $retainFirstFrame = true)
    {
    }

    public function compute(\Dom\HTMLDocument $document, RenderingContext $context, array $states, ?Timeline $timeline = null, float $time = 0, ?ResourceCollection $resources = null, ?StyleResolver $resolver = null, ?\Closure $embedded = null, ?array $view = null, ?bool $preparedTick = null): RenderingResult
    {
        if ($this->computing) {
            $this->discardPreparedCascade();

            return (new self())->compute($document, $context, $states, $timeline, $time, $resources, $resolver, $embedded, $view);
        }
        $this->computing = true;
        $this->clockOnlyDirty = true === $preparedTick;
        $generation = ++$this->preparedGeneration;
        $witness = true !== $preparedTick || !($timeline?->hasPendingFrames($time) ?? false) ? null : $this->preparedInputs($document, $context, $states, $resources, $resolver, $view);
        $this->prepareCascade = null !== $witness;
        $this->reusePrepared = true === $preparedTick && null !== $witness && $this->preparedWitness === $witness;
        $this->preparedWitness = null;
        $this->scrollStyleWitness = $this->scrollStyleInputs($document, $context, $states, $resources, $resolver, $view);
        try {
            $resources ??= new ResourceCollection($context->resourceLoader);
            $resources->beginFrame();
            try {
                $result = $this->render($document, $context, $states, $timeline, $time, $resources, $resolver, $embedded, $view);
            } finally {
                $resources->endFrame();
            }
            $this->hasComputed = true;
            if ($generation !== $this->preparedGeneration || null !== $this->scrollStyleCache && (null === $this->scrollStyleWitness || !$this->scrollStyleSourceMatches($this->scrollStyleWitness))) {
                $this->scrollStyleCache = null;
            }
            if ($generation === $this->preparedGeneration && null !== $witness && $resolver->isPreparedFor($document) && !$resolver->hasContainerQueries() && !$resolver->hasScrollControls() && !$timeline->hasScrollAnimations() && !$timeline->hasLayoutTransitions() && $witness === $this->preparedInputs($document, $context, $states, $resources, $resolver, $view)) {
                $this->preparedWitness = $witness;
            }

            return $result;
        } catch (\Throwable $error) {
            $this->layout = null;
            $this->placements = null;
            $this->discardPreparedCascade();
            throw $error;
        } finally {
            $this->reusePrepared = false;
            $this->prepareCascade = false;
            $this->computing = false;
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
                    $state['target-texts'] = array_map(static fn (array $target): array => [$target[0], array_map(static fn (\Dom\Text $node): \Dom\Text => $view['mirrors'][$node], $target[1])], array_values(array_filter($state['target-texts'], static fn (array $target): bool => array_all($target[1], static fn (\Dom\Text $node): bool => isset($view['mirrors'][$node])))));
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
                $fingerprint = Layout\ContainerMetrics::fingerprint($containers);
                if (isset($seen[$fingerprint])) {
                    break;
                }
                $seen[$fingerprint] = true;
                $trial = null === $timeline ? null : clone $timeline;
                [$styles, $fragment, $canvas, $textSources, $readingFlows] = $this->frame($visualDocument, $context, $states, $trial, $time, $resources, $resolver, $stateMap, $containers, $view);
                $containers = Layout\ContainerMetrics::collect($styles, $fragment, $stateMap);
                if ($fingerprint === Layout\ContainerMetrics::fingerprint($containers)) {
                    $stable = true;
                    break;
                }
            }
            if (!$stable) {
                [$styles, $fragment, $canvas, $trial, $textSources, $readingFlows] = $base;
            }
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
            $textSources = array_map(static fn (array $source): array => [$view['owners'][$source[0]], $source[1], array_map(static fn (array $text): array => [$view['owners'][$text[0]], $text[1], $text[2], $text[3]], $source[2])], $textSources);
            $styles = ShadowRendering::styles($styles, $view['owners']);
            $fragment = ShadowRendering::fragment($fragment, $view['owners']);
            if (null !== $canvas) {
                $canvas['fragment'] = ShadowRendering::fragment($canvas['fragment'], $view['owners']);
            }
            $modal = null === $modal ? null : $view['owners'][$modal];
        }

        $painter = new Painter($context->textMeasurer, $embedded, $context->layoutMetrics, 'dark' === ($context->mediaFeatures['prefers-color-scheme'] ?? 'light') ? 'dark' : 'light');
        $displayList = $painter->paint($fragment, $canvas);

        return new RenderingResult($document, $styles, $fragment, $displayList, $context->textMeasurer, $modal, $context->layoutMetrics, $view['parents'] ?? null, $textSources, $readingFlows, $painter->getPaintedSteps(), new Geometry\Rect(0.0, 0.0, $context->width, $context->height));
    }

    /**
     * @param \SplObjectStorage<\Dom\Element, array<array-key, mixed>> $stateMap
     */
    private function frame(\Dom\HTMLDocument $document, RenderingContext $context, array $states, ?Timeline $timeline, float $time, ResourceCollection $resources, StyleResolver $resolver, \SplObjectStorage $stateMap, ?\SplObjectStorage $containers = null, ?array $view = null): array
    {
        $stable = $context->stableMeasurements || $context->textMeasurer instanceof Font\MonospaceTextMeasurer && null === $context->layoutMetrics;
        $resolver->reuseComputedStyles($this->retainFlow && $stable ? $this : null);
        $styles = null === $containers && ($this->scrollOnlyDirty || $this->clockOnlyDirty) && null !== $this->scrollStyleWitness && ($this->scrollStyleCache[0] ?? null) === $this->scrollStyleWitness
            ? $this->scrollStyleCache[1]
            : (null === $containers && $this->reusePrepared && null !== $timeline && $resolver->isPreparedFor($document)
            ? $resolver->resolvePrepared($timeline, $time)
            : $resolver->resolve($document, $context->width, $context->height, $states, $timeline, $time, $containers, null, $view['owners'] ?? null, $view['depths'] ?? [], null, $this->prepareCascade && null === $containers && null === $view));
        $this->scrollStyleCache = null !== $this->scrollStyleWitness && null === $containers && !$resolver->hasContainerQueries() && !$resolver->hasScrollControls() && !($timeline?->hasPendingFrames($time) ?? false) && !($timeline?->hasScrollAnimations() ?? false) && !($timeline?->hasLayoutTransitions() ?? false) ? [$this->scrollStyleWitness, $styles] : null;
        $this->reusePrepared = false;
        $replacedContentResolver = $context->replacedContentResolver;
        if (null !== $replacedContentResolver && null !== $view) {
            $sourceResolver = $replacedContentResolver;
            $replacedContentResolver = static fn (\Dom\Element $element, array $style) => $sourceResolver($view['owners'][$element], $style);
        }
        $resolution = $context->mediaFeatures['resolution'] ?? 1.0;
        $resolution = (\is_int($resolution) || \is_float($resolution)) && is_finite($resolution) && $resolution > 0 ? (float) $resolution : 1.0;
        $builder = new BoxBuilder($styles, $resolver, $resources, $stateMap, $replacedContentResolver, null, null, null === $view ? $document : $view['owners'][$document], $context->allowUnitlessLengths, $resolution, $view['owners'] ?? null, static fn (string $query): bool => $resolver->matchesMediaQuery($query, $context->width, $context->height), $context->width);
        $reuse = $this->retainFlow && null === $view && null === $containers ? $this->boxes ??= new BoxReuse() : null;
        // The viewport only reaches responsive images, which are never kept
        $reuse?->begin([$document, $resolver, $resources, $context->replacedContentResolver, $context->allowUnitlessLengths, $resolution]);
        $builder->reuseBoxes($reuse);
        try {
            $root = $builder->build($document->documentElement);
        } finally {
            $reuse?->end();
        }
        $key = $this->retainFlow && ($this->retainFirstFrame || $this->hasComputed) && $stable && null === $view && null === $containers && null === $context->hyphenator && null === $context->colorLookup && !$resolver->hasContainerQueries() && !$resolver->hasScrollControls() && !($timeline?->hasPendingFrames($time) ?? false) ? $this->contextKey($context, $resources) : null;
        if (null === $key || $this->layoutKey !== $key) {
            $this->layout = null;
            $this->placements = null;
        }
        $this->layoutKey = $key;
        $forcedColors = $context->mediaFeatures['forced-colors'] ?? 'none';
        $forcedColors = \is_array($forcedColors) ? ($forcedColors['value'] ?? null) : $forcedColors;
        $layout = $this->layout ?? new LayoutEngine($context->textMeasurer, $context->layoutMetrics, $context->colors, 'dark' === ($context->mediaFeatures['prefers-color-scheme'] ?? 'light') ? 'dark' : 'light', $context->hyphenator, $context->colorLookup, $resources, null !== $key, $context->allowUnitlessLengths, $resolution, 'active' === $forcedColors);
        if (null !== $key) {
            $this->layout = $layout;
            $layout->reusePlacements($this->placements ??= new Layout\PlacementReuse());
        }
        $fragment = $layout->layout($root, $context->width, $context->height);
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

        if ($this->layout === $layout && !$layout->hasRetainedFlow()) {
            $this->layout = null;
        }

        return [$styles, $fragment, $canvas, $builder->getTextSources(), $layout->getReadingFlows()];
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

    private function preparedInputs(\Dom\HTMLDocument $document, RenderingContext $context, array $states, ?ResourceCollection $resources, ?StyleResolver $resolver, ?array $view, int $maxEntries = 4096): ?array
    {
        if (!$this->retainFlow || null !== $view || null !== $context->hyphenator || null === $resources || null === $resolver || !($context->stableMeasurements || $context->textMeasurer instanceof Font\MonospaceTextMeasurer && null === $context->layoutMetrics) || null !== $document->querySelector('iframe, frame')) {
            return null;
        }
        $entries = 0;
        $bytes = 0;
        $scalars = static function (mixed $value, int $depth = 0) use (&$scalars, &$entries, &$bytes, $maxEntries): bool {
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
                    if (null !== \ReflectionReference::fromArrayElement($value, $key) || !$scalars($key, $depth + 1) || !$scalars($part, $depth + 1)) {
                        return false;
                    }
                }
            }

            return true;
        };
        foreach ($states as $index => [$element, $state]) {
            if (null !== \ReflectionReference::fromArrayElement($states, $index) || null !== \ReflectionReference::fromArrayElement($states[$index], 0) || null !== \ReflectionReference::fromArrayElement($states[$index], 1) || !$scalars($state)) {
                return null;
            }
            // Box generation consumes built-in motion time independently of CSS matching.
            if ('marquee' === $element->localName && Namespaces::HTML === $element->namespaceURI && \array_key_exists('marquee-time', $state)) {
                unset($state['marquee-time']);
                $states[$index] = [$element, $state];
            }
        }
        if (!$scalars($context->mediaFeatures) || !$scalars($context->colors)) {
            return null;
        }

        return [$document, $context, $resources, $resolver, $document->documentURI, hash('xxh128', $document->saveHtml()), $states];
    }

    private function scrollStyleInputs(\Dom\HTMLDocument $document, RenderingContext $context, array $states, ?ResourceCollection $resources, ?StyleResolver $resolver, ?array $view): ?array
    {
        if (null !== $context->colorLookup || null === $inputs = $this->preparedInputs($document, $context, $states, $resources, $resolver, $view, 32768)) {
            return null;
        }
        $states = [];
        foreach ($inputs[6] as [$element, $state]) {
            unset($state['scroll-x'], $state['scroll-y'], $state['scroll-direction']);
            if ($state) {
                $states[] = [$element, $state];
            }
        }
        $inputs[6] = $states;
        if (null === $nodes = $this->scrollStyleNodes($document)) {
            return null;
        }
        $inputs[] = $nodes;

        return $inputs;
    }

    private function scrollStyleSourceMatches(array $witness): bool
    {
        $document = $witness[0];
        if ($witness[4] !== $document->documentURI || $witness[5] !== hash('xxh128', $document->saveHtml())) {
            return false;
        }

        return $witness[7] === $this->scrollStyleNodes($document);
    }

    private function scrollStyleNodes(\Dom\HTMLDocument $document): ?array
    {
        $elements = [];
        $attributes = [];
        foreach ($document->querySelectorAll('*') as $element) {
            if (\count($elements) >= 4096) {
                return null;
            }
            $elements[] = $element;
            foreach ($element->attributes as $attribute) {
                if (\count($attributes) >= 4096) {
                    return null;
                }
                $attributes[] = $attribute;
            }
        }

        return [$elements, $attributes];
    }
}
