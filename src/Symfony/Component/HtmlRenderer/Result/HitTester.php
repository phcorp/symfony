<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Result;

use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Form\ControlState;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Html\ComposedTree;
use Symfony\Component\HtmlRenderer\Html\ImageMap;
use Symfony\Component\HtmlRenderer\Html\Namespaces;
use Symfony\Component\HtmlRenderer\Html\ScrollControls;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\Layout\LineMetrics;
use Symfony\Component\HtmlRenderer\Layout\ScrollbarGeometry;
use Symfony\Component\HtmlRenderer\Paint\PaintOrder;
use Symfony\Component\HtmlRenderer\Paint\Transform;
use Symfony\Component\HtmlRenderer\RenderingResult;

/** @internal */
final class HitTester
{
    public function __construct(private readonly \Dom\HTMLDocument $document, private readonly PaintStepIndex $steps, private readonly ComposedTree $tree, private readonly ?\SplObjectStorage $composedParents, private readonly ?\Dom\Element $modal, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly ?Rect $viewport = null)
    {
    }

    public function witness(RenderingResult $result, float $x, float $y): ?array
    {
        // Like elementFromPoint(), nothing is hit past the viewport, whatever overflows it
        if (null !== $this->viewport && !$this->viewport->contains($x, $y)) {
            return null;
        }
        // A subtree left out lies outside a clip that each of its steps has, so no point within the clips reaches it
        foreach (array_reverse($this->steps->painted()) as $step) {
            if (!\in_array($step['type'], ['background', 'content', 'scrollbar'], true)) {
                continue;
            }
            $fragment = $step['fragment'];
            // The scrollbar of the viewport lies in its gutter, outside the root's box, and neither moves nor transforms with it
            $viewportBar = 'scrollbar' === $step['type'] && self::scrollsViewport($fragment, $this->document);
            $point = $viewportBar ? [$x, $y] : PaintOrder::point($step, $x, $y);
            if (null === $point || !$viewportBar && (PaintOrder::isHidden($fragment) || 'none' === ($fragment->style['pointer-events'] ?? 'auto') || !self::containsHitPoint($fragment, $step['type'], $point[0], $point[1]))) {
                continue;
            }
            if ('background' === $step['type'] && self::isUnpaintedInlineContainer($fragment) && !self::containsInlineTextBox($fragment, $point[0], $point[1])) {
                continue;
            }
            if ('background' === $step['type'] && self::scrollsViewport($fragment, $this->document) && !$fragment->scroll->port->contains($x, $y)) {
                // The root scrolls the viewport: the part of its box past the viewport is not visible, as in elementFromPoint();
                // the viewport neither moves nor transforms with the root, so the point is the one in the viewport
                continue;
            }
            $node = $fragment->node;
            $element = $node instanceof \Dom\Element ? $node : $node?->parentElement;
            if (null === $element || $element->ownerDocument !== $this->document || null !== $this->composedParents && !isset($this->composedParents[$element]) || $this->tree->isInert($element, $result) || null !== $this->modal && !$this->tree->contains($this->modal, $element)) {
                continue;
            }
            if ('scrollbar' === $step['type']) {
                foreach (ScrollbarGeometry::regions($fragment) as $axis => $rect) {
                    if ($rect->contains($point[0], $point[1])) {
                        $thumb = 'corner' !== $axis && null !== $fragment->scroll ? ScrollbarGeometry::thumb($rect, $fragment->scroll, 'y' === $axis, $this->layoutMetrics) : null;

                        // Where the press lands on the bar, in its own coordinates, for dragging its thumb or paging
                        return ['element' => $element, 'axis' => $axis, 'control' => null, 'bar' => null === $thumb ? null : ['track' => $rect, 'thumb' => $thumb[0], 'ratio' => $thumb[1], 'point' => $point, 'matrix' => $viewportBar ? null : $step['matrix']]];
                    }
                }
            } else {
                if ('scroll-marker' === $fragment->pseudoElement) {
                    for ($owner = $this->tree->parent($element); null !== $owner; $owner = $this->tree->parent($owner)) {
                        if (null !== $result->getScrollGeometry($owner)) {
                            return ['element' => $element, 'axis' => null, 'control' => ['element' => $owner, 'target' => $element, 'action' => 'marker', 'disabled' => false]];
                        }
                    }
                }
                $action = ScrollControls::action($fragment->pseudoElement);
                $control = null === $action ? null : ['element' => $element, 'action' => $action, 'disabled' => !ScrollControls::available($result->getScrollGeometry($element), $action)];

                $mapImage = null;
                if (\in_array($step['type'], ['content', 'background'], true) && 'img' === $element->localName && null === $fragment->pseudoElement) {
                    $content = $step['image-map-box'] ?? $fragment->getContentBox();
                    $mapPoint = isset($step['image-map-matrix']) ? Transform::inversePoint($step['image-map-matrix'], $x, $y) : $point;
                    if (null !== $mapPoint && $content->contains($mapPoint[0], $mapPoint[1]) && null !== $area = ImageMap::at($element, $mapPoint[0] - $content->x, $mapPoint[1] - $content->y, $this->layoutMetrics)) {
                        $mapImage = $element;
                        $element = $area;
                    }
                }
                $hit = ['element' => $element, 'axis' => null, 'control' => $control];
                if (Namespaces::HTML === $element->namespaceURI && ControlState::isTextControl($element, strtolower($element->getAttribute('type') ?? 'text'))) {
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
        // and like it, any other point of the viewport hits the root element, whatever its box, style, pointer-events or inertness
        $root = $this->document->documentElement;
        if (null === $this->viewport || null === $root || null !== $this->modal) {
            return null;
        }

        return ['element' => $root, 'axis' => null, 'control' => null];
    }

    /** @phpstan-assert-if-true !null $fragment->scroll */
    private static function scrollsViewport(Fragment $fragment, \Dom\Document $document): bool
    {
        return null !== $fragment->scroll && null === $fragment->topLayer && null === $fragment->pseudoElement && $fragment->node === $document->documentElement;
    }

    private static function containsHitPoint(Fragment $fragment, string $step, float $x, float $y): bool
    {
        $bounds = $fragment->bounds;
        if ('background' === $step && null === $fragment->text && isset($fragment->style['-renderer-content-area'])) {
            // Like Chrome, an inline box is hit over its content area, which it paints, not over its line height
            return LineMetrics::contentArea($fragment, $bounds, true)->contains($x, $y);
        }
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
        $color = ColorValue::parse($style['background-color'] ?? 'transparent');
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
            // Like Chrome, over its glyphs, not over the line height
            return null !== $fragment->text && self::containsHitPoint($fragment, 'content', $x, $y);
        }
        foreach ($fragment->children as $child) {
            if (self::containsInlineTextBox($child, $x, $y)) {
                return true;
            }
        }

        return false;
    }
}
