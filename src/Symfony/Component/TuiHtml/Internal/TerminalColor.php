<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Internal;

use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\MediaContext;

/**
 * Converts the colors of the display list, which HtmlRenderer resolves, to terminal colors; no CSS parsing.
 *
 * @internal
 */
final class TerminalColor
{
    public static function color(string $value, MediaContext $media, ?Color $backdrop = null): Color|false|null
    {
        return self::over(self::source($value, $media), $media, $backdrop);
    }

    /** @return array{Color, float}|false|null */
    public static function source(string $value, MediaContext $media): array|false|null
    {
        if ('default' === strtolower(trim($value))) {
            return [Color::named('default'), 1.0];
        }
        $rgba = self::rgba($value);
        if (!\is_array($rgba)) {
            return $rgba;
        }
        if ($rgba[1] <= 0) {
            return null;
        }

        return [self::fromSrgb($rgba[0]), $rgba[1]];
    }

    /** @param array{Color, float}|false|null $source */
    public static function over(array|false|null $source, MediaContext $media, ?Color $backdrop = null): Color|false|null
    {
        if (!\is_array($source)) {
            return $source;
        }
        if ($source[1] >= 1) {
            return $source[0];
        }
        $backdrop ??= Color::hex(ColorScheme::Light === $media->colorScheme ? '#ffffff' : '#000000');

        return $backdrop->mix($source[0], (int) round($source[1] * 100));
    }

    /**
     * Reads a resolved color: "#rrggbb", "rgba(r, g, b, a)" or "color(srgb r g b / a)" as display-list operations and
     * computed styles hold them, or "transparent". False for any other value, like a host color name.
     *
     * @return array{array{float, float, float}, float}|false
     */
    public static function rgba(string $value): array|false
    {
        if (7 === \strlen($value) && '#' === $value[0] && ctype_xdigit($hex = substr($value, 1))) {
            return [[hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255], 1.0];
        }
        if (preg_match('/^rgba\((\d+), (\d+), (\d+), (\d*\.?\d+)\)$/D', $value, $m)) {
            return [[(int) $m[1] / 255, (int) $m[2] / 255, (int) $m[3] / 255], (float) $m[4]];
        }
        if (preg_match('/^color\(srgb (\S+) (\S+) (\S+)(?: \/ (\S+))?\)$/D', $value, $m) && is_numeric($m[1]) && is_numeric($m[2]) && is_numeric($m[3]) && (!isset($m[4]) || is_numeric($m[4]))) {
            return [[(float) $m[1], (float) $m[2], (float) $m[3]], (float) ($m[4] ?? 1.0)];
        }

        return 'transparent' === strtolower($value) ? [[0.0, 0.0, 0.0], 0.0] : false;
    }

    /** @param list<float> $srgb sRGB channels, mapped into the gamut */
    public static function fromSrgb(array $srgb): Color
    {
        $srgb = DisplayList::mapToSrgbGamut($srgb);
        $channel = static fn (float $value): int => (int) round(255 * max(0.0, min(1.0, $value)));

        return Color::rgb($channel($srgb[0]), $channel($srgb[1]), $channel($srgb[2]));
    }

    /**
     * The color an SGR parameter given with colons stands for, as with semicolons, like terminals read it: 38:5:N and
     * 38:2:[ID:]R:G:B (48 and 58 too), an empty sub-parameter 0, what follows the channels not read.
     *
     * @return array{int, 2, int, int, int}|array{int, 5, int}|null Like [38, 2, R, G, B] or [38, 5, N], null for a parameter that is not a color
     */
    public static function colonColor(string $parameter): ?array
    {
        $sub = \array_map('intval', explode(':', $parameter));
        $code = $sub[0];
        $count = \count($sub);
        if (38 !== $code && 48 !== $code && 58 !== $code || $count < 3) {
            return null;
        }
        if (5 === $sub[1]) {
            return [$code, 5, $sub[2]];
        }
        if (2 !== $sub[1] || $count < 5) {
            return null;
        }
        // 38:2:R:G:B, else 38:2:ID:R:G:B, followed by what terminals ignore
        $from = $count >= 6 ? 3 : 2;

        return [$code, 2, $sub[$from], $sub[$from + 1], $sub[$from + 2]];
    }

    public static function underlineCode(Color $color): string
    {
        $foreground = $color->toForegroundCode();
        if ("\x1b[39m" === $foreground) {
            return "\x1b[59m";
        }
        // The colon form, which a terminal that does not know SGR 58 skips whole, while it reads 58;2;R;G;B as
        // other parameters, 2 for dim
        if (str_starts_with($foreground, "\x1b[38;2;")) {
            return "\x1b[58:2::".strtr(substr($foreground, 7), ';', ':');
        }
        if (str_starts_with($foreground, "\x1b[38;5;")) {
            return "\x1b[58:5:".substr($foreground, 7);
        }
        $code = (int) substr($foreground, 2, -1);

        return "\x1b[58:5:".($code >= 90 ? $code - 82 : $code - 30).'m';
    }
}
