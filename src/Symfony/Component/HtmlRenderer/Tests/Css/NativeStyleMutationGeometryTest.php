<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class NativeStyleMutationGeometryTest extends TestCase
{
    #[DataProvider('provideGeometryChanges')]
    public function testNativeStyleMutationChangesTheImplementedGeometry(string $html, string $style, array $expected)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0}</style>'.$html, new RenderingContext(200, 100));
        $document = $session->getDocument();
        $target = $document->getElementById('target');
        $before = $session->render();
        $target->setAttribute('style', $style);
        $result = $session->render();
        $this->assertSame($target, $document->getElementById('target'));
        $this->assertNotSame($before, $result);
        $bounds = $result->getBounds($target)[0];
        $this->assertSame($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        $this->assertSame($result, $session->render());
    }

    public static function provideGeometryChanges(): iterable
    {
        yield 'width' => ['<div id="target" style="width:20px;height:10px"></div>', 'width:60px;height:10px', [0.0, 0.0, 60.0, 10.0]];
        yield 'box sizing and chrome' => ['<div id="target" style="width:20px;height:20px;padding:4px;border:1px solid;box-sizing:border-box"></div>', 'width:20px;height:20px;padding:4px;border:1px solid;box-sizing:content-box', [0.0, 0.0, 30.0, 30.0]];
        yield 'position' => ['<div style="position:relative;width:200px;height:100px"><div id="target" style="position:absolute;left:10px;top:10px;width:20px;height:10px"></div></div>', 'position:absolute;left:30px;top:20px;width:20px;height:10px', [30.0, 20.0, 20.0, 10.0]];
        yield 'display' => ['<div id="target" style="display:none;width:40px;height:10px"></div>', 'display:block;width:40px;height:10px', [0.0, 0.0, 40.0, 10.0]];
    }

    public function testFlexDirectionMutationMovesTheSameChild()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0}i{display:block;width:20px;height:10px;flex-shrink:0}</style><div id="parent" style="display:flex"><i></i><i id="child"></i></div>', new RenderingContext(200, 100));
        $parent = $session->getDocument()->getElementById('parent');
        $child = $session->getDocument()->getElementById('child');
        $this->assertSame(20.0, $session->render()->getBounds($child)[0]->x);
        $parent->setAttribute('style', 'display:flex;flex-direction:column');
        $bounds = $session->render()->getBounds($child)[0];
        $this->assertSame([0.0, 10.0], [$bounds->x, $bounds->y]);
        $this->assertSame($child, $session->getDocument()->getElementById('child'));
    }

    public function testGridTrackMutationMovesAndResizesTheSameChild()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0}i{display:block;height:10px}</style><div id="parent" style="display:grid;grid-template-columns:20px 30px"><i></i><i id="child"></i></div>', new RenderingContext(200, 100));
        $parent = $session->getDocument()->getElementById('parent');
        $child = $session->getDocument()->getElementById('child');
        $before = $session->render()->getBounds($child)[0];
        $this->assertSame([20.0, 30.0], [$before->x, $before->width]);
        $parent->setAttribute('style', 'display:grid;grid-template-columns:40px 50px');
        $after = $session->render()->getBounds($child)[0];
        $this->assertSame([40.0, 50.0], [$after->x, $after->width]);
        $this->assertSame($child, $session->getDocument()->getElementById('child'));
    }

    public function testConditionalRuleMutationUsesMediaAndStateWithoutReplacingTheNode()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0}#target{height:10px;width:20px}@media(min-width:150px){#target{width:40px}}#target:hover{width:60px}</style><div id="target"></div>', new RenderingContext(200, 100));
        $target = $session->getDocument()->getElementById('target');
        $this->assertSame(40.0, $session->render()->getBounds($target)[0]->width);
        $session->handlePointer(new PointerEvent('move', 1, 1));
        $this->assertSame(60.0, $session->render()->getBounds($target)[0]->width);
        $session->handlePointer(new PointerEvent('move', 199, 99));
        $session->setContext(new RenderingContext(100, 100));
        $this->assertSame(20.0, $session->render()->getBounds($target)[0]->width);
        $this->assertSame($target, $session->getDocument()->getElementById('target'));
    }

    public function testStylesheetInsertionAndRemovalInvalidateTheSameNativeElement()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0}#target{width:20px;height:10px}</style><div id="target"></div>', new RenderingContext(200, 100));
        $document = $session->getDocument();
        $target = $document->getElementById('target');
        $this->assertSame(20.0, $session->render()->getBounds($target)[0]->width);
        $style = $document->createElement('style');
        $style->textContent = '#target{width:60px}';
        $document->head->appendChild($style);
        $this->assertSame(60.0, $session->render()->getBounds($target)[0]->width);
        $style->remove();
        $this->assertSame(20.0, $session->render()->getBounds($target)[0]->width);
        $this->assertSame($target, $document->getElementById('target'));
    }

    public function testOverflowMutationClampsRetainedScrollStateToTheNewGeometry()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0}</style><div id="target" style="width:20px;height:10px;overflow-x:hidden;overflow-y:auto;scrollbar-width:none"><div style="width:100px;height:40px"></div></div>', new RenderingContext(200, 100));
        $target = $session->getDocument()->getElementById('target');
        $this->assertSame(80.0, $session->render()->getScrollGeometry($target)->maxX);
        $session->scroll($target, 50, 0);
        $this->assertSame(50.0, $session->render()->getScrollGeometry($target)->offsetX);
        $target->setAttribute('style', 'width:20px;height:10px;overflow-x:clip;overflow-y:auto;scrollbar-width:none');
        $geometry = $session->render()->getScrollGeometry($target);
        $this->assertFalse($geometry->horizontal);
        $this->assertSame(0.0, $geometry->maxX);
        $this->assertSame(0.0, $geometry->offsetX);
        $this->assertSame($target, $session->getDocument()->getElementById('target'));
    }

    public function testColorMutationUpdatesComputedStyleAndPortableTextPaint()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><p id="target" style="color:red">X</p>', new RenderingContext(200, 100));
        $target = $session->getDocument()->getElementById('target');
        $this->assertSame('red', $session->render()->getComputedStyle($target)['color']);
        $target->setAttribute('style', 'color:blue');
        $result = $session->render();
        $this->assertSame('blue', $result->getComputedStyle($target)['color']);
        $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame('#0000ff', $texts[0]['color']);
        $this->assertSame($target, $session->getDocument()->getElementById('target'));
    }
}
