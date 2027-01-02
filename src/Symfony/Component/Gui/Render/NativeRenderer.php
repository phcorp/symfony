<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Render;

use Symfony\Component\Gui\Application;
use Symfony\Component\Gui\Exception\LogicException;
use Symfony\Component\Gui\Mapper\ChildControlsMapperInterface;
use Symfony\Component\Gui\Mapper\HostEvent;
use Symfony\Component\Gui\Mapper\MapContext;
use Symfony\Component\Gui\Mapper\MapperRegistry;
use Symfony\Component\Gui\Protocol\HostConnection;
use Symfony\Component\Gui\Terminal\HostTerminal;
use Symfony\Component\Tui\Focus\FocusPolicyInterface;
use Symfony\Component\Tui\Render\FrameWriterInterface;
use Symfony\Component\Tui\Render\LineBufferInterface;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Render\RendererInterface;
use Symfony\Component\Tui\Render\WidgetRect;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\FocusableInterface;

/**
 * Draws the widget tree with the native controls of a host window.
 *
 * Each widget is mapped to a node (a text field, a list, tabs...) by the
 * mappers; widgets without a native control draw as styled text on a
 * canvas. Every frame sends the host what changed since the last one, and
 * what the user does on a control is applied to its widget.
 *
 * Styles are resolved by the renderer it decorates, the native renderer of
 * Tui by default, which also draws canvases.
 *
 * @experimental
 */
final class NativeRenderer implements RendererInterface, FocusPolicyInterface
{
    private readonly RendererInterface $textRenderer;
    private readonly NodeTree $tree;
    private ?HostConnection $connection = null;
    /** @var array<string, \Closure> What the renderer takes from the host */
    private array $hostListeners = [];
    /** @var array<int, array{int, int, int, int}> */
    private array $rects = [];
    /** @var array<int, int> The columns each canvas was drawn for */
    private array $canvasColumns = [];
    private int|false|null $hostFocus = false;
    private ?ContainerWidget $root = null;
    private int $columns = 80;

    public function __construct(
        ?RendererInterface $textRenderer = null,
        private readonly MapperRegistry $mappers = new MapperRegistry(),
    ) {
        $this->textRenderer = $textRenderer ?? new Renderer();
        $this->tree = new NodeTree($this->mappers);
    }

    /**
     * Returns the renderer that resolves the styles and draws the canvases.
     */
    public function getDecoratedRenderer(): RendererInterface
    {
        return $this->textRenderer;
    }

    public function addStyleSheet(StyleSheet $styleSheet): void
    {
        $this->textRenderer->addStyleSheet($styleSheet);
    }

    public function resolveElement(AbstractWidget $widget, string $element): Style
    {
        return $this->textRenderer->resolveElement($widget, $element);
    }

    public function resolveStyle(AbstractWidget $widget): Style
    {
        return $this->textRenderer->resolveStyle($widget);
    }

    /**
     * Creates the writer that sends the frames of this renderer to the host, for Tui::setFrameWriter().
     *
     * @internal
     */
    public function createFrameWriter(TerminalInterface $terminal): FrameWriterInterface
    {
        if (!$terminal instanceof HostTerminal) {
            throw new LogicException(\sprintf('The native renderer draws in the window of a Gui host, through a "%s"; "%s" given. Start the application with "%s".', HostTerminal::class, get_debug_type($terminal), Application::class));
        }

        $connection = $terminal->getConnection();
        if ($this->connection !== $connection) {
            $this->detachFromHost();
            $this->forgetTree();
            $this->connection = $connection;
        }

        return new HostFrameWriter($connection, $this);
    }

    /**
     * Takes what the host sends, once the renderer draws: another one may still replace it before.
     *
     * @internal
     */
    public function attach(): void
    {
        if (null === $this->connection || $this->hostListeners) {
            return;
        }
        $this->hostListeners = ['event' => $this->onEvent(...), 'rects' => $this->onRects(...)];
        foreach ($this->hostListeners as $type => $listener) {
            $this->connection->on($type, $listener);
        }
    }

