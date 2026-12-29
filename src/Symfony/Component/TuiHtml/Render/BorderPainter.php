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

use Symfony\Component\HtmlRenderer\Paint\GradientGeometry;
use Symfony\Component\Tui\Style\Border;
use Symfony\Component\Tui\Style\BorderPattern;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Style\CornerShape;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\TuiHtml\Internal\BorderJunctions;
use Symfony\Component\TuiHtml\Internal\TerminalColor;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Style\RasterImage;
use Symfony\Component\TuiHtml\Style\VectorImage;

/**
 * @internal
 */
final class BorderPainter
{
    public function __construct(
        private readonly TerminalTextMeasurer $metrics,
        private readonly MediaContext $media,
    ) {
    }

    public function line(CellBuffer $buffer, array $operation, array $transform, array $clip, float $opacity, float $drawAlpha, ?MediaContext $media = null): void
    {
        $media ??= $this->media;
        if ($operation['width'] <= 0 || \in_array($operation['style'], ['none', 'hidden'], true) || $operation['color'][1] <= 0) {
            return;
        }
        $buffer->setDrawAlpha($drawAlpha * $operation['color'][1]);
        $horizontal = $operation['y1'] === $operation['y2'];
        if (!$horizontal && $operation['x1'] !== $operation['x2']) {
            // Diagonal strokes have no terminal cell approximation.
            return;
        }
        $x1 = (int) floor(($operation['x1'] + $transform[4]) / $this->metrics->cellWidth);
        $x2 = (int) floor(($operation['x2'] + $transform[4]) / $this->metrics->cellWidth);
        $y1 = (int) floor(($operation['y1'] + $transform[5]) / $this->metrics->cellHeight);
        $y2 = (int) floor(($operation['y2'] + $transform[5]) / $this->metrics->cellHeight);
        $chars = BorderPattern::fromName(match ($operation['style']) {
            'double' => BorderPattern::DOUBLE, 'dashed' => BorderPattern::DASHED, 'dotted' => BorderPattern::DOTTED, default => BorderPattern::NORMAL,
        })->getChars();
        $junctions = BorderJunctions::fromCorner($chars[0][0]);
        $stroke = $horizontal ? $chars[0][1] : $chars[1][0];
        $start = $operation['start'] ?? ($horizontal ? [false, true, false, true] : [true, false, true, false]);
        $end = $operation['end'] ?? $start;
        $glyph = static function (array $arms) use ($junctions, $stroke): string {
            $key = implode('', \array_map(static fn (bool $arm): string => $arm ? '1' : '0', [$arms[0], $arms[2], $arms[3], $arms[1]]));

            return \in_array($key, ['0011', '1100', '1000', '0100', '0010', '0001'], true) ? $stroke : ($junctions[$key] ?? $stroke);
        };
        $first = $horizontal ? $x1 : $y1;
        $last = $horizontal ? $x2 : $y2;
        $borderSpan = [min($y1, $y2), max($y1, $y2) + 1];
        $visibleFirst = max($first, $horizontal ? $clip[0] : $clip[1]);
        $visibleLast = min($last, ($horizontal ? $clip[2] : $clip[3]) - 1);
        for ($at = $visibleFirst; $at <= $visibleLast; ++$at) {
            $column = $horizontal ? $at : $x1;
            $row = $horizontal ? $y1 : $at;
            if ($column < $clip[0] || $column >= $clip[2] || $row < $clip[1] || $row >= $clip[3]) {
                continue;
            }
            $color = $media->forcedColors ? Color::named('default') : TerminalColor::fromSrgb($operation['color'][0]);
            if (!$media->forcedColors && $operation['color'][1] < 1) {
                $background = $buffer->getBackgroundColor($row, $column) ?? Color::hex(ColorScheme::Light === $media->colorScheme ? '#ffffff' : '#000000');
                $color = $background->mix($color, (int) round($operation['color'][1] * 100));
            }
            $style = (new Style())->withColor($color);
            if ($opacity < 1) {
                $style = $style->withDim();
            }
            $buffer->writeAnsiLines([$style->apply($at === $first ? $glyph($start) : ($at === $last ? $glyph($end) : $stroke))], $row, $column, true, $borderSpan);
        }
    }

