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

use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\Tui\Style\Color;

/**
 * Explicit terminal palette aliases; CSS names retain their standard meaning.
 *
 * @experimental
 *
 * @internal
 */
final class TerminalColorPalette
{
    public static function lookupStandardName(string $value, string $scheme): ?array
    {
        $color = ColorValue::parse($value, $scheme);

        return \is_array($color) ? $color : null;
    }

    public static function lookup(string $value, string $scheme): ?array
    {
        if (\is_array($color = ColorValue::parse($value, $scheme))) {
            return $color;
        }
        $palette = self::get();
        if (!isset($palette[$value])) {
            return null;
        }
        $color = ColorValue::parse($palette[$value], $scheme);

        return \is_array($color) ? $color : null;
    }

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
