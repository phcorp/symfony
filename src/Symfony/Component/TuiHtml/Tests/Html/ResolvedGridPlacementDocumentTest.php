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
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class ResolvedGridPlacementDocumentTest extends TestCase
{
    public function testCoordinatesAndSpansRemainBounded()
    {
        foreach (['row', 'column'] as $flow) {
            // A line before the explicit grid adds tracks before it, up to line -1000, as the Core bounds a grid to 1000 tracks
            foreach ([
                ['grid-row: -2147483647; grid-column: 1', [0, 0, 1, 1], [0, 998]],
                ['grid-row: 1; grid-column: -2147483647', [0, 0, 1, 1], [998, 0]],
                ['grid-row: 1 / span 0; grid-column: 1 / span -5', [0, 0, 1, 1], [0, 0]],
                ['grid-row: 1 / span -5; grid-column: 1 / span 0', [0, 0, 1, 1], [0, 0]],
                ['grid-row: 1 / span 2147483647; grid-column: 1 / span 2147483647', [0, 0, 100, 100], [0, 0]],
                ['grid-row: 1000; grid-column: 1000', [999, 999, 1, 1], [0, 0]],
            ] as [$placement, $expected, $leads]) {
                $this->assertSame([$expected, $leads], $this->place($placement, $flow), $placement.', '.$flow);
            }
        }
    }

    public function testAreaCoordinatesAndSpansUseTheSameBounds()
    {
        foreach (['row', 'column'] as $flow) {
            $this->assertSame([[0, 0, 1, 1], [998, 998]], $this->place('grid-area: -2147483647 / -2147483647 / -2147483647 / -2147483647', $flow), $flow);
        }
    }

    /**
     * @return array{list<int>, list<int>} The tracks of the item, as row, column, rows and columns, then those before the explicit grid, as columns and rows
     */
    private function place(string $placement, string $flow): array
    {
        $tui = new Tui(null, new VirtualTerminal(10, 2));
        $view = (new HtmlBuilder())->build('<style>body { margin: 0 } p { margin: 0 } .g { display: grid; grid-template: 1 / 1ch; grid-auto-rows: 1; grid-auto-columns: 1ch; grid-auto-flow: '.$flow.' }</style><div class="g"><p id="item" style="'.$placement.'">x</p><p id="origin" style="grid-area: 1 / 1">y</p></div>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $result = $view->getSession()->render();
        $item = $result->getBounds($view->getById('item'))[0];
        $origin = $result->getBounds($view->getById('origin'))[0];
        $tui->stop();

        return [[(int) ($item->y / 16), (int) ($item->x / 8), (int) ($item->height / 16), (int) ($item->width / 8)], [(int) ($origin->x / 8), (int) ($origin->y / 16)]];
    }
}
