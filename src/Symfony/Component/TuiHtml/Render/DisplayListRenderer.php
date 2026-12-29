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
use Symfony\Component\HtmlRenderer\Html\ImageMap;
use Symfony\Component\HtmlRenderer\Paint\BackgroundCompositor;
use Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\GradientGeometry;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Style\CursorShape;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\Util\StringUtils;
use Symfony\Component\TuiHtml\Exception\LengthException;
use Symfony\Component\TuiHtml\Internal\BackgroundImageCache;
use Symfony\Component\TuiHtml\Internal\CellQuantization;
use Symfony\Component\TuiHtml\Internal\FigletText;
use Symfony\Component\TuiHtml\Internal\ScriptText;
use Symfony\Component\TuiHtml\Internal\TerminalColor;
use Symfony\Component\TuiHtml\Internal\TerminalHyperlink;
use Symfony\Component\TuiHtml\Internal\TerminalRaster;
use Symfony\Component\TuiHtml\Internal\TerminalShadowGeometry;
use Symfony\Component\TuiHtml\Internal\TerminalSpacing;
use Symfony\Component\TuiHtml\Internal\TerminalTypography;
use Symfony\Component\TuiHtml\Internal\TextMarkers;
use Symfony\Component\TuiHtml\Internal\TextSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Style\RasterImage;
use Symfony\Component\TuiHtml\Style\Shadow;
use Symfony\Component\TuiHtml\Style\UnderlineStyle;

/**
 * @internal
 */
final class DisplayListRenderer
{
    /** Operations whose paint stays in the rows of their own bounds, the only ones a partial paint follows. */
    private const ROW_BOUND_OPERATIONS = ['text' => true, 'rectangle' => true, 'border' => true, 'caret' => true, 'scrollbar' => true, 'push-clip' => true, 'pop-clip' => true];

    private readonly BackgroundImageCache $backgroundImages;
    private readonly ?ColorDepth $colorDepth;
    private readonly LayerCompositor $compositor;
    private readonly BorderPainter $borders;
    private int $paintedRows = 0;
    /** @var array<int, list<array{int, int}>> The columns of the texts painted so far in each row */
    private array $textCells = [];

    public function __construct(private readonly TerminalTextMeasurer $metrics = new TerminalTextMeasurer(), private readonly MediaContext $media = new MediaContext(), ?BackgroundImageCache $backgroundImages = null)
    {
        $this->backgroundImages = $backgroundImages ?? new BackgroundImageCache();
        $this->colorDepth = $media->colors < MediaContext::TRUE_COLORS ? new ColorDepth($media->colors) : null;
        $this->compositor = new LayerCompositor($metrics, $media);
        $this->borders = new BorderPainter($metrics, $media);
    }

    public function render(DisplayList $list, int $columns, int $rows): array
    {
        return $this->paint($list, $columns, $rows, [0, 0, $columns, $rows]);
    }

    /**
     * Paints again only the rows that changed since the previous list was painted, and keeps the other lines.
     *
     * @param list<string> $previousLines The lines painted for the previous list, before any cursor or link was added
     *
     * @return list<string>|null Null when the changes cannot be kept to some rows, so that the whole list is painted
     */
    public function renderChanged(DisplayList $previous, array $previousLines, int $previousPaintedRows, DisplayList $list, int $columns, int $rows): ?array
    {
        if ($columns < 1 || $rows < 1 || \count($previousLines) !== $rows || null === $band = $this->changedRows($previous->getOperations(), $list->getOperations())) {
            return null;
        }
        // Stacked borders join across two rows, so a change also redraws the row above it
        [$top, $bottom] = [max(0, $band[0] - 1), min($rows, $band[1])];
        if ($band[0] >= $band[1] || $top >= $bottom) {
            $this->paintedRows = $previousPaintedRows;

            return $previousLines;
        }
        // The last painted row decides how many rows the frame takes, and painting most rows costs as much as painting them all
        if ($bottom >= $previousPaintedRows || 2 * ($bottom - $top) > $rows) {
            return null;
        }
        // The rows around the band join their borders with it
        $lines = $this->paint($list, $columns, $rows, [0, max(0, $top - 2), $columns, min($rows, $bottom + 2)], [$top, $bottom]);
        $this->paintedRows = $previousPaintedRows;

        return array_replace($previousLines, \array_slice($lines, $top, $bottom - $top, true));
    }

    public function getPaintedRows(): int
    {
        return $this->paintedRows;
    }

    /**
     * @param array{int, int, int, int} $clip
     * @param array{int, int}|null      $kept The rows the caller keeps, the others are returned empty
     */
    private function paint(DisplayList $list, int $columns, int $rows, array $clip, ?array $kept = null): array
    {
        $this->paintedRows = 0;
        $this->textCells = [];
        if ($columns < 1 || $rows < 1) {
            return [];
        }
        $groups = new PaintGroupStack($this->metrics, $this->compositor, $this->backgroundImages, $columns, $rows, $clip);
        $unforcedMedia = null;
        $inkTint = null;
        foreach ($list as $operationIndex => $operation) {
            $media = $this->media;
            if ($media->forcedColors && 'none' === ($operation['forced-color-adjust'] ?? null)) {
                $media = $unforcedMedia ??= $media->withForcedColors(false);
            }
            if (!$groups->apply($operation, $media)) {
                $this->paintOperation($groups, $operation, $operationIndex, $media, $inkTint);
            }
        }

        $buffer = $groups->getBuffer();
        $buffer->joinStackedBorders();
        $this->paintedRows = $buffer->getPaintedRows();
        $lines = null === $kept ? $buffer->toLines() : $buffer->toLines(...$kept);
        if (null !== $this->colorDepth && (!$this->media->forcedColors || null !== $unforcedMedia)) {
            $lines = \array_map($this->colorDepth->reduce(...), $lines);
        }
        $groups->finish();

        if (null !== $cursor = $groups->getCursor()) {
            [$x, $y, $shape, $blink, $color] = $cursor;
            $this->paintedRows = max($this->paintedRows, $y + 1);
            $cursorShape = match ($shape) {
                'bar' => CursorShape::Bar, 'underline' => CursorShape::Underline, default => CursorShape::Block,
            };
            $lines[$y] = TextMarkers::insert($lines[$y], $x, null === $shape && $blink && null === $color ? AnsiUtils::cursorMarker() : AnsiUtils::cursorMarker($blink ? $cursorShape : $cursorShape->steady(), $color));
        }

        return $lines;
    }

