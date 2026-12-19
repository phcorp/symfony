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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Tests\Fixtures\CpuTime;

final class TableLayoutTest extends TestCase
{
    use CpuTime;

    public function testAHugeColspanIsClampedToTheRoom()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build('<table>'.str_repeat('<tr><td colspan="1000" rowspan="1000">x</td><td>y</td></tr>', 50).'</table>')->mount($tui);
        $start = self::cpuNow();
        $tui->start();
        $tui->processRender();
        $this->assertLessThan(1, self::cpuNow() - $start, 'Well under a second.');
        $this->assertNotNull($tui->getWidgetRect($view->getRoot()));
    }

    public function testTheRowsRealignWhenACellGrows()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build('<table>
            <tr><td id="a">a</td><td id="b">b</td></tr>
            <tr><td id="c">c</td><td id="d">d</td></tr>
        </table>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $column = static fn (string $id): int => (int) floor($view->getSession()->render()->getBounds($view->getById($id))[0]->x / 8);
        $this->assertSame([2, 2], [$column('b'), $column('d')]);
        $view->getById('c')->textContent = 'a longer cell';
        $view->getSession()->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([14, 14], [$column('b'), $column('d')], 'The first row, unchanged itself, follows the wider column.');
    }
}
