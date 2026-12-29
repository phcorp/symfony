<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Render;

use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Layout\ImageShapeMetricsInterface;
use Symfony\Component\HtmlRenderer\Layout\ListMarkerMetricsInterface;
use Symfony\Component\HtmlRenderer\Layout\MarginBoxMetricsInterface;
use Symfony\Component\TuiHtml\Internal\RemainderAllocation;
use Symfony\Component\TuiHtml\Internal\TextSize;

/**
 * @experimental
 */
final class TerminalLayoutMetrics implements MarginBoxMetricsInterface, ImageShapeMetricsInterface, ListMarkerMetricsInterface
{
    public function __construct(private readonly TerminalTextMeasurer $metrics = new TerminalTextMeasurer(), private readonly bool $reserveOutsideMarkers = true)
    {
    }

    public function imageShapeMetrics(float $contentWidth, float $contentHeight, float $shapeMargin, bool $forcedColors): ?array
    {
        if ($forcedColors) {
            return null;
        }
        $columns = (int) max(1.0, min(1000.0, round($contentWidth / $this->metrics->cellWidth)));
        $rows = (int) max(1.0, min(1000.0, round($contentHeight / $this->metrics->cellHeight)));

        return ['size' => [$columns * $this->metrics->cellWidth, $rows * $this->metrics->cellHeight], 'sampling' => [$columns, 2 * $rows], 'padding' => [ceil($shapeMargin / $this->metrics->cellWidth) * $this->metrics->cellWidth, ceil($shapeMargin / $this->metrics->cellHeight) * $this->metrics->cellHeight]];
    }

    public function constrainMarginBox(float $preferredSize, float $usedSize, array $preferredMargins, array $usedMargins, bool $vertical): array
    {
        if ($vertical) {
            return $usedMargins;
        }
        $cell = $this->metrics->cellWidth;
        $size = $preferredSize / $cell;
        $left = $preferredMargins[0] / $cell;
        $right = $preferredMargins[1] / $cell;
        $total = $size + $left + $right;
        $sum = $left + $right;
        if (!is_finite($total) || !is_finite($sum) || $sum <= 0) {
            return $usedMargins;
        }
        $room = max(0.0, round($total) - round($usedSize / $cell));
        $before = min($room, round($usedMargins[0] / $cell), round($room * $left / $sum));
        $after = min(round($usedMargins[1] / $cell), $room - $before);

        return [$before * $cell, $after * $cell];
    }

    public function scrollbarThickness(bool $vertical, bool $thin = false): float
    {
        return $vertical ? $this->metrics->cellWidth : $this->metrics->cellHeight;
    }

    /**
     * A terminal draws the disc, circle and square markers with their symbol characters.
     */
    public function textSymbolMarkers(): bool
    {
        return true;
    }

