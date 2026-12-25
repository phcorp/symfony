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

use Symfony\Component\HtmlRenderer\Vector\Geometry;
use Symfony\Component\Tui\Render\CellBuffer as Cells;
use Symfony\Component\TuiHtml\Exception\LengthException;
use Symfony\Component\TuiHtml\Exception\UnexpectedValueException;
use Symfony\Component\TuiHtml\Internal\BackgroundImageCache;
use Symfony\Component\TuiHtml\Internal\ColorFilter;
use Symfony\Component\TuiHtml\Style\MediaContext;

/**
 * @internal
 */
final class PaintGroupStack
{
    private const TEMPORARY_CELLS = 65536;
    private const TEMPORARY_GROUPS = 64;

    private CellBuffer $buffer;
    /** @var non-empty-list<array{int, int, int, int}> */
    private array $clips;
    /** @var non-empty-list<array{float, float, float, float, float, float}> */
    private array $transforms = [[1.0, 0.0, 0.0, 1.0, 0.0, 0.0]];
    /** @var non-empty-list<float> */
    private array $opacities = [1.0];
    private float $coverageBasis = 1.0;
    private array $opacityCoverage = [];
    private array $filterLayers = [];
    private array $maskLayers = [];
    private array $shadowLayers = [];
    private int $maskSkip = 0;
    private int $temporaryCells = 0;
    /** @var list<string> */
    private array $temporaryKinds = [];
    private bool $maskSeen = false;
    private bool $shadowSeen = false;
    private ?array $cursor = null;
    private readonly int $cells;
    /** @var list<Cells> The cells of the layers composited, blanked for the next ones */
    private array $spareCells = [];

    /**
     * @param array{int, int, int, int} $clip
     */
    public function __construct(
        private readonly TerminalTextMeasurer $metrics,
        private readonly LayerCompositor $compositor,
        private readonly BackgroundImageCache $backgroundImages,
        private readonly int $columns,
        private readonly int $rows,
        array $clip,
    ) {
        $this->buffer = new CellBuffer($columns, $rows);
        $this->clips = [$clip];
        $this->cells = $columns * $rows;
    }

    public function apply(array $operation, MediaContext $media): bool
    {
        $type = $operation['type'];
        if ($this->maskSkip > 0) {
            if ('push-mask' === $type) {
                ++$this->maskSkip;

                return true;
            }
            if ('pop-mask' === $type) {
                --$this->maskSkip;

                return true;
            }
            if (!\in_array($type, ['push-transform', 'pop-transform', 'push-clip', 'pop-clip', 'image-map'], true)) {
                return true;
            }
        }

        switch ($type) {
            case 'push-mask':
                $this->pushMask($operation, $media);

                return true;
            case 'pop-mask':
                $this->popMask();

                return true;
            case 'push-drop-shadow':
                $this->shadowSeen = true;
                $this->reserve('Shadow groups exceed the temporary cell budget.');
                $this->temporaryKinds[] = 'shadow';
                $this->shadowLayers[] = [$this->buffer, $operation, $this->getTransform(), $this->getClip(), $this->getOpacity(), $this->coverageBasis];
                $this->buffer = $this->newLayer();
                $this->coverageBasis = $this->getOpacity();

                return true;
            case 'pop-drop-shadow':
                $this->popDropShadow($media);

                return true;
            case 'push-filter':
                if ($this->maskLayers || $this->shadowLayers) {
                    $this->reserve('Mask groups exceed the temporary cell budget.');
                } else {
                    $this->temporaryCells += $this->cells;
                }
                $this->temporaryKinds[] = 'filter';
                $this->filterLayers[] = [$this->buffer, new ColorFilter($operation['functions'])];
                $this->buffer = $this->newLayer();

                return true;
            case 'pop-filter':
                if (($this->maskLayers || $this->shadowLayers) && 'filter' !== $this->innermostKind()) {
                    throw new UnexpectedValueException('Masked filter groups must close in nesting order.');
                }
                if ($this->filterLayers) {
                    [$parent, $filter] = array_pop($this->filterLayers);
                    array_pop($this->temporaryKinds);
                    $this->temporaryCells -= $this->cells;
                    $this->compositor->compositeFilter($parent, $this->buffer, $filter, $media);
                    $this->spareCells[] = $this->buffer->release();
                    $this->buffer = $parent;
                }

                return true;
            case 'push-opacity':
                $this->pushOpacity($operation);

                return true;
            case 'pop-opacity':
                $this->popOpacity();

                return true;
            case 'push-transform':
                $matrix = $operation['matrix'];
                $current = $this->getTransform();
                $translation = abs($matrix[0] - 1) < 1e-9 && abs($matrix[1]) < 1e-9 && abs($matrix[2]) < 1e-9 && abs($matrix[3] - 1) < 1e-9;
                $this->transforms[] = $translation ? Geometry::multiply($current, $matrix) : $current;

                return true;
            case 'pop-transform':
                if (\count($this->transforms) > 1) {
                    array_pop($this->transforms);
                }

                return true;
            case 'pop-clip':
                if (\count($this->clips) > 1) {
                    array_pop($this->clips);
                }

                return true;
        }

        return false;
    }