    public function getWidgetRect(AbstractWidget $widget): ?WidgetRect
    {
        $id = $this->tree->getId($widget);
        // A widget taken out of the tree keeps its node until the next frame
        if (null === $id || !isset($this->rects[$id]) || null === $widget->getContext()) {
            return null;
        }

        [$row, $col, $columns, $rows] = $this->rects[$id];

        return new WidgetRect($row, $col, $columns, $rows);
    }

    public function removeWidgetRect(AbstractWidget $widget): void
    {
        // The rects the host sent are those of nodes: a widget added back before the next frame keeps its own
        $this->textRenderer->removeWidgetRect($widget);
    }

    public function renderFrame(ContainerWidget $root, int $columns, int $rows): LineBufferInterface
    {
        if (null === $this->connection) {
            throw new LogicException(\sprintf('The native renderer draws in the window of a Gui host: give it to "%s".', Application::class));
        }
        $this->root = $root;
        $this->columns = $columns;
        $context = new MapContext($this->textRenderer, $this->columnsFor(...), $rows);

        $ops = $this->tree->sync($root, $context);
        // What the host sent of the nodes it no longer has
        $drawn = fn (int $id): bool => null !== $this->tree->getKind($id);
        $this->rects = array_filter($this->rects, $drawn, \ARRAY_FILTER_USE_KEY);
        $this->canvasColumns = array_filter($this->canvasColumns, $drawn, \ARRAY_FILTER_USE_KEY);
        foreach ($ops as $op) {
            if ('canvas' === ($op['kind'] ?? null) || isset($op['props']->columns)) {
                $this->canvasColumns[$op['id']] = $op['props']->columns ?? $this->canvasColumns[$op['id']] ?? $columns;
            }
        }

        $focus = $this->focusedId($root);
        if ($focus === $this->hostFocus) {
            $focus = false;
        } else {
            $this->hostFocus = $focus;
        }

        return new PatchFrame($ops, $focus);
    }

    public function renderUnplacedWidgetLines(AbstractWidget $widget, RenderContext $context): LineBufferInterface
    {
        return $this->textRenderer->renderUnplacedWidgetLines($widget, $context);
    }

    public function renderWidgetLinesAt(AbstractWidget $widget, RenderContext $context, int $row, int $column): LineBufferInterface
    {
        return $this->textRenderer->renderWidgetLinesAt($widget, $context, $row, $column);
    }

    public function allowsFocus(AbstractWidget $widget): bool
    {
        if ($this->textRenderer instanceof FocusPolicyInterface) {
            return $this->textRenderer->allowsFocus($widget);
        }
        for ($current = $widget; null !== $current; $current = $current->getParent()) {
            if ($this->textRenderer->resolveStyle($current)->getHidden()) {
                return false;
            }
        }

        return true;
    }

    public function orderFocusCycle(array $widgets): array
    {
        return $this->textRenderer instanceof FocusPolicyInterface ? $this->textRenderer->orderFocusCycle($widgets) : $widgets;
    }

    /**
     * Returns the widget a node stands for, if any.
     *
     * @internal
     */
    public function getWidget(int $nodeId): ?AbstractWidget
    {
        return $this->tree->getWidget($nodeId);
    }

    /**
     * @internal
     */
    public function getNodeId(AbstractWidget $widget): ?int
    {
        return $this->tree->getId($widget);
    }

    private function detachFromHost(): void
    {
        foreach ($this->hostListeners as $type => $listener) {
            $this->connection?->off($type, $listener);
        }
        $this->hostListeners = [];
    }

