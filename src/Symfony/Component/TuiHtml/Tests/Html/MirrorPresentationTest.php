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

class MirrorPresentationTest extends TestCase
{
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
        self::assertSame('ABCDblockE', $parent->textContent);
        self::assertSame($elements, iterator_to_array($document->querySelectorAll('*'), false));
        self::assertSame($empty, iterator_to_array($document->querySelectorAll(':empty'), false));
        self::assertNull($text->previousSibling);
        self::assertSame($native, $view->getNativeContentRegistry()->getWidget($input));
        self::assertSame($source, $document->saveHtml());
        $this->render($view, $density, $scale);
        self::assertSame($text, $parent->firstChild);
        self::assertSame('ABCDblockE', $parent->textContent);
        $paragraph = $view->getById('p');
        $paragraph->textContent = 'changed';
        $view->getSession()->invalidate();
        self::assertStringContainsString('changed', $this->render($view, $density, $scale));
        self::assertSame('ABCDchangedE', $parent->textContent);
        self::assertSame($paragraph, $view->getById('p'));
        $paragraph->replaceChildren();
        $view->getSession()->invalidate();
        $this->render($view, $density, $scale);
        self::assertTrue($paragraph->matches(':empty'));
        self::assertSame($elements, iterator_to_array($document->querySelectorAll('*'), false));
        self::assertSame($text, $parent->firstChild);
        self::assertSame($input, $view->getById('i'));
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
        self::assertSame($input, $view->getById('i'));
        self::assertSame($native, $view->getNativeContentRegistry()->getWidget($input));
        self::assertSame('blockEAB', $parent->textContent);
        self::assertSame($nodes, \array_slice(iterator_to_array($parent->childNodes, false), -3));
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
        self::assertStringContainsString('fresh', $text);
        self::assertStringContainsString('block', $text);
        self::assertStringContainsString('E', $text);
        self::assertSame($native, $view->getNativeContentRegistry()->getWidget($element));
        self::assertSame($element, $view->getById('i'));
        self::assertSame('old', $element->getAttribute('value'));
        $result = $view->getSession()->render();
        self::assertSame($view->getDocument(), $result->getDocument());
        self::assertNotEmpty($result->getBounds($element));
        self::assertStringNotContainsString('Symfony', json_encode($result->getDisplayList()->getOperations(), \JSON_THROW_ON_ERROR));
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private function render(HtmlView $view, Density $density, int $scale): string
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $view->getRoot()->setMediaContext(new MediaContext(40, 10)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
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
