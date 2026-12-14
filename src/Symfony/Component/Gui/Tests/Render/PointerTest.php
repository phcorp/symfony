<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Gui\Application;
use Symfony\Component\Gui\Event\ContextMenuEvent;
use Symfony\Component\Gui\Event\ContextMenuItem;
use Symfony\Component\Gui\Event\PointerEvent;
use Symfony\Component\Gui\Tests\Fixtures\HostStub;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;

/**
 * What the mouse does on a canvas, from a host with the pointer capability.
 */
class PointerTest extends TestCase
{
    private HostStub $host;
    private Tui $tui;
    private PointerTestWidget $widget;
    private int $node;

    protected function setUp(): void
    {
        $this->start(['pointer', 'contextmenu']);
    }

    protected function tearDown(): void
    {
        $this->tui->stop();
    }

    public function testACanvasGetsPointerEvents()
    {
        $events = [];
        $this->tui->addListener(static function (PointerEvent $event) use (&$events): void {
            $events[] = [$event->getAction(), $event->getRow(), $event->getColumn(), $event->getButton(), $event->getWidget(), $event->getScrollRows()];
        });

        $this->pointer('press', 1, 2, 'left');
        $this->pointer('wheel', 1, 2, rows: 3);
        $this->pointer('leave', 0, 0);

        $this->assertSame([['press', 1, 2, 'left', $this->widget, 0], ['wheel', 1, 2, null, $this->widget, 3], ['leave', 0, 0, null, $this->widget, 0]], $events, 'The cell in the canvas, and its widget');
    }

    public function testAMessageThatDoesNotFollowTheProtocolIsIgnored()
    {
        $events = 0;
        $this->tui->addListener(static function (PointerEvent $event) use (&$events): void {
            ++$events;
        });

        $this->host->send(['type' => 'pointer', 'node' => $this->node, 'action' => 'press', 'row' => 'x', 'column' => null, 'button' => 'left', 'modifiers' => []]);
        $this->host->send(['type' => 'pointer', 'node' => $this->node, 'action' => 'fly', 'row' => 0, 'column' => 0, 'button' => null, 'modifiers' => []]);

        $this->assertSame(0, $events);
    }

    public function testTheListenersFillTheMenuOfTheRightButton()
    {
        $chosen = [];
        $this->tui->addListener(function (ContextMenuEvent $event) use (&$chosen): void {
            $this->assertSame($this->widget, $event->getWidget());
            $event->addItem(new ContextMenuItem('Inspect', static function () use (&$chosen): void {
                $chosen[] = 'inspect';
            }));
            $event->addItem(ContextMenuItem::separator());
            $event->addItem(new ContextMenuItem('Undo', static function () use (&$chosen): void {
                $chosen[] = 'undo';
            }, enabled: false));
        });

        $this->pointer('press', 1, 2, 'right');
        $menu = $this->sent('contextmenu')[0] ?? null;
        $this->assertSame([$this->node, 1, 2], [$menu['node'] ?? null, $menu['row'] ?? null, $menu['column'] ?? null]);
        $this->assertSame([['id' => '1:1', 'label' => 'Inspect'], ['separator' => true], ['id' => '1:2', 'label' => 'Undo', 'enabled' => false]], $menu['items'] ?? null);
        $this->host->send(['type' => 'contextmenu-select', 'id' => '1:2']);
        $this->assertSame([], $chosen, 'A disabled item does nothing');

        $this->pointer('press', 1, 2, 'right');
        $this->host->send(['type' => 'contextmenu-select', 'id' => '1:1']);
        $this->assertSame([], $chosen, 'An item of the menu before does nothing');
        $this->host->send(['type' => 'contextmenu-select', 'id' => '2:1']);
        $this->assertSame(['inspect'], $chosen);
        $this->host->send(['type' => 'contextmenu-select', 'id' => '2:1']);
        $this->assertSame(['inspect'], $chosen, 'A menu is chosen from once');
    }

    public function testNoMenuWithoutItems()
    {
        $this->pointer('press', 0, 0, 'right');
        $this->assertSame([], $this->sent('contextmenu'));

        $this->tui->addListener(static function (ContextMenuEvent $event): void {
            $event->addItem(ContextMenuItem::separator());
        });
        $this->pointer('press', 0, 0, 'right');
        $this->assertSame([], $this->sent('contextmenu'), 'Nor with separators only');
    }

    public function testTheItemsOfAMenuGoWithTheNextRightPress()
    {
        $chosen = 0;
        $stop = false;
        $this->tui->addListener(static function (ContextMenuEvent $event) use (&$chosen): void {
            $event->addItem(new ContextMenuItem('Choose', static function () use (&$chosen): void {
                ++$chosen;
            }));
        });
        $this->tui->addListener(static function (PointerEvent $event) use (&$stop): void {
            if ($stop) {
                $event->stopPropagation();
            }
        });

        $this->pointer('press', 0, 0, 'right');
        $this->assertCount(1, $this->sent('contextmenu'));
        $stop = true;
        $this->pointer('press', 0, 0, 'right');
        $this->assertSame([], $this->sent('contextmenu'), 'A press a listener stops shows no menu');
        $this->host->send(['type' => 'contextmenu-select', 'id' => '1:1']);

        $this->assertSame(0, $chosen);
    }

    public function testNoMenuForAHostThatShowsNone()
    {
        $this->tui->stop();
        $this->start(['pointer']);
        $asked = false;
        $this->tui->addListener(static function (ContextMenuEvent $event) use (&$asked): void {
            $asked = true;
            $event->addItem(new ContextMenuItem('Inspect'));
        });

        $this->pointer('press', 0, 0, 'right');

        $this->assertSame([], $this->sent('contextmenu'));
        $this->assertFalse($asked);
    }

    /**
     * The messages of a type the application sent since the last call.
     *
     * @return list<array<string, mixed>>
     */
    private function sent(string $type): array
    {
        return array_values(array_filter($this->host->receive(), static fn (array $m): bool => $type === $m['type']));
    }

    private function start(array $capabilities): void
    {
        $this->host = new HostStub(['capabilities' => $capabilities] + HostStub::HELLO);
        $this->tui = (new Application(connection: $this->host->connection))->getTui();
        $this->tui->add($this->widget = new PointerTestWidget());
        $this->tui->start();
        $this->tui->requestRender();
        $this->tui->processRender();
        $this->host->receive();
        $this->node = $this->host->find('canvas');
    }

    private function pointer(string $action, int $row, int $column, ?string $button = null, int $rows = 0): void
    {
        $this->host->send(['type' => 'pointer', 'node' => $this->node, 'action' => $action, 'row' => $row, 'column' => $column, 'button' => $button, 'modifiers' => []] + ('wheel' === $action ? ['rows' => $rows, 'columns' => 0] : []));
    }
}

class PointerTestWidget extends AbstractWidget
{
    public function render(RenderContext $context): array
    {
        return ['Drawn', 'by hand'];
    }
}