    /**
     * Applies a host event to its widget, with the mapper that drew its node.
     *
     * The control already shows what the user did: the next frame sends it
     * what the widget keeps when that is something else, like a disabled
     * widget, which takes no event.
     *
     * @param array<string, mixed> $message
     */
    private function onEvent(array $message): void
    {
        $id = $message['node'] ?? null;
        $name = $message['name'] ?? null;
        if (!\is_int($id) || !\is_string($name)) {
            return;
        }
        if (null === $widget = $this->tree->getWidget($id)) {
            if (null !== $owner = $this->tree->getOwner($id)) {
                $this->onChildEvent($id, $owner[0], $owner[1], new HostEvent($name, $message['value'] ?? null));
            }

            return;
        }

        if ('focus' === $name) {
            $this->hostFocus = $id;
            if ($widget instanceof FocusableInterface) {
                $widget->getContext()?->getFocusManager()->setFocus($widget);
            }
            // Which of its controls has the focus is up to the widget: here, none
            if (($mapper = $this->tree->getMapper($id)) instanceof ChildControlsMapperInterface) {
                $mapper->handle($widget, new HostEvent($name));
            }
        } else {
            $event = new HostEvent($name, $message['value'] ?? null);
            if (!$widget instanceof FocusableInterface || !$widget->isDisabled()) {
                ($this->tree->getMapper($id) ?? $this->mappers->get($widget))->handle($widget, $event);
            }
            if ($acknowledged = HostControlState::acknowledge($this->tree->getKind($id), $this->tree->getProps($id), $event) + $event->getAcknowledged()) {
                $this->tree->acknowledge($id, $acknowledged);
            }
        }

        $widget->getContext()?->requestRender();
    }

    /**
     * Applies a host event on a control that stands for no widget, with the mapper of the widget it is drawn with.
     */
    private function onChildEvent(int $id, AbstractWidget $widget, string $key, HostEvent $event): void
    {
        $mapper = $this->tree->getMapper($this->tree->getId($widget) ?? 0);
        if (!$mapper instanceof ChildControlsMapperInterface) {
            return;
        }
        if ('focus' === $event->name) {
            $this->hostFocus = $id;
            if ($widget instanceof FocusableInterface) {
                $widget->getContext()?->getFocusManager()->setFocus($widget);
            }
        }
        if (!$widget instanceof FocusableInterface || !$widget->isDisabled()) {
            $mapper->handleChild($widget, $key, $event);
        }
        if ($acknowledged = HostControlState::acknowledge($this->tree->getKind($id) ?? '', $this->tree->getProps($id), $event) + $event->getAcknowledged()) {
            $this->tree->acknowledge($id, $acknowledged);
        }

        $widget->getContext()?->requestRender();
    }

    /**
     * Records where the host drew the nodes, and draws canvases again at their new width.
     *
     * @param array<string, mixed> $message
     */
    private function onRects(array $message): void
    {
        $rects = $message['rects'] ?? null;
        if (!\is_array($rects)) {
            return;
        }

        $resized = false;
        foreach ($rects as $id => $rect) {
            if (!\is_array($rect) || 4 !== \count($rect)) {
                continue;
            }
            $id = (int) $id;
            $rect = array_values($rect);
            $this->rects[$id] = [(int) $rect[0], (int) $rect[1], (int) $rect[2], (int) $rect[3]];
            if (isset($this->canvasColumns[$id]) && $this->canvasColumns[$id] !== $this->rects[$id][2] && null !== $widget = $this->tree->getWidget($id)) {
                $widget->invalidate();
                $resized = true;
            }
        }

        if ($resized) {
            $this->root?->getContext()?->requestRender();
        }
    }

    /**
     * The node tree the host has, serialized like the contract's session fixture.
     *
     * @return array<string, mixed>|null
     *
     * @internal
     */
    public function dumpTree(): ?array
    {
        return $this->tree->dump();
    }

    /**
     * @internal
     */
    public function forgetTree(): ?int
    {
        $this->rects = [];
        $this->canvasColumns = [];
        $this->hostFocus = false;

        return $this->tree->reset();
    }

    private function columnsFor(AbstractWidget $widget): int
    {
        $id = $this->tree->getId($widget);

        return null !== $id && isset($this->rects[$id]) ? max(1, $this->rects[$id][2]) : $this->columns;
    }

    private function focusedId(ContainerWidget $root): ?int
    {
        $focused = $root->getContext()?->getFocusManager()->getFocus();

        if (null === $focused || null === $id = $this->tree->getId($focused)) {
            return null;
        }
        $mapper = $this->tree->getMapper($id);
        $key = $mapper instanceof ChildControlsMapperInterface ? $mapper->getFocusedChild($focused) : null;

        return null === $key ? $id : $this->tree->getChildId($focused, $key) ?? $id;
    }
}
