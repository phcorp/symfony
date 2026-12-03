<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Paint;

use Symfony\Component\HtmlRenderer\Css\ColorScheme;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\CurrentColor;
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Html\EmbeddedDocuments;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\Layout\ScrollbarGeometry;
use Symfony\Component\HtmlRenderer\Resource\UrlResolver;
use Symfony\Component\HtmlRenderer\Text\CaretGeometry;

/**
 * @internal
 */
final class Painter
{
    private readonly TextMeasurerInterface $textMeasurer;
    /** @var array<string, string> */
    private array $bases = [];

    public function __construct(?TextMeasurerInterface $textMeasurer = null, private readonly ?\Closure $embedded = null, private readonly ?LayoutMetricsInterface $layoutMetrics = null, private readonly string $preferredColorScheme = 'light')
    {
        $this->textMeasurer = $textMeasurer ?? new MonospaceTextMeasurer();
    }

    /** @param array{fragment: Fragment, bounds: Rect}|null $canvas Document-only background propagation */
    public function paint(Fragment $fragment, ?array $canvas = null): DisplayList
    {
        $this->bases = [];
        $operations = $activeClips = $filters = [];
        $ellipsis = null;
        $prefixBytes = 1048576;
        $prefixQueries = 1024;
        $clustersRemaining = 100000;
        $steps = PaintOrder::build($fragment, true);
        $markers = [];
        $lastSteps = $layerStarts = null;
        foreach ($steps as $stepIndex => $step) {
            $this->clips($activeClips, $step['clips'], $operations);
            if ('pruned' === $step['type']) {
                // Ellipsis markers can follow the place of a left-out subtree
                $this->markers($markers[$stepIndex] ?? [], $activeClips, $operations);

                continue;
            }
            $current = $step['fragment'];
            $forcedStart = 'none' === ($current->style['forced-color-adjust'] ?? null) ? \count($operations) : null;
            $opacity = max(0.0, min(1.0, (float) ($current->style['opacity'] ?? 1)));
            $effects = [];
            if (\in_array($step['type'], ['context-enter', 'context-exit'], true) && 'none' !== ($value = $current->style['filter'] ?? 'none')) {
                if (str_contains(strtolower($value), 'drop-shadow(')) {
                    $key = $value."\0".($current->style['color'] ?? 'black');
                    if (!\array_key_exists($key, $filters)) {
                        $filters[$key] = Filter::effects($value, static fn (string $v, bool $vertical): ?float => preg_match('/^(-?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)(?:px)?$/i', $v, $m) ? (float) $m[1] : null, $current->style['color'] ?? 'black');
                    }
                    $effects = $filters[$key] ?? [];
                } else {
                    if (!\array_key_exists($value, $filters)) {
                        [$colors] = Filter::split($value);
                        $filter = null !== $colors ? Filter::parse($colors) : null;
                        $filters[$value] = null === $filter ? [] : [['type' => 'filter', 'functions' => $filter->functions]];
                    }
                    $effects = $filters[$value];
                }
            }
            $canvasRoot = null !== $canvas && $current === $fragment;
            $canvasPaintRange = $embeddedPaintRange = null;
            if ('context-enter' === $step['type']) {
                if (null !== $current->transform && !$canvasRoot) {
                    $operations[] = ['type' => 'push-transform', 'matrix' => $current->transform];
                }
                if ($opacity < 1) {
                    $operations[] = ['type' => 'push-opacity', 'opacity' => $opacity];
                }
                if (null !== $mask = $current->mask) {
                    $bounds = $current->bounds;
                    $clip = $mask->clip;
                    $operations[] = ['type' => 'push-mask', 'x' => $bounds->x, 'y' => $bounds->y, 'width' => $bounds->width, 'height' => $bounds->height, 'source' => null === $mask->image ? null : ['data' => $mask->image->data, 'mime-type' => $mask->image->mimeType], 'pattern' => $mask->pattern, 'clip' => ['x' => $bounds->x + $clip->x, 'y' => $bounds->y + $clip->y, 'width' => $clip->width, 'height' => $clip->height], 'mode' => 'alpha'];
                }
                foreach (array_reverse($effects) as $effect) {
                    $type = $effect['type'];
                    $effect['type'] = 'push-'.$type;
                    $operations[] = 'filter' === $type ? $effect + ['x' => $current->bounds->x, 'y' => $current->bounds->y, 'width' => $current->bounds->width, 'height' => $current->bounds->height] : $effect;
                }
                if ($canvasRoot) {
                    $start = \count($operations);
                    $this->background($canvas['fragment'], $operations, $canvas['bounds']);
                    if (null !== $forcedStart || 'none' === ($canvas['fragment']->style['forced-color-adjust'] ?? null)) {
                        $canvasPaintRange = [$start, \count($operations)];
                    }
                    if (null !== $current->transform) {
                        $operations[] = ['type' => 'push-transform', 'matrix' => $current->transform];
                    }
                }
            } elseif ('context-exit' === $step['type']) {
                if ($canvasRoot && null !== $current->transform) {
                    $operations[] = ['type' => 'pop-transform'];
                }
                foreach ($effects as $effect) {
                    $operations[] = ['type' => 'pop-'.$effect['type']];
                }
                if (null !== $current->mask) {
                    $operations[] = ['type' => 'pop-mask'];
                }
                if ($opacity < 1) {
                    $operations[] = ['type' => 'pop-opacity'];
                }
                if (null !== $current->transform && !$canvasRoot) {
                    $operations[] = ['type' => 'pop-transform'];
                }
            } elseif (!PaintOrder::isHidden($current)) {
                if ('background' === $step['type']) {
                    if ('ellipsis' === ($current->style['text-overflow'] ?? 'clip')) {
                        $ellipsis ??= new \WeakMap();
                        $this->ellipsis($current, $ellipsis, $prefixBytes, $prefixQueries, $clustersRemaining, $steps, $stepIndex, $markers, $lastSteps, $layerStarts);
                    }
                    if (!self::clippedAway($step)) {
                        $this->background($current, $operations, null, null !== $canvas && $current->node === $canvas['fragment']->node && null === $current->pseudoElement);
                    }
                } elseif ('outline' === $step['type']) {
                    $this->outline($current, $operations);
                } elseif ('scrollbar' === $step['type']) {
                    $this->scrollbars($current, $operations);
                } elseif (isset($step['image-map-box']) || isset($ellipsis[$current]) || !self::clippedAway($step)) {
                    $annotation = null;
                    $this->content($current, $operations, $step['vertical-align'], $step['baseline-shift'], true, $ellipsis[$current] ?? null, $embeddedPaintRange, $step['image-map-box'] ?? null, $annotation);
                    if (null !== $annotation && isset($step['image-map-clips'])) {
                        $this->imageMap($step, $annotation, $activeClips, $operations);
                    }
                }
            }
            if (null !== $forcedStart) {
                for ($index = $forcedStart, $end = \count($operations); $index < $end; ++$index) {
                    if (null === $embeddedPaintRange || $index < $embeddedPaintRange[0] || $index >= $embeddedPaintRange[1]) {
                        $operations[$index]['forced-color-adjust'] = 'none';
                    }
                }
            }
            if (null !== $canvasPaintRange) {
                for ($index = $canvasPaintRange[0]; $index < $canvasPaintRange[1]; ++$index) {
                    if ('none' === ($canvas['fragment']->style['forced-color-adjust'] ?? null)) {
                        $operations[$index]['forced-color-adjust'] = 'none';
                    } else {
                        unset($operations[$index]['forced-color-adjust']);
                    }
                }
            }
            $this->markers($markers[$stepIndex] ?? [], $activeClips, $operations);
        }
        $this->clips($activeClips, [], $operations);

        return new DisplayList($operations);
    }

