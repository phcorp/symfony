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

use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\CellBuffer as Cells;
use Symfony\Component\Tui\Render\SgrCodec;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\TuiHtml\Exception\InvalidArgumentException;
use Symfony\Component\TuiHtml\Exception\UnexpectedValueException;
use Symfony\Component\TuiHtml\Internal\BorderJunctions;
use Symfony\Component\TuiHtml\Internal\TextMarkers;

/**
 * The cells a display list is painted in: a grid of terminal cells, with what painting a page needs besides it, the
 * coverage of translucent layers, the cells of borders and the extents of their boxes, text drawn at a larger scale,
 * the links of image maps and the rows painted.
 *
 * @internal
 */
final class CellBuffer
{
    private Cells $cells;
    /** @var array<int, array{int, int, 2?: int, 3?: int}> Final border cells and the extent of their drawing operation */
    private array $borderCells = [];
    /** @var array<int, float> The alpha each painted cell is covered with, by cell index (row * width + column) */
    private array $coverage = [];
    /** @var array<int, true> The cells whose background was painted */
    private array $backgroundCoverage = [];
    /** @var list<array<int, float>> */
    private array $coverageGroups = [];
    private float $drawAlpha = 1.0;
    private int $paintedRows = 0;
    /** A bit by cell, set for the links of image maps, metadata kept whatever paints them */
    private string $hyperlinkAnnotations = '';
    /** @var array<int, string> Scaled glyph markers, anchored at their first reserved cell */
    private array $scaledTexts = [];
    /** @var array<int, list<int>> The cells reserved by each scaled glyph */
    private array $scaledCoverage = [];
    /** @var array<int, int> Scaled glyph owning a reserved cell */
    private array $scaledCells = [];
    /** Reads the colors of a tinted glyph back */
    private ?Cells $ink = null;
    /** @var array<int, true> The rows whose cells were written, tinted or linked, which {@see release()} blanks */
    private array $changedRows = [];

    /**
     * @param Cells|null $cells Blank cells to paint in, as {@see release()} returns them, instead of new ones
     */
    public function __construct(private readonly int $width, private readonly int $height, private readonly bool $trackCoverage = false, ?Cells $cells = null)
    {
        if ($width < 1 || $height < 1) {
            throw new InvalidArgumentException(\sprintf('CellBuffer dimensions must be at least 1x1, got %dx%d.', $width, $height));
        }
        if (null !== $cells && ($cells->getWidth() !== $width || $cells->getHeight() !== $height)) {
            throw new InvalidArgumentException(\sprintf('The cells reused must be %dx%d, got %dx%d.', $width, $height, $cells->getWidth(), $cells->getHeight()));
        }
        $this->cells = $cells ?? new Cells($width, $height);
    }

