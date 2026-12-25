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
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Tests\Fixtures\LayoutWork;

final class TableLayoutTest extends TestCase
{
    public function testAHugeColspanIsClampedToTheRoom()
    {
        $view = self::table(str_repeat('<tr><td colspan="1000" rowspan="1000">x</td><td>y</td></tr>', 50));
        // The first cell takes the 1000 columns a table may have, down all its rows: no room for the others, not a grid past them
        $result = $view->getSession()->render();
        $this->assertCount(1, array_filter(iterator_to_array($view->getDocument()->querySelectorAll('td')), static fn (\Dom\Element $cell): bool => [] !== $result->getBounds($cell)));
        // The columns probed to place the cells, each of the few times the table is measured: at most the 1000 of a row
        $this->assertLessThanOrEqual(8 * 50 * 1000, LayoutWork::of($view)->tableProbes);
        // ...and one per cell, not one per column past it
        $this->assertLessThanOrEqual(8 * 50, LayoutWork::of(self::table(str_repeat('<tr><td>x</td></tr>', 50)))->tableProbes);
        $this->assertLessThanOrEqual(8 * 1000, LayoutWork::of(self::table(str_repeat('<tr>'.str_repeat('<td>x</td>', 20).'</tr>', 50)))->tableProbes);
    }

    private static function table(string $rows): HtmlView
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build('<table>'.$rows.'</table>')->mount($tui);
        $tui->start();
        $tui->processRender();
        self::assertNotNull($tui->getWidgetRect($view->getRoot()));

        return $view;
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
