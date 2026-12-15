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
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedControlClickTest extends TestCase
{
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
        self::assertSame($save, $view->elementAt(1, 2));
        $view->getRoot()->handlePointer(1, 2, true);
        self::assertSame([$save], $pressed->getArrayCopy());
        self::assertSame($save, $session->getFocusedElement());
        self::assertSame($view->getRoot(), $tui->getFocus());
        $tui->processRender();
        $off = $view->getById('off');
        self::assertTrue($off->hasAttribute('disabled'));
        $this->click($view, $off);
        self::assertNotSame($off, $session->getFocusedElement());
        self::assertSame([$save], $pressed->getArrayCopy());
        $tui->processRender();
        $box = $view->getById('box');
        self::assertSame('input', $box->localName);
        self::assertFalse($session->isChecked($box));
        $this->click($view, $box);
        self::assertTrue($session->isChecked($box));
        $tui->processRender();
        $details = $view->getById('more');
        $summary = $details->querySelector('summary');
        self::assertInstanceOf(\Dom\Element::class, $summary);
        self::assertFalse($details->hasAttribute('open'));
        $this->click($view, $summary);
        self::assertTrue($details->hasAttribute('open'));
        $tui->processRender();
        $before = $pressed->getArrayCopy();
        self::assertSame($view->getById('intro'), $view->elementAt(0, 2));
        $view->getRoot()->handlePointer(0, 2, true);
        self::assertSame($before, $pressed->getArrayCopy());
        self::assertTrue($session->isChecked($box));
        self::assertTrue($details->hasAttribute('open'));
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
        self::assertSame($view->getById('name'), $session->getFocusedElement());
        self::assertSame($view->getRoot(), $tui->getFocus());
        $tui->processRender();
        $box = $view->getById('box');
        self::assertFalse($session->isChecked($box));
        $this->click($view, $view->getById('wrap'), 8);
        self::assertTrue($session->isChecked($box));
        self::assertSame($box, $session->getFocusedElement());
        $tui->processRender();
        $this->click($view, $view->getById('orphan'));
        self::assertTrue($session->isChecked($box));
        self::assertSame('', $session->getValue($view->getById('name')));
        self::assertSame($box, $view->getById('box'));
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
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
        self::assertNotNull($bounds);
        $row = (int) floor($bounds->y / 16);
        $column = (int) floor($bounds->x / 8) + $offset;
        self::assertSame($element, $view->elementAt($row, $column));
        $view->getRoot()->handlePointer($row, $column, true);
    }

    private function mount(string $html, Density $density, int $columns, int $rows): array
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext($columns, $rows)->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal($columns, $rows));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();

        return [$view, $tui];
    }
}
