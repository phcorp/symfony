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
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFlexGeometryTest extends TestCase
{
    #[DataProvider('densities')]
    public function testFactorsSummingToLessThanOneShareThatPart(Density $density)
    {
        $this->assertSame([20.0, 1.0], $this->widths($density, '#a { flex: 0.5 } #b { flex: none }'));
        $this->assertSame([10.0, 20.0], $this->widths($density, '#a { flex: 0.25 } #b { flex: 0.5 }'), 'A quarter and a half of the 40 columns, the last quarter left free.');
    }

    #[DataProvider('densities')]
    public function testAnItemStaysWithinItsMinAndMaxWidths(Density $density)
    {
        $this->assertSame([5.0, 35.0], $this->widths($density, '#a { flex: 1; max-width: 5ch } #b { flex: 1 }'));
        $this->assertSame([10.0, 30.0], $this->widths($density, '#a { flex: 1; max-width: 25% } #b { flex: 1 }'), 'A percentage of the row.');
        $this->assertSame([30.0, 10.0], $this->widths($density, '#a { flex: 1; min-width: 30ch } #b { flex: 1 }'));
        $this->assertSame([5.0, 20.0], $this->widths($density, '#a { flex: 0.5; max-width: 5ch } #b { flex: 0.5 }'), 'Factors summing to less than 1 share that part of the row still.');
        $this->assertSame([6.0, 1.0], $this->widths($density, '#a { flex: 1; width: 50%; max-width: 6ch }'), 'A growing percentage.');
        $this->assertSame([30.0, 30.0], $this->widths($density, '#a { flex: 1; min-width: 30ch } #b { flex: 1; min-width: 30ch }'), 'Minimums the row cannot hold.');
        $this->assertSame([6.0, 1.0], $this->widths($density, '#a { width: 30ch; max-width: 6ch }'));
        $this->assertSame([6.0, 1.0], $this->widths($density, '#a { flex-basis: 30ch; max-width: 6ch }'));
        $this->assertSame([6.0, 1.0], $this->widths($density, '#a { width: 50%; max-width: 6ch }'));
        $this->assertSame([30.0, 1.0], $this->widths($density, '#a { width: 50%; min-width: 30ch }'));
    }

    #[DataProvider('densities')]
    public function testAGrowingItemKeepsItsMinContentFromItsSiblingsOfASetWidth(Density $density)
    {
        $menu = '<span>reference</span><span>examples</span><span>essays</span>';
        $this->assertSame([15.0, 25.0], $this->widths($density, '#a { width: 20ch } #b { flex: 1; display: flex; gap: 1ch }', 'a', $menu));
        $this->assertSame([20.0, 20.0], $this->widths($density, '#a { width: 20ch } #b { flex: 1; display: flex; gap: 1ch; overflow: hidden }', 'a', $menu), 'A clipped item has no automatic minimum.');
        $this->assertSame([18.0, 22.0], $this->widths($density, '#a { width: 20ch } #b { flex: 1; max-width: 22ch; display: flex; gap: 1ch }', 'a', $menu), 'Never wider than its max-width.');
        $this->assertSame([20.0, 25.0], $this->widths($density, '#a { width: 20ch; flex-shrink: 0 } #b { flex: 1; display: flex; gap: 1ch }', 'a', $menu), 'An item that does not shrink keeps its width.');
    }

    #[DataProvider('densities')]
    public function testAGrowingItemKeepsItsMinContentFromOtherGrowingItems(Density $density)
    {
        $this->assertSame([22.0, 18.0], $this->widths($density, '.row > * { flex: 1 }', str_repeat('a', 22), 'b'));
        $this->assertSame([20.0, 20.0], $this->widths($density, '.row > * { flex: 1 } #b { overflow: hidden }', str_repeat('a', 20), str_repeat('b', 20)), 'Both whole when they fit.');
        $this->assertSame([25.0, 15.0], $this->widths($density, '.row > * { flex: 1 }', str_repeat('a', 25), 'b'));
        $this->assertSame([20.0, 20.0], $this->widths($density, '.row > * { flex: 1 } #a { overflow: hidden }', str_repeat('a', 25), 'b'), 'A clipped item has no automatic minimum.');
        $this->assertSame([25.0, 25.0], $this->widths($density, '.row > * { flex: 1 }', str_repeat('a', 25), str_repeat('b', 25)), 'Minimums the row cannot hold.');
    }

    #[DataProvider('densities')]
    public function testAnItemWithZeroMinimumYieldsToTheUnbreakableGrowingSibling(Density $density)
    {
        $long = str_repeat('b', 50);
        $this->assertSame([0.0, 50.0], $this->widths($density, '#a { min-width: 0px } #b { flex: 1 }', 'aaaaaaaaaaaaaaaaaaaa aaaa', $long));
        $this->assertSame([0.0, 50.0], $this->widths($density, '#a { overflow: hidden } #b { flex: 1 }', 'aaaaaaaaaaaaaaaaaaaa aaaa', $long));
    }

    #[DataProvider('densities')]
    public function testARowSizedByItsContentGivesEachGrowingItemItsContent(Density $density)
    {
        $buttons = '<span>Yes yes</span><span>No</span>';
        $this->assertSame([9.0, 1.0], $this->widths($density, '#a { display: flex; flex: none } #a > span { display: block; flex: 1; min-width: 0 } #b { flex: none }', $buttons));
        $this->assertSame([9.0, 1.0], $this->widths($density, '#a { display: flex; flex: none } #a > span { display: block } #b { flex: none }', $buttons), 'Items that do not grow: the sum.');
        $this->assertSame([16.0, 1.0], $this->widths($density, '#a { display: flex; flex: none } #a > span { display: block; flex: 1 0 0% } #a > span:first-child { margin: 0 3ch } #b { flex: none }', '<span>aaaaaa</span><span>bbbb</span>'), 'Margins of their own.');
    }

    #[DataProvider('densities')]
    public function testAGrowingItemOfASetBasisGrowsToItsContentInARowSizedByItsContent(Density $density)
    {
        $items = '<span>aaaaaa</span><span>bbbb</span>';
        $row = '#a { display: flex; flex: none } #a > span { display: block; margin: 0 1ch; %s } #b { flex: none }';
        $this->assertSame([14.0, 1.0], $this->widths($density, \sprintf($row, 'flex: 1 0 4ch'), $items));
        $this->assertSame([12.0, 1.0], $this->widths($density, \sprintf($row, 'flex: 1 0 4ch'), '<span>a</span><span>b</span>'), 'At least their basis.');
        $this->assertSame([14.0, 1.0], $this->widths($density, \sprintf($row, 'flex: 0 0 4ch'), $items));
        $this->assertSame([12.0, 1.0], $this->widths($density, \sprintf($row, 'flex-grow: 1; width: 4ch'), $items));
    }

    #[DataProvider('densities')]
    public function testItemsShrinkByTheirSizesInsideTheirMargins(Density $density)
    {
        $this->assertSame([25.0, 15.0], $this->marginWidths($density, '#a { flex: 0 1 30ch; margin: 0 5ch } #b { flex: 0 1 30ch }', 5.0));
        $this->assertSame([33.0, 7.0], $this->marginWidths($density, '#a { flex: 0 1 30ch; margin: 0 5ch } #b { flex: 0 3 30ch }', 5.0));
        $this->assertSame([22.0, 18.0], $this->marginWidths($density, '#a { flex: 1 1 30ch; margin: 0 2ch } #b { flex: 1 1 30ch }', 2.0));
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    private function widths(Density $density, string $css, string $a = 'a', string $b = 'b'): array
    {
        return array_map(static fn ($bounds): float => $bounds->width / 8, $this->boxes($density, $css, $a, $b));
    }

    private function marginWidths(Density $density, string $css, float $margin): array
    {
        [$a, $b] = $this->boxes($density, $css);
        self::assertSame($margin, $a->x / 8);
        self::assertSame(($a->x + $a->width) / 8 + $margin, $b->x / 8);

        return [$a->width / 8 + 2 * $margin, $b->width / 8];
    }

    private function boxes(Density $density, string $css, string $a = 'a', string $b = 'b'): array
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>.row { display: flex } '.$css.'</style><div class="row"><div id="a">'.$a.'</div><div id="b">'.$b.'</div></div>');
        $view->getRoot()->setMediaContext(new MediaContext(40, 5)->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal(40, 5));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $frame = $view->getSession()->render();
            $widths = [];
            foreach (['a', 'b'] as $id) {
                $element = $view->getById($id);
                $bounds = $frame->getViewportBounds($element);
                self::assertNotNull($bounds);
                $widths[] = $bounds;
                self::assertSame($element, $view->getById($id));
            }

            return $widths;
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
