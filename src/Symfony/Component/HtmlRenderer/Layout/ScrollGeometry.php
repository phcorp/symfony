<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Layout;

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Geometry\Rect;

/** @internal */
final class ScrollGeometry
{
    /** Negative when a right-to-left box overflows its start edge: its offsets then go below zero, as `scrollLeft` does */
    public readonly float $minX;
    public readonly float $maxX;
    public readonly float $maxY;
    public readonly float $offsetX;
    public readonly float $offsetY;

    /**
     * @param array<string, list<\Dom\Element>> $snapped     Actual targets at the final snapped offset on each physical axis
     * @param bool                              $rightToLeft Whether the box starts at its right edge, so that overflow past its left edge scrolls
     */
    public function __construct(
        public readonly Rect $port,
        public readonly Rect $content,
        float $offsetX = 0.0,
        float $offsetY = 0.0,
        public readonly bool $horizontal = true,
        public readonly bool $vertical = true,
        public readonly array $reserved = [0.0, 0.0, 0.0, 0.0],
        public readonly bool $horizontalBar = false,
        public readonly bool $verticalBar = false,
        public readonly bool $cycleResolved = false,
        public readonly array $snapped = [],
        public readonly bool $rightToLeft = false,
    ) {
        if (4 !== \count($reserved) || array_any($reserved, static fn (float $value): bool => !is_finite($value) || $value < 0)) {
            throw new InvalidArgumentException('Scrollbar insets must contain four finite non-negative lengths.');
        }
        if (!is_finite($offsetX) || !is_finite($offsetY)) {
            throw new InvalidArgumentException('Scroll offsets must be finite.');
        }
        $this->minX = $horizontal && $rightToLeft ? min(0.0, $content->x - $port->x) : 0.0;
        // Overflow past the start edge is out of reach, as in browsers
        $this->maxX = $horizontal && !$rightToLeft ? max(0.0, $content->x + $content->width - $port->x - $port->width) : 0.0;
        $this->maxY = $vertical ? max(0.0, $content->y + $content->height - $port->y - $port->height) : 0.0;
        $this->offsetX = max($this->minX, min($this->maxX, $offsetX));
        $this->offsetY = max(0.0, min($this->maxY, $offsetY));
    }

    public function moved(float $x, float $y): self
    {
        return new self(
            new Rect($this->port->x + $x, $this->port->y + $y, $this->port->width, $this->port->height),
            new Rect($this->content->x + $x, $this->content->y + $y, $this->content->width, $this->content->height),
            $this->offsetX,
            $this->offsetY,
            $this->horizontal,
            $this->vertical,
            $this->reserved,
            $this->horizontalBar,
            $this->verticalBar,
            $this->cycleResolved,
            $this->snapped,
            $this->rightToLeft,
        );
    }
}
