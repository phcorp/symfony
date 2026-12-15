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
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedDetailsHitTest extends TestCase
{
    use DensitiesTrait;

    private array $mounted = [];

    #[DataProvider('densities')]
    public function testBodyTextDoesNotToggleTheDetailsButItsSummaryDoes(Density $density)
    {
        [$view, $tui] = $this->mount('<details id="d" open><summary>Sum</summary><p>line <a href="#x">jump</a></p></details><p id="x">x</p>', $density, 6);
        $details = $view->getById('d');
        $this->assertSame('p', $view->getElementAt(1, 1)?->localName);
        $view->getRoot()->handlePointerAt(1, 1, true);
        $this->assertTrue($details->hasAttribute('open'));
        $tui->processRender();
        $this->assertSame('summary', $view->getElementAt(0, 1)?->localName);
        $view->getRoot()->handlePointerAt(0, 1, true);
        $this->assertFalse($details->hasAttribute('open'));
        $tui->processRender();
        $this->assertSame([], $view->getSession()->render()->getBounds($details->querySelector('p')));
    }

    #[DataProvider('densities')]
    public function testDetailsInsideALabelDoesNotActivateTheLabelsControl(Density $density)
    {
        [$view, $tui] = $this->mount('<label for="c"><details open><summary>S</summary><p>text</p></details></label><input type="checkbox" id="c" aria-label="c">', $density, 6);
        $details = $view->querySelector('details');
        $this->assertInstanceOf(\Dom\Element::class, $details);
        $control = $view->getById('c');
        $this->assertSame('p', $view->getElementAt(1, 1)?->localName);
        $view->getRoot()->handlePointerAt(1, 1, true);
        $this->assertFalse($view->getSession()->isChecked($control));
        $this->assertTrue($details->hasAttribute('open'));
        $view->getRoot()->handlePointerAt(0, 1, true);
        $this->assertFalse($view->getSession()->isChecked($control));
        $this->assertFalse($details->hasAttribute('open'));
        $tui->processRender();
        $this->assertSame($control, $view->getById('c'));
    }

    #[DataProvider('densities')]
    public function testBorderAndBottomPaddingDoNotToggleTheDetails(Density $density)
    {
        [$view, $tui] = $this->mount('<details id="d" open style="border: 1px solid; padding-bottom: 1"><summary>S</summary><p>a</p><p>b</p></details>', $density, 12);
        $details = $view->getById('d');
        $bounds = $view->getSession()->render()->getViewportBounds($details);
        $this->assertNotNull($bounds);
        $bottom = (int) ceil(($bounds->y + $bounds->height) / 16) - 1;
        $top = (int) floor($bounds->y / 16);
        $this->assertSame($details, $view->getElementAt($bottom, 1));
        $view->getRoot()->handlePointerAt($bottom, 1, true);
        $this->assertTrue($details->hasAttribute('open'));
        $tui->processRender();
        $this->assertSame($details, $view->getElementAt($bottom - 1, 1));
        $view->getRoot()->handlePointerAt($bottom - 1, 1, true);
        $this->assertTrue($details->hasAttribute('open'));
        $tui->processRender();
        $this->assertSame('summary', $view->getElementAt($top + 1, 2)?->localName);
        $view->getRoot()->handlePointerAt($top + 1, 2, true);
        $this->assertFalse($details->hasAttribute('open'));
        $tui->processRender();
    }

    #[DataProvider('densities')]
    public function testClippedBodyDoesNotTurnTheBottomBorderIntoASummary(Density $density)
    {
        [$view] = $this->mount('<details id="d" open style="border: 1px solid; height: 3em; overflow: hidden"><summary>S</summary><p>a</p></details>', $density, 10);
        $details = $view->getById('d');
        $bounds = $view->getSession()->render()->getViewportBounds($details);
        $this->assertNotNull($bounds);
        $bottom = (int) ceil(($bounds->y + $bounds->height) / 16) - 1;
        $this->assertSame($details, $view->getElementAt($bottom, 1));
        $view->getRoot()->handlePointerAt($bottom, 1, true);
        $this->assertTrue($details->hasAttribute('open'));
    }

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
    }

    private function mount(string $html, Density $density, int $rows): array
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal(40, $rows));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();

        return [$view, $tui];
    }
}