    private function outline(Fragment $fragment, array &$operations): void
    {
        $style = $fragment->style;
        $x = $fragment->outline->widthX;
        $y = $fragment->outline->widthY;
        $offsetX = $fragment->outline->offsetX;
        $offsetY = $fragment->outline->offsetY;
        $bounds = OutlineGeometry::outer($fragment->bounds, $x, $y, $offsetX, $offsetY);
        if (null === $bounds) {
            return;
        }
        $color = $this->color($style['outline-color'] ?? 'currentcolor', $style['color'] ?? 'black');
        $lineStyle = 'auto' === ($style['outline-style'] ?? '') ? 'solid' : $style['outline-style'];
        $operation = ['type' => 'border', 'x' => $bounds->x, 'y' => $bounds->y, 'width' => $bounds->width, 'height' => $bounds->height, 'color' => $color, 'thickness' => max($x, $y), 'style' => $lineStyle];
        if (\in_array(strtolower($style['outline-width'] ?? ''), ['thin', 'medium', 'thick'], true)) {
            $operation['width-keyword'] = strtolower($style['outline-width']);
        }
        if ($x !== $y) {
            $operation['sides'] = [];
            foreach (['top', 'right', 'bottom', 'left'] as $side) {
                $operation['sides'][$side] = ['thickness' => \in_array($side, ['left', 'right'], true) ? $x : $y, 'color' => $color, 'style' => $lineStyle];
            }
        }
        $operations[] = $operation;
    }

    private function scrollbars(Fragment $fragment, array &$operations): void
    {
        $scroll = $fragment->scroll;
        if (null === $scroll) {
            return;
        }
        $regions = ScrollbarGeometry::regions($fragment);
        $port = $scroll->port;
        $colors = [null, null];
        $tokens = ValueTokenizer::split($fragment->style['scrollbar-color'] ?? 'auto');
        if (2 === \count($tokens)) {
            foreach ($tokens as $index => $token) {
                $color = ColorValue::parse(CurrentColor::replace($token, $fragment->style['color'] ?? 'black'));
                $colors[$index] = \is_array($color) ? $color : null;
            }
        }
        $thin = 'thin' === ($fragment->style['scrollbar-width'] ?? 'auto');
        foreach ([false, true] as $vertical) {
            if ($vertical ? !$scroll->verticalBar : !$scroll->horizontalBar) {
                continue;
            }
            if (!isset($regions[$vertical ? 'y' : 'x'])) {
                continue;
            }
            $track = $regions[$vertical ? 'y' : 'x'];
            $extent = $vertical ? $track->height : $track->width;
            $viewport = $vertical ? $port->height : $port->width;
            $content = $viewport + ($vertical ? $scroll->maxY : $scroll->maxX);
            $length = ScrollbarGeometry::thumbLength($extent, $viewport, $content);
            $length = max(0.0, min($extent, $this->layoutMetrics?->constrainLength($length, 'scrollbar-thumb-length', $vertical) ?? $length));
            $offset = ScrollbarGeometry::thumbOffset($extent, $length, $viewport, $content, $vertical ? $scroll->offsetY : $scroll->offsetX);
            $offset = max(0.0, min($extent - $length, $this->layoutMetrics?->constrainLength($offset, 'scrollbar-thumb-offset', $vertical) ?? $offset));
            $thumb = $vertical ? new Rect($track->x, $track->y + $offset, $track->width, $length) : new Rect($track->x + $offset, $track->y, $length, $track->height);
            $rect = static fn (Rect $rect): array => ['x' => $rect->x, 'y' => $rect->y, 'width' => $rect->width, 'height' => $rect->height];
            $operations[] = ['type' => 'scrollbar', 'axis' => $vertical ? 'y' : 'x', 'track' => $rect($track), 'thumb' => $rect($thumb), 'thin' => $thin, 'thumb-color' => $colors[0], 'track-color' => $colors[1]];
        }
    }

    /**
     * Whether a step would only draw outside one of its clips: its ink is then left out of the display list.
     */
    private static function clippedAway(array $step): bool
    {
        $fragment = $step['fragment'];
        $style = $fragment->style;
        if ([] === $step['clips'] || null !== $fragment->shadows || null !== $fragment->borderImage || null !== $fragment->fieldset || null !== $fragment->content || null !== $fragment->image || null !== $fragment->pseudoElement
            || 'content' === $step['type'] && null === $fragment->text
            || $fragment->node instanceof \Dom\Element && 'iframe' === strtolower($fragment->node->localName)) {
            return false;
        }
        // Glyphs and text decorations reach past their box by less than its font size or line height, and backends move text by its baseline shift
        $reach = 'content' === $step['type'] ? max((float) ($style['font-size'] ?? 16), (float) ($style['line-height'] ?? 0), 16.0) + abs($step['baseline-shift']) : 0.0;
        $bounds = $fragment->bounds;
        foreach ($step['clips'] as $clip) {
            if ($clip['matrix'] !== $step['matrix']) {
                continue;
            }
            $rect = $clip['rect'];
            if ($clip['clip-y'] && ($bounds->y + $bounds->height + $reach <= $rect->y || $bounds->y - $reach >= $rect->y + $rect->height)
                || $clip['clip-x'] && ($bounds->x + $bounds->width + $reach <= $rect->x || $bounds->x - $reach >= $rect->x + $rect->width)) {
                return true;
            }
        }

        return false;
    }

