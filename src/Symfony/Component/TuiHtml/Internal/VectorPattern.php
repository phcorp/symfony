<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Internal;

use Symfony\Component\HtmlRenderer\Vector\Geometry;
use Symfony\Component\TuiHtml\Style\VectorImage;

/**
 * @internal
 */
final class VectorPattern
{
    /** The most tiles of a canvas: the shapes past them take the fallback color of their pattern */
    public const MAX_TILES = 64;

    /**
     * @param list<array{points: list<array{float, float}>, closed: bool}> $subpaths
     * @param array{float, float, float, float}                            $viewBox
     *
     * @return array{\Dom\Element, array{float, float, float, float}, array{float, float, float, float}|null, 'meet'|'slice'|'none', array{float, float}, string}
     */
    public static function layout(\Dom\Element $element, VectorHostInterface $host, array $subpaths, array $viewBox): array
    {
        // Its attributes and its content, those of the patterns its href names when it has none
        $attribute = static function (string $name) use ($element, $host): ?string {
            for ($pattern = $element, $depth = 0; null !== $pattern && $depth < 8; ++$depth) {
                if (null !== $value = $pattern->getAttribute($name)) {
                    return $value;
                }
                $pattern = $host->referenced($pattern);
                $pattern = null !== $pattern && 'pattern' === strtolower($pattern->localName) ? $pattern : null;
            }

            return null;
        };
        $content = $element;
        for ($depth = 0; null === $content->firstElementChild && $depth < 8; ++$depth) {
            if (null === ($next = $host->referenced($content)) || 'pattern' !== strtolower($next->localName)) {
                break;
            }
            $content = $next;
        }
        $byBox = 'userspaceonuse' !== strtolower(trim($attribute('patternUnits') ?? ''));
        $contentByBox = 'objectboundingbox' === strtolower(trim($attribute('patternContentUnits') ?? '')) && null === $attribute('viewBox');
        // The box of the shape, which a line has not: a pattern of its box paints nothing then
        $box = VectorShapes::bounds($subpaths);
        if (null === $box && ($byBox || $contentByBox)) {
            return [$content, [0.0, 0.0, 0.0, 0.0], null, 'none', [0.0, 0.0], ''];
        }
        [$left, $top, $right, $bottom] = $box ?? [0.0, 0.0, 1.0, 1.0];
        [$boxWidth, $boxHeight] = [$right - $left, $bottom - $top];
        $tile = VectorShapes::region($attribute, $byBox ? $box : null, $viewBox);
        // A tile without area paints nothing
        if ($tile[2] <= 0 || $tile[3] <= 0) {
            return [$content, $tile, null, 'none', [0.0, 0.0], ''];
        }
        // The content in its viewBox, else in user units from the corner of the tile, or in fractions of the box of the shape
        $contentBox = Geometry::numbers($attribute('viewBox') ?? '');
        if (4 === \count($contentBox) && $contentBox[2] > 0 && $contentBox[3] > 0) {
            [$fit, $align] = VectorShapes::aspectRatio($attribute('preserveAspectRatio') ?? '');
        } else {
            [$fit, $align] = ['none', [0.0, 0.0]];
            $contentBox = $contentByBox ? [0.0, 0.0, $tile[2] / $boxWidth, $tile[3] / $boxHeight] : [0.0, 0.0, $tile[2], $tile[3]];
        }

        return [$content, $tile, $contentBox, $fit, $align, $attribute('patternTransform') ?? ''];
    }

