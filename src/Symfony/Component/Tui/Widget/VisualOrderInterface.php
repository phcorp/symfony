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
 * When {@see Bidi::isEnabled()}, the renderer draws the lines of the other
 * widgets in visual order, as left-to-right paragraphs. A widget that knows
 * better (the paragraph direction of its value, a cursor that moves with its
 * character) reorders its lines with {@see Bidi::reorderLine()}, in the
 * direction {@see Bidi::direction()} finds for its value, and
 * implements this interface so they are not reordered again.
 *
 * The lines a widget got from rendering another widget (see
 * WidgetContext::renderWidget()) are already in visual order: the lines it
 * returns that are or hold one of them whole, like indented or within a
 * border, are not reordered again, only its other lines are. A widget that
 * cuts the lines of other widgets, or adds text to be reordered to them,
 * reorders its own text itself and implements this interface.
 *
 * @experimental
 */
interface VisualOrderInterface
{
}
