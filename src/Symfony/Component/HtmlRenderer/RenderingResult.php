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

use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Html\ComposedTree;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\Layout\LazyTranslation;
use Symfony\Component\HtmlRenderer\Layout\LineMetrics;
use Symfony\Component\HtmlRenderer\Layout\ScrollGeometry;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\Filter;
use Symfony\Component\HtmlRenderer\Paint\PaintOrder;
use Symfony\Component\HtmlRenderer\Result\HitTester;
use Symfony\Component\HtmlRenderer\Result\PaintStepIndex;
use Symfony\Component\HtmlRenderer\Result\RevealGeometry;
use Symfony\Component\HtmlRenderer\Result\TextPositioner;

/**
 * @experimental
 */
final class RenderingResult
{
    /** The displays of the boxes that an inline element holding them is split around */
    private const LIFTED_DISPLAYS = ['block' => true, 'flow-root' => true, 'list-item' => true, 'table' => true, 'flex' => true, 'grid' => true];
    /** The elements whose box is atomic on a line, whose content is no box of theirs */
    private const REPLACED_ELEMENTS = ['img', 'svg', 'canvas', 'video', 'audio', 'object', 'embed', 'iframe', 'input', 'select', 'textarea'];

    private readonly \SplObjectStorage $boundsIndex;
    private readonly \SplObjectStorage $pseudoBoundsIndex;
    /** @var \SplObjectStorage<\Dom\Element, true> The elements whose boxes on each line were looked for */
    private readonly \SplObjectStorage $linesRead;
    /** @var \SplObjectStorage<Rect, true> The boxes getBounds() gives inline elements around the blocks lifted out of them */
    private readonly \SplObjectStorage $liftedBoxes;
    /** @var \SplObjectStorage<\Dom\Element, true> The inline elements that paint a box of their own, which Chrome does not cull */
    private readonly \SplObjectStorage $paintedInlines;
    /** @var \SplObjectStorage<Rect, Rect> The ascent and descent of the font of the text runs and inline boxes on a line, as Chrome boxes them */
    private readonly \SplObjectStorage $contentAreas;
    /** @var \SplObjectStorage<\Dom\Node, array<string, list<Rect>>> The boxes of the pseudo-elements in the flow, by pseudo-element */
    private readonly \SplObjectStorage $pseudoBoxes;
    /** @var \SplObjectStorage<\Dom\Node, true> The elements with an atomic pseudo-element in the flow, which gives them a box, as in Chrome */
    private readonly \SplObjectStorage $atomicPseudoElements;
    /** @var \SplObjectStorage<\Dom\Element, bool> Whether each inline element asked about is culled, as culledInline() tells */
    private readonly \SplObjectStorage $culledInlines;
    /** @var \SplObjectStorage<\Dom\Element, bool> Whether each inline element asked about is empty, as emptyInline() tells */
    private readonly \SplObjectStorage $emptyInlines;
    /** @var \SplObjectStorage<\Dom\Element, array{float, float}> The offsets of the relatively positioned elements */
    private readonly \SplObjectStorage $relativeOffsets;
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
    public function __construct(
        private readonly \Dom\HTMLDocument $document,
        private readonly \SplObjectStorage $styles,
        private readonly Fragment $layout,
        private readonly DisplayList $displayList,
        ?TextMeasurerInterface $textMeasurer = null,
        private readonly ?\Dom\Element $modal = null,
        private readonly ?LayoutMetricsInterface $layoutMetrics = null,
        private readonly ?\SplObjectStorage $composedParents = null,
        private readonly array $textSources = [],
        ?\SplObjectStorage $readingFlows = null,
        ?array $paintedSteps = null,
        private readonly ?Rect $viewport = null,
    ) {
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
        $this->liftedBoxes = new \SplObjectStorage();
        $this->paintedInlines = new \SplObjectStorage();
        $this->contentAreas = new \SplObjectStorage();
        $this->pseudoBoxes = new \SplObjectStorage();
        $this->atomicPseudoElements = new \SplObjectStorage();
        $this->culledInlines = new \SplObjectStorage();
        $this->emptyInlines = new \SplObjectStorage();
        $this->relativeOffsets = new \SplObjectStorage();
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

    /** @internal */
    public function getLayout(): Fragment
    {
        return $this->layout;
    }

    /**
     * The bounds of the box of the root element, those of the viewport when the document has no root element.
     */
    public function getRootBounds(): Rect
    {
        return $this->layout->bounds;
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
            $lifted = [];
            /** @var \WeakMap<\Dom\Node, array<string, true>> $outOfFlow */
            $outOfFlow = new \WeakMap();
            $inner = new \SplObjectStorage();
            LazyTranslation::walk($this->layout, function (Fragment $fragment, array $moves, ?Fragment $parent) use (&$lifted, $outOfFlow, $inner): bool {
                if (null === $node = $fragment->node) {
                    return true;
                }
                $rect = LazyTranslation::shift($fragment->bounds, $moves);
                // Like an absolutely positioned child, a pseudo-element out of the flow is no box of its element
                $outOfFlowPseudoElement = self::outOfFlowPseudoElement($fragment, $outOfFlow);
                // Like Element.getClientRects(), the grid of a table with captions, the alternative text of a broken image, the drawing of a canvas, a video or a frame and
                // the content a form control draws inside its box are not boxes of the element
                if ($node === $parent?->node && ($inner->offsetExists($parent) || \in_array($fragment->pseudoElement, ['table-grid', 'file-selector-button', 'file-label'], true)
                    || null === $fragment->pseudoElement && $node instanceof \Dom\Element && \in_array($node->localName, [...self::REPLACED_ELEMENTS, 'option', 'optgroup'], true))) {
                    $inner[$fragment] = true;
                } elseif (null !== $fragment->pseudoElement && $node === $parent?->node || null === $fragment->pseudoElement && (null !== $fragment->content || null !== $fragment->image) && $node instanceof \Dom\Element && \in_array($node->localName, ['img', 'svg', 'canvas'], true) && isset($this->boundsIndex[$node])) {
                    // Nor are the pseudo-elements inside its box, nor the drawing of an image, which an object-fit can
                    // leave in a clip of its own
                } elseif (!$outOfFlowPseudoElement && !($node instanceof \Dom\Text && null === $fragment->text && array_any($fragment->children, static fn (Fragment $child): bool => $child->node === $node))) {
                    // A text is boxed by its runs, not by a part that holds them, as the words of a justified line
                    $bounds = $this->boundsIndex[$node] ?? [];
                    $bounds[] = $rect;
                    if ($rect !== $content = self::contentArea($fragment, $rect, null !== $this->composedParents)) {
                        $this->contentAreas[$rect] = $content;
                    }
                    $this->boundsIndex[$node] = $bounds;
                    if ($node instanceof \Dom\Element && 'inline' === ($fragment->style['display'] ?? null) && self::paintsBox($fragment->style)) {
                        $this->paintedInlines[$node] = true;
                    }
                    // A forced break lifted out of a relatively positioned box holds the offsets of that box, which it counts
                    if ($node instanceof \Dom\Element && !isset($this->relativeOffsets[$node]) && 'line-break' !== ($fragment->style['display'] ?? null) && (isset($fragment->style['-renderer-relative-x']) || isset($fragment->style['-renderer-relative-y']))) {
                        $this->relativeOffsets[$node] = [(float) ($fragment->style['-renderer-relative-x'] ?? 0.0), (float) ($fragment->style['-renderer-relative-y'] ?? 0.0)];
                    }
                }
                if (null !== $pseudoElement = $fragment->pseudoElement) {
                    if ($rect !== $content = self::contentArea($fragment, $rect, null !== $this->composedParents)) {
                        $this->contentAreas[$rect] = $content;
                    }
                    $pseudo = $this->pseudoBoundsIndex[$node] ?? [];
                    $pseudo[$pseudoElement][] = $rect;
                    $this->pseudoBoundsIndex[$node] = $pseudo;
                    // The box of a pseudo-element in the flow is an item of a culled inline element, not its content
                    if (null === $fragment->text && $pseudoElement !== $parent?->pseudoElement && !$outOfFlowPseudoElement) {
                        $boxes = $this->pseudoBoxes[$node] ?? [];
                        $boxes[$pseudoElement][] = $this->contentAreas[$rect] ?? $rect;
                        $this->pseudoBoxes[$node] = $boxes;
                        if ('inline' !== ($fragment->style['display'] ?? 'inline')) {
                            $this->atomicPseudoElements[$node] = true;
                        }
                    }
                } elseif ($inlines = $this->liftedFrom($fragment)) {
                    // A block an inline element was split around: where its box goes among those of each inline ancestor
                    $lifted[] = [$fragment, $rect, array_map(fn (\Dom\Element $inline): array => [$inline, \count($this->boundsIndex[$inline] ?? [])], $inlines)];
                }

                return true;
            });
            if ($lifted) {
                $this->wrapLiftedBlocks($lifted);
            }
            if (!isset($this->boundsIndex[$this->document])) {
                $this->boundsIndex[$this->document] = [];
            }
        }

        if (null !== $pseudoElement) {
            return array_map(fn (Rect $rect): Rect => $this->contentAreas[$rect] ?? $rect, ($this->pseudoBoundsIndex[$node] ?? [])[$pseudoElement] ?? []);
        }
        $bounds = $this->boundsIndex[$node] ?? [];
        // Like Chrome, an inline element that paints no box of its own is boxed by its content, offset where that is
        // positioned relatively
        if ($node instanceof \Dom\Element && !isset($this->linesRead[$node]) && null !== $culled = $this->culledContentBounds($node)) {
            $this->linesRead[$node] = true;
            $this->boundsIndex[$node] = $bounds = $culled;
        } elseif (1 === \count($bounds) && $node instanceof \Dom\Element && !isset($this->linesRead[$node]) && !isset($this->liftedBoxes[$bounds[0]])) {
            $this->linesRead[$node] = true;
            if (null !== $lines = $this->lineBounds($node, $bounds[0])) {
                $this->boundsIndex[$node] = $bounds = $lines;
            }
        } elseif ($node instanceof \Dom\Element && !isset($this->linesRead[$node]) && array_any($bounds, fn (Rect $rect): bool => isset($this->liftedBoxes[$rect]))) {
            // So has each part of one split around blocks
            $this->linesRead[$node] = true;
            $this->boundsIndex[$node] = $bounds = $this->partLineBounds($node, $bounds);
        } elseif ($node instanceof \Dom\Element && \count($bounds) > 1 && !isset($this->linesRead[$node]) && isset($this->paintedInlines[$node])) {
            // And the parts of one that paints its box, cut on a line around a float, make one box there, as in Chrome
            $this->linesRead[$node] = true;
            $this->boundsIndex[$node] = $bounds = self::joinedParts(array_map(fn (Rect $rect): Rect => $this->contentAreas[$rect] ?? $rect, $bounds));
        }

        return array_map(fn (Rect $rect): Rect => $this->contentAreas[$rect] ?? $rect, $node instanceof \Dom\Text ? self::textBounds($bounds) : $bounds);
    }

