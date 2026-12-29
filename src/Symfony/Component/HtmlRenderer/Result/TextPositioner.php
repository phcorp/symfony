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

use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Html\ComposedTree;
use Symfony\Component\HtmlRenderer\Paint\PaintOrder;
use Symfony\Component\HtmlRenderer\Paint\Transform;
use Symfony\Component\HtmlRenderer\RenderingResult;

/** @internal */
final class TextPositioner
{
    public function __construct(private readonly \Dom\HTMLDocument $document, private readonly PaintStepIndex $steps, private readonly ComposedTree $tree, private readonly TextMeasurerInterface $textMeasurer)
    {
    }

    public function isContentPointVisible(RenderingResult $result, \Dom\Element $element, float $x, float $y): bool
    {
        if (!is_finite($x) || !is_finite($y) || $element->ownerDocument !== $this->document || $this->tree->isInert($element, $result)) {
            return false;
        }
        foreach ($this->steps->keeping([$element]) as $step) {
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

    public function contentPoint(\Dom\Element $element, float $x, float $y, bool $captured): ?array
    {
        foreach (array_reverse($this->steps->keeping([$element])) as $step) {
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

    public function textPosition(\Dom\Element $element, float $x, float $y, bool $captured): ?int
    {
        if (!is_finite($x) || !is_finite($y)) {
            return null;
        }
        $best = $rank = null;
        // The text of an element without boxes of its own is in boxes of its parent
        foreach ($this->steps->keeping([$element, ...$element->childNodes]) as $index => $step) {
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
        $font = FontStyle::fromStyle($style, $fragment->bounds->height);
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
}