    private function paintOperation(PaintGroupStack $groups, array $operation, int $operationIndex, MediaContext $media, ?\Closure &$inkTint): void
    {
        [$buffer, $clip, $transform, $opacity, $drawAlpha] = $groups->getState();
        [$left, $top, $right, $bottom] = $clip;
        $buffer->setDrawAlpha($drawAlpha);
        $type = $operation['type'];
        if ('box-shadow' === $type || 'text-shadow' === $type) {
            if (!$media->forcedColors && $opacity > 0) {
                $this->shadow($buffer, $operation, $transform, $clip, $opacity, $drawAlpha, $media);
            }

            return;
        }
        if ('scrollbar' === $type) {
            if ($left < $right && $top < $bottom && $opacity > 0) {
                $this->borders->scrollbar($buffer, $operation, $transform, $clip, $opacity, $drawAlpha, $media);
            }

            return;
        }
        if ('line' === $type) {
            if ($left < $right && $top < $bottom && $opacity > 0) {
                $this->borders->line($buffer, $operation, $transform, $clip, $opacity, $drawAlpha, $media);
            }

            return;
        }
        if (!isset($operation['x'], $operation['y'])) {
            return;
        }
        $operation['x'] += $transform[4];
        $operation['y'] += $transform[5];
        if (isset($operation['source-bounds'])) {
            $operation['source-bounds']['x'] += $transform[4];
            $operation['source-bounds']['y'] += $transform[5];
        }
        if (isset($operation['image-map-bounds'])) {
            $operation['image-map-bounds']['x'] += $transform[4];
            $operation['image-map-bounds']['y'] += $transform[5];
        }
        if ('push-clip' === $type) {
            $groups->pushClip($operation);

            return;
        }
        if ('image-map' === $type) {
            $this->imageMapLinks($buffer, $operation, $clip, $operationIndex);

            return;
        }
        if ($left >= $right || $top >= $bottom || $opacity <= 0) {
            return;
        }
        $inItsRows = ('text' === $type || 'rectangle' === $type || 'border' === $type) && $this->paintsInItsRows($operation);
        if ($inItsRows) {
            [$firstRow, $endRow] = $this->operationRows($operation);
            if ($endRow <= $top || $firstRow >= $bottom) {
                return;
            }
        }
        $sourceColor = null;
        if ('text' === $type || 'rectangle' === $type || 'border' === $type && !isset($operation['sides'])) {
            $sourceColor = TerminalColor::source($operation['color'] ?? '#000000', $media);
            $color = TerminalColor::over($sourceColor, $media);
        } else {
            $color = TerminalColor::color($operation['color'] ?? '#000000', $media);
        }
        if (!$color && 'border' === $type && isset($operation['sides'])) {
            $color = Color::named('default');
        }
        if (!$color) {
            return;
        }
        if ($media->forcedColors) {
            $color = Color::named('default');
            if (\in_array($type, ['image', 'svg', 'gradient', 'background-image', 'background-group'], true)) {
                return;
            }
        }
        if ('text' === $type && $inItsRows && isset($operation['width'])) {
            // The cells of the text painted in its row, which is the one text() paints it in
            $row = self::textOrigin($operation['y'] / $this->metrics->cellHeight);
            $start = max($left, (int) floor($operation['x'] / $this->metrics->cellWidth));
            $end = min($right, (int) ceil(($operation['x'] + $operation['width']) / $this->metrics->cellWidth));
            if ($row >= $top && $row < $bottom && $start < $end) {
                $this->textCells[$row][] = [$start, $end];
            }
        }
        $buffer->setDrawAlpha($drawAlpha * (\is_array($sourceColor) ? $sourceColor[1] : 1.0));
        if ('background-group' === $type) {
            $this->backgroundGroup($buffer, $operation, $transform, $clip, $opacity, $drawAlpha, $media);

            return;
        }
        if (isset($operation['text-mask'])) {
            $this->textMask($buffer, $operation, $transform, $clip, $opacity, null, $drawAlpha, $media);

            return;
        }
        $x = (int) floor($operation['x'] / $this->metrics->cellWidth);
        $y = (int) floor($operation['y'] / $this->metrics->cellHeight);
        $endX = (int) ceil(($operation['x'] + ($operation['width'] ?? 0)) / $this->metrics->cellWidth);
        $endY = (int) ceil(($operation['y'] + ($operation['height'] ?? 0)) / $this->metrics->cellHeight);
        if ('caret' === $type) {
            if ($x >= $left && $x < $right && $y >= $top && $y < $bottom) {
                $groups->setCursor([$x, $y, $operation['shape'] ?? null, $operation['blink'] ?? true, $media->forcedColors || 'default' === ($operation['color'] ?? null) ? null : $color]);
            }
        } elseif ('gradient' === $type) {
            $this->paintGradient($buffer, $operation, $x, $y, $endX, $endY, $clip, $drawAlpha, $media, $inkTint);
        } elseif ('background-image' === $type) {
            $this->backgroundImage($buffer, $operation, $clip);
        } elseif ('image' === $type || 'svg' === $type) {
            $this->paintImage($buffer, $operation, $x, $y, $endX, $endY, $clip, $color);
        } elseif ('text' === $type) {
            $sample = $this->compositor->translucentPaint($buffer, $sourceColor, $media);
            $this->text($buffer, $operation, $clip, $color, $opacity, $sample, $media);
        } elseif ('rectangle' === $type) {
            $this->paintRectangle($buffer, $operation, $x, $this->rowBesideText($operation, $x, $endX, $y, $endY), $clip, $color, $sourceColor, $media, $inkTint);
        } elseif ('border' === $type && null !== $triangle = $this->borders->borderTriangle($operation, $media)) {
            // Its borders take whole cells, wider than browsers draw them: its glyph goes in the cell of the edge that placed it
            $this->writeLines($buffer, [$triangle[1]->toForegroundCode().$triangle[0]."\x1b[0m"], 'right' === ($operation['anchor'] ?? null) ? max($x, $endX - 1) : $x, $y, $clip);
        } elseif ('border' === $type) {
            $this->paintBorder($buffer, $operation, $x, $y, $endX, $endY, $clip, $color, $drawAlpha, $media, $groups->hasShadowLayers());
        }
    }

    /**
     * @param array{int, int, int, int} $clip
     */
    private function paintGradient(CellBuffer $buffer, array $operation, int $x, int $y, int $endX, int $endY, array $clip, float $drawAlpha, MediaContext $media, ?\Closure &$inkTint): void
    {
        [$left, $top, $right, $bottom] = $clip;
        $rewrite = null;
        $gradientPercent = 0;
        $backdrop = Color::hex(ColorScheme::Light === $media->colorScheme ? '#ffffff' : '#000000');
        $gradientPaint = $backdrop;
        for ($row = max($top, $y); $row < min($bottom, $endY); ++$row) {
            for ($column = max($left, $x); $column < min($right, $endX); ++$column) {
                $point = [($column + 0.5) * $this->metrics->cellWidth - $operation['x'], ($row + 0.5) * $this->metrics->cellHeight - $operation['y']];
                if (isset($operation['pattern'])) {
                    $point = BackgroundGeometry::sample($operation['pattern'], ...$point);
                    if (null === $point) {
                        continue;
                    }
                }
                [$rgba, $alpha] = GradientGeometry::sample($operation['gradient'], $point[0], $point[1]);
                if ($alpha <= 0) {
                    continue;
                }
                $buffer->setDrawAlpha($drawAlpha * $alpha);
                $paint = TerminalColor::fromSrgb($rgba);
                if ($alpha < 1) {
                    $gradientPaint = $paint;
                    $gradientPercent = (int) round($alpha * 100);
                    if (null === $rewrite) {
                        $inkTint ??= $this->inkTint();
                        $rewrite = static function (string $line) use ($inkTint, &$gradientPaint, &$gradientPercent): string {
                            return $inkTint($line, $gradientPaint, $gradientPercent);
                        };
                    }
                    $under = $buffer->getBackgroundColor($row, $column) ?? $backdrop;
                    $paint = $under->mix($paint, $gradientPercent);
                    $buffer->tint($row, $column, 1, substr($paint->toBackgroundCode(), 2, -1), $rewrite);
                } else {
                    $buffer->writeAnsiLines([$paint->toBackgroundCode()." \x1b[0m"], $row, $column);
                }
            }
        }
    }

