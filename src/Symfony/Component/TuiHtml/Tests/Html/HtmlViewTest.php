<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class HtmlViewTest extends TestCase
{
    public function testGetByIdAndQuerySelector()
    {
        $view = (new HtmlBuilder())->build('<main><p id="a" class="item">a</p><section><p class="item">b</p></section></main>');
        $this->assertSame('a', $view->getById('a')->textContent);
        $this->assertSame('a', $view->querySelector('.item')->textContent);
        $this->assertSame(['a', 'b'], array_map(static fn ($w) => $w->textContent, $view->querySelectorAll('main .item')));
        $this->assertSame('b', $view->querySelector('section > p')->textContent);
        $this->assertNull($view->querySelector('h1'));
    }

    public function testGetByIdThrows()
    {
        $this->expectException(\InvalidArgumentException::class);
        (new HtmlBuilder())->build('<p>a</p>')->getById('nope');
    }

    public function testEmptyDocumentOwnsOneNativeWrapper()
    {
        $view = (new HtmlBuilder())->build('');
        $this->assertInstanceOf(DocumentWidget::class, $view->getRoot());
        $this->assertSame($view->getRoot(), $view->getRoot());
        $this->assertSame($view->getSession()->getDocument(), $view->getDocument());
    }

    public function testMountAddsTheWidgetsAndTheStyles()
    {
        $terminal = new VirtualTerminal(40, 5);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build('<style>p { font-weight: bold }</style><p id="p">Hello</p>');
        $view->getRoot()->setId('document');
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        $screen = new ScreenBuffer(40, 5);
        $screen->write($terminal->getOutput());
        $this->assertSame($view->getRoot(), $tui->getById('document'));
        $this->assertSame('p', $view->getById('p')->localName);
        $this->assertMatchesRegularExpression('/\x1b\[(?:\d+;)*1(?:;\d+)*mHello/', $screen->getStyledScreen());
    }

    public function testTheTitleOfTheDocumentIsTheOneOfTheTerminal()
    {
        $terminal = new VirtualTerminal(40, 5);
        $view = (new HtmlBuilder())->build("<!DOCTYPE html><html><head><title>  Release\n notes \x1b[2J</title></head><body><p>x</p></body></html>");
        $view->mount(new Tui(null, $terminal));
        $this->assertSame("Release notes \x1b[2J", $view->getDocument()->title);
        $this->assertStringContainsString("\x1b]0;Release notes [2J\x07", $terminal->getOutput(), 'Control characters are stripped.');
    }

    public function testTheTitleOfTheTerminalBeforeIsPutBackWhenTheViewIsUnmounted()
    {
        $terminal = new VirtualTerminal(40, 5);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build('<title>Page</title><p>x</p>')->mount($tui);
        $this->assertStringContainsString("\x1b[22;0t\x1b]0;Page\x07", $terminal->consumeOutput(), 'Saved, then set.');
        $view->unmount();
        $output = $terminal->consumeOutput();
        $this->assertStringContainsString("\x1b]0;\x07\x1b[23;0t", $output, 'Cleared, then put back where the terminal keeps it.');
    }

    public function testAViewMountedInAContainerKeepsTheTitleOfTheTerminal()
    {
        $terminal = new VirtualTerminal(40, 5);
        $tui = new Tui(null, $terminal);
        $tui->add($container = new ContainerWidget());
        (new HtmlBuilder())->build('<title>Part</title><p>x</p>')->mount($tui, $container);
        $this->assertStringNotContainsString("\x1b]0;", $terminal->getOutput());
    }

    public function testFocusOrderFollowsTabIndex()
    {
        [$tui, $view] = $this->mount(<<<'HTML'
            <input id="a" aria-label="a">
            <input id="b" aria-label="b" tabindex="2">
            <input id="c" aria-label="c" tabindex="-1">
            <input id="d" aria-label="d" tabindex="1">
            <input id="e" aria-label="e" disabled>
            <input id="f" aria-label="f" tabindex="0">
            HTML);
        $this->assertNull($tui->getFocus(), 'Without autofocus, nothing has the focus, like browsers.');
        $order = [];
        $tui->handleInput("\x1b[17~");
        $this->assertSame('d', $view->getSession()->getFocusedElement()?->id, 'The first Tab focuses the first widget of the cycle: the lowest positive tabindex.');
        for ($i = 0; $i < 5; ++$i) {
            $tui->handleInput("\x1b[17~");
            $order[] = $view->getSession()->getFocusedElement()?->id;
        }
        $this->assertSame(['b', 'a', 'f', 'd', 'b'], $order, 'Positive tab indexes first, then document order; disabled and negative ones are skipped.');
        $view->getSession()->focus($view->getById('c'));
        $this->assertSame('c', $view->getSession()->getFocusedElement()?->id, 'A negative tabindex can still be focused programmatically.');
    }

    public function testAutofocus()
    {
        [$tui, $view] = $this->mount('<input id="a" aria-label="a"><input id="b" aria-label="b" autofocus><input id="c" aria-label="c" autofocus>');
        $view->getSession()->render();
        $this->assertSame('b', $view->getSession()->getFocusedElement()?->id, 'The first autofocus wins.');
    }

    public function testAccessKey()
    {
        [$tui, $view] = $this->mount('<input id="a" aria-label="a"><input id="b" aria-label="b" accesskey="S">');
        $this->assertNull($tui->getFocus());
        $tui->handleInput("\x1bs");
        $this->assertSame('b', $view->getSession()->getFocusedElement()?->id);
        $this->assertSame('', $view->getSession()->getValue($view->getById('b')), 'The key does not reach the input.');
        $tui->handleInput("\x1bx");
        $this->assertSame('b', $view->getSession()->getFocusedElement()?->id);
    }

    public function testDuplicateAccessKeyKeepsTheFirstEligibleElement()
    {
        $view = (new HtmlBuilder())->build('<input id="a" aria-label="a" accesskey="s"><input id="b" aria-label="b" accesskey="s">');
        $tui = new Tui(null, new VirtualTerminal(40, 5));
        $view->mount($tui);
        $view->getSession()->focus($view->getById('b'));
        $tui->handleInput("\x1bs");
        $this->assertSame('a', $view->getSession()->getFocusedElement()?->id, 'The first element keeps the key.');
    }

    public function testTheFirstFrameAppliesAutofocusOnlyWhenRequested()
    {
        $view = (new HtmlBuilder())->build('<input id="a" aria-label="a" autofocus>');
        $view->getSession()->render();
        $this->assertSame($view->getById('a'), $view->getSession()->getFocusedElement());
        $plain = (new HtmlBuilder())->build('<p>a</p>');
        $plain->getSession()->render();
        $this->assertNull($plain->getSession()->getFocusedElement());
    }

    private function mount(string $html): array
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build($html);
        $view->mount($tui);

        return [$tui, $view];
    }
}
