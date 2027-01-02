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

/**
 * Measures the em box of the fonts a text is drawn with, by which browsers stack ruby annotations on their bases.
 *
 * Chrome stacks a ruby annotation on the em box of its base, not on its content area: the font size divided as the
 * typographic ascent and descent of the fonts of the text are, those of its fallback fonts included. Without the
 * interface, the annotation divides its font size as the ascent and descent of its font are, and the base takes the
 * ascent of an ideographic em box, 0.88 of its font size.
 *
 * @experimental
 */
interface EmBoxTextMeasurerInterface extends TextMeasurerInterface
{
    /**
     * Returns the ascent and descent of the em box of the fonts $text is drawn with, finite and non-negative, or null
     * when unknown.
     *
     * @return array{float, float}|null
     */
    public function measureEmBox(string $text, FontStyle $font): ?array;
}