    public function pushClip(array $operation): void
    {
        [$left, $top, $right, $bottom] = $this->getClip();
        $clipX = $operation['clip-x'] ?? true;
        $clipY = $operation['clip-y'] ?? true;
        $clipLeft = $operation['clip-left'] ?? $clipX;
        $clipRight = $operation['clip-right'] ?? $clipX;
        if (($clipLeft && $clipRight && ($operation['width'] ?? 0) <= 0) || ($clipY && ($operation['height'] ?? 0) <= 0)) {
            $this->clips[] = [$left, $top, $left, $top];

            return;
        }
        $x = (int) floor($operation['x'] / $this->metrics->cellWidth);
        $y = (int) floor($operation['y'] / $this->metrics->cellHeight);
        $endX = (int) ceil(($operation['x'] + ($operation['width'] ?? 0)) / $this->metrics->cellWidth);
        $endY = (int) ceil(($operation['y'] + ($operation['height'] ?? 0)) / $this->metrics->cellHeight);
        // Rounded clips intentionally use their rectangular cell envelope here.
        // Keeping whole-cell bounds preserves wide and combining glyph ownership.
        // Horizontal edge flags override clip-x independently; absent flags preserve its axis default.
        // clip-y controls both vertical edges, so horizontal partitions can retain overflowing ink.
        $this->clips[] = [$clipLeft ? max($left, $x) : $left, $clipY ? max($top, $y) : $top, $clipRight ? min($right, $endX) : $right, $clipY ? min($bottom, $endY) : $bottom];
    }

    public function finish(): void
    {
        $this->spareCells = [];
        if ($this->maskSkip || $this->maskLayers || $this->shadowLayers || (($this->maskSeen || $this->shadowSeen) && $this->filterLayers)) {
            throw new UnexpectedValueException('Masked paint groups must be complete.');
        }
    }

    public function getBuffer(): CellBuffer
    {
        return $this->buffer;
    }

    /**
     * @return array{CellBuffer, array{int, int, int, int}, array{float, float, float, float, float, float}, float, float}
     */
    public function getState(): array
    {
        $opacity = $this->opacities[array_key_last($this->opacities)];

        return [$this->buffer, $this->clips[array_key_last($this->clips)], $this->transforms[array_key_last($this->transforms)], $opacity, $this->coverageBasis > 0 ? $opacity / $this->coverageBasis : 0.0];
    }

    public function hasShadowLayers(): bool
    {
        return [] !== $this->shadowLayers;
    }

    public function getCursor(): ?array
    {
        return $this->cursor;
    }

    public function setCursor(array $cursor): void
    {
        $this->cursor = $cursor;
    }

    /**
     * @return array{int, int, int, int}
     */
    private function getClip(): array
    {
        return $this->clips[array_key_last($this->clips)];
    }

    private function getTransform(): array
    {
        return $this->transforms[array_key_last($this->transforms)];
    }

    private function getOpacity(): float
    {
        return $this->opacities[array_key_last($this->opacities)];
    }

    private function pushMask(array $operation, MediaContext $media): void
    {
        $this->maskSeen = true;
        if ('alpha' !== ($operation['mode'] ?? 'alpha')) {
            throw new UnexpectedValueException('Only resolved alpha image masks are supported.');
        }
        $source = $operation['source'];
        $pattern = $operation['pattern'];
        if ($media->forcedColors || null === $source || $pattern['x']['size'] <= 0 || $pattern['y']['size'] <= 0 || $operation['clip']['width'] <= 0 || $operation['clip']['height'] <= 0 || $this->getOpacity() <= 0) {
            $this->maskSkip = 1;

            return;
        }
        $maskColumns = max(1, min(1000, (int) ceil($pattern['x']['size'] / $this->metrics->cellWidth)));
        $maskRows = max(1, min(1000, (int) ceil($pattern['y']['size'] / $this->metrics->cellHeight)));
        $this->checkBudget('Mask groups exceed the temporary cell budget.');
        $image = $this->backgroundImages->get($source['data'], $source['mime-type'], true, false, $maskColumns, $maskRows, true);
        if (null === $image) {
            $this->maskSkip = 1;

            return;
        }
        $this->temporaryCells += $this->cells;
        $this->temporaryKinds[] = 'mask';
        $this->maskLayers[] = [$this->buffer, $operation, $image, $maskColumns, $maskRows, $this->getTransform(), $this->opacities, $this->cursor, $this->coverageBasis];
        $this->buffer = $this->newLayer();
        $this->opacities = [1.0];
        $this->coverageBasis = 1.0;
    }

