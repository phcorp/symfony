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
 * Measures the advance of a piece of text inside a shaped run that goes on before or after it.
 *
 * The layout measures the text of a line with measure(), as one run. A line may also hold one run in several pieces: the
 * words of a text placed one by one, or the texts of adjacent inline elements with the same font and nothing between
 * them, no margin, border or padding. Browsers shape such a run as a whole, so the kerning between two pieces moves what
 * follows. This gives each piece its advance in the run. Without it, each piece keeps its measured width.
 *
 * @experimental
 */
interface RunContextTextMeasurerInterface extends TextMeasurerInterface
{
    /**
     * Returns the advance of $text in one shaped run between $previous and $next, the graphemes before and after it in
     * the same font and direction, or empty strings where the run starts or ends: its share of the width of the run, the
     * kerning between its glyphs and theirs included.
     */
    public function measureInRun(string $previous, string $text, string $next, FontStyle $font): float;
}
