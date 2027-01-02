<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Resource;

/** @internal */
final class ImageAlpha
{
    private const MAX_SAMPLE_PIXELS = 2000000;

    private function __construct(public readonly int $width, public readonly int $height, private readonly string $rows, private readonly string $format, private readonly int $stride)
    {
    }

    /** @param array{positive-int, positive-int}|null $sampling */
    public static function fromImage(ImageResource $resource, float $threshold = 0.0, ?array $sampling = null): ?self
    {
        if (!is_finite($threshold) || null !== $sampling && (!array_is_list($sampling) || 2 !== \count($sampling) || !\is_int($sampling[0]) || !\is_int($sampling[1]) || $sampling[0] < 1 || $sampling[1] < 1 || $sampling[0] > self::MAX_SAMPLE_PIXELS / $sampling[1])) {
            return null;
        }
        if (!\function_exists('imagecreatefromstring') || null === ($source = ImageResource::fromString($resource->data)) || 'image/svg+xml' === $source->mimeType) {
            return null;
        }
        $image = @imagecreatefromstring($resource->data);
        if (false === $image || !imagepalettetotruecolor($image)) {
            return null;
        }
        $orientation = ImageMetadata::orientation($resource->data);
        $image = match ($orientation) {
            3, 4 => imagerotate($image, 180, 0),
            5, 6 => imagerotate($image, 270, 0),
            7, 8 => imagerotate($image, 90, 0),
            default => $image,
        };
        if (false === $image) {
            return null;
        }
        if (\in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, \IMG_FLIP_HORIZONTAL);
        }
        if (null !== $sampling) {
            $scaled = imagecreatetruecolor($sampling[0], $sampling[1]);
            if (false === $scaled) {
                return null;
            }
            imagealphablending($scaled, false);
            imagefill($scaled, 0, 0, imagecolorallocatealpha($scaled, 0, 0, 0, 127));
            imagecopyresampled($scaled, $image, 0, 0, 0, 0, $sampling[0], $sampling[1], imagesx($image), imagesy($image));
            $image = $scaled;
        }
        $width = imagesx($image);
        $height = imagesy($image);
        [$format, $stride] = $width <= 255 ? ['C2', 2] : ($width <= 65535 ? ['n2', 4] : ['N2', 8]);
        $limit = 127 * (1 - max(0.0, min(1.0, $threshold)));
        $rows = '';
        for ($y = 0; $y < $height; ++$y) {
            $left = $width;
            $right = 0;
            for ($x = 0; $x < $width; ++$x) {
                if ((imagecolorat($image, $x, $y) >> 24 & 127) < $limit) {
                    $left = min($left, $x);
                    $right = $x + 1;
                }
            }
            $rows .= pack($format, $left, $right);
        }

        return new self($width, $height, $rows, $format, $stride);
    }

    /** @return array{int, int}|null */
    public function span(int $row): ?array
    {
        if ($row < 0 || $row >= $this->height) {
            return null;
        }
        $span = unpack($this->format, $this->rows, $row * $this->stride);

        return $span[1] < $span[2] ? [$span[1], $span[2]] : null;
    }
}
