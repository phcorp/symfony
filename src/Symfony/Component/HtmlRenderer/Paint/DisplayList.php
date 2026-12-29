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

use Symfony\Component\HtmlRenderer\Css\ColorSpace;

/**
 * The paint operations of a rendered document, in paint order, for a device to draw.
 *
 * Coordinates and lengths are in CSS pixels of the document. A push operation opens a group that the next pop
 * operation of the same kind closes: push-clip and pop-clip, push-transform and pop-transform, and so on. Any
 * operation may carry "forced-color-adjust" => "none", which keeps its colors when the device forces its own.
 *
 * A Color is resolved: "#rrggbb", "rgba(r, g, b, a)" with channels from 0 to 255 and alpha from 0 to 1, or
 * "color(srgb r g b / a)" for a color outside the sRGB gamut, whose channels go beyond 0 and 1; a name the renderer
 * cannot read, that of a host color of RenderingContext::$colors, is passed as is. An Rgba color holds the sRGB
 * channels, from 0 to 1 within the gamut, and the alpha. A device that draws in sRGB maps the channels of a color
 * with mapToSrgbGamut(). The readers of the payloads are public:
 * BackgroundGeometry for the patterns, GradientGeometry for the gradients, BackgroundCompositor for the background
 * groups and ImageMap for the regions of the image maps.
 *
 * @psalm-type Color = string
 * @psalm-type Rgba = array{list<float>, float}
 * @psalm-type Axis = array{start: float, size: float, step: float, count: int|float|null, period?: float}
 * @psalm-type Pattern = array{x: Axis, y: Axis}
 * @psalm-type Gradient = array{kind: 'linear'|'radial'|'conic', repeating: bool, from: float, center: array{float, float}, direction: array{float, float}, radii: array{float, float}, length: float, stops: list<array{Rgba, float}>, space: string, hue: string}
 * @psalm-type Radii = list<array{float, float}>
 * @psalm-type Shadow = array{x: float, y: float, blur: float, spread: float, color: Color, inset: bool, color-omitted?: true}
 * @psalm-type Region = array{shape: string, coords: list<float>, href?: string|null}
 * @psalm-type Text = array{
 *     type: 'text',
 *     x: float,
 *     y: float,
 *     width: float,
 *     height: float,
 *     text: string,
 *     color: Color,
 *     font-family: string,
 *     font-size: float,
 *     font-weight: int|float,
 *     font-style: string,
 *     text-decoration-line: string,
 *     text-decoration-style: string,
 *     text-decoration-color: Color,
 *     text-decoration-thickness: 'auto'|'from-font'|float,
 *     direction: 'ltr'|'rtl',
 *     vertical-align: string,
 *     baseline-shift: float,
 *     baseline: float,
 *     href?: string,
 *     pseudo-element?: 'marker',
 *     font-variant-caps?: string,
 *     font-variant-numeric?: string,
 *     font-variant-position?: string,
 *     letter-spacing?: float,
 *     word-spacing?: float,
 *     caret-positions?: list<float>,
 *     clips?: list<array<string, mixed>>,
 *     matrix?: list<float>,
 * }
 * @psalm-type Image = array{type: 'image'|'svg', x: float, y: float, width: float, height: float, data: string, mime-type: string, color: Color, image-rendering?: string, image-orientation?: string, href?: string, image-map?: list<Region>, image-map-bounds?: array{x: float, y: float, width: float, height: float}}
 * @psalm-type Layer = array{type: 'rectangle'|'gradient'|'background-image', x: float, y: float, width: float, height: float, color?: Color, gradient?: Gradient, pattern?: Pattern, data?: string, mime-type?: string, blend-mode?: string, radii?: Radii, text-mask?: list<Text>, clip-x?: bool, clip-y?: bool, image-rendering?: string, image-orientation?: string}
 * @psalm-type Operation = Text|Image|Layer
 *     |array{type: 'background-group', x: float, y: float, width: float, height: float, layers: list<Layer|array{type: 'push-clip'|'pop-clip'}>}
 *     |array{
 *         type: 'border',
 *         x: float,
 *         y: float,
 *         width: float,
 *         height: float,
 *         color: Color,
 *         thickness: float,
 *         style: string,
 *         sides?: array<'top'|'right'|'bottom'|'left', array{thickness: float, color: Color, style: string, width-keyword?: string}>,
 *         width-keyword?: string,
 *         anchor?: 'right',
 *         radii?: Radii,
 *         source?: array{type: 'gradient', gradient: Gradient}|array{type: 'image'|'svg', data: string, mime-type: string, color: Color},
 *         source-bounds?: array{x: float, y: float, width: float, height: float},
 *     }
 *     |array{type: 'line', x1: float, y1: float, x2: float, y2: float, width: float, style: string, color: Rgba, start: list<bool>, end: list<bool>}
 *     |array{type: 'box-shadow', x: float, y: float, width: float, height: float, radii: Radii, border-widths: list<float>, inset: bool, layers: list<Shadow>}
 *     |array{type: 'text-shadow', x: float, y: float, width: float, height: float, source: Text, layers: list<Shadow>}
 *     |array{type: 'caret', x: float, y: float, width: float, height: float, color: Color, shape?: string, blink?: bool}
 *     |array{type: 'scrollbar', axis: 'x'|'y', track: array{x: float, y: float, width: float, height: float}, thumb: array{x: float, y: float, width: float, height: float}, thin: bool, thumb-color: Rgba|null, track-color: Rgba|null}
 *     |array{type: 'image-map', x: float, y: float, width: float, height: float, regions: list<Region>, href?: string}
 *     |array{type: 'push-clip', x: float, y: float, width: float, height: float, radii?: Radii, clip-x?: bool, clip-y?: bool, clip-left?: bool, clip-right?: bool}
 *     |array{type: 'push-transform', matrix: list<float>}
 *     |array{type: 'push-opacity', opacity: float}
 *     |array{type: 'push-mask', x: float, y: float, width: float, height: float, source: array{data: string, mime-type: string}|null, pattern: Pattern, clip: array{x: float, y: float, width: float, height: float}, mode: 'alpha'}
 *     |array{type: 'push-filter', x: float, y: float, width: float, height: float, functions: list<array{'grayscale'|'sepia'|'saturate'|'hue-rotate'|'brightness'|'contrast'|'invert'|'opacity', float}>}
 *     |array{type: 'push-drop-shadow', x: float, y: float, blur: float, color: Color}
 *     |array{type: 'pop-clip'|'pop-transform'|'pop-opacity'|'pop-mask'|'pop-filter'|'pop-drop-shadow'}
 *
 * @implements \IteratorAggregate<int, array<string, mixed>>
 *
 * @experimental
 */
final class DisplayList implements \IteratorAggregate, \Countable
{
    /**
     * @param list<array<string, mixed>> $operations
     */
    public function __construct(private readonly array $operations = [])
    {
    }

    /**
     * Maps the sRGB channels of a color of the operations into the sRGB gamut, as CSS Color 4 maps colors for a
     * display: a color within the gamut is unchanged.
     *
     * @param list<float> $channels
     *
     * @return array{float, float, float}
     */
    public static function mapToSrgbGamut(array $channels): array
    {
        return ColorSpace::mapToSrgbGamut($channels);
    }

    /**
     * @return list<array<string, mixed>> Operations of the shapes of the Operation type
     */
    public function getOperations(): array
    {
        return $this->operations;
    }

    public function getIterator(): \Traversable
    {
        yield from $this->operations;
    }

    public function count(): int
    {
        return \count($this->operations);
    }
}
