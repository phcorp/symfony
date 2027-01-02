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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class NativeInlineFlowTest extends TestCase
{
    public function testAuthoredVerticalAlignmentOverridesTheGeneratedRowDefault()
    {
        $view = (new HtmlBuilder())->build('<p style="margin:0">Label <textarea id="field" rows="3" style="width:6ch;vertical-align:top">AB</textarea></p>');
        $outer = new \Symfony\Component\Tui\Widget\ContainerWidget();
        $outer->add($view->getRoot());
        new Renderer()->renderFrame($outer, 40, 10);
        $node = $view->getById('field');
        $this->assertSame('top', $view->getSession()->render()->getComputedStyle($node)['vertical-align']);
    }

    public function testTrueInlineProjectionKeepsTheActualInputFocusAndSourceIdentity()
    {
        $view = (new HtmlBuilder())->build('<p style="margin:0">Label <input id="field" style="width:6ch"></p>');
        $field = $view->getById('field');
        $changes = [];
        $view->getSession()->on('input', static function (DocumentEvent $event) use (&$changes): void { $changes[] = $event->target; }, $field);
        $tui = new Tui(null, new VirtualTerminal(30, 8));
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $node = $view->getById('field');
            $view->getSession()->focus($field);
            $tui->handleInput('x');
            $tui->processRender();
            $this->assertSame($view->getRoot(), $tui->getFocus());
            $this->assertSame($field, $view->getSession()->getFocusedElement());
            $this->assertSame([$field], $changes);
            $this->assertSame('x', $view->getSession()->getValue($field));
            $this->assertSame($node, $view->getById('field'));
            $this->assertSame(48.0, $view->getSession()->render()->getBounds($field)[0]->x);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
