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

final class RetainedDetailsClippingTest extends TestCase
{
    use DensitiesTrait;

    private array $mounted = [];

    #[DataProvider('densities')]
    public function testClippedDetailsContentCannotTakeThePointerFromTheFollowingControl(Density $density)
    {
        [$view] = $this->mount('<details open style="height: 3em; overflow: hidden"><summary>S</summary><p>1</p><p>2</p><p>3</p><button id="b">Press</button></details><p>after</p><button id="c">Other</button>', $density, 12);
        $session = $view->getSession();
        $hidden = $view->getById('b');
        $other = $view->getById('c');
        $bounds = $session->render()->getViewportBounds($other);
        $this->assertNotNull($bounds);
        $row = (int) floor($bounds->y / 16);
        $this->assertSame($other, $view->getElementAt($row, 1));
        $hiddenBounds = $session->render()->getBounds($hidden);
        $this->assertNotEmpty($hiddenBounds);
        foreach ($hiddenBounds as $box) {
            $this->assertNotSame($hidden, $view->getElementAt((int) floor($box->y / 16), (int) floor($box->x / 8) + 1));
        }
        $view->getRoot()->handlePointerAt($row, 1, true);
        $this->assertSame($other, $session->getFocusedElement());
        $this->assertSame($hidden, $view->getById('b'));
    }

    #[DataProvider('densities')]
    public function testDetailsContentInAnotherColumnRetainsItsSourcePointerTarget(Density $density)
    {
        [$view] = $this->mount('<div style="columns: 2; column-gap: 2ch"><details open><summary>S</summary>'.implode('', \array_map(static fn ($i) => "<p>line $i</p>", range(1, 6))).'<button id="b">Press</button></details></div>', $density, 14);
        $button = $view->getById('b');
        $bounds = $view->getSession()->render()->getViewportBounds($button);
        $this->assertNotNull($bounds);
        $this->assertGreaterThanOrEqual(21 * 8, $bounds->x);
        $row = (int) floor($bounds->y / 16);
        $column = (int) floor($bounds->x / 8) + 1;
        $this->assertSame($button, $view->getElementAt($row, $column));
        $view->getRoot()->handlePointerAt($row, $column, true);
        $this->assertSame($button, $view->getSession()->getFocusedElement());
        $this->assertTrue($view->querySelector('details')->hasAttribute('open'));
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
