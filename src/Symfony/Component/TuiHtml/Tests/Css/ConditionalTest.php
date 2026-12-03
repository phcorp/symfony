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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class ConditionalTest extends TestCase
{
    public function testInStyleSheets()
    {
        $view = (new HtmlBuilder())->build(<<<'HTML'
            <style>
              .card { --variant: primary; padding-left: if(media(width < 50): 1ch; else: 4ch) }
              .card p { color: if(style(--variant: primary): blue; else: gray); background: if(supports(color: oklch(0.5 0.1 200)): green; else: red) }
              .card .other { color: if(style(--variant: secondary): red) }
              div { color: yellow }
            </style>
            <div class="card" id="card"><p id="p">a</p><div><p class="other" id="other">b</p></div></div>
            HTML);
        $terminal = new VirtualTerminal(80, 24);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        $result = $view->getSession()->render();
        $card = $view->getById('card');
        $paragraph = $view->getById('p');
        $this->assertSame('4ch', $result->getComputedStyle($card)['padding-left']);
        $this->assertSame(32.0, $result->getBounds($paragraph)[0]->x - $result->getBounds($card)[0]->x);
        $this->assertSame('blue', $result->getComputedStyle($paragraph)['color']);
        $this->assertSame('green', $result->getComputedStyle($paragraph)['background-color']);
        $this->assertSame('yellow', $result->getComputedStyle($view->getById('other'))['color']);
        $terminal->simulateResize(40, 24);
        $tui->processRender();
        $result = $view->getSession()->render();
        $this->assertSame('1ch', $result->getComputedStyle($card)['padding-left']);
        $this->assertSame(8.0, $result->getBounds($paragraph)[0]->x - $result->getBounds($card)[0]->x);
    }
}
