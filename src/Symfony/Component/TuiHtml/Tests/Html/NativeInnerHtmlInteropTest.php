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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class NativeInnerHtmlInteropTest extends TestCase
{
    public function testDocumentMutationDoesNotTraverseUnrelatedNativeApplicationTrees()
    {
        $view = new HtmlBuilder()->build('<details open><summary>S</summary><input aria-label="i"></details><button id="a">A</button><div id="slot"></div><p>tail</p><button id="z">Z</button>');
        $counting = static fn () => new class extends ContainerWidget {
            public int $calls = 0;

            public function all(): array
            {
                ++$this->calls;

                return parent::all();
            }
        };
        $tail = $counting();
        for ($i = 0; $i < 20; ++$i) {
            $tail->add(new TextWidget('paragraph '.$i));
        }
        $end = $counting();
        $end->add(new InputWidget());
        $end->add(new InputWidget());
        $tui = new Tui(null, new VirtualTerminal(60, 40));
        $view->mount($tui);
        $tui->add($tail);
        $tui->add($end);
        $tui->start();
        try {
            $tui->processRender();
            $tail->calls = $end->calls = 0;
            $view->getById('slot')->innerHTML = '<p>text</p><button id="b0">B</button>';
            $view->getSession()->render();
            $this->assertSame(0, $tail->calls);
            $view->getById('slot')->innerHTML = '<p>text</p><button id="b">B</button><button id="c">C</button>';
            $view->getSession()->render();
            $this->assertSame(0, $tail->calls);
            $this->assertSame(0, $end->calls);
            $view->getSession()->focus($view->getById('a'));
            $order = [];
            for ($i = 0; $i < 3; ++$i) {
                $view->getSession()->focusNext();
                $order[] = $view->getSession()->getFocusedElement()?->getAttribute('id');
            }
            $this->assertSame(['b', 'c', 'z'], $order);

            $view->unmount();
            $view = new HtmlBuilder()->build('<button id="a">A</button><details open id="d"><summary id="summary">S</summary><div id="slot"></div></details><button id="z">Z</button>');
            $view->mount($tui);
            $view->getById('slot')->innerHTML = '<button id="b">B</button>';
            $view->getSession()->render();
            $view->getSession()->focus($view->getById('a'));
            $order = [];
            for ($i = 0; $i < 3; ++$i) {
                $view->getSession()->focusNext();
                $order[] = $view->getSession()->getFocusedElement()?->getAttribute('id');
            }
            $this->assertSame(['summary', 'b', 'z'], $order);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testDocumentFocusAndNativeApplicationFocusKeepTheirTreeOrder()
    {
        $tui = new Tui(null, new VirtualTerminal(60, 20));
        $before = new ContainerWidget();
        $tui->add($before);
        $view = new HtmlBuilder()->build('<!doctype html><html><body><button id="a">A</button><div id="slot"></div><button id="z">Z</button></body></html>');
        $view->mount($tui);
        foreach (['x1', 'x2'] as $id) {
            $before->add(new InputWidget()->setId($id));
        }
        $tui->start();
        try {
            $tui->processRender();
            $view->getById('slot')->innerHTML = '<button id="b">B</button>';
            $tui->processRender();
            $tui->setFocus($view->getRoot());
            $view->getSession()->focus($view->getById('a'));
            $tui->handleInput("\t");
            $this->assertSame($view->getById('b'), $view->getSession()->getFocusedElement());
            $tui->handleInput("\t");
            $this->assertSame($view->getById('z'), $view->getSession()->getFocusedElement());
            $after = new ContainerWidget();
            $tui->add($after);
            $after->add(new InputWidget()->setId('y'));
            $view->getById('slot')->innerHTML = '<button id="c">C</button>';
            $tui->processRender();
            $tui->setFocus($view->getRoot());
            $view->getSession()->focus($view->getById('a'));
            $order = [];
            for ($i = 0; $i < 3; ++$i) {
                $tui->handleInput("\t");
                $order[] = $tui->getFocus() === $view->getRoot() ? $view->getSession()->getFocusedElement()?->getAttribute('id') : $tui->getFocus()?->getId();
            }
            $this->assertSame(['c', 'z', 'x1'], $order);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
