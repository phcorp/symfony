<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Tui\Ansi\AnsiCodeTracker;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Terminal\ScreenBuffer;

/** @internal */
final class VisualCells
{
    public static function normalize(string $snapshot, int $columns, int $rows, array $foreground = [255, 255, 255], array $background = [0, 0, 0]): array
    {
        $screen = new ScreenBuffer($columns, $rows + 1);
        $screen->write(str_replace('⟨', "\x1b[", $snapshot));
        $result = [];
        $styles = [];
        foreach ($screen->getCells() as $row => $cells) {
            foreach ($cells as $column => $cell) {
                $style = $styles[$cell['style']] ??= self::style($cell['style'], $foreground, $background);
                $character = $cell['char'];
                if (' ' === $character && '' === $style[2]) {
                    // Only foreground on an entirely undecorated blank is invisible.
                    // Preserve backgrounds, attributes (including reverse), and reverse video.
                    $style[0] = null;
                    if ($style[1] === $background) {
                        continue;
                    }
                }
                $result[$row][$column] = [$character, ...$style];
            }
        }

        ksort($result);
        foreach ($result as &$cells) {
            ksort($cells);
        }
        unset($cells);

        return $result;
    }

    private static function style(string $codes, array $foreground, array $background): array
    {
        $tracker = new AnsiCodeTracker();
        $tracker->processText($codes);
        $active = $tracker->getActiveCodes();
        preg_match('/\x1b\[([0-9;:]*)m/', $active, $match);
        $parameters = explode(';', $match[1] ?? '');
        // The colors as the tracker keeps them, the harness self-contained: see TerminalCellSnapshot::sgrState()
        $colors = ['38' => null, '48' => null];
        $inverse = $hidden = false;
        for ($index = 0; $index < count($parameters); ++$index) {
            $parameter = $parameters[$index];
            if (in_array($parameter, ['38', '48', '58'], true)) {
                $length = '2' === ($parameters[$index + 1] ?? '') ? 5 : 3;
                if ('58' !== $parameter) {
                    $colors[$parameter] = implode(';', array_slice($parameters, $index, $length));
                }
                $index += $length - 1;
            } elseif (preg_match('/^(?:3[0-7]|9[0-7])$|^38:/', $parameter)) {
                $colors['38'] = $parameter;
            } elseif (preg_match('/^(?:4[0-7]|10[0-7])$|^48:/', $parameter)) {
                $colors['48'] = $parameter;
            } else {
                $inverse = $inverse || '7' === $parameter;
                $hidden = $hidden || '8' === $parameter;
            }
        }
        $fg = self::color($colors['38'], $foreground, false);
        $bg = self::color($colors['48'], $background, true);
        if ($inverse) {
            [$fg, $bg] = [$bg, $fg];
        }
        if ($hidden) {
            $fg = $bg;
        }
        $attributes = [];
        for ($index = 0; $index < count($parameters); ++$index) {
            $parameter = $parameters[$index];
            if (in_array($parameter, ['38', '48', '58'], true)) {
                $length = '2' === ($parameters[$index + 1] ?? '') ? 5 : 3;
                if ('58' === $parameter) {
                    $attributes[] = 'underline-color:'.implode(',', self::color(implode(';', array_slice($parameters, $index, $length)), $fg, false));
                }
                $index += $length - 1;
            } elseif (!preg_match('/^(?:3[0-7]|4[0-7]|9[0-7]|10[0-7])$/', $parameter) && '' !== $parameter) {
                $attributes[] = $parameter;
            }
        }
        $attributes = implode(';', $attributes);

        return [$fg, $bg, $attributes];
    }

    private static function color(?string $parameters, array $default, bool $background): array
    {
        if (null === $parameters) {
            return $default;
        }
        $parts = array_map('intval', explode(';', $parameters));
        if (count($parts) >= 5 && 2 === $parts[1]) {
            return array_slice($parts, 2, 3);
        }
        if (count($parts) >= 3 && 5 === $parts[1]) {
            return array_values(Color::palette($parts[2])->toRgb());
        }
        $color = $background ? Color::fromSgrBackground($parts[0]) : Color::fromSgrForeground($parts[0]);

        return null === $color ? $default : array_values($color->toRgb());
    }
}
