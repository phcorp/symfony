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

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\Layout\ScrollbarGeometry;
use Symfony\Component\HtmlRenderer\Layout\ScrollGeometry;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\PaintOrder;
use Symfony\Component\HtmlRenderer\Paint\Transform;
use Symfony\Component\HtmlRenderer\Text\CaretGeometry;

/**
 * @experimental
 */
final class RenderingResult
{
    private readonly \SplObjectStorage $boundsIndex;
    private readonly \SplObjectStorage $pseudoBoundsIndex;
    private readonly \SplObjectStorage $scrollIndex;
    private ?array $paintOrder = null;
    private readonly TextMeasurerInterface $textMeasurer;
    /** @var \SplObjectStorage<\Dom\Element, list<\Dom\Element>>|null */
    private readonly ?\SplObjectStorage $readingFlows;

    /**
     * @param list<array{\Dom\Element, string, list<array{\Dom\Text, string, int, int}>}> $textSources  Internal raw blocks collected only for text-fragment navigation
     * @param \SplObjectStorage<\Dom\Element, list<\Dom\Element>>|null                    $readingFlows Internal logical layout-item orders for active reading-flow scopes
     *
     * @internal
     */
    public function __construct(private readonly \Dom\HTMLDocument $document, private readonly \SplObjectStorage $styles, private readonly Fragment $layout, private readonly DisplayList $displayList, ?TextMeasurerInterface $textMeasurer = null, private readonly ?\Dom\Element $modal = null, private readonly ?LayoutMetricsInterface $layoutMetrics = null, private readonly ?\SplObjectStorage $composedParents = null, private readonly array $textSources = [], ?\SplObjectStorage $readingFlows = null)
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

    /** @return list<Rect> */
    public function getBounds(\Dom\Node $node, ?string $pseudoElement = null): array
    {
        if (!isset($this->boundsIndex[$this->document])) {
            $visit = function (Fragment $fragment) use (&$visit): void {
                if (null !== $fragment->node) {
                    if (null !== $fragment->scroll) {
                        $scroll = $this->scrollIndex[$fragment->node] ?? [];
                        $scroll[$fragment->pseudoElement ?? ''] = $fragment->scroll;
                        $this->scrollIndex[$fragment->node] = $scroll;
                    }
                    $bounds = $this->boundsIndex[$fragment->node] ?? [];
                    $bounds[] = $fragment->bounds;
                    $this->boundsIndex[$fragment->node] = $bounds;
                    if (null !== $fragment->pseudoElement) {
                        $pseudo = $this->pseudoBoundsIndex[$fragment->node] ?? [];
                        $pseudo[$fragment->pseudoElement][] = $fragment->bounds;
                        $this->pseudoBoundsIndex[$fragment->node] = $pseudo;
                    }
                }
                foreach ($fragment->children as $child) {
                    $visit($child);
                }
            };
            $visit($this->layout);
            if (!isset($this->boundsIndex[$this->document])) {
                $this->boundsIndex[$this->document] = [];
            }
        }

        return null === $pseudoElement ? ($this->boundsIndex[$node] ?? []) : (($this->pseudoBoundsIndex[$node] ?? [])[$pseudoElement] ?? []);
    }

    public function getScrollGeometry(\Dom\Element $element, ?string $pseudoElement = null): ?ScrollGeometry
    {
        $this->getBounds($element);

        return ($this->scrollIndex[$element] ?? [])[$pseudoElement ?? ''] ?? null;
    }

