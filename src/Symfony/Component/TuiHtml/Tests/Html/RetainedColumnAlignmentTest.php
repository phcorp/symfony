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
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedColumnAlignmentTest extends TestCase
{
    #[DataProvider('densities')]
    public function testAlignSelfPlacesAnItemAcross(Density $density)
    {
        $rects = $this->layout($density, '.col { display: flex; flex-direction: column; width: 40ch } p { margin: 0; background: #333333 } .c { align-self: center } .e { align-self: flex-end } .s { align-self: start }', '<div class="col"><p id="stretch">stretched</p><p id="c" class="c">centered</p><p id="e" class="e">at the end</p><p id="s" class="s">start</p></div>');
        $this->assertSame([0.0, 40.0], $rects['stretch'], 'By default, across the whole column.');
        $this->assertSame([16.0, 8.0], $rects['c'], 'As wide as its content, in the middle.');
        $this->assertSame([30.0, 10.0], $rects['e']);
        $this->assertSame([0.0, 5.0], $rects['s']);
    }

    #[DataProvider('densities')]
    public function testAlignItemsAndAlignSelfOverIt(Density $density)
    {
        $rects = $this->layout($density, '.col { display: flex; flex-direction: column; width: 40ch; align-items: center } p { margin: 0 } .x { align-self: stretch }', '<div class="col"><p id="a">abcd</p><p id="b" class="x">stretched</p></div>');
        $this->assertSame([18.0, 4.0], $rects['a']);
        $this->assertSame([0.0, 40.0], $rects['b'], 'align-self wins.');
    }

    #[DataProvider('densities')]
    public function testAPercentageWidthIsOfTheColumnNotOfTheContent(Density $density)
    {
        $rects = $this->layout($density, '.col { display: flex; flex-direction: column; width: 40ch; align-items: center } p { margin: 0 } #full { width: 100% } #half { width: 50% }', '<div class="col"><p id="full">bar</p><p id="half">half</p></div>');
        $this->assertSame([0.0, 40.0], $rects['full'], 'Like the bar of the header of GitHub, its logo at one end and its buttons at the other.');
        $this->assertSame([10.0, 20.0], $rects['half']);
        $rects = $this->layout($density, '.col { display: flex; flex-direction: column; width: 40ch; align-items: center } p { margin: 0 }', '<div class="col"><p id="least" style="width: 10%; min-width: 20ch">x</p></div>');
        $this->assertSame([10.0, 20.0], $rects['least'], 'No narrower than its min-width.');
    }

    #[DataProvider('startAlignedSizes')]
    public function testStartAlignedSizesPaintEveryConstrainedCell(Density $density, string $css, int $expected)
    {
        $terminal = new VirtualTerminal(40, 5);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<div style="width: 20ch; display: flex; flex-direction: column; align-items: start"><div style="background: #ff0000; '.$css.'">x</div></div>');
        $view->getRoot()->setMediaContext(new MediaContext(40, 5)->withDensity($density));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $element = $view->querySelector('div > div');
            self::assertNotNull($element);
            $bounds = $view->getSession()->render()->getViewportBounds($element);
            self::assertNotNull($bounds);
            self::assertSame($expected * 8.0, $bounds->width);
            $cells = TerminalCellSnapshot::normalize($terminal->consumeOutput(), 40, 5, [229, 229, 229]);
            $columns = array_keys(array_filter($cells[0], static fn (array $cell): bool => [255, 0, 0] === $cell[2]));
            self::assertSame(range(0, $expected - 1), $columns);
            self::assertSame('x', $cells[0][0][0]);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function startAlignedSizes(): iterable
    {
        foreach (self::sizes() as $name => [$css, $expected]) {
            foreach (self::densities() as $profile => [$density]) {
                yield $profile.' '.$name => [$density, $css, $expected];
            }
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    private function layout(Density $density, string $css, string $html): array
    {
        $view = new HtmlBuilder()->build('<style>'.$css.'</style>'.$html);
        $view->getRoot()->setMediaContext(new MediaContext(60, 10)->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal(60, 10));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $frame = $view->getSession()->render();
            $rects = [];
            foreach ($view->querySelectorAll('p[id]') as $element) {
                $bounds = $frame->getViewportBounds($element);
                self::assertNotNull($bounds);
                $id = $element->getAttribute('id');
                self::assertSame($element, $view->getById($id));
                $rects[$id] = [$bounds->x / 8, $bounds->width / 8];
            }

            return $rects;
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    private static function sizes(): iterable
    {
        yield 'a min-width over a width' => ['width: 4ch; min-width: 8ch', 8];
        yield 'a min-width of a share of the column' => ['width: 4ch; min-width: 40%', 8];
        yield 'a max-width under a share' => ['width: 50%; max-width: 6ch', 6];
        yield 'a min-width over the content' => ['min-width: 8ch', 8];
        yield 'a max-width over the content' => ['max-width: 6ch', 1];
    }
}