    private function popMask(): void
    {
        if (!$this->temporaryKinds || 'mask' !== $this->innermostKind()) {
            throw new UnexpectedValueException('Mask groups must close in nesting order.');
        }
        array_pop($this->temporaryKinds);
        if (!$this->maskLayers) {
            return;
        }
        [$parent, $mask, $image, $maskColumns, $maskRows, $matrix, $parentOpacities, $parentCursor, $parentBasis] = array_pop($this->maskLayers);
        $this->compositor->compositeMask($parent, $this->buffer, $mask, $image, $maskColumns, $maskRows, $matrix, $parentOpacities[array_key_last($parentOpacities)], $parentBasis);
        if (null !== $this->cursor && $this->cursor !== $parentCursor && !$this->compositor->maskPixel($mask, $image, $maskColumns, $maskRows, $matrix, ($this->cursor[0] + 0.5) * $this->metrics->cellWidth, ($this->cursor[1] + 0.5) * $this->metrics->cellHeight)) {
            $this->cursor = $parentCursor;
        }
        $this->spareCells[] = $this->buffer->release();
        $this->buffer = $parent;
        $this->opacities = $parentOpacities;
        $this->coverageBasis = $parentBasis;
        $this->temporaryCells -= $this->cells;
    }

    private function popDropShadow(MediaContext $media): void
    {
        if (!$this->shadowLayers || 'shadow' !== $this->innermostKind()) {
            throw new UnexpectedValueException('Shadow groups must close in nesting order.');
        }
        [$parent, $shadow, $matrix, $clip, $opacity, $parentBasis] = array_pop($this->shadowLayers);
        array_pop($this->temporaryKinds);
        $this->temporaryCells -= $this->cells;
        $this->compositor->compositeDropShadow($parent, $this->buffer, $shadow, $matrix, $clip, $opacity, $this->columns, $this->rows, $parentBasis, $media);
        $this->compositor->compositeFilter($parent, $this->buffer, null, $media, $parentBasis > 0 ? $this->coverageBasis / $parentBasis : 0.0);
        $this->coverageBasis = $parentBasis;
        $this->spareCells[] = $this->buffer->release();
        $this->buffer = $parent;
    }

    private function pushOpacity(array $operation): void
    {
        $next = $this->getOpacity() * max(0.0, min(1.0, $operation['opacity']));
        $capture = null;
        if ($this->shadowLayers && $next > 0) {
            $this->reserve('Opacity groups exceed the temporary cell budget.');
            $this->temporaryKinds[] = 'opacity';
            $capture = [$this->buffer, $this->coverageBasis];
            $this->buffer->beginCoverageGroup();
            $this->coverageBasis = $next;
        }
        $this->opacityCoverage[] = $capture;
        $this->opacities[] = $next;
    }

    private function popOpacity(): void
    {
        if (\count($this->opacities) <= 1) {
            return;
        }
        if (null !== ($capture = array_pop($this->opacityCoverage))) {
            if ($capture[0] !== $this->buffer || 'opacity' !== $this->innermostKind()) {
                throw new UnexpectedValueException('Opacity groups must close in nesting order.');
            }
            $this->buffer->endCoverageGroup($capture[1] > 0 ? $this->coverageBasis / $capture[1] : 0.0);
            $this->coverageBasis = $capture[1];
            array_pop($this->temporaryKinds);
            $this->temporaryCells -= $this->cells;
        }
        array_pop($this->opacities);
    }

    /**
     * A layer as large as the page, in the cells of one composited before when there is one: blanking the rows a layer
     * painted costs much less than filling new cells.
     */
    private function newLayer(): CellBuffer
    {
        return new CellBuffer($this->columns, $this->rows, true, array_pop($this->spareCells));
    }

    private function reserve(string $message): void
    {
        $this->checkBudget($message);
        $this->temporaryCells += $this->cells;
    }

    private function checkBudget(string $message): void
    {
        if ($this->cells > self::TEMPORARY_CELLS - $this->temporaryCells || \count($this->temporaryKinds) >= self::TEMPORARY_GROUPS) {
            throw new LengthException($message);
        }
    }

    private function innermostKind(): ?string
    {
        return $this->temporaryKinds[array_key_last($this->temporaryKinds)] ?? null;
    }
}
