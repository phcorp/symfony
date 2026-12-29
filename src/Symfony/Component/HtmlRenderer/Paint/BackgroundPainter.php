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

use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\CurrentColor;
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Fragment;

/**
 * @internal
 */
final class BackgroundPainter
{
    /**
     * @param \Closure(Fragment): array $textMask
     */
    public function paint(\Closure $textMask, Fragment $fragment, array &$operations, ?Rect $canvasBounds = null, bool $suppressBackground = false): void
    {
        $fieldset = null === $canvasBounds ? $fragment->fieldset : null;
        if (null !== $fieldset) {
            $bounds = $fragment->bounds;
            $fragment = new Fragment(
                $fragment->node,
                $fieldset->getBorderBox($bounds),
                $fragment->style,
                $fragment->text,
                $fragment->children,
                $fragment->image,
                $fragment->transform,
                $fragment->backgrounds,
                $fragment->run,
                $fragment->pseudoElement,
                $fragment->topLayer,
                $fragment->scroll,
                $fragment->borderImage,
                $fragment->anchor,
                $fragment->content,
                $fragment->surfaceBackground,
                $fragment->outline,
                $fragment->shadows,
                null,
                $fragment->clip,
                $fragment->mask,
                $fragment->paintOrder,
            );
        }
        $rect = $canvasBounds ?? $fragment->bounds;
        if ('table-border' === $fragment->pseudoElement) {
            $color = ColorValue::parse($fragment->style['color'] ?? 'black');
            $operations[] = [
                'type' => 'line',
                'x1' => $rect->x,
                'y1' => $rect->y,
                'x2' => $rect->x + $rect->width,
                'y2' => $rect->y + $rect->height,
                'width' => (float) $fragment->style['-renderer-line-width'],
                'style' => $fragment->style['border-style'],
                'color' => \is_array($color) ? $color : [[0.0, 0.0, 0.0], 1.0],
                'start' => \array_map(
                    static fn (string $bit): bool => '1' === $bit,
                    str_split($fragment->style['-renderer-line-start']),
                ),
                'end' => \array_map(
                    static fn (string $bit): bool => '1' === $bit,
                    str_split($fragment->style['-renderer-line-end']),
                ),
            ];

            return;
        }
        if (null === $canvasBounds && $fragment->shadows?->box) {
            $this->boxShadow($fragment, false, $operations);
        }
        $geometry = ['x' => $rect->x, 'y' => $rect->y, 'width' => $rect->width, 'height' => $rect->height];
        $color = CurrentColor::resolve($fragment->style['color'] ?? 'black', 'black');
        if (!$suppressBackground) {
            $this->backgroundLayers($textMask, $fragment, $canvasBounds, $geometry, $color, $operations);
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
        $this->border($fragment, $rect, $geometry, $color, $fieldset, $operations);
    }

    public static function shadowLayers(array $layers, array $style): array
    {
        foreach ($layers as &$layer) {
            $layer['color'] = CurrentColor::resolve($layer['color'], $style['color'] ?? 'black');
        }
        unset($layer);

        return $layers;
    }

    public static function imagePolicy(array $style): array
    {
        $policy = [];
        foreach (['image-rendering', 'image-orientation'] as $name) {
            if (isset($style[$name])) {
                $policy[$name] = strtolower(trim($style[$name]));
            }
        }

        return $policy;
    }

    /**
     * The background color and layers, each in its clip box, or all over the canvas when it paints the root background.
     *
     * @param \Closure(Fragment): array $textMask
     */
    private function backgroundLayers(\Closure $textMask, Fragment $fragment, ?Rect $canvasBounds, array $geometry, string $color, array &$operations): void
    {
        $style = $fragment->style;
        $clips = null !== $canvasBounds ? ['border-box'] : (Selector::splitTopLevel($style['background-clip'] ?? 'border-box') ?: ['border-box']);
        $textMask = \in_array('text', \array_map(strtolower(...), $clips), true) ? $textMask($fragment) : null;
        $layerCount = max(1, \count(Selector::splitTopLevel($style['background-image'] ?? $style['background'] ?? 'none')));
        $backgroundStart = \count($operations);
        $isolated = false;
        if ([] !== $fragment->backgrounds && isset($style['background-blend-mode']) && 'normal' !== strtolower(trim($style['background-blend-mode']))) {
            $modes = BlendMode::fromList($style['background-blend-mode']) ?? [BlendMode::Normal];
            $isolated = array_any($modes, static fn (BlendMode $mode): bool => BlendMode::Normal !== $mode);
        }
        $background = CurrentColor::resolve($style['background-color'] ?? $style['background'] ?? 'transparent', $color);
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

    /**
     * The border, unless the table it is in draws it collapsed, broken where the legend of a fieldset sits.
     */
    private function border(Fragment $fragment, Rect $rect, array $geometry, string $color, ?FieldsetGeometry $fieldset, array &$operations): void
    {
        $style = $fragment->style;
        $sides = [];
        foreach (['top', 'right', 'bottom', 'left'] as $edge) {
            $borderColor = CurrentColor::resolve($style['border-'.$edge.'-color'] ?? $style['border-color'] ?? $color, $color);
            $borderStyle = $style['border-'.$edge.'-style'] ?? $style['border-style'] ?? 'solid';
            $thickness = \in_array($borderStyle, ['none', 'hidden'], true) ? 0.0 : max(0.0, (float) ($style['border-'.$edge.'-width'] ?? $style['border-width'] ?? 0));
            $sides[$edge] = ['thickness' => $thickness, 'color' => $borderColor, 'style' => $borderStyle];
            if (isset($style['-renderer-border-'.$edge.'-width-keyword'])) {
                $sides[$edge]['width-keyword'] = $style['-renderer-border-'.$edge.'-width-keyword'];
            }
        }
        if ('1' !== ($style['-renderer-collapsed-border'] ?? '0') && max(array_column($sides, 'thickness')) > 0) {
            $operation = ['type' => 'border', ...$geometry, 'color' => $sides['top']['color'], 'thickness' => max(array_column($sides, 'thickness')), 'style' => $sides['top']['style']];
            if (\count(array_unique(\array_map(serialize(...), $sides))) > 1) {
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
                $operation['source'] = \is_array($source) ? ['type' => 'gradient', 'gradient' => $source] : ['type' => 'image/svg+xml' === $source->mimeType ? 'svg' : 'image', 'data' => $source->data, 'mime-type' => $source->mimeType, 'color' => $color, ...self::imagePolicy($style)];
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
        // Like Chrome, a part of a sliced inline box casts the shadow of the box laid out on one line, which goes on past its
        // cuts and which it clips there, at its border edge, and nowhere else
        if (null !== $cut = $fragment->style['-renderer-shadow-cut'] ?? null) {
            $reach = 0.0;
            foreach ($layers as $layer) {
                $reach = max($reach, abs($layer['x']) + abs($layer['spread']) + 2 * $layer['blur']);
            }
            $left = str_contains($cut, 'left');
            $right = str_contains($cut, 'right');
            $operations[] = ['type' => 'push-clip', 'x' => $rect->x, 'y' => $rect->y, 'width' => $rect->width, 'height' => $rect->height, 'clip-x' => false, 'clip-left' => $left, 'clip-right' => $right, 'clip-y' => false];
            $rect = new Rect($rect->x - ($left ? $reach : 0.0), $rect->y, $rect->width + ($left ? $reach : 0.0) + ($right ? $reach : 0.0), $rect->height);
        }
        $operations[] = ['type' => 'box-shadow', 'x' => $rect->x, 'y' => $rect->y, 'width' => $rect->width, 'height' => $rect->height, 'radii' => RoundedRectangle::radii($fragment, $rect), 'border-widths' => $borders, 'inset' => $inset, 'layers' => self::shadowLayers($layers, $fragment->style)];
        if (null !== $cut) {
            $operations[] = ['type' => 'pop-clip'];
        }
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
}
