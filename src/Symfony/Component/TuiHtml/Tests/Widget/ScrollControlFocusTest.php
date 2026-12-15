<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class ScrollControlFocusTest extends TestCase
{
    public function testOrdinaryInputAndButtonClicksStillTakeFocus()
    {
        foreach (['<input id="field" value="Ada">', '<button id="field">Go</button>'] as $html) {
            $view = new HtmlBuilder()->build($html);
            $tui = new Tui(null, new VirtualTerminal(40, 15));
            $view->mount($tui);
            try {
                $tui->start();
                $tui->setFocus(null);
                $tui->processRender();
                $field = $view->getById('field');
                $bounds = $view->getSession()->render()->getBounds($field)[0];
                $view->getRoot()->handlePointerAt((int) ($bounds->y / 16), (int) ($bounds->x / 8), true);
                $this->assertSame($view->getRoot(), $tui->getFocus());
                $this->assertSame($field, $view->getSession()->getFocusedElement());
            } finally {
                $view->unmount();
                $tui->stop();
            }
        }
    }

    public function testEnabledAndDisabledScrollControlsRetainExistingFocus()
    {
        foreach (['none', 'outside', 'source'] as $focus) {
            foreach (['up', 'down'] as $action) {
                $view = new HtmlBuilder()->build('<style>#s{height:4lh;overflow:auto}#s::scroll-button(up){content:"Up"}#s::scroll-button(down){content:"Down"}</style><div id="s">one<br>two<br>three<br>four<br>five<br>six<br>seven</div><input id="field" value="Ada">');
                $tui = new Tui(null, new VirtualTerminal(40, 15));
                $outside = new InputWidget();
                $tui->add($outside);
                $view->mount($tui);
                try {
                    $tui->start();
                    $tui->setFocus(null);
                    $tui->processRender();
                    $session = $view->getSession();
                    $field = $view->getById('field');
                    if ('outside' === $focus) {
                        $tui->setFocus($outside);
                    } elseif ('source' === $focus) {
                        $session->focus($field);
                        $tui->setFocus($view->getRoot());
                    }
                    $beforeNative = $tui->getFocus();
                    $beforeSource = $session->getFocusedElement();
                    $point = $this->controlPoint($view, $action);
                    $view->getRoot()->handlePointerAt(...[...$point, true]);
                    $this->assertSame($beforeNative, $tui->getFocus());
                    $this->assertSame($beforeSource, $session->getFocusedElement());
                    $this->assertSame('Ada', $session->getValue($field));
                    $this->assertSame($field, $view->getById('field'));
                } finally {
                    $view->unmount();
                    $tui->stop();
                }
            }
        }
    }

    public function testRemovingTheControlBetweenDownAndUpDoesNotStealFocus()
    {
        $view = new HtmlBuilder()->build('<style>#s{height:2lh;overflow:auto}#s::scroll-button(down){content:"Down"}</style><div id="s">one<br>two<br>three<br>four</div>');
        $tui = new Tui(null, new VirtualTerminal(40, 15));
        $outside = new InputWidget();
        $tui->add($outside);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $tui->setFocus($outside);
            [$row, $column] = $this->controlPoint($view, 'down');
            $view->getRoot()->handlePointerGesture('down', $row, $column);
            $scroller = $view->getById('s');
            $scroller->remove();
            $view->getSession()->invalidate();
            $view->getRoot()->handlePointerGesture('up', $row, $column);
            $this->assertSame($outside, $tui->getFocus());
            $this->assertNull($view->getSession()->getFocusedElement());
            $this->assertSame([], $view->getSession()->render()->getBounds($scroller));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testLiveCallbackCannotLeaveARevokedControlFocusWitness()
    {
        $view = new HtmlBuilder()->build('<style>#s{height:2lh;overflow:auto}#s::scroll-button(down){content:"Down"}</style><div id="s">one<br>two<br>three<br>four</div><div id="live" aria-live="polite">before</div>');
        $tui = new Tui(null, new VirtualTerminal(40, 15));
        $outside = new InputWidget();
        $tui->add($outside);
        $view->mount($tui);
        $unsubscribe = null;
        try {
            $tui->start();
            $tui->processRender();
            $tui->setFocus($outside);
            [$row, $column] = $this->controlPoint($view, 'down');
            $session = $view->getSession();
            $scroller = $view->getById('s');
            $calls = 0;
            $unsubscribe = $session->on('liveregionchange', static function (DocumentEvent $event) use ($session, $scroller, &$calls): void {
                ++$calls;
                $scroller->remove();
                $session->invalidate();
                $session->render();
            });
            $view->getById('live')->textContent = 'after';
            $session->invalidate();
            $view->getRoot()->handlePointerGesture('down', $row, $column);
            $this->assertSame(1, $calls);
            $this->assertFalse($session->containsElement($scroller));
            $this->assertSame($view->getRoot(), $tui->getFocus());
            $this->assertNull($session->getFocusedElement());
        } finally {
            if (null !== $unsubscribe) {
                $unsubscribe();
            }
            $view->unmount();
            $tui->stop();
        }
    }

    public function testOutOfBoundsPointerBlursDocumentFocusAfterNativeEntry()
    {
        $view = new HtmlBuilder()->build('<input id="field" value="Ada">');
        $tui = new Tui(null, new VirtualTerminal(40, 15));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->setFocus(null);
            $tui->processRender();
            $view->getRoot()->handlePointerAt(-1, -1, true);
            $this->assertSame($view->getRoot(), $tui->getFocus());
            $this->assertNull($view->getSession()->getFocusedElement());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    private function controlPoint(\Symfony\Component\TuiHtml\Html\HtmlView $view, string $action): array
    {
        $session = $view->getSession();
        $scroller = $view->getById('s');
        $result = $session->render();
        for ($row = 0; $row < 15; ++$row) {
            for ($column = 0; $column < 40; ++$column) {
                $control = $result->getScrollControlAt($column * 8, $row * 16);
                if (null !== $control && $scroller === $control['element'] && $action === $control['action']) {
                    return [$row, $column];
                }
            }
        }
        $this->fail('The source scroll control must be painted.');
    }
}