    public function outsideMarkerGutter(float $naturalGroupWidth): float
    {
        return $this->reserveOutsideMarkers ? max(0.0, $this->constrainLength($naturalGroupWidth, 'padding-inline-start', false)) : 0.0;
    }

    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        return match ($unit) {
            '' => $number * ($vertical ? $this->metrics->cellHeight : $this->metrics->cellWidth),
            'ch', 'ex', 'rch', 'rex' => $number * $this->metrics->cellWidth,
            'lh', 'rlh' => $number * $this->metrics->cellHeight,
            'em', 'rem' => $number * $this->metrics->cellHeight,
            'px', 'pt', 'pc', 'in', 'cm', 'mm', 'q' => $resolved * $this->metrics->cellHeight / 16,
            default => $resolved,
        };
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
        if ('text-hit-top' === $property && null !== $font && null === $this->metrics->getFigletFont($font->family)) {
            return 0.0;
        }
        if ('initial-letter-line-height' === $property) {
            return $this->metrics->cellHeight;
        }
        if (\in_array($property, ['initial-letter-ink-start', 'initial-letter-ink-end'], true)) {
            return $length;
        }
        if ('range-travel-width' === $property) {
            return max(0.0, $length - $this->metrics->cellWidth);
        }
        if ('text-indent-start' === $property) {
            return max(0.0, round($length / $this->metrics->cellWidth) * $this->metrics->cellWidth);
        }
        if ('shape-fit-step' === $property) {
            return $this->metrics->cellHeight;
        }
        if ('shape-exclusion-width' === $property) {
            return ceil(max(0.0, $length) / $this->metrics->cellWidth) * $this->metrics->cellWidth;
        }
        if ('float-margin-box' === $property) {
            // Whole cells the floats of a row fit in: their rounded parts never sum past their containing block
            return max(0.0, floor(round($length / $this->metrics->cellWidth, 6))) * $this->metrics->cellWidth;
        }
        if ('float-exclusion-gap' === $property) {
            return $this->metrics->cellWidth;
        }
        if ('tab-size' === $property) {
            return max(0.0, min(64 * $this->metrics->cellWidth, $this->constrainLength($length, 'length', false, $font)));
        }
        if ('computed-normal-line-height' === $property) {
            return $length / $this->resolveUnit(1, 'px', true, 1);
        }
        if ('computed-font-advance' === $property) {
            return $length / $this->resolveUnit(1, 'px', false, 1);
        }
        if (str_starts_with($property, 'inline-border-') || str_starts_with($property, 'broken-image-border-')) {
            // Like the retained inline renderer: side cells decorate the text line, or the alternative text of a
            // broken image; no extra border rows.
            if ($vertical) {
                return 0.0;
            }
            $property = substr($property, strpos($property, 'border-'));
        }
        if ('line-height' === $property && null !== $font && $this->metrics->textSizing) {
            $length = max($length, $this->metrics->cellHeight * TextSize::scale($font->size));
        }
        if ('view-timeline-viewport' === $property) {
            $cell = $vertical ? $this->metrics->cellHeight : $this->metrics->cellWidth;

            return max($cell, round($length / $cell) * $cell);
        }
        if ('inline-baseline-position' === $property) {
            $cells = $length / $this->metrics->cellHeight;
            $boundary = round($cells);
            if (abs($cells - $boundary) <= 4 * \PHP_FLOAT_EPSILON * max(1.0, abs($cells))) {
                $cells = $boundary;
            }

            return floor($cells) * $this->metrics->cellHeight;
        }
        if ('anchor-center-offset' === $property) {
            $cell = $vertical ? $this->metrics->cellHeight : $this->metrics->cellWidth;

            return (int) ($length / $cell) * $cell;
        }
        if (\in_array($property, ['vertical-align-super', 'vertical-align-sub'], true)) {
            return 0.0;
        }
        // A ruby base or annotation stays whole: the cells of its characters are not spread apart
        if ('ruby-justification' === $property) {
            return 0.0;
        }
        // A terminal has one font: monospace text keeps the default size instead of browsers' smaller one
        if ('monospace-font-size' === $property) {
            return $font->size ?? $length;
        }
        // The cell spacing of a terminal table separates its columns, not its outer columns from its edges
        if ('border-spacing-edge' === $property) {
            return 0.0;
        }
        if ('mask-intrinsic-width' === $property) {
            return $length / 8 * $this->metrics->cellWidth;
        }
        if ('mask-intrinsic-height' === $property) {
            return $length;
        }
        if ('background-intrinsic-width' === $property) {
            return max(1.0, ceil($length / 8)) * $this->metrics->cellWidth;
        }
        if ('background-intrinsic-height' === $property) {
            return max(1.0, round($length / (2 * $this->metrics->cellWidth))) * $this->metrics->cellHeight;
        }
        if (\in_array($property, ['background-size', 'image-object-size', 'mask-size'], true)) {
            $cell = $vertical ? $this->metrics->cellHeight : $this->metrics->cellWidth;

            return $length <= 0 ? 0.0 : max(1.0, min(1000.0, round($length / $cell))) * $cell;
        }
        $cell = $vertical ? $this->metrics->cellHeight : $this->metrics->cellWidth;
        $cells = max(-10000.0, min(10000.0, $length / $cell));
        if (str_starts_with($property, 'border-') && str_ends_with($property, '-width') || 'border-width' === $property || 'outline-width' === $property) {
            return $cells > 0 ? $cell : 0.0;
        }
        if ($vertical && (str_starts_with($property, 'margin') || str_starts_with($property, 'padding') || \in_array($property, ['gap', 'row-gap'], true))) {
            return ($cells < 0 ? -floor(-$cells + 0.25) : floor($cells + 0.25)) * $cell;
        }
        if ('outline-offset' === $property) {
            return max(-100.0, min(100.0, $cells < 0 ? -floor(-$cells + 0.25) : floor($cells + 0.25))) * $cell;
        }
        if ('column-width' === $property) {
            return max(0.0, floor($cells)) * $cell;
        }
        if ('scroll-snap-proximity' === $property) {
            return floor($cells) * $cell;
        }
        if ('percentage-inset' === $property) {
            return (int) $cells * $cell;
        }
        if (\in_array($property, ['letter-spacing', 'word-spacing'], true)) {
            return $length;
        }
        $rounded = round($cells);
        if ('scroll-control-page' === $property || 'keyboard-scroll-step' === $property && !$vertical) {
            return max(1.0, floor($cells)) * $cell;
        }
        if (\in_array($property, ['scrollbar-thumb-offset', 'background-position', 'object-position', 'scroll-snap-position', 'scroll-center-offset'], true)) {
            return $rounded * $cell;
        }

        return (0.0 === $rounded && $cells > 0 ? 1.0 : $rounded) * $cell;
    }

    public function distribute(array $lengths, bool $vertical): array
    {
        $cell = $vertical ? $this->metrics->cellHeight : $this->metrics->cellWidth;
        $cells = RemainderAllocation::round(\array_map(static fn (float $length): float => $length / $cell, $lengths));

        return \array_map(static fn (int $length): float => $length * $cell, $cells);
    }
}
