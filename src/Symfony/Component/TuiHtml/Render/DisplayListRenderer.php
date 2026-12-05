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

use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Exception\UnexpectedValueException;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\Filter;
use Symfony\Component\HtmlRenderer\Paint\GradientGeometry;
use Symfony\Component\HtmlRenderer\Vector\Geometry;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\Util\StringUtils;
use Symfony\Component\TuiHtml\Internal\BorderJunctions;
use Symfony\Component\TuiHtml\Internal\TerminalColor;
use Symfony\Component\TuiHtml\Internal\TerminalHyperlink;
use Symfony\Component\TuiHtml\Internal\TerminalRaster;
use Symfony\Component\TuiHtml\Internal\TextMarkers;
use Symfony\Component\TuiHtml\Internal\TextSize;
use Symfony\Component\TuiHtml\Style\Border;
use Symfony\Component\TuiHtml\Style\BorderPattern;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\CursorShape;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Style\RasterImage;
use Symfony\Component\TuiHtml\Style\UnderlineStyle;
use Symfony\Component\TuiHtml\Style\VectorImage;

/**
 * @internal
 */
final class DisplayListRenderer
{
    /** Operations whose paint stays in the rows of their own bounds, the only ones a partial paint follows. */
    private const ROW_BOUND_OPERATIONS = ['text' => true, 'rectangle' => true, 'border' => true, 'caret' => true, 'scrollbar' => true, 'push-clip' => true, 'pop-clip' => true];

    private readonly \Symfony\Component\TuiHtml\Internal\BackgroundImageCache $backgroundImages;
    private readonly ?ColorDepth $colorDepth;
    private int $paintedRows = 0;

