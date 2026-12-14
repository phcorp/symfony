<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Html;

use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;

/**
 * Lays out in pixels, with borders that are whole pixels of the screen, and scroll bars.
 *
 * @internal
 */
final class HostLayoutMetrics implements LayoutMetricsInterface
{
    private const SCROLLBAR = 12.0;
    private const THIN_SCROLLBAR = 8.0;

    public function __construct(
        private readonly float $scale = 1.0,
    ) {
    }

    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        return $resolved;
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
        if ($length > 0 && str_ends_with($property, '-width') && str_contains($property, 'border-')) {
            return max(1.0, floor($length * $this->scale)) / $this->scale;
        }

        // Chrome raises by a third of the font size and lowers by a fifth, plus one pixel: HtmlRenderer by a half and a quarter
        return match ($property) {
            'vertical-align-super' => $length * 2 / 3 + 1,
            'vertical-align-sub' => $length * 4 / 5 - 1,
            default => $length,
        };
    }

    public function outsideMarkerGutter(float $naturalGroupWidth): float
    {
        return 0.0;
    }

    public function scrollbarThickness(bool $vertical, bool $thin = false): float
    {
        return $thin ? self::THIN_SCROLLBAR : self::SCROLLBAR;
    }

    public function distribute(array $lengths, bool $vertical): array
    {
        return $lengths;
    }
}
