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
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedPointerStateTest extends TestCase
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
        self::assertSame('red', $result->getComputedStyle($save)['color']);
        self::assertSame('700', $result->getComputedStyle($row)['font-weight']);
        $tui->processRender();
        $view->getRoot()->handlePointerGesture('move', 0, 2);
        self::assertTrue((new \ReflectionProperty(Tui::class, 'renderRequested'))->getValue($tui));
        $result = $session->render();
        self::assertNotSame('red', $result->getComputedStyle($save)['color']);
        self::assertSame('yes', $result->getComputedStyle($intro)['--test-hover']);
        $tui->processRender();
        $hovered = array_values(array_filter(iterator_to_array($document->querySelectorAll('p')), static fn (\Dom\Element $element): bool => 'yes' === ($result->getComputedStyle($element)['--test-hover'] ?? null)));
        self::assertSame([$intro], $hovered);
        self::assertSame([$save, $intro], $moves);
        self::assertNull($tui->getFocus());
        self::assertSame($source, $document->saveHtml());
        self::assertSame($save, $view->getById('save'));
        self::assertSame($document, $view->getDocument());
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
        self::assertSame([$save], $presses);
        $result = $session->render();
        self::assertSame('yes', $result->getComputedStyle($save)['--test-active']);
        self::assertSame('yes', $result->getComputedStyle($row)['--test-row-active']);
        self::assertNotEmpty(array_filter(iterator_to_array($document->querySelectorAll('button')), static fn (\Dom\Element $element): bool => 'yes' === ($result->getComputedStyle($element)['--test-active'] ?? null)));
        $view->getRoot()->handlePointerGesture('down', 0, 2);
        self::assertNotSame('yes', $session->render()->getComputedStyle($save)['--test-active'] ?? null);
        $view->getRoot()->handlePointerGesture('up', 0, 2);
        self::assertNotSame('yes', $session->render()->getComputedStyle($intro)['--test-active'] ?? null);
        $view->getRoot()->handlePointerGesture('down', 1, 2);
        $view->getRoot()->handlePointer(1, 2, true);
        self::assertNotSame('yes', $session->render()->getComputedStyle($save)['--test-active'] ?? null);
        self::assertSame($source, $document->saveHtml());
        self::assertSame($save, $view->getById('save'));
        self::assertSame($row, $save->parentElement);
    }

    #[DataProvider('densities')]
    public function testHidingAnAncestorRevokesItsCurrentGeometryAndItsDescendantsGeometry(Density $density)
    {
        [$tui, $view] = $this->mount($density);
        $session = $view->getSession();
        $save = $view->getById('save');
        $row = $save->parentElement;
        self::assertNotEmpty($session->render()->getBounds($save));
        $row->setAttribute('style', 'display:none');
        $session->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $result = $session->render();
        self::assertSame([], $result->getBounds($row));
        self::assertSame([], $result->getBounds($save));
        self::assertNotSame($save, $result->hitTest(16, 16));
        self::assertSame($save, $view->getById('save'));
        self::assertSame($row, $save->parentElement);
        $row->removeAttribute('style');
        $session->invalidate();
        $tui->processRender();
        self::assertNotEmpty($session->render()->getBounds($save));
        self::assertSame($save, $session->render()->hitTest(16, 16));
    }

    #[DataProvider('densities')]
    public function testHiddenAndInvisibleControlsStayOutOfDocumentNavigationAndHitTesting(Density $density)
    {
        [$tui, $view] = $this->mount($density, self::HIDDEN_HTML);
        $session = $view->getSession();
        $invisible = $view->getById('c');
        $tui->setFocus($view->getRoot());
        self::assertSame(['a', 'd'], $this->cycle($tui, $view, 2));
        self::assertSame('a', $session->getFocusedElement()?->id);
        $bounds = $session->render()->getBounds($invisible);
        self::assertNotEmpty($bounds);
        self::assertNotSame($invisible, $session->render()->hitTest($bounds[0]->x + 8, $bounds[0]->y));
        $view->getById('gone')->classList->remove('gone');
        $session->invalidate();
        $tui->requestRender();
        $tui->processRender();
        self::assertSame(['a', 'b', 'd'], $this->cycle($tui, $view, 3));
        self::assertSame('a', $session->getFocusedElement()?->id);
        self::assertSame([$view->getRoot()], $tui->getFocusManager()->getCycle());
        self::assertSame($invisible, $view->getById('c'));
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
        self::assertSame($intro, $view->elementAt($row, $column));
        self::assertSame('The introduction', $intro->closest('[title]')->getAttribute('title'));
        $intro->classList->add('gone');
        $session->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $target = $view->elementAt($row, $column);
        self::assertNotSame($intro, $target);
        self::assertNotSame('The introduction', $target?->closest('[title]')?->getAttribute('title'));
        self::assertSame([], $session->render()->getBounds($intro));
        self::assertSame($intro, $view->getById('intro'));
        $intro->classList->remove('gone');
        $session->invalidate();
        $tui->requestRender();
        $tui->processRender();
        self::assertSame($intro, $view->elementAt($row, $column));
        self::assertSame('The introduction', $intro->closest('[title]')->getAttribute('title'));
    }

    public static function densities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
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
            self::assertNotNull($focused);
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
        $view->getRoot()->setDensity($density)->setMediaContext(new MediaContext(50, 12, ColorScheme::Dark, $density));
        $view->mount($tui);
        $this->views[] = $view;
        $tui->start();
        $tui->processRender();

        return [$tui, $view];
    }
}
