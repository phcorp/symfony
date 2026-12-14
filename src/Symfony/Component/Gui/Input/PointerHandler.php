<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Input;

use Symfony\Component\Gui\Event\ContextMenuEvent;
use Symfony\Component\Gui\Event\ContextMenuItem;
use Symfony\Component\Gui\Event\PointerEvent;
use Symfony\Component\Gui\Protocol\HostConnection;
use Symfony\Component\Gui\Render\NativeRenderer;
use Symfony\Component\Tui\Tui;

/**
 * What the mouse does on the canvases of a window, from a host with the pointer capability: a PointerEvent, and the
 * context menu its listeners fill for the right button, with a host that shows one.
 *
 * @internal
 */
final class PointerHandler
{
    /** @var list<ContextMenuItem> The items of the context menu shown last, the id of each "<menu>:<its position from 1>" */
    private array $menu = [];
    /** The number of the context menu shown last, in the ids of its items: a select from another one does nothing */
    private int $menuNumber = 0;

    /**
     * @param Tui $tui A Tui drawn by a native renderer
     */
    public function __construct(
        private readonly Tui $tui,
        private readonly HostConnection $connection,
    ) {
    }

    /**
     * @param array<string, mixed> $message
     */
    public function handle(array $message): void
    {
        if (!\is_int($message['node'] ?? null) || !\is_int($message['row'] ?? null) || !\is_int($message['column'] ?? null)
            || !\in_array($action = $message['action'] ?? null, ['press', 'release', 'move', 'leave', 'wheel'], true)) {
            return;
        }
        $button = \in_array($message['button'] ?? null, ['left', 'middle', 'right'], true) ? $message['button'] : null;
        $renderer = $this->tui->getRenderer();
        \assert($renderer instanceof NativeRenderer);
        $widget = $renderer->getWidget($message['node']);
        $modifiers = array_values(array_filter((array) ($message['modifiers'] ?? []), \is_string(...)));
        $event = new PointerEvent($widget, $action, $message['row'], $message['column'], $button, $modifiers, (int) ($message['rows'] ?? 0), (int) ($message['columns'] ?? 0));
        $opensMenu = 'press' === $action && 'right' === $button;
        // The menu shown before is not anymore, whatever this press shows
        if ($opensMenu) {
            $this->menu = [];
        }
        $this->tui->getEventDispatcher()->dispatch($event);
        if ($opensMenu && !$event->isPropagationStopped() && $this->connection->hasCapability('contextmenu')) {
            $menu = new ContextMenuEvent($widget, $message['row'], $message['column'], []);
            $this->tui->getEventDispatcher()->dispatch($menu);
            $this->openContextMenu($message['node'], $menu);
        }
    }

    /**
     * The item of the context menu shown last the user chose (contextmenu-select): what it does.
     *
     * @param array<string, mixed> $message
     */
    public function select(array $message): void
    {
        // An item of another menu, which the host still showed: nothing
        if (!\is_string($id = $message['id'] ?? null) || !preg_match('/^(\d+):(\d+)$/', $id, $m) || (int) $m[1] !== $this->menuNumber) {
            return;
        }
        $item = $this->menu[(int) $m[2] - 1] ?? null;
        $this->menu = [];
        if (null !== $action = $item?->isEnabled() ? $item->getAction() : null) {
            $action();
            $this->tui->requestRender();
        }
    }

    private function openContextMenu(int $node, ContextMenuEvent $event): void
    {
        ++$this->menuNumber;
        $sent = [];
        foreach ($event->getItems() as $item) {
            if ($item->isSeparator()) {
                $sent[] = ['separator' => true];
                continue;
            }
            $this->menu[] = $item;
            $sent[] = ['id' => $this->menuNumber.':'.\count($this->menu), 'label' => $item->getLabel()] + ($item->isEnabled() ? [] : ['enabled' => false]) + (null !== $item->getRole() ? ['role' => $item->getRole()] : []);
        }
        if ($this->menu) {
            $this->connection->send(['type' => 'contextmenu', 'node' => $node, 'row' => $event->getRow(), 'column' => $event->getColumn(), 'items' => $sent]);
        }
    }
}