    /**
     * Returns the inline elements a block was lifted out of, innermost first, through the elements with no box, as a slot.
     *
     * @return list<\Dom\Element>
     */
    private function liftedFrom(Fragment $fragment): array
    {
        if (!isset(self::LIFTED_DISPLAYS[$fragment->style['display'] ?? '']) || !$fragment->node instanceof \Dom\Element) {
            return [];
        }
        $inlines = [];
        for ($parent = $this->tree->parent($fragment->node); null !== $parent && \in_array($display = $this->styles[$parent]['display'] ?? null, ['inline', 'contents'], true); $parent = $this->tree->parent($parent)) {
            if ('inline' === $display) {
                $inlines[] = $parent;
            }
        }

        return $inlines;
    }

    /**
     * Gives the inline elements that blocks were lifted out of, in flow, a box of their own around them: like Chrome's
     * anonymous block, it spans the content box of the container across, and the blocks that follow one another down,
     * with no other box of the inline between them.
     *
     * @param non-empty-list<array{Fragment, Rect, list<array{\Dom\Element, int}>}> $lifted The fragments of the blocks, their bounds, and where their box goes among those of each inline ancestor
     */
    private function wrapLiftedBlocks(array $lifted): void
    {
        // The containers are the parents of the fragments, found down the fragments that hold the blocks
        $targets = new \SplObjectStorage();
        $holders = new \SplObjectStorage();
        foreach ($lifted as $index => [$fragment]) {
            $targets[$fragment] = $index;
            for ($node = $fragment->node instanceof \Dom\Element ? $this->tree->parent($fragment->node) : null; null !== $node; $node = $this->tree->parent($node)) {
                $holders[$node] = true;
            }
        }
        $parents = [];
        $path = [];
        $stack = [[$this->layout, [], 0]];
        while ($stack) {
            [$fragment, $moves, $depth] = array_pop($stack);
            $path[$depth] = [$fragment, $moves];
            if (isset($targets[$fragment])) {
                $parents[$targets[$fragment]] = [$path, $depth];
            }
            // A lifted block can hold others, lifted out of the inline elements it holds
            if (null === $fragment->node || isset($holders[$fragment->node])) {
                foreach (array_reverse(LazyTranslation::children($fragment, $moves)) as [$child, $childMoves]) {
                    $stack[] = [$child, $childMoves, $depth + 1];
                }
            }
        }
        $boxes = new \SplObjectStorage();
        foreach ($lifted as $index => [$fragment, $rect, $places]) {
            if (!isset($parents[$index])) {
                continue;
            }
            [$path, $depth] = $parents[$index];
            [$container, $moves] = $path[$depth - 1];
            // An inline element that holds the block's fragment was not split around it
            $stop = null;
            for ($level = $depth - 1; $level >= 0 && null === $stop; --$level) {
                $stop = $path[$level][0]->node;
            }
            $content = LazyTranslation::shift($container->getContentBox(), $moves);
            // A scrolled container moves its content, and the box with it
            $left = $content->x - ($container->scroll->offsetX ?? 0.0);
            foreach ($places as [$element, $place]) {
                if ($element === $stop || $stop instanceof \Dom\Element && $this->tree->contains($element, $stop)) {
                    break;
                }
                $previous = $boxes[$element] ?? [];
                // Blocks that follow one another in a container share a box, while each column holds one of its own
                if (null !== ($last = array_key_last($previous)) && $previous[$last][0] === $place && $previous[$last][2] === $container) {
                    $box = $previous[$last][1];
                    $previous[$last][1] = new Rect($box->x, $box->y, $box->width, max($box->height, $rect->y + $rect->height - $box->y));
                } else {
                    $previous[] = [$place, new Rect($left, $rect->y, $content->width, $rect->height), $container];
                }
                $this->liftedBoxes[$previous[array_key_last($previous)][1]] = true;
                $boxes[$element] = $previous;
            }
        }
        foreach ($boxes as $element) {
            // A multi-column container can leave an element whose block it holds without boxes of its own
            $bounds = $this->boundsIndex[$element] ?? [];
            $inserted = $boxes[$element];
            foreach (array_reverse($inserted) as [$place, $box]) {
                array_splice($bounds, $place, 0, [$box]);
            }
            $this->boundsIndex[$element] = $bounds;
        }
    }