    /** @internal */
    public function getScrollOffsetToReveal(\Dom\Element $element, \Dom\Element $container, bool $caret = false, array $alignment = ['nearest', 'nearest'], ?Rect $contentBounds = null): ?array
    {
        $geometry = $this->getScrollGeometry($container);
        if (null === $geometry) {
            return null;
        }
        $matrix = null;
        $portStyle = [];
        $targets = [];
        $boxes = [];
        foreach ($this->paintSteps() as $step) {
            $fragment = $step['fragment'];
            if ('background' === $step['type'] && $fragment->node === $container && null === $fragment->pseudoElement) {
                if (null === $matrix) {
                    $matrix = $step['matrix'];
                    $portStyle = $fragment->style;
                }
            }
            if (null !== $fragment->pseudoElement || $fragment->node !== $element || !array_any($step['clips'], static fn (array $clip): bool => $clip['owner']->node === $container)) {
                continue;
            }
            if (($caret || null !== $contentBounds ? 'content' : 'background') === $step['type'] && !($caret && null === CaretGeometry::bounds($fragment, $this->textMeasurer, $this->layoutMetrics))) {
                $targets[] = $step;
            } elseif (null !== $contentBounds && !$caret && 'background' === $step['type']) {
                $boxes[] = $step;
            }
        }
        // Content bounds inside a box without replaced content are relative to its own content box
        $targets = $targets ?: $boxes;
        if (null === $matrix || !$targets) {
            return null;
        }
        $step = $targets[$caret ? array_key_last($targets) : 0];
        $bounds = $caret ? CaretGeometry::bounds($step['fragment'], $this->textMeasurer, $this->layoutMetrics) : $step['fragment']->bounds;
        if (null !== $contentBounds) {
            $content = $step['fragment']->getContentBox();
            $bounds = new Rect($content->x + $contentBounds->x, $content->y + $contentBounds->y, $contentBounds->width, $contentBounds->height);
        }
        $bounds = $this->transformBounds($bounds, $step['matrix'], $matrix);

        return null === $bounds ? null : $this->revealBounds($bounds, $container, $alignment, $portStyle, $step['fragment']->style);
    }

    /** @internal Returns unclipped element or caret bounds in the document viewport, optionally within an embedded content viewport. */
    public function getViewportBounds(\Dom\Element $element, ?Rect $contentBounds = null, bool $caret = false): ?Rect
    {
        $caretBounds = null;
        foreach ($this->paintSteps() as $step) {
            $fragment = $step['fragment'];
            if ((null === $contentBounds && !$caret ? 'background' : 'content') !== $step['type'] || $fragment->node !== $element || null !== $fragment->pseudoElement) {
                continue;
            }
            $bounds = $caret ? CaretGeometry::bounds($fragment, $this->textMeasurer, $this->layoutMetrics) : $fragment->bounds;
            if (null === $bounds) {
                continue;
            }
            if (null !== $contentBounds) {
                $content = $fragment->getContentBox();
                $bounds = new Rect($content->x + $contentBounds->x, $content->y + $contentBounds->y, $contentBounds->width, $contentBounds->height);
            }

            $bounds = $this->transformBounds($bounds, $step['matrix']);
            if (!$caret) {
                return $bounds;
            }
            $caretBounds = $bounds;
        }

        return $caretBounds;
    }

