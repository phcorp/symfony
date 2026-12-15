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
 * Optional font fitting for devices whose available capital heights do not scale continuously.
 *
 * @experimental
 */
interface InitialLetterTextMeasurerInterface extends TextMeasurerInterface
{
    public function fitInitialLetter(FontStyle $font, float $capHeight): FontStyle;
}
