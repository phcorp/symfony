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

use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Html\ComposedTree;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\Layout\LazyTranslation;
use Symfony\Component\HtmlRenderer\Layout\ScrollGeometry;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Result\HitTester;
use Symfony\Component\HtmlRenderer\Result\PaintStepIndex;
use Symfony\Component\HtmlRenderer\Result\RevealGeometry;
use Symfony\Component\HtmlRenderer\Result\TextPositioner;

/**
 * @experimental
 */
final class RenderingResult
{
    private readonly \SplObjectStorage $boundsIndex;
    private readonly \SplObjectStorage $pseudoBoundsIndex;
    private readonly \SplObjectStorage $scrollIndex;
    private bool $scrollsIndexed = false;
    /** @var \WeakMap<Fragment, bool>|null Whether the subtrees that copies moved by a scroll offset reproduce hold a scroll container */
    private static ?\WeakMap $scrollHolders = null;
    /** @var \WeakMap<\Dom\Node, true>|null The nodes with fragments, which copies moved by a scroll offset share with the fragments they move */
    private ?\WeakMap $fragmentNodes = null;
    private readonly TextMeasurerInterface $textMeasurer;
    /** @var \SplObjectStorage<\Dom\Element, list<\Dom\Element>>|null */
    private readonly ?\SplObjectStorage $readingFlows;
    private readonly ComposedTree $tree;
    private readonly PaintStepIndex $steps;
    private ?HitTester $hitTester = null;
    private ?RevealGeometry $reveal = null;
    private ?TextPositioner $textPositioner = null;

    /**
     * @param list<array{\Dom\Element, string, list<array{\Dom\Text, string, int, int}>}> $textSources  Internal raw blocks collected only for text-fragment navigation
     * @param \SplObjectStorage<\Dom\Element, list<\Dom\Element>>|null                    $readingFlows Internal logical layout-item orders for active reading-flow scopes
     * @param list<array<string, mixed>>|null                                             $paintedSteps The paint order the display list was painted from, with its clipped subtrees left out
     * @param Rect|null                                                                   $viewport     The viewport, outside which no point hits anything
     *
     * @internal
     */
    public function __construct(private readonly \Dom\HTMLDocument $document, private readonly \SplObjectStorage $styles, private readonly Fragment $layout, private readonly DisplayList $displayList, ?TextMeasurerInterface $textMeasurer = null, private readonly ?\Dom\Element $modal = null, private readonly ?LayoutMetricsInterface $layoutMetrics = null, private readonly ?\SplObjectStorage $composedParents = null, private readonly array $textSources = [], ?\SplObjectStorage $readingFlows = null, ?array $paintedSteps = null, private readonly ?Rect $viewport = null)
    {
        $owned = null;
        if (null !== $readingFlows) {
            $owned = clone $readingFlows;
            foreach ($readingFlows as $owner) {
                $items = [];
                foreach ($readingFlows[$owner] as $item) {
                    $items[] = $item;
                }
                $owned[$owner] = $items;
            }
        }
        $this->readingFlows = $owned;
        $this->boundsIndex = new \SplObjectStorage();
        $this->pseudoBoundsIndex = new \SplObjectStorage();
        $this->scrollIndex = new \SplObjectStorage();
        $this->textMeasurer = $textMeasurer ?? new MonospaceTextMeasurer();
        $this->tree = new ComposedTree($composedParents);
        $this->steps = new PaintStepIndex($layout, $paintedSteps, $this->tree, null !== $composedParents);
    }

    /**
     * @return \SplObjectStorage<\Dom\Element, list<\Dom\Element>>|null
     *
     * @internal Logical item ordering belongs to this computed result, before visual offsets
     */
    public function getReadingFlows(): ?\SplObjectStorage
    {
        return null === $this->readingFlows ? null : clone $this->readingFlows;
    }

    public function getDocument(): \Dom\HTMLDocument
    {
        return $this->document;
    }

