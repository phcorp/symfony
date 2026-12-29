<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Css;

/** @internal */
final class ShadowParser
{
    /**
     * @param \Closure(string, bool): bool $isLength The second argument requires a non-negative length
     * @param \Closure(string): bool       $isColor
     *
     * @return list<array{x: string, y: string, blur: string, spread: string, color: ?string, inset: bool}>|null
     */
    public static function parse(string $value, \Closure $isLength, \Closure $isColor, bool $text = false): ?array
    {
        if (\strlen($value) > 65536) {
            return null;
        }
        $value = trim($value);
        if ('none' === strtolower($value)) {
            return [];
        }
        if ('' === $value || str_ends_with($value, ',')) {
            return null;
        }
        $layers = Selector::splitTopLevel($value);
        if (\count($layers) > 128) {
            return null;
        }
        $result = [];
        foreach ($layers as $layer) {
            $lengths = [];
            $color = null;
            $inset = false;
            $ended = false;
            foreach (ValueTokenizer::split($layer) as $part) {
                if ('inset' === strtolower($part)) {
                    if ($text || $inset) {
                        return null;
                    }
                    $inset = true;
                    $ended = (bool) $lengths;
                } elseif ($isLength($part, false)) {
                    if ($ended || \count($lengths) >= ($text ? 3 : 4) || 2 === \count($lengths) && !$isLength($part, true)) {
                        return null;
                    }
                    $lengths[] = $part;
                } elseif (null === $color && $isColor($part)) {
                    $color = $part;
                    $ended = (bool) $lengths;
                } else {
                    return null;
                }
            }
            if (\count($lengths) < 2) {
                return null;
            }
            $result[] = ['x' => $lengths[0], 'y' => $lengths[1], 'blur' => $lengths[2] ?? '0', 'spread' => $lengths[3] ?? '0', 'color' => $color, 'inset' => $inset];
        }

        return $result;
    }
}
