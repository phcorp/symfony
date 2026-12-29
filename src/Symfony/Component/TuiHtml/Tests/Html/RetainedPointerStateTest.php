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
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensityCasesTrait;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedPointerStateTest extends TestCase
{
    use DensityCasesTrait;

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
    private const HIDDEN_HTML = '<style>.gone { display: none }</style><main>
            <input id="a" aria-label="A">
            <div id="gone" class="gone"><input id="b" aria-label="B"></div>
            <input id="c" aria-label="C" style="visibility: hidden">
            <input id="d" aria-label="D">
        </main>';
    private array $views = [];
    private array $tuis = [];

    #[DataProvider('densities')]
    public function testHoverUpdatesTheSourceElementItsAncestorsAndTheNativeFrame(Density $density)
    {
        [$tui, $view] = $this->mount($density);
        $session = $view->getSession();
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $save = $view->getById('save');
        $intro = $view->getById('intro');
        $row = $save->parentElement;
        $moves = [];
        $session->on('pointermove', static function (DocumentEvent $event) use (&$moves): void { $moves[] = $event->target; });
        $view->getRoot()->handlePointerGesture('move', 1, 2);
        $result = $session->render();
        $this->assertSame('red', $result->getComputedStyle($save)['color']);
        $this->assertSame('700', $result->getComputedStyle($row)['font-weight']);
        $tui->processRender();
        $view->getRoot()->handlePointerGesture('move', 0, 2);
        $this->assertTrue((new \ReflectionProperty(Tui::class, 'renderRequested'))->getValue($tui));
        $result = $session->render();
        $this->assertNotSame('red', $result->getComputedStyle($save)['color']);
        $this->assertSame('yes', $result->getComputedStyle($intro)['--test-hover']);
        $tui->processRender();
        $hovered = array_values(array_filter(iterator_to_array($document->querySelectorAll('p')), static fn (\Dom\Element $element): bool => 'yes' === ($result->getComputedStyle($element)['--test-hover'] ?? null)));
        $this->assertSame([$intro], $hovered);
        $this->assertSame([$save, $intro], $moves);
        $this->assertNull($tui->getFocus());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($save, $view->getById('save'));
        $this->assertSame($document, $view->getDocument());
    }

    #[DataProvider('densities')]
    public function testPressReplacementAndReleaseUpdateTheElementAndAncestorActiveStates(Density $density)
    {
        [, $view] = $this->mount($density);
        $session = $view->getSession();
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $save = $view->getById('save');
        $intro = $view->getById('intro');
        $row = $save->parentElement;
        $presses = [];
        $session->on('pointerdown', static function (DocumentEvent $event) use (&$presses): void { $presses[] = $event->target; });
        $view->getRoot()->handlePointerGesture('down', 1, 2);
        $this->assertSame([$save], $presses);
        $result = $session->render();
        $this->assertSame('yes', $result->getComputedStyle($save)['--test-active']);
        $this->assertSame('yes', $result->getComputedStyle($row)['--test-row-active']);
        $this->assertNotEmpty(array_filter(iterator_to_array($document->querySelectorAll('button')), static fn (\Dom\Element $element): bool => 'yes' === ($result->getComputedStyle($element)['--test-active'] ?? null)));
        $view->getRoot()->handlePointerGesture('down', 0, 2);
        $this->assertNotSame('yes', $session->render()->getComputedStyle($save)['--test-active'] ?? null);
        $view->getRoot()->handlePointerGesture('up', 0, 2);
        $this->assertNotSame('yes', $session->render()->getComputedStyle($intro)['--test-active'] ?? null);
        $view->getRoot()->handlePointerGesture('down', 1, 2);
        $view->getRoot()->handlePointerAt(1, 2, true);
        $this->assertNotSame('yes', $session->render()->getComputedStyle($save)['--test-active'] ?? null);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($save, $view->getById('save'));
        $this->assertSame($row, $save->parentElement);
    }

    #[DataProvider('densities')]
    public function testHidingAnAncestorRevokesItsCurrentGeometryAndItsDescendantsGeometry(Density $density)
    {
        [$tui, $view] = $this->mount($density);
        $session = $view->getSession();
        $save = $view->getById('save');
        $row = $save->parentElement;
        $this->assertNotEmpty($session->render()->getBounds($save));
        $row->setAttribute('style', 'display:none');
        $session->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $result = $session->render();
        $this->assertSame([], $result->getBounds($row));
        $this->assertSame([], $result->getBounds($save));
        $this->assertNotSame($save, $result->getElementAt(16, 16));
        $this->assertSame($save, $view->getById('save'));
        $this->assertSame($row, $save->parentElement);
        $row->removeAttribute('style');
        $session->invalidate();
        $tui->processRender();
        $this->assertNotEmpty($session->render()->getBounds($save));
        $this->assertSame($save, $session->render()->getElementAt(16, 16));
    }

    #[DataProvider('densities')]
    public function testHiddenAndInvisibleControlsStayOutOfDocumentNavigationAndHitTesting(Density $density)
    {
        [$tui, $view] = $this->mount($density, self::HIDDEN_HTML);
        $session = $view->getSession();
        $invisible = $view->getById('c');
        $tui->setFocus($view->getRoot());
        $this->assertSame(['a', 'd'], $this->cycle($tui, $view, 2));
        $this->assertSame('a', $session->getFocusedElement()?->id);
        $bounds = $session->render()->getBounds($invisible);
        $this->assertNotEmpty($bounds);
        $this->assertNotSame($invisible, $session->render()->getElementAt($bounds[0]->x + 8, $bounds[0]->y));
        $view->getById('gone')->classList->remove('gone');
        $session->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(['a', 'b', 'd'], $this->cycle($tui, $view, 3));
        $this->assertSame('a', $session->getFocusedElement()?->id);
        $this->assertSame([$view->getRoot()], $tui->getFocusManager()->getCycle());
        $this->assertSame($invisible, $view->getById('c'));
    }

    #[DataProvider('densities')]
    public function testHidingTheIntroRevokesItsPaintedHitAndInheritedTitle(Density $density)
    {
        [$tui, $view] = $this->mount($density);
        $session = $view->getSession();
        $intro = $view->getById('intro');
        $style = $view->getDocument()->createElement('style');
        $style->textContent = '#intro.gone { display: none }';
        $view->getDocument()->head->appendChild($style);
        $session->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $bounds = $session->render()->getBounds($intro)[0];
        $row = (int) floor($bounds->y / 16);
        $column = (int) floor($bounds->x / 8);
        gc_collect_cycles();
        $this->assertSame($intro, $view->getElementAt($row, $column));
        $this->assertSame('The introduction', $intro->closest('[title]')->getAttribute('title'));
        $intro->classList->add('gone');
        $session->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $target = $view->getElementAt($row, $column);
        $this->assertNotSame($intro, $target);
        $this->assertNotSame('The introduction', $target?->closest('[title]')?->getAttribute('title'));
        $this->assertSame([], $session->render()->getBounds($intro));
        $this->assertSame($intro, $view->getById('intro'));
        $intro->classList->remove('gone');
        $session->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame($intro, $view->getElementAt($row, $column));
        $this->assertSame('The introduction', $intro->closest('[title]')->getAttribute('title'));
    }

    protected function tearDown(): void
    {
        foreach ($this->views as $view) {
            $view->unmount();
        }
        foreach ($this->tuis as $tui) {
            $tui->stop();
        }
    }

    private function cycle(Tui $tui, HtmlView $view, int $length): array
    {
        $ids = [];
        for ($i = 0; $i < $length; ++$i) {
            $focused = $view->getSession()->getFocusedElement();
            $this->assertNotNull($focused);
            $ids[] = $focused->id;
            $tui->handleInput("\t");
        }

        return $ids;
    }

    private function mount(Density $density, string $html = self::HTML): array
    {
        $tui = new Tui(null, new VirtualTerminal(50, 12));
        $this->tuis[] = $tui;
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html.'<style>p:hover{--test-hover:yes}button:active,p:active{--test-active:yes}.row:active{--test-row-active:yes}</style>');
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
        $view->mount($tui);
        $this->views[] = $view;
        $tui->start();
        $tui->processRender();

        return [$tui, $view];
    }
}