    /**
     * @param array{int, int, int, int} $clip
     */
    private function paintImage(CellBuffer $buffer, array $operation, int $x, int $y, int $endX, int $endY, array $clip, Color $color): void
    {
        [$left, $top, $right, $bottom] = $clip;
        if (($operation['width'] ?? 0) <= 0 || ($operation['height'] ?? 0) <= 0 || $endX <= $left || $x >= $right || $endY <= $top || $y >= $bottom) {
            return;
        }
        $imageColumns = max(1, min(1000, (int) ceil($operation['width'] / $this->metrics->cellWidth)));
        $imageRows = max(1, min(1000, (int) ceil($operation['height'] / $this->metrics->cellHeight)));
        $data = $operation['data'];
        $labels = [];
        $rgb = $color->toRgb();
        $currentColor = [$rgb['r'], $rgb['g'], $rgb['b']];
        if ('svg' === $operation['type']) {
            [$labels, $data] = $this->backgroundImages->svg($data, $imageRows, (int) ceil($imageColumns * $this->metrics->cellWidth), (int) ceil($imageRows * $this->metrics->cellHeight), $currentColor);
        }
        if (null === $data) {
            return;
        }
        if ($operation['x'] == $x * $this->metrics->cellWidth && $operation['y'] == $y * $this->metrics->cellHeight) {
            $wholeCells = $operation['width'] == $imageColumns * $this->metrics->cellWidth && $operation['height'] == $imageRows * $this->metrics->cellHeight;
            if (!$labels && $wholeCells && ($x < $left || $y < $top || $x + $imageColumns > $right || $y + $imageRows > $bottom)) {
                [$lines, $x, $y] = $this->fractionalImage($data, $operation, $imageColumns, $imageRows, $x, $y, $clip);
            } else {
                $lines = TerminalRaster::draw($data, $imageColumns, $imageRows, 'none' !== strtolower(trim($operation['image-orientation'] ?? 'from-image')), \in_array(strtolower(trim($operation['image-rendering'] ?? 'auto')), ['pixelated', 'crisp-edges'], true));
            }
        } else {
            [$lines, $x, $y] = $this->fractionalImage($data, $operation, $imageColumns, $imageRows, $x, $y, $clip);
            foreach ($labels as &$label) {
                $label['x'] = ($label['x'] * $operation['width'] + $operation['x'] - $x * $this->metrics->cellWidth) / ($this->metrics->cellWidth * max(1, AnsiUtils::visibleWidth($lines[0] ?? '')));
                $label['y'] = ($label['y'] * $operation['height'] + $operation['y'] - $y * $this->metrics->cellHeight) / ($this->metrics->cellHeight * max(1, \count($lines)));
            }
            unset($label);
        }
        $lines = $labels ? self::svgLabels($lines, $labels, $currentColor) : $lines;
        if (null !== $opening = $this->operationLinkOpening($operation)) {
            $lines = \array_map(static fn (string $line): string => $opening.$line."\x1b]8;;\x07", $lines);
        }
        $this->writeLines($buffer, $lines, $x, $y, $clip);
    }

    /**
     * @param array{int, int, int, int} $clip
     */
    private function paintRectangle(CellBuffer $buffer, array $operation, int $x, int $y, array $clip, Color $color, array|false|null $sourceColor, MediaContext $media, ?\Closure &$inkTint): void
    {
        [$left, $top, $right, $bottom] = $clip;
        $endX = $x + (int) ceil(($operation['width'] ?? 0) / $this->metrics->cellWidth);
        $endY = $y + (int) ceil(($operation['height'] ?? 0) / $this->metrics->cellHeight);
        $sample = $this->compositor->translucentPaint($buffer, $sourceColor, $media);
        $rewrite = null;
        if (null !== $sample && \is_array($sourceColor)) {
            $overlay = $sourceColor[0];
            $percent = (int) round($sourceColor[1] * 100);
            $inkTint ??= $this->inkTint();
            $rewrite = static fn (string $line): string => $inkTint($line, $overlay, $percent);
        }
        $line = $color->toBackgroundCode().str_repeat(' ', max(0, min($right, $endX) - max($left, $x)))."\x1b[0m";
        for ($row = max($top, $y); $row < min($bottom, $endY); ++$row) {
            if (null === $sample) {
                $buffer->writeAnsiLines([$line], $row, max($left, $x));
                continue;
            }
            for ($column = max($left, $x); $column < min($right, $endX); ++$column) {
                $paint = $sample(($column + 0.5) * $this->metrics->cellWidth, ($row + 0.5) * $this->metrics->cellHeight);
                $buffer->tint($row, $column, 1, substr($paint->toBackgroundCode(), 2, -1), $rewrite);
            }
        }
    }

    /**
     * @param array{int, int, int, int} $clip
     */
    private function paintBorder(CellBuffer $buffer, array $operation, int $x, int $y, int $endX, int $endY, array $clip, Color $color, float $drawAlpha, MediaContext $media, bool $shadowed): void
    {
        [$lines, $alpha] = $this->borders->borderLines($operation, $endX - $x, $endY - $y, $color, $media, $shadowed, $buffer, [$x, $y]);
        if (isset($operation['source']) && null === $alpha) {
            $buffer->setDrawAlpha($drawAlpha);
        }
        $this->writeLines($buffer, $lines, $x, $y, $clip, true, $alpha, $drawAlpha);
    }

    private function shadow(CellBuffer $buffer, array $operation, array $transform, array $clip, float $opacity, float $drawAlpha, ?MediaContext $media = null): void
    {
        $media ??= $this->media;
        $text = 'text-shadow' === $operation['type'];
        $layers = $text ? \array_slice($operation['layers'], 0, 4) : $operation['layers'];
        $ring = null;
        if (!$text) {
            $ordinary = [];
            foreach ($layers as $layer) {
                $columns = $layer['spread'] / $this->metrics->cellWidth;
                if (TerminalShadowGeometry::isRing($layer['x'], $layer['y'], $layer['blur'], $columns, $operation['inset'])) {
                    if (null === $ring || $ring['spread'] < $layer['spread']) {
                        $ring = $layer;
                    }
                } elseif (!$ordinary) {
                    $ordinary[] = $layer;
                }
            }
            $layers = $ordinary;
            if (null !== $ring) {
                $ringSource = TerminalColor::source($ring['color'], $media);
                $buffer->setDrawAlpha($drawAlpha * (\is_array($ringSource) ? $ringSource[1] : 1.0));
                $this->shadowRing($buffer, $operation, $ring, $transform, $clip, $media);
            }
        }
        foreach (array_reverse($layers) as $layer) {
            $omitted = $layer['color-omitted'] ?? false;
            $source = TerminalColor::source($omitted && !$text ? 'rgba(0, 0, 0, 0.5)' : $layer['color'], $media);
            $buffer->setDrawAlpha($drawAlpha * (\is_array($source) ? $source[1] : 1.0));
            $color = $omitted && !$text ? TerminalColor::color('rgba(0, 0, 0, 0.5)', $media) : TerminalColor::color($layer['color'], $media);
            if (!$color instanceof Color) {
                continue;
            }
            $cells = static fn (float $value, float $cell, bool $whole): int => CellQuantization::quantize($value / $cell, $whole);
            $dx = $cells($layer['x'], $this->metrics->cellWidth, !$text && !$operation['inset']);
            $dy = $cells($layer['y'], $this->metrics->cellHeight, !$text && !$operation['inset']);
            if ($text) {
                if (0 === $dx && 0 === $dy) {
                    continue;
                }
                $source = $operation['source'];
                $offset = $transform;
                $offset[4] += max(-2, min(2, $dx)) * $this->metrics->cellWidth;
                $offset[5] += max(-2, min(2, $dy)) * $this->metrics->cellHeight;
                $inside = isset($source['clips']) ? $this->sourceClip($source['clips'], $offset, $clip) : $clip;
                $source['x'] += $offset[4];
                $source['y'] += $offset[5];
                $source['text-decoration-color'] = $color->toHex();
                unset($source['href'], $source['link-id']);
                $this->text($buffer, $source, $inside, $color, $omitted ? min(.5, $opacity) : $opacity, static fn (): Color => $color, $media);
                continue;
            }
            $shadow = new Shadow($dx, $dy, $color, $operation['inset'], max(0, $cells($layer['blur'], $this->metrics->cellWidth, !$operation['inset'])), $cells($layer['spread'], $this->metrics->cellWidth, !$operation['inset']));
            $x = (int) floor(($operation['x'] + $transform[4]) / $this->metrics->cellWidth);
            $y = (int) floor(($operation['y'] + $transform[5]) / $this->metrics->cellHeight);
            $width = (int) ceil($operation['width'] / $this->metrics->cellWidth);
            $height = (int) ceil($operation['height'] / $this->metrics->cellHeight);
            if ($operation['inset']) {
                [$bt, $br, $bb, $bl] = $operation['border-widths'];
                $ix = (int) round($bl / $this->metrics->cellWidth);
                $iy = (int) round($bt / $this->metrics->cellHeight);
                $width = max(0, $width - $ix - (int) round($br / $this->metrics->cellWidth));
                $height = max(0, $height - $iy - (int) round($bb / $this->metrics->cellHeight));
                $x += $ix;
                $y += $iy;
                $bands = TerminalShadowGeometry::fillsBox($layer['x'], $layer['y'], $layer['blur'], $layer['spread'] / $this->metrics->cellWidth) ? [['x' => 0, 'y' => 0, 'width' => $width, 'height' => $height]] : TerminalShadowGeometry::inset($width, $height, $shadow);
                foreach ($bands as &$band) {
                    $band['glyph'] = ' ';
                }
                unset($band);
            } else {
                $bands = TerminalShadowGeometry::outset($width, $height, $shadow)['bands'];
            }
            foreach ($bands as $band) {
                $from = max($clip[0], $x + $band['x']);
                $to = min($clip[2], $x + $band['x'] + $band['width']);
                if ($to <= $from) {
                    continue;
                }
                $style = ' ' === $band['glyph'] ? new Style(null, null, $color) : new Style(null, null, null, $color);
                $line = $style->apply(str_repeat($band['glyph'], $to - $from));
                for ($row = max($clip[1], $y + $band['y']); $row < min($clip[3], $y + $band['y'] + $band['height']); ++$row) {
                    if ($operation['inset']) {
                        $buffer->tint($row, $from, $to - $from, substr($color->toBackgroundCode(), 2, -1));
                    } else {
                        $buffer->writeAnsiLines([$line], $row, $from);
                    }
                }
            }
        }
    }

