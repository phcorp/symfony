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

use Symfony\Component\Tui\Ansi\AnsiCodeTracker;

/**
 * Reads and writes the SGR state of a cell: its foreground and background, as SGR parameters like 38;2;255;0;0, and
 * its attributes, as a bitmask.
 *
 * @experimental
 *
 * @internal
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

    /**
     * Parse SGR parameters directly from the string (avoids regex, explode, array_map).
     *
     * @param string $line  The full line string
     * @param int    $start Start of parameter chars (after "\x1b[")
     * @param int    $end   Position of the 'm' terminator
     */
    public static function parse(string $line, int $start, int $end, string &$fg, string &$bg, int &$attrs): void
    {
        // Fast path: \x1b[0m or \x1b[m, pure reset
        if ($start === $end || 1 === $end - $start && '0' === $line[$start]) {
            $fg = '';
            $bg = '';
            $attrs = 0;

            return;
        }
        // Parse semicolon-delimited integers directly from the string
        $num = 0;
        $hasNum = false;
        /** @var int[] $codes */
        $codes = [];
        // The sub-parameters after a colon, like the style of 4:3 for a curly underline, see
        // AnsiCodeTracker::colonParameters()
        $sub = null;
        for ($p = $start; $p <= $end; ++$p) {
            $ch = $line[$p] ?? 'm';
            if ($ch >= '0' && $ch <= '9') {
                $num = $num * 10 + \ord($ch) - 48;
                $hasNum = true;
            } elseif (':' === $ch) {
                if (null === $sub) {
                    $sub = [$hasNum ? $num : 0];
                } else {
                    $sub[] = $hasNum ? $num : 0;
                }
                $num = 0;
                $hasNum = false;
            } elseif (';' === $ch || 'm' === $ch) {
                if (null !== $sub) {
                    $sub[] = $hasNum ? $num : 0;
                    // The colors given with colons as with semicolons, a styled underline as an underline, the others
                    // ignored, like the tracker of the codes reads them
                    array_push($codes, ...AnsiCodeTracker::colonParameters($sub));
                    $sub = null;
                } else {
                    $codes[] = $hasNum ? $num : 0;
                }
                $num = 0;
                $hasNum = false;
            }
        }
        $i = 0;
        $count = \count($codes);
        while ($i < $count) {
            $c = $codes[$i];
            if (0 === $c) {
                $fg = '';
                $bg = '';
                $attrs = 0;
            } elseif (4 === $c) {
                // A single underline replaces a double one, like a styled one; a double one after it is drawn instead,
                // like the tracker of the codes keeps them
                $attrs = $attrs & ~self::ATTR_DOUBLE_UNDERLINE | self::ATTR_UNDERLINE;
            } elseif (21 === $c) {
                $attrs |= self::ATTR_DOUBLE_UNDERLINE;
            } elseif ($c >= 1 && $c <= 9) {
                // Attributes
                $attrs |= match ($c) {
                    1 => self::ATTR_BOLD,
                    2 => self::ATTR_DIM,
                    3 => self::ATTR_ITALIC,
                    5 => self::ATTR_BLINK,
                    7 => self::ATTR_REVERSE,
                    8 => self::ATTR_HIDDEN,
                    9 => self::ATTR_STRIKETHROUGH,
                    default => 0,
                };
            } elseif ($c >= 22 && $c <= 29) {
                // Attribute off
                $attrs &= match ($c) {
                    22 => ~(self::ATTR_BOLD | self::ATTR_DIM),
                    23 => ~self::ATTR_ITALIC,
                    24 => ~(self::ATTR_UNDERLINE | self::ATTR_DOUBLE_UNDERLINE),
                    25 => ~self::ATTR_BLINK,
                    27 => ~self::ATTR_REVERSE,
                    28 => ~self::ATTR_HIDDEN,
                    29 => ~self::ATTR_STRIKETHROUGH,
                    default => ~0,
                };
            } elseif (53 === $c) {
                $attrs |= self::ATTR_OVERLINE;
            } elseif (55 === $c) {
                $attrs &= ~self::ATTR_OVERLINE;
            } elseif ($c >= 30 && $c <= 37) {
                $fg = (string) $c;
            } elseif (39 === $c) {
                $fg = '';
            } elseif ($c >= 40 && $c <= 47) {
                $bg = (string) $c;
            } elseif (49 === $c) {
                $bg = '';
            } elseif ($c >= 90 && $c <= 97) {
                $fg = (string) $c;
            } elseif ($c >= 100 && $c <= 107) {
                $bg = (string) $c;
            } elseif (38 === $c && $i + 1 < $count) {
                if (5 === $codes[$i + 1] && $i + 2 < $count) {
                    $fg = '38;5;'.$codes[$i + 2];
                    $i += 2;
                } elseif (2 === $codes[$i + 1] && $i + 4 < $count) {
                    $fg = '38;2;'.$codes[$i + 2].';'.$codes[$i + 3].';'.$codes[$i + 4];
                    $i += 4;
                }
            } elseif (58 === $c && $i + 1 < $count) {
                // The color of the underline, not kept: its parameters skipped
                $i += 5 === $codes[$i + 1] ? 2 : (2 === $codes[$i + 1] ? 4 : 0);
            } elseif (48 === $c && $i + 1 < $count) {
                if (5 === $codes[$i + 1] && $i + 2 < $count) {
                    $bg = '48;5;'.$codes[$i + 2];
                    $i += 2;
                } elseif (2 === $codes[$i + 1] && $i + 4 < $count) {
                    $bg = '48;2;'.$codes[$i + 2].';'.$codes[$i + 3].';'.$codes[$i + 4];
                    $i += 4;
                }
            }
            ++$i;
        }
    }
}