    /**
     * Whether an inline box paints a box of its own: a background, borders, paddings, an outline or a shadow.
     *
     * @param array<string, string> $style
     */
    private static function paintsBox(array $style): bool
    {
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            if (0.0 !== (float) ($style['border-'.$side.'-width'] ?? 0) || 0.0 !== (float) ($style['padding-'.$side] ?? 0)) {
                return true;
            }
        }

        return !\in_array($style['background-color'] ?? 'transparent', ['transparent', 'rgba(0, 0, 0, 0)'], true)
            || 'none' !== ($style['background-image'] ?? 'none')
            || 'none' !== ($style['box-shadow'] ?? 'none')
            || !\in_array($style['outline-style'] ?? 'none', ['none', 'hidden'], true);
    }

    /**
     * Like Chrome's client rects, the box of a text run, a forced break or an inline box on a line spans the ascent and
     * descent of its font, and the vertical padding and borders of the box, not its line height.
     */
    private static function contentArea(Fragment $fragment, Rect $rect, bool $composed = false): Rect
    {
        if (null !== $fragment->text || 'line-break' === ($fragment->style['display'] ?? null)) {
            return isset($fragment->style['-renderer-text-hit-top'], $fragment->style['-renderer-text-hit-height']) ? new Rect($rect->x, $rect->y + (float) $fragment->style['-renderer-text-hit-top'], $rect->width, (float) $fragment->style['-renderer-text-hit-height']) : $rect;
        }
        // The parts of a box cut on lines span it already
        if (!$fragment->node instanceof \Dom\Element || !isset($fragment->style['-renderer-content-area']) || isset($fragment->style['-renderer-decoration-before'])) {
            return $rect;
        }
        // Laid out over several lines as one fragment, in a composed tree, it spans them
        if ($composed && self::spansLines($fragment)) {
            return $rect;
        }
        [$ascent, $descent, $snap] = array_map(floatval(...), explode(' ', $fragment->style['-renderer-content-area'])) + [2 => 0.0];
        $top = LineMetrics::verticalDecoration($fragment, 'top');
        $baseline = LineMetrics::inlineBaselineOffset($fragment);

        return new Rect($rect->x, $rect->y + ($baseline - $ascent + $snap - $top), $rect->width, $ascent + $descent + $top + LineMetrics::verticalDecoration($fragment, 'bottom'));
    }

    /**
     * Whether the content of an inline fragment lies on more than one line: its last leaf on a line, a text, an atomic
     * inline or an empty box, starts below its first.
     */
    private static function spansLines(Fragment $fragment): bool
    {
        $first = $last = $fragment;
        while (self::holdsLeaves($first)) {
            $first = $first->children[0];
        }
        while (self::holdsLeaves($last)) {
            $last = $last->children[\count($last->children) - 1];
        }

        return $first !== $last && $last->bounds->y >= $first->bounds->y + $first->bounds->height;
    }

    /**
     * Whether a fragment is an inline box with fragments on its lines inside.
     */
    private static function holdsLeaves(Fragment $fragment): bool
    {
        return null === $fragment->text && $fragment->children && 'inline' === ($fragment->style['display'] ?? null);
    }

    /**
     * Joins the boxes that follow one another on a line, touching.
     *
     * @param list<Rect> $bounds
     *
     * @return list<Rect>
     */
    private static function joinedParts(array $bounds): array
    {
        $joined = [];
        foreach ($bounds as $rect) {
            if ($joined && null !== $both = self::joined($joined[\count($joined) - 1], $rect)) {
                $joined[\count($joined) - 1] = $both;
            } else {
                $joined[] = $rect;
            }
        }

        return $joined;
    }

    /**
     * The box of two boxes on a line that touch, on either side, as runs right to left come from right to left; or null.
     */
    private static function joined(Rect $last, Rect $rect): ?Rect
    {
        if ($last->y !== $rect->y || $last->height !== $rect->height) {
            return null;
        }
        if (abs($last->x + $last->width - $rect->x) < 1e-6) {
            return new Rect($last->x, $last->y, $rect->x + $rect->width - $last->x, $last->height);
        }

        return abs($rect->x + $rect->width - $last->x) < 1e-6 ? new Rect($rect->x, $last->y, $last->x + $last->width - $rect->x, $last->height) : null;
    }

    /**
     * The boxes of the content of an inline element Chrome culls, which has no box of its own; null otherwise.
     *
     * @return list<Rect>|null
     */
    private function culledContentBounds(\Dom\Element $element): ?array
    {
        if (null !== $this->composedParents || !$this->culledInline($element)) {
            return null;
        }

        return $this->culledLeaves($element) ?: null;
    }

    /**
     * Like Chrome, the boxes of the items in a culled inline element, one per text on each line, in document order.
     *
     * @return list<Rect>
     */
    private function culledLeaves(\Dom\Element $element): array
    {
        $items = ($this->pseudoBoxes[$element] ?? [])['before'] ?? [];
        for ($child = $element->firstChild; null !== $child; $child = $child->nextSibling) {
            if ($child instanceof \Dom\Text) {
                // A text measured in pieces is one item on its line, and collapsed spaces are none
                $last = null;
                foreach (self::textBounds($this->boundsIndex[$child] ?? []) as $run) {
                    if ($run->width > 0.0) {
                        $rect = $this->contentAreas[$run] ?? $run;
                        if (null !== $last && null !== $joined = self::joined($last, $rect)) {
                            $items[\count($items) - 1] = $last = $joined;
                        } else {
                            $items[] = $last = $rect;
                        }
                    }
                }
            } elseif ($child instanceof \Dom\Element) {
                $style = $this->styles[$child] ?? [];
                if ('none' === ($style['display'] ?? 'inline') || \in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) || 'none' !== ($style['float'] ?? 'none')) {
                    continue;
                }
                // Any other child gives its boxes: a forced break, the box of no width where it ends its line
                array_push($items, ...('contents' === ($style['display'] ?? 'inline') || $this->culledInline($child) ? $this->culledLeaves($child) : $this->getBounds($child)));
            }
        }

        return [...$items, ...($this->pseudoBoxes[$element] ?? [])['after'] ?? []];
    }

    /**
     * Whether an inline element holds no text, atomic box or block in flow.
     */
    private function emptyInline(\Dom\Element $element): bool
    {
        if (isset($this->emptyInlines[$element])) {
            return $this->emptyInlines[$element];
        }
        $empty = true;
        for ($child = $element->firstChild; null !== $child && $empty; $child = $child->nextSibling) {
            if ($child instanceof \Dom\Text && self::textBounds($this->boundsIndex[$child] ?? [])) {
                $empty = false;
            } elseif ($child instanceof \Dom\Element) {
                $style = $this->styles[$child] ?? [];
                if (\in_array($style['display'] ?? 'inline', ['none', 'contents'], true) || \in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) || 'none' !== ($style['float'] ?? 'none')) {
                    continue;
                }
                $empty = 'inline' === ($style['display'] ?? 'inline') && $this->emptyInline($child);
            }
        }

        return $this->emptyInlines[$element] = $empty;
    }

    private function culledInline(\Dom\Element $element): bool
    {
        if (isset($this->culledInlines[$element])) {
            return $this->culledInlines[$element];
        }
        $style = $this->styles[$element] ?? [];
        if ('inline' !== ($style['display'] ?? null) || null !== $element->firstChild && !isset($this->boundsIndex[$element]) || 'static' !== ($style['position'] ?? 'static') || 'none' !== ($style['float'] ?? 'none') || self::paintsBox($style)) {
            return $this->culledInlines[$element] = false;
        }
        // A flex or grid item is a block
        if ($element->parentNode instanceof \Dom\Element && \in_array(($this->styles[$element->parentNode] ?? [])['display'] ?? null, ['flex', 'inline-flex', 'grid', 'inline-grid'], true)) {
            return $this->culledInlines[$element] = false;
        }
        if (self::hasMargin($style) || 1.0 !== (float) ($style['opacity'] ?? 1) || 'none' !== ($style['transform'] ?? 'none') || 'none' !== ($style['filter'] ?? 'none') || $this->emptyInline($element) || isset($this->atomicPseudoElements[$element])) {
            return $this->culledInlines[$element] = false;
        }

        return $this->culledInlines[$element] = !$this->holdsBoxedContent($element, $style);
    }

    /**
     * Whether the content of an inline element needs a box around it on its line: an atomic inline or a block, an inline
     * box with a margin, its own vertical alignment, or a font of other metrics, through the elements with no box.
     *
     * @param array<string, string> $style The style of the inline element
     */
    private function holdsBoxedContent(\Dom\Element $parent, array $style): bool
    {
        for ($child = $parent->firstChild; null !== $child; $child = $child->nextSibling) {
            if (!$child instanceof \Dom\Element || !$childStyle = $this->styles[$child] ?? []) {
                continue;
            }
            $display = $childStyle['display'] ?? 'inline';
            if ('none' === $display || \in_array($childStyle['position'] ?? 'static', ['absolute', 'fixed'], true) || 'none' !== ($childStyle['float'] ?? 'none')) {
                continue;
            }
            if ('contents' === $display) {
                // Its own text, even a collapsed space, takes its font
                $font = ($childStyle['font-size'] ?? null) !== ($style['font-size'] ?? null) || ($childStyle['font-family'] ?? null) !== ($style['font-family'] ?? null);
                if ($font && array_any(iterator_to_array($child->childNodes), static fn (\Dom\Node $node): bool => $node instanceof \Dom\Text && '' !== $node->data) || $this->holdsBoxedContent($child, $style)) {
                    return true;
                }
                continue;
            }
            if ('inline' !== $display || \in_array($child->localName, self::REPLACED_ELEMENTS, true) || self::hasMargin($childStyle) || 'baseline' !== ($childStyle['vertical-align'] ?? 'baseline')
                || ($childStyle['font-size'] ?? null) !== ($style['font-size'] ?? null) || ($childStyle['font-family'] ?? null) !== ($style['font-family'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, string> $style */
    private static function hasMargin(array $style): bool
    {
        return array_any(['margin-top', 'margin-right', 'margin-bottom', 'margin-left'], static fn (string $property): bool => 0.0 !== (float) ($style[$property] ?? 0));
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
            if (null === $next || $next->y < $rect->y || $next->y + $next->height > $rect->y + $rect->height || $next->height === $rect->height && (abs($next->x - $rect->x) > 1e-6 || abs($next->width - $rect->width) > 1e-6)) {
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
        // In a composed tree, the children of an element are not those of its node; and a float or an absolutely positioned
        // box is a block
        $style = $this->styles[$element] ?? [];
        if ('inline' !== ($style['display'] ?? null) || 'none' !== ($style['float'] ?? 'none') || \in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) || null !== $this->composedParents) {
            return null;
        }

        return self::linesOf($this->lineLeaves($element), $bounds);
    }

    /**
     * Returns the boxes of an inline element split around blocks, each part on each of its lines; the boxes around the
     * blocks stay as they are.
     *
     * @param list<Rect> $bounds
     *
     * @return list<Rect>
     */
    private function partLineBounds(\Dom\Element $element, array $bounds): array
    {
        if ('inline' !== ($this->styles[$element]['display'] ?? null) || null !== $this->composedParents) {
            return $bounds;
        }
        // The leaves and the parts are in document order: each leaf is in the first part from the last one that holds it
        $leaves = array_fill(0, \count($bounds), []);
        $at = 0;
        foreach ($this->lineLeaves($element, true) as $entry) {
            $leaf = $entry[2];
            $middle = $leaf->y + $leaf->height / 2;
            for ($part = $at; $part < \count($bounds); ++$part) {
                $rect = $bounds[$part];
                if (!isset($this->liftedBoxes[$rect]) && $middle >= $rect->y && $middle < $rect->y + $rect->height && $leaf->x >= $rect->x - 1e-6 && $leaf->x <= $rect->x + $rect->width + 1e-6) {
                    $at = $part;
                    $leaves[$part][] = $entry;
                    break;
                }
            }
        }
        $split = [];
        foreach ($bounds as $part => $rect) {
            array_push($split, ...($leaves[$part] ? self::linesOf($leaves[$part], $rect) ?? [$rect] : [$rect]));
        }

        return $split;
    }

    /**
     * The leaves of an inline element in document order: its text runs and atomic inlines, and whether each is text.
     *
     * @param bool $inline Whether to leave out the blocks lifted out of it
     *
     * @return \Generator<int, array{Rect, bool, Rect}> Each leaf as Chrome boxes it, whether it is text, and its box on its line
     */
    private function lineLeaves(\Dom\Element $element, bool $inline = false): \Generator
    {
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
                if ('none' === $display || \in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) || 'none' !== ($style['float'] ?? 'none') || $inline && isset(self::LIFTED_DISPLAYS[$display])) {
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
            // A box positioned relatively is on its line where it would be without its offset
            [$dx, $dy] = \count($this->relativeOffsets) > 0 ? $this->relativeOffset($node, $element) : [0.0, 0.0];
            foreach ($leaves as $raw) {
                $leaf = $this->contentAreas[$raw] ?? $raw;
                yield 0.0 === $dx && 0.0 === $dy ? [$leaf, $text, $raw] : [new Rect($leaf->x - $dx, $leaf->y - $dy, $leaf->width, $leaf->height), $text, new Rect($raw->x - $dx, $raw->y - $dy, $raw->width, $raw->height)];
            }
        }
    }

    /**
     * The sum of the relative offsets of a node and its ancestors below an element.
     *
     * @return array{float, float}
     */
    private function relativeOffset(\Dom\Node $node, \Dom\Element $element): array
    {
        $dx = $dy = 0.0;
        for (; null !== $node && $node !== $element; $node = $node->parentNode) {
            if ($node instanceof \Dom\Element && isset($this->relativeOffsets[$node])) {
                [$x, $y] = $this->relativeOffsets[$node];
                $dx += $x;
                $dy += $y;
            }
        }

        return [$dx, $dy];
    }

    /**
     * The boxes of the lines of leaves, or null on one line.
     *
     * @param iterable<array{Rect, bool, Rect}> $leaves
     *
     * @return list<Rect>|null
     */
    private static function linesOf(iterable $leaves, Rect $bounds): ?array
    {
        // A leaf starts a line unless its middle is on the line before or the middle of that line is on it, as on the next
        // line or in the next column: the boxes of the leaves on their lines tell, as the content areas of a text can be
        // taller than its lines
        $lines = [];
        foreach ($leaves as [$leaf, $text, $raw]) {
            if ($raw->height <= 0.0) {
                continue;
            }
            // On one line, it is no taller than its first leaf
            if (!$lines && $bounds->height <= $raw->height) {
                return null;
            }
            // Each line spans its leaves across, and its text down when it has some, as the element's own box does
            $line = array_key_last($lines);
            $middle = $raw->y + $raw->height / 2;
            if (null !== $line && ($middle >= $lines[$line][6] && $middle < $lines[$line][7] || ($lineMiddle = ($lines[$line][6] + $lines[$line][7]) / 2) >= $raw->y && $lineMiddle < $raw->y + $raw->height)) {
                [$left, $top, $right, $bottom, $textTop, $textBottom, $rawTop, $rawBottom] = $lines[$line];
                $lines[$line] = [min($left, $leaf->x), min($top, $leaf->y), max($right, $leaf->x + $leaf->width), max($bottom, $leaf->y + $leaf->height), $text ? min($textTop, $leaf->y) : $textTop, $text ? max($textBottom, $leaf->y + $leaf->height) : $textBottom, min($rawTop, $raw->y), max($rawBottom, $raw->y + $raw->height)];
            } else {
                $lines[] = [$leaf->x, $leaf->y, $leaf->x + $leaf->width, $leaf->y + $leaf->height, $text ? $leaf->y : \INF, $text ? $leaf->y + $leaf->height : -\INF, $raw->y, $raw->y + $raw->height];
            }
        }

        return \count($lines) < 2 ? null : array_map(static fn (array $line): Rect => \INF === $line[4] ? new Rect($line[0], $line[1], $line[2] - $line[0], $line[3] - $line[1]) : new Rect($line[0], $line[4], $line[2] - $line[0], $line[5] - $line[4]), $lines);
    }

    /**
     * Whether a fragment is the box of an absolutely positioned pseudo-element, or a fragment of its content, which
     * comes after it in tree order.
     *
     * @param \WeakMap<\Dom\Node, array<string, true>> $outOfFlow The pseudo-elements found out of the flow so far
     */
    private static function outOfFlowPseudoElement(Fragment $fragment, \WeakMap $outOfFlow): bool
    {
        if (null === $pseudoElement = $fragment->pseudoElement) {
            return false;
        }
        if (\in_array($fragment->style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
            $found = $outOfFlow[$fragment->node] ?? [];
            $found[$pseudoElement] = true;
            $outOfFlow[$fragment->node] = $found;

            return true;
        }

        return isset(($outOfFlow[$fragment->node] ?? [])[$pseudoElement]);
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
            /** @var \WeakMap<\Dom\Node, array<string, true>> $outOfFlow */
            $outOfFlow = new \WeakMap();
            $pending = [$this->layout];
            while ($pending) {
                $fragment = array_pop($pending);
                if (null !== $fragment->node && !self::outOfFlowPseudoElement($fragment, $outOfFlow)) {
                    $this->fragmentNodes[$fragment->node] = true;
                    // getBounds() gives the inline elements a block was lifted out of a box around it, even with no fragment of their own
                    if (null === $fragment->pseudoElement) {
                        foreach ($this->liftedFrom($fragment) as $inline) {
                            $this->fragmentNodes[$inline] = true;
                        }
                    }
                }
                foreach ($fragment->children as $child) {
                    // Reading a copy builds it, while the fragment it moves has the same nodes
                    $pending[] = LazyTranslation::isBuilt($child) ? $child : LazyTranslation::origin($child);
                }
            }
        }

        return isset($this->fragmentNodes[$node]);
    }

    /** @internal */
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

    public function getElementAt(float $x, float $y): ?\Dom\Element
    {
        return $this->getHitWitness($x, $y)['element'] ?? null;
    }

    /**
     * The cursor the pointer shows at a point, null when it is over no element: the last keyword of the computed cursor
     * of the element hit, with auto resolved to text over an editable text and to default elsewhere.
     */
    public function getCursorAt(float $x, float $y): ?string
    {
        if (null === $element = ($hit = $this->getHitWitness($x, $y))['element'] ?? null) {
            return null;
        }
        $cursor = strtolower(trim((string) preg_replace('/^.*,/s', '', $this->getComputedStyle($element)['cursor'] ?? 'auto')));
        if ('auto' === $cursor) {
            return ($hit['text-control'] ?? false) ? 'text' : 'default';
        }

        return $cursor;
    }

    /**
     * The first point, in paint order, where text of an element or of its descendants is visible: painted, not left out
     * by its clips, and neither hidden by visibility, a zero opacity, an opacity(0) filter nor a transparent fill.
     *
     * The points tried are those of a grid of cells from the origin of the viewport: in each cell a text box covers, the
     * point of the box nearest to the center of the cell. Text drawn under a transform other than a translation has no
     * cell of the grid, and is left out.
     *
     * @param int                                           $columns The columns of the grid
     * @param int                                           $rows    The rows of the grid
     * @param (\Closure(float, float, int, int): bool)|null $accept  Can refuse a point, given its coordinates and the column and row of its cell, like one whose cell a device leaves blank
     *
     * @return array{x: float, y: float, column: int, row: int}|null
     */
    public function getFirstVisiblePoint(\Dom\Element $element, float $cellWidth, float $cellHeight, int $columns, int $rows, ?\Closure $accept = null): ?array
    {
        // A subtree left out lies outside its clips, where no point of it is visible
        $steps = $this->getPaintedSteps();
        $pruned = new \SplObjectStorage();
        foreach ($steps as $step) {
            if ('pruned' === $step['type']) {
                $pruned[$step['fragment']] = true;
            }
        }
        $eligible = new \SplObjectStorage();
        $stack = [[$this->layout, false, true]];
        while ($stack) {
            [$fragment, $inside, $visible] = array_pop($stack);
            $inside = $inside || $fragment->node === $element;
            $visible = $visible && (float) ($fragment->style['opacity'] ?? 1) > 0;
            if ($visible && isset($fragment->style['filter'])) {
                [$filter] = Filter::split($fragment->style['filter']);
                $filter = null !== $filter ? Filter::parse($filter) : null;
                if (null !== $filter && array_any($filter->functions, static fn (array $function): bool => 'opacity' === $function[0] && $function[1] <= 0)) {
                    $visible = false;
                }
            }
            if ($inside && $visible && !PaintOrder::isHidden($fragment) && null !== $fragment->text && '' !== trim($fragment->text) && self::isPainted($fragment->style)) {
                $eligible[$fragment] = true;
            }
            // Nothing in a subtree left out has a step
            if (isset($pruned[$fragment])) {
                continue;
            }
            foreach ($fragment->children as $child) {
                // A copy that painting left unbuilt holds no step, and reading it would build it
                if (!LazyTranslation::isBuilt($child)) {
                    continue;
                }
                $stack[] = [$child, $inside, $visible];
            }
        }
        foreach ($steps as $step) {
            $fragment = $step['fragment'];
            if ('content' !== $step['type'] || !isset($eligible[$fragment])) {
                continue;
            }
            $matrix = $step['matrix'];
            if (abs($matrix[0] - 1) > 1e-9 || abs($matrix[1]) > 1e-9 || abs($matrix[2]) > 1e-9 || abs($matrix[3] - 1) > 1e-9) {
                continue;
            }
            $bounds = $fragment->bounds;
            $left = max(0, (int) floor(($bounds->x + $matrix[4]) / $cellWidth));
            $top = max(0, (int) floor(($bounds->y + $matrix[5]) / $cellHeight));
            $right = min($columns, (int) ceil(($bounds->x + $bounds->width + $matrix[4]) / $cellWidth));
            $bottom = min($rows, (int) ceil(($bounds->y + $bounds->height + $matrix[5]) / $cellHeight));
            for ($row = $top; $row < $bottom; ++$row) {
                for ($column = $left; $column < $right; ++$column) {
                    $x = min($bounds->x + $bounds->width + $matrix[4] - 1e-9, max($bounds->x + $matrix[4], ($column + .5) * $cellWidth));
                    $y = min($bounds->y + $bounds->height + $matrix[5] - 1e-9, max($bounds->y + $matrix[5], ($row + .5) * $cellHeight));
                    if (null !== PaintOrder::point($step, $x, $y) && (null === $accept || $accept($x, $y, $column, $row))) {
                        return ['x' => $x, 'y' => $y, 'column' => $column, 'row' => $row];
                    }
                }
            }
        }

        return null;
    }

    /** @internal @return array{element: \Dom\Element, axis: string}|null */
    public function getScrollbarAt(float $x, float $y): ?array
    {
        $hit = $this->getHitWitness($x, $y);

        return null !== ($hit['axis'] ?? null) ? ['element' => $hit['element'], 'axis' => $hit['axis']] : null;
    }

    /**
     * The scroll control at a point, a scroll button or a scroll marker of a scroll container.
     *
     * @return array{element: \Dom\Element, action: 'up'|'down'|'left'|'right'|'marker', disabled: bool, target?: \Dom\Element}|null The scroll container, or the element a marker scrolls to as target; disabled when the button cannot scroll further
     */
    public function getScrollControlAt(float $x, float $y): ?array
    {
        return $this->getHitWitness($x, $y)['control'] ?? null;
    }

    /**
     * Whether the text fill of a style is not transparent; a color the renderer cannot read, which a host color names,
     * is painted.
     */
    private static function isPainted(array $style): bool
    {
        $color = $style['color'] ?? 'black';
        $fill = $style['-webkit-text-fill-color'] ?? $color;
        $rgba = ColorValue::parse('currentcolor' === strtolower($fill) ? $color : $fill);

        return !\is_array($rgba) || $rgba[1] > 0;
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
