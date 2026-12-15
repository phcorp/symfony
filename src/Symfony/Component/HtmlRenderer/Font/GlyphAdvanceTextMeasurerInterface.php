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
 * Measures the advance that a font's own metrics give the glyph of one character, before any shaping.
 *
 * A text field without a width is as wide as a number of average characters, and browsers take that average from the
 * font's metrics: Chrome on macOS takes the advance of the glyph of "x", unshaped. It differs from the measured width of
 * "x" for fonts that shaping changes, such as the system font, whose tracking and optical sizes depend on the font size.
 * Without the interface, the measured width is used.
 *
 * @experimental
 */
interface GlyphAdvanceTextMeasurerInterface extends TextMeasurerInterface
{
    /**
     * Returns the advance of the glyph of $character, one grapheme, as the font's metrics give it: neither shaped in a run
     * nor tracked for the size.
     */
    public function measureGlyphAdvance(string $character, FontStyle $font): float;
}
