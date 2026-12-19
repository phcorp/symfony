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
    /** @var \SplObjectStorage<\Dom\Element, true> The elements whose boxes on each line were looked for */
    private readonly \SplObjectStorage $linesRead;
    private readonly \SplObjectStorage $scrollIndex;
    /** @var \SplObjectStorage<\Dom\Node, array<string, array<string, string>>> The styles of the scroll ports with a scroll padding, by pseudo-element */
    private readonly \SplObjectStorage $scrollPaddings;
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
        $this->linesRead = new \SplObjectStorage();
        $this->scrollIndex = new \SplObjectStorage();
        $this->scrollPaddings = new \SplObjectStorage();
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

    /**
     * Returns the first box of an element, as getBounds() gives it. Before getBounds() indexes the layout, it only walks
     * the fragments that can hold the element: the anonymous ones and those of its ancestors, under which the layout puts
     * the fragments of an element, out of flow or in the top layer too (the root holds the top layer).
     *
     * @internal
     */
    public function getFirstBounds(\Dom\Element $element): ?Rect
    {
        // An inline element has a box per line, and in a composed tree, the fragments of an element are not under those of its ancestors
        if (!isset($this->boundsIndex[$this->document]) && null === $this->composedParents && 'inline' !== ($this->styles[$element]['display'] ?? null)) {
            $first = LazyTranslation::walkBounds($this->layout, static fn (\Dom\Node $node): bool => $node === $element, static fn (Fragment $fragment): bool => null === $fragment->node || $fragment->node->contains($element));
            if (null !== $first) {
                return $first;
            }
        }

        return $this->getBounds($element)[0] ?? null;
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

        if (null !== $pseudoElement) {
            return ($this->pseudoBoundsIndex[$node] ?? [])[$pseudoElement] ?? [];
        }
        $bounds = $this->boundsIndex[$node] ?? [];
        // An inline element laid out as one fragment over several lines has one box per line
        if (1 === \count($bounds) && $node instanceof \Dom\Element && !isset($this->linesRead[$node])) {
            $this->linesRead[$node] = true;
            if (null !== $lines = $this->lineBounds($node, $bounds[0])) {
                $this->boundsIndex[$node] = $bounds = $lines;
            }
        }

        return $node instanceof \Dom\Text ? self::textBounds($bounds) : $bounds;
    }

    /**
     * Returns the boxes of the runs of a text on its lines: the fragment that holds them, which comes before them, has none.
     *
     * @param list<Rect> $bounds
     *
     * @return list<Rect>
     */
    private static function textBounds(array $bounds): array
    {
        $runs = [];
        foreach ($bounds as $index => $rect) {
            $next = $bounds[$index + 1] ?? null;
            // The runs it holds lie within it from top to bottom, wider than it when a word overflows its line
            if (null === $next || $next->y < $rect->y || $next->y + $next->height > $rect->y + $rect->height || $next->height === $rect->height && ($next->x !== $rect->x || $next->width !== $rect->width)) {
                $runs[] = $rect;
            }
        }

        return $runs;
    }

    /**
     * Returns the boxes of an inline element on each of its lines, as its text and atomic inlines lie on them, or null on
     * one line: laid out over several lines as one fragment, it has one box.
     *
     * @return list<Rect>|null
     */
    private function lineBounds(\Dom\Element $element, Rect $bounds): ?array
    {
        // In a composed tree, the children of an element are not those of its node
        if ('inline' !== ($this->styles[$element]['display'] ?? null) || null !== $this->composedParents) {
            return null;
        }
        // Leaves in document order: a leaf starts a line unless its middle is on the line before or the middle of that line
        // is on it, as on the next line or in the next column
        $lines = [];
        $pending = null === $element->firstChild ? [] : [$element->firstChild];
        while ($pending) {
            $node = array_pop($pending);
            if (null !== $node->nextSibling) {
                $pending[] = $node->nextSibling;
            }
            if ($node instanceof \Dom\Element) {
                $style = $this->styles[$node] ?? [];
                $display = $style['display'] ?? 'inline';
                // Out of flow, a box lies on no line
                if ('none' === $display || \in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) || 'none' !== ($style['float'] ?? 'none')) {
                    continue;
                }
                // An atomic inline, or a replaced element, is one leaf
                if ('contents' !== $display && ('inline' !== $display || null === $node->firstChild)) {
                    $leaves = $this->boundsIndex[$node] ?? [];
                } else {
                    $leaves = [];
                    foreach ($this->pseudoBoundsIndex[$node] ?? [] as $pseudo) {
                        array_push($leaves, ...$pseudo);
                    }
                    if (null !== $node->firstChild) {
                        $pending[] = $node->firstChild;
                    }
                }
            } else {
                $leaves = self::textBounds($this->boundsIndex[$node] ?? []);
            }
            $text = $node instanceof \Dom\Text;
            foreach ($leaves as $leaf) {
                if ($leaf->height <= 0.0) {
                    continue;
                }
                // On one line, it is no taller than its first leaf
                if (!$lines && $bounds->height <= $leaf->height) {
                    return null;
                }
                // Each line spans its leaves across, and its text down when it has some, as the element's own box does
                $line = array_key_last($lines);
                $middle = $leaf->y + $leaf->height / 2;
                if (null !== $line && ($middle >= $lines[$line][1] && $middle < $lines[$line][3] || ($lineMiddle = ($lines[$line][1] + $lines[$line][3]) / 2) >= $leaf->y && $lineMiddle < $leaf->y + $leaf->height)) {
                    [$left, $top, $right, $bottom, $textTop, $textBottom] = $lines[$line];
                    $lines[$line] = [min($left, $leaf->x), min($top, $leaf->y), max($right, $leaf->x + $leaf->width), max($bottom, $leaf->y + $leaf->height), $text ? min($textTop, $leaf->y) : $textTop, $text ? max($textBottom, $leaf->y + $leaf->height) : $textBottom];
                } else {
                    $lines[] = [$leaf->x, $leaf->y, $leaf->x + $leaf->width, $leaf->y + $leaf->height, $text ? $leaf->y : \INF, $text ? $leaf->y + $leaf->height : -\INF];
                }
            }
        }

        return \count($lines) < 2 ? null : array_map(static fn (array $line): Rect => \INF === $line[4] ? new Rect($line[0], $line[1], $line[2] - $line[0], $line[3] - $line[1]) : new Rect($line[0], $line[4], $line[2] - $line[0], $line[5] - $line[4]), $lines);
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

    /**
     * @internal the style of a scroll port that has a scroll padding, as the reveal geometry reads it, or an empty array
     *
     * @return array<string, string>
     */
    public function getScrollPortStyle(\Dom\Element $element, ?string $pseudoElement = null): array
    {
        $this->getScrollGeometry($element, $pseudoElement);

        return ($this->scrollPaddings[$element] ?? [])[$pseudoElement ?? ''] ?? [];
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
    public function getScrollOffsetToRevealBounds(Rect $bounds, \Dom\Element $container, array $alignment = ['nearest', 'nearest'], ?string $pseudoElement = null): ?array
    {
        return $this->revealGeometry()->offsetToRevealBounds($this, $bounds, $container, $alignment, $pseudoElement);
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
            $style = $fragment->style;
            if (isset($style['-renderer-scroll-padding-top']) || isset($style['-renderer-scroll-padding-right']) || isset($style['-renderer-scroll-padding-bottom']) || isset($style['-renderer-scroll-padding-left'])) {
                $paddings = $this->scrollPaddings[$fragment->node] ?? [];
                $paddings[$fragment->pseudoElement ?? ''] = $style;
                $this->scrollPaddings[$fragment->node] = $paddings;
            }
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
