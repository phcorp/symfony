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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;

/**
 * What is drawn over a field, at the cells of the screen.
 */
final class RectsDrawnOverDocumentTest extends TestCase
{
    private Tui $tui;
    private HtmlView $view;

    protected function tearDown(): void
    {
        $this->tui->stop();
    }

    public function testAnAbsoluteBoxOverAField()
    {
        $this->render('<input id="field"><div id="box" style="position: absolute; top: 0; left: 0; width: 6ch; background: red">box</div><div id="far" style="position: absolute; top: 5; left: 0">far</div>');

        $this->assertSame($this->view->getById('box'), $this->at(...$this->cell('field')), 'Drawn over the flow where it covers it');
        $this->assertSame($this->view->getById('field'), $this->at($this->cell('field')[0], 8), 'The field past it');
        $this->assertSame($this->view->getById('far'), $this->at(...$this->cell('far')), 'Drawn over the flow, where it does not cover the field');
        $this->assertNotSame($this->cell('field')[0], $this->cell('far')[0]);
        $this->assertSame($this->view->getById('box'), $this->at(...$this->cell('box')), 'Not under itself, nor under one after it that does not cover it');

        $this->render('<input id="field"><div id="box" style="position: absolute; top: 0; left: 0; width: 6ch; background: red">box</div><div id="far" style="position: absolute; top: 0; left: 2ch">far</div>');
        $this->assertSame($this->view->getById('far'), $this->at(0, 2), 'One after it in the document, of the same z-index, drawn over it');
        $this->assertSame($this->view->getById('box'), $this->at(0, 0));
    }

    public function testWhatIsAroundOrUnderAWidgetIsNotOverIt()
    {
        $this->render('<div id="box" style="position: absolute; top: 0; left: 0"><input id="inside"><div id="badge" style="position: absolute; top: 0; left: 0">!</div></div>
            <div id="under" style="position: absolute; z-index: -1; top: 0; left: 0">under</div>');
        $this->assertSame($this->view->getById('badge'), $this->at(0, 0), 'What is inside its box, over it');
        $this->assertSame($this->view->getById('inside'), $this->at(0, 2), 'Not the box it is in, nor what is under the flow');

        $this->render('<div id="box" style="position: absolute; top: 0; left: 0"><input id="inside"><div id="badge" style="position: absolute; top: 0; left: 0">!</div></div>
            <div id="under" style="position: absolute; z-index: -1; top: 0; left: 0">under</div>
            <div id="low" style="position: absolute; z-index: 1; top: 0; left: 0"><input id="low-field"></div>
            <div id="high" style="position: absolute; z-index: 2; top: 0; left: 0">high</div>');
        $this->assertSame($this->view->getById('high'), $this->at(0, 0), 'Stacked over its box');
        $this->assertSame($this->view->getById('low-field'), $this->at(0, 5), 'Stacked over the box of the field, its own field drawn');
        $this->assertSame($this->view->getById('high'), $this->at(0, 3), 'Only what is stacked over its box over it');
    }

    public function testAModalDialogIsOverTheForm()
    {
        $this->render('<input id="field"><dialog id="dialog"><input id="name"></dialog>');
        $this->assertSame($this->view->getById('field'), $this->at(...$this->cell('field')));
        $this->view->getSession()->showModal($this->view->getById('dialog'));
        $this->tui->requestRender();
        $this->tui->processRender();

        $this->assertNull($this->at(...$this->cell('field')), 'Under the modal dialog and its backdrop, the form inert');
        $this->assertSame($this->view->getById('name'), $this->at(...$this->cell('name')), 'Nothing over it');
    }

    public function testTheOpenListOfADropdown()
    {
        $this->render('<div><select id="color"><option>Red</option><option>Green</option></select></div><div><input id="below"></div>');
        $this->assertSame($this->view->getById('below'), $this->at(...$this->cell('below')), 'Closed');
        $select = $this->view->getById('color');
        $this->view->getSession()->showPicker($select);
        $this->tui->requestRender();
        $this->tui->processRender();

        $over = $this->at(...$this->cell('below'));
        $this->assertNotSame($this->view->getById('below'), $over, 'It covers the field');
        $this->assertTrue($over === $select || $select->contains($over), 'Its list');
    }

    public function testAStickyHeaderOverWhatIsScrolledUnderIt()
    {
        $lines = implode('', \array_map(static fn (int $i): string => '<p style="margin: 0">Line '.$i.'</p>', range(1, 8)));
        $this->render('<div id="box" style="overflow: auto; max-height: 4"><p id="head" style="position: sticky; top: 0; margin: 0">Header</p><div><input id="field"></div>'.$lines.'</div>');
        $this->assertSame($this->view->getById('field'), $this->at(...$this->cell('field')), 'Not stuck, in the flow');

        $this->view->getSession()->scroll($this->view->getById('box'), 0, 16);
        $this->tui->requestRender();
        $this->tui->processRender();
        $this->assertSame($this->cell('head')[0], $this->cell('field')[0], 'It covers the field');
        $this->assertSame($this->view->getById('head'), $this->at(...$this->cell('field')), 'Stuck, drawn over what is scrolled under it');
    }

    private function render(string $html): void
    {
        if (isset($this->tui)) {
            $this->tui->stop();
        }
        $this->tui = new Tui(null, new VirtualTerminal(40, 12));
        $this->view = (new HtmlBuilder())->build($html)->mount($this->tui);
        $this->tui->start();
        $this->tui->processRender();
    }

    /**
     * @return array{int, int}
     */
    private function cell(string $id): array
    {
        $bounds = $this->view->getSession()->render()->getBounds($this->view->getById($id));
        $this->assertNotSame([], $bounds);

        return [(int) floor($bounds[0]->y / 16), (int) floor($bounds[0]->x / 8)];
    }

    private function at(int $row, int $column): ?\Dom\Element
    {
        return $this->view->getSession()->render()->getElementAt(($column + .5) * 8, ($row + .5) * 16);
    }
}
