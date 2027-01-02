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
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Exception\InvalidArgumentException;

/**
 * A 2D grid of terminal cells for efficient compositing and rendering.
 *
 * Uses flat parallel arrays (not objects) for memory efficiency.
 * Each cell stores: character (grapheme), display width, foreground color,
 * background color, text attributes (bold, italic, etc.), the style and
 * color of its underline, and the OSC 8 hyperlink it belongs to. Colors and
 * attributes are those read and written by {@see SgrCodec}.
 *
 * ## Usage
 *
 * Create a buffer, write ANSI-styled lines into regions, then serialize
 * back to ANSI strings.
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class CellBuffer
{
    private const PRINTABLE = ' !"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~';

    /** The attributes a space shows: a line across it or its colors swapped; the others draw nothing on a space */
    private const ATTRS_ON_SPACES = SgrCodec::ATTR_UNDERLINE | SgrCodec::ATTR_DOUBLE_UNDERLINE | SgrCodec::ATTR_REVERSE | SgrCodec::ATTR_STRIKETHROUGH | SgrCodec::ATTR_OVERLINE;

    /**
     * Flat arrays indexed by (row * width + col).
     *
     * @var string[] Character/grapheme at each cell
     */
    private array $chars;

    /** @var int[] Display width of each cell (1 for normal, 2 for CJK, 0 for continuation) */
    private array $widths;

    /** @var string[] Foreground color code (e.g., "38;2;255;0;0") or "" for default */
    private array $fg;

    /** @var string[] Background color code (e.g., "48;2;30;30;46") or "" for default */
    private array $bg;

    /** @var int[] Attribute bitmask (bold|dim|italic|underline|blink|reverse|strikethrough) */
    private array $attrs;

    /** @var array<int, string> Style and color of the underline of the cells that have one (e.g., "4:3;58:5:1") */
    private array $underlines = [];

    /** @var array<int, string> OSC 8 hyperlink of the cells in one, its parameters and URI ("params;uri") */
    private array $links = [];

    /* Whether a wide character has been placed, so writes have to repair cell pairs */
    private bool $hasWideChars = false;

    /* Row of the cursor marker, or null if not found */
    private ?int $cursorRow = null;

    /* Column (cell index) of the cursor marker, or null if not found */
    private ?int $cursorCol = null;

    /* The DECSCUSR shape the cursor marker asks for, 0 for the default one */
    private int $cursorShape = 0;

    /* The color the cursor marker asks for, like #ff0000 */
    private ?string $cursorColor = null;

    public function __construct(
        private readonly int $width,
        private readonly int $height,
    ) {
        if ($width < 1 || $height < 1) {
            throw new InvalidArgumentException(\sprintf('CellBuffer dimensions must be at least 1x1, got %dx%d', $width, $height));
        }

        $size = $width * $height;
        $this->chars = array_fill(0, $size, ' ');
        $this->widths = array_fill(0, $size, 1);
        $this->fg = array_fill(0, $size, '');
        $this->bg = array_fill(0, $size, '');
        $this->attrs = array_fill(0, $size, 0);
    }

    public function getWidth(): int
    {
        return $this->width;
    }

    public function getHeight(): int
    {
        return $this->height;
    }

    /**
     * Write ANSI-formatted lines into the buffer at the given position.
     *
     * Lines are parsed: ANSI escape codes are interpreted and stored as
     * cell attributes; visible characters are placed into the grid.
     *
     * @param string[]              $lines       ANSI-formatted lines
     * @param int                   $startRow    Row offset to start writing
     * @param int                   $startCol    Column offset to start writing
     * @param bool                  $transparent When true, cells with no explicit background preserve
     *                                           the existing buffer background (transparency). A space
     *                                           with no background, or a hidden character, draws nothing,
     *                                           whatever its foreground, unless underlined, struck through,
     *                                           overlined or reversed: it leaves the buffer cell unchanged.
     * @param array<int, bool>|null $written     When an array, receives the cells written, by index (row * width + column),
     *                                           each with whether its background was written too
     */
    public function writeAnsiLines(array $lines, int $startRow = 0, int $startCol = 0, bool $transparent = false, ?array &$written = null): void
    {
        $width = $this->width;
        $height = $this->height;
        $startCol = max(0, $startCol);
        $log = null !== $written;

        foreach ($lines as $lineIndex => $line) {
            $row = $startRow + $lineIndex;
            if ($row < 0 || $row >= $height) {
                continue;
            }

            $rowOffset = $row * $width;
            $len = \strlen($line);
            if (!$transparent && !$this->hasWideChars && !preg_match('/[^\x20-\x7E]/', $line)) {
                $clear = $this->underlines || $this->links;
                $end = min($len, $width - $startCol);
                for ($i = 0, $idx = $rowOffset + $startCol; $i < $end; ++$i, ++$idx) {
                    $this->chars[$idx] = $line[$i];
                    $this->widths[$idx] = 1;
                    $this->fg[$idx] = '';
                    $this->bg[$idx] = '';
                    $this->attrs[$idx] = 0;
                    if ($clear) {
                        unset($this->underlines[$idx], $this->links[$idx]);
                    }
                    if ($log) {
                        $written[$idx] = true;
                    }
                }

                continue;
            }

            // Reset SGR state at the start of each line.
            // Widget render methods produce independent lines, each with their
            // own SGR codes; state must not leak between lines.
            $fgState = '';
            $bgState = '';
            $attrState = 0;
            $underlineStyle = '';
            $underlineColor = '';
            $underlineState = '';
            $linkState = '';

            $col = $startCol;
            // Where the last cell skipped as transparent ends: no character of this line before it
            $skippedTo = -1;
            $i = 0;
            $hasHighByte = (bool) preg_match('/[\x80-\xFF]/', $line);

            while ($i < $len && $col < $width) {
                $ord = \ord($line[$i]);

                // A run of printable ASCII shares one state, so it is written in one loop; a last character followed
                // by a byte above ASCII may take a combining mark and is left to grapheme_extract() below
                if ($ord >= 0x20 && $ord <= 0x7E) {
                    $run = strspn($line, self::PRINTABLE, $i, $width - $col);
                    if ($hasHighByte && isset($line[$i + $run]) && \ord($line[$i + $run]) >= 0x80) {
                        --$run;
                    }
                    if ($run > 0) {
                        $skipSpaces = $transparent && '' === $bgState && 0 === ($attrState & self::ATTRS_ON_SPACES);
                        $skipAll = $skipSpaces && 0 !== ($attrState & SgrCodec::ATTR_HIDDEN);
                        $keepBackground = $transparent && '' === $bgState;
                        $extras = '' !== $underlineState || '' !== $linkState || $this->underlines || $this->links;
                        for ($end = $i + $run; $i < $end; ++$i, ++$col) {
                            $char = $line[$i];
                            if ($skipSpaces && ($skipAll || ' ' === $char)) {
                                $skippedTo = $col + 1;
                                continue;
                            }
                            if ($this->hasWideChars) {
                                $this->blankWideCharAt($rowOffset, $col);
                            }
                            $idx = $rowOffset + $col;
                            $this->chars[$idx] = $char;
                            $this->widths[$idx] = 1;
                            $this->fg[$idx] = $fgState;
                            if (!$keepBackground) {
                                $this->bg[$idx] = $bgState;
                            }
                            $this->attrs[$idx] = $attrState;
                            if ($extras) {
                                $this->setExtras($idx, $underlineState, $linkState);
                            }
                            if ($log) {
                                $written[$idx] = !$keepBackground;
                            }
                        }
                        continue;
                    }
                }

                // Escape sequence
                if (0x1B === $ord) {
                    // Select graphic rendition, the most frequent sequence, is read here; the others by readEscape()
                    if ('[' === ($line[$i + 1] ?? '') && 'm' === ($line[$end = $i + 2 + strspn($line, '0123456789;:', $i + 2)] ?? '')) {
                        self::parseSgr($line, $i + 2, $end, $fgState, $bgState, $attrState, $underlineStyle, $underlineColor);
                        $underlineState = $underlineStyle.('' !== $underlineStyle && '' !== $underlineColor ? ';' : '').$underlineColor;
                        $i = $end + 1;
                        continue;
                    }
                    $i = $this->readEscape($line, $i, $row, $col, $fgState, $bgState, $attrState, $underlineStyle, $underlineColor, $linkState);
                    $underlineState = $underlineStyle.('' !== $underlineStyle && '' !== $underlineColor ? ';' : '').$underlineColor;
                    continue;
                }

                // Tab
                if (0x09 === $ord) {
                    $col = $this->writeSpaces($rowOffset, $col, min($width, $col + AnsiUtils::TAB_WIDTH), $transparent, $fgState, $bgState, $attrState, $underlineState, $linkState, $skippedTo, $written);
                    ++$i;
                    continue;
                }

                // Other control characters, skip
                if ($ord < 0x20) {
                    ++$i;
                    continue;
                }

                // Bytes that cannot start a UTF-8 character, skip
                // From such a byte, grapheme_extract() returns the next character, even a control one, and a wrong $nextPos before PHP 8.4.28
                if (($ord >= 0x80 && $ord < 0xC2) || $ord > 0xF4) {
                    ++$i;
                    continue;
                }

                // Multi-byte / Unicode: use grapheme_extract for correctness
                $grapheme = grapheme_extract($line, 1, \GRAPHEME_EXTR_COUNT, $i, $nextPos);
                if (false === $grapheme || '' === $grapheme) {
                    ++$i;
                    continue;
                }

                // Calculate display width
                $charWidth = AnsiUtils::graphemeWidth($grapheme);

                // A zero-width grapheme gets no cell of its own: it joins the character before it, and is dropped at the
                // start of a row or of the line written, or after a cell skipped as transparent, which hold no character of
                // it before it: the one under it belongs to what was drawn there
                if (0 === $charWidth) {
                    if ($col > $startCol && $col !== $skippedTo) {
                        $lead = $rowOffset + $col - 1;
                        while ($lead > $rowOffset && 0 === $this->widths[$lead]) {
                            --$lead;
                        }
                        $this->chars[$lead] .= $grapheme;
                    }
                    $i = $nextPos;
                    continue;
                }

                // A space before a character not ASCII, or a hidden character, drawn as a space: transparent where a
                // space draws nothing, like on the ASCII path
                if ($transparent && (' ' === $grapheme || 0 !== ($attrState & SgrCodec::ATTR_HIDDEN)) && '' === $bgState && 0 === ($attrState & self::ATTRS_ON_SPACES)) {
                    $skippedTo = $col = min($width, $col + $charWidth);
                    $i = $nextPos;
                    continue;
                }

                // Check if it fits: else spaces to the end of the row, like those of a tab
                if ($col + $charWidth > $width) {
                    $col = $this->writeSpaces($rowOffset, $col, $width, $transparent, $fgState, $bgState, $attrState, $underlineState, $linkState, $skippedTo, $written);
                    $i = $nextPos;
                    continue;
                }

                // Place the character
                if ($this->hasWideChars) {
                    for ($w = 0; $w < $charWidth; ++$w) {
                        $this->blankWideCharAt($rowOffset, $col + $w);
                    }
                }
                $this->hasWideChars = $this->hasWideChars || $charWidth > 1;
                $keepBackground = $transparent && '' === $bgState;
                $extras = '' !== $underlineState || '' !== $linkState || $this->underlines || $this->links;

                // For wide characters, the continuation cell(s) after the lead one, drawn in the same style
                for ($w = 0; $w < $charWidth; ++$w) {
                    $idx = $rowOffset + $col + $w;
                    $this->chars[$idx] = 0 === $w ? $grapheme : '';
                    $this->widths[$idx] = 0 === $w ? $charWidth : 0;
                    $this->fg[$idx] = $fgState;
                    if (!$keepBackground) {
                        $this->bg[$idx] = $bgState;
                    }
                    $this->attrs[$idx] = $attrState;
                    if ($extras) {
                        $this->setExtras($idx, $underlineState, $linkState);
                    }
                    if ($log) {
                        $written[$idx] = !$keepBackground;
                    }
                }

                $col += $charWidth;
                $i = $nextPos;
            }
        }
    }

    /**
     * Get a cell: its character, its display width (0 for the continuation of a wide character), its foreground and
     * background, its attributes, the style and color of its underline, and its hyperlink.
     *
     * @return array{char: string, width: int, foreground: string, background: string, attributes: int, underline: string, link: string}|null Null outside the buffer
     */
    public function getCell(int $row, int $col): ?array
    {
        if ($row < 0 || $row >= $this->height || $col < 0 || $col >= $this->width) {
            return null;
        }
        $idx = $row * $this->width + $col;

        return ['char' => $this->chars[$idx], 'width' => $this->widths[$idx], 'foreground' => $this->fg[$idx], 'background' => $this->bg[$idx], 'attributes' => $this->attrs[$idx], 'underline' => $this->underlines[$idx] ?? '', 'link' => $this->links[$idx] ?? ''];
    }

    /**
     * Change a cell, the properties given and not the others: a cell outside the buffer is ignored.
     *
     * @param string|null $char A character as wide as the one it replaces
     */
    public function setCell(int $row, int $col, ?string $char = null, ?string $foreground = null, ?string $background = null, ?string $underline = null, ?string $link = null): void
    {
        if ($row < 0 || $row >= $this->height || $col < 0 || $col >= $this->width) {
            return;
        }
        $idx = $row * $this->width + $col;
        if (null !== $char) {
            $this->chars[$idx] = $char;
        }
        if (null !== $foreground) {
            $this->fg[$idx] = $foreground;
        }
        if (null !== $background) {
            $this->bg[$idx] = $background;
        }
        if (null !== $underline || null !== $link) {
            $this->setExtras($idx, $underline ?? $this->underlines[$idx] ?? '', $link ?? $this->links[$idx] ?? '');
        }
    }

    /**
     * Get the cursor position found during parsing, if any, with the DECSCUSR shape and the color its marker asks
     * for, see {@see AnsiUtils::cursorMarker()}.
     *
     * @return array{row: int, col: int, shape: int, color: string|null}|null
     */
    public function getCursorPosition(): ?array
    {
        if (null === $this->cursorRow || null === $this->cursorCol) {
            return null;
        }

        return ['row' => $this->cursorRow, 'col' => $this->cursorCol, 'shape' => $this->cursorShape, 'color' => $this->cursorColor];
    }

    /**
     * Clear the cursor position.
     */
    public function clearCursorPosition(): void
    {
        $this->cursorRow = null;
        $this->cursorCol = null;
        $this->cursorShape = 0;
        $this->cursorColor = null;
    }

    /**
     * Serialize the buffer back to ANSI-formatted strings.
     *
     * Produces optimized output: only emits SGR changes when the style
     * actually changes between cells.
     *
     * @param int                $from      The first row serialized: the rows before it are returned empty
     * @param int|null           $to        The row after the last one serialized: the rows from it are returned empty
     * @param array<int, string> $sequences Escape sequences written before the character of some cells, by index (row * width + column),
     *                                      for what the cells do not hold, like the text a terminal draws over several of them
     *
     * @return string[]
     */
    public function toLines(int $from = 0, ?int $to = null, array $sequences = []): array
    {
        $lines = [];
        $width = $this->width;
        $chars = $this->chars;
        $widths = $this->widths;
        $fg = $this->fg;
        $bg = $this->bg;
        $attrs = $this->attrs;
        $underlines = $this->underlines;
        $links = $this->links;
        $to = min($this->height, $to ?? $this->height);

        for ($row = 0; $row < $this->height; ++$row) {
            if ($row < $from || $row >= $to) {
                $lines[] = '';
                continue;
            }

            $line = '';
            $currentFg = '';
            $currentBg = '';
            $currentAttrs = 0;
            $currentUnderline = '';
            $currentLink = '';
            $rowOffset = $row * $width;

            for ($col = 0; $col < $width; ++$col) {
                $idx = $rowOffset + $col;

                // Skip continuation cells (part of a wide character)
                if (0 === $widths[$idx]) {
                    continue;
                }

                $cellFg = $fg[$idx];
                $cellBg = $bg[$idx];
                $cellAttrs = $attrs[$idx];
                $cellUnderline = $underlines[$idx] ?? '';

                // Emit SGR change if needed
                if ($cellFg !== $currentFg || $cellBg !== $currentBg || $cellAttrs !== $currentAttrs || $cellUnderline !== $currentUnderline) {
                    $line .= SgrCodec::build($cellFg, $cellBg, $cellAttrs, $cellUnderline);
                    $currentFg = $cellFg;
                    $currentBg = $cellBg;
                    $currentAttrs = $cellAttrs;
                    $currentUnderline = $cellUnderline;
                }

                if (($links[$idx] ?? '') !== $currentLink) {
                    $currentLink = $links[$idx] ?? '';
                    $line .= "\x1b]8;".('' === $currentLink ? ';' : $currentLink)."\x07";
                }

                if (isset($sequences[$idx])) {
                    $line .= $sequences[$idx];
                }

                $line .= $chars[$idx];
            }

            // Reset at end of line
            if ('' !== $currentLink) {
                $line .= "\x1b]8;;\x07";
            }
            if ('' !== $currentFg || '' !== $currentBg || 0 !== $currentAttrs || '' !== $currentUnderline) {
                $line .= "\x1b[0m";
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Parse SGR parameters directly from the string (avoids regex, explode, array_map).
     *
     * @param string $line           The full line string
     * @param int    $start          Start of parameter chars (after "\x1b[")
     * @param int    $end            Position of the 'm' terminator
     * @param string $underlineStyle A styled underline, like 4:3 for a curly one, or ""
     * @param string $underlineColor The color of the underline, like 58:5:1, or "" for that of the text
     */
    private static function parseSgr(string $line, int $start, int $end, string &$fg, string &$bg, int &$attrs, string &$underlineStyle, string &$underlineColor): void
    {
        // Fast path: \x1b[0m or \x1b[m, pure reset
        if ($start === $end || 1 === $end - $start && '0' === $line[$start]) {
            $fg = '';
            $bg = '';
            $attrs = 0;
            $underlineStyle = '';
            $underlineColor = '';

            return;
        }
        // Parse semicolon-delimited integers directly from the string; the sub-parameters after a colon are rare
        $num = 0;
        $hasNum = false;
        /** @var int[] $codes */
        $codes = [];
        $styles = [];
        for ($p = $start; $p <= $end; ++$p) {
            $ch = $line[$p] ?? 'm';
            if ($ch >= '0' && $ch <= '9') {
                $num = $num * 10 + \ord($ch) - 48;
                $hasNum = true;
            } elseif (';' === $ch || 'm' === $ch) {
                $codes[] = $hasNum ? $num : 0;
                $num = 0;
                $hasNum = false;
            } elseif (':' === $ch) {
                // The rest read from the start of this parameter
                $from = $p;
                while ($from > $start && ';' !== $line[$from - 1]) {
                    --$from;
                }
                self::colonSgrCodes($line, $from, $end, $codes, $styles);
                break;
            }
        }
        $i = 0;
        $style = 0;
        $count = \count($codes);
        while ($i < $count) {
            $c = $codes[$i];
            if (0 === $c) {
                $fg = '';
                $bg = '';
                $attrs = 0;
                $underlineStyle = '';
                $underlineColor = '';
            } elseif (4 === $c) {
                // A single underline replaces a double one, like a styled one; a double one after it is drawn instead,
                // like the tracker of the codes keeps them
                $attrs = $attrs & ~SgrCodec::ATTR_DOUBLE_UNDERLINE | SgrCodec::ATTR_UNDERLINE;
                $underlineStyle = '';
            } elseif (-1 === $c) {
                $underlineStyle = $styles[$style++];
            } elseif (21 === $c) {
                $attrs |= SgrCodec::ATTR_DOUBLE_UNDERLINE;
            } elseif ($c >= 1 && $c <= 9) {
                // Attributes
                $attrs |= match ($c) {
                    1 => SgrCodec::ATTR_BOLD,
                    2 => SgrCodec::ATTR_DIM,
                    3 => SgrCodec::ATTR_ITALIC,
                    5 => SgrCodec::ATTR_BLINK,
                    7 => SgrCodec::ATTR_REVERSE,
                    8 => SgrCodec::ATTR_HIDDEN,
                    9 => SgrCodec::ATTR_STRIKETHROUGH,
                    default => 0,
                };
            } elseif ($c >= 22 && $c <= 29) {
                if (24 === $c) {
                    $underlineStyle = '';
                }
                // Attribute off
                $attrs &= match ($c) {
                    22 => ~(SgrCodec::ATTR_BOLD | SgrCodec::ATTR_DIM),
                    23 => ~SgrCodec::ATTR_ITALIC,
                    24 => ~(SgrCodec::ATTR_UNDERLINE | SgrCodec::ATTR_DOUBLE_UNDERLINE),
                    25 => ~SgrCodec::ATTR_BLINK,
                    27 => ~SgrCodec::ATTR_REVERSE,
                    28 => ~SgrCodec::ATTR_HIDDEN,
                    29 => ~SgrCodec::ATTR_STRIKETHROUGH,
                    default => ~0,
                };
            } elseif (53 === $c) {
                $attrs |= SgrCodec::ATTR_OVERLINE;
            } elseif (55 === $c) {
                $attrs &= ~SgrCodec::ATTR_OVERLINE;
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
                if (5 === $codes[$i + 1]) {
                    if ($i + 2 < $count) {
                        $underlineColor = '58:5:'.$codes[$i + 2];
                    }
                    $i += 2;
                } elseif (2 === $codes[$i + 1]) {
                    if ($i + 4 < $count) {
                        $underlineColor = '58:2::'.$codes[$i + 2].':'.$codes[$i + 3].':'.$codes[$i + 4];
                    }
                    $i += 4;
                }
            } elseif (59 === $c) {
                $underlineColor = '';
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

    /**
     * Reads the codes of SGR parameters with colon sub-parameters: the colors given with colons as with semicolons, a
     * styled underline as an underline followed by a code of -1, the others ignored, like the tracker of the codes reads
     * them, see AnsiCodeTracker::colonParameters().
     *
     * @param int[]    $codes  The codes read before the start, followed by those read
     * @param string[] $styles Each styled underline read, kept as given, like 4:3 for a curly one
     */
    private static function colonSgrCodes(string $line, int $start, int $end, array &$codes, array &$styles): void
    {
        $num = 0;
        $hasNum = false;
        $sub = null;
        // Where the parameter read starts
        $from = $start;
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
                    $read = AnsiCodeTracker::colonParameters($sub);
                    array_push($codes, ...$read);
                    // A styled underline, kept as given after the codes that turn it into a plain one
                    if (2 === \count($read) && 24 === $read[0]) {
                        $codes[] = -1;
                        $styles[] = substr($line, $from, $p - $from);
                    }
                    $sub = null;
                } else {
                    $codes[] = $hasNum ? $num : 0;
                }
                $num = 0;
                $hasNum = false;
                $from = $p + 1;
            }
        }
    }

    /**
     * Reads the escape sequence at a byte of a line into the state of its text, the cursor marker into the cursor;
     * returns the byte after it.
     */
    private function readEscape(string $line, int $i, int $row, int $col, string &$fgState, string &$bgState, int &$attrState, string &$underlineStyle, string &$underlineColor, string &$linkState): int
    {
        $len = \strlen($line);
        // Inline escape sequence parsing (avoids AnsiUtils::extractAnsiCode overhead)
        $next = $line[$i + 1] ?? '';

        if ('[' === $next) {
            // CSI sequence: ESC [ <param bytes 0x30-0x3F>* <intermediate bytes 0x20-0x2F>* <final byte 0x40-0x7E>
            $j = $i + 2;
            while ($j < $len && \ord($line[$j]) >= 0x30 && \ord($line[$j]) <= 0x3F) {
                ++$j;
            }
            while ($j < $len && \ord($line[$j]) >= 0x20 && \ord($line[$j]) <= 0x2F) {
                ++$j;
            }
            if ($j >= $len || \ord($line[$j]) < 0x40 || \ord($line[$j]) > 0x7E) {
                // Malformed CSI, skip ESC and [ entirely
                return $j;
            }
            // Only parse SGR (ends with 'm')
            if ('m' === $line[$j]) {
                self::parseSgr($line, $i + 2, $j, $fgState, $bgState, $attrState, $underlineStyle, $underlineColor);
            }

            return $j + 1;
        }

        if ('_' === $next) {
            // APC sequence: ESC _ ... BEL or ESC _ ... ST
            $j = $i + 2;
            $apcEnd = null;
            while ($j < $len) {
                if ("\x07" === $line[$j]) {
                    $apcEnd = $j + 1;
                    break;
                }
                if ("\x1b" === $line[$j] && isset($line[$j + 1]) && '\\' === $line[$j + 1]) {
                    $apcEnd = $j + 2;
                    break;
                }
                ++$j;
            }
            if (null === $apcEnd) {
                return $i + 1;
            }
            // Check for cursor marker: ESC _ p i : c, and the shape and color after it
            if ($i + 5 < $len && 'p' === $line[$i + 2] && 'i' === $line[$i + 3] && ':' === $line[$i + 4] && 'c' === $line[$i + 5]) {
                $this->cursorRow = $row;
                $this->cursorCol = $col;
                [$shape, $color] = array_pad(explode(';', ';' === $line[$i + 6] ? substr($line, $i + 7, $j - $i - 7) : '', 2), 2, null);
                $this->cursorShape = (int) $shape;
                $this->cursorColor = null !== $color && preg_match('/\A#[0-9a-fA-F]{6}\z/', $color) ? strtolower($color) : null;
            }

            return $apcEnd;
        }

        // String sequences: OSC (ESC ]), DCS (ESC P), PM (ESC ^), SOS (ESC X)
        if (']' === $next || 'P' === $next || '^' === $next || 'X' === $next) {
            for ($j = $i + 2; $j < $len; ++$j) {
                if ("\x07" === $line[$j]) {
                    $end = $j + 1;
                } elseif ("\x1b" === $line[$j] && isset($line[$j + 1]) && '\\' === $line[$j + 1]) {
                    $end = $j + 2;
                } else {
                    continue;
                }
                // An OSC 8 hyperlink: the cells after it link to its URI, until one without a URI
                if (']' === $next && str_starts_with($body = substr($line, $i + 2, $j - $i - 2), '8;') && \count($parts = explode(';', substr($body, 2), 2)) > 1) {
                    $linkState = '' === $parts[1] ? '' : substr($body, 2);
                }

                return $end;
            }

            return $i + 1;
        }

        if ('' === $next) {
            return $i + 1;
        }

        $nextOrd = \ord($next);

        // nF announced sequences: ESC + intermediate bytes (0x20-0x2F)+ + final byte (0x30-0x7E)
        if ($nextOrd >= 0x20 && $nextOrd <= 0x2F) {
            $j = $i + 2;
            while ($j < $len && \ord($line[$j]) >= 0x20 && \ord($line[$j]) <= 0x2F) {
                ++$j;
            }

            return $j < $len && \ord($line[$j]) >= 0x30 && \ord($line[$j]) <= 0x7E ? $j + 1 : $i + 1;
        }

        // Fe (0x40-0x5F), Fp (0x30-0x3F), Fs (0x60-0x7E) two-byte sequences
        if ($nextOrd >= 0x30 && $nextOrd <= 0x7E) {
            return $i + 2;
        }

        // Unknown escape, skip ESC byte
        return $i + 1;
    }

    /**
     * Writes spaces in the style of the text from a column up to another one, those that draw nothing skipped on a
     * transparent layer; returns the column after them.
     *
     * @param array<int, bool>|null $written
     */
    private function writeSpaces(int $rowOffset, int $col, int $to, bool $transparent, string $fgState, string $bgState, int $attrState, string $underlineState, string $linkState, int &$skippedTo, ?array &$written): int
    {
        $keepBackground = $transparent && '' === $bgState;
        // Like a space, whatever its foreground
        if ($keepBackground && 0 === ($attrState & self::ATTRS_ON_SPACES)) {
            return $skippedTo = $to;
        }
        $extras = '' !== $underlineState || '' !== $linkState || $this->underlines || $this->links;
        for (; $col < $to; ++$col) {
            if ($this->hasWideChars) {
                $this->blankWideCharAt($rowOffset, $col);
            }
            $idx = $rowOffset + $col;
            $this->chars[$idx] = ' ';
            $this->widths[$idx] = 1;
            $this->fg[$idx] = $fgState;
            if (!$keepBackground) {
                $this->bg[$idx] = $bgState;
            }
            $this->attrs[$idx] = $attrState;
            if ($extras) {
                $this->setExtras($idx, $underlineState, $linkState);
            }
            if (null !== $written) {
                $written[$idx] = !$keepBackground;
            }
        }

        return $col;
    }

    private function setExtras(int $idx, string $underline, string $link): void
    {
        if ('' === $underline) {
            unset($this->underlines[$idx]);
        } else {
            $this->underlines[$idx] = $underline;
        }
        if ('' === $link) {
            unset($this->links[$idx]);
        } else {
            $this->links[$idx] = $link;
        }
    }

    /**
     * Turn the wide character covering the given cell into blanks.
     *
     * A wide character owns a lead cell and one continuation cell. Writing
     * into either of them without clearing the other leaves a lead without
     * its continuation, or a continuation without its lead, and the row then
     * renders with the wrong number of columns.
     */
    private function blankWideCharAt(int $rowOffset, int $col): void
    {
        if (1 === $this->widths[$rowOffset + $col]) {
            return;
        }

        $start = $col;
        while ($start > 0 && 0 === $this->widths[$rowOffset + $start]) {
            --$start;
        }

        $end = $start + max(1, $this->widths[$rowOffset + $start]);
        for ($c = $start; $c < $end && $c < $this->width; ++$c) {
            $this->chars[$rowOffset + $c] = ' ';
            $this->widths[$rowOffset + $c] = 1;
        }
    }
}
