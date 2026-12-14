<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui;

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Gui\Event\AppearanceChangeEvent;
use Symfony\Component\Gui\Event\MenuSelectEvent;
use Symfony\Component\Gui\Event\OpenEvent;
use Symfony\Component\Gui\Event\WindowCloseEvent;
use Symfony\Component\Gui\Exception\InvalidArgumentException;
use Symfony\Component\Gui\Exception\LogicException;
use Symfony\Component\Gui\Html\HtmlWidget;
use Symfony\Component\Gui\Html\SurfaceHost;
use Symfony\Component\Gui\Html\SurfaceMapper;
use Symfony\Component\Gui\Input\PointerHandler;
use Symfony\Component\Gui\Mapper\MapperRegistry;
use Symfony\Component\Gui\Mapper\WidgetMapperInterface;
use Symfony\Component\Gui\Protocol\HostConnection;
use Symfony\Component\Gui\Render\HostFrameWriter;
use Symfony\Component\Gui\Render\NativeRenderer;
use Symfony\Component\Gui\Terminal\HostTerminal;
use Symfony\Component\HtmlRenderer\RenderSession;
use Symfony\Component\Tui\Exception\InvalidArgumentException as TuiInvalidArgumentException;
use Symfony\Component\Tui\Input\KeyParser;
use Symfony\Component\Tui\Render\RendererInterface;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Tui;

/**
 * Runs a Tui in the window of a native host, with native controls, or in the
 * terminal when the process was not started by a host.
 *
 *     $app = new Application();
 *     $app->getTui()->add(new TextWidget('Hello'));
 *     $app->run();
 *
 * @experimental
 */
final class Application
{
    private readonly Tui $tui;
    private readonly ?HostConnection $connection;
    private MapperRegistry $mappers;
    private ?bool $dark = null;

    /**
     * @param iterable<WidgetMapperInterface> $mappers    Mappers for widgets of the application, or to draw built-in ones otherwise
     * @param HostConnection|false|null       $connection The connection to the host; null connects when started by a host, false never does
     * @param RendererInterface|null          $renderer   The renderer of the TUI, the native renderer of Tui by default; in a window, it resolves the styles and draws the canvases, and the mappers draw the other widgets
     */
    public function __construct(
        ?StyleSheet $styleSheet = null,
        iterable $mappers = [],
        HostConnection|false|null $connection = null,
        ?RendererInterface $renderer = null,
    ) {
        if (null === $connection && HostConnection::isAvailable()) {
            $connection = HostConnection::fromEnvironment();
        }
        $this->connection = $connection ?: null;

        if (null === $this->connection) {
            $this->tui = new Tui($styleSheet, renderer: $renderer);

            return;
        }

        $terminal = new HostTerminal($this->connection, new EventDispatcher());
        if (class_exists(RenderSession::class)) {
            $mappers = [...$mappers, new SurfaceMapper(new SurfaceHost($this->connection))];
        }
        $this->mappers = new MapperRegistry($mappers);
        $this->tui = new Tui($styleSheet, $terminal, renderer: new NativeRenderer($renderer, $this->mappers));
        $this->selectFrameWriter();
        $this->dark = 'dark' === ($this->connection->getHello()['appearance'] ?? null);
        // A host that sends what the mouse does: PointerEvent and the context menus
        if ($this->connection->hasCapability('pointer')) {
            $pointer = new PointerHandler($this->tui, $this->connection);
            $this->connection->on('pointer', $pointer->handle(...));
            $this->connection->on('contextmenu-select', $pointer->select(...));
        }

        $this->connection->on('surface', $this->onSurface(...));
        $this->connection->on('close', $this->onClose(...));
        $this->connection->on('disconnect', function (): void {
            $this->tui->stop();
        });
        $this->connection->on('menu-select', function (array $message): void {
            if (\is_string($message['id'] ?? null)) {
                $this->dispatch(new MenuSelectEvent($message['id']));
            }
        });
        $this->connection->on('open', function (array $message): void {
            $paths = array_values(array_filter((array) ($message['paths'] ?? []), \is_string(...)));
            if ($paths) {
                $this->dispatch(new OpenEvent($paths));
            }
        });
        $this->connection->on('appearance', function (array $message): void {
            $this->dark = 'dark' === ($message['value'] ?? null);
            $this->dispatch(new AppearanceChangeEvent($this->dark));
        });
    }

    public function getTui(): Tui
    {
        return $this->tui;
    }

    /**
     * Selects the renderer of the TUI, before it runs: in a window, the native controls draw with it, and with the
     * mappers of the application.
     */
    public function setRenderer(RendererInterface $renderer): static
    {
        if (null !== $this->connection && !$renderer instanceof NativeRenderer) {
            $renderer = new NativeRenderer($renderer, $this->mappers);
        }
        $this->tui->setRenderer($renderer);
        $this->selectFrameWriter();

        return $this;
    }

    /**
     * Whether the TUI draws in the window of a host, rather than in a terminal.
     */
    public function isNative(): bool
    {
        return null !== $this->connection;
    }

