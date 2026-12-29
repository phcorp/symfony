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
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensityCasesTrait;

final class RetainedColumnPointerTest extends TestCase
{
    use DensityCasesTrait;

    private const HTML = [
        'testTheBlocksOfACutBoxAreWhereTheyAreDrawn' => '<style>.cols { columns: 2; column-gap: 1 } p { margin: 0 }</style><div class="cols"><section><p id="a">a</p><p id="b">b</p></section></div>',
        'testABlockCutAcrossColumnsIsUnderThePointerInEachOfThem' => '<style>.cols { columns: 2; column-gap: 1 } p { margin: 0; orphans: 1; widows: 1 }</style><div class="cols"><p id="p">1<br>2<br>3<br>4</p></div>',
        'testABlockCutAcrossColumnsInAScrollContainerIsUnderThePointerInEachOfThem' => '<style>.box { overflow: auto; max-height: 3 } .cols { columns: 2; column-gap: 1 } p { margin: 0; orphans: 1; widows: 1 }</style><div class="box" id="box"><p>0</p><div class="cols"><p id="p">1<br>2<br>3<br>4</p></div><p>5</p><p>6</p></div>',
    ];
    private array $mounted = [];

    #[DataProvider('densities')]
    public function testNestedBlockChildrenKeepTheirPhysicalColumnPositions(Density $density)
    {
        [$view] = $this->mount(self::HTML['testTheBlocksOfACutBoxAreWhereTheyAreDrawn'], $density, 21, 8);
        $this->assertCellPosition($view, 'a', 0, 0);
        $this->assertCellPosition($view, 'b', 0, 11);
        $this->assertSame($view->getById('a'), $view->getElementAt(0, 0));
        $this->assertSame($view->getById('b'), $view->getElementAt(0, 11));
    }

    #[DataProvider('densities')]
    public function testOneSourceParagraphCanBeHitInBothFragmentsButNotTheirGap(Density $density)
    {
        [$view] = $this->mount(self::HTML['testABlockCutAcrossColumnsIsUnderThePointerInEachOfThem'], $density, 21, 8);
        $paragraph = $view->getById('p');
        $bounds = $view->getSession()->render()->getBounds($paragraph);
        $this->assertCount(2, $bounds);
        $this->assertSame([[0.0, 0.0, 80.0, 32.0], [88.0, 0.0, 80.0, 32.0]], \array_map(static fn ($rect): array => [$rect->x, $rect->y, $rect->width, $rect->height], $bounds));
        $this->assertSame($paragraph, $view->getElementAt(0, 0));
        $this->assertSame($paragraph, $view->getElementAt(1, 11));
        $this->assertNotSame($paragraph, $view->getElementAt(0, 10));
    }

    #[DataProvider('densities')]
    public function testAllColumnFragmentsMoveWithTheirScrollContainer(Density $density)
    {
        [$view, $tui] = $this->mount(self::HTML['testABlockCutAcrossColumnsInAScrollContainerIsUnderThePointerInEachOfThem'], $density, 21, 8);
        $session = $view->getSession();
        $paragraph = $view->getById('p');
        $box = $view->getById('box');
        $this->assertSame($paragraph, $view->getElementAt(1, 0));
        $this->assertSame($paragraph, $view->getElementAt(2, 11));
        $this->assertCount(2, $session->render()->getBounds($paragraph));
        $session->scroll($box, 0.0, 32.0);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(32.0, $session->render()->getScrollGeometry($box)->offsetY);
        $this->assertSame($paragraph, $view->getElementAt(0, 11));
        $this->assertNotSame($paragraph, $view->getElementAt(2, 11));
        $this->assertSame($paragraph, $view->getById('p'));
    }

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
    }

    private function assertCellPosition(HtmlView $view, string $id, int $row, int $column): void
    {
        $bounds = $view->getSession()->render()->getBounds($view->getById($id));
        $this->assertNotEmpty($bounds);
        $this->assertSame($row * 16.0, $bounds[0]->y);
        $this->assertSame($column * 8.0, $bounds[0]->x);
    }

    private function mount(string $html, Density $density, int $columns = 40, int $rows = 8): array
    {
        $view = (new HtmlBuilder())->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
        $tui = new Tui(null, new VirtualTerminal($columns, $rows));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();

        return [$view, $tui];
    }
}
