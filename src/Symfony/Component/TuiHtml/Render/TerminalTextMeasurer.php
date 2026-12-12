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

use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\InitialLetterTextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\Tui\Widget\Figlet\FigletFont;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;
use Symfony\Component\TuiHtml\Exception\InvalidArgumentException;
use Symfony\Component\TuiHtml\Internal\FigletText;
use Symfony\Component\TuiHtml\Internal\FontFamilies;
use Symfony\Component\TuiHtml\Internal\TerminalSpacing;
use Symfony\Component\TuiHtml\Internal\TerminalTypography;
use Symfony\Component\TuiHtml\Internal\TextSize;

/**
 * @experimental
 */
final class TerminalTextMeasurer implements TextRunMeasurerInterface, InitialLetterTextMeasurerInterface
{
    /** @var array<string, FigletFont|null> */
    private array $resolvedFonts = [];
    private bool $fontTrackingOverflow = false;
    /** @var array<string, FigletFont|null> */
    private array $frameFonts = [];

    public function __construct(public readonly float $cellWidth = 8.0, public readonly float $cellHeight = 16.0, public readonly bool $textSizing = false, private FontRegistry $fontRegistry = new FontRegistry())
    {
        if (!is_finite($cellWidth) || !is_finite($cellHeight) || $cellWidth <= 0 || $cellHeight <= 0) {
            throw new InvalidArgumentException('Cell dimensions must be finite and positive.');
        }
    }

    public function withTextSizing(bool $enabled = true): self
    {
        return $enabled === $this->textSizing ? $this : new self($this->cellWidth, $this->cellHeight, $enabled, $this->fontRegistry);
    }

    /** @internal Call only on a widget-owned measurement provider. */
    public function prepareFontRegistry(FontRegistry $registry): self
    {
        if ($this->fontsChanged($registry)) {
            return new self($this->cellWidth, $this->cellHeight, $this->textSizing, $registry);
        }
        $this->fontRegistry = $registry;

        return $this;
    }

    /** @internal Shares the measured native font with the terminal painter. */
    public function getFigletFont(string $families): ?FigletFont
    {
        if (\array_key_exists($families, $this->resolvedFonts)) {
            return $this->resolvedFonts[$families];
        }
        $track = !$this->fontTrackingOverflow && \strlen($families) <= 1024 && \count($this->resolvedFonts) < 128;
        $key = null;
        if (!$track) {
            $this->fontTrackingOverflow = true;
            $key = hash('sha256', $families);
            if (\array_key_exists($key, $this->frameFonts)) {
                return $this->frameFonts[$key];
            }
        }
        $name = FontFamilies::first($this->fontRegistry, $families);
        $font = null === $name ? null : $this->fontRegistry->get($name);
        if ($track) {
            $this->resolvedFonts[$families] = $font;
        } else {
            $this->frameFonts[$key] = $font;
        }

        return $font;
    }