    /**
     * Sets the tile of a pattern on the canvas for the next fills, its corner where the tile of the pattern starts:
     * IMG_COLOR_TILED; the fallback color when it cannot be drawn, like a tile smaller than two pixels or turned.
     *
     * @param array{'pattern', VectorImage|null, array{float, float, float, float}, array{float, float, float, float, float, float}, array{int, int, int, float}|'current'|null} $pattern
     * @param array{float, float, float, float}                                                                                                                                  $view         The scale and the offset of the view box in the canvas
     * @param array{int, int, int}                                                                                                                                               $currentColor
     * @param array<string, \GdImage>                                                                                                                                            $tiles        The tiles set, kept until the canvas is drawn
     * @param int                                                                                                                                                                $kept         The pixels of those tiles
     * @param \Closure(VectorImage, int, int, int): ?\GdImage                                                                                                                    $draw
     */
    public static function tile(\GdImage $canvas, array $pattern, float $opacity, array $view, array $currentColor, int &$work, array &$tiles, int &$kept, int $largest, \Closure $draw): ?int
    {
        [, $content, [$x, $y, $width, $height], $matrix, $fallback] = $pattern;
        [$sx, $sy, $tx, $ty] = $view;
        // Each paint counted, a tile set again too
        ++$work;
        // The same pattern at the same place and opacity is the same tile, like that of many shapes
        $key = null !== $content ? spl_object_id($content).':'.implode(',', [$x, $y, $width, $height, ...$matrix, ...$view, $opacity]) : '';
        if (isset($tiles[$key])) {
            imagesettile($canvas, $tiles[$key]);

            return \IMG_COLOR_TILED;
        }
        // Sizes past any canvas, even infinite with a huge patternTransform, are its fallback color too
        $tileWidth = (int) round(min(1000000.0, abs($width * $matrix[0] * $sx)));
        $tileHeight = (int) round(min(1000000.0, abs($height * $matrix[3] * $sy)));
        // Cells are not turned: a pattern turned or skewed is its fallback color
        $turned = abs($matrix[1]) > 1.0E-9 || abs($matrix[2]) > 1.0E-9;
        // No larger than the largest canvas, however deep in patterns, a few of them, and as many pixels kept in all as a few canvases
        if (null === $content || $turned || $tileWidth < 2 || $tileHeight < 2 || $tileWidth > $largest || $tileHeight > $largest || \count($tiles) >= self::MAX_TILES || $kept + $tileWidth * $tileHeight > 4 * $largest ** 2) {
            return VectorPaint::allocate($canvas, $fallback, $opacity, $currentColor);
        }
        $work += 1 + (int) ($tileWidth * $tileHeight / 16);
        if ($work > VectorRaster::MAX_WORK || null === $drawn = $draw($content, $tileWidth, $tileHeight, $work)) {
            return null;
        }
        if ($opacity < 1.0) {
            // Pixel by pixel: counted before
            $work += (int) ($tileWidth * $tileHeight / 4);
            if ($work > VectorRaster::MAX_WORK) {
                return null;
            }
            imagealphablending($drawn, false);
            for ($row = 0; $row < $tileHeight; ++$row) {
                for ($column = 0; $column < $tileWidth; ++$column) {
                    $pixel = imagecolorat($drawn, $column, $row);
                    $alpha = 127 - (int) round((127 - ($pixel >> 24 & 0x7F)) * max(0.0, $opacity));
                    imagesetpixel($drawn, $column, $row, $pixel & 0xFFFFFF | $alpha << 24);
                }
            }
        }
        // GD starts the tiles at the corner of the canvas: shifted so that one starts where the pattern does
        $left = ($matrix[0] * $x + $matrix[2] * $y + $matrix[4]) * $sx + $tx;
        $top = ($matrix[1] * $x + $matrix[3] * $y + $matrix[5]) * $sy + $ty;
        $dx = ((int) round($left) % $tileWidth + $tileWidth) % $tileWidth;
        $dy = ((int) round($top) % $tileHeight + $tileHeight) % $tileHeight;
        if (null === $tile = VectorRaster::transparent($tileWidth, $tileHeight)) {
            return null;
        }
        imagealphablending($tile, false);
        imagecopy($tile, $drawn, $dx, $dy, 0, 0, $tileWidth - $dx, $tileHeight - $dy);
        imagecopy($tile, $drawn, 0, $dy, $tileWidth - $dx, 0, $dx, $tileHeight - $dy);
        imagecopy($tile, $drawn, $dx, 0, 0, $tileHeight - $dy, $tileWidth - $dx, $dy);
        imagecopy($tile, $drawn, 0, 0, $tileWidth - $dx, $tileHeight - $dy, $dx, $dy);
        imagesettile($canvas, $tile);
        $tiles[$key] = $tile;
        $kept += $tileWidth * $tileHeight;

        return \IMG_COLOR_TILED;
    }
}
