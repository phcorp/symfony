<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Font;

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;

/**
 * @experimental
 */
final class FontStyle
{
    public readonly string $family;
    public readonly float $size;
    public readonly float $lineHeight;
    public readonly int|float $weight;

    public function __construct(
        string $family = 'sans-serif',
        float $size = 16.0,
        float $lineHeight = 19.2,
        int|float $weight = 400,
        public readonly string $direction = 'ltr',
        public readonly string $style = 'normal',
        public readonly float $letterSpacing = 0.0,
        public readonly float $wordSpacing = 0.0,
        public readonly string $variantCaps = 'normal',
        public readonly string $variantNumeric = 'normal',
        public readonly string $variantPosition = 'normal',
    ) {
        $this->family = $family;
        $this->size = $size;
        $this->lineHeight = $lineHeight;
        if (!is_finite($weight)) {
            throw new InvalidArgumentException('Font weight must be finite.');
        }
        $this->weight = \is_float($weight) && $weight >= \PHP_INT_MIN && $weight < -(float) \PHP_INT_MIN && floor($weight) === $weight ? (int) $weight : $weight;
        if (!is_finite($letterSpacing) || !is_finite($wordSpacing)) {
            throw new InvalidArgumentException('Text spacing must be finite.');
        }
        if (!is_finite($size) || !is_finite($lineHeight) || $size < 0 || $lineHeight < 0) {
            throw new InvalidArgumentException('Font size and line height must be finite and non-negative.');
        }
    }

    /**
     * The font of computed style values, like those of a fragment.
     *
     * @param array<string, string> $style
     *
     * @internal
     */
    public static function fromStyle(array $style, float $lineHeight): self
    {
        return new self(
            $style['font-family'] ?? 'sans-serif',
            (float) ($style['font-size'] ?? 16),
            $lineHeight,
            (float) ($style['font-weight'] ?? 400),
            $style['direction'] ?? 'ltr',
            $style['font-style'] ?? 'normal',
            (float) ($style['letter-spacing'] ?? 0),
            (float) ($style['word-spacing'] ?? 0),
            $style['font-variant-caps'] ?? 'normal',
            $style['font-variant-numeric'] ?? 'normal',
            $style['font-variant-position'] ?? 'normal',
        );
    }
}
