<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Paint;

use Symfony\Component\HtmlRenderer\Css\ColorValue;

/**
 * Resolves the color strings of the display-list operations, so a device reads them without parsing CSS: a color
 * becomes "#rrggbb", "rgba(r, g, b, a)", or "color(srgb r g b / a)" when it lies outside the sRGB gamut, which keeps
 * its channels as computed styles do. A string the renderer cannot read, a host color name of
 * RenderingContext::$colors, is kept.
 *
 * @internal
 */
final class PaintColors
{
    /** The operation keys that hold colors of other operations, layers or sides */
    private const NESTED = ['layers' => true, 'sides' => true, 'source' => true, 'text-mask' => true];
    private const CACHE_SIZE = 4096;

    /** @var array<string, string> */
    private static array $resolved = [];

    /**
     * @param list<array<string, mixed>> $operations
     *
     * @return list<array<string, mixed>>
     */
    public static function resolve(array $operations, string $scheme): array
    {
        foreach ($operations as $index => $operation) {
            $operations[$index] = self::operation($operation, $scheme);
        }

        return $operations;
    }

    private static function operation(array $operation, string $scheme): array
    {
        foreach ($operation as $key => $value) {
            if (\is_string($value)) {
                // Most colors are already resolved
                if (('color' === $key || str_ends_with($key, '-color')) && (7 !== \strlen($value) || '#' !== $value[0])) {
                    $operation[$key] = self::color($value, $scheme);
                }
            } elseif (!\is_array($value)) {
                continue;
            } elseif (isset(self::NESTED[$key])) {
                if ('sides' === $key || array_is_list($value)) {
                    foreach ($value as $index => $nested) {
                        if (\is_array($nested)) {
                            $operation[$key][$index] = self::operation($nested, $scheme);
                        }
                    }
                } else {
                    $operation[$key] = self::operation($value, $scheme);
                }
            }
        }

        return $operation;
    }

    private static function color(string $value, string $scheme): string
    {
        $key = $scheme."\0".$value;
        if (isset(self::$resolved[$key])) {
            return self::$resolved[$key];
        }
        if (\count(self::$resolved) >= self::CACHE_SIZE) {
            self::$resolved = [];
        }
        $rgba = ColorValue::parse($value, $scheme);

        if (!\is_array($rgba)) {
            return self::$resolved[$key] = $value;
        }
        if (min($rgba[0]) < 0.0 || max($rgba[0]) > 1.0) {
            return self::$resolved[$key] = ColorValue::stringify($rgba);
        }
        [$red, $green, $blue] = \array_map(static fn (float $channel): int => (int) round($channel * 255), $rgba[0]);
        $alpha = max(0.0, min(1.0, $rgba[1]));
        if ($alpha >= 1.0) {
            return self::$resolved[$key] = \sprintf('#%02x%02x%02x', $red, $green, $blue);
        }

        // The alpha keeps its precision, for a device that quantizes it: the shortest decimal that reads back the same
        $number = var_export($alpha, true);
        if (str_contains($number, 'E')) {
            $number = rtrim(rtrim(\sprintf('%.20F', $alpha), '0'), '.') ?: '0';
        }

        return self::$resolved[$key] = \sprintf('rgba(%d, %d, %d, %s)', $red, $green, $blue, '0.0' === $number ? '0' : $number);
    }
}