    public function fitInitialLetter(FontStyle $font, float $capHeight): FontStyle
    {
        if (!is_finite($capHeight) || $capHeight < 0) {
            throw new InvalidArgumentException('Requested capital height must be finite and non-negative.');
        }
        $family = $font->family;
        $figlet = $this->getFigletFont($family);
        if (null === $figlet) {
            $rows = round($capHeight / $this->cellHeight);
            $family = match (true) {
                $rows >= 6 => 'big',
                $rows >= 5 => 'standard',
                $rows >= 4 => 'small',
                $rows >= 3 => 'mini',
                default => $family,
            };
            $figlet = $this->getFigletFont($family);
        }

        return new FontStyle($family, $font->size, (null !== $figlet ? $figlet->getHeight() : 1) * $this->cellHeight, $font->weight, $font->direction, $font->style, $font->letterSpacing, $font->wordSpacing, $font->variantCaps, $font->variantNumeric, $font->variantPosition);
    }

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        $typography = null;
        if ('normal' !== $font->variantCaps || 'normal' !== $font->variantNumeric || 'normal' !== $font->variantPosition) {
            $typography = TerminalTypography::apply($text, $font);
            $text = $typography['text'];
        }
        $sourceMap = $typography['boundaries'] ?? null;
        $atomic = $typography['atomic'] ?? null;
        $letters = $font->letterSpacing > 0 ? TerminalSpacing::cells($font->letterSpacing, $this->cellWidth) : 0;
        $words = $font->wordSpacing > 0 ? TerminalSpacing::cells($font->wordSpacing, $this->cellWidth) : 0;
        if (null !== $figlet = $this->getFigletFont($font->family)) {
            $scale = $this->textSizing ? TextSize::scale($font->size) : 1;
            $order = $this->visualOrder($text, $font->direction);
            $visual = null === $order ? $text : Bidi::reorderLine($text, $order[2]);
            $advances = [];
            [$letters, $words] = FigletText::spacing($figlet, $visual, $letters, $words);
            $rows = FigletText::render($figlet, $visual, $letters, $words, false, $advances);
            $width = $rows ? max(array_map(AnsiUtils::visibleWidth(...), $rows)) * $this->cellWidth * $scale : 0.0;
            $positions = array_map(fn (int $advance): float => $advance * $this->cellWidth * $scale, $advances);
            if (null !== $order) {
                if (\count($advances) === \count($order[0]) + 1) {
                    $positions = array_fill(0, \count($order[1]) + 1, null);
                    foreach ($order[0] as $visualIndex => $logical) {
                        $positions[$logical] = $advances[$visualIndex] * $this->cellWidth * $scale;
                    }
                    $positions[\count($order[1])] = $width;
                    for ($index = \count($order[1]) - 1; $index >= 0; --$index) {
                        $positions[$index] ??= $positions[$index + 1];
                    }
                } else {
                    $positions = null;
                }
            }
            if (null !== $positions && null !== $sourceMap) {
                $positions = array_map(static fn (int $boundary): float => $positions[$boundary], $sourceMap);
            }
            $ascent = $figlet->getBaseline() * $this->cellHeight * $scale;
            $descent = ($figlet->getHeight() - $figlet->getBaseline()) * $this->cellHeight * $scale;

            return new TextMetrics($width, $ascent, $descent, $positions, $atomic, $ascent + $descent, null, $ascent, $this->inkBounds($rows, $scale, $figlet->getBaseline()));
        }
        if ('' !== $text && ($letters > 0 || $words > 0)) {
            $scale = $this->textSizing ? TextSize::scale($font->size) : 1;
            $cellWidth = $this->cellWidth * $scale;
            if ('rtl' !== $font->direction && floor($cellWidth) === $cellWidth && null !== $spaced = TerminalSpacing::advances($text, $letters, $words)) {
                $cellHeight = $this->cellHeight * $scale;
                $advances = array_map(static fn (int $boundary): float => $boundary * $cellWidth, $spaced['boundaries']);
                if (null !== $sourceMap) {
                    $advances = array_map(static fn (int $boundary): float => $advances[$boundary], $sourceMap);
                }

                return new TextMetrics($spaced['length'] * $cellWidth, $cellHeight * 0.8, $cellHeight * 0.2, $advances, $atomic, $cellHeight, null, $cellHeight * 0.8);
            }
            $expanded = TerminalSpacing::expand($text, $letters, $words);
            $metrics = $this->measure($expanded['text'], new FontStyle($font->family, $font->size, $font->lineHeight, $font->weight, $font->direction, $font->style));
            $positions = $metrics->caretPositions;
            if (null === $positions) {
                $positions = [0.0];
                $advance = 0.0;
                $scale = $this->textSizing ? TextSize::scale($font->size) : 1;
                foreach (grapheme_str_split($expanded['text']) ?: [] as $grapheme) {
                    $advance += AnsiUtils::visibleWidth($grapheme) * $this->cellWidth * $scale;
                    $positions[] = $advance;
                }
            }

            $advances = array_map(static fn (int $boundary): float => $positions[$boundary], $expanded['boundaries']);
            if (null !== $sourceMap) {
                $advances = array_map(static fn (int $boundary): float => $advances[$boundary], $sourceMap);
            }

            return new TextMetrics($metrics->width, $metrics->ascent, $metrics->descent, $advances, $atomic, $metrics->normalLineHeight, null, $metrics->capHeight, $metrics->inkBounds);
        }
        $scale = $this->textSizing ? TextSize::scale($font->size) : 1;
        $cellWidth = $this->cellWidth * $scale;
        $cellHeight = $this->cellHeight * $scale;
        $width = AnsiUtils::visibleWidth($text) * $cellWidth;
        $positions = null;
        if (null !== $order = $this->visualOrder($text, $font->direction)) {
            [$indices, $graphemes] = $order;
            $positions = array_fill(0, \count($graphemes) + 1, null);
            $offset = 0.0;
            foreach ($indices as $index) {
                $positions[$index] = $offset;
                $offset += AnsiUtils::visibleWidth($graphemes[$index]) * $cellWidth;
            }
            $positions[\count($graphemes)] = $width;
            // Removed directional controls carry a marker to the next logical glyph, just as Tui does.
            for ($index = \count($graphemes) - 1; $index >= 0; --$index) {
                $positions[$index] ??= $positions[$index + 1];
            }
        }

