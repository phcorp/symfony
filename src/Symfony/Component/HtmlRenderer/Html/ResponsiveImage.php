<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Html;

use Symfony\Component\HtmlRenderer\Layout\LayoutUnits;

/**
 * Selects the source of an <img> among the <source> elements of its <picture> and its srcset.
 *
 * @internal
 */
final class ResponsiveImage
{
    private const TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp', 'image/avif', 'image/svg+xml'];
    private const MAX_CANDIDATES = 256;
    /** The least single precision float, a denormal one */
    private const MIN_FLOAT = 1.401298464324817E-45;

    /**
     * @param \Closure(string): bool $media Whether a media query list matches
     *
     * @return array{string, float}|null The URL and its density, null without srcset nor <source>
     */
    public static function select(\Dom\Element $image, float $dppx, \Closure $media, float $viewportWidth): ?array
    {
        $parent = $image->parentElement;
        if (null !== $parent && 'picture' === $parent->localName && Namespaces::HTML === $parent->namespaceURI) {
            for ($source = $parent->firstElementChild; null !== $source && $source !== $image; $source = $source->nextElementSibling) {
                if ('source' !== $source->localName || Namespaces::HTML !== $source->namespaceURI) {
                    continue;
                }
                $query = trim($source->getAttribute('media') ?? '');
                if ('' !== $query && !$media($query)) {
                    continue;
                }
                $type = strtolower(trim(explode(';', $source->getAttribute('type') ?? '')[0]));
                if ('' !== $type && !\in_array($type, self::TYPES, true)) {
                    continue;
                }
                if ($candidates = self::candidates($source->getAttribute('srcset') ?? '', $source->getAttribute('sizes'), $media, $viewportWidth)) {
                    return self::choose($candidates, $dppx);
                }
            }
        }
        if (!$image->hasAttribute('srcset')) {
            return null;
        }
        $candidates = self::candidates($image->getAttribute('srcset') ?? '', $image->getAttribute('sizes'), $media, $viewportWidth);
        $src = $image->getAttribute('src') ?? '';
        // Like Chrome, src stands for 1x beside density descriptors only
        if ('' !== trim($src) && !array_filter($candidates, static fn (array $candidate): bool => $candidate[2] || 1.0 === $candidate[1])) {
            $candidates[] = [$src, 1.0, false];
        }

        return $candidates ? self::choose($candidates, $dppx) : null;
    }

    /**
     * @return list<array{string, float, bool}> The URL, its density and whether a width gave it
     */
    private static function candidates(string $srcset, ?string $sizes, \Closure $media, float $viewportWidth): array
    {
        $candidates = [];
        $size = null;
        $length = \strlen($srcset);
        $position = 0;
        while ($position < $length && \count($candidates) < self::MAX_CANDIDATES) {
            $position += strspn($srcset, " \t\n\r\f,", $position);
            if ($position >= $length) {
                break;
            }
            $end = $position + strcspn($srcset, " \t\n\r\f", $position);
            $url = substr($srcset, $position, $end - $position);
            $position = $end;
            $descriptors = '';
            if (str_ends_with($url, ',')) {
                $url = rtrim($url, ',');
            } else {
                // A comma outside parentheses ends the descriptors
                $depth = 0;
                for (; $position < $length; ++$position) {
                    $character = $srcset[$position];
                    if (',' === $character && 0 === $depth) {
                        break;
                    }
                    if ('(' === $character) {
                        ++$depth;
                    } elseif (')' === $character) {
                        --$depth;
                    }
                    $descriptors .= $character;
                }
            }
            $density = 1.0;
            $width = null;
            foreach (preg_split('/\s+/', trim($descriptors), -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $descriptor) {
                if (preg_match('/^(\d+)w$/', $descriptor, $match) && (int) $match[1] > 0) {
                    $width = (float) $match[1];
                } elseif (preg_match('/^(\d*\.?\d+(?:e[+-]?\d+)?)x$/i', $descriptor, $match) && (float) $match[1] > 0) {
                    $density = (float) $match[1];
                } elseif (!preg_match('/^\d+h$/', $descriptor)) {
                    continue 2;
                }
            }
            if (null !== $width) {
                $size ??= self::size($sizes, $media, $viewportWidth);
                // Like Chrome, which holds lengths as single precision floats, a size past them is the largest, so that each
                // width keeps a density of its own, and one below the least of them is 0, beside which every width is as
                // dense as can be: the first stands at any resolution, drawn at no size
                // (a size rounds to the nearest float, half the least of them rounding to 0)
                $size = abs($size) <= self::MIN_FLOAT / 2 ? 0.0 : min(LayoutUnits::MAX_FLOAT, $size);
                $density = $size > 0 ? min(LayoutUnits::MAX_FLOAT, $width / $size) : (0.0 === $size ? LayoutUnits::MAX_FLOAT : 1.0);
            }
            if ('' !== $url && is_finite($density) && $density > 0) {
                $candidates[] = [$url, $density, null !== $width];
            }
        }

        return $candidates;
    }

    /**
     * The width in pixels the sizes attribute gives, 100vw by default.
     */
    private static function size(?string $sizes, \Closure $media, float $viewportWidth): float
    {
        foreach (explode(',', $sizes ?? '') as $item) {
            if (!preg_match('/^(.*?)\s*(-?\d*\.?\d+)(px|vw|em|rem)?$/i', trim($item), $match) || ('' === ($match[3] ?? '') && 0.0 !== (float) $match[2])) {
                continue;
            }
            if ('' !== $match[1] && !$media($match[1])) {
                continue;
            }

            return match (strtolower($match[3] ?? '')) {
                'vw' => (float) $match[2] * $viewportWidth / 100,
                'em', 'rem' => (float) $match[2] * 16,
                default => (float) $match[2],
            };
        }

        return $viewportWidth;
    }

    /**
     * Like Chrome, the least dense candidate at least as dense as the device, else the densest.
     *
     * @param non-empty-list<array{string, float, bool}> $candidates
     *
     * @return array{string, float}
     */
    private static function choose(array $candidates, float $dppx): array
    {
        usort($candidates, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
        foreach ($candidates as $candidate) {
            if ($candidate[1] >= $dppx - 1.0E-9) {
                return [$candidate[0], $candidate[1]];
            }
        }
        $candidate = $candidates[\count($candidates) - 1];

        return [$candidate[0], $candidate[1]];
    }
}