    private function clips(array &$active, array $next, array &$operations): void
    {
        $common = 0;
        for ($count = min(\count($active), \count($next)); $common < $count && $active[$common]['owner'] === $next[$common]['owner']; ++$common) {
        }
        for ($index = \count($active) - 1; $index >= $common; --$index) {
            $operations[] = ['type' => 'pop-clip'];
        }
        for ($index = $common, $count = \count($next); $index < $count; ++$index) {
            $rect = $next[$index]['rect'];
            $operations[] = ['type' => 'push-clip', 'x' => $rect->x, 'y' => $rect->y, 'width' => $rect->width, 'height' => $rect->height, 'clip-x' => $next[$index]['clip-x'], 'clip-y' => $next[$index]['clip-y']] + (isset($next[$index]['radii']) ? ['radii' => $next[$index]['radii']] : []);
        }
        $active = $next;
    }

    private function background(Fragment $fragment, array &$operations, ?Rect $canvasBounds = null, bool $suppressBackground = false): void
    {
        $fieldset = null === $canvasBounds ? $fragment->fieldset : null;
        if (null !== $fieldset) {
            $bounds = $fragment->bounds;
            $fragment = new Fragment($fragment->node, $fieldset->getBorderBox($bounds), $fragment->style, $fragment->text, $fragment->children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, null, $fragment->clip, $fragment->mask, $fragment->paintOrder);
        }
        $rect = $canvasBounds ?? $fragment->bounds;
        if ('table-border' === $fragment->pseudoElement) {
            $color = ColorValue::parse($fragment->style['color'] ?? 'black');
            $operations[] = ['type' => 'line', 'x1' => $rect->x, 'y1' => $rect->y, 'x2' => $rect->x + $rect->width, 'y2' => $rect->y + $rect->height, 'width' => (float) $fragment->style['-renderer-line-width'], 'style' => $fragment->style['border-style'], 'color' => \is_array($color) ? $color : [[0.0, 0.0, 0.0], 1.0], 'start' => array_map(static fn (string $bit): bool => '1' === $bit, str_split($fragment->style['-renderer-line-start'])), 'end' => array_map(static fn (string $bit): bool => '1' === $bit, str_split($fragment->style['-renderer-line-end']))];

            return;
        }
        if (null === $canvasBounds && $fragment->shadows?->box) {
            $this->boxShadow($fragment, false, $operations);
        }
        $geometry = ['x' => $rect->x, 'y' => $rect->y, 'width' => $rect->width, 'height' => $rect->height];
        $style = $fragment->style;
        $color = $this->color($style['color'] ?? 'black', 'black');
        if (!$suppressBackground) {
            $clips = null !== $canvasBounds ? ['border-box'] : (Selector::splitTopLevel($style['background-clip'] ?? 'border-box') ?: ['border-box']);
            $textMask = \in_array('text', array_map(strtolower(...), $clips), true) ? $this->textMask($fragment) : null;
            $layerCount = max(1, \count(Selector::splitTopLevel($style['background-image'] ?? $style['background'] ?? 'none')));
            $backgroundStart = \count($operations);
            $isolated = false;
            if ([] !== $fragment->backgrounds && isset($style['background-blend-mode']) && 'normal' !== strtolower(trim($style['background-blend-mode']))) {
                $modes = BlendMode::fromList($style['background-blend-mode']) ?? [BlendMode::Normal];
                $isolated = array_any($modes, static fn (BlendMode $mode): bool => BlendMode::Normal !== $mode);
            }
            $background = $this->color($style['background-color'] ?? $style['background'] ?? 'transparent', $color);
            if ('transparent' !== $background && 'none' !== $background && '' !== $background && !str_contains(strtolower($background), 'gradient(')) {
                $backgroundRect = $canvasBounds ?? $this->backgroundBox($fragment, $clips[($layerCount - 1) % \count($clips)]);
                $rounded = null === $canvasBounds && $this->roundedClip($fragment, $backgroundRect, $operations);
                $operations[] = ['type' => 'rectangle', 'x' => $backgroundRect->x, 'y' => $backgroundRect->y, 'width' => $backgroundRect->width, 'height' => $backgroundRect->height, 'color' => $background] + ('text' === strtolower(trim($clips[($layerCount - 1) % \count($clips)])) ? ['text-mask' => $textMask] : []);
                if ($rounded) {
                    $operations[] = ['type' => 'pop-clip'];
                }
            }
            foreach (array_reverse($fragment->backgrounds) as $layer) {
                $clip = null !== $canvasBounds ? 'border-box' : ($layer['clip'] ?? $clips[($layer['layer-index'] ?? 0) % \count($clips)]);
                $clipRect = $canvasBounds ?? $this->backgroundBox($fragment, $clip);
                $rounded = null === $canvasBounds && $this->roundedClip($fragment, $clipRect, $operations);
                $clipped = null === $canvasBounds && !$rounded && $clipRect !== $fragment->bounds;
                if (null !== $canvasBounds) {
                    $layer['pattern']['x']['start'] += $fragment->bounds->x - $canvasBounds->x;
                    $layer['pattern']['y']['start'] += $fragment->bounds->y - $canvasBounds->y;
                }
                if ($clipped) {
                    $operations[] = ['type' => 'push-clip', 'x' => $clipRect->x, 'y' => $clipRect->y, 'width' => $clipRect->width, 'height' => $clipRect->height, 'clip-x' => true, 'clip-y' => true];
                }
                if ('image' === $layer['kind']) {
                    $operations[] = ['type' => 'background-image', ...$geometry, 'data' => $layer['image']->data, 'mime-type' => $layer['image']->mimeType, 'pattern' => $layer['pattern'], 'color' => 'black', 'image-rendering' => $style['image-rendering'] ?? 'auto', 'image-orientation' => $style['image-orientation'] ?? 'from-image'];
                } else {
                    $operations[] = ['type' => 'gradient', ...$geometry, 'gradient' => $layer['gradient'], 'pattern' => $layer['pattern']];
                }
                if ($isolated) {
                    $operations[array_key_last($operations)]['blend-mode'] = $modes[($layer['layer-index'] ?? 0) % \count($modes)]->value;
                }
                if ('text' === strtolower(trim($clip))) {
                    $operations[array_key_last($operations)]['text-mask'] = $textMask;
                }
                if ($clipped || $rounded) {
                    $operations[] = ['type' => 'pop-clip'];
                }
            }
            if ($isolated && \count($operations) > $backgroundStart) {
                $layers = array_splice($operations, $backgroundStart);
                $operations[] = ['type' => 'background-group', ...$geometry, 'layers' => $layers];
            }
        }
        if (null !== $canvasBounds) {
            return;
        }
        if (null !== $fragment->surfaceBackground) {
            $surface = $fragment->getPaddingBox();
            $rounded = $this->roundedClip($fragment, $surface, $operations);
            $operations[] = ['type' => 'rectangle', 'x' => $surface->x, 'y' => $surface->y, 'width' => $surface->width, 'height' => $surface->height, 'color' => $fragment->surfaceBackground];
            if ($rounded) {
                $operations[] = ['type' => 'pop-clip'];
            }
        }
        if ($fragment->shadows?->box) {
            $this->boxShadow($fragment, true, $operations);
        }
        $sides = [];
        foreach (['top', 'right', 'bottom', 'left'] as $edge) {
            $borderColor = $this->color($style['border-'.$edge.'-color'] ?? $style['border-color'] ?? $color, $color);
            $borderStyle = $style['border-'.$edge.'-style'] ?? $style['border-style'] ?? 'solid';
            $thickness = \in_array($borderStyle, ['none', 'hidden'], true) ? 0.0 : max(0.0, (float) ($style['border-'.$edge.'-width'] ?? $style['border-width'] ?? 0));
            $sides[$edge] = ['thickness' => $thickness, 'color' => $borderColor, 'style' => $borderStyle];
            if (isset($style['-renderer-border-'.$edge.'-width-keyword'])) {
                $sides[$edge]['width-keyword'] = $style['-renderer-border-'.$edge.'-width-keyword'];
            }
        }
        if ('1' !== ($style['-renderer-collapsed-border'] ?? '0') && max(array_column($sides, 'thickness')) > 0) {
            $operation = ['type' => 'border', ...$geometry, 'color' => $sides['top']['color'], 'thickness' => max(array_column($sides, 'thickness')), 'style' => $sides['top']['style']];
            if (\count(array_unique(array_map(serialize(...), $sides))) > 1) {
                $operation['sides'] = $sides;
                if (\in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) && 'auto' === ($style['left'] ?? 'auto') && 'auto' !== ($style['right'] ?? 'auto')) {
                    // The edge that placed the box, for a backend that draws its borders wider than they are
                    $operation['anchor'] = 'right';
                }
            } elseif (isset($sides['top']['width-keyword'])) {
                $operation['width-keyword'] = $sides['top']['width-keyword'];
            }
            if ($radii = RoundedRectangle::radii($fragment, $rect)) {
                $operation['radii'] = $radii;
            }
            if (null !== $source = $fragment->borderImage?->source) {
                $operation['source'] = \is_array($source) ? ['type' => 'gradient', 'gradient' => $source] : ['type' => 'image/svg+xml' === $source->mimeType ? 'svg' : 'image', 'data' => $source->data, 'mime-type' => $source->mimeType, 'color' => $color, ...$this->imagePolicy($style)];
                $operation['source-bounds'] = $geometry;
            }
            if (null === $fieldset || 0.0 === $fieldset->legendWidth) {
                $operations[] = $operation;
            } else {
                $left = max($rect->x, min($rect->x + $rect->width, $rect->x + $fieldset->legendLeft));
                $right = max($left, min($rect->x + $rect->width, $rect->x + $fieldset->legendLeft + $fieldset->legendWidth));
                $top = min($rect->height, $sides['top']['thickness']);
                foreach ([new Rect($rect->x, $rect->y, $left - $rect->x, $rect->height), new Rect($right, $rect->y, $rect->x + $rect->width - $right, $rect->height), new Rect($left, $rect->y + $top, $right - $left, max(0.0, $rect->height - $top))] as $clip) {
                    if ($clip->width <= 0.0 || $clip->height <= 0.0) {
                        continue;
                    }
                    $operations[] = ['type' => 'push-clip', 'x' => $clip->x, 'y' => $clip->y, 'width' => $clip->width, 'height' => $clip->height, 'clip-x' => true, 'clip-y' => true];
                    $operations[] = $operation;
                    $operations[] = ['type' => 'pop-clip'];
                }
            }
        }
    }

    private function shadowLayers(array $layers, array $style): array
    {
        foreach ($layers as &$layer) {
            $layer['color'] = $this->color($layer['color'], $style['color'] ?? 'black');
        }
        unset($layer);

        return $layers;
    }

    private function boxShadow(Fragment $fragment, bool $inset, array &$operations): void
    {
        $layers = array_values(array_filter($fragment->shadows->box ?? [], static fn (array $layer): bool => $inset === $layer['inset']));
        if (!$layers) {
            return;
        }
        $rect = $fragment->bounds;
        $borders = [];
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $borders[] = (float) ($fragment->style['border-'.$side.'-width'] ?? 0);
        }
        $operations[] = ['type' => 'box-shadow', 'x' => $rect->x, 'y' => $rect->y, 'width' => $rect->width, 'height' => $rect->height, 'radii' => RoundedRectangle::radii($fragment, $rect), 'border-widths' => $borders, 'inset' => $inset, 'layers' => $this->shadowLayers($layers, $fragment->style)];
    }

    private function textMask(Fragment $fragment): array
    {
        $identity = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $root = $fragment->transform ?? $identity;
        $origin = Transform::inversePoint($root, 0.0, 0.0);
        $horizontal = Transform::inversePoint($root, 1.0, 0.0);
        $vertical = Transform::inversePoint($root, 0.0, 1.0);
        if (null === $origin || null === $horizontal || null === $vertical) {
            return [];
        }
        $inverse = [$horizontal[0] - $origin[0], $horizontal[1] - $origin[1], $vertical[0] - $origin[0], $vertical[1] - $origin[1], $origin[0], $origin[1]];
        $excluded = new \SplObjectStorage();
        $visit = static function (Fragment $current, bool $outside = false) use (&$visit, $excluded, $fragment): void {
            $outside = $outside || ($current !== $fragment && null !== $current->topLayer);
            if ($outside) {
                $excluded[$current] = true;
            }
            foreach ($current->children as $child) {
                $visit($child, $outside);
            }
        };
        $visit($fragment);
        $mask = [];
        foreach (PaintOrder::build($fragment) as $step) {
            $current = $step['fragment'];
            if ('content' !== $step['type'] || null === $current->text || isset($excluded[$current]) || PaintOrder::isHidden($current)) {
                continue;
            }
            $draw = [];
            $this->content($current, $draw, $step['vertical-align'], $step['baseline-shift'], false);
            foreach ($draw as $operation) {
                if ('text' !== $operation['type']) {
                    continue;
                }
                $operation['matrix'] = \Symfony\Component\HtmlRenderer\Vector\Geometry::multiply($inverse, $step['matrix']);
                $operation['clips'] = [];
                foreach ($step['clips'] as $clip) {
                    $rect = $clip['rect'];
                    $operation['clips'][] = ['x' => $rect->x, 'y' => $rect->y, 'width' => $rect->width, 'height' => $rect->height, 'clip-x' => $clip['clip-x'], 'clip-y' => $clip['clip-y'], 'matrix' => \Symfony\Component\HtmlRenderer\Vector\Geometry::multiply($inverse, $clip['matrix'])] + (isset($clip['radii']) ? ['radii' => $clip['radii']] : []);
                }
                $mask[] = $operation;
            }
        }

        return $mask;
    }

    private function roundedClip(Fragment $fragment, Rect $rect, array &$operations): bool
    {
        if (!$radii = RoundedRectangle::radii($fragment, $rect)) {
            return false;
        }
        $operations[] = ['type' => 'push-clip', 'x' => $rect->x, 'y' => $rect->y, 'width' => $rect->width, 'height' => $rect->height, 'clip-x' => true, 'clip-y' => true, 'radii' => $radii];

        return true;
    }

    private function backgroundBox(Fragment $fragment, string $clip): Rect
    {
        return match (strtolower(trim($clip))) {
            'padding-box' => $fragment->getPaddingBox(),
            'content-box' => $fragment->getContentBox(),
            default => $fragment->bounds,
        };
    }

    private function content(Fragment $fragment, array &$operations, ?string $verticalAlign = null, float $baselineShift = 0.0, bool $selection = true, ?array $elision = null, ?array &$embeddedPaintRange = null, ?Rect $imageMapBox = null, ?array &$annotation = null): void
    {
        if (null !== $fragment->content) {
            if (null === $fragment->surfaceBackground && null !== $fragment->content->background) {
                $surface = $fragment->getPaddingBox();
                $operations[] = ['type' => 'rectangle', 'x' => $surface->x, 'y' => $surface->y, 'width' => $surface->width, 'height' => $surface->height, 'color' => $fragment->content->background];
            }
            array_push($operations, ...EmbeddedDocuments::place($fragment->content->displayList, $fragment->getContentBox(), $fragment->content->clipToBounds));
        }
        if (null === $fragment->pseudoElement && $fragment->node instanceof \Dom\Element && 'iframe' === strtolower($fragment->node->localName) && null !== $this->embedded && null !== $display = ($this->embedded)($fragment)) {
            $start = \count($operations);
            array_push($operations, ...EmbeddedDocuments::place($display, $fragment->getContentBox()));
            $embeddedPaintRange = [$start, \count($operations)];
        }
        $rect = $fragment->bounds;
        $geometry = ['x' => $rect->x, 'y' => $rect->y, 'width' => $rect->width, 'height' => $rect->height];
        $style = $fragment->style;
        $color = $this->color($style['color'] ?? 'black', 'black');
        if (null !== $fragment->image) {
            $operation = ['type' => 'image/svg+xml' === $fragment->image->mimeType ? 'svg' : 'image', ...$geometry, 'data' => $fragment->image->data, 'mime-type' => $fragment->image->mimeType, 'color' => $color, ...$this->imagePolicy($style)];
            if (null !== $href = $this->link($fragment)) {
                $operation['href'] = $href;
            }
            if ($fragment->node instanceof \Dom\Element) {
                $regions = [];
                foreach (\Symfony\Component\HtmlRenderer\Html\ImageMap::areas($fragment->node) as $area) {
                    if (null !== $region = \Symfony\Component\HtmlRenderer\Html\ImageMap::region($area, $this->layoutMetrics)) {
                        $href = $area->getAttribute('href');
                        $region['href'] = null === $href ? null : UrlResolver::resolve($href, $this->baseOf($area));
                        $regions[] = $region;
                    }
                }
                if ($regions) {
                    $operation['image-map'] = $regions;
                    $box = $imageMapBox ?? $rect;
                    $annotation = ['type' => 'image-map', 'x' => $box->x, 'y' => $box->y, 'width' => $box->width, 'height' => $box->height, 'regions' => $regions];
                    if (isset($operation['href'])) {
                        $annotation['href'] = $operation['href'];
                    }
                    if (null !== $imageMapBox && $imageMapBox != $rect) {
                        $operation['image-map-bounds'] = ['x' => $imageMapBox->x, 'y' => $imageMapBox->y, 'width' => $imageMapBox->width, 'height' => $imageMapBox->height];
                    }
                }
            }
            $operations[] = $operation;
        }
        if (null !== $fragment->text) {
            if (isset($style['-renderer-text-advance'])) {
                $geometry['width'] = (float) $style['-renderer-text-advance'];
                $geometry['y'] += (float) $style['-renderer-text-paint-offset'];
                $geometry['height'] = (float) $style['-renderer-text-paint-height'];
            }
            $fill = $this->color($style['-webkit-text-fill-color'] ?? 'currentColor', $color);
            $thickness = $style['text-decoration-thickness'] ?? 'auto';
            $thickness = \in_array($thickness, ['auto', 'from-font'], true) ? $thickness : max(0.0, (float) $thickness);
            $weight = $style['font-weight'] ?? 400;
            $weight = is_numeric($weight) ? $weight + 0 : (int) $weight;
            if (\is_float($weight) && $weight >= \PHP_INT_MIN && $weight < -(float) \PHP_INT_MIN && floor($weight) === $weight) {
                $weight = (int) $weight;
            }
            $operation = ['type' => 'text', ...$geometry, 'text' => $fragment->text, 'color' => $fill, 'font-family' => $style['font-family'] ?? 'sans-serif', 'font-size' => (float) ($style['font-size'] ?? 16), 'font-weight' => $weight, 'font-style' => $style['font-style'] ?? 'normal', 'text-decoration-line' => $style['text-decoration-line'] ?? $style['text-decoration'] ?? 'none', 'text-decoration-style' => $style['text-decoration-style'] ?? 'solid', 'text-decoration-color' => $this->color($style['text-decoration-color'] ?? 'currentColor', $color), 'text-decoration-thickness' => $thickness, 'direction' => $style['direction'] ?? 'ltr', 'vertical-align' => $verticalAlign ?? 'baseline', 'baseline-shift' => $baselineShift, 'baseline' => $rect->y + (float) ($style['-renderer-baseline'] ?? (float) ($style['font-size'] ?? 16) * 0.8)];
            if ('marker' === $fragment->pseudoElement) {
                $operation['pseudo-element'] = 'marker';
            }
            if (null !== $href = $this->link($fragment)) {
                $operation['href'] = $href;
            }
            foreach (['font-variant-caps', 'font-variant-numeric', 'font-variant-position'] as $property) {
                if ('normal' !== ($style[$property] ?? 'normal')) {
                    $operation[$property] = $style[$property];
                }
            }
            foreach (['letter-spacing', 'word-spacing'] as $property) {
                if (0.0 !== ($spacing = (float) ($style[$property] ?? 0))) {
                    $operation[$property] = $spacing;
                }
            }
            if ($selection && $fragment->shadows?->text && '' !== $operation['text']) {
                $source = $operation;
                if (null !== $fragment->run?->caretPositions) {
                    $source['caret-positions'] = $fragment->run->caretPositions;
                }
                if (null !== $elision) {
                    $source['clips'] = [['x' => $elision[0], 'y' => $rect->y, 'width' => max(0.0, $elision[1] - $elision[0]), 'height' => $rect->height, 'clip-x' => true, 'clip-y' => false, 'matrix' => [1.0, 0.0, 0.0, 1.0, 0.0, 0.0]]];
                }
                $operations[] = ['type' => 'text-shadow', ...$geometry, 'source' => $source, 'layers' => $this->shadowLayers($fragment->shadows->text, $style)];
            }
            if (null !== $elision) {
                $operations[] = ['type' => 'push-clip', 'x' => $elision[0], 'y' => $rect->y, 'width' => max(0.0, $elision[1] - $elision[0]), 'height' => $rect->height, 'clip-y' => false];
            }
            if ($selection) {
                $this->text($fragment, $operation, $operations);
            } elseif ('' !== $operation['text']) {
                $operations[] = $operation;
            }
            if (null !== $elision) {
                $operations[] = ['type' => 'pop-clip'];
            }
        }
    }

    private function link(Fragment $fragment): ?string
    {
        $element = $fragment->node instanceof \Dom\Element ? $fragment->node : $fragment->node?->parentElement;
        $link = $element?->closest('a[href], area[href]');

        return null === $link ? null : UrlResolver::resolve($link->getAttribute('href'), $this->baseOf($link));
    }

    private function baseOf(\Dom\Element $element): string
    {
        return $this->bases[spl_object_id($element->ownerDocument)."\0".$element->baseURI] ??= UrlResolver::baseOf($element);
    }

    private function text(Fragment $fragment, array $operation, array &$operations): void
    {
        $run = $fragment->run;
        $selection = $run?->selection;
        if (null === $selection) {
            if ('' !== $operation['text']) {
                $operations[] = $operation;
            }

            return;
        }
        preg_match_all('/\X/u', $operation['text'], $matches);
        $graphemes = $matches[0];
        $count = \count($graphemes);
        $font = new FontStyle($operation['font-family'], $operation['font-size'], $operation['height'], $operation['font-weight'], $operation['direction'], $operation['font-style'], $operation['letter-spacing'] ?? 0.0, $operation['word-spacing'] ?? 0.0, $operation['font-variant-caps'] ?? 'normal', $operation['font-variant-numeric'] ?? 'normal', $operation['font-variant-position'] ?? 'normal');
        $measured = null === $run->caretPositions ? $this->textMeasurer->measure($operation['text'], $font)->caretPositions : null;
        $explicit = $run->caretPositions ?? $measured;
        $prefixes = $explicit ?? [0 => 0.0, $count => $operation['width']];
        $at = function (int $offset) use (&$prefixes, $graphemes, $font): float {
            return $prefixes[$offset] ??= $this->textMeasurer->measure(implode('', \array_slice($graphemes, 0, $offset)), $font)->width;
        };
        $first = max(0, min($count, $run->toDisplay(min($selection->anchor, $selection->focus))));
        $last = max(0, min($count, $run->toDisplay(max($selection->anchor, $selection->focus))));
        $scheme = ColorScheme::used($fragment->style['color-scheme'] ?? 'normal', $this->preferredColorScheme);
        $computedColor = $this->color($fragment->style['color'] ?? $operation['color'], $operation['color']);
        $foreground = $this->selectionColor($selection->foreground, $scheme, $computedColor);
        $background = $this->selectionColor($selection->background, $scheme, $computedColor);
        if ($first < $last) {
            $operations[] = ['type' => 'rectangle', 'x' => $operation['x'] + min($at($first), $at($last)), 'y' => $operation['y'], 'width' => abs($at($last) - $at($first)), 'height' => $operation['height'], 'color' => $background];
            if (0 === $first && $last === $count) {
                $operations[] = array_replace($operation, ['color' => $foreground]);
            } elseif (null !== $explicit && array_is_list($explicit) && \count($explicit) === $count + 1) {
                $left = min($at($first), $at($last));
                $right = max($at($first), $at($last));
                if ($left === $right) {
                    $operations[] = $operation;
                } else {
                    $runLeft = min(0.0, min($explicit));
                    $runRight = max($operation['width'], max($explicit));
                    // Partition visual space, preserving outer ink and complete shaping context without alpha overdraw.
                    foreach ([[$runLeft, $left, false], [$left, $right, true], [$right, $runRight, false]] as [$from, $to, $selected]) {
                        if ($to > $from) {
                            $operations[] = ['type' => 'push-clip', 'x' => $operation['x'] + $from, 'y' => $operation['y'], 'width' => $to - $from, 'height' => $operation['height'], 'clip-left' => $from > $runLeft, 'clip-right' => $to < $runRight, 'clip-y' => false];
                            $operations[] = array_replace($operation, ['color' => $selected ? $foreground : $operation['color']]);
                            $operations[] = ['type' => 'pop-clip'];
                        }
                    }
                }
            } else {
                foreach ([[0, $first, false], [$first, $last, true], [$last, $count, false]] as [$from, $to, $selected]) {
                    if ($from < $to) {
                        $operations[] = array_replace($operation, ['x' => $operation['x'] + min($at($from), $at($to)), 'width' => abs($at($to) - $at($from)), 'text' => implode('', \array_slice($graphemes, $from, $to - $from)), 'color' => $selected ? $foreground : $operation['color']]);
                    }
                }
            }
        } elseif ('' !== $operation['text']) {
            $operations[] = $operation;
        }
        if (null !== $caret = CaretGeometry::bounds($fragment, $this->textMeasurer, $this->layoutMetrics)) {
            $color = $fragment->style['caret-color'] ?? $computedColor;
            $color = 'auto' === $color ? $computedColor : $this->selectionColor($color, $scheme, $computedColor);
            $operation = ['type' => 'caret', 'x' => $caret->x, 'y' => $caret->y, 'width' => $caret->width, 'height' => $caret->height, 'color' => $color];
            if ('auto' !== ($shape = $fragment->style['caret-shape'] ?? 'auto')) {
                $operation['shape'] = 'underscore' === $shape ? 'underline' : $shape;
            }
            if ('manual' === ($fragment->style['caret-animation'] ?? 'auto')) {
                $operation['blink'] = false;
            }
            $operations[] = $operation;
        }
    }

    private function selectionColor(string $value, string $scheme, string $current): string
    {
        $resolved = ColorValue::parse($value, $scheme, static fn (string $color) => 'currentcolor' === $color ? ColorValue::parse($current, $scheme) : null);

        return \is_array($resolved) ? ColorValue::stringify($resolved) : $current;
    }

    private function color(string $color, string $current): string
    {
        return 'currentcolor' === strtolower($color) ? $current : $color;
    }

    private function ellipsis(Fragment $owner, \WeakMap $plan, int &$prefixBytes, int &$prefixQueries, int &$clustersRemaining, array $steps, int $ownerIndex, array &$markers, ?\WeakMap &$lastSteps, ?\WeakMap &$layerStarts): void
    {
        if ('ellipsis' !== ($owner->style['text-overflow'] ?? 'clip') || 'visible' === ($owner->style['overflow-x'] ?? $owner->style['overflow'] ?? 'visible')) {
            return;
        }
        if (\in_array('text', Selector::splitTopLevel($owner->style['background-clip'] ?? 'border-box'), true)) {
            return;
        }
        if (!\in_array($owner->style['display'] ?? 'block', ['block', 'flow-root', 'inline-block', 'table-cell', 'table-caption', 'list-item'], true)) {
            return;
        }
        $lines = [];
        $members = new \WeakMap();
        if (\count($owner->children) > 100000) {
            throw new LengthException('Text overflow inline traversal exceeds its paint budget.');
        }
        $pending = [];
        for ($index = \count($owner->children) - 1; $index >= 0; --$index) {
            $pending[] = $owner->children[$index];
        }
        $participants = 100000;
        while ($pending) {
            if (--$participants < 0) {
                throw new LengthException('Text overflow inline traversal exceeds its paint budget.');
            }
            $fragment = array_pop($pending);
            if (\in_array($fragment->style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
                continue;
            }
            if ('inline' !== ($fragment->style['display'] ?? 'inline') || \in_array($fragment->style['float'] ?? 'none', ['left', 'right'], true) || \in_array('text', Selector::splitTopLevel($fragment->style['background-clip'] ?? 'border-box'), true) || null !== $fragment->transform || null !== $fragment->content || null !== $fragment->image || null !== $fragment->run?->selection) {
                return;
            }
            $members[$fragment] = true;
            if (null !== $fragment->text && !PaintOrder::isHidden($fragment)) {
                $baseline = $fragment->bounds->y + (float) ($fragment->style['-renderer-baseline'] ?? 0);
                $lines[(string) $baseline][] = $fragment;
            }
            if (\count($pending) + \count($fragment->children) > $participants) {
                throw new LengthException('Text overflow inline traversal exceeds its paint budget.');
            }
            for ($index = \count($fragment->children) - 1; $index >= 0; --$index) {
                $pending[] = $fragment->children[$index];
            }
        }
        $lastStep = null;
        $boundary = $ownerIndex;
        $ownerClips = $steps[$ownerIndex]['clips'];
        $box = $owner->getContentBox();
        $style = $owner->style;
        $font = new FontStyle($style['font-family'] ?? 'sans-serif', (float) ($style['font-size'] ?? 16), (float) ($style['line-height'] ?? 16), (float) ($style['font-weight'] ?? 400), $style['direction'] ?? 'ltr', $style['font-style'] ?? 'normal', (float) ($style['letter-spacing'] ?? 0), (float) ($style['word-spacing'] ?? 0), $style['font-variant-caps'] ?? 'normal', $style['font-variant-numeric'] ?? 'normal', $style['font-variant-position'] ?? 'normal');
        $rtl = 'rtl' === $font->direction;
        $markerWidth = null;
        foreach ($lines as $baseline => $line) {
            $left = min(array_map(static fn (Fragment $fragment): float => $fragment->bounds->x, $line));
            $right = max(array_map(static fn (Fragment $fragment): float => $fragment->bounds->x + $fragment->bounds->width, $line));
            if (!$rtl && $right <= $box->x + $box->width || $rtl && $left >= $box->x) {
                continue;
            }
            $markerWidth ??= $this->textMeasurer->measure('…', $font)->width;
            $edge = $rtl ? $box->x + $markerWidth : $box->x + $box->width - $markerWidth;
            $clusters = [];
            foreach ($line as $fragment) {
                $text = $fragment->text;
                $count = preg_match_all('/\X/u', $text);
                $textStyle = $fragment->style;
                $textFont = new FontStyle($textStyle['font-family'] ?? 'sans-serif', (float) ($textStyle['font-size'] ?? 16), $fragment->bounds->height, (float) ($textStyle['font-weight'] ?? 400), $textStyle['direction'] ?? 'ltr', $textStyle['font-style'] ?? 'normal', (float) ($textStyle['letter-spacing'] ?? 0), (float) ($textStyle['word-spacing'] ?? 0), $textStyle['font-variant-caps'] ?? 'normal', $textStyle['font-variant-numeric'] ?? 'normal', $textStyle['font-variant-position'] ?? 'normal');
                $metrics = $this->textMeasurer->measure($text, $textFont);
                $positions = $metrics->caretPositions;
                if (null !== $positions && \count($positions) !== $count + 1) {
                    $positions = null;
                }
                if (null === $positions) {
                    $cost = \strlen($text) * $count;
                    if ($cost > $prefixBytes || $count > $prefixQueries) {
                        throw new LengthException('Text overflow prefix measurement exceeds its paint budget; provide full-run caret positions for long text.');
                    }
                    $prefixBytes -= $cost;
                    $prefixQueries -= $count;
                    preg_match_all('/\X/u', $text, $matches);
                    $positions = [0.0];
                    $prefix = '';
                    foreach ($matches[0] as $grapheme) {
                        $prefix .= $grapheme;
                        $positions[] = $this->textMeasurer->measure($prefix, $textFont)->width;
                    }
                }
                $boundaries = $metrics->atomicClusterBoundaries;
                if (null !== $boundaries && $boundaries[\count($boundaries) - 1] !== $count) {
                    throw new InvalidArgumentException('Atomic cluster boundaries must end at the measured logical grapheme count.');
                }
                $clusterCount = null === $boundaries ? $count : \count($boundaries) - 1;
                if ($clusterCount > $clustersRemaining) {
                    throw new LengthException('Text overflow cluster planning exceeds its paint budget.');
                }
                $clustersRemaining -= $clusterCount;
                for ($index = 1; $index <= $clusterCount; ++$index) {
                    $a = $positions[$boundaries[$index - 1] ?? $index - 1];
                    $b = $positions[$boundaries[$index] ?? $index];
                    $clusters[] = [$fragment->bounds->x + min($a, $b), $fragment->bounds->x + max($a, $b)];
                }
            }
            if (!$clusters) {
                continue;
            }
            usort($clusters, static fn (array $a, array $b): int => $rtl ? $a[0] <=> $b[0] : $b[1] <=> $a[1]);
            foreach ($clusters as [$from, $to]) {
                if ($rtl ? $from < $edge : $to > $edge) {
                    $edge = $rtl ? max($edge, $to) : min($edge, $from);
                }
            }
            $retained = array_values(array_filter($clusters, static fn (array $cluster): bool => $rtl ? $cluster[0] >= $edge : $cluster[1] <= $edge));
            if (!$retained) {
                continue;
            }
            $edge = $rtl ? min(array_column($retained, 0)) : max(array_column($retained, 1));
            $first = $clusters[\count($clusters) - 1];
            if ($rtl ? $edge >= $first[1] : $edge <= $first[0]) {
                continue;
            }
            $top = min(array_map(static fn (Fragment $fragment): float => $fragment->bounds->y, $line));
            $height = max(array_map(static fn (Fragment $fragment): float => $fragment->bounds->height, $line));
            $markerStyle = array_replace($style, ['-renderer-baseline' => (string) ((float) $baseline - $top)]);
            $marker = new Fragment($owner->node, new Rect($rtl ? $edge - $markerWidth : $edge, $top, $markerWidth, $height), $markerStyle, '…', [], null, null, [], null, null, null, null, null, null, null, null, null, $owner->shadows, null, null, null, $owner->paintOrder);
            if (null === $lastStep) {
                if (null === $lastSteps) {
                    if (\count($steps) > 1000000) {
                        throw new LengthException('Text overflow paint-order indexing exceeds its paint budget.');
                    }
                    $lastSteps = new \WeakMap();
                    $layerStarts = new \WeakMap();
                    foreach ($steps as $index => $step) {
                        $lastSteps[$step['fragment']] = $index;
                        if (isset($step['stacking-level'])) {
                            $layerStarts[$step['fragment']] = [$index, $step['stacking-level']];
                        }
                    }
                }
                $lastStep = $ownerIndex;
                foreach ($members as $member => $present) {
                    if (!isset($lastSteps[$member])) {
                        continue;
                    }
                    $index = $lastSteps[$member];
                    $lastStep = max($lastStep, $index);
                    foreach ($steps[$index]['clips'] as $clip) {
                        if ($clip['owner'] === $owner) {
                            $ownerClips = [...$steps[$ownerIndex]['clips'], $clip];
                            break;
                        }
                    }
                }
                $pending = [[$owner, false]];
                $boundary = $lastStep;
                while ($pending) {
                    [$member, $insideLayer] = array_pop($pending);
                    if ($member !== $owner && isset($layerStarts[$member]) && !$insideLayer) {
                        [$start, $level] = $layerStarts[$member];
                        if ($level >= 0) {
                            $boundary = min($boundary, $start - 1);
                        }
                        $insideLayer = true;
                    }
                    foreach ($member->children as $child) {
                        if (isset($members[$child])) {
                            $pending[] = [$child, $insideLayer];
                        }
                    }
                }
            }
            $markers[$boundary][] = [$marker, $ownerClips];
            foreach ($line as $index => $fragment) {
                $plan[$fragment] = [$rtl ? $edge : $box->x, $rtl ? $box->x + $box->width : $edge];
            }
        }
    }

    private function imageMap(array $step, array $annotation, array &$activeClips, array &$operations): void
    {
        $relative = null;
        if ($step['matrix'] !== $step['image-map-matrix']) {
            $origin = Transform::inversePoint($step['matrix'], 0.0, 0.0);
            $horizontal = Transform::inversePoint($step['matrix'], 1.0, 0.0);
            $vertical = Transform::inversePoint($step['matrix'], 0.0, 1.0);
            if (null === $origin || null === $horizontal || null === $vertical) {
                return;
            }
            $inverse = [$horizontal[0] - $origin[0], $horizontal[1] - $origin[1], $vertical[0] - $origin[0], $vertical[1] - $origin[1], $origin[0], $origin[1]];
            $relative = \Symfony\Component\HtmlRenderer\Vector\Geometry::multiply($inverse, $step['image-map-matrix']);
        }
        $this->clips($activeClips, $step['image-map-clips'], $operations);
        if (null !== $relative) {
            $operations[] = ['type' => 'push-transform', 'matrix' => $relative];
        }
        $operations[] = $annotation;
        if (null !== $relative) {
            $operations[] = ['type' => 'pop-transform'];
        }
    }

    private function imagePolicy(array $style): array
    {
        $policy = [];
        foreach (['image-rendering', 'image-orientation'] as $name) {
            if (isset($style[$name])) {
                $policy[$name] = strtolower(trim($style[$name]));
            }
        }

        return $policy;
    }

    /** @param list<array{Fragment, array}> $markers */
    private function markers(array $markers, array &$activeClips, array &$operations): void
    {
        foreach ($markers as [$marker, $clips]) {
            $this->clips($activeClips, $clips, $operations);
            $start = \count($operations);
            $embeddedPaintRange = null;
            $this->content($marker, $operations, null, 0.0, true, null, $embeddedPaintRange);
            if ('none' === ($marker->style['forced-color-adjust'] ?? null)) {
                for ($index = $start, $end = \count($operations); $index < $end; ++$index) {
                    if (null === $embeddedPaintRange || $index < $embeddedPaintRange[0] || $index >= $embeddedPaintRange[1]) {
                        $operations[$index]['forced-color-adjust'] = 'none';
                    }
                }
            }
        }
    }
}
