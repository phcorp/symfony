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

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Tui\Event\AbstractEvent;
use Symfony\Component\Tui\Focus\FocusManager;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Render\FrameWriterInterface;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\RendererInterface;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Tui;

/**
 * Runtime context provided to widgets when attached to the tree.
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class WidgetContext
{
    /** @var array<string, string> */
    private array $tickIds = [];

    /**
     * @internal constructed by the framework; user code receives the context via {@see AbstractWidget::onAttach()}
     */
    public function __construct(
        private readonly Tui $tui,
        private readonly Keybindings $keybindings,
        private readonly TerminalInterface $terminal,
        private readonly FocusManager $focusManager,
        private RendererInterface $renderer,
        private readonly WidgetTree $widgetTree,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function keybindings(): Keybindings
    {
        return $this->keybindings;
    }

    public function stop(): void
    {
        $this->tui->stop();
    }

    public function requestRender(bool $force = false): void
    {
        $this->tui->requestRender($force);
    }

    public function dispatch(AbstractEvent $event): void
    {
        $this->eventDispatcher->dispatch($event);
        $this->tui->requestRender();
    }

    public function getEventDispatcher(): EventDispatcherInterface
    {
        return $this->eventDispatcher;
    }

    /**
     * Returns the resolved style of a widget for the current frame.
     */
    public function resolveStyle(AbstractWidget $widget): Style
    {
        return $this->renderer->resolveStyle($widget);
    }

    public function resolveElement(AbstractWidget $widget, string $element): Style
    {
        return $this->renderer->resolveElement($widget, $element);
    }

    /**
     * Returns the rendering backend of the TUI, see Tui::setRenderer().
     */
    public function getRenderer(): RendererInterface
    {
        return $this->renderer;
    }

    /**
     * Returns the writer of the frames of the TUI, see Tui::setFrameWriter(),
     * for a widget whose lines would hold sequences only some writers turn
     * into terminal output.
     */
    public function getFrameWriter(): FrameWriterInterface
    {
        return $this->tui->getFrameWriter();
    }

    /** @internal */
    public function setRenderer(RendererInterface $renderer): void
    {
        $this->renderer = $renderer;
    }

    public function getTerminalColumns(): int
    {
        return $this->terminal->getColumns();
    }

    public function getTerminalRows(): int
    {
        return $this->terminal->getRows();
    }

    /**
     * @return string[]
     */
    public function renderWidget(AbstractWidget $widget, RenderContext $context): array
    {
        return $this->renderer->renderWidgetLines($widget, $context)->toArray();
    }

    /**
     * Renders a widget whose lines the widget rendering draws at a row and column of its own lines, so that the
     * renderer knows where the widget and its descendants are drawn, see Tui::getWidgetRect().
     *
     * Where the widget rendering is drawn must be known too: when it was rendered by renderWidget(), the widget gets
     * no rect, like with renderWidget().
     *
     * @return string[]
     */
    public function renderWidgetAt(AbstractWidget $widget, RenderContext $context, int $row, int $column): array
    {
        return $this->renderer->renderWidgetLinesAt($widget, $context, $row, $column)->toArray();
    }

    public function scheduleTick(callable $callback, float $intervalSeconds): string
    {
        $id = $this->tui->scheduleInterval($callback, $intervalSeconds);
        $this->tickIds[$id] = $id;

        return $id;
    }

    public function cancelTick(string $id): void
    {
        if (!isset($this->tickIds[$id])) {
            return;
        }

        $this->tui->cancelInterval($id);
        unset($this->tickIds[$id]);
    }

    /**
     * @internal
     */
    public function attachChild(AbstractWidget $parent, AbstractWidget $child): void
    {
        $this->widgetTree->attach($child, $parent);
    }

    /**
     * @internal
     */
    public function detachChild(AbstractWidget $child): void
    {
        $this->widgetTree->detach($child);
        $this->renderer->removeWidgetRect($child);
    }

    /**
     * Returns the focus manager of the TUI the widget is attached to.
     */
    public function getFocusManager(): FocusManager
    {
        return $this->focusManager;
    }
}