    /**
     * @return list<array{\Dom\Element, string, list<array{\Dom\Text, string, int, int}>}>
     *
     * @internal source blocks are collected only for active text-fragment navigation
     */
    public function getTextSources(): array
    {
        return $this->textSources;
    }

    public function getComputedStyle(\Dom\Element $element): array
    {
        return $this->styles[$element] ?? [];
    }

    public function getLayout(): Fragment
    {
        return $this->layout;
    }

    public function getDisplayList(): DisplayList
    {
        return $this->displayList;
    }

    /**
     * Returns the paint order of the layout with the subtrees that its clips exclude whole left out, as the display list was painted from.
     *
     * @internal
     */
    public function getPaintedSteps(): array
    {
        return $this->steps->painted();
    }

    /** @return list<Rect> */
    public function getBounds(\Dom\Node $node, ?string $pseudoElement = null): array
    {
        if (!isset($this->boundsIndex[$this->document])) {
            if (!$this->scrollsIndexed) {
                $this->indexScrolls($this->layout);
                $this->scrollsIndexed = true;
            }
            // The copies that scrolling leaves unread stay unbuilt
            LazyTranslation::walkBounds($this->layout, function (\Dom\Node $node, ?string $pseudoElement, Rect $rect): void {
                $bounds = $this->boundsIndex[$node] ?? [];
                $bounds[] = $rect;
                $this->boundsIndex[$node] = $bounds;
                if (null !== $pseudoElement) {
                    $pseudo = $this->pseudoBoundsIndex[$node] ?? [];
                    $pseudo[$pseudoElement][] = $rect;
                    $this->pseudoBoundsIndex[$node] = $pseudo;
                }
            });
            if (!isset($this->boundsIndex[$this->document])) {
                $this->boundsIndex[$this->document] = [];
            }
        }

        return null === $pseudoElement ? ($this->boundsIndex[$node] ?? []) : (($this->pseudoBoundsIndex[$node] ?? [])[$pseudoElement] ?? []);
    }

    /**
     * Tells whether a node has fragments, as getBounds() would, without building the copies that scrolling leaves unread.
     *
     * @internal
     */
    public function hasBounds(\Dom\Node $node): bool
    {
        if (isset($this->boundsIndex[$this->document])) {
            return [] !== ($this->boundsIndex[$node] ?? []);
        }
        if (null === $this->fragmentNodes) {
            $this->fragmentNodes = new \WeakMap();
            $pending = [$this->layout];
            while ($pending) {
                $fragment = array_pop($pending);
                if (null !== $fragment->node) {
                    $this->fragmentNodes[$fragment->node] = true;
                }
                foreach ($fragment->children as $child) {
                    // Reading a copy builds it, while the fragment it moves has the same nodes
                    $pending[] = LazyTranslation::isBuilt($child) ? $child : LazyTranslation::origin($child);
                }
            }
        }

        return isset($this->fragmentNodes[$node]);
    }

    public function getScrollGeometry(\Dom\Element $element, ?string $pseudoElement = null): ?ScrollGeometry
    {
        if (!$this->scrollsIndexed && !isset($this->boundsIndex[$this->document])) {
            $this->indexScrolls($this->layout);
        }
        $this->scrollsIndexed = true;

        return ($this->scrollIndex[$element] ?? [])[$pseudoElement ?? ''] ?? null;
    }

    /** @internal */
    public function getScrollOffsetToReveal(\Dom\Element $element, \Dom\Element $container, bool $caret = false, array $alignment = ['nearest', 'nearest'], ?Rect $contentBounds = null): ?array
    {
        return $this->revealGeometry()->offsetToReveal($this, $element, $container, $caret, $alignment, $contentBounds);
    }

    /** @internal Returns unclipped element or caret bounds in the document viewport, optionally within an embedded content viewport. */
    public function getViewportBounds(\Dom\Element $element, ?Rect $contentBounds = null, bool $caret = false): ?Rect
    {
        return $this->revealGeometry()->viewportBounds($element, $contentBounds, $caret);
    }