    private function shadowRing(CellBuffer $buffer, array $operation, array $layer, array $transform, array $clip, ?MediaContext $media = null): void
    {
        $media ??= $this->media;
        $color = TerminalColor::color($layer['color'], $media);
        if (!$color instanceof Color) {
            return;
        }
        $inset = $operation['inset'];
        $width = (int) ceil($operation['width'] / $this->metrics->cellWidth);
        $height = (int) ceil($operation['height'] / $this->metrics->cellHeight);
        $x = (int) floor(($operation['x'] + $transform[4]) / $this->metrics->cellWidth) - ($inset ? 0 : 1);
        $y = (int) floor(($operation['y'] + $transform[5]) / $this->metrics->cellHeight) - ($inset ? 0 : 1);
        $outerWidth = $width + ($inset ? 0 : 2);
        $outerHeight = $height + ($inset ? 0 : 2);
        $pattern = TerminalShadowGeometry::ringPattern($layer['spread'] / $this->metrics->cellWidth, $inset);
        $style = new Style(null, null, null, $color);
        foreach (TerminalShadowGeometry::ringBands($outerWidth, $outerHeight, $pattern) as $band) {
            $from = max($clip[0], $x + $band['x']);
            $to = min($clip[2], $x + $band['x'] + $band['width']);
            if ($to <= $from) {
                continue;
            }
            $line = $style->apply(str_repeat($band['glyph'], $to - $from));
            for ($row = max($clip[1], $y + $band['y']); $row < min($clip[3], $y + $band['y'] + $band['height']); ++$row) {
                $buffer->writeAnsiLines([$line], $row, $from, true);
            }
        }
    }

    private function text(CellBuffer $buffer, array $operation, array $clip, Color $color, float $opacity, ?\Closure $sample = null, ?MediaContext $media = null): void
    {
        $media ??= $this->media;
        $colorDepth = $this->colorDepth;
        [$left, $top, $right, $bottom] = $clip;
        $x = self::textOrigin($operation['x'] / $this->metrics->cellWidth);
        $y = self::textOrigin($operation['y'] / $this->metrics->cellHeight);
        $text = StringUtils::stripControlBytes(AnsiUtils::stripAnsiCodes(StringUtils::sanitizeUtf8($operation['text'])));
        if ($operation['concealed'] ?? false) {
            $text = str_repeat(' ', AnsiUtils::visibleWidth($text));
        }
        $variantPosition = $operation['font-variant-position'] ?? 'normal';
        if (isset($operation['font-variant-caps']) || isset($operation['font-variant-numeric']) || 'normal' !== $variantPosition) {
            $font = new FontStyle($operation['font-family'] ?? 'monospace', (float) ($operation['font-size'] ?? 16), (float) ($operation['height'] ?? 16), (float) ($operation['font-weight'] ?? 400), $operation['direction'] ?? 'ltr', $operation['font-style'] ?? 'normal', 0.0, 0.0, $operation['font-variant-caps'] ?? 'normal', $operation['font-variant-numeric'] ?? 'normal', $variantPosition);
            $text = TerminalTypography::apply($text, $font)['text'];
        }
        if ('normal' === $variantPosition && \in_array($operation['vertical-align'] ?? '', ['super', 'sub'], true)) {
            $text = ScriptText::convert($text, $operation['vertical-align']);
        }
        $figlet = $this->metrics->getFigletFont($operation['font-family'] ?? 'monospace');
        $letters = TerminalSpacing::cells((float) ($operation['letter-spacing'] ?? 0), $this->metrics->cellWidth);
        $words = TerminalSpacing::cells((float) ($operation['word-spacing'] ?? 0), $this->metrics->cellWidth);
        if (null === $figlet && ($letters > 0 || $words > 0)) {
            $text = TerminalSpacing::expand($text, $letters, $words)['text'];
        }
        $direction = $operation['direction'] ?? 'ltr';
        $bidi = Bidi::isEnabled();
        $level = 'rtl' === $direction ? 1 : ('auto' === $direction && $bidi ? Bidi::direction($text) ?? 0 : 0);
        if ($bidi && Bidi::needsReordering($text, $level)) {
            $text = Bidi::reorderLine($text, $level);
        } elseif (!$bidi && 'rtl' === $direction && 'marker' === ($operation['pseudo-element'] ?? null) && !Bidi::terminalReorders() && preg_match('/^((?=[\p{P}\p{S}])\X)(\h+)$/uD', $text, $marker)) {
            $text = $marker[2].$marker[1];
        }
        $decorations = preg_split('/\s+/', $operation['text-decoration-line'] ?? 'none');
        $style = (new Style())->withColor($color);
        $decorationPrefix = '';
        $decorationSuffix = '';
        if (($operation['font-weight'] ?? 400) >= 600) {
            $style = $style->withBold();
        }
        if ($opacity < 1 || ($operation['font-weight'] ?? 400) >= 1 && ($operation['font-weight'] ?? 400) <= 300) {
            $style = $style->withDim();
        }
        if (\in_array($operation['font-style'] ?? 'normal', ['italic', 'oblique'], true)) {
            $style = $style->withItalic();
        }
        if (\in_array('underline', $decorations, true)) {
            $underline = match ($operation['text-decoration-style'] ?? 'solid') {
                'double' => UnderlineStyle::Double,
                'wavy' => UnderlineStyle::Curly,
                'dotted' => UnderlineStyle::Dotted,
                'dashed' => UnderlineStyle::Dashed,
                default => UnderlineStyle::Single,
            };
            $underlineColor = $media->forcedColors ? Color::named('default') : TerminalColor::color($operation['text-decoration-color'] ?? $operation['color'] ?? 'default', $media);
            if ($underlineColor instanceof Color && $underlineColor->toForegroundCode() === $color->toForegroundCode()) {
                $underlineColor = null;
            }
            $decorationPrefix .= UnderlineStyle::Single === $underline ? "\x1b[4m" : "\x1b[4:{$underline->value}m";
            $decorationSuffix = "\x1b[24m".$decorationSuffix;
            if ($underlineColor instanceof Color) {
                $decorationPrefix .= TerminalColor::underlineCode($underlineColor);
                $decorationSuffix = "\x1b[59m".$decorationSuffix;
            }
        }
        if ($operation['reverse'] ?? false) {
            $style = $style->withReverse();
        }
        if (\in_array('line-through', $decorations, true)) {
            $style = $style->withStrikethrough();
        }
        if (\in_array('overline', $decorations, true)) {
            $decorationPrefix .= "\x1b[53m";
            $decorationSuffix = "\x1b[55m".$decorationSuffix;
        }
        $prefix = $decorationPrefix.(\in_array('blink', $decorations, true) ? "\x1b[5m" : '');
        if ($operation['concealed'] ?? false) {
            $prefix .= "\x1b[8m";
        }
        $opening = $this->operationLinkOpening($operation);
        $prefix .= $opening ?? '';
        $suffix = (null !== $opening ? "\x1b]8;;\x07" : '').$decorationSuffix;
        if ($operation['concealed'] ?? false) {
            $suffix .= "\x1b[28m";
        }
        $scale = $media->textSizing ? TextSize::scale($operation['font-size'] ?? 16) : 1;
        $rows = [$text];
        if (null !== $figlet) {
            $rows = FigletText::render($figlet, $text, ...FigletText::spacing($figlet, $text, $letters, $words));
            if (isset($operation['baseline'])) {
                $y = (int) floor($operation['baseline'] / $this->metrics->cellHeight) - $figlet->getBaseline() * $scale;
            }
        }
        foreach ($rows as $index => $text) {
            $rowY = $y + $index * $scale;
            if ($scale > 1 || null !== $sample) {
                $column = $x;
                foreach (grapheme_str_split($text) ?: [] as $grapheme) {
                    $columns = AnsiUtils::visibleWidth($grapheme) * $scale;
                    if ($columns > 0 && $column >= $left && $column + $columns <= $right && $rowY >= $top && $rowY + $scale <= $bottom && (' ' !== $grapheme || ($operation['reverse'] ?? false) || array_intersect($decorations, ['underline', 'line-through', 'overline']))) {
                        $glyphStyle = $style;
                        if (null !== $sample) {
                            $paint = $sample(($column + $columns / 2) * $this->metrics->cellWidth, ($rowY + $scale / 2) * $this->metrics->cellHeight);
                            if (null === $paint) {
                                $column += $columns;
                                continue;
                            }
                            $glyphStyle = $glyphStyle->withColor($paint);
                        }
                        $line = $prefix.$glyphStyle->apply($grapheme).$suffix;
                        if ($scale > 1) {
                            $buffer->writeScaledText($colorDepth?->reduce($line) ?? $line, $scale, $rowY, $column);
                        } else {
                            $this->writeLines($buffer, [$line], $column, $rowY, $clip);
                        }
                    }
                    $column += $columns;
                }
            } else {
                $this->writeLines($buffer, [$prefix.$style->apply($text).$suffix], $x, $rowY, $clip);
            }
        }
    }

