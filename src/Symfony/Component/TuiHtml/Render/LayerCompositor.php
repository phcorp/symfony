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

use Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\TuiHtml\Internal\ColorFilter;
use Symfony\Component\TuiHtml\Internal\TerminalColor;
use Symfony\Component\TuiHtml\Internal\TerminalRaster;
use Symfony\Component\TuiHtml\Internal\TextMarkers;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Style\RasterImage;

/**
 * @internal
 */
final class LayerCompositor
{
    public function __construct(
        private readonly TerminalTextMeasurer $metrics,
        private readonly MediaContext $media,
    ) {
    }

    /** @param array{Color, float}|false|null $source */
    public function translucentPaint(CellBuffer $buffer, array|false|null $source, ?MediaContext $media = null): ?\Closure
    {
        $media ??= $this->media;
        if ($media->forcedColors) {
            return null;
        }
        if (!\is_array($source) || $source[1] <= 0 || $source[1] >= 1) {
            return null;
        }
        $paint = $source[0];
        $percent = (int) round($source[1] * 100);
        $backdrop = Color::hex(ColorScheme::Light === $media->colorScheme ? '#ffffff' : '#000000');

        return function (float $x, float $y) use ($buffer, $paint, $percent, $backdrop): Color {
            $under = $buffer->getBackgroundColor((int) floor($y / $this->metrics->cellHeight), (int) floor($x / $this->metrics->cellWidth)) ?? $backdrop;

            return $under->mix($paint, $percent);
        };
    }

    public function maskPixel(array $mask, RasterImage $image, int $columns, int $rows, array $matrix, float $x, float $y): bool
    {
        $x -= $matrix[4];
        $y -= $matrix[5];
        $clip = $mask['clip'];
        if ($x < $clip['x'] || $x >= $clip['x'] + $clip['width'] || $y < $clip['y'] || $y >= $clip['y'] + $clip['height']) {
            return false;
        }
        $sample = BackgroundGeometry::sample($mask['pattern'], $x - $mask['x'], $y - $mask['y']);
        if (null === $sample) {
            return false;
        }
        $column = max(0, min($columns - 1, (int) floor($sample[0] / $sample[2] * $columns)));
        $v = $sample[1] / $sample[3] * $rows;
        $row = max(0, min($rows - 1, (int) floor($v)));

        return null !== $image->cellAt($columns, $rows, $column, $row)[($v - floor($v)) < 0.5 ? 0 : 1];
    }

    public function compositeMask(CellBuffer $parent, CellBuffer $layer, array $mask, RasterImage $image, int $columns, int $rows, array $matrix, float $opacity, float $parentBasis): void
    {
        $parent->setDrawAlpha(0.0);
        $factor = $parentBasis > 0 ? $opacity / $parentBasis : 0.0;
        $lines = null;
        $backdrop = Color::hex(ColorScheme::Light === $this->media->colorScheme ? '#ffffff' : '#000000');
        // Only the rows of the glyphs copied whole are read: the layer is as tall as the page, the masked box often one row
        $cells = iterator_to_array($layer->getCoveredCells(), false);
        $glyphRows = [];
        foreach ($cells as $cell) {
            if (!\in_array($cell['text'], [' ', '▀', '▄'], true)) {
                $glyphRows[] = $cell['row'];
            }
        }
        foreach ($cells as $cell) {
            $row = $cell['row'];
            $column = $cell['column'];
            $visible = [];
            foreach ([0.25, 0.75] as $offset) {
                $visible[] = $this->maskPixel($mask, $image, $columns, $rows, $matrix, ($column + 0.5) * $this->metrics->cellWidth, ($row + $offset) * $this->metrics->cellHeight);
            }
            if (!$visible[0] && !$visible[1] || $opacity <= 0) {
                continue;
            }
            if (!\in_array($cell['text'], [' ', '▀', '▄'], true)) {
                $whole = true;
                for ($offset = 1; $offset < $cell['width']; ++$offset) {
                    if (!$this->maskPixel($mask, $image, $columns, $rows, $matrix, ($column + $offset + 0.5) * $this->metrics->cellWidth, ($row + 0.25) * $this->metrics->cellHeight) && !$this->maskPixel($mask, $image, $columns, $rows, $matrix, ($column + $offset + 0.5) * $this->metrics->cellWidth, ($row + 0.75) * $this->metrics->cellHeight)) {
                        $whole = false;
                        break;
                    }
                }
                if ($whole) {
                    if ($cell['background-covered'] && '' === $cell['background']) {
                        $parent->writeAnsiLines([str_repeat(' ', $cell['width'])], $row, $column);
                    }
                    $lines ??= $layer->toLines(min($glyphRows), max($glyphRows) + 1);
                    $line = AnsiUtils::sliceByColumn($lines[$row], $column, $cell['width'], true);
                    if ($opacity < 1) {
                        $under = $parent->getBackgroundColor($row, $column) ?? $backdrop;
                        $rewriter = new ColorRewriter(static fn (array $rgb, array $background): array => array_values($under->mix(Color::rgb(...$rgb), (int) round($opacity * 100))->toRgb()), $this->media->colorScheme);
                        $line = $rewriter->line($line);
                    }
                    $parent->writeAnsiLines([$line], $row, $column, true);
                    $parent->copyBorderCells($layer, $row, $column, $column + $cell['width']);
                    $parent->copyCoverage($layer, $row, $column, $column + $cell['width'], $factor);
                }
                continue;
            }
            if ($cell['background-covered'] && '' === $cell['background']) {
                $parent->writeAnsiLines([str_repeat(' ', $cell['width'])], $row, $column);
                $parent->copyCoverage($layer, $row, $column, $column + $cell['width'], $factor);
                continue;
            }
            $pixels = $layer->getPaintedPixels($row, $column);
            $under = $parent->getPaintedPixels($row, $column);
            $painted = false;
            foreach ($pixels as $half => &$pixel) {
                if (null !== $pixel && $visible[$half]) {
                    $painted = true;
                    if ($opacity < 1) {
                        $base = null === $under[$half] ? $backdrop : Color::rgb(...$under[$half]);
                        $pixel = array_values($base->mix(Color::rgb(...$pixel), (int) round($opacity * 100))->toRgb());
                    }
                } else {
                    $pixel = $under[$half];
                }
            }
            unset($pixel);
            if (!$painted) {
                continue;
            }
            [$top, $bottom] = $pixels;
            $line = TerminalRaster::cell($top, $bottom, false);
            if ('' !== $cell['link']) {
                $line = "\x1b]8;".$cell['link']."\x07".$line."\x1b]8;;\x07";
            }
            $parent->writeAnsiLines([$line."\x1b[0m"], $row, $column, true);
            $parent->copyCoverage($layer, $row, $column, $column + 1, $factor);
        }
        $this->copyImageMapAnnotations($parent, $layer);
        $parent->setDrawAlpha(1.0);
    }