    /**
     * Blanks the rows painted and gives the cells back, for another buffer of the same size to paint in: filling the
     * cells of a page costs much more than blanking the few rows an offscreen layer paints. The buffer must not be
     * used any more.
     */
    public function release(): Cells
    {
        $blank = str_repeat(' ', $this->width);
        foreach ($this->changedRows as $row => $_) {
            $this->cells->writeAnsiLines([$blank], $row);
        }
        $this->cells->clearCursorPosition();
        $this->changedRows = [];

        return $this->cells;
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
            // Blank cells on their backgrounds
            $blank = '';
            for ($x = $column; $x < $column + $columns; ++$x) {
                $background = $this->cells->getCell($y, $x)['background'];
                $blank .= "\x1b[0".('' === $background ? '' : ';'.$background).'m ';
            }
            $this->write($blank, $y, $column, false, null, false);
            for ($x = $column; $x < $column + $columns; ++$x) {
                $cells[] = $y * $this->width + $x;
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
            $cell = $this->cells->getCell($row = intdiv($index, $this->width), $column = $index % $this->width);
            if (0 === $cell['width']) {
                continue;
            }
            yield [
                'row' => $row,
                'column' => $column,
                'text' => $cell['char'],
                'width' => $cell['width'],
                'foreground' => $cell['foreground'],
                'background' => $cell['background'],
                'attributes' => $cell['attributes'],
                'link' => $cell['link'],
                'underline' => $cell['underline'],
                'alpha' => $alpha,
                'scaled' => isset($this->scaledCells[$index]),
                'background-covered' => isset($this->backgroundCoverage[$index]),
            ];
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

    /**
     * @return array{shape: 'block'|'underline'|'bar', blink: bool, color: string|null}
     */
    public function getCursorAppearance(): array
    {
        $cursor = $this->cells->getCursorPosition();
        if (null === $cursor) {
            return ['shape' => 'block', 'blink' => true, 'color' => null];
        }

        return ['shape' => match ($cursor['shape']) {
            3, 4 => 'underline', 5, 6 => 'bar', default => 'block',
        }, 'blink' => 0 !== $cursor['shape'] % 2, 'color' => $cursor['color']];
    }

    /**
     * @param string $link OSC 8 parameters and URI, separated by a semicolon
     */
    public function setHyperlink(int $row, int $column, string $link): void
    {
        $this->changedRows[$row] = true;
        $width = $this->cells->getCell($row, $column)['width'] ?? 0;
        for ($offset = 0, $width = min($width, $this->width - $column); $offset < $width; ++$offset) {
            $this->cells->setCell($row, $column + $offset, link: $link);
            if ('' === $this->hyperlinkAnnotations) {
                $this->hyperlinkAnnotations = str_repeat("\0", intdiv($this->width * $this->height + 7, 8));
            }
            $index = $row * $this->width + $column + $offset;
            $byte = intdiv($index, 8);
            $bits = \ord($this->hyperlinkAnnotations[$byte]);
            $this->hyperlinkAnnotations[$byte] = \chr($bits | (1 << ($index % 8)));
        }
        if ('' !== $link && $width > 0) {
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
                $cell = $this->cells->getCell(intdiv($index, $this->width), $index % $this->width);
                if (null !== $cell && $cell['width'] > 0) {
                    yield ['row' => intdiv($index, $this->width), 'column' => $index % $this->width, 'link' => $cell['link']];
                }
            }
        }
    }

    /**
     * The rows where scaled glyphs are anchored.
     *
     * @return list<int>
     */
    public function getScaledTextRows(): array
    {
        $rows = [];
        foreach ($this->scaledTexts as $anchor => $_) {
            $rows[] = intdiv($anchor, $this->width);
        }

        return $rows;
    }

    public function getPaintedRows(): int
    {
        return max($this->paintedRows, ($this->cells->getCursorPosition()['row'] ?? -1) + 1);
    }

    public function getHeight(): int
    {
        return $this->height;
    }

    /**
     * Write ANSI-formatted lines into the buffer at the given position, see {@see Cells::writeAnsiLines()}.
     *
     * @param array<int, string>                     $lines
     * @param array{int, int, 2?: int, 3?: int}|null $border Border operation extent, with optional horizontal bounds
     */
    public function writeAnsiLines(array $lines, int $startRow = 0, int $startCol = 0, bool $transparent = false, ?array $border = null): void
    {
        $startCol = max(0, $startCol);
        foreach ($lines as $lineIndex => $line) {
            $row = $startRow + $lineIndex;
            if ($row >= 0 && $row < $this->height) {
                [$under, $spans] = $this->bordersUnder($line, $row, $startCol);
                $this->write($line, $row, $startCol, $transparent, $border);
                if ($under) {
                    $this->rejoinCrossedBorders($row, $under, $spans);
                }
            }
        }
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
            $glyph = $this->cells->getCell($row = intdiv($index, $this->width), $column = $index % $this->width)['char'];
            if (isset(BorderJunctions::ARMS[$glyph])) {
                $rows[$row][$column] = $glyph;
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
                    $rows[$at][$column] = $glyph = BorderJunctions::glyphOf($mask, $this->cells->getCell($at, $column)['char']);
                    $this->cells->setCell($at, $column, $glyph);
                }
            }
        }
    }

    public function getBackgroundColor(int $row, int $column): ?Color
    {
        $color = $this->cells->getCell($row, $column)['background'] ?? null;
        if (null === $color) {
            return null;
        }
        if (str_starts_with($color, '48;2;')) {
            $channels = \array_map('intval', explode(';', substr($color, 5)));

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
        $cell = $this->cells->getCell($row, $column);
        if (null === $cell) {
            return [null, null];
        }
        $background = $this->getBackgroundColor($row, $column);
        $foreground = null;
        $halfBlock = \in_array($cell['char'], ['▀', '▄'], true);
        $reverse = (bool) ($cell['attributes'] & SgrCodec::ATTR_REVERSE);
        if ($halfBlock || $reverse) {
            $sequence = $cell['foreground'];
            if (str_starts_with($sequence, '38;2;')) {
                $channels = \array_map('intval', explode(';', substr($sequence, 5)));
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
            if ('▀' === $cell['char']) {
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
            $this->changedRows[$row] = true;
        }
        for ($i = max(0, $col), $end = min($this->width, $col + $columns); $i < $end; ++$i) {
            $index = $row * $this->width + $i;
            if ($this->hasHyperlinkAnnotation($index)) {
                $this->forgetHyperlinkAnnotation($index);
                $this->cells->setCell($row, $i, link: '');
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
                    $owner = $i;
                    $cell = $this->cells->getCell($row, $owner);
                    while ($owner > 0 && 0 === $cell['width']) {
                        $cell = $this->cells->getCell($row, --$owner);
                    }
                    $center = $owner + $cell['width'] / 2;
                    if ($center >= $i && $center < $i + 1) {
                        $ink = $rewrite(SgrCodec::build($cell['foreground'], $cell['background'], $cell['attributes'], $cell['underline']));
                        // The colors the rewritten ink draws a character in
                        $this->ink ??= new Cells(1, 1);
                        $this->ink->writeAnsiLines([(str_ends_with($ink, "\x1b[0m") ? substr($ink, 0, -4) : $ink).' ']);
                        $inked = $this->ink->getCell(0, 0);
                        for ($part = 0; $part < max(1, $cell['width']); ++$part) {
                            $this->cells->setCell($row, $owner + $part, foreground: $inked['foreground'], underline: $inked['underline']);
                        }
                    }
                }
            }
            $this->cells->setCell($row, $i, background: $background);
            if ($this->trackCoverage) {
                $this->cover($index, $this->drawAlpha);
                $this->backgroundCoverage[$index] = true;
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
        $cursor = $this->cells->getCursorPosition();

        return null === $cursor ? null : ['row' => $cursor['row'], 'col' => $cursor['col']];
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
            $kept[$col] = $this->cells->getCell($row, $col)['foreground'] ?? null;
        }
        $arms = BorderJunctions::ARMS;
        [$left, $right] = null === $range ? [0, $this->width] : [max(0, $range[0]), min($this->width, $range[1])];
        // The lines each cell shows: none for a glyph in the color of its background
        $shown = [];
        $joined = [];
        for ($col = $left; $col < $right; ++$col) {
            $cell = $this->cells->getCell($row, $col);
            $glyph = $cell['char'];
            if (!isset($arms[$glyph])) {
                continue;
            }
            $joined[$col] = $arms[$glyph] | (isset($under[$col], $arms[$under[$col]]) ? $arms[$under[$col]] : 0);
            $shown[$col] = !self::sameColor($cell['foreground'], '' !== $cell['background'] ? $cell['background'] : $background);
            // A corner drawn in the color of a hidden side, under a side shown: in the color of that side, which goes
            // down to the line, like CSS splits a corner between its sides
            $above = $this->cells->getCell($row - 1, $col);
            if (!$shown[$col] && null !== $above && 0 !== ($arms[$glyph] & 0b1000) && 0 !== (($arms[$above['char']] ?? 0) & 0b100) && !self::sameColor($above['foreground'], '' !== $above['background'] ? $above['background'] : $background)) {
                $this->cells->setCell($row, $col, foreground: $above['foreground']);
                $shown[$col] = true;
            }
        }
        foreach ($joined as $col => $lines) {
            if (isset($kept[$col]) && $kept[$col] === $this->cells->getCell($row, $col)['foreground']) {
                continue;
            }
            // Drawn in the color of its background, it shows nothing: a space, which shows nothing without colors too
            if (!$shown[$col]) {
                $this->cells->setCell($row, $col, ' ');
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
                $this->cells->setCell($row, $col, $glyph);
            }
        }
    }

    /**
     * Serialize the buffer back to ANSI-formatted strings, see {@see Cells::toLines()}.
     *
     * Rows outside the given range are left empty, for callers that only keep some rows.
     *
     * @return string[]
     */
    public function toLines(int $from = 0, ?int $to = null): array
    {
        return $this->cells->toLines($from, $to, $this->scaledTexts);
    }

    /**
     * Writes a line in the cells, then keeps what was painted: the cells covered, those of a border, the scaled text
     * and links of image maps written over.
     *
     * @param array{int, int, 2?: int, 3?: int}|null $border
     * @param bool                                   $coverBackground Whether the backgrounds written count as painted
     */
    private function write(string $line, int $row, int $startCol, bool $transparent, ?array $border, bool $coverBackground = true): void
    {
        // The image map links of the wide characters the line can reach, which a character written over half of one blanks
        $wide = [];
        if ('' !== $this->hyperlinkAnnotations) {
            for ($column = max(0, $startCol - 1), $end = min($this->width, $startCol + AnsiUtils::TAB_WIDTH * \strlen($line) + 1); $column < $end; ++$column) {
                if ($this->hasHyperlinkAnnotation($row * $this->width + $column) && 1 !== $this->cells->getCell($row, $column)['width']) {
                    $wide[] = $column;
                }
            }
        }
        $written = [];
        $this->cells->writeAnsiLines([$line], $row, $startCol, $transparent, $written);
        if (!$written) {
            return;
        }
        $this->paintedRows = max($this->paintedRows, $row + 1);
        $this->changedRows[$row] = true;
        if ($this->scaledCells || $this->trackCoverage || null !== $border || $this->borderCells || '' !== $this->hyperlinkAnnotations) {
            foreach ($written as $index => $background) {
                if ($this->scaledCells) {
                    $this->clearScaledTextAt($index);
                }
                if ($this->trackCoverage) {
                    $this->cover($index, $this->drawAlpha);
                    if ($background && $coverBackground) {
                        $this->backgroundCoverage[$index] = true;
                    }
                }
                if (null !== $border) {
                    $this->borderCells[$index] = $border;
                } else {
                    unset($this->borderCells[$index]);
                }
                $this->forgetHyperlinkAnnotation($index);
            }
        }
        // A link of an image map on a cell blanked goes with the character
        foreach ($wide as $column) {
            if (!isset($written[$row * $this->width + $column]) && 1 === $this->cells->getCell($row, $column)['width']) {
                $this->forgetHyperlinkAnnotation($row * $this->width + $column);
                $this->cells->setCell($row, $column, link: '');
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
                    $under[$column] = [$this->cells->getCell($row, $column)['char'], $this->borderCells[$index]];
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
            if ($glyph !== $this->cells->getCell($row, $column)['char'] || $span !== ($this->borderCells[$row * $width + $column] ?? null)) {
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
            $this->joinBoxRow($row, \array_map(static fn (array $cell): string => $cell[0], $under), null, $keep, [$left, $right]);
        }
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