    private function backgroundGroup(CellBuffer $buffer, array $operation, array $transform, array $clip, float $opacity, float $drawAlpha, ?MediaContext $media = null): void
    {
        $media ??= $this->media;
        $layers = $operation['layers'];
        if (\count($layers) > 128) {
            throw new LengthException('A background group exceeds its drawing operation budget.');
        }
        $resources = [];
        $reserved = new \SplObjectStorage();
        $bytes = $pixels = $cells = 0;
        $mask = null;
        $hasImage = false;
        foreach ($layers as $index => $layer) {
            $mask ??= $layer['text-mask'] ?? null;
            if ('background-image' !== $layer['type']) {
                continue;
            }
            $hasImage = true;
            $pattern = $layer['pattern'];
            $columns = max(1, min(1000, (int) ceil($pattern['x']['size'] / $this->metrics->cellWidth)));
            $rows = max(1, min(1000, (int) ceil($pattern['y']['size'] / $this->metrics->cellHeight)));
            $resources[$index] = [$this->backgroundImages->get($layer['data'], $layer['mime-type'], 'none' !== ($layer['image-orientation'] ?? 'from-image'), \in_array($layer['image-rendering'] ?? 'auto', ['pixelated', 'crisp-edges'], true), $columns, $rows), $columns, $rows];
            $resource = $resources[$index][0];
            if (null !== $resource && !isset($reserved[$resource])) {
                $reserved[$resource] = true;
                [$imageWidth, $imageHeight] = $resource->peekSize();
                $sampled = $columns * $rows;
                $bytes += \strlen($resource->data);
                $pixels += $imageWidth * $imageHeight + ($sampled > 65536 ? 2 * $sampled : 0);
                $cells += $sampled <= 65536 ? $sampled : 0;
                // Reserve before cellAt() decodes or allocates any resampled GD image or PHP cells.
                if ($bytes > 67108864 || $pixels > 16777216 || $cells > 65536) {
                    throw new LengthException('A background group exceeds its image sampling budget.');
                }
            }
        }
        $image = static function (array $layer, array $point, int $index) use ($resources): array {
            [$image, $columns, $rows] = $resources[$index];
            if (null === $image) {
                return [[0.0, 0.0, 0.0], 0.0];
            }
            $column = min($columns - 1, (int) floor($point[0] / $point[2] * $columns));
            $v = $point[1] / $point[3] * $rows;
            $pixel = $image->cellAt($columns, $rows, $column, min($rows - 1, (int) floor($v)))[($v - floor($v)) < 0.5 ? 0 : 1];

            return null === $pixel ? [[0.0, 0.0, 0.0], 0.0] : [\array_map(static fn (int $v): float => $v / 255, $pixel), 1.0];
        };
        $sample = static fn (float $x, float $y, bool $text = false): array => BackgroundCompositor::sample($layers, $x - $transform[4], $y - $transform[5], $image, $text);
        $x = (int) floor($operation['x'] / $this->metrics->cellWidth);
        $y = (int) floor($operation['y'] / $this->metrics->cellHeight);
        $right = min($clip[2], $x + (int) ceil($operation['width'] / $this->metrics->cellWidth));
        $bottom = min($clip[3], $y + (int) ceil($operation['height'] / $this->metrics->cellHeight));
        $backdrop = Color::hex(ColorScheme::Light === $media->colorScheme ? '#ffffff' : '#000000');
        for ($row = max($y, $clip[1]); $row < $bottom; ++$row) {
            for ($column = max($x, $clip[0]); $column < $right; ++$column) {
                $pixels = [];
                $coverage = 0.0;
                [$underTop, $underBottom] = $buffer->getPaintedPixels($row, $column);
                foreach ([0.25, 0.75] as $half => $offset) {
                    [$rgb, $alpha] = $sample(($column + 0.5) * $this->metrics->cellWidth, ($row + ($hasImage ? $offset : 0.5)) * $this->metrics->cellHeight);
                    if ($alpha <= 0) {
                        $pixels[] = null;
                        continue;
                    }
                    $coverage = max($coverage, $alpha);
                    $paint = TerminalColor::fromSrgb($rgb);
                    if ($alpha < 1) {
                        $under = 0 === $half ? $underTop : $underBottom;
                        $paint = (null === $under ? $backdrop : Color::rgb(...$under))->mix($paint, (int) round($alpha * 100));
                    }
                    $pixels[] = $paint;
                }
                $buffer->setDrawAlpha($drawAlpha * $coverage);
                [$top, $bottomPixel] = $pixels;
                if (null === $top && null === $bottomPixel) {
                    continue;
                }
                if (!$hasImage) {
                    $this->writeLines($buffer, [$top->toBackgroundCode()." \x1b[0m"], $column, $row, $clip);
                } else {
                    if (null === $top && $underTop !== $underBottom && null !== $underTop) {
                        $top = Color::rgb(...$underTop);
                    }
                    if (null === $bottomPixel && $underTop !== $underBottom && null !== $underBottom) {
                        $bottomPixel = Color::rgb(...$underBottom);
                    }
                    $line = TerminalRaster::cell(null === $top ? null : array_values($top->toRgb()), null === $bottomPixel ? null : array_values($bottomPixel->toRgb()), false);
                    $this->writeLines($buffer, [$line."\x1b[0m"], $column, $row, $clip);
                }
            }
        }
        if (null !== $mask) {
            $glyph = function (float $x, float $y) use ($sample, $buffer, $backdrop, $drawAlpha): ?Color {
                [$rgb, $alpha] = $sample($x, $y, true);
                $buffer->setDrawAlpha($drawAlpha * $alpha);
                if ($alpha <= 0) {
                    return null;
                }
                $paint = TerminalColor::fromSrgb($rgb);
                if ($alpha < 1) {
                    $under = $buffer->getBackgroundColor((int) floor($y / $this->metrics->cellHeight), (int) floor($x / $this->metrics->cellWidth)) ?? $backdrop;
                    $paint = $under->mix($paint, (int) round($alpha * 100));
                }

                return $paint;
            };
            $this->textMask($buffer, ['text-mask' => $mask, 'type' => 'background-group'], $transform, $clip, $opacity, $glyph, $drawAlpha, $media);
        }
    }