    public function compositeFilter(CellBuffer $parent, CellBuffer $layer, ?ColorFilter $filter, MediaContext $media, float $factor = 1.0): void
    {
        // Preserve untouched cells and the background under transparent text. Reuse the existing
        // ANSI color rewriter; the filter matrices themselves belong to HtmlRenderer.
        $parent->setDrawAlpha(0.0);
        foreach ($filter->functions ?? [] as [$name, $amount]) {
            if ('opacity' === $name) {
                $factor *= max(0.0, min(1.0, $amount));
            }
        }
        if ($factor <= 0) {
            $this->copyImageMapAnnotations($parent, $layer);
            $parent->setDrawAlpha(1.0);

            return;
        }
        $spans = [];
        $hasInk = false;
        foreach ($layer->getCoveredCells() as $cell) {
            $hasInk = $hasInk || ' ' !== $cell['text'] || 0 !== $cell['attributes'] || '' !== $cell['underline'] || $cell['scaled'] || '' !== $cell['link'];
            if ($cell['background-covered'] && '' === $cell['background']) {
                $parent->writeAnsiLines([str_repeat(' ', $cell['width'])], $cell['row'], $cell['column']);
            }
            $spans[$cell['row']][] = [$cell['column'], $cell['column'] + $cell['width']];
        }
        // Only the rows with covered cells or scaled glyphs are read: the layer is as tall as the page, the filtered box often one row
        $scaledRows = array_unique($layer->getScaledTextRows());
        sort($scaledRows);
        $rows = [...array_keys($spans), ...$scaledRows];
        $lines = $rows ? $layer->toLines(min($rows), max($rows) + 1) : [];
        // Reverse video cannot invert a plain painted background when its foreground is identical.
        $reverse = ($hasInk || $media->forcedColors) && null !== $filter && [['invert', 1.0]] === $filter->functions;
        $rewriter = $reverse || null === $filter ? null : new ColorRewriter($filter->apply(...), $media->colorScheme);
        $style = $reverse ? (new Style())->withReverse() : null;
        foreach ($spans as $row => $ranges) {
            sort($ranges);
            $merged = [];
            foreach ($ranges as [$start, $end]) {
                $last = array_key_last($merged);
                if (null !== $last && ($reverse || $start <= $merged[$last][1])) {
                    $merged[$last][1] = max($end, $merged[$last][1]);
                } else {
                    $merged[] = [$start, $end];
                }
            }
            foreach ($merged as [$start, $end]) {
                $line = AnsiUtils::sliceByColumn($lines[$row], $start, $end - $start, true);
                $parent->writeAnsiLines([$reverse ? $style->apply($line) : ($rewriter?->line($line) ?? $line)], $row, $start, true);
                $parent->copyBorderCells($layer, $row, $start, $end);
            }
        }
        foreach ($scaledRows as $row) {
            foreach (TextMarkers::scaledPayloads($lines[$row]) as [$column, $payload, $scale]) {
                $text = TextMarkers::unscaledPayload($payload);
                if (null === $filter && str_ends_with($text, "\x1b[0m")) {
                    $text = substr($text, 0, -4);
                }
                $parent->writeScaledText($reverse ? $style->apply($text) : ($rewriter?->line($text) ?? $text), $scale, $row, $column);
            }
        }
        foreach ($spans as $row => $ranges) {
            foreach ($ranges as [$start, $end]) {
                $parent->copyCoverage($layer, $row, $start, $end, $factor);
            }
        }
        $this->copyImageMapAnnotations($parent, $layer);
        $parent->setDrawAlpha(1.0);
    }

