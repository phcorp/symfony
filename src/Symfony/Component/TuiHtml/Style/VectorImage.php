<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Style;

use Symfony\Component\HtmlRenderer\Vector\Geometry;
use Symfony\Component\HtmlRenderer\Vector\SvgDocument;
use Symfony\Component\HtmlRenderer\Vector\SvgStyle;
use Symfony\Component\TuiHtml\Internal\VectorClips;
use Symfony\Component\TuiHtml\Internal\VectorFilter;
use Symfony\Component\TuiHtml\Internal\VectorHostInterface;
use Symfony\Component\TuiHtml\Internal\VectorMarkers;
use Symfony\Component\TuiHtml\Internal\VectorMasks;
use Symfony\Component\TuiHtml\Internal\VectorPaint;
use Symfony\Component\TuiHtml\Internal\VectorPattern;
use Symfony\Component\TuiHtml\Internal\VectorRaster;
use Symfony\Component\TuiHtml\Internal\VectorShapes;

/**
 * The shapes of an inline <svg>, drawn into an image of any size.
 *
 * The basic shapes (rect, circle, ellipse, line, polyline, polygon) and paths (every command, arcs and curves
 * flattened into lines) are drawn, in groups, nested <svg> elements and the copies of <use>, with their transforms, in their fill and
 * stroke colors, the linear and radial gradients of their fills, opacities and fill rule, the dashes, caps and joins of strokes, markers, the paint order, clip paths, patterns, masks and filters; currentColor is the color
 * of the element; text in the bitmap font of GD, scaled to its size.
 *
 * @internal
 */
final class VectorImage implements VectorHostInterface
{
    /** The pixels drawn per pixel of the image, then averaged, for smooth edges */
    private const SUPERSAMPLE = 2;
    /** The largest side drawn, in pixels before supersampling: a cell shows two of them */
    private const MAX_SIDE = 320;
    /** The most shapes and points kept, like a cap on the work of a page */
    private const MAX_SHAPES = 2000;
    private const MAX_POINTS = 20000;
    /** The tags whose content is not drawn */
    private const SKIPPED = ['defs', 'title', 'desc', 'metadata', 'style', 'script', 'symbol', 'clippath', 'mask', 'marker', 'pattern', 'lineargradient', 'radialgradient', 'filter', 'foreignobject', 'switch', 'image'];
    /** The most elements walked, the copies of <use> counted, which could otherwise multiply each other */
    private const MAX_WALKS = 20000;
    /** The most patterns read for an image */
    private const MAX_PATTERNS = 64;
    private const IDENTITY = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
    /** The initial values of the properties of the shapes, inherited from the elements around them */
    private const INITIAL = SvgStyle::INITIAL;

    /**
     * @var list<array{
     *     subpaths: list<array{points: list<array{float, float}>, closed: bool}>,
     *     fill: array{int, int, int, float}|array{'gradient', 'linear'|'radial', list<array{float, int, int, int, float}>, list<float>}|array{'pattern', self|null, array{float, float, float, float}, array{float, float, float, float, float, float}, array{int, int, int, float}|'current'|null}|'current'|null,
     *     fillOpacity: float,
     *     stroke: array{int, int, int, float}|array{'pattern', self|null, array{float, float, float, float}, array{float, float, float, float, float, float}, array{int, int, int, float}|'current'|null}|'current'|null,
     *     strokeOpacity: float,
     *     strokeWidth: float,
     *     dashes: list<float>|null,
     *     dashOffset: float,
     *     cap: 'butt'|'round'|'square',
     *     join: 'miter'|'round'|'bevel',
     *     miterLimit: float,
     *     evenOdd: bool,
     *     clips: list<int>,
     *     masks: list<int>,
     *     filters: list<int>,
     * }|array{
     *     text: string,
     *     label: string,
     *     middle: bool,
     *     at: array{float, float},
     *     size: float,
     *     anchor: string,
     *     fill: array{int, int, int, float}|array{'gradient', 'linear'|'radial', list<array{float, int, int, int, float}>, list<float>}|array{'pattern', self|null, array{float, float, float, float}, array{float, float, float, float, float, float}, array{int, int, int, float}|'current'|null}|'current'|null,
     *     fillOpacity: float,
     *     clips: list<int>,
     *     masks: list<int>,
     *     filters: list<int>,
     * }>
     */
    private array $shapes = [];
    private int $points = 0;
    /** @var array<string, \Dom\Element> The elements of the <svg> by id, the first of each, which <use> names */
    private array $ids = [];
    private int $walks = 0;
    /** @var list<\Dom\Element> The <use> elements being drawn, so that one drawing itself is not drawn again */
    private array $using = [];
    /** Whether the content of a <marker> is being added: its own shapes take no markers */
    private bool $marking = false;
    /** @var list<int> The filters of the elements being walked, each an index of: a shape is filtered by each, the innermost first */
    private array $filters = [];
    /** @var list<array{list<array<string, mixed>>, list<array{float, float}>|null}> The primitives of each filter, and the corners of its region in the user space of the image, null for all of it */
    private array $filterDefs = [];
    /** @var list<int> The masks of the elements being walked, each an index of: a shape is faded by all of them */
    private array $masks = [];
    private VectorMasks $maskImages;
    /** @var list<\Dom\Element> The <mask> elements whose content is being read */
    private array $maskElements = [];
    /** @var list<int> The clips of the elements being walked, each an index of: a shape is drawn inside all of them */
    private array $clips = [];
    private VectorClips $clipPaths;
    /** @var list<\Dom\Element> The <pattern> elements whose content is being read, around this image */
    private array $patterns = [];
    /** How many patterns were read, those of the patterns in them too */
    private int $patternCount = 0;
    /** @var array<string, self|null> The content of each pattern read, by its tile and the patterns around it: the shapes that share a pattern share its image, and so its tiles */
    private array $patternImages = [];
    /** @var \SplObjectStorage<\Dom\Element, array<string, string>> The properties the content of each <marker> inherits */
    private \SplObjectStorage $markerProperties;
    /** @var (\Closure(\Dom\Element, list<string>): array<string, string>)|null The cascade of the page, see fromElement() */
    private ?\Closure $cascade = null;