    /**
     * Whether the system appearance is dark, or null in a terminal.
     */
    public function isDark(): ?bool
    {
        return $this->dark;
    }

    /**
     * Sets the menus of the window: a list of menus, each with a title and
     * items. An item has an id, sent with MenuSelectEvent, a label, and
     * optionally a shortcut (a key id like "ctrl+s"), "enabled" and
     * "checked"; ['separator' => true] is a separator.
     *
     * In a terminal, menus are ignored.
     *
     * @param list<array<string, mixed>> $menus
     *
     * @return $this
     */
    public function setMenus(array $menus): static
    {
        foreach ($menus as $menu) {
            if (!\is_string($menu['title'] ?? null) || !\is_array($menu['items'] ?? null)) {
                throw new InvalidArgumentException('A menu needs a "title" and a list of "items".');
            }
            foreach ($menu['items'] as $item) {
                if (!($item['separator'] ?? false) && (!\is_string($item['id'] ?? null) || !\is_string($item['label'] ?? null))) {
                    throw new InvalidArgumentException(\sprintf('An item of the "%s" menu needs an "id" and a "label", or "separator".', $menu['title']));
                }
                if (null === $shortcut = $item['shortcut'] ?? null) {
                    continue;
                }
                if (!\is_string($shortcut)) {
                    throw new InvalidArgumentException(\sprintf('The shortcut of the "%s" item must be a key id or null, "%s" given.', $item['id'] ?? '', get_debug_type($shortcut)));
                }
                try {
                    (new KeyParser())->validateKeyId($shortcut);
                } catch (TuiInvalidArgumentException $e) {
                    throw new InvalidArgumentException(\sprintf('The shortcut "%s" of the "%s" item is not a key id: ', $shortcut, $item['id'] ?? '').$e->getMessage(), 0, $e);
                }
            }
        }

        $this->connection?->send(['type' => 'menu', 'menus' => $menus]);

        return $this;
    }

    /**
     * Shows a system notification. In a terminal, it rings the bell.
     *
     * @return $this
     */
    public function notify(string $title, string $body = ''): static
    {
        if (null === $this->connection) {
            $this->tui->getTerminal()->bell();
        } else {
            $this->connection->send(['type' => 'notify', 'title' => $title, 'body' => $body]);
        }

        return $this;
    }

    /**
     * Runs the TUI until it stops, then tells the host.
     */
    public function run(): void
    {
        $status = 1;
        try {
            if (null !== $this->connection && !($renderer = $this->tui->getRenderer()) instanceof NativeRenderer) {
                throw new LogicException(\sprintf('Only a "%s" draws in a window: give the "%s" to "%s::setRenderer()" instead, which draws with it through native controls.', NativeRenderer::class, get_debug_type($renderer), self::class));
            }
            $this->selectFrameWriter();
            $this->tui->run();
            $status = 0;
        } finally {
            // A crash is not a clean exit: the host reports it instead of closing the window quietly
            if (null !== $this->connection && !$this->connection->isClosed()) {
                $this->connection->send(['type' => 'bye', 'status' => $status]);
                $this->connection->drain();
                $this->connection->close();
            }
        }
    }

    /**
     * Sends the frames of the native renderer to its host, with a writer made for it: Tui selects both on their own.
     */
    private function selectFrameWriter(): void
    {
        $renderer = $this->tui->getRenderer();
        if (!$renderer instanceof NativeRenderer) {
            return;
        }
        $writer = $this->tui->getFrameWriter();
        if (!$writer instanceof HostFrameWriter || $writer->getRenderer() !== $renderer) {
            $this->tui->setFrameWriter($renderer->createFrameWriter($this->tui->getTerminal()));
        }
    }

    /**
     * Dispatches an event from the host. Unlike input, it does not make the
     * TUI render by itself: what the listeners changed is drawn on the next tick.
     *
     * @template T of object
     *
     * @param T $event
     *
     * @return T
     */
    private function dispatch(object $event): object
    {
        $event = $this->tui->getEventDispatcher()->dispatch($event);
        $this->tui->requestRender();

        return $event;
    }

    /**
     * The host tells the size of the surface of an HTML document.
     *
     * @param array<string, mixed> $message
     */
    private function onSurface(array $message): void
    {
        $renderer = $this->tui->getRenderer();
        $widget = $renderer instanceof NativeRenderer && \is_int($message['node'] ?? null) ? $renderer->getWidget($message['node']) : null;
        if ($widget instanceof HtmlWidget && is_numeric($message['width'] ?? null) && is_numeric($message['height'] ?? null)) {
            $widget->resize((float) $message['width'], (float) $message['height']);
        }
    }

    /**
     * @param array<string, mixed> $message
     */
    private function onClose(array $message): void
    {
        $event = $this->dispatch(new WindowCloseEvent());
        $accept = !$event->isKeptOpen();

        $this->connection?->send(['type' => 'close-reply', 'accept' => $accept]);
        if ($accept) {
            $this->tui->stop();
        }
    }
}
