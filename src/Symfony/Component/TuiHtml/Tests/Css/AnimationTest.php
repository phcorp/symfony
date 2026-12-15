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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class AnimationTest extends TestCase
{
    public function testATranslationMovesThroughTheCellsBetween()
    {
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build('<style>html,body,p{margin:0}p { translate: 0 0; transition: translate 1s linear } p.moved { translate: 8ch 0 }</style><p id="p">text</p>');
        $view->mount($tui);
        $tui->start();
        try {
            $screen = new ScreenBuffer(20, 4);
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            $this->assertSame('text', rtrim(explode("\n", $screen->getScreen())[0]));
            $p = $view->getById('p');
            $p->setAttribute('class', 'moved');
            $view->getSession()->invalidate();
            $tui->processRender();
            $view->getSession()->advance(.5);
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            $this->assertSame('    text', rtrim(explode("\n", $screen->getScreen())[0]));
            $this->assertSame($p, $view->getSession()->render()->getElementAt(36, 8));
        } finally {
            $tui->stop();
        }
    }

    public function testThePageMountedNextOfTheSameBuilderKeepsItsAnimationsDrawn()
    {
        $builder = new HtmlBuilder();
        $tui = new Tui(null, new VirtualTerminal(40, 5));
        $tui->start();
        try {
            $page = '<style>@keyframes pulse { from { color: #ff0000 } to { color: #0000ff } } p { animation: pulse 1s infinite }</style><p>%s</p>';
            $first = $builder->build(\sprintf($page, 'A'))->mount($tui);
            $tui->processRender();
            $first->unmount();
            $this->assertNull((new \ReflectionProperty(Tui::class, 'tickScheduler'))->getValue($tui)->getNextDelay());
            $builder->build(\sprintf($page, 'B'))->mount($tui);
            $tui->processRender();
            $this->assertNotNull((new \ReflectionProperty(Tui::class, 'tickScheduler'))->getValue($tui)->getNextDelay());
        } finally {
            $tui->stop();
        }
    }

    public function testABuilderMountedOnTwoTuisDrawsTheAnimationsOfBoth()
    {
        $builder = new HtmlBuilder();
        $page = '<style>@keyframes pulse { from { color: #ff0000 } to { color: #0000ff } } p { animation: pulse 1s infinite }</style><p>%s</p>';
        $first = new Tui(null, new VirtualTerminal(40, 5));
        $second = new Tui(null, new VirtualTerminal(40, 5));
        try {
            $first->start();
            $builder->build(\sprintf($page, 'A'))->mount($first);
            $first->processRender();
            $second->start();
            $builder->build(\sprintf($page, 'B'))->mount($second);
            $second->processRender();
            foreach ([$first, $second] as $tui) {
                $this->assertNotNull((new \ReflectionProperty(Tui::class, 'tickScheduler'))->getValue($tui)->getNextDelay());
            }
            $first->stop();
            $this->assertNotNull((new \ReflectionProperty(Tui::class, 'tickScheduler'))->getValue($second)->getNextDelay());
        } finally {
            $first->stop();
            $second->stop();
        }
    }
}
