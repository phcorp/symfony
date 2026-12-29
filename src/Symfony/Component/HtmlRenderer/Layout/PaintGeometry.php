<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Layout;

use Symfony\Component\HtmlRenderer\Css\BackgroundParser;
use Symfony\Component\HtmlRenderer\Css\ColorScheme;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\ComputedValues;
use Symfony\Component\HtmlRenderer\Css\DeclarationExpander;
use Symfony\Component\HtmlRenderer\Css\GradientParser;
use Symfony\Component\HtmlRenderer\Css\ImageSource;
use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\Css\PropertySyntax;
use Symfony\Component\HtmlRenderer\Css\RectClipParser;
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry;
use Symfony\Component\HtmlRenderer\Paint\GradientGeometry;
use Symfony\Component\HtmlRenderer\Paint\MaskGeometry;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Text\CaretGeometry;
use Symfony\Component\HtmlRenderer\Vector\SvgDocument;

/**
 * @internal
 */
final class PaintGeometry
{
    public function __construct(private readonly LayoutUnits $units, private readonly TextMeasurerInterface $textMeasurer, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly ?ResourceCollection $resources, private readonly string $preferredColorScheme, private readonly float $resolution)
    {
    }

    public function backgrounds(array $style, Rect $bounds, FontStyle $font, ?Fragment $fragment = null, ?ImageResource $providedImage = null, string $purpose = 'background'): array
    {
        if (isset($style['background'])) {
            $style += BackgroundParser::components($style['background']);
        }
        $source = $style['background-image'] ?? 'none';
        if ('none' === strtolower(trim($source))) {
            return [];
        }
        $scheme = ColorScheme::used($style['color-scheme'] ?? 'normal', $this->preferredColorScheme);
        $alias = fn (string $value) => $this->units->colorAlias($value, $scheme);
        $current = ColorValue::parse($style['color'] ?? 'black', $scheme, $alias);
        $current = \is_array($current) ? $current : [[0.0, 0.0, 0.0], 1.0];
        $color = static fn (string $value) => ColorValue::parse($value, $scheme, static fn (string $name) => 'currentcolor' === $name ? $current : $alias($name));
        $length = fn (string $value, bool $vertical): ?float => str_contains($value, '%') ? null : $this->units->length($value, $vertical ? $bounds->height : $bounds->width, $font, $purpose.'-image', $vertical, false);
        $linear = fn (string $value, bool $vertical): ?array => Length::linear(fn (float $base): ?float => $this->units->length($value, $base, $font, $purpose.'-image', $vertical, false));
        $out = [];
        $layers = \array_slice(Selector::splitTopLevel($source), 0, 32);
        foreach ($layers as $layerIndex => $layer) {
            $selected = ImageSource::imageSet($layer, $this->resolution);
            $imageSource = $selected[0] ?? $layer;
            $layoutLength = fn (string $value, bool $vertical): ?float => str_contains($value, '%') ? null : $this->units->length($value, $vertical ? $bounds->height : $bounds->width, $font, $purpose.'-layout', $vertical);
            $part = static fn (string $property, string $fallback) => BackgroundParser::part($property, $style[$property] ?? $fallback, $layoutLength, $layerIndex);
            $origin = match ($part('background-origin', 'padding-box')) {
                'content-box' => $fragment?->getContentBox() ?? $bounds,
                'border-box' => $bounds,
                default => $fragment?->getPaddingBox() ?? $bounds,
            };
            $originX = $origin->x - $bounds->x;
            $originY = $origin->y - $bounds->y;
            // A part of an inline box cut at its lines positions its background in the box laid out on one line
            if (isset($style['-renderer-background-slice'])) {
                [$offset, $total, $borderLeft, $borderRight, $paddingLeft, $paddingRight] = \array_map(\floatval(...), explode(' ', $style['-renderer-background-slice']));
                [$start, $end] = match ($part('background-origin', 'padding-box')) {
                    'content-box' => [$borderLeft + $paddingLeft, $borderRight + $paddingRight],
                    'border-box' => [0.0, 0.0],
                    default => [$borderLeft, $borderRight],
                };
                $originX = $start - $offset;
                $origin = new Rect($bounds->x + $originX, $origin->y, max(0.0, $total - $start - $end), $origin->height);
            }
            $size = $part('background-size', 'auto') ?? [null, null];
            $position = $part('background-position', '0% 0%') ?? [['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false]];
            $repeat = $part('background-repeat', 'repeat') ?? ['repeat', 'repeat'];
            foreach (['x', 'y'] as $axis => $name) {
                $position[$axis] = $part('background-position-'.$name, '') ?? $position[$axis];
                $repeat[$axis] = $part('background-repeat-'.$name, '') ?? $repeat[$axis];
            }
            $dimension = static fn (?array $value, float $area): ?float => null === $value ? null : max(0.0, $area * $value['percent'] / 100 + $value['offset']);
            if (null !== $url = ImageSource::url($imageSource)) {
                if (null === $image = $providedImage ?? $this->resources?->image($url, 'none' !== strtolower(trim($style['image-orientation'] ?? 'from-image')))) {
                    continue;
                }
                $resolution = 'image/svg+xml' === $image->mimeType ? 1.0 : ($selected[1] ?? 1.0);
                $naturalWidth = $image->width / $resolution;
                $naturalHeight = $image->height / $resolution;
                $naturalWidth = $this->layoutMetrics?->constrainLength($naturalWidth, $purpose.'-intrinsic-width', false) ?? $naturalWidth;
                $naturalHeight = $naturalWidth * $image->height / $image->width;
                $naturalHeight = $this->layoutMetrics?->constrainLength($naturalHeight, $purpose.'-intrinsic-height', true) ?? $naturalHeight;
                [$width, $height] = BackgroundGeometry::imageSize($naturalWidth, $naturalHeight, $origin->width, $origin->height, $dimension($size[0], $origin->width), $dimension($size[1], $origin->height), $size[2] ?? null, $image->height / $image->width);
                $width = $this->layoutMetrics?->constrainLength($width, $purpose.'-size', false) ?? $width;
                $height = $this->layoutMetrics?->constrainLength($height, $purpose.'-size', true) ?? $height;
                if ($width <= 0 || $height <= 0) {
                    continue;
                }
                $axes = $this->backgroundAxes($originX, $originY, $origin->width, $origin->height, $width, $height, $position, $repeat);
                $out[] = ['kind' => 'image', 'image' => $image, 'pattern' => $axes, 'clip' => $part('background-clip', 'border-box') ?? 'border-box', 'layer-index' => $layerIndex];
                continue;
            }
            foreach (ValueTokenizer::split($imageSource) as $token) {
                if (null !== $gradient = GradientParser::parse($token, $length, $color, $linear)) {
                    $width = $dimension($size[0], $origin->width) ?? $origin->width;
                    $height = $dimension($size[1], $origin->height) ?? $origin->height;
                    if (isset($size[2])) {
                        [$width, $height] = [$origin->width, $origin->height];
                    }
                    $width = $this->layoutMetrics?->constrainLength($width, $purpose.'-size', false) ?? $width;
                    $height = $this->layoutMetrics?->constrainLength($height, $purpose.'-size', true) ?? $height;
                    $axes = $this->backgroundAxes($originX, $originY, $origin->width, $origin->height, $width, $height, $position, $repeat);
                    if ($width > 0 && $height > 0 && null !== $model = GradientGeometry::resolveModel($gradient, $axes['x']['size'], $axes['y']['size'], $color)) {
                        if (\count($layers) > 1) {
                            $model['layer-index'] = $layerIndex;
                        }
                        $out[] = ['kind' => 'gradient', 'gradient' => $model, 'pattern' => $axes, 'clip' => $part('background-clip', 'border-box') ?? 'border-box', 'layer-index' => $layerIndex];
                    }
                    break;
                }
            }
        }

        return $out;
    }

    public function mask(Fragment $fragment, FontStyle $font): ?MaskGeometry
    {
        $style = $fragment->style;
        $source = $style['mask-image'] ?? 'none';
        if ('none' === strtolower(trim($source)) || 1 !== \count(Selector::splitTopLevel($source))
            || !\in_array(strtolower(trim($style['mask-mode'] ?? 'match-source')), ['alpha', 'match-source'], true)
            || 'add' !== strtolower(trim($style['mask-composite'] ?? 'add'))
            || !\in_array(strtolower(trim($style['mask-origin'] ?? 'border-box')), ['border-box', 'padding-box', 'content-box'], true)
            || !\in_array(strtolower(trim($style['mask-clip'] ?? 'border-box')), ['border-box', 'padding-box', 'content-box'], true)
            || null === $url = ImageSource::url($source)
        ) {
            return null;
        }
        if (null !== parse_url($url, \PHP_URL_FRAGMENT)) {
            return null;
        }
        $bounds = $fragment->bounds;
        $clip = match (strtolower(trim($style['mask-clip'] ?? 'border-box'))) {
            'padding-box' => $fragment->getPaddingBox(),
            'content-box' => $fragment->getContentBox(),
            default => $bounds,
        };
        $clip = new Rect($clip->x - $bounds->x, $clip->y - $bounds->y, $clip->width, $clip->height);
        $empty = $this->backgroundAxes(0.0, 0.0, $bounds->width, $bounds->height, 0.0, 0.0, [['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false]], ['no-repeat', 'no-repeat']);
        $image = $this->resources?->image($url);
        if (null === $image) {
            return new MaskGeometry(null, $clip, $empty);
        }
        $used = ['background-image' => $source, 'background-origin' => 'border-box', 'background-clip' => 'border-box'];
        foreach (['position', 'position-x', 'position-y', 'size', 'repeat', 'origin', 'clip'] as $property) {
            if (isset($style['mask-'.$property])) {
                $used['background-'.$property] = $style['mask-'.$property];
            }
        }
        if ('image/svg+xml' === $image->mimeType && \in_array(strtolower(trim($used['background-size'] ?? 'auto')), ['auto', 'auto auto'], true)
            && null !== $svg = SvgDocument::parse($image->data)
        ) {
            $width = trim($svg->getAttribute('width') ?? '');
            $height = trim($svg->getAttribute('height') ?? '');
            $natural = static fn (string $value): bool => '' !== $value && 'auto' !== strtolower($value) && !str_contains($value, '%');
            if (!$natural($width) && !$natural($height) && null !== $svg->getAttribute('viewBox')) {
                $used['background-size'] = 'contain';
            }
        }
        $layers = $this->backgrounds($used, $bounds, $font, $fragment, $image, 'mask');

        return new MaskGeometry($image, $clip, $layers[0]['pattern'] ?? $empty);
    }

    public function clip(Fragment $fragment, FontStyle $font): ?Rect
    {
        $clip = $fragment->clip ?? $this->legacyClip($fragment, $font);
        $value = $fragment->style['clip-path'] ?? 'none';
        if ('none' === $value || null === DeclarationExpander::resolvedValue('clip-path', 'clip-path', $value)) {
            return $clip;
        }
        $path = RectClipParser::parsePath($value, static fn (string $part, bool $negative): bool => true);
        if (!$path || !\in_array($path[2], ['border-box', 'padding-box', 'content-box'], true)) {
            return $clip;
        }
        $box = match ($path[2]) {
            'padding-box' => $fragment->getPaddingBox(),
            'content-box' => $fragment->getContentBox(),
            default => $fragment->bounds,
        };
        $edges = [0.0, $box->width, $box->height, 0.0];
        foreach ($path[1] as $index => $value) {
            if ('auto' === $value) {
                continue;
            }
            $vertical = 0 === $index || 2 === $index;
            $length = $this->units->length($value, $vertical ? $box->height : $box->width, $font, 'clip-path', $vertical, false);
            if (null === $length || !is_finite($length)) {
                return $clip;
            }
            $edges[$index] = 'inset' === $path[0] && (1 === $index || 2 === $index) ? ($vertical ? $box->height : $box->width) - $length : $length;
        }
        if ($edges[1] > $edges[3] && $edges[2] > $edges[0]) {
            return $clip;
        }

        return new Rect($box->x - $fragment->bounds->x + $edges[3], $box->y - $fragment->bounds->y + $edges[0], 0, 0);
    }

    public function overflowBounds(Fragment $fragment, ?PlacementReuse $placements, bool $localFixed = false): ?Rect
    {
        // The box of no width of a forced break stands for its line, which is not the scrollable overflow of its block; one that
        // is a flex or grid item is a box as wide as its area, which is. Nor is an empty text without a caret, of which Chrome
        // makes no box
        if (null !== $fragment->topLayer || !$localFixed && 'fixed' === ($fragment->style['position'] ?? 'static') || 'line-break' === ($fragment->style['display'] ?? null) && 0.0 === $fragment->bounds->width || '' === $fragment->text && null === $fragment->run) {
            return null;
        }
        if (null !== $placements && null !== $overflows = $placements->overflows[$fragment] ?? null) {
            if (\array_key_exists((int) $localFixed, $overflows)) {
                return $overflows[(int) $localFixed];
            }
            $overflows[(int) $localFixed] = $this->fragmentOverflow($fragment, $placements, $localFixed);
            $placements->overflows[$fragment] = $overflows;

            return $overflows[(int) $localFixed];
        }

        return $this->fragmentOverflow($fragment, $placements, $localFixed);
    }

    public static function transformedBounds(Rect $bounds, array $matrix): Rect
    {
        $points = [];
        foreach ([[$bounds->x, $bounds->y], [$bounds->x + $bounds->width, $bounds->y], [$bounds->x, $bounds->y + $bounds->height], [$bounds->x + $bounds->width, $bounds->y + $bounds->height]] as [$x, $y]) {
            $points[] = [$matrix[0] * $x + $matrix[2] * $y + $matrix[4], $matrix[1] * $x + $matrix[3] * $y + $matrix[5]];
        }
        $x = min(array_column($points, 0));
        $y = min(array_column($points, 1));

        return new Rect($x, $y, max(array_column($points, 0)) - $x, max(array_column($points, 1)) - $y);
    }

    public static function union(Rect $first, Rect $second): Rect
    {
        $x = min($first->x, $second->x);
        $y = min($first->y, $second->y);

        return new Rect($x, $y, max($first->x + $first->width, $second->x + $second->width) - $x, max($first->y + $first->height, $second->y + $second->height) - $y);
    }

    private function backgroundAxes(float $x, float $y, float $areaWidth, float $areaHeight, float $width, float $height, array $position, array $repeat): array
    {
        $axes = [
            'x' => BackgroundGeometry::axis($x, $areaWidth, $width, $position[0], $repeat[0]),
            'y' => BackgroundGeometry::axis($y, $areaHeight, $height, $position[1], $repeat[1]),
        ];
        foreach (['x' => $x, 'y' => $y] as $name => $start) {
            $offset = $axes[$name]['start'] - $start;
            $axes[$name]['start'] = $start + ($this->layoutMetrics?->constrainLength($offset, 'background-position', 'y' === $name) ?? $offset);
        }

        return $axes;
    }

    private function legacyClip(Fragment $fragment, FontStyle $font): ?Rect
    {
        if (!Box::isAbsolutelyPositioned($fragment->style)) {
            return null;
        }
        $sides = RectClipParser::parse($fragment->style['clip'] ?? 'auto', static fn (string $value): bool => null !== ($length = Length::evaluate($value, static fn (string $primitive): ?float => is_numeric($primitive) || PropertySyntax::matches('<length>', $primitive) ? (float) $primitive : null, null, 'length')) && is_finite($length));
        if (!$sides) {
            return null;
        }
        $edges = [0.0, $fragment->bounds->width, $fragment->bounds->height, 0.0];
        foreach ($sides as $index => $value) {
            $value = trim($value);
            if ('auto' === strtolower($value)) {
                continue;
            }
            $vertical = 0 === $index || 2 === $index;
            $length = $this->units->length($value, $vertical ? $fragment->bounds->height : $fragment->bounds->width, $font, 'clip', $vertical, false);
            if (null === $length) {
                return null;
            }
            $edges[$index] = $length;
        }

        return new Rect($edges[3], $edges[0], max(0.0, $edges[1] - $edges[3]), max(0.0, $edges[2] - $edges[0]));
    }

    private function fragmentOverflow(Fragment $fragment, ?PlacementReuse $placements, bool $localFixed): Rect
    {
        $bounds = $fragment->bounds;
        if (null !== $fragment->run && null !== $caret = CaretGeometry::bounds($fragment, $this->textMeasurer, $this->layoutMetrics)) {
            $bounds = self::union($bounds, $caret);
        }
        $clipX = \in_array(ComputedValues::overflowAxis($fragment->style, false), ['auto', 'scroll', 'hidden', 'clip'], true);
        $clipY = \in_array(ComputedValues::overflowAxis($fragment->style, true), ['auto', 'scroll', 'hidden', 'clip'], true);
        foreach ($clipX && $clipY ? [] : $fragment->children as $child) {
            if (null !== $childBounds = $this->overflowBounds($child, $placements, $localFixed || Containment::fixed($fragment->style))) {
                $childBounds = new Rect($clipX ? $fragment->bounds->x : $childBounds->x, $clipY ? $fragment->bounds->y : $childBounds->y, $clipX ? $fragment->bounds->width : $childBounds->width, $clipY ? $fragment->bounds->height : $childBounds->height);
                $bounds = self::union($bounds, $childBounds);
            }
        }
        if (null !== $matrix = $fragment->transform) {
            $bounds = self::union($bounds, self::transformedBounds($bounds, $matrix));
        }

        return $bounds;
    }
}
