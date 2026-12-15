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
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class DocumentRendererLifecycleTest extends TestCase
{
    public function testNativeRendererSwitchKeepsDocumentStylesAndSource()
    {
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $first = $tui->getRenderer();
        $view = (new HtmlBuilder())->build('<style>p { color: red }</style><p id="text">x</p>')->mount($tui);
        $owner = $view->getById('text');
        $source = $view->getDocument()->saveHtml();
        $first->renderWidgetLines($view->getRoot(), new RenderContext(20, 5));
        $before = $view->getSession()->render();
        $this->assertSame('red', $before->getComputedStyle($owner)['color']);
        $tui->setRenderer($second = new Renderer());
        $tui->start();
        try {
            $tui->processRender();
            $this->assertNotNull($second->getWidgetRect($view->getRoot()));
            $this->assertSame('red', $view->getSession()->render()->getComputedStyle($owner)['color']);
            $this->assertSame($owner, $view->getById('text'));
            $this->assertSame($source, $view->getDocument()->saveHtml());
            $view->unmount();
            $this->assertNull($view->getRoot()->getContext());
            $this->assertNull($view->getRoot()->getParent());
            $this->assertSame($owner, $view->getById('text'));
            $this->assertNotNull($owner->parentElement);
            $this->assertSame('body', $owner->parentElement->localName);
            $this->assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testMountedDocumentNavigationUsesTheReplacementNativeRenderer()
    {
        $tui = new Tui(null, new VirtualTerminal(30, 5));
        $view = (new HtmlBuilder())->build('<p style="margin:0">Go <a id="link" href="#end">down</a></p><div style="height:160px"></div><p id="end">End</p>')->mount($tui);
        $tui->setRenderer(new Renderer());
        $tui->start();
        try {
            $tui->processRender();
            $bounds = $view->getSession()->render()->getBounds($view->getById('link'))[0];
            $row = (int) floor($bounds->y / 16);
            $column = (int) floor($bounds->x / 8);
            $this->assertSame($view->getById('link'), $view->getRoot()->handlePointerAt($row, $column));
            $view->getRoot()->handlePointerAt($row, $column, true);
            $this->assertSame($view->getById('end'), $view->getSession()->getTarget());
            $this->assertSame($view->getRoot(), $tui->getFocus());
            $tui->processRender();
            $this->assertNotNull($tui->getWidgetRect($view->getRoot()));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testStoppingRestoresTheTerminalCursorColor()
    {
        $terminal = new VirtualTerminal(20, 5);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build('<input id="field" style="caret-color: #123456">')->mount($tui);
        $tui->start();
        try {
            $view->getSession()->focus($view->getById('field'));
            $tui->processRender();
            $this->assertStringContainsString("\x1b]12;#123456\x07", $terminal->consumeOutput());
            $tui->stop();
            $this->assertStringContainsString("\x1b]112\x07", $terminal->consumeOutput());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testMediaPreferencesRequestAnotherNativeFrame()
    {
        $tui = new Tui(null, $terminal = new VirtualTerminal(20, 5));
        $view = (new HtmlBuilder())->build('<style>@media (prefers-color-scheme: dark) { p { display: none } }</style><p id="text">visible</p>');
        $view->getRoot()->setMediaContext((new MediaContext())->withColorScheme(ColorScheme::Light));
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $this->assertNotEmpty($view->getSession()->render()->getBounds($view->getById('text')));
            $terminal->consumeOutput();
            $view->getRoot()->setMediaContext((new MediaContext())->withColorScheme(ColorScheme::Dark));
            $tui->processRender();
            $this->assertSame([], $view->getSession()->render()->getBounds($view->getById('text')));
            $this->assertNotSame('', $terminal->consumeOutput());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
