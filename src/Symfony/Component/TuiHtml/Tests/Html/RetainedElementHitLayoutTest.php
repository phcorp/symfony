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
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedElementHitLayoutTest extends TestCase
{
    private const HTML = [
        'testADialogShowsWhenOpen' => '<main><dialog id="d"><p>Hello</p></dialog></main>',
        'testGridItemsAreHitAtTheirPlace' => '<style>.g { display: grid; grid-template-columns: 1fr 1fr; gap: 1 2ch }</style>
            <div class="g" id="g"><p id="a">a</p><p id="b">b</p><p id="c">c</p></div>',
        'testANegativeZIndexDoesNotTakeThePointer' => '<div style="position: relative"><p id="text">Over it</p><div id="under" style="position: absolute; top: 0; left: 0; width: 20ch; height: 2; background: blue; z-index: -1"></div><div id="over" style="position: absolute; top: 0; left: 30; width: 5ch; height: 1; background: red"></div></div>',
        'testWhatABoxThatClipsCutsOfAnAbsoluteElementDoesNotTakeThePointer' => '<div style="position: relative; overflow: hidden; width: 10ch; height: 3"><div id="panel" style="position: absolute; top: 1; left: 2; width: 20ch; height: 5; background: blue"><p id="item">item</p></div></div><p id="after">after the card</p>',
        'moved-before' => '<div style="overflow: hidden; height: 4em"><p id="a">A<br>A2</p><div><p id="t"><a href="#x">x</a><br><a href="#y">y</a><br><a href="#z">z</a></p></div></div><p id="after">after</p>',
        'moved-after' => '<div style="overflow: hidden; height: 4em"><p id="a">A</p><div><p id="t"><a href="#x">x</a><br><a href="#y">y</a><br><a href="#z">z</a></p></div></div><p id="after">after</p>',
        'testWhatABoxThatClipsCutsOfATransparentAbsoluteElementDoesNotTakeThePointer' => '<div style="position: relative; overflow: hidden; width: 10ch; height: 3"><div id="panel" style="position: absolute; top: 1; left: 2; width: 20ch; height: 5; opacity: 0">x</div></div><p id="after">after the card</p>',
        'testARaisedRelativeElementTakesThePointerOverALowerAbsoluteOne' => '<div style="position: relative"><p id="raised" style="position: relative; width: 10ch; background: red; z-index: 2">Raised</p><div id="badge" style="position: absolute; top: 0; left: 0; width: 5ch; height: 1; background: blue; z-index: 1"></div></div>',
        'testThePointerFollowsTheStackingContexts' => '<div id="context" style="position: relative; z-index: 1; width: 20ch"><p>Context</p><p id="inner" style="position: absolute; top: 0; left: 0; width: 10ch; background: blue; z-index: 100">Inner</p></div><p id="sibling" style="position: relative; top: -1; left: 4; width: 10ch; background: red; z-index: 2">Sibling</p>',
    ];
    private array $mounted = [];

    #[DataProvider('densities')]
    public function testANegativeLayerIsBelowFlowContentAndAnAutomaticPositionedLayer(Density $density)
    {
        [$view] = $this->mount(self::HTML['testANegativeZIndexDoesNotTakeThePointer'], $density, 40, 6);
        self::assertSame('text', $view->elementAt(0, 2)?->id);
        self::assertSame('over', $view->elementAt(0, 31)?->id);
    }

    #[DataProvider('densities')]
    public function testAnAbsoluteElementCannotBeHitOutsideItsOverflowClip(Density $density)
    {
        [$view] = $this->mount(self::HTML['testWhatABoxThatClipsCutsOfAnAbsoluteElementDoesNotTakeThePointer'], $density);
        self::assertSame('item', $view->elementAt(1, 3)?->id);
        $outside = $view->elementAt(1, 15);
        self::assertNotSame('panel', $outside?->id);
        self::assertSame('after', $view->elementAt(3, 3)?->id);
        self::assertNull($outside?->closest('#panel'));
    }

    #[DataProvider('densities')]
    public function testTransparentPositionedContentRetainsItsSourceOwnerAndClip(Density $density)
    {
        [$view] = $this->mount(self::HTML['testWhatABoxThatClipsCutsOfATransparentAbsoluteElementDoesNotTakeThePointer'], $density);
        self::assertSame($view->getById('panel'), $view->elementAt(1, 3));
        self::assertSame('after', $view->elementAt(3, 3)?->id);
    }

    #[DataProvider('densities')]
    public function testARaisedRelativeBoxIsAboveALowerPositionedBox(Density $density)
    {
        [$view] = $this->mount(self::HTML['testARaisedRelativeElementTakesThePointerOverALowerAbsoluteOne'], $density, 40, 6);
        self::assertSame('raised', $view->elementAt(0, 2)?->id);
    }

    #[DataProvider('densities')]
    public function testNestedStackingLevelsCannotEscapeTheirParentContext(Density $density)
    {
        [$view] = $this->mount(self::HTML['testThePointerFollowsTheStackingContexts'], $density, 40, 6);
        self::assertSame('sibling', $view->elementAt(0, 5)?->id);
        self::assertSame('inner', $view->elementAt(0, 2)?->id);
    }

    #[DataProvider('densities')]
    public function testNativeOpenAttributesProduceTheOriginalThreeRowDialog(Density $density)
    {
        [$view, $tui] = $this->mount(self::HTML['testADialogShowsWhenOpen'], $density);
        $dialog = $view->getById('d');
        self::assertSame([], $view->getSession()->render()->getBounds($dialog));
        $dialog->setAttribute('open', '');
        $view->getSession()->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $bounds = $view->getSession()->render()->getBounds($dialog);
        self::assertNotEmpty($bounds);
        self::assertSame(48.0, $bounds[0]->height);
        self::assertSame($dialog, $view->getById('d'));
    }

    #[DataProvider('densities')]
    public function testGridGeometryAndCellTargetsFollowTextMutation(Density $density)
    {
        [$view, $tui] = $this->mount(self::HTML['testGridItemsAreHitAtTheirPlace'], $density);
        $this->assertCellPosition($view, 'a', 0, 0);
        $this->assertCellPosition($view, 'b', 0, 21);
        $this->assertCellPosition($view, 'c', 2, 0);
        self::assertSame('b', $view->elementAt(0, 22)?->id);
        $a = $view->getById('a');
        self::assertSame('p', $a->localName);
        $a->textContent = 'a text long enough to wrap onto two rows';
        $view->getSession()->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $this->assertCellPosition($view, 'c', 4, 0);
        self::assertSame($a, $view->getById('a'));
        self::assertSame('c', $view->elementAt(4, 0)?->id);
    }

    #[DataProvider('densities')]
    public function testContentMovingIntoAnOverflowClipHasTheFreshGeometryAndSourceTarget(Density $density)
    {
        [$view, $tui] = $this->mount(self::HTML['moved-before'], $density, 30, 10);
        $t = $view->getById('t');
        self::assertSame('after', $view->elementAt(4, 0)?->id);
        $view->getById('a')->textContent = 'A';
        $view->getSession()->invalidate();
        $tui->requestRender();
        $tui->processRender();
        [$fresh] = $this->mount(self::HTML['moved-after'], $density, 30, 10);
        $target = $view->elementAt(3, 0);
        self::assertInstanceOf(\Dom\Element::class, $target);
        self::assertSame($t, $target->closest('#t'));
        self::assertSame('a', $target->localName);
        self::assertSame('#z', $target->getAttribute('href'));
        $updated = $view->getSession()->render()->getBounds($t)[0];
        $rebuilt = $fresh->getSession()->render()->getBounds($fresh->getById('t'))[0];
        self::assertEquals($rebuilt, $updated);
        self::assertSame(16.0, $updated->y);
        self::assertSame(48.0, $updated->height);
        self::assertSame($t, $view->getById('t'));
    }

    public static function densities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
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
        self::assertNotEmpty($bounds);
        self::assertSame($row * 16.0, $bounds[0]->y);
        self::assertSame($column * 8.0, $bounds[0]->x);
    }

    private function mount(string $html, Density $density, int $columns = 40, int $rows = 8): array
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setDensity($density)->setMediaContext(new MediaContext($columns, $rows, ColorScheme::Dark, $density));
        $tui = new Tui(null, new VirtualTerminal($columns, $rows));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();

        return [$view, $tui];
    }
}
