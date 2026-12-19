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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedGridLineNamesTest extends TestCase
{
    #[DataProvider('densities')]
    public function testItemsArePlacedOnNamedLines(Density $density)
    {
        $rects = $this->layout($density, '.grid { display: grid; grid-template-columns: [full-start] 10ch [content-start] 20ch [content-end] 10ch [full-end]; grid-template-rows: [top] auto [middle] auto }
             #wide { grid-column: full-start / full-end }
             #content { grid-column: content; grid-row: middle }
             #side { grid-column-start: content-end }', '<div class="grid"><p id="wide">wide</p><p id="content">content</p><p id="side">side</p></div>');
        $this->assertSame([0.0, 0.0, 40.0], $rects['wide'], 'From the first named line to the last.');
        $this->assertSame([1.0, 10.0, 20.0], $rects['content'], 'A name alone: content-start to content-end, on the row of the line "middle".');
        $this->assertSame([1.0, 30.0, 10.0], $rects['side'], 'From content-end, one track: the first row where it is free.');
    }

    #[DataProvider('densities')]
    public function testAreasNameTheirEdges(Density $density)
    {
        $rects = $this->layout($density, '.grid { display: grid; grid-template-columns: 10ch 10ch 10ch; grid-template-areas: "head head head" "nav main main" }
             #a { grid-column: main-start / main-end; grid-row: head }
             #b { grid-area: nav }
             #c { grid-area: nowhere }', '<div class="grid"><p id="a">a</p><p id="b">b</p><p id="c">c</p></div>');
        $this->assertSame([0.0, 10.0, 20.0], $rects['a'], 'The edges of an area are lines: main-start, main-end, and head for the row.');
        $this->assertSame([1.0, 0.0, 10.0], $rects['b']);
        $this->assertSame([2.0, 45.0, 15.0], $rects['c'], 'Missing names create implicit tracks with terminal cell allocation.');
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    private function layout(Density $density, string $css, string $html): array
    {
        $view = new HtmlBuilder()->build('<style>p { margin: 0 } '.$css.'</style>'.$html);
        $view->getRoot()->setMediaContext(new MediaContext(60, 10)->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal(60, 10));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $frame = $view->getSession()->render();
            $rects = [];
            foreach ($view->querySelectorAll('[id]') as $element) {
                $bounds = $frame->getViewportBounds($element);
                self::assertNotNull($bounds);
                $id = $element->getAttribute('id');
                self::assertSame($element, $view->getById($id));
                $rects[$id] = [$bounds->y / 16, $bounds->x / 8, $bounds->width / 8];
            }

            return $rects;
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
