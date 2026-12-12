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

use Symfony\Component\Tui\Ansi\AnsiCodeTracker;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\SgrCodec;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\TuiHtml\Exception\InvalidArgumentException;
use Symfony\Component\TuiHtml\Exception\UnexpectedValueException;
use Symfony\Component\TuiHtml\Internal\BorderJunctions;
use Symfony\Component\TuiHtml\Internal\TextMarkers;

/**
 * A 2D grid of terminal cells for efficient compositing and rendering.
 *
 * Uses flat parallel arrays (not objects) for memory efficiency.
 * Each cell stores: character (grapheme), display width, foreground color,
 * background color, and text attributes (bold, italic, etc.).
 *
 * ## Usage
 *
 * Create a buffer, write ANSI-styled lines into regions, then serialize
 * back to ANSI strings.
 *
 * @experimental
 *
 * @internal
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class CellBuffer
{
    private const PRINTABLE = ' !"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~';
    /** @var array<int, array{int, int, 2?: int, 3?: int}> Final border cells and the extent of their drawing operation */
    private array $borderCells = [];

    /** The attributes a space shows: a line across it or its colors swapped; the others draw nothing on a space */
    private const ATTRS_ON_SPACES = SgrCodec::ATTR_UNDERLINE | SgrCodec::ATTR_DOUBLE_UNDERLINE | SgrCodec::ATTR_REVERSE | SgrCodec::ATTR_STRIKETHROUGH | SgrCodec::ATTR_OVERLINE;
    /**
     * Flat arrays indexed by (row * width + col).
     *
     * @var string[] Character/grapheme at each cell
     */
    private array $chars;
    private array $coverage = [];
    private array $backgroundCoverage = [];
    private array $coverageGroups = [];
    private float $drawAlpha = 1.0;
    private int $paintedRows = 0;
    /** @var int[] Display width of each cell (1 for normal, 2 for CJK, 0 for continuation) */
    private array $widths;
    /** @var string[] Foreground color code (e.g., "38;2;255;0;0") or "" for default */
    private array $fg;
    /** @var string[] Background color code (e.g., "48;2;30;30;46") or "" for default */
    private array $bg;
    /** @var int[] Attribute bitmask (bold|dim|italic|underline|blink|reverse|strikethrough) */
    private array $attrs;
    /** @var string[] The OSC 8 hyperlink of each cell, its parameters and URI ("params;uri"), or "" for none */
    private array $links;
    private string $hyperlinkAnnotations = '';
    /** @var array<int, string> Extended underline SGR parameters, retained only by opt-in backends */
    private array $underlines = [];
    /** @var array<int, string> Scaled glyph markers, anchored at their first reserved cell */
    private array $scaledTexts = [];
    /** @var array<int, list<int>> The cells reserved by each scaled glyph */
    private array $scaledCoverage = [];
    /** @var array<int, int> Scaled glyph owning a reserved cell */
    private array $scaledCells = [];
    /* Whether a wide character has been placed, so writes have to repair cell pairs */
    private bool $hasWideChars = false;
    /* Row of the cursor marker, or null if not found */
    private ?int $cursorRow = null;
    /* Column (cell index) of the cursor marker, or null if not found */
    private ?int $cursorCol = null;
    private array $cursorAppearance = ['shape' => 'block', 'blink' => true, 'color' => null];

    public function __construct(private readonly int $width, private readonly int $height, private readonly bool $preserveUnderlines = false, private readonly bool $trackCoverage = false)
    {
        if ($width < 1 || $height < 1) {
            throw new InvalidArgumentException(\sprintf('CellBuffer dimensions must be at least 1x1, got %dx%d.', $width, $height));
        }
        $size = $width * $height;
        $this->chars = array_fill(0, $size, ' ');
        $this->widths = array_fill(0, $size, 1);
        $this->fg = array_fill(0, $size, '');
        $this->bg = array_fill(0, $size, '');
        $this->attrs = array_fill(0, $size, 0);
        $this->links = array_fill(0, $size, '');
    }

    public function writeScaledText(string $line, int $scale, int $row, int $column): void
    {
        $scale = max(1, min(4, $scale));
        $columns = AnsiUtils::visibleWidth($line) * $scale;
        if ($columns < 1 || $row < 0 || $column < 0 || $row + $scale > $this->height || $column + $columns > $this->width) {
            return;
        }
        $this->paintedRows = max($this->paintedRows, $row + $scale);
        $anchor = $row * $this->width + $column;
        $cells = [];
        for ($y = $row; $y < $row + $scale; ++$y) {
            for ($x = $column; $x < $column + $columns; ++$x) {
                $index = $y * $this->width + $x;
                $this->clearScaledTextAt($index);
                if ($this->hasWideChars) {
                    $this->blankWideCharAt($y * $this->width, $x);
                }
                if ($this->trackCoverage) {
                    $this->cover($index, $this->drawAlpha);
                }
                unset($this->borderCells[$index]);
                $this->chars[$index] = ' ';
                $this->widths[$index] = 1;
                $this->fg[$index] = '';
                $this->attrs[$index] = 0;
                $this->forgetHyperlinkAnnotation($index);
                $this->links[$index] = '';
                unset($this->underlines[$index]);
                $cells[] = $index;
            }
        }
        $this->scaledTexts[$anchor] = TextMarkers::scaled($line, $scale);
        $this->scaledCoverage[$anchor] = $cells;
        foreach ($cells as $index) {
            $this->scaledCells[$index] = $anchor;
        }
    }

    /**
     * Parsed cells for the portable content adapter. Untouched cells are omitted.
     */
    public function getCoveredCells(): iterable
    {
        foreach ($this->coverage as $index => $alpha) {
            if (0 === $this->widths[$index]) {
                continue;
            }
            yield ['row' => intdiv($index, $this->width), 'column' => $index % $this->width, 'text' => $this->chars[$index], 'width' => $this->widths[$index], 'foreground' => $this->fg[$index], 'background' => $this->bg[$index], 'attributes' => $this->attrs[$index], 'link' => $this->links[$index], 'underline' => $this->underlines[$index] ?? '', 'alpha' => $alpha, 'scaled' => isset($this->scaledCells[$index]), 'background-covered' => isset($this->backgroundCoverage[$index])];
        }
    }

    public function setDrawAlpha(float $alpha): void
    {
        $this->drawAlpha = max(0.0, min(1.0, $alpha));
    }

    public function beginCoverageGroup(): void
    {
        $this->coverageGroups[] = $this->coverage;
        $this->coverage = [];
    }

    public function endCoverageGroup(float $factor): void
    {
        if (!$this->coverageGroups) {
            throw new UnexpectedValueException('No coverage group is open.');
        }
        $group = $this->coverage;
        $this->coverage = array_pop($this->coverageGroups);
        foreach ($group as $index => $alpha) {
            $this->cover($index, $alpha * $factor);
        }
    }

    public function copyCoverage(self $source, int $row, int $start, int $end, float $factor = 1.0): void
    {
        if (!$this->trackCoverage || $factor <= 0) {
            return;
        }
        for ($column = max(0, $start); $column < min($this->width, $end); ++$column) {
            $index = $row * $this->width + $column;
            if (isset($source->coverage[$index])) {
                $this->cover($index, $source->coverage[$index] * $factor);
                if (isset($source->backgroundCoverage[$index])) {
                    $this->backgroundCoverage[$index] = true;
                }
            }
        }
    }

    public function getCursorAppearance(): array
    {
        return $this->cursorAppearance;
    }

    /**
     * @param string $link OSC 8 parameters and URI, separated by a semicolon
     */
    public function setHyperlink(int $row, int $column, string $link): void
    {
        if ($row < 0 || $row >= $this->height || $column < 0 || $column >= $this->width) {
            return;
        }
        $index = $row * $this->width + $column;
        if (0 === $this->widths[$index]) {
            return;
        }
        for ($offset = 0, $width = min($this->widths[$index], $this->width - $column); $offset < $width; ++$offset) {
            $this->links[$index + $offset] = $link;
            if ('' === $this->hyperlinkAnnotations) {
                $this->hyperlinkAnnotations = str_repeat("\0", intdiv($this->width * $this->height + 7, 8));
            }
            $byte = intdiv($index + $offset, 8);
            $bits = \ord($this->hyperlinkAnnotations[$byte]);
            $this->hyperlinkAnnotations[$byte] = \chr($bits | (1 << (($index + $offset) % 8)));
        }
        if ('' !== $link) {
            $this->paintedRows = max($this->paintedRows, $row + 1);
        }
    }

    /** Metadata-only links, including explicit clears, independent of paint coverage. */
    public function getHyperlinkAnnotations(): iterable
    {
        for ($byte = 0, $length = \strlen($this->hyperlinkAnnotations); $byte < $length; ++$byte) {
            $bits = \ord($this->hyperlinkAnnotations[$byte]);
            for ($bit = 0; $bits && $bit < 8; ++$bit) {
                if (0 === ($bits & (1 << $bit))) {
                    continue;
                }
                $index = 8 * $byte + $bit;
                if ($index < $this->width * $this->height && $this->widths[$index] > 0) {
                    yield ['row' => intdiv($index, $this->width), 'column' => $index % $this->width, 'link' => $this->links[$index]];
                }
            }
        }
    }

    public function getPaintedRows(): int
    {
        return max($this->paintedRows, null === $this->cursorRow ? 0 : $this->cursorRow + 1);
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
     * @param array<int, string>                     $lines       ANSI-formatted lines
     * @param int                                    $startRow    Row offset to start writing
     * @param int                                    $startCol    Column offset to start writing
     * @param bool                                   $transparent When true, cells with no explicit background preserve
     *                                                            the existing buffer background (transparency). Cells that
     *                                                            are spaces with default bg/attrs, whatever their fg, are fully transparent
     *                                                            and leave the buffer cell entirely unchanged.
     * @param string|null                            $seeThrough  A background, as SGR parameters like 48;2;255;255;255, that a transparent layer
     *                                                            treats as none: the one it inherited from what it is drawn in
     * @param array{int, int, 2?: int, 3?: int}|null $border      Border operation extent, with optional horizontal bounds
     */
    public function writeAnsiLines(array $lines, int $startRow = 0, int $startCol = 0, bool $transparent = false, ?string $seeThrough = null, ?array $border = null): void
    {
        $startCol = max(0, $startCol);
        foreach ($lines as $lineIndex => $line) {
            $row = $startRow + $lineIndex;
            if ($row >= 0 && $row < $this->height) {
                $this->writeAnsiLine($line, $row, $startCol, $transparent, $seeThrough, $border);
            }
        }
    }

    /**
     * @param array{int, int, 2?: int, 3?: int}|null $border
     */
    private function writeAnsiLine(string $line, int $row, int $startCol, bool $transparent, ?string $seeThrough, ?array $border): void
    {
        $width = $this->width;
        [$under, $spans] = $this->bordersUnder($line, $row, $startCol);
        $painted = false;
        // Reset SGR state at the start of each line.
        // Widget render methods produce independent lines, each with their
        // own SGR codes; state must not leak between lines.
        $fgState = '';
        $bgState = '';
        $attrState = 0;
        $linkState = '';
        $underlineState = '';
        $underlineTracker = $this->preserveUnderlines ? new AnsiCodeTracker() : null;
        $col = $startCol;
        // Where the last cell skipped as see-through ends: no character of this line before it
        $skippedTo = -1;
        $i = 0;
        $len = \strlen($line);
        $rowOffset = $row * $width;
        $hasHighByte = (bool) preg_match('/[\x80-\xFF]/', $line);
        while ($i < $len && $col < $width) {
            $ord = \ord($line[$i]);
            // A run of printable ASCII shares one state, so it is written in one loop; a last character followed
            // by a byte above ASCII may take a combining mark and is left to the paths below
            if ($ord >= 0x20 && $ord <= 0x7E) {
                $run = strspn($line, self::PRINTABLE, $i, $width - $col);
                if ($hasHighByte && isset($line[$i + $run]) && \ord($line[$i + $run]) >= 0x80) {
                    --$run;
                }
                if ($run > 0) {
                    $skipSpaces = $transparent && '' === $bgState && 0 === ($attrState & self::ATTRS_ON_SPACES);
                    $skipAll = $skipSpaces && 0 !== ($attrState & SgrCodec::ATTR_HIDDEN);
                    $keepBackground = $transparent && '' === $bgState;
                    $coverBackground = $this->trackCoverage && !$keepBackground;
                    $unsetBorders = null === $border && $this->borderCells;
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
                        if ($this->scaledCells) {
                            $this->clearScaledTextAt($idx);
                        }
                        if ($this->trackCoverage) {
                            $this->cover($idx, $this->drawAlpha);
                        }
                        if (null !== $border) {
                            $this->borderCells[$idx] = $border;
                        } elseif ($unsetBorders) {
                            unset($this->borderCells[$idx]);
                        }
                        $painted = true;
                        $this->chars[$idx] = $char;
                        $this->widths[$idx] = 1;
                        $this->fg[$idx] = $fgState;
                        if (!$keepBackground) {
                            $this->bg[$idx] = $bgState;
                        }
                        if ($coverBackground) {
                            $this->backgroundCoverage[$idx] = true;
                        }
                        $this->attrs[$idx] = $attrState;
                        if ($this->preserveUnderlines) {
                            $this->underlines[$idx] = $underlineState;
                        }
                        if ('' !== $this->hyperlinkAnnotations) {
                            $this->forgetHyperlinkAnnotation($idx);
                        }
                        $this->links[$idx] = $linkState;
                    }
                    continue;
                }
            }
            // The printable characters are all written above: a last one followed by a byte above ASCII is left to
            // the path of the graphemes below, with the combining mark it may take
            if (0x1B === $ord) {
                // Select graphic rendition, the most frequent sequence, is read here; the others by readEscape()
                if ('[' === ($line[$i + 1] ?? '') && 'm' === ($line[$end = $i + 2 + strspn($line, '0123456789;:', $i + 2)] ?? '')) {
                    $i = $this->applySgr($line, $i, $end, $transparent, $seeThrough, $fgState, $bgState, $attrState, $underlineState, $underlineTracker);
                    continue;
                }
                $i = $this->readEscape($line, $i, $row, $col, $transparent, $seeThrough, $fgState, $bgState, $attrState, $linkState, $underlineState, $underlineTracker);
                continue;
            }
            // Tab
            if (0x9 === $ord) {
                $col = $this->writeSpaces($rowOffset, $col, min($width, $col + AnsiUtils::TAB_WIDTH), $transparent, $border, $fgState, $bgState, $attrState, $linkState, $underlineState, $skippedTo, $painted);
                ++$i;
                continue;
            }
            // Other control characters, skip
            if ($ord < 0x20) {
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
            // A zero-width grapheme gets no cell of its own: it joins the character before it, and is dropped at the start of a row
            // or of the line written, or after a cell it skipped, which hold no character of it before it: the one under it has its own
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
            // A space before a character not ASCII, or a hidden character, drawn as a space: skipped where a space
            // draws nothing, like on the fast path
            if ($transparent && (' ' === $grapheme || 0 !== ($attrState & SgrCodec::ATTR_HIDDEN)) && '' === $bgState && 0 === ($attrState & self::ATTRS_ON_SPACES)) {
                $skippedTo = $col = min($width, $col + $charWidth);
                $i = $nextPos;
                continue;
            }
            // Check if it fits: else spaces to the end of the row, like those of a tab
            if ($col + $charWidth > $width) {
                $col = $this->writeSpaces($rowOffset, $col, $width, $transparent, $border, $fgState, $bgState, $attrState, $linkState, $underlineState, $skippedTo, $painted);
                $i = $nextPos;
                continue;
            }
            $this->placeGrapheme($grapheme, $charWidth, $rowOffset, $col, $transparent, $border, $fgState, $bgState, $attrState, $linkState, $underlineState);
            $painted = true;
            $col += $charWidth;
            $i = $nextPos;
        }
        if ($painted) {
            $this->paintedRows = max($this->paintedRows, $row + 1);
        }
        if ($under) {
            $this->rejoinCrossedBorders($row, $under, $spans);
        }
    }

    /**
     * Places a grapheme that is not ASCII and fits in its cells, its continuation cells after it when it is wide.
     *
     * @param array{int, int, 2?: int, 3?: int}|null $border
     */
    private function placeGrapheme(string $grapheme, int $charWidth, int $rowOffset, int $col, bool $transparent, ?array $border, string $fgState, string $bgState, int $attrState, string $linkState, string $underlineState): void
    {
        $width = $this->width;
        // A later glyph or opaque background hides scaled text in any of its reserved cells.
        if ($this->scaledCells) {
            for ($w = 0; $w < $charWidth; ++$w) {
                $this->clearScaledTextAt($rowOffset + $col + $w);
            }
        }
        // Place the character
        if ($this->hasWideChars) {
            for ($w = 0; $w < $charWidth && $col + $w < $width; ++$w) {
                $this->blankWideCharAt($rowOffset, $col + $w);
            }
        }
        $this->hasWideChars = $this->hasWideChars || $charWidth > 1;
        $idx = $rowOffset + $col;
        if ($this->trackCoverage) {
            $this->cover($idx, $this->drawAlpha);
        }
        if (null !== $border) {
            $this->borderCells[$idx] = $border;
        } elseif ($this->borderCells) {
            unset($this->borderCells[$idx]);
        }
        $this->chars[$idx] = $grapheme;
        $this->widths[$idx] = $charWidth;
        $this->fg[$idx] = $fgState;
        $this->bg[$idx] = $transparent && '' === $bgState ? $this->bg[$idx] : $bgState;
        if ($this->trackCoverage && (!$transparent || '' !== $bgState)) {
            $this->backgroundCoverage[$idx] = true;
        }
        $this->attrs[$idx] = $attrState;
        if ($this->preserveUnderlines) {
            $this->underlines[$idx] = $underlineState;
        }
        $this->forgetHyperlinkAnnotation($idx);
        $this->links[$idx] = $linkState;
        // For wide characters, mark continuation cell(s)
        for ($w = 1; $w < $charWidth; ++$w) {
            if ($col + $w < $width) {
                $contIdx = $rowOffset + $col + $w;
                if ($this->trackCoverage) {
                    $this->cover($contIdx, $this->drawAlpha);
                }
                if (null !== $border) {
                    $this->borderCells[$contIdx] = $border;
                } elseif ($this->borderCells) {
                    unset($this->borderCells[$contIdx]);
                }
                $this->chars[$contIdx] = '';
                $this->widths[$contIdx] = 0;
                $this->fg[$contIdx] = $fgState;
                $this->bg[$contIdx] = $transparent && '' === $bgState ? $this->bg[$contIdx] : $bgState;
                if ($this->trackCoverage && (!$transparent || '' !== $bgState)) {
                    $this->backgroundCoverage[$contIdx] = true;
                }
                $this->attrs[$contIdx] = $attrState;
                if ($this->preserveUnderlines) {
                    $this->underlines[$contIdx] = $underlineState;
                }
            }
        }
    }

    /**
     * The border cells a line is written over, and the extents of their drawing operations.
     *
     * @return array{array<int, array{string, array{int, int, 2?: int, 3?: int}}>, array<string, array{int, int}>}
     */
    private function bordersUnder(string $line, int $row, int $startCol): array
    {
        $under = [];
        $spans = [];
        if ($this->borderCells) {
            $width = $this->width;
            $end = min($width, $startCol + AnsiUtils::visibleWidth($line));
            for ($column = $startCol; $column < $end; ++$column) {
                $index = $row * $width + $column;
                if (isset($this->borderCells[$index])) {
                    $under[$column] = [$this->chars[$index], $this->borderCells[$index]];
                    $span = $this->borderCells[$index];
                    $spans[($span[2] ?? $startCol).':'.($span[3] ?? $end)] = [$span[2] ?? $startCol, $span[3] ?? $end];
                }
            }
        }

        return [$under, $spans];
    }

    /**
     * Joins again the borders a line crossed, once written over them.
     *
     * @param array<int, array{string, array{int, int, 2?: int, 3?: int}}> $under
     * @param array<string, array{int, int}>                               $spans
     */
    private function rejoinCrossedBorders(int $row, array $under, array $spans): void
    {
        $width = $this->width;
        $crossed = false;
        foreach ($under as $column => [$glyph, $span]) {
            $index = $row * $width + $column;
            if ($glyph !== $this->chars[$index] || $span !== ($this->borderCells[$index] ?? null)) {
                $crossed = true;
                break;
            }
        }
        if (!$crossed) {
            return;
        }
        $keep = array_fill(0, $width, true);
        foreach ($spans as [$left, $right]) {
            for ($column = max(0, $left); $column < min($width, $right); ++$column) {
                if (isset($this->borderCells[$row * $width + $column])) {
                    unset($keep[$column]);
                }
            }
            $keep[$left] = $keep[$right - 1] = true;
        }
        foreach ($spans as [$left, $right]) {
            $this->joinBoxRow($row, array_map(static fn (array $cell): string => $cell[0], $under), null, $keep, [$left, $right]);
        }
    }

    /**
     * Writes spaces in the style of the text from a column up to another one, those that draw nothing skipped on a
     * transparent layer; returns the column after them.
     *
     * @param array{int, int, 2?: int, 3?: int}|null $border
     */
    private function writeSpaces(int $rowOffset, int $col, int $to, bool $transparent, ?array $border, string $fgState, string $bgState, int $attrState, string $linkState, string $underlineState, int &$skippedTo, bool &$painted): int
    {
        for (; $col < $to; ++$col) {
            // Like a space, whatever its foreground
            if ($transparent && '' === $bgState && 0 === ($attrState & self::ATTRS_ON_SPACES)) {
                $skippedTo = $col + 1;
                continue;
            }
            if ($this->hasWideChars) {
                $this->blankWideCharAt($rowOffset, $col);
            }
            $idx = $rowOffset + $col;
            if ($this->scaledCells) {
                $this->clearScaledTextAt($idx);
            }
            if ($this->trackCoverage) {
                $this->cover($idx, $this->drawAlpha);
            }
            if (null !== $border) {
                $this->borderCells[$idx] = $border;
            } elseif ($this->borderCells) {
                unset($this->borderCells[$idx]);
            }
            $painted = true;
            $this->chars[$idx] = ' ';
            $this->widths[$idx] = 1;
            $this->fg[$idx] = $fgState;
            $this->bg[$idx] = $transparent && '' === $bgState ? $this->bg[$idx] : $bgState;
            if ($this->trackCoverage && (!$transparent || '' !== $bgState)) {
                $this->backgroundCoverage[$idx] = true;
            }
            $this->attrs[$idx] = $attrState;
            if ($this->preserveUnderlines) {
                $this->underlines[$idx] = $underlineState;
            }
            $this->forgetHyperlinkAnnotation($idx);
            $this->links[$idx] = $linkState;
        }

        return $col;
    }

    /**
     * Reads the escape sequence at a byte of a line into the state of its text, the cursor marker into the cursor;
     * returns the byte after it.
     */
    private function readEscape(string $line, int $i, int $row, int $col, bool $transparent, ?string $seeThrough, string &$fgState, string &$bgState, int &$attrState, string &$linkState, string &$underlineState, ?AnsiCodeTracker $underlineTracker): int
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
            return 'm' === $line[$j] ? $this->applySgr($line, $i, $j, $transparent, $seeThrough, $fgState, $bgState, $attrState, $underlineState, $underlineTracker) : $j + 1;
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
            // Check for cursor marker: ESC _ p i : c
            if ($i + 5 < $len && 'p' === $line[$i + 2] && 'i' === $line[$i + 3] && ':' === $line[$i + 4] && 'c' === $line[$i + 5]) {
                $this->cursorRow = $row;
                $this->cursorCol = $col;
                $appearance = explode(';', substr($line, $i + 7, $j - $i - 7));
                $shape = (int) ($appearance[0] ?? 1);
                $this->cursorAppearance = ['shape' => match ($shape) {
                    3, 4 => 'underline', 5, 6 => 'bar', default => 'block',
                }, 'blink' => 0 !== $shape % 2, 'color' => isset($appearance[1]) && preg_match('/^#[0-9a-f]{6}$/i', $appearance[1]) ? $appearance[1] : null];
            }

            return $apcEnd;
        }
        // String sequences: OSC (ESC ]), DCS (ESC P), PM (ESC ^), SOS (ESC X)
        if (']' === $next || 'P' === $next || '^' === $next || 'X' === $next) {
            $j = $i + 2;
            while ($j < $len) {
                $end = "\x07" === $line[$j] ? 1 : ("\x1b" === $line[$j] && isset($line[$j + 1]) && '\\' === $line[$j + 1] ? 2 : 0);
                if ($end > 0) {
                    // An OSC 8 hyperlink: the cells after it link to its URI, until one without a URI
                    if (']' === $next && str_starts_with($body = substr($line, $i + 2, $j - $i - 2), '8;') && \count($parts = explode(';', substr($body, 2), 2)) > 1) {
                        $linkState = '' === $parts[1] ? '' : substr($body, 2);
                    }

                    return $j + $end;
                }
                ++$j;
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
     * Reads the SGR sequence from an escape to its final byte into the state of its text; returns the byte after it.
     */
    private function applySgr(string $line, int $i, int $end, bool $transparent, ?string $seeThrough, string &$fgState, string &$bgState, int &$attrState, string &$underlineState, ?AnsiCodeTracker $underlineTracker): int
    {
        SgrCodec::parse($line, $i + 2, $end, $fgState, $bgState, $attrState);
        if (null !== $underlineTracker) {
            $underlineTracker->process(substr($line, $i, $end + 1 - $i));
            $underlineState = self::underline($underlineTracker);
        }
        if ($transparent && $bgState === $seeThrough) {
            $bgState = '';
        }

        return $end + 1;
    }

    /** Preserve border provenance when a filtered offscreen layer is composited. */
    public function copyBorderCells(self $source, int $row, int $start, int $end): void
    {
        for ($column = $start; $column < $end; ++$column) {
            $index = $row * $this->width + $column;
            if (!isset($source->coverage[$index])) {
                continue;
            }
            if (isset($source->borderCells[$index])) {
                $this->borderCells[$index] = $source->borderCells[$index];
            } else {
                unset($this->borderCells[$index]);
            }
        }
    }

    /** Only border-owned glyphs participate; ordinary text containing box glyphs is untouched. */
    public function joinStackedBorders(): void
    {
        /** @var array<int, array<int, string>> $rows */
        $rows = [];
        foreach ($this->borderCells as $index => $_) {
            if (isset(BorderJunctions::ARMS[$this->chars[$index]])) {
                $rows[intdiv($index, $this->width)][$index % $this->width] = $this->chars[$index];
            }
        }
        ksort($rows);
        foreach (array_keys($rows) as $row) {
            if (!isset($rows[$row + 1])) {
                continue;
            }
            /** @var array<int, string> $glyphs */
            $glyphs = $rows[$row];
            /** @var array<int, string> $below */
            $below = $rows[$row + 1];
            [$upper, $lower] = BorderJunctions::stackedArms($glyphs, $below);
            foreach ([$row => $upper, $row + 1 => $lower] as $at => $arms) {
                foreach ($arms as $column => $mask) {
                    if ($row + 1 !== $this->borderCells[$row * $this->width + $column][1] || $row + 1 !== $this->borderCells[($row + 1) * $this->width + $column][0]) {
                        continue;
                    }
                    $index = $at * $this->width + $column;
                    $rows[$at][$column] = $this->chars[$index] = BorderJunctions::glyphOf($mask, $this->chars[$index]);
                }
            }
        }
    }

    public function getBackgroundColor(int $row, int $column): ?Color
    {
        if ($row < 0 || $row >= $this->height || $column < 0 || $column >= $this->width) {
            return null;
        }
        $color = $this->bg[$row * $this->width + $column];
        if (str_starts_with($color, '48;2;')) {
            $channels = array_map('intval', explode(';', substr($color, 5)));

            return Color::rgb($channels[0], $channels[1], $channels[2]);
        }
        if (str_starts_with($color, '48;5;')) {
            return Color::palette((int) substr($color, 5));
        }

        return Color::fromSgrBackground((int) $color);
    }

    /**
     * Ordinary glyphs contribute their background: this buffer does not rasterize a font.
     *
     * @return array{?array{int, int, int}, ?array{int, int, int}}
     */
    public function getPaintedPixels(int $row, int $column): array
    {
        if ($row < 0 || $row >= $this->height || $column < 0 || $column >= $this->width) {
            return [null, null];
        }
        $index = $row * $this->width + $column;
        $background = $this->getBackgroundColor($row, $column);
        $foreground = null;
        $halfBlock = \in_array($this->chars[$index], ['▀', '▄'], true);
        $reverse = (bool) ($this->attrs[$index] & SgrCodec::ATTR_REVERSE);
        if ($halfBlock || $reverse) {
            $sequence = $this->fg[$index];
            if (str_starts_with($sequence, '38;2;')) {
                $channels = array_map('intval', explode(';', substr($sequence, 5)));
                $foreground = Color::rgb($channels[0], $channels[1], $channels[2]);
            } elseif (str_starts_with($sequence, '38;5;')) {
                $foreground = Color::palette((int) substr($sequence, 5));
            } else {
                $foreground = Color::fromSgrForeground((int) $sequence);
            }
        }
        if ($reverse) {
            [$foreground, $background] = [$background, $foreground];
        }
        $top = $bottom = $background;
        if ($halfBlock) {
            if ('▀' === $this->chars[$index]) {
                $top = $foreground;
            } else {
                $bottom = $foreground;
            }
        }

        return [null === $top ? null : array_values($top->toRgb()), null === $bottom ? null : array_values($bottom->toRgb())];
    }

    /**
     * Sets the background of a range, optionally recoloring its owned ink.
     *
     * @param string                         $background A background color code, like "48;2;30;30;46"
     * @param (\Closure(string):string)|null $rewrite    Rewrites the ink owned by a glyph whose center is covered
     */
    public function tint(int $row, int $col, int $columns, string $background, ?\Closure $rewrite = null): void
    {
        if ($row < 0 || $row >= $this->height) {
            return;
        }
        if (max(0, $col) < min($this->width, $col + $columns)) {
            $this->paintedRows = max($this->paintedRows, $row + 1);
        }
        for ($i = max(0, $col), $end = min($this->width, $col + $columns); $i < $end; ++$i) {
            $index = $row * $this->width + $i;
            if ($this->hasHyperlinkAnnotation($index)) {
                $this->forgetHyperlinkAnnotation($index);
                $this->links[$index] = '';
            }
            if (null !== $rewrite) {
                if (isset($this->scaledCells[$index])) {
                    $anchor = $this->scaledCells[$index];
                    $covered = $this->scaledCoverage[$anchor];
                    $scale = intdiv($covered[array_key_last($covered)], $this->width) - intdiv($anchor, $this->width) + 1;
                    $centerX = $anchor % $this->width + \count($covered) / $scale / 2;
                    $centerY = intdiv($anchor, $this->width) + $scale / 2;
                    if ($centerX >= $i && $centerX < $i + 1 && $centerY >= $row && $centerY < $row + 1) {
                        foreach (TextMarkers::scaledPayloads($this->scaledTexts[$anchor]) as [, $payload, $scale]) {
                            $this->scaledTexts[$anchor] = TextMarkers::scaled($rewrite(TextMarkers::unscaledPayload($payload)), $scale);
                        }
                    }
                } else {
                    $owner = $index;
                    while ($owner > $row * $this->width && 0 === $this->widths[$owner]) {
                        --$owner;
                    }
                    $center = $owner % $this->width + $this->widths[$owner] / 2;
                    if ($center >= $i && $center < $i + 1) {
                        $tracker = new AnsiCodeTracker();
                        $ink = $rewrite(SgrCodec::build($this->fg[$owner], $this->bg[$owner], $this->attrs[$owner], $this->underlines[$owner] ?? ''));
                        $tracker->processText(str_ends_with($ink, "\x1b[0m") ? substr($ink, 0, -4) : $ink);
                        $this->fg[$owner] = $tracker->getForeground() ?? '';
                        for ($part = 1; $part < $this->widths[$owner]; ++$part) {
                            $this->fg[$owner + $part] = $this->fg[$owner];
                        }
                        if ($this->preserveUnderlines) {
                            $this->underlines[$owner] = self::underline($tracker);
                            for ($part = 1; $part < $this->widths[$owner]; ++$part) {
                                $this->underlines[$owner + $part] = $this->underlines[$owner];
                            }
                        }
                    }
                }
            }
            $this->bg[$index] = $background;
            if ($this->trackCoverage) {
                $this->cover($row * $this->width + $i, $this->drawAlpha);
                $this->backgroundCoverage[$row * $this->width + $i] = true;
            }
        }
    }

    /**
     * Get the cursor position found during parsing, if any.
     *
     * @return array{row: int, col: int}|null
     */
    public function getCursorPosition(): ?array
    {
        if (null === $this->cursorRow || null === $this->cursorCol) {
            return null;
        }

        return ['row' => $this->cursorRow, 'col' => $this->cursorCol];
    }

    /**
     * Joins the lines of boxes on a row with those that were under them, like the border of a tab drawn over the line
     * under the tabs: each glyph takes the lines of the one under it too, then drops a line to its left or right that
     * nothing goes on with there, or that goes on in a glyph drawn in the color of its background, which shows nothing.
     *
     * @param array<int, string>   $under      The glyphs of boxes that were under the row, by column
     * @param string|null          $background The background the cells without one are drawn on, as SGR parameters
     * @param array<int, true>     $keep       The columns whose glyphs stay as they are, like the corners of the border a
     *                                         row is drawn over, unless drawn in another color, like a hidden corner under a
     *                                         side shown
     * @param array{int, int}|null $range      Exclusive horizontal bounds of the crossed border
     */
    public function joinBoxRow(int $row, array $under, ?string $background = null, array $keep = [], ?array $range = null): void
    {
        $background ??= '';
        $kept = [];
        foreach ($keep as $col => $_) {
            $kept[$col] = $this->fg[$row * $this->width + $col] ?? null;
        }
        $arms = BorderJunctions::ARMS;
        $offset = $row * $this->width;
        [$left, $right] = null === $range ? [0, $this->width] : [max(0, $range[0]), min($this->width, $range[1])];
        // The lines each cell shows: none for a glyph in the color of its background
        $shown = [];
        $joined = [];
        for ($col = $left; $col < $right; ++$col) {
            $idx = $offset + $col;
            $glyph = $this->chars[$idx];
            if (!isset($arms[$glyph])) {
                continue;
            }
            $joined[$col] = $arms[$glyph] | (isset($under[$col], $arms[$under[$col]]) ? $arms[$under[$col]] : 0);
            $shown[$col] = !self::sameColor($this->fg[$idx], '' !== $this->bg[$idx] ? $this->bg[$idx] : $background);
            // A corner drawn in the color of a hidden side, under a side shown: in the color of that side, which goes
            // down to the line, like CSS splits a corner between its sides
            $above = $idx - $this->width;
            if (!$shown[$col] && $row > 0 && 0 !== ($arms[$glyph] & 0b1000) && 0 !== (($arms[$this->chars[$above]] ?? 0) & 0b100) && !self::sameColor($this->fg[$above], '' !== $this->bg[$above] ? $this->bg[$above] : $background)) {
                $this->fg[$idx] = $this->fg[$above];
                $shown[$col] = true;
            }
        }
        foreach ($joined as $col => $lines) {
            if (isset($kept[$col]) && $kept[$col] === $this->fg[$offset + $col]) {
                continue;
            }
            // Drawn in the color of its background, it shows nothing: a space, which shows nothing without colors too
            if (!$shown[$col]) {
                $this->chars[$offset + $col] = ' ';
                continue;
            }
            if (!($shown[$col - 1] ?? false) || 0 === (($joined[$col - 1] ?? 0) & 0b1)) {
                $lines &= ~0b10;
            }
            if (!($shown[$col + 1] ?? false) || 0 === (($joined[$col + 1] ?? 0) & 0b10)) {
                $lines &= ~0b1;
            }
            // A line going one way only is drawn across the cell
            $lines = match ($lines) {
                0b1000, 0b100 => 0b1100,
                0b10, 0b1 => 0b11,
                default => $lines,
            };
            if (false !== $glyph = array_search($lines, $arms, true)) {
                $this->chars[$offset + $col] = $glyph;
            }
        }
    }

    /**
     * Serialize the buffer back to ANSI-formatted strings.
     *
     * Produces optimized output: only emits SGR changes when the style
     * actually changes between cells.
     *
     * Rows outside the given range are left empty, for callers that only keep some rows.
     *
     * @return string[]
     */
    public function toLines(int $from = 0, ?int $to = null): array
    {
        $lines = [];
        $width = $this->width;
        $chars = $this->chars;
        $widths = $this->widths;
        $fg = $this->fg;
        $bg = $this->bg;
        $attrs = $this->attrs;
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
                $cellUnderline = $this->underlines[$idx] ?? '';
                // Emit SGR change if needed
                if ($cellFg !== $currentFg || $cellBg !== $currentBg || $cellAttrs !== $currentAttrs || $cellUnderline !== $currentUnderline) {
                    $line .= SgrCodec::build($cellFg, $cellBg, $cellAttrs, $cellUnderline);
                    $currentFg = $cellFg;
                    $currentBg = $cellBg;
                    $currentAttrs = $cellAttrs;
                    $currentUnderline = $cellUnderline;
                }
                if ($this->links[$idx] !== $currentLink) {
                    $currentLink = $this->links[$idx];
                    $line .= "\x1b]8;".('' === $currentLink ? ';' : $currentLink)."\x07";
                }
                if (isset($this->scaledTexts[$idx])) {
                    $line .= $this->scaledTexts[$idx];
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

    private function clearScaledTextAt(int $index): void
    {
        if (!isset($this->scaledCells[$index])) {
            return;
        }
        $anchor = $this->scaledCells[$index];
        foreach ($this->scaledCoverage[$anchor] as $cell) {
            unset($this->scaledCells[$cell]);
        }
        unset($this->scaledTexts[$anchor], $this->scaledCoverage[$anchor]);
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
            if ($this->hasHyperlinkAnnotation($rowOffset + $c)) {
                $this->forgetHyperlinkAnnotation($rowOffset + $c);
                $this->links[$rowOffset + $c] = '';
            }
            $this->chars[$rowOffset + $c] = ' ';
            $this->widths[$rowOffset + $c] = 1;
        }
    }

    private function cover(int $index, float $alpha): void
    {
        if ($alpha > 0) {
            $this->coverage[$index] = $alpha + ($this->coverage[$index] ?? 0.0) * (1 - $alpha);
        }
    }

    private function hasHyperlinkAnnotation(int $index): bool
    {
        return '' !== $this->hyperlinkAnnotations && 0 !== (\ord($this->hyperlinkAnnotations[intdiv($index, 8)]) & (1 << ($index % 8)));
    }

    private function forgetHyperlinkAnnotation(int $index): void
    {
        if ('' !== $this->hyperlinkAnnotations) {
            $byte = intdiv($index, 8);
            $bits = \ord($this->hyperlinkAnnotations[$byte]);
            $this->hyperlinkAnnotations[$byte] = \chr($bits & (255 ^ (1 << ($index % 8))));
        }
    }

    private static function underline(AnsiCodeTracker $tracker): string
    {
        preg_match('/\x1b\[([0-9;:]*)m/', $tracker->getActiveCodes(), $match);
        $parameters = explode(';', $match[1] ?? '');
        $underline = [];
        for ($index = 0; $index < \count($parameters); ++$index) {
            $parameter = $parameters[$index];
            if (str_starts_with($parameter, '4:')) {
                $underline[] = $parameter;
            } elseif (\in_array($parameter, ['38', '48', '58'], true)) {
                $length = '2' === ($parameters[$index + 1] ?? '') ? 5 : 3;
                if ('58' === $parameter) {
                    $underline[] = implode(';', \array_slice($parameters, $index, $length));
                }
                $index += $length - 1;
            }
        }

        return implode(';', $underline);
    }

    /**
     * Whether a foreground and a background SGR state are the same color, like white on white.
     */
    private static function sameColor(string $fg, string $bg): bool
    {
        if ('' === $fg || '' === $bg) {
            return false;
        }
        if (str_starts_with($fg, '38;') && str_starts_with($bg, '48;')) {
            return substr($fg, 3) === substr($bg, 3);
        }

        return is_numeric($fg) && is_numeric($bg) && (int) $fg + 10 === (int) $bg;
    }
}