    public function compositeDropShadow(CellBuffer $parent, CellBuffer $layer, array $shadow, array $matrix, array $clip, float $opacity, int $columns, int $rows, float $parentBasis, ?MediaContext $media = null): void
    {
        $media ??= $this->media;
        $source = TerminalColor::source($shadow['color'], $media);
        if ($media->forcedColors || !\is_array($source) || $opacity <= 0) {
            return;
        }
        $dx = ($matrix[0] * $shadow['x'] + $matrix[2] * $shadow['y']) / $this->metrics->cellWidth;
        $dy = ($matrix[1] * $shadow['x'] + $matrix[3] * $shadow['y']) / $this->metrics->cellHeight;
        if (!is_finite($dx) || !is_finite($dy)) {
            return;
        }
        $rx = $shadow['blur'] * hypot($matrix[0], $matrix[2]) / $this->metrics->cellWidth;
        $ry = $shadow['blur'] * hypot($matrix[1], $matrix[3]) / $this->metrics->cellHeight;
        if (!is_finite($rx) || !is_finite($ry) || abs($dx) > $columns + $rx || abs($dy) > $rows + $ry) {
            return;
        }
        $dx = (int) round($dx);
        $dy = (int) round($dy);
        $rx = (int) min($columns, ceil($rx));
        $ry = (int) min($rows, ceil($ry));
        $stride = $columns + 1;
        $prefix = array_fill(0, $stride * ($rows + 1), 0);
        foreach ($layer->getCoveredCells() as $cell) {
            if (' ' === $cell['text'] && '' === $cell['background'] && !$cell['attributes'] && !$cell['scaled'] && !$cell['background-covered']) {
                continue;
            }
            for ($x = $cell['column']; $x < min($columns, $cell['column'] + $cell['width']); ++$x) {
                $prefix[($cell['row'] + 1) * $stride + $x + 1] = $cell['alpha'];
            }
        }
        for ($y = 1; $y <= $rows; ++$y) {
            for ($x = 1; $x <= $columns; ++$x) {
                $i = $y * $stride + $x;
                $prefix[$i] += $prefix[$i - 1] + $prefix[$i - $stride] - $prefix[$i - $stride - 1];
            }
        }
        $backdrop = Color::hex(ColorScheme::Light === $media->colorScheme ? '#ffffff' : '#000000');
        $kernel = (2 * $rx + 1) * (2 * $ry + 1);
        for ($y = max(0, $clip[1]); $y < min($rows, $clip[3]); ++$y) {
            for ($x = max(0, $clip[0]); $x < min($columns, $clip[2]); ++$x) {
                $left = max(0, min($columns, $x - $dx - $rx));
                $right = max(0, min($columns, $x - $dx + $rx + 1));
                $top = max(0, min($rows, $y - $dy - $ry));
                $bottom = max(0, min($rows, $y - $dy + $ry + 1));
                $count = $prefix[$bottom * $stride + $right] - $prefix[$top * $stride + $right] - $prefix[$bottom * $stride + $left] + $prefix[$top * $stride + $left];
                $alpha = $count / $kernel * $source[1] * $opacity;
                if ($alpha <= 0) {
                    continue;
                }
                $color = $alpha >= 1 ? $source[0] : ($parent->getBackgroundColor($y, $x) ?? $backdrop)->mix($source[0], (int) round($alpha * 100));
                $parent->setDrawAlpha($parentBasis > 0 ? $alpha / $parentBasis : 0.0);
                $parent->writeAnsiLines([$color->toBackgroundCode().' '."\x1b[0m"], $y, $x, true);
            }
        }
    }

    private function copyImageMapAnnotations(CellBuffer $parent, CellBuffer $layer): void
    {
        foreach ($layer->getHyperlinkAnnotations() as $cell) {
            $parent->setHyperlink($cell['row'], $cell['column'], $cell['link']);
        }
    }
}
