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
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class NativeDocumentPolicyTest extends TestCase
{
    public function testStandardNamedGradientColorsMatchExplicitRgb()
    {
        foreach (['red', 'rgb(255,0,0)', '#ff0000'] as $color) {
            $view = new HtmlBuilder()->build('<div style="width:4ch;height:1;background:linear-gradient('.$color.','.$color.')"></div>');
            $view->getRoot()->setMediaContext(new MediaContext());
            $outer = new ContainerWidget();
            $outer->add($view->getRoot());
            $lines = new Renderer()->renderFrame($outer, 10, 3)->toArray();
            $operations = $view->getSession()->render()->getDisplayList()->getOperations();
            $gradient = array_values(array_filter($operations, static fn (array $op): bool => 'gradient' === $op['type']))[0];
            $this->assertSame([[1.0, 0.0, 0.0], 1.0], $gradient['gradient']['stops'][0][0]);
            $this->assertSame([[1.0, 0.0, 0.0], 1.0], $gradient['gradient']['stops'][1][0]);
            $cells = TerminalCellSnapshot::normalize(implode("\r\n", $lines), 10, 3);
            $this->assertSame([255, 0, 0], $cells[0][0][2]);
        }
    }

    public function testTerminalBorderBoxDefaultRemainsBelowAuthoredBoxSizing()
    {
        foreach (['' => 80.0, 'box-sizing:content-box' => 112.0, 'box-sizing:inherit' => 112.0] as $declaration => $width) {
            $view = new HtmlBuilder()->build('<style>body{box-sizing:content-box}p{margin:0;width:10ch;padding:0 2ch;'.$declaration.'}</style><p id="p">A</p>');
            $outer = new ContainerWidget();
            $outer->add($view->getRoot());
            new Renderer()->renderFrame($outer, 20, 5);
            $this->assertSame($width, $view->getSession()->render()->getBounds($view->getById('p'))[0]->width, $declaration);
        }
    }

    public function testPopoverKeyboardInputKeepsItsInvokerAsDocumentAnchor()
    {
        $view = new HtmlBuilder()->build('<style>*{margin:0}button{margin-left:3ch;margin-top:2lh}#popup{inset:auto;margin:0;width:6ch;height:1lh;position-area:bottom span-right}</style><button id="show" popovertarget="popup">Show</button><div id="popup" popover>Menu</div>');
        $tui = new Tui(null, new VirtualTerminal(30, 12));
        $view->mount($tui);
        $session = $view->getSession();
        $button = $view->getById('show');
        $popup = $view->getById('popup');
        try {
            $tui->start();
            $tui->processRender();
            $this->assertSame([], $session->render()->getBounds($popup));
            $session->focus($button);
            $tui->setFocus($view->getRoot());
            $tui->handleInput("\r");
            $tui->processRender();
            $result = $session->render();
            $anchorBounds = $result->getBounds($button)[0] ?? null;
            $popupBounds = $result->getBounds($popup)[0] ?? null;
            $this->assertNotNull($anchorBounds);
            $this->assertNotNull($popupBounds);
            $this->assertSame($anchorBounds->x, $popupBounds->x);
            $this->assertSame($anchorBounds->y + $anchorBounds->height, $popupBounds->y);
            $this->assertSame($button, $view->getById('show'));
            $this->assertSame($popup, $view->getById('popup'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testAuthorWrappingAndWhitespaceOverrideTheTerminalUaPolicy()
    {
        foreach (['overflow-wrap:normal', 'white-space:nowrap', 'white-space:pre'] as $css) {
            $view = new HtmlBuilder()->build('<p id="p" style="margin:0;max-width:8ch;'.$css.'">abcdefghijklmnop</p>');
            $view->getRoot()->setMediaContext(new MediaContext());
            $outer = new ContainerWidget();
            $outer->add($view->getRoot());
            $lines = new Renderer()->renderFrame($outer, 20, 6)->toArray();
            $cells = TerminalCellSnapshot::normalize(implode("\r\n", $lines), 20, 6, [229, 229, 229], [0, 0, 0]);
            $this->assertSame('abcdefghijklmnop', implode('', array_column($cells[0], 0)), $css);
            $this->assertCount(1, $cells, $css);
        }
    }
}