    public function __construct(private readonly TerminalTextMeasurer $metrics = new TerminalTextMeasurer(), private readonly MediaContext $media = new MediaContext(), ?\Symfony\Component\TuiHtml\Internal\BackgroundImageCache $backgroundImages = null)
    {
        $this->backgroundImages = $backgroundImages ?? new \Symfony\Component\TuiHtml\Internal\BackgroundImageCache();
        $this->colorDepth = $media->colors < MediaContext::TRUE_COLORS ? new ColorDepth($media->colors) : null;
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

    /** @internal */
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
        if ($columns < 1 || $rows < 1) {
            return [];
        }
        $buffer = new CellBuffer($columns, $rows, true);
        $clips = [$clip];
        $media = $this->media;
        $unforcedMedia = null;
        $colorDepth = $this->colorDepth;
        $transforms = [[1.0, 0.0, 0.0, 1.0, 0.0, 0.0]];
        $cursor = null;
        $inkTint = null;
        $opacities = [1.0];
        // Coverage is relative to the source group opacity; RGB keeps its terminal blending policy.
        $coverageBasis = 1.0;
        $opacityCoverage = [];
        $filterLayers = $maskLayers = $shadowLayers = [];
        $maskSkip = $temporaryCells = 0;
        $temporaryKinds = [];
        $maskSeen = $shadowSeen = false;
        try {
            foreach ($list as $operationIndex => $operation) {
                $media = $this->media;
                if ($media->forcedColors && 'none' === ($operation['forced-color-adjust'] ?? null)) {
                    $media = $unforcedMedia ??= $media->withForcedColors(false);
                }
                if ($maskSkip > 0) {
                    if ('push-mask' === $operation['type']) {
                        ++$maskSkip;
                        continue;
                    }
                    if ('pop-mask' === $operation['type']) {
                        --$maskSkip;
                        continue;
                    }
                    if (!\in_array($operation['type'], ['push-transform', 'pop-transform', 'push-clip', 'pop-clip', 'image-map'], true)) {
                        continue;
                    }
                }
                if ('push-mask' === $operation['type']) {
                    $maskSeen = true;
                    if ('alpha' !== ($operation['mode'] ?? 'alpha')) {
                        throw new UnexpectedValueException('Only resolved alpha image masks are supported.');
                    }
                    $source = $operation['source'];
                    $pattern = $operation['pattern'];
                    if ($media->forcedColors || null === $source || $pattern['x']['size'] <= 0 || $pattern['y']['size'] <= 0 || $operation['clip']['width'] <= 0 || $operation['clip']['height'] <= 0 || $opacities[array_key_last($opacities)] <= 0) {
                        $maskSkip = 1;
                        continue;
                    }
                    $maskColumns = max(1, min(1000, (int) ceil($pattern['x']['size'] / $this->metrics->cellWidth)));
                    $maskRows = max(1, min(1000, (int) ceil($pattern['y']['size'] / $this->metrics->cellHeight)));
                    if ($columns * $rows > 65536 - $temporaryCells || \count($temporaryKinds) >= 64) {
                        throw new LengthException('Mask groups exceed the temporary cell budget.');
                    }
                    $image = $this->backgroundImages->get($source['data'], $source['mime-type'], true, false, $maskColumns, $maskRows, true);
                    if (null === $image) {
                        $maskSkip = 1;
                        continue;
                    }
                    $temporaryCells += $columns * $rows;
                    $temporaryKinds[] = 'mask';
                    $maskLayers[] = [$buffer, $operation, $image, $maskColumns, $maskRows, $transforms[array_key_last($transforms)], $opacities, $cursor, $coverageBasis];
                    $buffer = new CellBuffer($columns, $rows, true, true);
                    $opacities = [1.0];
                    $coverageBasis = 1.0;
                    continue;
                }
                if ('pop-mask' === $operation['type']) {
                    if (!$temporaryKinds || 'mask' !== $temporaryKinds[array_key_last($temporaryKinds)]) {
                        throw new UnexpectedValueException('Mask groups must close in nesting order.');
                    }
                    array_pop($temporaryKinds);
                    if ($maskLayers) {
                        [$parent, $mask, $image, $maskColumns, $maskRows, $matrix, $parentOpacities, $parentCursor, $parentBasis] = array_pop($maskLayers);
                        $this->compositeMask($parent, $buffer, $mask, $image, $maskColumns, $maskRows, $matrix, $parentOpacities[array_key_last($parentOpacities)], $parentBasis);
                        if (null !== $cursor && $cursor !== $parentCursor && !$this->maskPixel($mask, $image, $maskColumns, $maskRows, $matrix, ($cursor[0] + 0.5) * $this->metrics->cellWidth, ($cursor[1] + 0.5) * $this->metrics->cellHeight)) {
                            $cursor = $parentCursor;
                        }
                        $buffer = $parent;
                        $opacities = $parentOpacities;
                        $coverageBasis = $parentBasis;
                        $temporaryCells -= $columns * $rows;
                    }
                    continue;
                }
                if ('push-drop-shadow' === $operation['type']) {
                    $shadowSeen = true;
                    if ($columns * $rows > 65536 - $temporaryCells || \count($temporaryKinds) >= 64) {
                        throw new LengthException('Shadow groups exceed the temporary cell budget.');
                    }
                    $temporaryCells += $columns * $rows;
                    $temporaryKinds[] = 'shadow';
                    $shadowLayers[] = [$buffer, $operation, $transforms[array_key_last($transforms)], $clips[array_key_last($clips)], $opacities[array_key_last($opacities)], $coverageBasis];
                    $buffer = new CellBuffer($columns, $rows, true, true);
                    $coverageBasis = $opacities[array_key_last($opacities)];
                    continue;
                }
                if ('pop-drop-shadow' === $operation['type']) {
                    if (!$shadowLayers || 'shadow' !== ($temporaryKinds[array_key_last($temporaryKinds)] ?? null)) {
                        throw new UnexpectedValueException('Shadow groups must close in nesting order.');
                    }
                    [$parent, $shadow, $matrix, $clip, $opacity, $parentBasis] = array_pop($shadowLayers);
                    array_pop($temporaryKinds);
                    $temporaryCells -= $columns * $rows;
                    $this->compositeDropShadow($parent, $buffer, $shadow, $matrix, $clip, $opacity, $columns, $rows, $parentBasis, $media);
                    $this->compositeFilter($parent, $buffer, null, $media, $parentBasis > 0 ? $coverageBasis / $parentBasis : 0.0);
                    $coverageBasis = $parentBasis;
                    $buffer = $parent;
                    continue;
                }
                if ('push-filter' === $operation['type']) {
                    if (($maskLayers || $shadowLayers) && ($columns * $rows > 65536 - $temporaryCells || \count($temporaryKinds) >= 64)) {
                        throw new LengthException('Mask groups exceed the temporary cell budget.');
                    }
                    $temporaryCells += $columns * $rows;
                    $temporaryKinds[] = 'filter';
                    $filterLayers[] = [$buffer, new Filter($operation['functions'])];
                    $buffer = new CellBuffer($columns, $rows, true, true);
                    continue;
                }
                if ('pop-filter' === $operation['type']) {
                    if (($maskLayers || $shadowLayers) && 'filter' !== ($temporaryKinds[array_key_last($temporaryKinds)] ?? null)) {
                        throw new UnexpectedValueException('Masked filter groups must close in nesting order.');
                    }
                    if ($filterLayers) {
                        [$parent, $filter] = array_pop($filterLayers);
                        array_pop($temporaryKinds);
                        $temporaryCells -= $columns * $rows;
                        $this->compositeFilter($parent, $buffer, $filter, $media);
                        $buffer = $parent;
                    }
                    continue;
                }
                if ('push-opacity' === $operation['type']) {
                    $next = $opacities[array_key_last($opacities)] * max(0.0, min(1.0, $operation['opacity']));
                    $capture = null;
                    if ($shadowLayers && $next > 0) {
                        if ($columns * $rows > 65536 - $temporaryCells || \count($temporaryKinds) >= 64) {
                            throw new LengthException('Opacity groups exceed the temporary cell budget.');
                        }
                        $temporaryCells += $columns * $rows;
                        $temporaryKinds[] = 'opacity';
                        $capture = [$buffer, $coverageBasis];
                        $buffer->beginCoverageGroup();
                        $coverageBasis = $next;
                    }
                    $opacityCoverage[] = $capture;
                    $opacities[] = $next;
                    continue;
                }
                if ('pop-opacity' === $operation['type']) {
                    if (\count($opacities) > 1) {
                        if (null !== ($capture = array_pop($opacityCoverage))) {
                            if ($capture[0] !== $buffer || 'opacity' !== ($temporaryKinds[array_key_last($temporaryKinds)] ?? null)) {
                                throw new UnexpectedValueException('Opacity groups must close in nesting order.');
                            }
                            $buffer->endCoverageGroup($capture[1] > 0 ? $coverageBasis / $capture[1] : 0.0);
                            $coverageBasis = $capture[1];
                            array_pop($temporaryKinds);
                            $temporaryCells -= $columns * $rows;
                        }
                        array_pop($opacities);
                    }
                    continue;
                }
                if ('push-transform' === $operation['type']) {
                    $matrix = $operation['matrix'];
                    $current = $transforms[array_key_last($transforms)];
                    $translation = abs($matrix[0] - 1) < 1e-9 && abs($matrix[1]) < 1e-9 && abs($matrix[2]) < 1e-9 && abs($matrix[3] - 1) < 1e-9;
                    $transforms[] = $translation ? Geometry::multiply($current, $matrix) : $current;
                    continue;
                }
                if ('pop-transform' === $operation['type']) {
                    if (\count($transforms) > 1) {
                        array_pop($transforms);
                    }
                    continue;
                }
                $clip = $clips[array_key_last($clips)];
                [$left, $top, $right, $bottom] = $clip;
                if ('pop-clip' === $operation['type']) {
                    if (\count($clips) > 1) {
                        array_pop($clips);
                    }
                    continue;
                }
                $drawAlpha = $coverageBasis > 0 ? $opacities[array_key_last($opacities)] / $coverageBasis : 0.0;
                $buffer->setDrawAlpha($drawAlpha);
                if (\in_array($operation['type'], ['box-shadow', 'text-shadow'], true)) {
                    if (!$media->forcedColors && $opacities[array_key_last($opacities)] > 0) {
                        $this->shadow($buffer, $operation, $transforms[array_key_last($transforms)], $clip, $opacities[array_key_last($opacities)], $drawAlpha, $media);
                    }
                    continue;
                }
                if ('scrollbar' === $operation['type']) {
                    if ($left < $right && $top < $bottom && $opacities[array_key_last($opacities)] > 0) {
                        $this->scrollbar($buffer, $operation, $transforms[array_key_last($transforms)], $clip, $opacities[array_key_last($opacities)], $drawAlpha, $media);
                    }

                    continue;
                }
                if ('line' === $operation['type']) {
                    if ($left < $right && $top < $bottom && $opacities[array_key_last($opacities)] > 0) {
                        $this->line($buffer, $operation, $transforms[array_key_last($transforms)], $clip, $opacities[array_key_last($opacities)], $drawAlpha, $media);
                    }

                    continue;
                }
                if (!isset($operation['x'], $operation['y'])) {
                    continue;
                }
                $transform = $transforms[array_key_last($transforms)];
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
                if ('push-clip' === $operation['type']) {
                    $clipX = $operation['clip-x'] ?? true;
                    $clipY = $operation['clip-y'] ?? true;
                    if ((($operation['clip-left'] ?? $clipX) && ($operation['clip-right'] ?? $clipX) && ($operation['width'] ?? 0) <= 0) || ($clipY && ($operation['height'] ?? 0) <= 0)) {
                        $clips[] = [$left, $top, $left, $top];
                        continue;
                    }
                }
                $x = (int) floor($operation['x'] / $this->metrics->cellWidth);
                $y = (int) floor($operation['y'] / $this->metrics->cellHeight);
                $endX = (int) ceil(($operation['x'] + ($operation['width'] ?? 0)) / $this->metrics->cellWidth);
                $endY = (int) ceil(($operation['y'] + ($operation['height'] ?? 0)) / $this->metrics->cellHeight);
                if ('push-clip' === $operation['type']) {
                    // Rounded clips intentionally use their rectangular cell envelope here.
                    // Keeping whole-cell bounds preserves wide and combining glyph ownership.
                    // Horizontal edge flags override clip-x independently; absent flags preserve its axis default.
                    // clip-y controls both vertical edges, so horizontal partitions can retain overflowing ink.
                    $clips[] = [($operation['clip-left'] ?? $clipX) ? max($left, $x) : $left, $clipY ? max($top, $y) : $top, ($operation['clip-right'] ?? $clipX) ? min($right, $endX) : $right, $clipY ? min($bottom, $endY) : $bottom];
                    continue;
                }
                if ('image-map' === $operation['type']) {
                    $this->imageMapLinks($buffer, $operation, $clip, $operationIndex);
                    continue;
                }
                if ($left >= $right || $top >= $bottom || $opacities[array_key_last($opacities)] <= 0) {
                    continue;
                }
                if (\in_array($operation['type'], ['text', 'rectangle', 'border'], true) && $this->paintsInItsRows($operation)) {
                    [$firstRow, $endRow] = $this->operationRows($operation);
                    if ($endRow <= $top || $firstRow >= $bottom) {
                        continue;
                    }
                }
                $sourceColor = null;
                if (\in_array($operation['type'], ['text', 'rectangle'], true) || 'border' === $operation['type'] && !isset($operation['sides'])) {
                    $sourceColor = TerminalColor::source($operation['color'] ?? 'black', $media);
                    $color = TerminalColor::over($sourceColor, $media);
                } else {
                    $color = TerminalColor::color($operation['color'] ?? 'black', $media);
                }
                if (!$color && 'border' === $operation['type'] && isset($operation['sides'])) {
                    $color = Color::named('default');
                }
                if (!$color) {
                    continue;
                }
                if ($media->forcedColors) {
                    $color = Color::named('default');
                    if (\in_array($operation['type'], ['image', 'svg', 'gradient', 'background-image', 'background-group'], true)) {
                        continue;
                    }
                }
                $drawAlpha = $coverageBasis > 0 ? $opacities[array_key_last($opacities)] / $coverageBasis : 0.0;
                $buffer->setDrawAlpha($drawAlpha * (\is_array($sourceColor) ? $sourceColor[1] : 1.0));
                if ('background-group' === $operation['type']) {
                    $this->backgroundGroup($buffer, $operation, $transform, $clip, $opacities[array_key_last($opacities)], $drawAlpha, $media);
                    continue;
                }
                if (isset($operation['text-mask'])) {
                    $this->textMask($buffer, $operation, $transform, $clip, $opacities[array_key_last($opacities)], null, $drawAlpha, $media);
                    continue;
                }
                if ('caret' === $operation['type']) {
                    if ($x >= $left && $x < $right && $y >= $top && $y < $bottom) {
                        $cursor = [$x, $y, $operation['shape'] ?? null, $operation['blink'] ?? true, $media->forcedColors || 'default' === ($operation['color'] ?? null) ? null : $color];
                    }
                } elseif ('gradient' === $operation['type']) {
                    $rewrite = null;
                    $gradientPercent = 0;
                    $backdrop = Color::hex(ColorScheme::Light === $media->colorScheme ? '#ffffff' : '#000000');
                    $gradientPaint = $backdrop;
                    for ($row = max($top, $y); $row < min($bottom, $endY); ++$row) {
                        for ($column = max($left, $x); $column < min($right, $endX); ++$column) {
                            $point = [($column + 0.5) * $this->metrics->cellWidth - $operation['x'], ($row + 0.5) * $this->metrics->cellHeight - $operation['y']];
                            if (isset($operation['pattern'])) {
                                $point = \Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry::sample($operation['pattern'], ...$point);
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
                } elseif ('background-image' === $operation['type']) {
                    $this->backgroundImage($buffer, $operation, $clip);
                } elseif (\in_array($operation['type'], ['image', 'svg'], true)) {
                    if (($operation['width'] ?? 0) <= 0 || ($operation['height'] ?? 0) <= 0) {
                        continue;
                    }
                    $imageColumns = max(1, min(1000, (int) ceil($operation['width'] / $this->metrics->cellWidth)));
                    $imageRows = max(1, min(1000, (int) ceil($operation['height'] / $this->metrics->cellHeight)));
                    $data = $operation['data'];
                    $labels = [];
                    $rgb = $color->toRgb();
                    $currentColor = [$rgb['r'], $rgb['g'], $rgb['b']];
                    if ('svg' === $operation['type']) {
                        $vector = VectorImage::fromString($data);
                        $labels = array_values(array_filter($vector?->labels() ?? [], static fn (array $label): bool => $label['size'] * $imageRows >= 0.5 && $label['size'] * $imageRows <= 2.5));
                        $data = $vector?->toPng((int) ceil($imageColumns * $this->metrics->cellWidth), (int) ceil($imageRows * $this->metrics->cellHeight), $currentColor, array_column($labels, 'index'));
                    }
                    if (null === $data) {
                        continue;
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
                        $lines = array_map(static fn (string $line): string => $opening.$line."\x1b]8;;\x07", $lines);
                    }
                    $this->writeLines($buffer, $lines, $x, $y, $clip);
                } elseif ('text' === $operation['type']) {
                    $sample = $this->translucentPaint($buffer, $sourceColor, $media);
                    $this->text($buffer, $operation, $clip, $color, $opacities[array_key_last($opacities)], $sample, $media);
                } elseif ('rectangle' === $operation['type']) {
                    $endX = $x + (int) ceil(($operation['width'] ?? 0) / $this->metrics->cellWidth);
                    $endY = $y + (int) ceil(($operation['height'] ?? 0) / $this->metrics->cellHeight);
                    $sample = $this->translucentPaint($buffer, $sourceColor, $media);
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
                } elseif ('border' === $operation['type'] && null !== $triangle = $this->borderTriangle($operation, $media)) {
                    // Its borders take whole cells, wider than browsers draw them: its glyph goes in the cell of the edge that placed it
                    $this->writeLines($buffer, [$triangle[1]->toForegroundCode().$triangle[0]."\x1b[0m"], 'right' === ($operation['anchor'] ?? null) ? max($x, $endX - 1) : $x, $y, $clip);
                } elseif ('border' === $operation['type']) {
                    [$lines, $alpha] = $this->borderLines($operation, $endX - $x, $endY - $y, $color, $media, [] !== $shadowLayers, $buffer, [$x, $y]);
                    if (isset($operation['source']) && null === $alpha) {
                        $buffer->setDrawAlpha($drawAlpha);
                    }
                    $this->writeLines($buffer, $lines, $x, $y, $clip, true, $alpha, $drawAlpha);
                }
            }

            $buffer->joinStackedBorders();
            $this->paintedRows = $buffer->getPaintedRows();
            $lines = null === $kept ? $buffer->toLines() : $buffer->toLines(...$kept);
            if (null !== $colorDepth && (!$this->media->forcedColors || null !== $unforcedMedia)) {
                $lines = array_map($colorDepth->reduce(...), $lines);
            }

            if ($maskSkip || $maskLayers || $shadowLayers || ($maskSeen || $shadowSeen) && $filterLayers) {
                throw new UnexpectedValueException('Masked paint groups must be complete.');
            }
        } finally {
            $maskLayers = $filterLayers = $shadowLayers = $temporaryKinds = $opacityCoverage = [];
            $temporaryCells = 0;
        }
        if (null !== $cursor) {
            [$x, $y, $shape, $blink, $color] = $cursor;
            $this->paintedRows = max($this->paintedRows, $y + 1);
            [$before, $after] = AnsiUtils::splitAround($lines[$y], $x, 0);
            $cursorShape = match ($shape) {
                'bar' => CursorShape::Bar, 'underline' => CursorShape::Underline, default => CursorShape::Block,
            };
            $marker = null === $shape && $blink && null === $color ? AnsiUtils::cursorMarker() : TextMarkers::cursor($blink ? $cursorShape : $cursorShape->steady(), $color);
            $lines[$y] = $before.$marker.$after;
        }

        return $lines;
    }

    /** @param array{Color, float}|false|null $source */
    private function translucentPaint(CellBuffer $buffer, array|false|null $source, ?MediaContext $media = null): ?\Closure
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
                if (\Symfony\Component\TuiHtml\Internal\TerminalShadowGeometry::isRing($layer['x'], $layer['y'], $layer['blur'], $columns, $operation['inset'])) {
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
            $source = TerminalColor::source($omitted && !$text ? 'rgba(0,0,0,.5)' : $layer['color'], $media);
            $buffer->setDrawAlpha($drawAlpha * (\is_array($source) ? $source[1] : 1.0));
            $color = $omitted && !$text ? TerminalColor::color('rgba(0,0,0,.5)', $media) : TerminalColor::color($layer['color'], $media);
            if (!$color instanceof Color) {
                continue;
            }
            $cells = static fn (float $value, float $cell, bool $whole): int => \Symfony\Component\TuiHtml\Internal\CellQuantization::quantize($value / $cell, $whole);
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
            $shadow = new \Symfony\Component\TuiHtml\Style\Shadow($dx, $dy, $color, $operation['inset'], max(0, $cells($layer['blur'], $this->metrics->cellWidth, !$operation['inset'])), $cells($layer['spread'], $this->metrics->cellWidth, !$operation['inset']));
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
                $bands = \Symfony\Component\TuiHtml\Internal\TerminalShadowGeometry::fillsBox($layer['x'], $layer['y'], $layer['blur'], $layer['spread'] / $this->metrics->cellWidth) ? [['x' => 0, 'y' => 0, 'width' => $width, 'height' => $height]] : \Symfony\Component\TuiHtml\Internal\TerminalShadowGeometry::inset($width, $height, $shadow);
                foreach ($bands as &$band) {
                    $band['glyph'] = ' ';
                }
                unset($band);
            } else {
                $bands = \Symfony\Component\TuiHtml\Internal\TerminalShadowGeometry::outset($width, $height, $shadow)['bands'];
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
        $pattern = \Symfony\Component\TuiHtml\Internal\TerminalShadowGeometry::ringPattern($layer['spread'] / $this->metrics->cellWidth, $inset);
        $style = new Style(null, null, null, $color);
        foreach (\Symfony\Component\TuiHtml\Internal\TerminalShadowGeometry::ringBands($outerWidth, $outerHeight, $pattern) as $band) {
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
            $font = new \Symfony\Component\HtmlRenderer\Font\FontStyle($operation['font-family'] ?? 'monospace', (float) ($operation['font-size'] ?? 16), (float) ($operation['height'] ?? 16), (float) ($operation['font-weight'] ?? 400), $operation['direction'] ?? 'ltr', $operation['font-style'] ?? 'normal', 0.0, 0.0, $operation['font-variant-caps'] ?? 'normal', $operation['font-variant-numeric'] ?? 'normal', $variantPosition);
            $text = \Symfony\Component\TuiHtml\Internal\TerminalTypography::apply($text, $font)['text'];
        }
        if ('normal' === $variantPosition && \in_array($operation['vertical-align'] ?? '', ['super', 'sub'], true)) {
            $text = \Symfony\Component\TuiHtml\Internal\ScriptText::convert($text, $operation['vertical-align']);
        }
        $figlet = $this->metrics->getFigletFont($operation['font-family'] ?? 'monospace');
        $letters = \Symfony\Component\TuiHtml\Internal\TerminalSpacing::cells((float) ($operation['letter-spacing'] ?? 0), $this->metrics->cellWidth);
        $words = \Symfony\Component\TuiHtml\Internal\TerminalSpacing::cells((float) ($operation['word-spacing'] ?? 0), $this->metrics->cellWidth);
        if (null === $figlet && ($letters > 0 || $words > 0)) {
            $text = \Symfony\Component\TuiHtml\Internal\TerminalSpacing::expand($text, $letters, $words)['text'];
        }
        $direction = $operation['direction'] ?? 'ltr';
        $bidi = Bidi::isAvailable();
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
            $rows = \Symfony\Component\TuiHtml\Internal\FigletText::render($figlet, $text, $letters, $words);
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

            return null === $pixel ? [[0.0, 0.0, 0.0], 0.0] : [array_map(static fn (int $v): float => $v / 255, $pixel), 1.0];
        };
        $scheme = $media->colorScheme->value;
        $color = static fn (string $value) => ColorValue::parse($value, $scheme, static fn (string $name) => TerminalColorPalette::lookupStandardName($name, $scheme));
        $sample = static fn (float $x, float $y, bool $text = false): array => \Symfony\Component\HtmlRenderer\Paint\BackgroundCompositor::sample($layers, $x - $transform[4], $y - $transform[5], $image, $text, $color);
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
                    $line = null === $top ? $bottomPixel->toForegroundCode().'▄' : $top->toForegroundCode().(null === $bottomPixel ? '' : $bottomPixel->toBackgroundCode()).'▀';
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
                    $point = \Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry::sample($operation['pattern'], ...$point);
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
                $point = \Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry::sample($pattern, $x - $operation['x'], $y + $half * $this->metrics->cellHeight - $operation['y']);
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
                $line .= match (true) {
                    null === $top && null === $bottom => "\x1b[0m ",
                    null === $bottom => "\x1b[0m\x1b[38;2;{$top[0]};{$top[1]};{$top[2]}m▀",
                    null === $top => "\x1b[0m\x1b[38;2;{$bottom[0]};{$bottom[1]};{$bottom[2]}m▄",
                    default => "\x1b[38;2;{$top[0]};{$top[1]};{$top[2]};48;2;{$bottom[0]};{$bottom[1]};{$bottom[2]}m▀",
                };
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
                    $sample = \Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry::sample($pattern, ($column + 0.5) * $this->metrics->cellWidth - $operation['x'], ($row + $half) * $this->metrics->cellHeight - $operation['y']);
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
                if (null === $topPixel) {
                    $line = Color::rgb(...$bottomPixel)->toForegroundCode().'▄';
                } else {
                    $line = Color::rgb(...$topPixel)->toForegroundCode().(null === $bottomPixel ? '' : Color::rgb(...$bottomPixel)->toBackgroundCode()).'▀';
                }
                $this->writeLines($buffer, [$line."\x1b[0m"], $column, $row, $clip);
            }
        }
    }