    /**
     * Reads the shapes of an <svg> element; null when it draws nothing.
     *
     * The cascade of the page gives the values of the properties asked for of an element, its presentation attributes
     * and its style attribute included; without a callback, those attributes are used directly.
     *
     * @param (\Closure(\Dom\Element, list<string>): array<string, string>)|null $cascade
     */
    public static function fromElement(\Dom\Element $svg, ?\Closure $cascade = null): ?self
    {
        if (null === $viewport = SvgDocument::viewport($svg)) {
            return null;
        }
        [$box, $width, $height] = $viewport;
        [$fit, $align] = VectorShapes::aspectRatio($svg->getAttribute('preserveAspectRatio') ?? '');
        $image = new self($box ?? [0.0, 0.0, $width, $height], $width, $height, $fit, $align);
        $image->cascade = $cascade;
        $image->markerProperties = new \SplObjectStorage();
        foreach ($svg->getElementsByTagName('*') as $element) {
            if (null !== ($id = $element->getAttribute('id')) && !isset($image->ids[$id])) {
                $image->ids[$id] = $element;
            }
        }
        $image->walk($svg, self::IDENTITY, self::INITIAL, true);
        $image->ids = [];
        $image->clipPaths->forget();
        $image->patternImages = [];
        $image->cascade = null;
        $image->markerProperties = new \SplObjectStorage();

        return $image->shapes ? $image : null;
    }

    /**
     * Reads the shapes of an SVG document, like the source of an <img> or a url() of a background; null when it is not
     * one, or draws nothing.
     */
    public static function fromString(string $data): ?self
    {
        return null !== ($root = SvgDocument::parse($data)) ? self::fromElement($root) : null;
    }

