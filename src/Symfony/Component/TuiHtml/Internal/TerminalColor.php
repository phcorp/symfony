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

use Symfony\Component\HtmlRenderer\Css\ColorSpace;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\MediaContext;

/**
 * Converts shared CSS colors to terminal paint colors; no stylesheet parsing.
 *
 * @experimental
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
        $rgba = ColorValue::parse($value, ColorScheme::Light === $media->colorScheme ? 'light' : 'dark');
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

    /** @param list<float> $srgb */
    public static function fromSrgb(array $srgb): Color
    {
        $srgb = ColorSpace::mapToSrgbGamut($srgb);
        $channel = static fn (float $value): int => (int) round(255 * max(0.0, min(1.0, $value)));

        return Color::rgb($channel($srgb[0]), $channel($srgb[1]), $channel($srgb[2]));
    }

    public static function underlineCode(Color $color): string
    {
        $foreground = $color->toForegroundCode();
        if ("\x1b[39m" === $foreground) {
            return "\x1b[59m";
        }
        if (str_starts_with($foreground, "\x1b[38;")) {
            return "\x1b[58;".substr($foreground, 5);
        }
        $code = (int) substr($foreground, 2, -1);

        return "\x1b[58;5;".($code >= 90 ? $code - 82 : $code - 30).'m';
    }
}
