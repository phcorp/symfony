<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Vector;

use Symfony\Component\HtmlRenderer\Css\Length;

/** @internal */
final class SvgDocument
{
    public const STYLE_PROPERTIES = [
        'fill',
        'stroke',
        'stroke-width',
        'fill-opacity',
        'stroke-opacity',
        'fill-rule',
        'opacity',
        'display',
        'visibility',
        'color',
        'stop-color',
        'stop-opacity',
        'font-size',
        'text-anchor',
        'stroke-dasharray',
        'stroke-dashoffset',
        'stroke-linecap',
        'stroke-linejoin',
        'stroke-miterlimit',
        'marker',
        'marker-start',
        'marker-mid',
        'marker-end',
        'paint-order',
        'clip-path',
        'clip-rule',
        'mask',
        'mask-type',
        'filter',
        'flood-color',
        'flood-opacity',
    ];
    public const GEOMETRY_PROPERTIES = ['x', 'y', 'width', 'height', 'cx', 'cy', 'r', 'rx', 'ry', 'd'];

    public const MAX_LENGTH = 100000.0;

    public static function parse(string $data): ?\Dom\Element
    {
        if (!preg_match('/^\s*(?:<\?xml[^>]*>\s*)?(?:<!--.*?-->\s*|<!DOCTYPE[^>]*>\s*)*<svg\b/is', $data)) {
            return null;
        }
        try {
            $document = \Dom\XMLDocument::createFromString($data, \LIBXML_NONET | \LIBXML_NOERROR | \LIBXML_NOWARNING);
        } catch (\Throwable) {
            return null;
        }
        if (null === ($root = $document->documentElement) || 'svg' !== strtolower($root->localName) || '' !== trim($document->doctype->internalSubset ?? '')) {
            return null;
        }

        return $root;
    }

    /** Checks structural limits and a lower byte bound; callers must still check serialized bytes. */
    public static function isWithinBudget(\Dom\Element $root, int $maxBytes): bool
    {
        $count = $bytes = 0;
        $pending = [[$root, 0]];
        while ($pending) {
            [$node, $depth] = array_pop($pending);
            if (++$count > 20000 || $depth > 512) {
                return false;
            }
            if ($node instanceof \Dom\Element) {
                // A lower bound; serialization still enforces the exact escaped-byte limit.
                $bytes += \strlen($node->nodeName) + 3;
                if ($bytes > $maxBytes) {
                    return false;
                }
                foreach ($node->attributes as $attribute) {
                    $bytes += \strlen($attribute->name) + 4;
                    if ($bytes > $maxBytes) {
                        return false;
                    }
                    $bytes += \strlen($attribute->value);
                    if ($bytes > $maxBytes) {
                        return false;
                    }
                }
            } else {
                $bytes += \strlen($node->nodeValue ?? '');
            }
            if ($bytes > $maxBytes) {
                return false;
            }
            if ($node !== $root && null !== $node->nextSibling) {
                $pending[] = [$node->nextSibling, $depth];
            }
            if (null !== $node->firstChild) {
                $pending[] = [$node->firstChild, $depth + 1];
            }
        }

        return true;
    }

    /**
     * The viewBox and the size of a standalone document, and whether its width, its height and its aspect ratio are its
     * own rather than the default object size of 300 by 150 pixels.
     *
     * @return array{array{float, float, float, float}, float, float, array{bool, bool, bool}}|null
     */
    public static function viewport(\Dom\Element $svg): ?array
    {
        SvgNames::normalize($svg);
        $box = Geometry::numbers($svg->getAttribute('viewBox') ?? '');
        $box = 4 === \count($box) && $box[2] > 0 && $box[3] > 0 ? $box : null;
        $width = self::size($svg->getAttribute('width'));
        $height = self::size($svg->getAttribute('height'));
        $natural = [null !== $width || null !== $box && null !== $height, null !== $height || null !== $box && null !== $width, null !== $box || null !== $width && null !== $height];
        if (null !== $box) {
            $width ??= null !== $height ? $height * $box[2] / $box[3] : $box[2];
            $height ??= $width * $box[3] / $box[2];
        }
        $width ??= 300.0;
        $height ??= 150.0;
        if (!($width > 0) || !($height > 0)) {
            return null;
        }
        $width = max(0.01, min(self::MAX_LENGTH, $width));
        $height = max(0.01, min(self::MAX_LENGTH, $height));

        return [$box ?? [0.0, 0.0, $width, $height], $width, $height, $natural];
    }

    public static function length(?string $value, float $reference): float
    {
        if (null === $value || !preg_match('/^\s*([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)\s*(%|px|em|rem|pt|pc|in|cm|mm)?\s*$/i', $value, $m)) {
            return 0.0;
        }
        $unit = strtolower($m[2] ?? '');
        $length = '%' === $unit ? (float) $m[1] * $reference / 100 : self::absolute((float) $m[1], $unit);

        return is_finite($length) ? max(-self::MAX_LENGTH, min(self::MAX_LENGTH, $length)) : 0.0;
    }

    private static function size(?string $value): ?float
    {
        if (null === $value || !preg_match('/^\s*(\d*\.?\d+)\s*(px|em|rem|pt|pc|in|cm|mm)?\s*$/i', $value, $match)) {
            return null;
        }
        $size = self::absolute((float) $match[1], strtolower($match[2] ?? ''));

        return $size > 0 && $size <= self::MAX_LENGTH ? $size : null;
    }

    private static function absolute(float $number, string $unit): float
    {
        // A standalone document resolves font relative units against the initial font size
        return \in_array($unit, ['em', 'rem'], true) ? $number * 16.0 : Length::absolute($number, '' === $unit ? 'px' : $unit) ?? $number;
    }
}