    private function textMask(CellBuffer $buffer, array $operation, array $transform, array $clip, float $opacity, ?\Closure $paint = null, float $drawAlpha = 1.0, ?MediaContext $media = null): void
    {
        $media ??= $this->media;
        $image = null;
        if ('background-image' === $operation['type']) {
            $pattern = $operation['pattern'];
            $columns = max(1, min(1000, (int) ceil($pattern['x']['size'] / $this->metrics->cellWidth)));
            $rows = max(1, min(1000, (int) ceil($pattern['y']['size'] / $this->metrics->cellHeight)));
            $image = $this->backgroundImages->get($operation['data'], $operation['mime-type'], 'none' !== ($operation['image-orientation'] ?? 'from-image'), \in_array($operation['image-rendering'] ?? 'auto', ['pixelated', 'crisp-edges'], true), $columns, $rows);
        }
        $sample = $paint ?? function (float $x, float $y) use ($operation, $image, $buffer, $drawAlpha, $media): ?Color {
            if ('rectangle' === $operation['type']) {
                $source = TerminalColor::source($operation['color'], $media);
                $buffer->setDrawAlpha($drawAlpha * (\is_array($source) ? $source[1] : 1.0));
                $color = TerminalColor::color($operation['color'], $media);

                return $color instanceof Color ? $color : null;
            }
            if ('gradient' === $operation['type']) {
                $point = [$x - $operation['x'], $y - $operation['y']];
                if (isset($operation['pattern'])) {
                    $point = BackgroundGeometry::sample($operation['pattern'], ...$point);
                    if (null === $point) {
                        return null;
                    }
                }
                [$rgba, $alpha] = GradientGeometry::sample($operation['gradient'], $point[0], $point[1]);
                if ($alpha <= 0) {
                    return null;
                }
                $buffer->setDrawAlpha($drawAlpha * $alpha);
                $color = TerminalColor::fromSrgb($rgba);
                if ($alpha < 1) {
                    $under = $buffer->getBackgroundColor((int) floor($y / $this->metrics->cellHeight), (int) floor($x / $this->metrics->cellWidth)) ?? Color::hex(ColorScheme::Light === $media->colorScheme ? '#ffffff' : '#000000');
                    $color = $under->mix($color, (int) round($alpha * 100));
                }

                return $color;
            }
            if (null === $image) {
                return null;
            }
            $pattern = $operation['pattern'];
            $columns = max(1, min(1000, (int) ceil($pattern['x']['size'] / $this->metrics->cellWidth)));
            $rows = max(1, min(1000, (int) ceil($pattern['y']['size'] / $this->metrics->cellHeight)));
            $pixels = [];
            foreach ([-0.25, 0.25] as $half) {
                $point = BackgroundGeometry::sample($pattern, $x - $operation['x'], $y + $half * $this->metrics->cellHeight - $operation['y']);
                if (null === $point) {
                    continue;
                }
                $column = min($columns - 1, (int) floor($point[0] / $point[2] * $columns));
                $v = $point[1] / $point[3] * $rows;
                $pixel = $image->cellAt($columns, $rows, $column, min($rows - 1, (int) floor($v)))[($v - floor($v)) < 0.5 ? 0 : 1];
                if (null !== $pixel) {
                    $pixels[] = $pixel;
                }
            }
            if (!$pixels) {
                return null;
            }
            $color = $pixels[0];
            if (isset($pixels[1])) {
                $color = [intdiv($color[0] + $pixels[1][0], 2), intdiv($color[1] + $pixels[1][1], 2), intdiv($color[2] + $pixels[1][2], 2)];
            }

            $buffer->setDrawAlpha($drawAlpha);

            return Color::rgb(...$color);
        };
        foreach ($operation['text-mask'] as $run) {
            $matrix = $run['matrix'];
            $translation = [1.0, 0.0, 0.0, 1.0] === \array_slice($matrix, 0, 4) ? [$matrix[4], $matrix[5]] : [0.0, 0.0];
            $run['x'] += $transform[4] + $translation[0];
            $run['y'] += $transform[5] + $translation[1];
            $inside = $clip;
            $inside = $this->sourceClip($run['clips'], $transform, $clip);
            $this->text($buffer, $run, $inside, Color::named('default'), $opacity, $sample, $media);
        }
    }

    /** @return array{list<string>, int, int} */
    private function fractionalImage(string $data, array $operation, int $columns, int $rows, int $x, int $y, array $clip): array
    {
        $right = min($clip[2], $x + 1000, (int) ceil(($operation['x'] + $operation['width']) / $this->metrics->cellWidth));
        $bottom = min($clip[3], $y + 1000, (int) ceil(($operation['y'] + $operation['height']) / $this->metrics->cellHeight));
        $x = max($clip[0], $x);
        $y = max($clip[1], $y);
        $width = max(0, $right - $x);
        $height = max(0, $bottom - $y);
        if (0 === $width || 0 === $height) {
            return [[], $x, $y];
        }
        $image = new RasterImage($data)->withRendering('none' !== strtolower(trim($operation['image-orientation'] ?? 'from-image')), \in_array(strtolower(trim($operation['image-rendering'] ?? 'auto')), ['pixelated', 'crisp-edges'], true));
        if (!$image->isDrawable()) {
            return [[], $x, $y];
        }
        $lines = [];
        for ($row = 0; $row < $height; ++$row) {
            $line = '';
            for ($column = 0; $column < $width; ++$column) {
                $pixels = [];
                foreach ([0.25, 0.75] as $half) {
                    $u = (($x + $column + 0.5) * $this->metrics->cellWidth - $operation['x']) / $operation['width'];
                    $v = (($y + $row + $half) * $this->metrics->cellHeight - $operation['y']) / $operation['height'];
                    if ($u < 0 || $u >= 1 || $v < 0 || $v >= 1) {
                        $pixels[] = null;
                        continue;
                    }
                    $v *= $rows;
                    $pixels[] = $image->cellAt($columns, $rows, min($columns - 1, (int) floor($u * $columns)), min($rows - 1, (int) floor($v)))[($v - floor($v)) < 0.5 ? 0 : 1];
                }
                [$top, $bottom] = $pixels;
                $line .= TerminalRaster::cell($top, $bottom);
            }
            $lines[] = $line."\x1b[0m";
        }

        return [$lines, $x, $y];
    }

