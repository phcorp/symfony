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

/**
 * @internal
 */
final class InlineAlignment
{
    public static function offset(float $room, float $content, string $alignment, string $direction = 'ltr'): float
    {
        $space = $room - $content;
        if ($space < 0) {
            return 'rtl' === $direction ? $space : 0.0;
        }
        $alignment = match ($alignment) {
            'start', 'match-parent' => 'rtl' === $direction ? 'right' : 'left',
            'end' => 'rtl' === $direction ? 'left' : 'right',
            '-webkit-left', '-webkit-center', '-webkit-right' => substr($alignment, 8),
            default => $alignment,
        };

        return match ($alignment) {
            // Truncated to a layout unit, as Chrome halves the free space of a line
            'center' => LayoutUnits::truncatedUnit($space / 2),
            'right' => $space,
            default => 0.0,
        };
    }
}
