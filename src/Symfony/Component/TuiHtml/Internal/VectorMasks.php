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
 * @experimental
 *
 * @internal
 */
final class VectorMasks
{
    /** The most canvases of masks kept while an image is drawn */
    private const MAX_MASK_CANVASES = 16;
    private const IDENTITY = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];

    /** @var list<array{VectorImage, bool}> The content of each mask, as an image of the same view box, and whether its luminance counts (else its alpha) */
    private array $images = [];

    /**
     * @param array{float, float, float, float}|null          $box
     * @param array{float, float, float, float}               $viewBox
     * @param array{float, float, float, float, float, float} $matrix
     *
     * @return array{list<array{list<array{points: list<array{float, float}>, closed: bool}>, bool}>, array{float, float, float, float, float, float}}|null
     */
    public static function region(\Dom\Element $mask, ?array $box, array $viewBox, array $matrix): ?array
    {
        $byBox = 'userspaceonuse' !== strtolower(trim($mask->getAttribute('maskUnits') ?? ''));
        if ($byBox && null === $box) {
            $region = $viewBox;
            $matrix = self::IDENTITY;
        } else {
            $region = VectorShapes::region(static fn (string $name): ?string => $mask->getAttribute($name), $byBox ? $box : null, $viewBox, '-10%', '120%');
        }
        if ($region[2] <= 0 || $region[3] <= 0) {
            return null;
        }
        $shapes = [[[['points' => VectorShapes::corners($region, $matrix), 'closed' => true]], false]];
        $content = $matrix;
        if ('objectboundingbox' === strtolower(trim($mask->getAttribute('maskContentUnits') ?? '')) && null !== $box) {
            $content = Geometry::multiply($matrix, [$box[2] - $box[0], 0.0, 0.0, $box[3] - $box[1], $box[0], $box[1]]);
        }

        return [$shapes, $content];
    }

    public function count(): int
    {
        return \count($this->images);
    }

    public function add(VectorImage $content, bool $luminance): int
    {
        $this->images[] = [$content, $luminance];

        return \count($this->images) - 1;
    }

    /**
     * @param list<int>                                       $masks
     * @param array<int, \GdImage|null>                       $faders
     * @param array{int, int, int, int}                       $box
     * @param \Closure(VectorImage, int, int, int): ?\GdImage $draw
     */
    public function fade(\GdImage $layer, array $masks, array &$faders, array $box, int $canvasWidth, int $canvasHeight, int &$work, \Closure $draw): bool
    {
        foreach ($masks as $mask) {
            if (!\array_key_exists($mask, $faders)) {
                // A canvas of its own, counted like a tile, and a few of them kept: the oldest one drawn again if needed
                $work += 1 + intdiv($canvasWidth * $canvasHeight, 16);
                if ($work > VectorRaster::MAX_WORK) {
                    return false;
                }
                if (\count($faders) >= self::MAX_MASK_CANVASES) {
                    unset($faders[array_key_first($faders)]);
                }
                $faders[$mask] = $draw($this->images[$mask][0], $canvasWidth, $canvasHeight, $work);
            }
            if (!VectorRaster::fade($layer, $faders[$mask], $this->images[$mask][1], $box, $work)) {
                return false;
            }
        }

        return true;
    }
}
