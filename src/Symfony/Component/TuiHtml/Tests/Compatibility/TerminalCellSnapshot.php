<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Compatibility;

use Symfony\Component\Tui\Ansi\AnsiCodeTracker;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Terminal\ScreenBuffer;

/** A visual comparison under an explicit terminal palette/default-color assumption. */
final class TerminalCellSnapshot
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
                if (' ' === $character) {
                    // Foreground on an undecorated blank cell has no visible effect.
                    if (!preg_match('/(?:^|;)(?:4(?::\d+)?|9|21|53)(?:;|$)/', $style[2])) {
                        $style[0] = null;
                        $style[2] = '';
                    }
                    if (null === $style[0] && $style[1] === $background) {
                        continue;
                    }
                }
                $result[$row][$column] = [$character, ...$style];
            }
        }

        return $result;
    }

    /**
     * The colors and attributes that still count after SGR codes, as AnsiCodeTracker keeps them: the foreground,
     * background and underline colors as their parameters, and the other parameters in order.
     *
     * @return array{fg: ?string, bg: ?string, inverse: bool, hidden: bool, attributes: list<string>, underline-color: ?string}
     */
    public static function sgrState(string $codes): array
    {
        $tracker = new AnsiCodeTracker();
        $tracker->processText($codes);
        preg_match('/\x1b\[([0-9;:]*)m/', $tracker->getActiveCodes(), $match);
        $parameters = explode(';', $match[1] ?? '');
        $state = ['fg' => null, 'bg' => null, 'inverse' => false, 'hidden' => false, 'attributes' => [], 'underline-color' => null];
        for ($index = 0; $index < \count($parameters); ++$index) {
            $parameter = $parameters[$index];
            if (\in_array($parameter, ['38', '48', '58'], true)) {
                $length = '2' === ($parameters[$index + 1] ?? '') ? 5 : 3;
                $state[['38' => 'fg', '48' => 'bg', '58' => 'underline-color'][$parameter]] = implode(';', \array_slice($parameters, $index, $length));
                $index += $length - 1;
            } elseif (str_starts_with($parameter, '38:') || str_starts_with($parameter, '48:')) {
                // A color of the colon form, read as the default one, and kept as an attribute
                $state['3' === $parameter[0] ? 'fg' : 'bg'] = $parameter;
                $state['attributes'][] = $parameter;
            } elseif (preg_match('/^(?:3[0-7]|9[0-7])$/', $parameter)) {
                $state['fg'] = $parameter;
            } elseif (preg_match('/^(?:4[0-7]|10[0-7])$/', $parameter)) {
                $state['bg'] = $parameter;
            } elseif ('' !== $parameter) {
                $state['inverse'] = $state['inverse'] || '7' === $parameter;
                $state['hidden'] = $state['hidden'] || '8' === $parameter;
                $state['attributes'][] = $parameter;
            }
        }

        return $state;
    }

    private static function style(string $codes, array $foreground, array $background): array
    {
        ['fg' => $fgParameters, 'bg' => $bgParameters, 'inverse' => $inverse, 'hidden' => $hidden, 'attributes' => $attributes, 'underline-color' => $underlineColor] = self::sgrState($codes);
        $attributes = array_values(array_diff($attributes, ['7', '8']));
        $fg = self::color($fgParameters, $foreground, false);
        $bg = self::color($bgParameters, $background, true);
        if ($inverse) {
            [$fg, $bg] = [$bg, $fg];
        }
        if ($hidden) {
            $fg = $bg;
        }
        if (null !== $underlineColor) {
            $attributes[] = 'underline-color:'.implode(',', self::color($underlineColor, $fg, false));
        }
        $attributes = implode(';', $attributes);

        return [$fg, $bg, $attributes];
    }

    private static function color(?string $parameters, array $default, bool $background): array
    {
        if (null === $parameters) {
            return $default;
        }
        $parts = \array_map('intval', explode(';', $parameters));
        if (\count($parts) >= 5 && 2 === $parts[1]) {
            return \array_slice($parts, 2, 3);
        }
        if (\count($parts) >= 3 && 5 === $parts[1]) {
            return array_values(Color::palette($parts[2])->toRgb());
        }
        $color = $background ? Color::fromSgrBackground($parts[0]) : Color::fromSgrForeground($parts[0]);

        return null === $color ? $default : array_values($color->toRgb());
    }
}
