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

use Symfony\Component\Tui\Style\Color;

/**
 * Explicit terminal palette aliases; CSS names retain their standard meaning.
 *
 * @internal
 */
final class TerminalColorPalette
{
    public static function get(): array
    {
        static $colors;
        if (null !== $colors) {
            return $colors;
        }
        $colors = [];
        foreach (range(0, 255) as $index) {
            $colors[(string) $index] = Color::palette($index)->toHex();
        }
        $colors['default'] = Color::named('default')->toHex();
        foreach (['black', 'red', 'green', 'yellow', 'blue', 'magenta', 'cyan', 'white'] as $name) {
            $color = Color::named('bright_'.$name)->toHex();
            $colors['bright-'.$name] = $color;
            $colors['bright_'.$name] = $color;
        }

        return $colors;
    }
}
