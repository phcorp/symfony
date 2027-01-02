<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Layout;

/**
 * Optional device drawing of the disc, circle and square list markers.
 *
 * @experimental
 */
interface ListMarkerMetricsInterface extends LayoutMetricsInterface
{
    /**
     * Whether the disc, circle and square markers stay text, their symbol and a space laid out in the font of the
     * marker, rather than shapes sized by the ascent of that font, as browsers draw them.
     */
    public function textSymbolMarkers(): bool;
}