    private function backgroundImage(CellBuffer $buffer, array $operation, array $clip): void
    {
        $pattern = $operation['pattern'];
        $tileWidth = $pattern['x']['size'];
        $tileHeight = $pattern['y']['size'];
        if ($tileWidth <= 0 || $tileHeight <= 0) {
            return;
        }
        $columns = max(1, min(1000, (int) ceil($tileWidth / $this->metrics->cellWidth)));
        $rows = max(1, min(1000, (int) ceil($tileHeight / $this->metrics->cellHeight)));
        $image = $this->backgroundImages->get($operation['data'], $operation['mime-type'], 'none' !== ($operation['image-orientation'] ?? 'from-image'), \in_array($operation['image-rendering'] ?? 'auto', ['pixelated', 'crisp-edges'], true), $columns, $rows);
        if (null === $image) {
            return;
        }
        $x = (int) floor($operation['x'] / $this->metrics->cellWidth);
        $y = (int) floor($operation['y'] / $this->metrics->cellHeight);
        $right = min($clip[2], $x + (int) ceil($operation['width'] / $this->metrics->cellWidth));
        $bottom = min($clip[3], $y + (int) ceil($operation['height'] / $this->metrics->cellHeight));
        if ($operation['x'] != $x * $this->metrics->cellWidth || $operation['y'] != $y * $this->metrics->cellHeight) {
            $right = min($clip[2], $x + 1000, (int) ceil(($operation['x'] + $operation['width']) / $this->metrics->cellWidth));
            $bottom = min($clip[3], $y + 1000, (int) ceil(($operation['y'] + $operation['height']) / $this->metrics->cellHeight));
        }
        for ($row = max($y, $clip[1]); $row < $bottom; ++$row) {
            for ($column = max($x, $clip[0]); $column < $right; ++$column) {
                $pixels = [];
                foreach ([0.25, 0.75] as $half) {
                    $sample = BackgroundGeometry::sample($pattern, ($column + 0.5) * $this->metrics->cellWidth - $operation['x'], ($row + $half) * $this->metrics->cellHeight - $operation['y']);
                    if (null === $sample) {
                        $pixels[] = null;
                        continue;
                    }
                    $u = min($columns - 1, (int) floor($sample[0] / $sample[2] * $columns));
                    $v = $sample[1] / $sample[3] * $rows;
                    $pixelRow = min($rows - 1, (int) floor($v));
                    $pixels[] = $image->cellAt($columns, $rows, $u, $pixelRow)[($v - floor($v)) < 0.5 ? 0 : 1];
                }
                [$topPixel, $bottomPixel] = $pixels;
                if (null === $topPixel && null === $bottomPixel) {
                    continue;
                }
                if (null === $topPixel || null === $bottomPixel) {
                    [$underTop, $underBottom] = $buffer->getPaintedPixels($row, $column);
                    if ($underTop !== $underBottom) {
                        $topPixel ??= $underTop;
                        $bottomPixel ??= $underBottom;
                    }
                }
                $line = TerminalRaster::cell($topPixel, $bottomPixel, false);
                $this->writeLines($buffer, [$line."\x1b[0m"], $column, $row, $clip);
            }
        }
    }

    private function writeLines(CellBuffer $buffer, array $lines, int $x, int $y, array $clip, bool $border = false, ?\Closure $alpha = null, float $drawAlpha = 1.0): void
    {
        [$left, $top, $right, $bottom] = $clip;
        $borderSpan = $border ? [$y, $y + \count($lines), $x, $x + AnsiUtils::visibleWidth($lines[0] ?? '')] : null;
        foreach ($lines as $row => $line) {
            if ($row + $y < $top || $row + $y >= $bottom) {
                continue;
            }
            $start = max(0, $left - $x);
            $length = max(0, min($right - $x, AnsiUtils::visibleWidth($line)) - $start);
            $line = AnsiUtils::sliceToWidth($line, $start, $length);
            if (null === $alpha) {
                $buffer->writeAnsiLines([$line], $row + $y, $x + $start, true, $borderSpan);
                continue;
            }
            foreach (AnsiUtils::walkCells($line) as $cell) {
                if ($cell['width'] <= 0) {
                    continue;
                }
                $buffer->setDrawAlpha($drawAlpha * $alpha($start + $cell['col'], $row));
                $buffer->writeAnsiLines([AnsiUtils::sliceByColumn($line, $cell['col'], $cell['width'], true)], $row + $y, $x + $start + $cell['col'], true, $borderSpan);
            }
        }
    }

    private function sourceClip(array $regions, array $transform, array $clip): array
    {
        $inside = $clip;
        foreach ($regions as $region) {
            $matrix = $region['matrix'];
            $translation = [1.0, 0.0, 0.0, 1.0] === \array_slice($matrix, 0, 4) ? [$matrix[4], $matrix[5]] : [0.0, 0.0];
            $x = (int) floor(($region['x'] + $transform[4] + $translation[0]) / $this->metrics->cellWidth);
            $y = (int) floor(($region['y'] + $transform[5] + $translation[1]) / $this->metrics->cellHeight);
            if ($region['clip-left'] ?? $region['clip-x']) {
                $inside[0] = max($inside[0], $x);
            }
            if ($region['clip-right'] ?? $region['clip-x']) {
                $inside[2] = min($inside[2], $x + (int) ceil($region['width'] / $this->metrics->cellWidth));
            }
            if ($region['clip-y']) {
                $inside[1] = max($inside[1], $y);
                $inside[3] = min($inside[3], $y + (int) ceil($region['height'] / $this->metrics->cellHeight));
            }
        }

        return $inside;
    }

    /**
     * @param list<string>                                                                                                             $lines
     * @param list<array{index: int, text: string, x: float, y: float, size: float, anchor: string, color: array{int, int, int}|null}> $labels
     * @param array{int, int, int}                                                                                                     $currentColor
     *
     * @return list<string>
     */
    private static function svgLabels(array $lines, array $labels, array $currentColor): array
    {
        $rows = \count($lines);
        $cells = [];
        foreach ($lines as $row => $line) {
            preg_match_all('/((?:\e\[[0-9;:]*m)*)([^\e])/su', (string) preg_replace('/(?:\e\[[0-9;:]*m)+$/', '', $line), $matches, \PREG_SET_ORDER);
            $cells[$row] = \array_map(static fn (array $match): array => [$match[1], $match[2]], $matches);
        }
        $columns = \count($cells[0] ?? []);
        $taken = [];
        foreach ($labels as $label) {
            $row = (int) floor($label['y'] * $rows);
            $text = str_replace(["\t", "\n"], '', StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($label['text'])));
            $width = AnsiUtils::visibleWidth($text);
            if ($row < 0 || $row >= $rows || 0 === $width) {
                continue;
            }
            $column = (int) round($label['x'] * $columns - match ($label['anchor']) {
                'middle' => $width / 2,
                'end' => $width,
                default => 0,
            });
            [$r, $g, $b] = $label['color'] ?? $currentColor;
            foreach (grapheme_str_split($text) ?: [] as $grapheme) {
                $graphemeWidth = max(1, AnsiUtils::visibleWidth($grapheme));
                if ($column >= 0 && $column + $graphemeWidth <= $columns && !isset($taken[$row][$column]) && !isset($taken[$row][$column + $graphemeWidth - 1])) {
                    $under = preg_match('/^\e\[38;2;(\d+);(\d+);(\d+);48;2;(\d+);(\d+);(\d+)m$/', $cells[$row][$column][0], $m) ? ';48;2;'.intdiv((int) $m[1] + (int) $m[4], 2).';'.intdiv((int) $m[2] + (int) $m[5], 2).';'.intdiv((int) $m[3] + (int) $m[6], 2) : '';
                    $cells[$row][$column] = ["\x1b[0m\x1b[38;2;{$r};{$g};{$b}{$under}m", $grapheme];
                    $taken[$row][$column] = true;
                    for ($i = 1; $i < $graphemeWidth; ++$i) {
                        $cells[$row][$column + $i] = ['', ''];
                        $taken[$row][$column + $i] = true;
                    }
                }
                $column += $graphemeWidth;
            }
        }
        foreach ($cells as $row => $rowCells) {
            $lines[$row] = implode('', \array_map(static fn (array $cell): string => $cell[0].$cell[1], $rowCells))."\x1b[0m";
        }