    public function scrollbar(CellBuffer $buffer, array $operation, array $transform, array $clip, float $opacity, float $drawAlpha, ?MediaContext $media = null): void
    {
        $media ??= $this->media;
        $vertical = 'y' === $operation['axis'];
        $thin = $operation['thin'];
        $glyphs = $vertical ? [$thin ? '┊' : '│', $thin ? '│' : '┃'] : [$thin ? '┈' : '─', $thin ? '─' : '━'];
        foreach (['track', 'thumb'] as $index => $part) {
            $rect = $operation[$part];
            $rgba = $media->forcedColors ? null : $operation[$part.'-color'];
            if (null !== $rgba && $rgba[1] <= 0) {
                continue;
            }
            $buffer->setDrawAlpha($drawAlpha * ($rgba[1] ?? 1.0));
            $x = (int) floor(($rect['x'] + $transform[4]) / $this->metrics->cellWidth);
            $y = (int) floor(($rect['y'] + $transform[5]) / $this->metrics->cellHeight);
            $endX = (int) ceil(($rect['x'] + $rect['width'] + $transform[4]) / $this->metrics->cellWidth);
            $endY = (int) ceil(($rect['y'] + $rect['height'] + $transform[5]) / $this->metrics->cellHeight);
            for ($row = max($clip[1], $y); $row < min($clip[3], $endY); ++$row) {
                for ($column = max($clip[0], $x); $column < min($clip[2], $endX); ++$column) {
                    $color = null === $rgba ? Color::named('default') : TerminalColor::fromSrgb($rgba[0]);
                    if (null !== $rgba && $rgba[1] < 1) {
                        $background = $buffer->getBackgroundColor($row, $column) ?? Color::hex(ColorScheme::Light === $media->colorScheme ? '#ffffff' : '#000000');
                        $color = $background->mix($color, (int) round($rgba[1] * 100));
                    }
                    $style = (new Style())->withColor($color);
                    if ($opacity < 1 || 0 === $index && null === $rgba) {
                        $style = $style->withDim();
                    }
                    $buffer->writeAnsiLines([$style->apply($glyphs[$index])], $row, $column, true);
                }
            }
        }
    }

    /**
     * The glyph of an empty box its borders draw as a triangle, like the caret of a dropdown: one side colored, one
     * beside it transparent, pointing away from the colored side.
     *
     * @return array{string, Color}|null
     */
    public function borderTriangle(array $operation, MediaContext $media): ?array
    {
        if ($media->forcedColors || !isset($operation['sides']) || isset($operation['source']) || array_any($operation['radii'] ?? [], static fn (array $radius): bool => $radius[0] > 0 && $radius[1] > 0)) {
            return null;
        }
        $sides = ['top', 'right', 'bottom', 'left'];
        $thickness = static fn (string $side): float => (float) ($operation['sides'][$side]['thickness'] ?? 0);
        if ($operation['width'] - $thickness('left') - $thickness('right') > 0 && $operation['height'] - $thickness('top') - $thickness('bottom') > 0) {
            return null;
        }
        $drawn = $colored = [];
        foreach ($sides as $index => $side) {
            $edge = $operation['sides'][$side] ?? [];
            if ($thickness($side) <= 0 || \in_array($edge['style'] ?? 'solid', ['none', 'hidden'], true)) {
                continue;
            }
            $source = TerminalColor::source($edge['color'] ?? $operation['color'] ?? '#000000', $media);
            $drawn[$index] = \is_array($source) && $source[1] > 0;
            if ($drawn[$index]) {
                $colored[$index] = $source[0];
            }
        }
        if (1 !== \count($colored)) {
            return null;
        }
        $index = array_key_first($colored);
        if (false !== ($drawn[($index + 1) % 4] ?? null) && false !== ($drawn[($index + 3) % 4] ?? null)) {
            return null;
        }

        return [['▾', '◂', '▴', '▸'][$index], $colored[$index]];
    }

    public function borderLines(array $operation, int $columns, int $rows, Color $color, MediaContext $media, bool $captureAlpha, ?CellBuffer $buffer = null, array $origin = [0, 0]): array
    {
        $columns = max(0, min(10000, $columns));
        $rows = max(0, min(10000, $rows));
        $widths = $colors = $patterns = $alphas = [];
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $edge = $operation['sides'][$side] ?? $operation;
            $pattern = $edge['style'] ?? 'solid';
            if ($captureAlpha && !$media->forcedColors) {
                $sourceColor = TerminalColor::source($edge['color'] ?? $operation['color'] ?? '#000000', $media);
                $edgeColor = TerminalColor::over($sourceColor, $media);
                $alphas[] = \is_array($sourceColor) ? $sourceColor[1] : 0.0;
            } else {
                $edgeColor = $media->forcedColors ? Color::named('default') : TerminalColor::color($edge['color'] ?? $operation['color'] ?? '#000000', $media);
            }
            $widths[] = ($edge['thickness'] ?? 0) > 0 && !\in_array($pattern, ['none', 'hidden'], true) ? 1 : 0;
            $colors[] = $edgeColor ?: null;
            $patterns[] = !$edgeColor ? BorderPattern::NONE : match ($pattern) {
                'dashed' => BorderPattern::DASHED,
                'dotted' => BorderPattern::DOTTED,
                'double' => BorderPattern::DOUBLE,
                'solid' => 'thick' === ($edge['width-keyword'] ?? $operation['width-keyword'] ?? null) ? BorderPattern::HEAVY : BorderPattern::NORMAL,
                default => BorderPattern::NORMAL,
            };
        }
        $widths[0] = min($rows, $widths[0]);
        $widths[2] = min(max(0, $rows - $widths[0]), $widths[2]);
        $widths[3] = min($columns, $widths[3]);
        $widths[1] = min(max(0, $columns - $widths[3]), $widths[1]);
        $corners = \array_map(static fn (array $radius): ?CornerShape => $radius[0] > 0 && $radius[1] > 0 ? CornerShape::Round : null, $operation['radii'] ?? array_fill(0, 4, [0, 0]));
        $border = new Border($widths[0], $widths[1], $widths[2], $widths[3], BorderPattern::NORMAL, $color, $colors, $patterns, $corners);
        $innerColumns = max(0, $columns - $widths[1] - $widths[3]);
        $innerLines = array_fill(0, max(0, $rows - $widths[0] - $widths[2]), str_repeat(' ', $innerColumns));