    /**
     * @internal the bounds use the container's untransformed document coordinates, including current scroll translation
     *
     * @param array{"nearest"|"start"|"center", "nearest"|"start"|"center"} $alignment Physical x/y alignment
     */
    public function getScrollOffsetToRevealBounds(Rect $bounds, \Dom\Element $container, array $alignment = ['nearest', 'nearest']): ?array
    {
        $style = $this->styles[$container] ?? [];
        if (isset($style['scroll-padding']) || isset($style['scroll-padding-top']) || isset($style['scroll-padding-right']) || isset($style['scroll-padding-bottom']) || isset($style['scroll-padding-left'])) {
            foreach ($this->paintSteps() as $step) {
                if ('background' === $step['type'] && $step['fragment']->node === $container && null === $step['fragment']->pseudoElement) {
                    return $this->revealBounds($bounds, $container, $alignment, $step['fragment']->style);
                }
            }
        }

        return $this->revealBounds($bounds, $container, $alignment);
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
        foreach (array_reverse($this->paintSteps()) as $step) {
            if (!\in_array($step['type'], ['background', 'content', 'scrollbar'], true)) {
                continue;
            }
            $fragment = $step['fragment'];
            $point = PaintOrder::point($step, $x, $y);
            if (null === $point || PaintOrder::isHidden($fragment) || 'none' === ($fragment->style['pointer-events'] ?? 'auto') || !self::containsHitPoint($fragment, $step['type'], $point[0], $point[1])) {
                continue;
            }
            if ('background' === $step['type'] && self::isUnpaintedInlineContainer($fragment) && !self::containsInlineTextBox($fragment, $point[0], $point[1])) {
                continue;
            }
            $node = $fragment->node;
            $element = $node instanceof \Dom\Element ? $node : $node?->parentElement;
            if (null === $element || $element->ownerDocument !== $this->document || null !== $this->composedParents && !isset($this->composedParents[$element]) || $this->isInert($element) || null !== $this->modal && !$this->contains($this->modal, $element)) {
                continue;
            }
            if ('scrollbar' === $step['type']) {
                foreach (ScrollbarGeometry::regions($fragment) as $axis => $rect) {
                    if ($rect->contains($point[0], $point[1])) {
                        return ['element' => $element, 'axis' => $axis, 'control' => null];
                    }
                }
            } else {
                if ('scroll-marker' === $fragment->pseudoElement) {
                    for ($owner = $this->parent($element); null !== $owner; $owner = $this->parent($owner)) {
                        if (null !== $this->getScrollGeometry($owner)) {
                            return ['element' => $element, 'axis' => null, 'control' => ['element' => $owner, 'target' => $element, 'action' => 'marker', 'disabled' => false]];
                        }
                    }
                }
                $action = Html\ScrollControls::action($fragment->pseudoElement);
                $control = null === $action ? null : ['element' => $element, 'action' => $action, 'disabled' => !Html\ScrollControls::available($this->getScrollGeometry($element), $action)];

                $mapImage = null;
                if (\in_array($step['type'], ['content', 'background'], true) && 'img' === $element->localName && null === $fragment->pseudoElement) {
                    $content = $step['image-map-box'] ?? $fragment->getContentBox();
                    $mapPoint = isset($step['image-map-matrix']) ? Transform::inversePoint($step['image-map-matrix'], $x, $y) : $point;
                    if (null !== $mapPoint && $content->contains($mapPoint[0], $mapPoint[1]) && null !== $area = Html\ImageMap::at($element, $mapPoint[0] - $content->x, $mapPoint[1] - $content->y, $this->layoutMetrics)) {
                        $mapImage = $element;
                        $element = $area;
                    }
                }
                $hit = ['element' => $element, 'axis' => null, 'control' => $control];
                if ('http://www.w3.org/1999/xhtml' === $element->namespaceURI && Form\ControlState::isTextControl($element, strtolower($element->getAttribute('type') ?? 'text'))) {
                    $hit['text-control'] = true;
                }
                if (null !== $mapImage) {
                    $hit['image-map'] = $mapImage;
                }
                if ('suggestion' === $fragment->pseudoElement && \is_string($fragment->style['-renderer-suggestion-value'] ?? null)) {
                    $hit['suggestion'] = $fragment->style['-renderer-suggestion-value'];
                }

                return $hit;
            }
        }

        return null;
    }

    private function parent(\Dom\Element $element): ?\Dom\Element
    {
        if (null === $this->composedParents) {
            return $element->parentElement;
        }
        $parent = $this->composedParents[$element] ?? null;

        return $parent instanceof \Dom\Element ? $parent : null;
    }

    private function contains(\Dom\Element $ancestor, \Dom\Element $element): bool
    {
        for ($depth = 0; null !== $element && $depth <= 512; ++$depth, $element = $this->parent($element)) {
            if ($element === $ancestor) {
                return true;
            }
        }

        return false;
    }

