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
use Symfony\Component\TuiHtml\Internal\TerminalColor;

/**
 * Reduces the colors of rendered lines to what the terminal draws.
 *
 * True colors (SGR 38;2, 48;2 and 58;2, or their colon forms) become the
 * closest of the 256-color palette, or of the 16 basic colors; palette colors
 * become basic colors when the terminal has only those. The underline color
 * is written in the colon form, 58:5:N.
 *
 * @internal
 */
final class ColorDepth
{
    /** @var list<array{int, int, int}>|null The 16 basic colors of the palette, as xterm draws them */
    private static ?array $basic = null;
    /** @var list<int>|null The levels of a channel of the 6x6x6 cube of the palette */
    private static ?array $cube = null;
    /** @var array<string, string> Reduced sequences by sequence, they repeat a lot */
    private array $sequences = [];

    public function __construct(public readonly int $colors)
    {
    }

    public function reduce(string $line): string
    {
        if (!str_contains($line, "\x1b[")) {
            return $line;
        }
        // Images bring many colors: the cache does not grow without bound
        if (\count($this->sequences) > 20000) {
            $this->sequences = [];
        }

        return preg_replace_callback('/\e\[([0-9;:]*)m/', fn (array $m) => $this->sequences[$m[0]] ??= $this->reduceSequence($m[1]), $line) ?? $line;
    }

    private function reduceSequence(string $parameters): string
    {
        $parts = explode(';', $parameters);
        $out = [];
        for ($i = 0, $count = \count($parts); $i < $count; ++$i) {
            $code = $parts[$i];
            $rgb = $index = null;
            if (str_contains($code, ':')) {
                // The colon form keeps a color in one parameter: 38:5:N, 38:2::R:G:B or 38:2:R:G:B
                $color = TerminalColor::colonColor($code);
                if (null === $color) {
                    $out[] = $code;
                    continue;
                }
                $code = (string) $color[0];
                if (2 === $color[1]) {
                    $rgb = [$color[2], $color[3], $color[4]];
                } else {
                    $index = $color[2];
                }
            } elseif (!\in_array($code, ['38', '48', '58'], true) || !isset($parts[$i + 1])) {
                $out[] = $code;
                continue;
            } elseif ('2' === $parts[$i + 1] && isset($parts[$i + 4])) {
                $rgb = [(int) $parts[$i + 2], (int) $parts[$i + 3], (int) $parts[$i + 4]];
                $i += 4;
            } elseif ('5' === $parts[$i + 1] && isset($parts[$i + 2])) {
                $index = (int) $parts[$i + 2];
                $i += 2;
            } else {
                $out[] = $code;
                continue;
            }
            if (null !== $index) {
                if ($this->colors >= 256 || $index < min(16, $this->colors)) {
                    $out[] = self::paletteCode($code, $index);
                    continue;
                }
                $rgb = self::paletteRgb($index);
            }
            if ($this->colors >= 256) {
                $out[] = self::paletteCode($code, self::nearest256($rgb));
            } else {
                $basic = self::nearestBasic($rgb, $this->colors >= 16 ? 16 : 8);
                // The underline color has no basic form: its palette index
                $out[] = match ($code) {
                    '38' => (string) ($basic < 8 ? 30 + $basic : 82 + $basic),
                    '48' => (string) ($basic < 8 ? 40 + $basic : 92 + $basic),
                    default => self::paletteCode($code, $basic),
                };
            }
        }

        return "\x1b[".implode(';', $out).'m';
    }

    /**
     * A palette color, the underline one in the colon form, which a terminal that does not know SGR 58 skips whole,
     * while it reads 58;5;N as other parameters, 5 for blink.
     */
    private static function paletteCode(string $code, int $index): string
    {
        return '58' === $code ? '58:5:'.$index : $code.';5;'.$index;
    }

    /**
     * @param array{int, int, int} $rgb
     */
    private static function nearest256(array $rgb): int
    {
        $levels = self::cube();
        $level = static function (int $value) use ($levels): int {
            for ($i = 0; $i < 5 && $value > $levels[$i] + $levels[$i + 1] >> 1; ++$i) {
            }

            return $i;
        };
        [$r, $g, $b] = \array_map($level, $rgb);
        $cube = [$levels[$r], $levels[$g], $levels[$b]];
        $gray = max(0, min(23, (int) round((array_sum($rgb) / 3 - 8) / 10)));
        $grayValue = 8 + 10 * $gray;

        return self::distance($rgb, $cube) <= self::distance($rgb, [$grayValue, $grayValue, $grayValue]) ? 16 + 36 * $r + 6 * $g + $b : 232 + $gray;
    }

    /**
     * @param array{int, int, int} $rgb
     */
    private static function nearestBasic(array $rgb, int $count): int
    {
        $best = 0;
        $bestDistance = \PHP_INT_MAX;
        $basic = self::$basic ??= \array_map(self::paletteRgb(...), range(0, 15));
        for ($i = 0; $i < $count; ++$i) {
            if (($distance = self::distance($rgb, $basic[$i])) < $bestDistance) {
                $best = $i;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    /**
     * @return array{int, int, int}
     */
    private static function paletteRgb(int $index): array
    {
        $rgb = Color::palette(max(0, min(255, $index)))->toRgb();

        return [$rgb['r'], $rgb['g'], $rgb['b']];
    }

    /**
     * @return list<int>
     */
    private static function cube(): array
    {
        return self::$cube ??= \array_map(static fn (int $level): int => Color::palette(16 + $level)->toRgb()['b'], range(0, 5));
    }

    /**
     * Distance between two colors, weighted like the eye (redmean).
     *
     * @param array{int, int, int} $a
     * @param array{int, int, int} $b
     */
    private static function distance(array $a, array $b): int
    {
        $mean = $a[0] + $b[0] >> 1;
        [$dr, $dg, $db] = [$a[0] - $b[0], $a[1] - $b[1], $a[2] - $b[2]];

        return ((512 + $mean) * $dr * $dr >> 8) + 4 * $dg * $dg + ((767 - $mean) * $db * $db >> 8);
    }
}
