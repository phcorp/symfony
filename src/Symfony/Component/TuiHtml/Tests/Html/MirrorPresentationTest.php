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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\ProfilesTrait;

class MirrorPresentationTest extends TestCase
{
    use ProfilesTrait;

    #[DataProvider('profiles')]
    public function testMixedNativeGroupsEnrichTextWithoutChangingSelectorTopology(Density $density, int $scale)
    {
        $view = new HtmlBuilder()->build('<!DOCTYPE html><div id="d">A<span>B</span><input id="i">C<strong>D</strong><p id="p">block</p>E</div><p id="empty"></p>');
        $document = $view->getDocument();
        $elements = iterator_to_array($document->querySelectorAll('*'), false);
        $empty = iterator_to_array($document->querySelectorAll(':empty'), false);
        $parent = $view->getById('d');
        $input = $view->getById('i');
        $native = new InputWidget();
        $view->getNativeContentRegistry()->register($input, $native);
        $source = $document->saveHtml();
        $text = $parent->firstChild;
        $this->render($view, $density, $scale);
        $this->assertSame('ABCDblockE', $parent->textContent);
        $this->assertSame($elements, iterator_to_array($document->querySelectorAll('*'), false));
        $this->assertSame($empty, iterator_to_array($document->querySelectorAll(':empty'), false));
        $this->assertNull($text->previousSibling);
        $this->assertSame($native, $view->getNativeContentRegistry()->getWidget($input));
        $this->assertSame($source, $document->saveHtml());
        $this->render($view, $density, $scale);
        $this->assertSame($text, $parent->firstChild);
        $this->assertSame('ABCDblockE', $parent->textContent);
        $paragraph = $view->getById('p');
        $paragraph->textContent = 'changed';
        $view->getSession()->invalidate();
        $this->assertStringContainsString('changed', $this->render($view, $density, $scale));
        $this->assertSame('ABCDchangedE', $parent->textContent);
        $this->assertSame($paragraph, $view->getById('p'));
        $paragraph->replaceChildren();
        $view->getSession()->invalidate();
        $this->render($view, $density, $scale);
        $this->assertTrue($paragraph->matches(':empty'));
        $this->assertSame($elements, iterator_to_array($document->querySelectorAll('*'), false));
        $this->assertSame($text, $parent->firstChild);
        $this->assertSame($input, $view->getById('i'));
    }

    #[DataProvider('profiles')]
    public function testNativeMovesKeepActualMirrorIdentitiesAndTextOrder(Density $density, int $scale)
    {
        $view = new HtmlBuilder()->build('<!DOCTYPE html><div id="d">A<input id="i">B<p id="p">block</p>E</div>');
        $parent = $view->getById('d');
        $input = $view->getById('i');
        $native = new InputWidget();
        $view->getNativeContentRegistry()->register($input, $native);
        $this->render($view, $density, $scale);
        $nodes = [$parent->firstChild, $input, $input->nextSibling];
        $row = $view->getDocument()->createDocumentFragment();
        foreach ($nodes as $node) {
            $row->appendChild($node);
        }
        $parent->appendChild($row);
        $view->getSession()->invalidate();
        $this->render($view, $density, $scale);
        $this->assertSame($input, $view->getById('i'));
        $this->assertSame($native, $view->getNativeContentRegistry()->getWidget($input));
        $this->assertSame('blockEAB', $parent->textContent);
        $this->assertSame($nodes, \array_slice(iterator_to_array($parent->childNodes, false), -3));
    }

    #[DataProvider('profiles')]
    public function testPreparedMirrorUsesCoreBoxesLayoutAndPaintingWithLiveNativeLeaf(Density $density, int $scale)
    {
        $view = new HtmlBuilder()->build('<!DOCTYPE html><style>p{margin:0}input{width:10ch}</style><div>A<span>B</span><input id="i" value="old">C<strong>D</strong><p>block</p>E</div>');
        $element = $view->getById('i');
        $native = new InputWidget();
        $native->setValue('fresh');
        $view->getNativeContentRegistry()->register($element, $native);
        $text = $this->render($view, $density, $scale);
        $this->assertStringContainsString('fresh', $text);
        $this->assertStringContainsString('block', $text);
        $this->assertStringContainsString('E', $text);
        $this->assertSame($native, $view->getNativeContentRegistry()->getWidget($element));
        $this->assertSame($element, $view->getById('i'));
        $this->assertSame('old', $element->getAttribute('value'));
        $result = $view->getSession()->render();
        $this->assertSame($view->getDocument(), $result->getDocument());
        $this->assertNotEmpty($result->getBounds($element));
        $this->assertStringNotContainsString('Symfony', json_encode($result->getDisplayList()->getOperations(), \JSON_THROW_ON_ERROR));
    }

    private function render(HtmlView $view, Density $density, int $scale): string
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(40, 10);
            $screen->write($terminal->consumeOutput());

            return $screen->getScreen();
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