        $alpha = null;
        if ($alphas && [1.0, 1.0, 1.0, 1.0] !== $alphas) {
            $alpha = static fn (int $x, int $y): float => $y < $border->top ? $alphas[0] : ($y >= $rows - $border->bottom ? $alphas[2] : ($x < $border->left ? $alphas[3] : ($x >= $columns - $border->right ? $alphas[1] : 1.0)));
        }
        $lines = $border->wrapLines($innerLines, $innerColumns, new Style());
        if ($media->forcedColors || !isset($operation['source']) || $columns <= 0 || $rows <= 0) {
            return [$lines, $alpha];
        }
        $source = $operation['source'];
        $bounds = $operation['source-bounds'] ?? $operation;
        $imageColumns = max(1, (int) ceil($bounds['width'] / $this->metrics->cellWidth));
        $imageRows = max(1, (int) ceil($bounds['height'] / $this->metrics->cellHeight));
        $offsetX = (int) floor(($operation['x'] - $bounds['x']) / $this->metrics->cellWidth);
        $offsetY = (int) floor(($operation['y'] - $bounds['y']) / $this->metrics->cellHeight);
        $imageSource = 'gradient' !== $source['type'];
        $sample = static fn (int $x, int $y): ?array => $x < $widths[3] || $x >= $columns - $widths[1] || $y < $widths[0] || $y >= $rows - $widths[2] ? [$imageSource ? max(0, min($imageColumns - 1, $x + $offsetX)) : $x + $offsetX, $imageSource ? max(0, min($imageRows - 1, $y + $offsetY)) : $y + $offsetY, $imageColumns, $imageRows] : null;
        $imageAlpha = null;
        if ('gradient' === $source['type']) {
            $model = $source['gradient'];
            if ($captureAlpha) {
                $cellWidth = $this->metrics->cellWidth;
                $cellHeight = $this->metrics->cellHeight;
                $imageAlpha = static function (int $x, int $y) use ($sample, $model, $cellWidth, $cellHeight): float {
                    $point = $sample($x, $y);

                    return null === $point ? 0.0 : GradientGeometry::sample($model, ($point[0] + .5) * $cellWidth, ($point[1] + .5) * $cellHeight)[1];
                };
            }
            $backdrop = Color::hex(ColorScheme::Light === $media->colorScheme ? '#ffffff' : '#000000');
            $paint = function (int $x, int $y) use ($model, $backdrop, $buffer, $origin, $offsetX, $offsetY): ?Color {
                [$rgb, $alpha] = GradientGeometry::sample($model, ($x + 0.5) * $this->metrics->cellWidth, ($y + 0.5) * $this->metrics->cellHeight);
                if ($alpha <= 0) {
                    return null;
                }
                $color = TerminalColor::fromSrgb($rgb);
                // Over what is painted behind the border, like a translucent background
                $under = $buffer?->getBackgroundColor($origin[1] + $y - $offsetY, $origin[0] + $x - $offsetX) ?? $backdrop;

                return $alpha < 1 ? $under->mix($color, (int) round($alpha * 100)) : $color;
            };
        } else {
            $data = $source['data'];
            if ('svg' === $source['type']) {
                $currentColor = TerminalColor::color($source['color'] ?? $operation['color'] ?? '#000000', $media) ?: $color;
                $rgb = $currentColor->toRgb();
                $data = VectorImage::fromString($data)?->toPng((int) ceil($bounds['width']), (int) ceil($bounds['height']), [$rgb['r'], $rgb['g'], $rgb['b']]);
            }
            if (null === $data) {
                return [$lines, $alpha];
            }
            $paint = new RasterImage($data)->withRendering('none' !== strtolower(trim($source['image-orientation'] ?? 'from-image')), \in_array(strtolower(trim($source['image-rendering'] ?? 'auto')), ['pixelated', 'crisp-edges'], true));
        }

        return [GradientPainter::paint($lines, $paint, null, 0, 0, $columns, $rows, $sample, true), $imageAlpha];
    }
}