    /**
     * @internal the bounds use the container's untransformed document coordinates, including current scroll translation
     *
     * @param array{"nearest"|"start"|"center", "nearest"|"start"|"center"} $alignment Physical x/y alignment
     */
    public function getScrollOffsetToRevealBounds(Rect $bounds, \Dom\Element $container, array $alignment = ['nearest', 'nearest']): ?array
    {
        return $this->revealGeometry()->offsetToRevealBounds($this, $bounds, $container, $alignment);
    }

    public function hitTest(float $x, float $y): ?\Dom\Element
    {
        return $this->getHitWitness($x, $y)['element'] ?? null;
    }

    /** @internal @return array{element: \Dom\Element, axis: string}|null */
    public function getScrollbarAt(float $x, float $y): ?array
    {
        $hit = $this->getHitWitness($x, $y);

        return null !== ($hit['axis'] ?? null) ? ['element' => $hit['element'], 'axis' => $hit['axis']] : null;
    }

    /** @internal @return array{element: \Dom\Element, action: string, disabled: bool}|null */
    public function getScrollControlAt(float $x, float $y): ?array
    {
        return $this->getHitWitness($x, $y)['control'] ?? null;
    }

    /** @internal One clipped and transformed pointer witness, including generated controls. */
    public function getHitWitness(float $x, float $y): ?array
    {
        return ($this->hitTester ??= new HitTester($this->document, $this->steps, $this->tree, $this->composedParents, $this->modal, $this->layoutMetrics, $this->viewport))->witness($this, $x, $y);
    }

    /** @internal Tests the clipping of embedded painting, including overflow outside its flow bounds. */
    public function isContentPointVisible(\Dom\Element $element, float $x, float $y): bool
    {
        return $this->textPositioner()->isContentPointVisible($this, $element, $x, $y);
    }

    /** @internal Maps viewport coordinates into an embedded document's content viewport. */
    public function getContentPoint(\Dom\Element $element, float $x, float $y, bool $captured = false): ?array
    {
        return $this->textPositioner()->contentPoint($element, $x, $y, $captured);
    }

    public function getTextPosition(\Dom\Element $element, float $x, float $y, bool $captured = false): ?int
    {
        return $this->textPositioner()->textPosition($element, $x, $y, $captured);
    }

    private function indexScroll(Fragment $fragment): void
    {
        if (null !== $fragment->node && null !== $fragment->scroll) {
            $scroll = $this->scrollIndex[$fragment->node] ?? [];
            $scroll[$fragment->pseudoElement ?? ''] = $fragment->scroll;
            $this->scrollIndex[$fragment->node] = $scroll;
        }
    }

    /**
     * Indexes scroll containers in the order getBounds() does, past the copies moved by a scroll offset that hold none, which stay unbuilt.
     */
    private function indexScrolls(Fragment $fragment): void
    {
        if (null !== ($translation = LazyTranslation::of($fragment)) && !self::holdsScroll($translation[0])) {
            return;
        }
        $this->indexScroll($fragment);
        foreach ($fragment->children as $child) {
            $this->indexScrolls($child);
        }
    }

    private static function holdsScroll(Fragment $fragment): bool
    {
        self::$scrollHolders ??= new \WeakMap();

        return self::$scrollHolders[$fragment] ??= null !== $fragment->scroll || array_any($fragment->children, static fn (Fragment $child): bool => self::holdsScroll(LazyTranslation::origin($child)));
    }

    private function revealGeometry(): RevealGeometry
    {
        return $this->reveal ??= new RevealGeometry($this->steps, $this->textMeasurer, $this->layoutMetrics);
    }

    private function textPositioner(): TextPositioner
    {
        return $this->textPositioner ??= new TextPositioner($this->document, $this->steps, $this->tree, $this->textMeasurer);
    }
}
