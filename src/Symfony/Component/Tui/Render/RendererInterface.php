<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Render;

use Symfony\Component\Tui\Focus\FocusPolicyInterface;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;

/**
 * A rendering backend of the TUI, selected with Tui::setRenderer().
 *
 * It resolves the styles of the widgets and renders the widget tree into
 * frames, which the frame writer of the TUI writes to the terminal (see
 * Tui::setFrameWriter()).
 * A renderer that also implements {@see FocusPolicyInterface} decides which
 * widgets take the focus and in what order.
 *
 * @experimental
 */
interface RendererInterface
{
    /**
     * Adds a stylesheet to those the styles of the widgets are resolved from.
     */
    public function addStyleSheet(StyleSheet $styleSheet): void;

    /**
     * Resolves the style of a named sub-element of a widget, like the cursor
     * of an input.
     */
    public function resolveElement(AbstractWidget $widget, string $element): Style;

    /**
     * Returns where a widget was drawn in the last frame, in terminal
     * coordinates, or null when it was not drawn.
     */
    public function getWidgetRect(AbstractWidget $widget): ?WidgetRect;

    /**
     * Forgets where a widget and its descendants were drawn, as they left
     * the widget tree: getWidgetRect() returns null for them until they are
     * drawn again.
     */
    public function removeWidgetRect(AbstractWidget $widget): void;

    /**
     * Renders the widget tree from its root into a frame of the size of the
     * terminal.
     */
    public function renderFrame(ContainerWidget $root, int $columns, int $rows): LineBufferInterface;

    /**
     * Renders one widget in the given context, like a widget rendering one
     * of its children, without telling where its lines are drawn:
     * getWidgetRect() then tells nothing new about the widget and its
     * descendants.
     */
    public function renderUnplacedWidgetLines(AbstractWidget $widget, RenderContext $context): LineBufferInterface;

    /**
     * Renders one widget that the widget being rendered lays out itself,
     * like the content of a tab, whose lines it draws at a row and column
     * of its own lines: getWidgetRect() then tells where the widget and its
     * descendants are drawn.
     */
    public function renderWidgetLinesAt(AbstractWidget $widget, RenderContext $context, int $row, int $column): LineBufferInterface;

    /**
     * Returns the resolved style of a widget.
     */
    public function resolveStyle(AbstractWidget $widget): Style;
}
