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

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;

/** @internal Shadows do not contribute to layout or scrolling extents. */
final class ShadowGeometry
{
    /** @var list<array{x: float, y: float, blur: float, spread: float, color: string, inset: bool, color-omitted?: bool}> */
    public readonly array $box;

    /** @var list<array{x: float, y: float, blur: float, spread: float, color: string, inset: bool, color-omitted?: bool}> */
    public readonly array $text;

    public function __construct(array $box = [], array $text = [])
    {
        if (!array_is_list($box) || !array_is_list($text)) {
            throw new InvalidArgumentException('Shadow geometry requires ordered layer lists.');
        }
        if (\count($box) + \count($text) > 128) {
            throw new LengthException('Shadow geometry exceeds 128 layers.');
        }
        $colorBytes = 0;
        $owned = [[], []];
        foreach ([$box, $text] as $kind => $layers) {
            foreach ($layers as $layer) {
                if (!\is_array($layer) || !\in_array(\count($layer), [6, 7], true) || array_diff(['x', 'y', 'blur', 'spread', 'color', 'inset'], array_keys($layer)) || array_diff(array_keys($layer), ['x', 'y', 'blur', 'spread', 'color', 'inset', 'color-omitted'])) {
                    throw new InvalidArgumentException('Shadow layers require exactly x, y, blur, spread, color and inset.');
                }
                $lengths = [];
                foreach (['x', 'y', 'blur', 'spread'] as $field) {
                    if ((!\is_int($layer[$field]) && !\is_float($layer[$field])) || !is_finite($layer[$field])) {
                        throw new InvalidArgumentException('Shadow lengths must be finite numbers.');
                    }
                    $lengths[] = (float) $layer[$field];
                }
                if ($lengths[2] < 0 || !\is_string($layer['color']) || !\is_bool($layer['inset']) || 1 === $kind && (0.0 !== $lengths[3] || $layer['inset'])) {
                    throw new InvalidArgumentException('Shadow geometry requires non-negative blur, a color string and no text spread or inset.');
                }
                $omitted = \array_key_exists('color-omitted', $layer) ? $layer['color-omitted'] : false;
                if (!\is_bool($omitted)) {
                    throw new InvalidArgumentException('Shadow color omission requires a boolean.');
                }
                $colorBytes += \strlen($layer['color']);
                if ($colorBytes > 65536) {
                    throw new LengthException('Shadow colors exceed 65536 bytes.');
                }
                $owned[$kind][] = ['x' => $lengths[0], 'y' => $lengths[1], 'blur' => $lengths[2], 'spread' => $lengths[3], 'color' => $layer['color'], 'inset' => $layer['inset']] + ($omitted ? ['color-omitted' => true] : []);
            }
        }
        $this->box = $owned[0];
        $this->text = $owned[1];
    }
}
