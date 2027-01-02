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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedControlClickTest extends TestCase
{
    use DensitiesTrait;

    private const HTML = '<style>
  .row { display: flex }
  button:hover { color: red }
  .row:hover { font-weight: bold }
</style>
<main>
  <p id="intro" title="The introduction">Intro</p>
  <div class="row" title="Actions"><button id="save">Save</button><button id="off" disabled>Off</button></div>
  <label><input type="checkbox" id="box"> Box</label>
  <details id="more"><summary>More</summary><p>Hidden</p></details>
</main>';
    private array $mounted = [];

    #[DataProvider('densities')]
    public function testButtonCheckboxAndSummaryPointerActivationUseDocumentState(Density $density)
    {
        [$view, $tui] = $this->mount(self::HTML, $density, 50, 12);
        $session = $view->getSession();
        $save = $view->getById('save');
        $pressed = new \ArrayObject();
        $session->on('click', static function (DocumentEvent $event) use ($pressed): void {
            $pressed->append($event->target);
        }, $save);
        $this->assertSame($save, $view->getElementAt(1, 2));
        $view->getRoot()->handlePointerAt(1, 2, true);
        $this->assertSame([$save], $pressed->getArrayCopy());
        $this->assertSame($save, $session->getFocusedElement());
        $this->assertSame($view->getRoot(), $tui->getFocus());
        $tui->processRender();
        $off = $view->getById('off');
        $this->assertTrue($off->hasAttribute('disabled'));
        $this->click($view, $off);
        $this->assertNotSame($off, $session->getFocusedElement());
        $this->assertSame([$save], $pressed->getArrayCopy());
        $tui->processRender();
        $box = $view->getById('box');
        $this->assertSame('input', $box->localName);
        $this->assertFalse($session->isChecked($box));
        $this->click($view, $box);
        $this->assertTrue($session->isChecked($box));
        $tui->processRender();
        $details = $view->getById('more');
        $summary = $details->querySelector('summary');
        $this->assertInstanceOf(\Dom\Element::class, $summary);
        $this->assertFalse($details->hasAttribute('open'));
        $this->click($view, $summary);
        $this->assertTrue($details->hasAttribute('open'));
        $tui->processRender();
        $before = $pressed->getArrayCopy();
        $this->assertSame($view->getById('intro'), $view->getElementAt(0, 2));
        $view->getRoot()->handlePointerAt(0, 2, true);
        $this->assertSame($before, $pressed->getArrayCopy());
        $this->assertTrue($session->isChecked($box));
        $this->assertTrue($details->hasAttribute('open'));
    }

    #[DataProvider('densities')]
    public function testExplicitAndWrappingLabelsActivateTheirControlsButOrphanLabelsDoNot(Density $density)
    {
        [$view, $tui] = $this->mount('<main>
            <label for="name" id="name-label">Name</label>
            <input id="name">
            <label id="wrap"><input type="checkbox" id="box"> Remember me</label>
            <label for="nowhere" id="orphan">Orphan</label>
        </main>', $density, 40, 8);
        $session = $view->getSession();
        $this->click($view, $view->getById('name-label'));
        $this->assertSame($view->getById('name'), $session->getFocusedElement());
        $this->assertSame($view->getRoot(), $tui->getFocus());
        $tui->processRender();
        $box = $view->getById('box');
        $this->assertFalse($session->isChecked($box));
        $this->click($view, $view->getById('wrap'), 8);
        $this->assertTrue($session->isChecked($box));
        $this->assertSame($box, $session->getFocusedElement());
        $tui->processRender();
        $this->click($view, $view->getById('orphan'));
        $this->assertTrue($session->isChecked($box));
        $this->assertSame('', $session->getValue($view->getById('name')));
        $this->assertSame($box, $view->getById('box'));
    }

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
    }

    private function click(\Symfony\Component\TuiHtml\Html\HtmlView $view, \Dom\Element $element, int $offset = 0): void
    {
        $bounds = $view->getSession()->render()->getViewportBounds($element);
        $this->assertNotNull($bounds);
        $row = (int) floor($bounds->y / 16);
        $column = (int) floor($bounds->x / 8) + $offset;
        $this->assertSame($element, $view->getElementAt($row, $column));
        $view->getRoot()->handlePointerAt($row, $column, true);
    }

    private function mount(string $html, Density $density, int $columns, int $rows): array
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal($columns, $rows));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();

        return [$view, $tui];
    }
}
