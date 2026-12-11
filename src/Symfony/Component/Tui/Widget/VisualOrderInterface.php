<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Widget;

use Symfony\Component\Tui\Ansi\Bidi;

/**
 * Interface for widgets that render their lines in visual order themselves.
 *
 * When {@see Bidi::isAvailable()}, the renderer draws the lines of the other
 * widgets in visual order, as left-to-right paragraphs. A widget that knows
 * better (the paragraph direction of its value, a cursor that moves with its
 * character) reorders its lines with {@see Bidi::reorderLine()}, in the
 * direction {@see Bidi::direction()} finds for its value, and
 * implements this interface so they are not reordered again. Neither are the
 * lines of a widget that renders other widgets whose lines hold text to
 * reorder: they hold those lines, already in visual order, and the widget
 * reorders its own text itself.
 *
 * @experimental
 */
interface VisualOrderInterface
{
}