        if (null !== $sourceMap) {
            if (null === $positions) {
                $positions = [0.0];
                $advance = 0.0;
                foreach (grapheme_str_split($text) ?: [] as $grapheme) {
                    $advance += AnsiUtils::visibleWidth($grapheme) * $cellWidth;
                    $positions[] = $advance;
                }
            }
            $mapped = [];
            foreach ($sourceMap as $boundary) {
                $mapped[] = $positions[$boundary];
            }
            $positions = $mapped;
        }

        return new TextMetrics($width, $cellHeight * 0.8, $cellHeight * 0.2, $positions, $atomic, $cellHeight, null, $cellHeight * 0.8);
    }

    public function measureRun(string $text, FontStyle $font): TextMetrics
    {
        $metrics = $this->measure($text, $font);
        $scale = $this->textSizing ? TextSize::scale($font->size) : 1;
        $cellWidth = $this->cellWidth * $scale;
        $positions = $metrics->caretPositions;
        if (null === $positions) {
            if (preg_match('/^[\x20-\x7E]*$/D', $text)) {
                $positions = array_map(static fn (int $index): float => $index * $cellWidth, range(0, \strlen($text)));
            } else {
                $positions = [0.0];
                $offset = 0.0;
                foreach (AnsiUtils::walkCells($text) as $cell) {
                    if (false === $count = preg_match_all('/\X/u', $cell['text'])) {
                        return $metrics;
                    }
                    for ($index = 0; $index < $count; ++$index) {
                        $positions[] = $offset + ($index === $count - 1 ? $cell['width'] * $cellWidth : 0.0);
                    }
                    $offset += $cell['width'] * $cellWidth;
                }
            }
        }
        if (false === $count = preg_match_all('/\X/u', $text)) {
            return $metrics;
        }
        if (str_contains($text, "\x1b")) {
            $clusters = $this->escapedGlyphClusters($text, $font);

            return new TextMetrics($metrics->width, $metrics->ascent, $metrics->descent, $metrics->caretPositions, $metrics->atomicClusterBoundaries, $metrics->normalLineHeight, $clusters, $metrics->capHeight, $metrics->inkBounds);
        }
        $order = $this->visualOrder($text, $font->direction);
        $levels = $order[3] ?? null;
        $spacingFont = null;
        if ($font->letterSpacing > 0 && TerminalSpacing::cells($font->letterSpacing, $this->cellWidth) > 0) {
            $spacingFont = new FontStyle($font->family, $font->size, $font->lineHeight, $font->weight, $font->direction, $font->style, 0.0, 0.0, $font->variantCaps, $font->variantNumeric, $font->variantPosition);
            preg_match_all('/\X/u', $text, $sourceMatches);
        }
        $visible = [];
        $source = 0;
        foreach (AnsiUtils::walkCells($text) as $cell) {
            $length = preg_match_all('/\X/u', $cell['text']);
            if ($cell['width'] > 0) {
                for ($index = 0; $index < $length; ++$index) {
                    $visible[$source + $index] = true;
                }
            }
            $source += $length;
        }
        $boundaries = $metrics->atomicClusterBoundaries ?? range(0, $count);
        if ($boundaries[\count($boundaries) - 1] !== $count) {
            $boundaries[] = $count;
        }
        $visual = array_values(array_unique([...$positions, $metrics->width], \SORT_REGULAR));
        sort($visual, \SORT_NUMERIC);
        $clusters = [];
        for ($index = 0; $index + 1 < \count($boundaries); ++$index) {
            $start = $boundaries[$index];
            $end = $boundaries[$index + 1];
            $drawn = null;
            for ($source = $start; $source < $end; ++$source) {
                if (isset($visible[$source])) {
                    $drawn = $source;
                    break;
                }
            }
            if (null === $drawn || !isset($positions[$start])) {
                continue;
            }
            $left = (float) $positions[$start];
            $low = 0;
            $high = \count($visual);
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                if ($visual[$middle] <= $left) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                }
            }
            $width = max(0.0, ($visual[$low] ?? $metrics->width) - $left);
            if (null !== $spacingFont) {
                $unit = implode('', \array_slice($sourceMatches[0], $start, $end - $start));
                $width = $this->measure($unit, $spacingFont)->width;
            }
            $cluster = ['start' => $start, 'end' => $end, 'bounds' => new Rect($left, 0.0, $width, $font->lineHeight)];
            if (Bidi::isAvailable()) {
                $cluster['direction'] = (($levels[$drawn] ?? 0) & 1) ? 'rtl' : 'ltr';
            }
            $clusters[] = $cluster;
        }

        return new TextMetrics($metrics->width, $metrics->ascent, $metrics->descent, $metrics->caretPositions, $metrics->atomicClusterBoundaries, $metrics->normalLineHeight, $clusters, $metrics->capHeight, $metrics->inkBounds);
    }

    private function escapedGlyphClusters(string $text, FontStyle $font): array
    {
        $plain = '';
        $spans = [];
        $sourceOffset = 0;
        foreach (AnsiUtils::walkCells($text) as $cell) {
            $length = \strlen($cell['text']);
            if (!str_starts_with($cell['text'], "\x1b")) {
                $plainOffset = \strlen($plain);
                $last = \count($spans) - 1;
                if ($last >= 0 && $spans[$last][2] + $spans[$last][1] - $spans[$last][0] === $sourceOffset) {
                    $spans[$last][1] += $length;
                } else {
                    $spans[] = [$plainOffset, $plainOffset + $length, $sourceOffset];
                }
                $plain .= $cell['text'];
            }
            $sourceOffset += $length;
        }
        if ('' === $plain) {
            return [];
        }
        preg_match_all('/\X/u', $plain, $plainMatches, \PREG_OFFSET_CAPTURE);
        preg_match_all('/\X/u', $text, $sourceMatches, \PREG_OFFSET_CAPTURE);
        $plainOffsets = array_column($plainMatches[0], 1);
        $plainOffsets[] = \strlen($plain);
        $sourceOffsets = array_column($sourceMatches[0], 1);
        $sourceOffsets[] = \strlen($text);
        $clusters = [];
        $spanIndex = 0;
        $sourceIndex = 0;
        foreach ($this->measureRun($plain, $font)->glyphClusters ?? [] as $cluster) {
            $startByte = $plainOffsets[$cluster['start']];
            $endByte = $plainOffsets[$cluster['end']];
            while ($spans[$spanIndex][1] <= $startByte) {
                ++$spanIndex;
            }
            $sourceStart = $spans[$spanIndex][2] + $startByte - $spans[$spanIndex][0];
            while ($spans[$spanIndex][1] < $endByte) {
                ++$spanIndex;
            }
            $sourceEnd = $spans[$spanIndex][2] + $endByte - $spans[$spanIndex][0];
            while ($sourceOffsets[$sourceIndex + 1] <= $sourceStart) {
                ++$sourceIndex;
            }
            $start = $sourceIndex;
            while ($sourceOffsets[$sourceIndex] < $sourceEnd) {
                ++$sourceIndex;
            }
            $mapped = ['start' => $start, 'end' => $sourceIndex, 'bounds' => $cluster['bounds']];
            if (isset($cluster['direction'])) {
                $mapped['direction'] = $cluster['direction'];
            }
            $clusters[] = $mapped;
        }

        return $clusters;
    }

    /** @return array{list<int>, list<string>, int, list<int>}|null */
    private function visualOrder(string $text, string $direction): ?array
    {
        $bidi = Bidi::isAvailable();
        $level = 'rtl' === $direction ? 1 : ('auto' === $direction && $bidi ? Bidi::direction($text) ?? 0 : 0);
        if ('' === $text || !$bidi || !Bidi::needsReordering($text, $level)) {
            return null;
        }
        $classes = ['L', 'R', 'EN', 'ES', 'ET', 'AN', 'CS', 'B', 'S', 'WS', 'ON', 'LRE', 'LRO', 'AL', 'RLE', 'RLO', 'PDF', 'NSM', 'BN', 'FSI', 'LRI', 'RLI', 'PDI'];
        $graphemes = grapheme_str_split($text) ?: [];
        $types = array_map(static fn (string $grapheme): string => $classes[\IntlChar::charDirection(mb_ord($grapheme) ?: 0)] ?? 'L', $graphemes);
        $levels = Bidi::resolveLevels($types, $level, $graphemes);

        return [Bidi::visualOrder($levels), $graphemes, $level, $levels];
    }

    private function fontsChanged(FontRegistry $registry): bool
    {
        if ($this->fontTrackingOverflow) {
            return true;
        }
        foreach ($this->resolvedFonts as $families => $before) {
            $name = FontFamilies::first($registry, $families);
            if ($before != (null === $name ? null : $registry->get($name))) {
                return true;
            }
        }

        return false;
    }

    private function inkBounds(array $rows, float $scale, int $baseline): Rect
    {
        $left = $right = $top = $bottom = null;
        foreach ($rows as $row => $text) {
            if (preg_match('/^[\x20-\x7e]*$/D', $text)) {
                $visible = rtrim($text, ' ');
                if ('' !== $visible) {
                    $start = \strlen($text) - \strlen(ltrim($text, ' '));
                    $left = null === $left ? $start : min($left, $start);
                    $right = max($right ?? 0, \strlen($visible));
                    $top ??= $row;
                    $bottom = $row + 1;
                }
                continue;
            }
            $column = 0;
            foreach (AnsiUtils::walkCells($text) as $cell) {
                if ('' !== trim($cell['text'])) {
                    $left = null === $left ? $column : min($left, $column);
                    $right = max($right ?? 0, $column + $cell['width']);
                    $top ??= $row;
                    $bottom = $row + 1;
                }
                $column += $cell['width'];
            }
        }
        if (null === $left) {
            return new Rect(0, 0, 0, 0);
        }

        return new Rect($left * $this->cellWidth * $scale, ($top - $baseline) * $this->cellHeight * $scale, ($right - $left) * $this->cellWidth * $scale, ($bottom - $top) * $this->cellHeight * $scale);
    }
}