        return $lines;
    }

    private function imageMapLinks(CellBuffer $buffer, array $operation, array $clip, int $operationIndex): void
    {
        $box = $operation['image-map-bounds'] ?? $operation;
        if ($box['width'] <= 0 || $box['height'] <= 0) {
            return;
        }
        $left = (int) max($clip[0], min($clip[2], floor($box['x'] / $this->metrics->cellWidth)));
        $right = (int) max($clip[0], min($clip[2], ceil(($box['x'] + $box['width']) / $this->metrics->cellWidth)));
        $top = (int) max($clip[1], min($clip[3], floor($box['y'] / $this->metrics->cellHeight)));
        $bottom = (int) max($clip[1], min($clip[3], ceil(($box['y'] + $box['height']) / $this->metrics->cellHeight)));
        $opening = $this->operationLinkOpening($operation);
        $fallback = null === $opening ? '' : substr($opening, 4, -1);
        $links = [];
        for ($row = $top; $row < $bottom; ++$row) {
            for ($column = $left; $column < $right; ++$column) {
                $x = ($column + .5) * $this->metrics->cellWidth - $box['x'];
                $y = ($row + .5) * $this->metrics->cellHeight - $box['y'];
                if ($x < 0 || $x >= $box['width'] || $y < 0 || $y >= $box['height']) {
                    continue;
                }
                $link = $fallback;
                foreach ($operation['regions'] as $regionIndex => $region) {
                    if (ImageMap::contains($region, $x, $y)) {
                        if (!isset($links[$regionIndex])) {
                            $opening = $this->operationLinkOpening(array_replace($region, ['link-id' => 'tui-area-'.$operationIndex.'-'.$regionIndex]));
                            $links[$regionIndex] = null === $opening ? '' : substr($opening, 4, -1);
                        }
                        $link = $links[$regionIndex];
                        break;
                    }
                }
                $buffer->setHyperlink($row, $column, $link);
            }
        }
    }

    private function operationLinkOpening(array $operation): ?string
    {
        $href = $operation['href'] ?? null;
        $linkId = $operation['link-id'] ?? null;
        $linkId = \is_string($linkId) && !preg_match('/[\x00-\x20\x7f:;]/', $linkId) ? $linkId : '';

        return \is_string($href) && !preg_match('/[\x00-\x20\x7f]/', $href) ? TerminalHyperlink::opening($href, $linkId) : null;
    }

    /**
     * @return \Closure(string, Color, int): string
     */
    private function inkTint(): \Closure
    {
        $paint = Color::rgb(0, 0, 0);
        $percent = 0;
        $rewriter = new ColorRewriter(static function (array $rgb, array $background) use (&$paint, &$percent): array {
            return array_values(Color::rgb(...$rgb)->mix($paint, $percent)->toRgb());
        }, $this->media->colorScheme);

        return static function (string $line, Color $source, int $amount) use ($rewriter, &$paint, &$percent): string {
            $paint = $source;
            $percent = $amount;

            return $rewriter->line($line, $source->toHex().':'.$amount);
        };
    }

    private static function textOrigin(float $cells): int
    {
        $nearest = round($cells);
        if (abs($cells - $nearest) <= 8 * \PHP_FLOAT_EPSILON * max(1.0, abs($cells))) {
            return (int) $nearest;
        }

        return (int) floor($cells);
    }

    /**
     * The rows that the operations changed between two lists paint, from the operations both lists start and end with.
     *
     * @param list<array<string, mixed>> $before
     * @param list<array<string, mixed>> $after
     *
     * @return array{int, int}|null Null when a list holds an operation that paints outside its rows, or a clip changed
     */
    private function changedRows(array $before, array $after): ?array
    {
        $shared = min(\count($before), \count($after));
        for ($start = 0; $start < $shared && $before[$start] === $after[$start]; ++$start) {
        }
        for ($end = 0; $end < $shared - $start && $before[\count($before) - 1 - $end] === $after[\count($after) - 1 - $end]; ++$end) {
        }
        $top = \PHP_INT_MAX;
        $bottom = \PHP_INT_MIN;
        foreach ([[$before, \count($before) - $end], [$after, \count($after) - $end]] as [$operations, $stop]) {
            foreach ($operations as $index => $operation) {
                if (!isset(self::ROW_BOUND_OPERATIONS[$operation['type']]) || isset($operation['source']) || isset($operation['text-mask']) || !$this->paintsInItsRows($operation)) {
                    return null;
                }
                if ($index < $start || $index >= $stop) {
                    continue;
                }
                if ('scrollbar' === $operation['type']) {
                    // The thumb lies on the track
                    [$firstRow, $endRow] = $this->operationRows($operation['track']);
                } elseif (!isset($operation['x'], $operation['y']) || \in_array($operation['type'], ['push-clip', 'pop-clip'], true)) {
                    return null;
                } else {
                    [$firstRow, $endRow] = $this->operationRows($operation);
                }
                $top = min($top, $firstRow);
                $bottom = max($bottom, $endRow);
            }
        }

        return \PHP_INT_MAX === $top ? [0, 0] : [$top, $bottom];
    }

    /**
     * The rows an operation that paints in its own rows can paint: text starts in the row its top rounds to, which
     * may be the row after the one its top is in, even when it is empty.
     *
     * @return array{int, int}
     */
    /**
     * The row of a rectangle of at most one cell that straddles two rows: it takes the upper one, like text, unless text
     * painted before it is there and not in the lower one, as with a thin bar below the text of a tab, grown to a cell.
     */
    private function rowBesideText(array $operation, int $x, int $endX, int $y, int $endY): int
    {
        if ($endY !== $y + 2 || ($operation['height'] ?? 0) > $this->metrics->cellHeight || !$this->textCells) {
            return $y;
        }
        $overlaps = fn (int $row): bool => array_any($this->textCells[$row] ?? [], static fn (array $cells): bool => $cells[0] < $endX && $cells[1] > $x);

        return $overlaps($y) && !$overlaps($y + 1) ? $y + 1 : $y;
    }

    private function operationRows(array $operation): array
    {
        return [(int) floor($operation['y'] / $this->metrics->cellHeight), (int) ceil(($operation['y'] + ($operation['height'] ?? 0)) / $this->metrics->cellHeight) + 1];
    }

    /** Figlet letters and text in larger cells take rows of their own, from the baseline down. */
    private function paintsInItsRows(array $operation): bool
    {
        return 'text' !== $operation['type'] || null === $this->metrics->getFigletFont($operation['font-family'] ?? 'monospace') && (!$this->media->textSizing || 1 === TextSize::scale($operation['font-size'] ?? 16));
    }
}