    /**
     * Draws the shapes into a PNG image of that size in pixels, currentColor being that color.
     *
     * @param array{int, int, int} $currentColor
     * @param list<int>            $skip         The texts not drawn, by their index, see labels()
     * @param float                $minStroke    The least width of a line, in pixels of the image: one that would fade out
     *                                           where its pixels are shown as cells, like the lines of a diagram
     * @param int|null             $work         Set to the work the drawing charged against its cap, for tests
     */
    public function toPng(int $width, int $height, array $currentColor, array $skip = [], float $minStroke = 0.0, ?int &$work = null): ?string
    {
        if (!\function_exists('imagecreatetruecolor') || $width <= 0 || $height <= 0) {
            return null;
        }
        $scale = min(1.0, self::MAX_SIDE / max($width, $height));
        $width = max(1, (int) round($width * $scale));
        $height = max(1, (int) round($height * $scale));
        $work = 0;
        if (null === $canvas = $this->canvas($width * self::SUPERSAMPLE, $height * self::SUPERSAMPLE, $currentColor, $work, array_flip($skip), $minStroke * $scale * self::SUPERSAMPLE)) {
            return null;
        }
        // Averaged down, which smooths the edges
        if (false === $image = imagecreatetruecolor($width, $height)) {
            return null;
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagecopyresampled($image, $canvas, 0, 0, 0, 0, $width, $height, $width * self::SUPERSAMPLE, $height * self::SUPERSAMPLE);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean() ?: null;
    }

    /**
     * The texts that can be drawn as characters over the image instead of in its pixels, like the labels of a diagram:
     * those neither clipped, masked nor filtered, of a paint seen enough. Each with its index, see toPng(), the middle
     * of its first line and its size as fractions of the width and the height of the image, its anchor, and its color,
     * null for currentColor.
     *
     * @return list<array{index: int, text: string, x: float, y: float, size: float, anchor: string, color: array{int, int, int}|null}>
     */
    public function labels(): array
    {
        [$x, $y, $boxWidth, $boxHeight] = $this->viewBox;
        // The view box into the image, like canvas()
        $sx = $this->width / $boxWidth;
        $sy = $this->height / $boxHeight;
        if ('none' !== $this->fit) {
            $sx = $sy = 'slice' === $this->fit ? max($sx, $sy) : min($sx, $sy);
        }
        $tx = ($this->width - $boxWidth * $sx) * $this->align[0] - $x * $sx;
        $ty = ($this->height - $boxHeight * $sy) * $this->align[1] - $y * $sy;
        $labels = [];
        // The boxes of the shapes, found once
        $bounds = [];
        foreach ($this->shapes as $index => $shape) {
            if (!isset($shape['text']) || $shape['clips'] || $shape['masks'] || $shape['filters']) {
                continue;
            }
            $paint = $shape['fill'];
            if (\is_array($paint) && 'gradient' === $paint[0]) {
                $paint = VectorPaint::averageColor($paint);
            } elseif (\is_array($paint) && 'pattern' === $paint[0]) {
                $paint = \is_array($paint[4]) ? $paint[4] : null;
            }
            if (null === $paint || 'current' !== $paint && $paint[3] * $shape['fillOpacity'] < 0.5 || 'current' === $paint && $shape['fillOpacity'] < 0.5) {
                continue;
            }
            // Not one a later shape fills over, like a face hiding it: drawn as characters, it would be over that shape
            $width = mb_strwidth($shape['label']) * 0.6 * $shape['size'];
            $left = $shape['at'][0] - match ($shape['anchor']) {
                'middle' => $width / 2,
                'end' => $width,
                default => 0.0,
            };
            $top = $shape['at'][1] - $shape['size'] * ($shape['middle'] ? 0.5 : 0.8);
            foreach (\array_slice($this->shapes, $index + 1, null, true) as $later => $over) {
                if (isset($over['text']) || null === $over['fill']) {
                    continue;
                }
                $box = $bounds[$later] ??= VectorShapes::bounds($over['subpaths']) ?? [0.0, 0.0, 0.0, 0.0];
                if ($box[0] < $left + $width && $box[2] > $left && $box[1] < $top + $shape['size'] && $box[3] > $top) {
                    continue 2;
                }
            }
            $size = $shape['size'] * sqrt(abs($sx * $sy));
            $labels[] = [
                'index' => $index,
                'text' => $shape['label'],
                'x' => ($shape['at'][0] * $sx + $tx) / $this->width,
                // The middle of the text: above its baseline by about a third of its size
                'y' => ($shape['at'][1] * $sy + $ty - ($shape['middle'] ? 0.0 : 0.35 * $size)) / $this->height,
                'size' => $size / $this->height,
                'anchor' => $shape['anchor'],
                'color' => 'current' === $paint ? null : [$paint[0], $paint[1], $paint[2]],
            ];
        }

        return $labels;
    }

    public function referenced(\Dom\Element $element): ?\Dom\Element
    {
        $href = trim($element->getAttribute('href') ?? $element->getAttributeNS('http://www.w3.org/1999/xlink', 'href') ?? '');

        return str_starts_with($href, '#') ? $this->ids[substr($href, 1)] ?? null : null;
    }

    /**
     * The presentation attributes of an element, then the rules of the page that match it, then the declarations of
     * its style attribute, which win.
     *
     * @return array<string, string>
     */
    public function properties(\Dom\Element $element): array
    {
        return SvgStyle::properties($element, $this->cascade);
    }

    /**
     * The outline of a basic shape or a path, in its user space; null for an element that is not one.
     *
     * @param list<list<int>>|null $vertices Set to the points of each subpath that end a command of a path, null when every point does
     *
     * @return list<array{points: list<array{float, float}>, closed: bool}>|null
     */
    public function geometry(\Dom\Element $element, string $tag, ?array &$vertices = null): ?array
    {
        $vertices = null;
        [, , $boxWidth, $boxHeight] = $this->viewBox;
        $diagonal = sqrt(($boxWidth ** 2 + $boxHeight ** 2) / 2);
        $css = $this->geometryDeclared($element, $tag);
        $value = static fn (string $name): ?string => $css[$name] ?? $element->getAttribute($name);
        $attribute = static fn (string $name, float $reference): float => SvgDocument::length($value($name), $reference);

        return match ($tag) {
            'rect' => VectorShapes::rect($attribute('x', $boxWidth), $attribute('y', $boxHeight), $attribute('width', $boxWidth), $attribute('height', $boxHeight), $value('rx'), $value('ry'), $boxWidth, $boxHeight),
            'circle' => VectorShapes::ellipse($attribute('cx', $boxWidth), $attribute('cy', $boxHeight), $attribute('r', $diagonal), $attribute('r', $diagonal)),
            'ellipse' => VectorShapes::ellipse($attribute('cx', $boxWidth), $attribute('cy', $boxHeight), $attribute('rx', $boxWidth), $attribute('ry', $boxHeight)),
            'line' => [['points' => [[$attribute('x1', $boxWidth), $attribute('y1', $boxHeight)], [$attribute('x2', $boxWidth), $attribute('y2', $boxHeight)]], 'closed' => false]],
            'polyline', 'polygon' => VectorShapes::polyline($element->getAttribute('points') ?? '', 'polygon' === $tag, self::MAX_POINTS - $this->points),
            'path' => Geometry::path($value('d') ?? '', self::MAX_POINTS - $this->points, $vertices),
            default => null,
        };
    }

    public function step(): bool
    {
        return ++$this->walks <= self::MAX_WALKS && $this->points < self::MAX_POINTS;
    }

    public function spend(int $points): void
    {
        $this->points += $points;
    }

    /**
     * @param array{float, float, float, float} $viewBox The area of the user space drawn: x, y, width and height
     * @param float                             $width   The width in CSS pixels
     * @param float                             $height  The height in CSS pixels
     * @param 'meet'|'slice'|'none'             $fit     How the view box fits the size, like preserveAspectRatio
     * @param array{float, float}               $align   Where it is placed in the room left, from 0 to 1 on each axis
     */
    private function __construct(public readonly array $viewBox, public readonly float $width, public readonly float $height, private readonly string $fit = 'meet', private readonly array $align = [0.5, 0.5])
    {
        $this->clipPaths = new VectorClips();
        $this->maskImages = new VectorMasks();
    }

    /**
     * Draws the shapes on a canvas of that size in pixels, the view box fit into it.
     *
     * @param array{int, int, int} $currentColor
     * @param array<int, int>      $skip         The texts not drawn, by their index as keys
     * @param float                $minStroke    The least width of a line, in pixels of the canvas
     */
    private function canvas(int $canvasWidth, int $canvasHeight, array $currentColor, int &$work, array $skip = [], float $minStroke = 0.0): ?\GdImage
    {
        if (false === $canvas = imagecreatetruecolor($canvasWidth, $canvasHeight)) {
            return null;
        }
        imagealphablending($canvas, false);
        imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        imagealphablending($canvas, true);
        // The view box into the canvas, like preserveAspectRatio
        [$x, $y, $boxWidth, $boxHeight] = $this->viewBox;
        $sx = $canvasWidth / $boxWidth;
        $sy = $canvasHeight / $boxHeight;
        if ('none' !== $this->fit) {
            $sx = $sy = 'slice' === $this->fit ? max($sx, $sy) : min($sx, $sy);
        }
        $tx = ($canvasWidth - $boxWidth * $sx) * $this->align[0] - $x * $sx;
        $ty = ($canvasHeight - $boxHeight * $sy) * $this->align[1] - $y * $sy;
        // Kept near the canvas: GD takes integers, and what is far past an edge is not drawn
        $map = static fn (array $point): array => [max(-4.0 * $canvasWidth, min(5.0 * $canvasWidth, $point[0] * $sx + $tx)), max(-4.0 * $canvasHeight, min(5.0 * $canvasHeight, $point[1] * $sy + $ty))];
        $strokeScale = sqrt(abs($sx * $sy));
        // Clipped shapes are drawn on a layer, then copied where all their clips are
        $layer = null;
        // The tiles of the patterns, kept while the canvas is drawn: GD fills with them without holding them
        $tiles = [];
        $tilePixels = 0;
        // The runs of each clip, and the canvas of each mask, made once
        $spans = [];
        $faders = [];
        $draw = static fn (self $content, int $width, int $height, int &$work): ?\GdImage => $content->canvas($width, $height, $currentColor, $work);
        foreach ($this->shapes as $index => $shape) {
            if (isset($skip[$index])) {
                continue;
            }
            // A shape without paint draws nothing, unless a filter paints its region
            if (!isset($shape['text']) && null === $shape['fill'] && null === $shape['stroke'] && !$shape['filters']) {
                continue;
            }
            // Counted with its points before they are mapped, however it is painted: the content of a pattern is drawn again for each of its tiles
            $work += 1 + (isset($shape['text']) ? 0 : array_sum(\array_map(static fn (array $subpath): int => \count($subpath['points']), $shape['subpaths'])));
            if ($work > VectorRaster::MAX_WORK) {
                break;
            }
            $target = $canvas;
            if ($shape['clips'] || $shape['masks'] || $shape['filters']) {
                if (null === $layer ??= VectorRaster::transparent($canvasWidth, $canvasHeight)) {
                    break;
                }
                $target = $layer;
            }
            $drawn = true;
            if (isset($shape['text'])) {
                $fill = $shape['fill'];
                if (\is_array($fill) && 'gradient' === $fill[0]) {
                    $color = VectorPaint::allocate($canvas, VectorPaint::averageColor($fill), $shape['fillOpacity'], $currentColor);
                } elseif (\is_array($fill) && 'pattern' === $fill[0]) {
                    $color = VectorPaint::allocate($canvas, $fill[4], $shape['fillOpacity'], $currentColor);
                } else {
                    $color = VectorPaint::allocate($canvas, $fill, $shape['fillOpacity'], $currentColor);
                }
                $drawn = null === $color || VectorRaster::drawText($target, $shape['text'], $map($shape['at']), $shape['size'] * $strokeScale, $shape['anchor'], $color, $work, $shape['middle']);
            } else {
                $subpaths = \array_map(static fn (array $subpath) => ['points' => \array_map($map, $subpath['points']), 'closed' => $subpath['closed']], $shape['subpaths']);
                $fill = $shape['fill'];
                $color = match (true) {
                    \is_array($fill) && 'gradient' === $fill[0] => VectorPaint::gradientColors($target, $fill, $shape['fillOpacity'], $sx, $sy, $tx, $ty),
                    \is_array($fill) && 'pattern' === $fill[0] => VectorPattern::tile($target, $fill, $shape['fillOpacity'], [$sx, $sy, $tx, $ty], $currentColor, $work, $tiles, $tilePixels, self::MAX_SIDE * self::SUPERSAMPLE, $draw),
                    default => VectorPaint::allocate($target, $fill, $shape['fillOpacity'], $currentColor),
                };
                if (null !== $color) {
                    $drawn = VectorRaster::fill($target, $subpaths, $shape['evenOdd'], $color, $canvasHeight, $work);
                }
                $stroke = \is_array($shape['stroke']) && 'pattern' === $shape['stroke'][0] ? VectorPattern::tile($target, $shape['stroke'], $shape['strokeOpacity'], [$sx, $sy, $tx, $ty], $currentColor, $work, $tiles, $tilePixels, self::MAX_SIDE * self::SUPERSAMPLE, $draw) : VectorPaint::allocate($target, $shape['stroke'], $shape['strokeOpacity'], $currentColor);
                if ($drawn && null !== ($color = $stroke) && $shape['strokeWidth'] > 0) {
                    if (null !== $shape['dashes']) {
                        $subpaths = VectorRaster::dash($subpaths, \array_map(static fn (float $dash) => $dash * $strokeScale, $shape['dashes']), $shape['dashOffset'] * $strokeScale);
                    }
                    // No wider than the canvas: what is past it is not drawn anyway
                    $drawn = VectorRaster::stroke($target, $subpaths, min(max(1.0, $minStroke, $shape['strokeWidth'] * $strokeScale), 2.0 * max($canvasWidth, $canvasHeight)), $color, $canvasWidth, $canvasHeight, $work, $shape['cap'], $shape['join'], $shape['miterLimit']);
                }
            }
            if ($drawn && null !== $layer && ($shape['clips'] || $shape['masks'] || $shape['filters'])) {
                foreach ($shape['clips'] as $clip) {
                    $spans[$clip] ??= $this->clipPaths->spans($clip, $map, $canvasHeight, $work);
                }
                // The box of what the shape drew: its points, as far as its stroke goes, or the canvas for text
                $box = [0, 0, $canvasWidth - 1, $canvasHeight - 1];
                if (!isset($shape['text']) && null !== $bounds = VectorShapes::bounds(\array_map(static fn (array $subpath) => ['points' => \array_map($map, $subpath['points']), 'closed' => false], $shape['subpaths']))) {
                    $reach = (int) min(2.0 * max($canvasWidth, $canvasHeight), ceil(max(1.0, $shape['strokeWidth'] * $strokeScale) * max(1.0, $shape['miterLimit']) / 2) + 2);
                    $box = [max(0, (int) floor($bounds[0]) - $reach), max(0, (int) floor($bounds[1]) - $reach), min($canvasWidth - 1, (int) ceil($bounds[2]) + $reach), min($canvasHeight - 1, (int) ceil($bounds[3]) + $reach)];
                }
                // Filtered, the innermost filter first, each over its region, which the box grows to
                foreach (array_reverse($shape['filters']) as $filter) {
                    if (!$drawn = VectorFilter::apply($layer, $this->filterDefs[$filter], $map, $box, [$sx, $sy], $canvasWidth, $canvasHeight, $work)) {
                        break;
                    }
                }
                // Faded by its masks, then copied where its clips are
                $drawn = $drawn && $this->maskImages->fade($layer, $shape['masks'], $faders, $box, $canvasWidth, $canvasHeight, $work, $draw);
                $drawn = $drawn && VectorRaster::composite($canvas, $layer, \array_map(static fn (int $clip) => $spans[$clip], $shape['clips']), $box, $work);
            }
            if (!$drawn || $work > VectorRaster::MAX_WORK) {
                break;
            }
        }

        return $canvas;
    }

    /**
     * @param array{float, float, float, float, float, float} $matrix     The transform of the user space of the parent: a, b, c, d, e, f
     * @param array<string, string>                           $properties The properties inherited
     */
    private function walk(\Dom\Element $element, array $matrix, array $properties, bool $root = false): void
    {
        if (++$this->walks > self::MAX_WALKS || \count($this->shapes) >= self::MAX_SHAPES || $this->points >= self::MAX_POINTS) {
            return;
        }
        $tag = strtolower($element->localName);
        if (!$root && \in_array($tag, self::SKIPPED, true)) {
            return;
        }
        $own = $this->properties($element);
        if ('none' === strtolower($own['display'] ?? '')) {
            return;
        }
        // opacity is not inherited: a group's fades what is in it, like the opacity of its layer
        $properties = SvgStyle::inherit($own, $properties);
        $matrix = Geometry::multiply($matrix, Geometry::transform($element->getAttribute('transform') ?? ''));
        if ('svg' === $tag && !$root) {
            $matrix = Geometry::multiply($matrix, [1.0, 0.0, 0.0, 1.0, SvgDocument::length($element->getAttribute('x'), $this->viewBox[2]), SvgDocument::length($element->getAttribute('y'), $this->viewBox[3])]);
        }
        $clip = isset($own['clip-path']) && null !== ($path = $this->target($own['clip-path'], 'clippath')) ? $this->clipPaths->clip($this, $path, $element, $tag, $matrix, $this->viewBox) : null;
        if (null !== $clip) {
            $this->clips[] = $clip;
        }
        // A mask: its content fades what the element draws, inside its region, a clip
        $mask = isset($own['mask']) ? $this->mask($own['mask'], $element, $tag, $matrix) : null;
        if (null !== $mask) {
            $this->masks[] = $mask[0];
            $this->clips[] = $mask[1];
        }
        $filter = isset($own['filter']) ? $this->filter($own['filter'], $element, $tag, $matrix) : null;
        if (null !== $filter) {
            $this->filters[] = $filter;
        }
        $this->draws($element, $tag, $matrix, $properties);
        if (null !== $filter) {
            array_pop($this->filters);
        }
        if (null !== $mask) {
            array_pop($this->masks);
            array_pop($this->clips);
        }
        if (null !== $clip) {
            array_pop($this->clips);
        }
    }

    /**
     * Adds what an element draws: its shape, its text, the copy of a <use>, or what its children draw.
     *
     * @param array{float, float, float, float, float, float} $matrix
     * @param array<string, string>                           $properties
     */
    private function draws(\Dom\Element $element, string $tag, array $matrix, array $properties): void
    {
        // A copy of the element it names, like #star, moved by its x and y; a <symbol> drawn like a group
        if ('use' === $tag) {
            $target = $this->referenced($element);
            if (null !== $target && \count($this->using) < 8 && !\in_array($element, $this->using, true) && !$target->contains($element)) {
                $this->using[] = $element;
                $moved = Geometry::multiply($matrix, [1.0, 0.0, 0.0, 1.0, SvgDocument::length($element->getAttribute('x'), $this->viewBox[2]), SvgDocument::length($element->getAttribute('y'), $this->viewBox[3])]);
                if ('symbol' === strtolower($target->localName)) {
                    for ($child = $target->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
                        $this->walk($child, $moved, $properties);
                    }
                } else {
                    $this->walk($target, $moved, $properties);
                }
                array_pop($this->using);
            }

            return;
        }
        // Its text, in the bitmap font of GD scaled to its size, at its baseline
        if ('text' === $tag) {
            if ('hidden' !== strtolower($properties['visibility'] ?? '') && '' !== $content = trim((string) preg_replace('/\s+/', ' ', $element->textContent ?? ''))) {
                $this->addText($element, $content, $matrix, $properties);
            }

            return;
        }
        if (null !== $subpaths = $this->geometry($element, $tag, $vertices)) {
            if ('hidden' !== strtolower($properties['visibility'] ?? '') && 'collapse' !== strtolower($properties['visibility'] ?? '')) {
                $this->draw($subpaths, $vertices, \in_array($tag, ['line', 'polyline', 'polygon', 'path'], true), $matrix, $properties);
            }

            return;
        }
        for ($child = $element->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
            if (\count($this->shapes) >= self::MAX_SHAPES || $this->points >= self::MAX_POINTS) {
                return;
            }
            $this->walk($child, $matrix, $properties);
        }
    }

    /**
     * The geometry of a shape its style sheets and its style attribute set, over its attributes, like rect { rx: 2px }
     * or d: path("M0 0 L5 5"): the commands of a path, and only lengths, those that are not (auto, calc()...) leaving
     * the attribute.
     *
     * @return array<string, string>
     */
    private function geometryDeclared(\Dom\Element $element, string $tag): array
    {
        return SvgStyle::geometryDeclared($element, $tag, $this->cascade);
    }

    /**
     * The pattern a paint names, url() of a <pattern>: its content as an image of its tile, the tile in the user space
     * of the shape (x, y, width and height, of the box of the shape by default), the transform of that space with the
     * patternTransform, and the fallback color after the url(); null for another paint.
     *
     * @param list<array{points: list<array{float, float}>, closed: bool}> $subpaths
     * @param array{float, float, float, float, float, float}              $matrix
     * @param array{int, int, int, float}|'current'|null                   $color    The color, for currentColor
     *
     * @return array{'pattern', self|null, array{float, float, float, float}, array{float, float, float, float, float, float}, array{int, int, int, float}|'current'|null}|null
     */
    private function pattern(string $value, array $subpaths, array $matrix, array|string|null $color): ?array
    {
        if (null === ($element = $this->painted($value)) || 'pattern' !== strtolower($element->localName)) {
            return null;
        }
        $fallback = VectorPaint::paint($value, $color);
        if (\count($this->patterns) >= 4 || \in_array($element, $this->patterns, true)) {
            return ['pattern', null, [0.0, 0.0, 0.0, 0.0], self::IDENTITY, $fallback];
        }
        [$content, $tile, $viewBox, $fit, $align, $transform] = VectorPattern::layout($element, $this, $subpaths, $this->viewBox);
        if (null === $viewBox) {
            return ['pattern', null, $tile, self::IDENTITY, null];
        }
        $patterns = [...$this->patterns, $element];
        $key = implode(',', [...\array_map(spl_object_id(...), [...$patterns, $content]), ...$viewBox, $tile[2], $tile[3], $fit, ...$align]);
        if (!\array_key_exists($key, $this->patternImages)) {
            if (++$this->patternCount > self::MAX_PATTERNS) {
                return ['pattern', null, [0.0, 0.0, 0.0, 0.0], self::IDENTITY, $fallback];
            }
            $image = new self($viewBox, $tile[2], $tile[3], $fit, $align);
            $image->patterns = $patterns;
            $this->nest($image, $content, self::IDENTITY);
            $this->patternImages[$key] = $image->shapes ? $image : null;
        }
        $image = $this->patternImages[$key];

        return ['pattern', $image, $tile, Geometry::multiply($matrix, Geometry::transform($transform)), null !== $image ? $fallback : null];
    }

    /**
     * The properties the content of a <marker> or a <pattern> inherits: those of what holds it, not of the shape.
     *
     * @return array<string, string>
     */
    private function inheritedProperties(\Dom\Element $element): array
    {
        if (!isset($this->markerProperties[$element])) {
            $inherited = self::INITIAL;
            $chain = [];
            for ($ancestor = $element; null !== $ancestor; $ancestor = $ancestor->parentElement) {
                $chain[] = $ancestor;
            }
            foreach (array_reverse($chain) as $ancestor) {
                $inherited = SvgStyle::inheritedPaint($this->properties($ancestor), $inherited);
            }
            $this->markerProperties[$element] = $inherited;
        }

        return $this->markerProperties[$element];
    }

    /**
     * The filter a filter property names: url() of a <filter> and its primitives, or CSS filter functions, like
     * grayscale(1) drop-shadow(1px 1px 2px black); its region, of the box of the shape by default, -10% and 120%.
     *
     * @param array{float, float, float, float, float, float} $matrix
     */
    private function filter(string $value, \Dom\Element $element, string $tag, array $matrix): ?int
    {
        $value = trim($value);
        if ('' === $value || 'none' === strtolower($value) || \count($this->filterDefs) >= VectorClips::MAX_CLIPS) {
            return null;
        }
        // Lengths in the user space of the shape, scaled like its stroke
        $scale = sqrt(abs($matrix[0] * $matrix[3] - $matrix[1] * $matrix[2]));
        $box = null !== ($subpaths = $this->geometry($element, $tag)) ? VectorShapes::bounds($subpaths) : null;
        $url = (bool) preg_match('/^url\(\s*([\'"]?)#([^\'")\s]+)\1\s*\)$/i', $value, $m);
        if ($url) {
            if (null === ($filter = $this->ids[$m[2]] ?? null) || 'filter' !== strtolower($filter->localName) || null === $primitives = VectorFilter::primitives($filter, $scale, $this->cascade)) {
                return null;
            }
            $byBox = 'userspaceonuse' !== strtolower(trim($filter->getAttribute('filterUnits') ?? ''));
            $region = !$byBox || null !== $box ? VectorShapes::region(static fn (string $name): ?string => $filter->getAttribute($name), $byBox ? $box : null, $this->viewBox, '-10%', '120%') : null;
        } else {
            if (null === $primitives = VectorFilter::functions($value, $scale)) {
                return null;
            }
            $region = null !== $box ? [$box[0] - 0.1 * ($box[2] - $box[0]), $box[1] - 0.1 * ($box[3] - $box[1]), 1.2 * ($box[2] - $box[0]), 1.2 * ($box[3] - $box[1])] : null;
            // A shadow or a blur reaches past the box: the region grows with them
            if (null !== $region) {
                $reach = 0.0;
                foreach ($primitives as $primitive) {
                    $reach += (3 * ($primitive['std'] ?? 0) + abs($primitive['dx'] ?? 0) + abs($primitive['dy'] ?? 0)) / max(1.0E-9, $scale);
                }
                $region = [$region[0] - $reach, $region[1] - $reach, $region[2] + 2 * $reach, $region[3] + 2 * $reach];
            }
        }
        // A region without area draws nothing
        if (null !== $region && ($region[2] <= 0 || $region[3] <= 0)) {
            $primitives = [['type' => 'flood', 'color' => null, 'opacity' => 0.0, 'in' => null, 'in2' => null, 'result' => null]];
        }
        $this->filterDefs[] = [$primitives, null !== $region && $region[2] > 0 && $region[3] > 0 ? VectorShapes::corners($region, $matrix) : null];

        return \count($this->filterDefs) - 1;
    }

    /**
     * The mask a mask property names, url() of a <mask>: its content as an image of the view box, in the user space
     * of the element (or in fractions of the box of its shape, maskContentUnits="objectBoundingBox"), and the clip of
     * its region (x, y, width and height, of the box of the shape by default, -10% and 120%); null for none.
     *
     * @param array{float, float, float, float, float, float} $matrix
     *
     * @return array{int, int}|null
     */
    private function mask(string $value, \Dom\Element $element, string $tag, array $matrix): ?array
    {
        if (null === $mask = $this->target($value, 'mask')) {
            return null;
        }
        if (\count($this->maskElements) >= 4 || \in_array($mask, $this->maskElements, true) || $this->maskImages->count() >= VectorClips::MAX_CLIPS || $this->clipPaths->count() >= VectorClips::MAX_CLIPS) {
            return null;
        }
        // The box of the shape; a group has none here: its region is the view box, its content in user units
        $box = null !== ($subpaths = $this->geometry($element, $tag)) ? VectorShapes::bounds($subpaths) : null;
        if (null === $region = VectorMasks::region($mask, $box, $this->viewBox, $matrix)) {
            // A region without area masks everything: a clip of nothing
            return [$this->maskImages->add(new self($this->viewBox, $this->width, $this->height, $this->fit, $this->align), false), $this->clipPaths->add([])];
        }
        [$shapes, $content] = $region;
        $clip = $this->clipPaths->add($shapes);
        $image = new self($this->viewBox, $this->width, $this->height, $this->fit, $this->align);
        $image->patterns = $this->patterns;
        $image->maskElements = [...$this->maskElements, $mask];
        $this->nest($image, $mask, $content);
        $type = strtolower(trim($this->properties($mask)['mask-type'] ?? 'luminance'));

        return [$this->maskImages->add($image, 'alpha' !== $type), $clip];
    }

    /**
     * @param array{float, float, float, float, float, float} $matrix
     */
    private function nest(self $image, \Dom\Element $content, array $matrix): void
    {
        $image->ids = $this->ids;
        $image->cascade = $this->cascade;
        $image->markerProperties = new \SplObjectStorage();
        $image->patternCount = $this->patternCount;
        $image->patternImages = $this->patternImages;
        $image->walks = $this->walks;
        $image->points = $this->points;
        $inherited = $this->inheritedProperties($content);
        for ($child = $content->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
            $image->walk($child, $matrix, $inherited);
        }
        $this->walks = $image->walks;
        $this->points = $image->points;
        $this->patternCount = $image->patternCount;
        $this->patternImages = $image->patternImages;
        $image->patternImages = [];
        $image->ids = [];
        $image->cascade = null;
    }

    /**
     * Adds a shape, its fill, its stroke and its markers in the paint-order.
     *
     * @param list<array{points: list<array{float, float}>, closed: bool}> $subpaths
     * @param list<list<int>>|null                                         $vertices
     * @param array{float, float, float, float, float, float}              $matrix
     * @param array<string, string>                                        $properties
     */
    private function draw(array $subpaths, ?array $vertices, bool $markable, array $matrix, array $properties): void
    {
        $order = VectorMarkers::paintOrder($properties['paint-order'] ?? 'normal');
        $markers = $markable && !$this->marking ? $this->markers($subpaths, $vertices, $properties) : [];
        if (!$markers && 'fill' === $order[0]) {
            $this->add($subpaths, $matrix, $properties);

            return;
        }
        foreach ($order as $i => $part) {
            if ('markers' === $part && $markers) {
                $this->marking = true;
                foreach ($markers as [$marker, $at, $angle, $start]) {
                    $this->marker($marker, $at, $angle, $start, $matrix, $properties);
                }
                $this->marking = false;
            } elseif ('fill' === $part && 'stroke' === ($order[$i + 1] ?? null)) {
                $this->add($subpaths, $matrix, $properties);
            } elseif ('fill' === $part) {
                $this->add($subpaths, $matrix, ['stroke' => 'none'] + $properties);
            } elseif ('fill' !== ($order[$i - 1] ?? null)) {
                $this->add($subpaths, $matrix, ['fill' => 'none'] + $properties);
            }
        }
    }

    /**
     * The markers of a shape at its vertices: the <marker> each takes, the vertex, the direction there in degrees, and
     * whether it is the first one.
     *
     * @param list<array{points: list<array{float, float}>, closed: bool}> $subpaths
     * @param list<list<int>>|null                                         $vertices
     * @param array<string, string>                                        $properties
     *
     * @return list<array{\Dom\Element, array{float, float}, float, bool}>
     */
    private function markers(array $subpaths, ?array $vertices, array $properties): array
    {
        $found = [];
        foreach (['start', 'mid', 'end'] as $position) {
            if (null !== $marker = $this->target($properties['marker-'.$position] ?? 'none', 'marker')) {
                $found[$position] = $marker;
            }
        }
        if (!$found) {
            return [];
        }

        return VectorMarkers::place($found, $subpaths, $vertices);
    }

    /**
     * Adds the content of a <marker> at a vertex: its refX and refY there, turned by its orient, as large as its
     * markerWidth and markerHeight in widths of the stroke (or user units), its viewBox fit into them.
     *
     * @param array{float, float}                             $at
     * @param array{float, float, float, float, float, float} $matrix
     * @param array<string, string>                           $properties The properties of the shape
     */
    private function marker(\Dom\Element $marker, array $at, float $angle, bool $start, array $matrix, array $properties): void
    {
        if (++$this->walks > self::MAX_WALKS) {
            return;
        }
        if (null === $matrix = VectorMarkers::transform($marker, $at, $angle, $start, $matrix, $properties['stroke-width'] ?? '1', $this->viewBox)) {
            return;
        }
        // Its content inherits the properties of what holds the <marker>, not those of the shape
        $inherited = $this->inheritedProperties($marker);
        for ($child = $marker->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
            if (\count($this->shapes) >= self::MAX_SHAPES || $this->points >= self::MAX_POINTS) {
                return;
            }
            $this->walk($child, $matrix, ['opacity' => $properties['opacity'] ?? '1'] + $inherited);
        }
    }

    /**
     * @param list<array{points: list<array{float, float}>, closed: bool}> $subpaths
     * @param array{float, float, float, float, float, float}              $matrix
     * @param array<string, string>                                        $properties
     */
    private function add(array $subpaths, array $matrix, array $properties): void
    {
        $subpaths = array_values(array_filter($subpaths, static fn (array $subpath) => \count($subpath['points']) > 1));
        if (!$subpaths) {
            return;
        }
        foreach ($subpaths as $i => $subpath) {
            $this->points += \count($subpath['points']);
            $subpaths[$i]['points'] = VectorShapes::transform($subpath['points'], $matrix);
        }
        $opacity = (float) ($properties['opacity'] ?? 1);
        $color = VectorPaint::paint($properties['color'] ?? 'currentcolor', null);
        // The lengths of the stroke: percentages of the normalized diagonal of the view box, scaled like the shape
        $diagonal = sqrt(($this->viewBox[2] ** 2 + $this->viewBox[3] ** 2) / 2);
        $scale = sqrt(abs($matrix[0] * $matrix[3] - $matrix[1] * $matrix[2]));
        $this->shapes[] = [
            'subpaths' => $subpaths,
            'fill' => $this->pattern($properties['fill'] ?? '', $subpaths, $matrix, $color) ?? $this->gradient($properties['fill'] ?? '', $subpaths, $matrix) ?? VectorPaint::paint($properties['fill'] ?? 'black', $color),
            'fillOpacity' => $opacity * SvgStyle::fraction($properties['fill-opacity'] ?? '1'),
            'stroke' => $this->pattern($properties['stroke'] ?? '', $subpaths, $matrix, $color) ?? VectorPaint::averageColor($this->gradient($properties['stroke'] ?? '', $subpaths, $matrix)) ?? VectorPaint::paint($properties['stroke'] ?? 'none', $color),
            'strokeOpacity' => $opacity * SvgStyle::fraction($properties['stroke-opacity'] ?? '1'),
            'strokeWidth' => SvgDocument::length($properties['stroke-width'] ?? '1', $diagonal) * $scale,
            'dashes' => null === ($dashes = VectorShapes::dashes($properties['stroke-dasharray'] ?? 'none', $diagonal)) ? null : \array_map(static fn (float $dash) => $dash * $scale, $dashes),
            'dashOffset' => SvgDocument::length($properties['stroke-dashoffset'] ?? '0', $diagonal) * $scale,
            'cap' => \in_array($cap = strtolower(trim($properties['stroke-linecap'] ?? '')), ['round', 'square'], true) ? $cap : 'butt',
            // arcs and miter-clip, the newer joins, are drawn like miter
            'join' => \in_array($join = strtolower(trim($properties['stroke-linejoin'] ?? '')), ['round', 'bevel'], true) ? $join : 'miter',
            'miterLimit' => is_numeric($limit = trim($properties['stroke-miterlimit'] ?? '4')) && (float) $limit >= 1 ? (float) $limit : 4.0,
            'evenOdd' => 'evenodd' === strtolower(trim($properties['fill-rule'] ?? '')),
            'clips' => $this->clips,
            'masks' => $this->masks,
            'filters' => $this->filters,
        ];
    }

    /**
     * @param array{float, float, float, float, float, float} $matrix
     * @param array<string, string>                           $properties
     */
    private function addText(\Dom\Element $element, string $content, array $matrix, array $properties): void
    {
        $css = $this->geometryDeclared($element, 'text');
        $x = SvgDocument::length($css['x'] ?? Geometry::numbers($element->getAttribute('x') ?? '0')[0] ?? null, $this->viewBox[2]);
        $y = SvgDocument::length($css['y'] ?? Geometry::numbers($element->getAttribute('y') ?? '0')[0] ?? null, $this->viewBox[3]);
        // Inherited, like in SVG: from a group around the text too
        $size = SvgDocument::length($properties['font-size'] ?? '16', 16.0) ?: 16.0;
        $anchor = strtolower(trim($properties['text-anchor'] ?? 'start'));
        $this->points += mb_strlen($content);
        $color = VectorPaint::paint($properties['color'] ?? 'currentcolor', null);
        $this->shapes[] = [
            'text' => substr(VectorRaster::ascii($content), 0, 200),
            'label' => mb_substr($content, 0, 200),
            // Its point the middle of the text, not its baseline, like dominant-baseline: central
            'middle' => \in_array(strtolower(trim($properties['dominant-baseline'] ?? '')), ['central', 'middle'], true),
            'clips' => $this->clips,
            'masks' => $this->masks,
            'filters' => $this->filters,
            'at' => [$matrix[0] * $x + $matrix[2] * $y + $matrix[4], $matrix[1] * $x + $matrix[3] * $y + $matrix[5]],
            'size' => max(0.0, min(SvgDocument::MAX_LENGTH, $size * sqrt(abs($matrix[0] * $matrix[3] - $matrix[1] * $matrix[2])))),
            'anchor' => \in_array($anchor, ['middle', 'end'], true) ? $anchor : 'start',
            'fill' => VectorPaint::paint($properties['fill'] ?? 'black', $color),
            'fillOpacity' => (float) ($properties['opacity'] ?? 1) * SvgStyle::fraction($properties['fill-opacity'] ?? '1'),
        ];
    }

    /**
     * @param list<array{points: list<array{float, float}>, closed: bool}> $subpaths
     * @param array{float, float, float, float, float, float}              $matrix
     */
    private function gradient(string $value, array $subpaths, array $matrix): ?array
    {
        if (null === $element = $this->painted($value)) {
            return null;
        }

        return VectorPaint::gradient($element, $this->referenced($element), $subpaths, $matrix, $this->viewBox, $this->cascade);
    }

    private function painted(string $value): ?\Dom\Element
    {
        return preg_match('/^\s*url\(\s*[\'"]?#([^\'")\s]+)[\'"]?\s*\)/i', $value, $m) ? $this->ids[$m[1]] ?? null : null;
    }

    private function target(string $value, string $tag): ?\Dom\Element
    {
        if (!preg_match('/^url\(\s*([\'"]?)#([^\'")\s]+)\1\s*\)$/i', trim($value), $m) || null === ($element = $this->ids[$m[2]] ?? null) || $tag !== strtolower($element->localName)) {
            return null;
        }

        return $element;
    }
}
