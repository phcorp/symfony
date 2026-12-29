<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class DocumentCssRenderingTest extends TestCase
{
    private array $mounted = [];

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testStylesARenderedTree()
    {
        [$view, $tui, $terminal] = $this->mount('<style>.card { border: 1px solid; border-radius: 1px; padding: 0 1ch } .row { display: flex }</style><div class="card"><span>Title</span></div><div class="row"><span>A</span><span>B</span></div>', 40, 10);
        $lines = \array_map('rtrim', explode("\n", $this->render($tui, $terminal, 40, 10)->getScreen()));
        $this->assertSame('╭──────────────────────────────────────╮', $lines[0]);
        $this->assertSame('│ Title                                │', $lines[1]);
        $this->assertSame('AB', $lines[3]);
    }

    public function testColorScheme()
    {
        [$view, $tui, $terminal] = $this->mount('<style>p { color: light-dark(red, cyan) }</style><p id="p">Hi</p>', 40, 5);
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark));
        $screen = $this->render($tui, $terminal, 40, 5);
        $this->assertSame([0, 255, 255], TerminalCellSnapshot::normalize($screen->getStyledScreen(), 40, 5)[0][0][1]);
        $this->assertSame('#00ffff', $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Light));
        $screen = $this->render($tui, $terminal, 40, 5);
        $this->assertSame([255, 0, 0], TerminalCellSnapshot::normalize($screen->getStyledScreen(), 40, 5)[0][0][1]);
        $this->assertSame('#ff0000', $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
    }

    public function testResponsiveLayout()
    {
        [$view, $tui, $terminal] = $this->mount('<style>.panes { display: flex } @media (max-width: 80) { .panes { flex-direction: column } }</style><div class="panes"><p>Left</p><p>Right</p></div>', 140, 10);
        $wide = \array_map('rtrim', explode("\n", $this->render($tui, $terminal, 140, 10)->getScreen()));
        $this->assertStringContainsString('Left', $wide[0]);
        $this->assertStringContainsString('Right', $wide[0]);
        $terminal->simulateResize(60, 10);
        $narrow = \array_map('rtrim', explode("\n", $this->render($tui, $terminal, 60, 10)->getScreen()));
        $this->assertSame('Left', $narrow[0]);
        $this->assertSame('Right', $narrow[1]);
    }

    public function testForcedColorsKeepTheFocusCue()
    {
        [$view, $tui, $terminal] = $this->mount('<style>p { color: red } select::selected { color: green }</style><p>Hi</p><select autofocus aria-label="Pick"><option>A</option><option>B</option></select>', 40, 5, true);
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment(['NO_COLOR' => '1']));
        $screen = $this->render($tui, $terminal, 40, 5)->getStyledScreen();
        $this->assertStringNotContainsString("\x1b[31m", $screen);
        $this->assertStringNotContainsString("\x1b[32m", $screen);
        $this->assertStringContainsString('[ A', \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($screen));
        $cells = TerminalCellSnapshot::normalize($screen, 40, 5);
        $this->assertSame('4', $cells[1][0][3]);
        $this->assertSame('4', $cells[1][6][3]);
        $view->getSession()->focus(null);
        $screen = $this->render($tui, $terminal, 40, 5)->getStyledScreen();
        $this->assertSame('', TerminalCellSnapshot::normalize($screen, 40, 5)[1][0][3]);
    }

    public function testFocusWithinRestylesOnFocusChange()
    {
        [$view, $tui, $terminal] = $this->mount('<style>.box { border: 1px solid } .box:focus-within { border-style: double }</style><div class="box"><input id="input"></div><input id="other">', 30, 6);
        $view->getSession()->focus($view->getById('input'));
        $this->assertStringStartsWith('╔', $this->render($tui, $terminal, 30, 6)->getScreen());
        $view->getSession()->focus($view->getById('other'));
        $this->assertStringStartsWith('┌', $this->render($tui, $terminal, 30, 6)->getScreen());
    }

    private function mount(string $html, int $columns, int $rows, bool $defaults = false): array
    {
        $terminal = new VirtualTerminal($columns, $rows);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder($defaults ? null : new RenderingContext(640, 384, null, null, null, null, [], ''))->build('<!doctype html><style>html,body,p{margin:0;padding:0}</style>'.$html)->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();

        return [$view, $tui, $terminal];
    }

    private function render(Tui $tui, VirtualTerminal $terminal, int $columns, int $rows): ScreenBuffer
    {
        $terminal->clearOutput();
        $tui->requestRender(true);
        $tui->processRender();
        $screen = new ScreenBuffer($columns, $rows);
        $screen->write($terminal->getOutput());

        return $screen;
    }
}
