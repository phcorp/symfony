<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\ScrollGeometry;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\RenderingResult;

class RenderingResultRevealBoundsTest extends TestCase
{
    public function testBoundsUseCurrentScrollTranslatedCoordinatesAndRetainFractionalClamps()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div></div>');
        $element = $document->querySelector('div');
        $geometry = new ScrollGeometry(new Rect(0, 0, 10, 10), new Rect(0, 0, 50, 50), 1.5, 1.5);
        $fragment = new Fragment($element, new Rect(0, 0, 10, 10), [], null, [], null, null, [], null, null, null, $geometry);
        $result = new RenderingResult($document, new \SplObjectStorage(), $fragment, new DisplayList([]));
        $this->assertSame([1.5, 11.75], $result->getScrollOffsetToRevealBounds(new Rect(2, 18.25, 2, 2), $element));
        $this->assertSame([0.25, 1.5], $result->getScrollOffsetToRevealBounds(new Rect(-1.25, 2, .5, 2), $element));
        $this->assertSame([40.0, 40.0], $result->getScrollOffsetToRevealBounds(new Rect(100, 100, 1, 1), $element));
        $this->assertSame([1.5, 19.75], $result->getScrollOffsetToRevealBounds(new Rect(2, 18.25, 2, 2), $element, ['nearest', 'start']));
        $this->assertSame([3.5, 19.75], $result->getScrollOffsetToRevealBounds(new Rect(2, 18.25, 2, 2), $element, ['start', 'start']));
        $this->assertSame([40.0, 40.0], $result->getScrollOffsetToRevealBounds(new Rect(100, 100, 1, 1), $element, ['start', 'start']));
        $this->assertNull($result->getScrollOffsetToRevealBounds(new Rect(0, 0, 1, 1), $document->documentElement));
    }

    public function testFirstBoundsAreTheFirstOfTheBoundsInScrolledAndTransformedContainers()
    {
        $session = (new \Symfony\Component\HtmlRenderer\HtmlRenderer())->createSession('<p>Before</p><div id="port" style="height:60px;overflow:auto;transform:translate(3px,5px)">'.str_repeat('<p>Line</p>', 8).'<p id="target">Target</p><p>After <b id="inline">bold</b></p></div>', new \Symfony\Component\HtmlRenderer\RenderingContext(400, 300));
        $session->render();
        $session->scroll($session->getDocument()->getElementById('port'), 0, 80);
        foreach (['target', 'port', 'inline'] as $id) {
            $result = $session->render();
            $element = $session->getDocument()->getElementById($id);
            $first = $result->getFirstBounds($element);

            $this->assertNotNull($first);
            $this->assertEquals($result->getBounds($element)[0], $first, $id);
            $session->getDocument()->body->classList->toggle('next');
        }
    }

    public function testFirstBoundsOfOutOfFlowAndTopLayerContent()
    {
        $html = '<div style="position:relative;height:40px"><p>Flow</p><span id="absolute" style="position:absolute;top:30px;left:20px;display:block">Absolute</span></div>'
            .'<div id="fixed" style="position:fixed;bottom:0;right:0">Fixed</div>'
            .'<div style="transform:translateX(7px)"><p id="float" style="float:right">Float</p></div>'
            .'<dialog id="dialog"><p id="inside">Modal</p><div id="popover" popover>Popover</div></dialog>';
        $session = (new \Symfony\Component\HtmlRenderer\HtmlRenderer())->createSession($html, new \Symfony\Component\HtmlRenderer\RenderingContext(400, 300));
        $session->render();
        $session->showModal($session->getDocument()->getElementById('dialog'));
        $session->showPopover($session->getDocument()->getElementById('popover'));
        self::assertSameFirstBounds($session, ['absolute', 'fixed', 'float', 'inside', 'popover']);
    }

    public function testFirstBoundsOfPickerOptions()
    {
        $session = (new \Symfony\Component\HtmlRenderer\HtmlRenderer())->createSession('<p>Before</p><select id="select">'.str_repeat('<option>Option</option>', 30).'<option id="last">Last</option></select>', new \Symfony\Component\HtmlRenderer\RenderingContext(400, 300));
        $session->render();
        $select = $session->getDocument()->getElementById('select');
        $session->showPicker($select);
        $option = $select->firstElementChild;
        $option->id = 'first';
        self::assertSameFirstBounds($session, ['first', 'last']);
    }

    /** @param list<string> $ids */
    private static function assertSameFirstBounds(\Symfony\Component\HtmlRenderer\RenderSession $session, array $ids): void
    {
        $document = $session->getDocument();
        foreach ($ids as $id) {
            $result = $session->render();
            $element = $document->getElementById($id);
            $first = $result->getFirstBounds($element);

            self::assertNotNull($first, $id);
            self::assertEquals($result->getBounds($element)[0], $first, $id);
            $document->body->classList->toggle('next');
        }
    }

    public function testPhysicalAxesKeepNearestHorizontalAndStartVerticalThroughNestedTransforms()
    {
        $session = new \Symfony\Component\HtmlRenderer\HtmlRenderer()->createSession(
            '<style>#outer{width:200px;height:150px;overflow:auto;transform:translate(11.5px,7.25px)}'
            .'#inner{width:60.5px;height:40.25px;overflow:auto;transform:translate(5px,3px)}'
            .'#target{margin-left:100.25px;margin-top:50.75px;width:10.5px;height:8.25px}#tail{height:100.5px}'
            .'</style><div id="outer"><div id="inner"><div id="target"></div><div id="tail"></div></div></div>',
            new \Symfony\Component\HtmlRenderer\RenderingContext(320, 240),
        );
        $result = $session->render();
        $document = $session->getDocument();
        $inner = $document->getElementById('inner');
        $target = $document->getElementById('target');
        $this->assertSame([50.25, 18.75], $result->getScrollOffsetToReveal($target, $inner));
        $this->assertSame([50.25, 50.75], $result->getScrollOffsetToReveal($target, $inner, false, ['nearest', 'start']));
        $this->assertSame([50.25, 50.75], $result->getScrollOffsetToReveal($target, $inner, false, ['start', 'start']));
    }
}