    private function isInert(\Dom\Element $element): bool
    {
        for ($depth = 0; null !== $element && $depth <= 512; ++$depth, $element = $this->parent($element)) {
            if ($element->hasAttribute('inert')) {
                return true;
            }
            $value = trim($this->getComputedStyle($element)['interactivity'] ?? 'auto', " \t\r\n\f");
            $value = str_replace("\r\n", "\n", $value);
            if (!str_contains($value, "\v") && 'inert' === strtolower(Css\GeneratedContent::unescape($value))) {
                return true;
            }
        }

        return false;
    }

    /** @internal Tests the clipping of embedded painting, including overflow outside its flow bounds. */
    public function isContentPointVisible(\Dom\Element $element, float $x, float $y): bool
    {
        if (!is_finite($x) || !is_finite($y) || $element->ownerDocument !== $this->document || $this->isInert($element)) {
            return false;
        }
        foreach ($this->paintSteps() as $step) {
            $fragment = $step['fragment'];
            if ('content' !== $step['type'] || $fragment->node !== $element || null === $fragment->content || PaintOrder::isHidden($fragment) || 'none' === ($fragment->style['pointer-events'] ?? 'auto')) {
                continue;
            }
            if (null !== $point = PaintOrder::point($step, $x, $y)) {
                if (!$fragment->content->clipToBounds || $fragment->getContentBox()->contains($point[0], $point[1])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @internal Maps viewport coordinates into an embedded document's content viewport. */
    public function getContentPoint(\Dom\Element $element, float $x, float $y, bool $captured = false): ?array
    {
        foreach (array_reverse($this->paintSteps()) as $step) {
            $fragment = $step['fragment'];
            if ($fragment->node !== $element || null !== $fragment->pseudoElement) {
                continue;
            }
            $point = $captured ? Transform::inversePoint($step['matrix'], $x, $y) : PaintOrder::point($step, $x, $y);
            $content = $fragment->getContentBox();
            if (null !== $point && ($captured || $content->contains($point[0], $point[1]))) {
                return [$point[0] - $content->x, $point[1] - $content->y];
            }
        }

        return null;
    }

    public function getTextPosition(\Dom\Element $element, float $x, float $y, bool $captured = false): ?int
    {
        if (!is_finite($x) || !is_finite($y)) {
            return null;
        }
        $best = $rank = null;
        foreach ($this->paintSteps() as $index => $step) {
            $fragment = $step['fragment'];
            if ('content' !== $step['type'] || null !== $fragment->pseudoElement || null === $fragment->run || null === $fragment->text || PaintOrder::isHidden($fragment) || 'none' === ($fragment->style['pointer-events'] ?? 'auto')) {
                continue;
            }
            $owner = $fragment->node instanceof \Dom\Element ? $fragment->node : $fragment->node?->parentElement;
            if ($owner !== $element || null === $point = ($captured ? Transform::inversePoint($step['matrix'], $x, $y) : PaintOrder::point($step, $x, $y))) {
                continue;
            }
            $bounds = $fragment->bounds;
            $dx = max($bounds->x - $point[0], $point[0] - $bounds->x - $bounds->width, 0.0);
            $dy = max($bounds->y - $point[1], $point[1] - $bounds->y - $bounds->height, 0.0);
            $current = [$dy, $dx, -$index];
            if (null === $rank || $current < $rank) {
                $rank = $current;
                $best = [$fragment, $point[0] - $bounds->x];
            }
        }
        if (null === $best) {
            return null;
        }
        [$fragment, $x] = $best;
        preg_match_all('/\X/u', $fragment->text, $matches);
        $graphemes = $matches[0];
        $count = \count($graphemes);
        $style = $fragment->style;
        $font = new FontStyle($style['font-family'] ?? 'sans-serif', (float) ($style['font-size'] ?? 16), $fragment->bounds->height, (float) ($style['font-weight'] ?? 400), $style['direction'] ?? 'ltr', $style['font-style'] ?? 'normal', (float) ($style['letter-spacing'] ?? 0), (float) ($style['word-spacing'] ?? 0), $style['font-variant-caps'] ?? 'normal', $style['font-variant-numeric'] ?? 'normal', $style['font-variant-position'] ?? 'normal');
        $positions = $fragment->run->caretPositions ?? $this->textMeasurer->measure($fragment->text, $font)->caretPositions;
        if (null !== $positions && \count($positions) === $count + 1) {
            $offset = 0;
            $distance = \INF;
            foreach ($positions as $index => $position) {
                if (($current = abs($position - $x)) <= $distance) {
                    $distance = $current;
                    $offset = $index;
                }
            }

            return $fragment->run->toSource($offset);
        }
        $prefixes = [0 => 0.0, $count => $fragment->bounds->width];
        $width = function (int $offset) use (&$prefixes, $graphemes, $font): float {
            return $prefixes[$offset] ??= $this->textMeasurer->measure(implode('', \array_slice($graphemes, 0, $offset)), $font)->width;
        };
        $low = 0;
        $high = $count;
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            $width($middle) < $x ? $low = $middle + 1 : $high = $middle;
        }
        $before = max(0, $low - 1);
        $offset = $x - $width($before) < $width($low) - $x ? $before : $low;

        return $fragment->run->toSource($offset);
    }

    private static function nearestEdge(float $start, float $end, float $portStart, float $portEnd): float
    {
        if ($start < $portStart && $end > $portEnd || $start >= $portStart && $end <= $portEnd) {
            return 0.0;
        }
        $larger = $end - $start > $portEnd - $portStart;
        if ($start < $portStart) {
            return $larger ? $end - $portEnd : $start - $portStart;
        }

        return $larger ? $start - $portStart : $end - $portEnd;
    }

    private function paintSteps(): array
    {
        return $this->paintOrder ??= PaintOrder::build($this->layout);
    }

    private function revealBounds(Rect $bounds, \Dom\Element $container, array $alignment, array $portStyle = [], array $targetStyle = []): ?array
    {
        if (null === $geometry = $this->getScrollGeometry($container)) {
            return null;
        }
        $x = $bounds->x;
        $y = $bounds->y;
        $right = $x + $bounds->width;
        $bottom = $y + $bounds->height;
        $port = $geometry->port;
        $portLeft = $port->x;
        $portTop = $port->y;
        $portRight = $portLeft + $port->width;
        $portBottom = $portTop + $port->height;
        if (isset($portStyle['-renderer-scroll-padding-top']) || isset($portStyle['-renderer-scroll-padding-right']) || isset($portStyle['-renderer-scroll-padding-bottom']) || isset($portStyle['-renderer-scroll-padding-left'])) {
            $portLeft += (float) ($portStyle['-renderer-scroll-padding-left'] ?? 0);
            $portTop += (float) ($portStyle['-renderer-scroll-padding-top'] ?? 0);
            $portRight = max($portLeft, $portRight - (float) ($portStyle['-renderer-scroll-padding-right'] ?? 0));
            $portBottom = max($portTop, $portBottom - (float) ($portStyle['-renderer-scroll-padding-bottom'] ?? 0));
        }
        if (isset($targetStyle['-renderer-scroll-margin-top']) || isset($targetStyle['-renderer-scroll-margin-right']) || isset($targetStyle['-renderer-scroll-margin-bottom']) || isset($targetStyle['-renderer-scroll-margin-left'])) {
            $x -= (float) ($targetStyle['-renderer-scroll-margin-left'] ?? 0);
            $y -= (float) ($targetStyle['-renderer-scroll-margin-top'] ?? 0);
            $right = max($x, $right + (float) ($targetStyle['-renderer-scroll-margin-right'] ?? 0));
            $bottom = max($y, $bottom + (float) ($targetStyle['-renderer-scroll-margin-bottom'] ?? 0));
        }
        if (2 !== \count($alignment) || !\in_array($alignment[0] ?? null, ['nearest', 'start', 'center'], true) || !\in_array($alignment[1] ?? null, ['nearest', 'start', 'center'], true)) {
            throw new InvalidArgumentException('Scroll alignment must specify nearest, start or center for both physical axes.');
        }
        $dx = match ($alignment[0]) {
            'start' => $x - $portLeft,
            'center' => ($x + $right - $portLeft - $portRight) / 2,
            default => self::nearestEdge($x, $right, $portLeft, $portRight),
        };
        $dy = match ($alignment[1]) {
            'start' => $y - $portTop,
            'center' => ($y + $bottom - $portTop - $portBottom) / 2,
            default => self::nearestEdge($y, $bottom, $portTop, $portBottom),
        };

        $offset = [$geometry->offsetX + $dx, $geometry->offsetY + $dy];
        foreach ($alignment as $axis => $align) {
            if ('center' === $align && null !== $this->layoutMetrics) {
                $offset[$axis] = $this->layoutMetrics->constrainLength($offset[$axis], 'scroll-center-offset', 1 === $axis);
            }
        }

        return [max(0.0, min($geometry->maxX, $offset[0])), max(0.0, min($geometry->maxY, $offset[1]))];
    }

    private function transformBounds(Rect $bounds, array $matrix, ?array $inverse = null): ?Rect
    {
        $points = [];
        foreach ([[$bounds->x, $bounds->y], [$bounds->x + $bounds->width, $bounds->y], [$bounds->x, $bounds->y + $bounds->height], [$bounds->x + $bounds->width, $bounds->y + $bounds->height]] as [$x, $y]) {
            $point = [$matrix[0] * $x + $matrix[2] * $y + $matrix[4], $matrix[1] * $x + $matrix[3] * $y + $matrix[5]];
            if (null !== $inverse && null === $point = Transform::inversePoint($inverse, $point[0], $point[1])) {
                return null;
            }
            $points[] = $point;
        }
        $x = min(array_column($points, 0));
        $y = min(array_column($points, 1));

        return new Rect($x, $y, max(array_column($points, 0)) - $x, max(array_column($points, 1)) - $y);
    }

    private static function containsHitPoint(Fragment $fragment, string $step, float $x, float $y): bool
    {
        $bounds = $fragment->bounds;
        if ('content' !== $step || null === $fragment->text || !isset($fragment->style['-renderer-text-hit-top'], $fragment->style['-renderer-text-hit-height'])) {
            return $bounds->contains($x, $y);
        }
        $top = $bounds->y + (float) $fragment->style['-renderer-text-hit-top'];

        return $x >= $bounds->x && $x < $bounds->x + $bounds->width && $y >= $top && $y < $top + (float) $fragment->style['-renderer-text-hit-height'];
    }

    private static function isUnpaintedInlineContainer(Fragment $fragment): bool
    {
        if (null !== $fragment->image || null !== $fragment->content || null === $fragment->text && (!$fragment->children || '1' !== ($fragment->style['-renderer-inline-decoration'] ?? null))) {
            return false;
        }
        $style = $fragment->style;
        if ('none' !== ($style['background-image'] ?? 'none')) {
            return false;
        }
        $color = Css\ColorValue::parse($style['background-color'] ?? 'transparent');
        if (!\is_array($color) || $color[1] > 0.0) {
            return false;
        }
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            if (0.0 !== (float) ($style['padding-'.$side] ?? 0) || 0.0 !== (float) ($style['border-'.$side.'-width'] ?? 0)) {
                return false;
            }
        }

        return true;
    }

    private static function containsInlineTextBox(Fragment $fragment, float $x, float $y): bool
    {
        if (!$fragment->children) {
            $bounds = $fragment->bounds;
            $height = (float) ($fragment->style['-renderer-text-hit-box-height'] ?? $bounds->height);

            return null !== $fragment->text && $x >= $bounds->x && $x < $bounds->x + $bounds->width && $y >= $bounds->y && $y < $bounds->y + $height;
        }
        foreach ($fragment->children as $child) {
            if (self::containsInlineTextBox($child, $x, $y)) {
                return true;
            }
        }

        return false;
    }
}
