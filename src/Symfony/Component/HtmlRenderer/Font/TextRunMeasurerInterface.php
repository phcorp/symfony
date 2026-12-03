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
 * Optional detailed metrics for text layout and glyph-relative decoration without expanding ordinary measurements.
 *
 * @experimental
 */
interface TextRunMeasurerInterface extends TextMeasurerInterface
{
    /** Returns typographic unit bounds when available; a ligature may require several entries. Resolved glyph directions may describe paragraph shaping independently of caret positions, which retain their cursor semantics. */
    public function measureRun(string $text, FontStyle $font): TextMetrics;
}
