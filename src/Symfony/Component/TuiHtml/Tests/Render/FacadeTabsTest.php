<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Event\TabChangeEvent;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\TabPosition;
use Symfony\Component\Tui\Widget\TabsWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

/**
 * Native tabs are a TabsWidget, each of its tabs an HtmlView mounted in it.
 */
class FacadeTabsTest extends TestCase
{
    public function testNativeTabChromeKeepsCoreHtmlBodyLayoutInAllPositions()
    {
        $chrome = [
            'top' => [[3, 0], ['╭───────╮╭────────╮', '│ First ││ Second │', '┘       └┴────────┴─────────────────────', 'First body']],
            'bottom' => [[0, 0], ['First body', '┐       ┌┬────────┬─────────────────────', '│ First ││ Second │', '╰───────╯╰────────╯']],
            'left' => [[1, 10], ['╭───────────────────────────────────────', '│ First   First body', '╰────────┐', '╭────────┤', '│ Second │', '╰────────┴──────────────────────────────']],
            'right' => [
                [1, 0],
                [
                    '───────────────────────────────────────╮',
                    'First body                      First  │',
                    '                              ┌────────╯',
                    '                              ├────────╮',
                    '                              │ Second │',
                    '──────────────────────────────┴────────╯',
                ],
            ],
        ];
        $body = '<style>p{margin:0;color:green}</style><p>First <b>body</b></p>';
        // The body alone, at the origin of the screen
        [, $alone] = self::screen(static function (Tui $tui) use ($body): void {
            new HtmlBuilder()->build($body)->mount($tui);
        });
        foreach ($chrome as $position => [[$row, $column], $lines]) {
            [$text, $cells] = self::screen(static function (Tui $tui) use ($position, $body): void {
                $tabs = new TabsWidget([], TabPosition::from($position));
                $tui->add($tabs);
                $builder = new HtmlBuilder();
                $first = $builder->build($body);
                $first->getRoot()->setLabel('First');
                $second = $builder->build('<style>p{margin:0;color:green}</style>Second body');
                $second->getRoot()->setLabel('Second');
                $first->mount($tui, $tabs);
                $second->mount($tui, $tabs);
            });
            $this->assertSame($lines, $text, $position);
            // Its cells, at the origin of the content of the chrome: CSS green, bold body
            for ($offset = 0; $offset < 10; ++$offset) {
                $this->assertSame($alone[0][$offset] ?? null, $cells[$row][$column + $offset] ?? null, $position.' '.$offset);
            }
            $this->assertSame([0, 128, 0], $cells[$row][$column][1], 'Like Chrome, green is #008000.');
        }
    }

    public function testBodyLinksAndNestedFramesUseTheChromeContentOrigin()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 15));
        $tabs = new TabsWidget([], TabPosition::Left);
        $tui->add($tabs);
        $view = new HtmlBuilder()->build('<p id="link" style="margin:0"><a href="/target">Link</a></p><iframe style="width:15ch;height:4lh" srcdoc="&lt;input id=inner&gt;"></iframe>');
        $view->getRoot()->setLabel('First');
        $view->mount($tui, $tabs);
        $tui->start();
        try {
            $tui->processRender();
            $link = $view->querySelector('a');
            [$row, $column] = self::find($view, $link);
            $this->assertGreaterThan(0, $column);
            // The link drawn there, under the pointer: a relative address is not a terminal hyperlink
            $this->assertSame('pointer', $view->getCursorAt($row, $column));
            $frame = $view->querySelector('iframe');
            $inner = $view->getSession()->getEmbeddedSession($frame);
            $this->assertNotNull($inner);
            $field = $inner->getDocument()->getElementById('inner');
            $this->assertNotSame([], $inner->render()->getBounds($field));
            [$fieldRow, $fieldColumn] = self::find($view, $frame);
            $this->assertGreaterThan($row, $fieldRow);
            $this->assertGreaterThanOrEqual($column, $fieldColumn, 'The frame, at the content origin of the chrome too.');
            $this->assertSame($frame, $view->getElementAt($fieldRow, $fieldColumn));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testActiveBodyUsesTheActualNativeFocusEventsAndLifecycle()
    {
        $builder = new HtmlBuilder();
        $one = $builder->build('<input id="first">');
        $one->getRoot()->setLabel('First');
        $two = $builder->build('<input id="second">');
        $two->getRoot()->setLabel('Second');
        $tabs = new TabsWidget();
        $first = $one->getById('first');
        $second = $two->getById('second');
        $changes = $switches = [];
        $two->getSession()->on('input', static function ($event) use (&$changes): void { $changes[] = $event->target; }, $second);
        $tabs->on(TabChangeEvent::class, static function ($event) use (&$switches): void { $switches[] = $event->getTarget(); });
        $tui = new Tui(null, new VirtualTerminal(40, 15));
        $tui->add($tabs);
        $one->mount($tui, $tabs);
        $two->mount($tui, $tabs);
        $tui->start();
        try {
            $tui->processRender();
            $this->assertNotNull($tui->getWidgetRect($one->getRoot()));
            $this->assertNull($tui->getWidgetRect($two->getRoot()));
            $tui->setFocus($tabs);
            $tui->handleInput("\x1b[C");
            $tui->processRender();
            $this->assertSame([$tabs], $switches);
            $this->assertNull($one->getRoot()->getContext());
            $this->assertNotNull($two->getRoot()->getContext());
            $this->assertNotNull($tui->getWidgetRect($two->getRoot()));
            $tui->setFocus($two->getRoot());
            $this->assertSame($second, $two->getSession()->getFocusedElement());
            $tui->handleInput('x');
            $tui->processRender();
            $this->assertSame([$second], $changes);
            $this->assertSame('x', $two->getSession()->getValue($second));
            $this->assertSame($two->getRoot(), $tui->getFocus());
        } finally {
            $tui->remove($tabs);
            $tui->stop();
        }
        $this->assertNull($two->getRoot()->getContext());
        $tui->add($tabs);
        $tui->start();
        try {
            $tui->processRender();
            $this->assertSame(1, $tabs->getActiveTabIndex());
            $this->assertNotNull($tui->getWidgetRect($two->getRoot()));
            $this->assertSame('x', $two->getSession()->getValue($second));
            $this->assertSame($first, $one->getById('first'));
        } finally {
            $tui->remove($tabs);
            $tui->stop();
        }
    }

    /**
     * @return array{list<string>, array} The lines drawn and the cells, foreground [229, 229, 229] on black
     */
    private static function screen(\Closure $mount): array
    {
        $terminal = new VirtualTerminal(40, 15);
        $tui = new Tui(null, $terminal);
        $mount($tui);
        $tui->start();
        $tui->setFocus(null);
        $tui->processRender();
        $output = $terminal->getOutput();
        $tui->stop();
        $screen = new ScreenBuffer(40, 15);
        $screen->write($output);
        $lines = \array_map('rtrim', explode("\n", $screen->getScreen()));
        while ($lines && '' === $lines[array_key_last($lines)]) {
            array_pop($lines);
        }

        return [$lines, TerminalCellSnapshot::normalize(str_replace("\x1b[", '⟨', $screen->getStyledScreen()), 40, 15, [229, 229, 229], [0, 0, 0])];
    }

    /**
     * @return array{int, int} The first screen cell of the element
     */
    private static function find(HtmlView $view, \Dom\Element $element): array
    {
        for ($row = 0; $row < 15; ++$row) {
            for ($column = 0; $column < 40; ++$column) {
                if ($element === $view->getElementAt($row, $column)) {
                    return [$row, $column];
                }
            }
        }
        self::fail('The element is not drawn.');
    }
}