    private function line(CellBuffer $buffer, array $operation, array $transform, array $clip, float $opacity, float $drawAlpha, ?MediaContext $media = null): void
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
            $key = implode('', array_map(static fn (bool $arm): string => $arm ? '1' : '0', [$arms[0], $arms[2], $arms[3], $arms[1]]));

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
            $buffer->writeAnsiLines([$style->apply($at === $first ? $glyph($start) : ($at === $last ? $glyph($end) : $stroke))], $row, $column, true, null, $borderSpan);
        }
    }

    private function scrollbar(CellBuffer $buffer, array $operation, array $transform, array $clip, float $opacity, float $drawAlpha, ?MediaContext $media = null): void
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
                $buffer->writeAnsiLines([$line], $row + $y, $x + $start, true, null, $borderSpan);
                continue;
            }
            foreach (AnsiUtils::walkCells($line) as $cell) {
                if ($cell['width'] <= 0) {
                    continue;
                }
                $buffer->setDrawAlpha($drawAlpha * $alpha($start + $cell['col'], $row));
                $buffer->writeAnsiLines([AnsiUtils::sliceByColumn($line, $cell['col'], $cell['width'], true)], $row + $y, $x + $start + $cell['col'], true, null, $borderSpan);
            }
        }
    }

    private function maskPixel(array $mask, RasterImage $image, int $columns, int $rows, array $matrix, float $x, float $y): bool
    {
        $x -= $matrix[4];
        $y -= $matrix[5];
        $clip = $mask['clip'];
        if ($x < $clip['x'] || $x >= $clip['x'] + $clip['width'] || $y < $clip['y'] || $y >= $clip['y'] + $clip['height']) {
            return false;
        }
        $sample = \Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry::sample($mask['pattern'], $x - $mask['x'], $y - $mask['y']);
        if (null === $sample) {
            return false;
        }
        $column = max(0, min($columns - 1, (int) floor($sample[0] / $sample[2] * $columns)));
        $v = $sample[1] / $sample[3] * $rows;
        $row = max(0, min($rows - 1, (int) floor($v)));

        return null !== $image->cellAt($columns, $rows, $column, $row)[($v - floor($v)) < 0.5 ? 0 : 1];
    }

    private function compositeMask(CellBuffer $parent, CellBuffer $layer, array $mask, RasterImage $image, int $columns, int $rows, array $matrix, float $opacity, float $parentBasis): void
    {
        $parent->setDrawAlpha(0.0);
        $factor = $parentBasis > 0 ? $opacity / $parentBasis : 0.0;
        $lines = null;
        $backdrop = Color::hex(ColorScheme::Light === $this->media->colorScheme ? '#ffffff' : '#000000');
        foreach ($layer->getCoveredCells() as $cell) {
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
                    $lines ??= $layer->toLines();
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
            $line = null === $top ? Color::rgb(...$bottom)->toForegroundCode().'▄' : Color::rgb(...$top)->toForegroundCode().(null === $bottom ? '' : Color::rgb(...$bottom)->toBackgroundCode()).'▀';
            if ('' !== $cell['link']) {
                $line = "\x1b]8;".$cell['link']."\x07".$line."\x1b]8;;\x07";
            }
            $parent->writeAnsiLines([$line."\x1b[0m"], $row, $column, true);
            $parent->copyCoverage($layer, $row, $column, $column + 1, $factor);
        }
        $this->copyImageMapAnnotations($parent, $layer);
        $parent->setDrawAlpha(1.0);
    }

    private function compositeFilter(CellBuffer $parent, CellBuffer $layer, ?Filter $filter, MediaContext $media, float $factor = 1.0): void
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
        $lines = $layer->toLines();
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
        foreach ($lines as $row => $line) {
            foreach (TextMarkers::scaledPayloads($line) as [$column, $payload, $scale]) {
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

    /**
     * The glyph of an empty box its borders draw as a triangle, like the caret of a dropdown: one side colored, one
     * beside it transparent, pointing away from the colored side.
     *
     * @return array{string, Color}|null
     */
    private function borderTriangle(array $operation, MediaContext $media): ?array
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
            $source = TerminalColor::source($edge['color'] ?? $operation['color'] ?? 'black', $media);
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

    private function borderLines(array $operation, int $columns, int $rows, Color $color, MediaContext $media, bool $captureAlpha, ?CellBuffer $buffer = null, array $origin = [0, 0]): array
    {
        $columns = max(0, min(10000, $columns));
        $rows = max(0, min(10000, $rows));
        $widths = $colors = $patterns = $alphas = [];
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $edge = $operation['sides'][$side] ?? $operation;
            $pattern = $edge['style'] ?? 'solid';
            if ($captureAlpha && !$media->forcedColors) {
                $sourceColor = TerminalColor::source($edge['color'] ?? $operation['color'] ?? 'black', $media);
                $edgeColor = TerminalColor::over($sourceColor, $media);
                $alphas[] = \is_array($sourceColor) ? $sourceColor[1] : 0.0;
            } else {
                $edgeColor = $media->forcedColors ? Color::named('default') : TerminalColor::color($edge['color'] ?? $operation['color'] ?? 'black', $media);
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
        $corners = array_map(static fn (array $radius): ?string => $radius[0] > 0 && $radius[1] > 0 ? 'round' : null, $operation['radii'] ?? array_fill(0, 4, [0, 0]));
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
                $currentColor = TerminalColor::color($source['color'] ?? $operation['color'] ?? 'black', $media) ?: $color;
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
            $cells[$row] = array_map(static fn (array $match): array => [$match[1], $match[2]], $matches);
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
            $lines[$row] = implode('', array_map(static fn (array $cell): string => $cell[0].$cell[1], $rowCells))."\x1b[0m";
        }

        return $lines;
    }

    private function compositeDropShadow(CellBuffer $parent, CellBuffer $layer, array $shadow, array $matrix, array $clip, float $opacity, int $columns, int $rows, float $parentBasis, ?MediaContext $media = null): void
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
                    if (\Symfony\Component\HtmlRenderer\Html\ImageMap::contains($region, $x, $y)) {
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
        $opening = \is_string($href) && !preg_match('/[\x00-\x20\x7f]/', $href) ? TerminalHyperlink::opening($href, $linkId) : null;
        if (null === $opening) {
            return null;
        }

        return '' === $linkId && !str_starts_with($href, '#') ? "\x1b]8;;".$href."\x07" : $opening;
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

    private function copyImageMapAnnotations(CellBuffer $parent, CellBuffer $layer): void
    {
        foreach ($layer->getHyperlinkAnnotations() as $cell) {
            $parent->setHyperlink($cell['row'], $cell['column'], $cell['link']);
        }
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
