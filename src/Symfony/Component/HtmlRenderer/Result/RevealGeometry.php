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

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\Layout\PaintGeometry;
use Symfony\Component\HtmlRenderer\Paint\Transform;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\Text\CaretGeometry;

/** @internal */
final class RevealGeometry
{
    public function __construct(private readonly PaintStepIndex $steps, private readonly TextMeasurerInterface $textMeasurer, private readonly ?LayoutMetricsInterface $layoutMetrics)
    {
    }

    public function offsetToReveal(RenderingResult $result, \Dom\Element $element, \Dom\Element $container, bool $caret, array $alignment, ?Rect $contentBounds): ?array
    {
        $geometry = $result->getScrollGeometry($container);
        if (null === $geometry) {
            return null;
        }
        $matrix = null;
        $portStyle = [];
        $targets = [];
        $boxes = [];
        foreach ($this->steps->keeping([$element, $container]) as $step) {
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
            $bounds = self::contentBounds($step['fragment'], $contentBounds);
        }
        $bounds = self::transformBounds($bounds, $step['matrix'], $matrix);

        return null === $bounds ? null : $this->revealBounds($result, $bounds, $container, $alignment, $portStyle, $step['fragment']->style);
    }

    public function viewportBounds(\Dom\Element $element, ?Rect $contentBounds, bool $caret): ?Rect
    {
        $caretBounds = null;
        foreach ($this->steps->keeping([$element]) as $step) {
            $fragment = $step['fragment'];
            if ((null === $contentBounds && !$caret ? 'background' : 'content') !== $step['type'] || $fragment->node !== $element || null !== $fragment->pseudoElement) {
                continue;
            }
            $bounds = $caret ? CaretGeometry::bounds($fragment, $this->textMeasurer, $this->layoutMetrics) : $fragment->bounds;
            if (null === $bounds) {
                continue;
            }
            if (null !== $contentBounds) {
                $bounds = self::contentBounds($fragment, $contentBounds);
            }

            $bounds = PaintGeometry::transformedBounds($bounds, $step['matrix']);
            if (!$caret) {
                return $bounds;
            }
            $caretBounds = $bounds;
        }

        return $caretBounds;
    }

    /**
     * @param array{"nearest"|"start"|"center", "nearest"|"start"|"center"} $alignment
     */
    public function offsetToRevealBounds(RenderingResult $result, Rect $bounds, \Dom\Element $container, array $alignment, ?string $pseudoElement = null): ?array
    {
        // A pseudo-element port, such as a picker, has its own style
        if (null !== $pseudoElement) {
            return $this->revealBounds($result, $bounds, $container, $alignment, $result->getScrollPortStyle($container, $pseudoElement), [], $pseudoElement);
        }
        $style = $result->getComputedStyle($container);
        if (isset($style['scroll-padding']) || isset($style['scroll-padding-top']) || isset($style['scroll-padding-right']) || isset($style['scroll-padding-bottom']) || isset($style['scroll-padding-left'])) {
            foreach ($this->steps->keeping([$container]) as $step) {
                if ('background' === $step['type'] && $step['fragment']->node === $container && null === $step['fragment']->pseudoElement) {
                    return $this->revealBounds($result, $bounds, $container, $alignment, $step['fragment']->style);
                }
            }
        }

        return $this->revealBounds($result, $bounds, $container, $alignment);
    }

    private function revealBounds(RenderingResult $result, Rect $bounds, \Dom\Element $container, array $alignment, array $portStyle = [], array $targetStyle = [], ?string $pseudoElement = null): ?array
    {
        if (null === $geometry = $result->getScrollGeometry($container, $pseudoElement)) {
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
            // The inline start of a right-to-left box is its right edge
            'start' => $geometry->rightToLeft ? $right - $portRight : $x - $portLeft,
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

        return [max($geometry->minX, min($geometry->maxX, $offset[0])), max(0.0, min($geometry->maxY, $offset[1]))];
    }

    private static function contentBounds(Fragment $fragment, Rect $contentBounds): Rect
    {
        $content = $fragment->getContentBox();

        return new Rect($content->x + $contentBounds->x, $content->y + $contentBounds->y, $contentBounds->width, $contentBounds->height);
    }

    private static function transformBounds(Rect $bounds, array $matrix, array $inverse): ?Rect
    {
        $points = [];
        foreach ([[$bounds->x, $bounds->y], [$bounds->x + $bounds->width, $bounds->y], [$bounds->x, $bounds->y + $bounds->height], [$bounds->x + $bounds->width, $bounds->y + $bounds->height]] as [$x, $y]) {
            $point = [$matrix[0] * $x + $matrix[2] * $y + $matrix[4], $matrix[1] * $x + $matrix[3] * $y + $matrix[5]];
            if (null === $point = Transform::inversePoint($inverse, $point[0], $point[1])) {
                return null;
            }
            $points[] = $point;
        }
        $x = min(array_column($points, 0));
        $y = min(array_column($points, 1));

        return new Rect($x, $y, max(array_column($points, 0)) - $x, max(array_column($points, 1)) - $y);
    }

    /**
     * The scroll that brings the nearest edge of a range into a port, as scrollIntoView() with "nearest".
     */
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
}
