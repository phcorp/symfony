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

final class ContainerQueryTest extends TestCase
{
    public function testOneFrameIsEnoughAfterAResize()
    {
        $terminal = new VirtualTerminal(60, 10);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build('<style>
            main { container-type: inline-size }
            .card { display: flex; flex-direction: column }
            @container (min-width: 40ch) { .card { flex-direction: row } }
        </style><main><div class="card" id="card"><p>a</p><p>b</p></div></main>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $card = $view->getById('card');
        $this->assertNotNull($card);
        $style = static fn () => $view->getSession()->render()->getComputedStyle($card);
        $this->assertSame('row', $style()['flex-direction'], 'The first frame already applies the query.');
        $terminal->simulateResize(30, 10);
        $tui->processRender();
        $this->assertSame('column', $style()['flex-direction']);
        $tui->stop();
    }

    public function testWithoutContainerTheQueryDoesNotMatch()
    {
        $terminal = new VirtualTerminal(60, 10);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build('<style>@container (min-width: 1ch) { p { font-weight: bold } }</style><p id="p">a</p>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $p = $view->getById('p');
        $this->assertNotNull($p);
        $this->assertSame('400', $view->getSession()->render()->getComputedStyle($p)['font-weight']);
        $tui->stop();
    }
}
