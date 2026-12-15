<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Render;

/**
 * Writes the SGR state of a cell: its foreground and background, as SGR parameters like 38;2;255;0;0, its
 * attributes, as a bitmask of the ATTR_* constants, and its underline style and color, as SGR parameters like 4:3;58;5;1.
 *
 * @experimental
 */
final class SgrCodec
{
    public const ATTR_BOLD = 1;
    public const ATTR_DIM = 2;
    public const ATTR_ITALIC = 4;
    public const ATTR_UNDERLINE = 8;
    public const ATTR_BLINK = 16;
    public const ATTR_REVERSE = 32;
    public const ATTR_STRIKETHROUGH = 64;
    public const ATTR_OVERLINE = 128;
    public const ATTR_DOUBLE_UNDERLINE = 256;
    public const ATTR_HIDDEN = 512;

    /**
     * Build an SGR escape sequence from cell attributes.
     *
     * Always emits a full reset + set to avoid state accumulation issues.
     *
     * @param string $fg        The foreground, like 38;2;255;0;0, or "" for the default one
     * @param string $bg        The background, like 48;5;21, or "" for the default one
     * @param int    $attrs     A bitmask of the ATTR_* constants
     * @param string $underline The style and color of the underline, like 4:3;58;5;1, or "" for a plain one
     */
    public static function build(string $fg, string $bg, int $attrs, string $underline = ''): string
    {
        // Fast path: reset to default (no style)
        if ('' === $fg && '' === $bg && 0 === $attrs && '' === $underline) {
            return "\x1b[0m";
        }
        $sgr = "\x1b[0";
        if ($attrs & self::ATTR_BOLD) {
            $sgr .= ';1';
        }
        if ($attrs & self::ATTR_DIM) {
            $sgr .= ';2';
        }
        if ($attrs & self::ATTR_ITALIC) {
            $sgr .= ';3';
        }
        if ($attrs & self::ATTR_UNDERLINE) {
            $sgr .= ';4';
        }
        if ($attrs & self::ATTR_BLINK) {
            $sgr .= ';5';
        }
        if ($attrs & self::ATTR_REVERSE) {
            $sgr .= ';7';
        }
        if ($attrs & self::ATTR_STRIKETHROUGH) {
            $sgr .= ';9';
        }
        if ($attrs & self::ATTR_HIDDEN) {
            $sgr .= ';8';
        }
        if ($attrs & self::ATTR_DOUBLE_UNDERLINE) {
            $sgr .= ';21';
        }
        if ($attrs & self::ATTR_OVERLINE) {
            $sgr .= ';53';
        }
        if ('' !== $fg) {
            $sgr .= ';'.$fg;
        }
        if ('' !== $bg) {
            $sgr .= ';'.$bg;
        }

        if ('' !== $underline) {
            $sgr .= ';'.$underline;
        }

        return $sgr.'m';
    }
}
