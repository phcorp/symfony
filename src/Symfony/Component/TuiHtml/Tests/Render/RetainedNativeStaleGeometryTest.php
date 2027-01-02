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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Style\Direction;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensityCasesTrait;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedNativeStaleGeometryTest extends TestCase
{
    use DensityCasesTrait;

    private array $mounted = [];

    #[DataProvider('densities')]
    public function testNestedNativeRowsTrackChangedTextBesideAnEmbeddedDocument(Density $density)
    {
        $outer = new ContainerWidget();
        $row = new ContainerWidget()->setStyle(new Style()->withDirection(Direction::Horizontal)->withGap(1));
        $row->add($a = new TextWidget('a')->setStyle(new Style()->withFlex(0)));
        $row->add($b = new TextWidget('b')->setStyle(new Style()->withFlex(0)));
        $outer->add($row);
        [$view, $tui] = $this->mount($density, $outer);
        $this->assertSame(2, $tui->getWidgetRect($b)->col);
        $a->setText('a longer text');
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(14, $tui->getWidgetRect($b)->col);
        $this->assertSame(13, $tui->getWidgetRect($a)->columns);
        $this->assertSame($outer, $view->getRoot()->getParent());
        $this->assertSame($view->getById('embedded'), $view->getElementAt(1, 0));
    }

    #[DataProvider('densities')]
    public function testUnchangedNativeAndDocumentSubtreesMoveWithTheirCachedParent(Density $density)
    {
        $outer = new ContainerWidget();
        $outer->add($top = new TextWidget('top'));
        $box = new ContainerWidget();
        $box->add($inner = new TextWidget('inner'));
        $outer->add($box);
        [$view, $tui] = $this->mount($density, $outer);
        $source = $view->getById('embedded');
        $this->assertSame(1, $tui->getWidgetRect($inner)->row);
        $this->assertSame($source, $view->getElementAt(2, 0));
        $top->setText("top\nnow two rows");
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(2, $tui->getWidgetRect($inner)->row);
        $this->assertSame($source, $view->getElementAt(3, 0));
        $this->assertNotSame($source, $view->getElementAt(2, 0));
        $this->assertSame($source, $view->getById('embedded'));
        $this->assertSame($outer, $view->getRoot()->getParent());
    }

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
    }

    private function mount(Density $density, ContainerWidget $host): array
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<p id="embedded">Embedded</p>');
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $tui->add($host);
        $view->mount($tui, $host);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();

        return [$view, $tui];
    }
}
