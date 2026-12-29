<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class PaintOrderTest extends TestCase
{
    public function testPositionedDescendantEscapesStaticAndAutoZIndexAncestors()
    {
        foreach ([[], ['position' => 'relative', 'z-index' => 'auto']] as $parentStyle) {
            [$document, $front, $uncle, $fragment] = $this->overlap($parentStyle);
            $list = (new Painter())->paint($fragment);
            $this->assertSame(['Uncle', 'Front'], array_column($list->getOperations(), 'text'));
            $this->assertSame($front, (new RenderingResult($document, new \SplObjectStorage(), $fragment, $list))->getElementAt(5, 5));
        }
    }

    public function testOpacityIsolationAndTransformsContainDescendantStackLevels()
    {
        foreach ([['opacity' => '.5'], ['isolation' => 'isolate'], ['transform' => 'translate(0px)'], ['position' => 'relative', 'z-index' => '1']] as $parentStyle) {
            [$document, $front, $uncle, $fragment] = $this->overlap($parentStyle);
            $list = (new Painter())->paint($fragment);
            $this->assertSame(['Front', 'Uncle'], array_column($list->getOperations(), 'text'));
            $this->assertSame($uncle, (new RenderingResult($document, new \SplObjectStorage(), $fragment, $list))->getElementAt(5, 5));
        }
    }

    public function testNegativeDescendantIsAboveRootBackgroundButBelowNonContextFlow()
    {
        $negative = new Fragment(null, new Rect(0, 0, 20, 20), ['position' => 'absolute', 'z-index' => '-1', 'background-color' => 'red'], 'Negative');
        $flow = new Fragment(null, new Rect(0, 0, 20, 20), ['background-color' => 'blue'], 'Flow', [$negative]);
        $root = new Fragment(null, new Rect(0, 0, 20, 20), ['background-color' => 'white'], null, [$flow]);
        $operations = (new Painter())->paint($root)->getOperations();
        $this->assertSame(['rectangle', 'rectangle', 'text', 'rectangle', 'text'], array_column($operations, 'type'));
        $this->assertSame(['#ffffff', '#ff0000', '#000000', '#0000ff', '#000000'], array_column($operations, 'color'));
        $this->assertSame(['Negative', 'Flow'], array_column($operations, 'text'));
    }

    public function testNegativeLayerInsideContextIsBetweenItsBackgroundAndContent()
    {
        $negative = new Fragment(null, new Rect(0, 0, 20, 20), ['position' => 'absolute', 'z-index' => '-1'], 'Negative');
        $context = new Fragment(null, new Rect(0, 0, 20, 20), ['opacity' => '.5', 'background-color' => 'blue'], 'Flow', [$negative]);
        $root = new Fragment(null, new Rect(0, 0, 20, 20), [], null, [$context]);
        $operations = (new Painter())->paint($root)->getOperations();
        $this->assertSame(['push-opacity', 'rectangle', 'text', 'text', 'pop-opacity'], array_column($operations, 'type'));
        $this->assertSame(['Negative', 'Flow'], array_column($operations, 'text'));
    }

    public function testLinePartsOfAnInlineBoxCompositeAsOneGroup()
    {
        // Like Chrome, which paints the overlap of the lines of an inline box with opacity:.5 once at half opacity
        $span = \Dom\HTMLDocument::createEmpty()->createElement('span');
        $style = ['display' => 'inline', 'opacity' => '.5', 'filter' => 'grayscale(1)'];
        $first = new Fragment($span, new Rect(40, 0, 60, 8), $style, 'aa');
        $second = new Fragment($span, new Rect(0, 6, 30, 8), $style, 'bb');
        $other = new Fragment(\Dom\HTMLDocument::createEmpty()->createElement('span'), new Rect(30, 6, 30, 8), $style, 'cc');
        $operations = (new Painter())->paint(new Fragment(null, new Rect(0, 0, 100, 14), [], null, [$first, $second, $other]))->getOperations();
        $this->assertSame(['push-opacity', 'push-filter', 'text', 'text', 'pop-filter', 'pop-opacity', 'push-opacity', 'push-filter', 'text', 'pop-filter', 'pop-opacity'], array_column($operations, 'type'));
        $this->assertSame([[0.0, 0.0, 100.0, 14.0], [30.0, 6.0, 30.0, 8.0]], \array_map(static fn (array $operation): array => [$operation['x'], $operation['y'], $operation['width'], $operation['height']], array_values(array_filter($operations, static fn (array $operation): bool => 'push-filter' === $operation['type']))));
    }

    public function testEscapedLayerKeepsHitTestingOrderWithoutIntermediateOverflowClip()
    {
        [$document, $front, $uncle, $fragment] = $this->overlap(['overflow' => 'hidden'], new Rect(0, 0, 10, 10));
        $list = (new Painter())->paint($fragment);
        $operations = $list->getOperations();
        $this->assertSame(['Uncle', 'Front'], array_column($operations, 'text'));
        $this->assertSame(['text', 'text'], array_column($operations, 'type'));
        $result = new RenderingResult($document, new \SplObjectStorage(), $fragment, $list);
        $this->assertSame($front, $result->getElementAt(5, 5));
        $this->assertSame($front, $result->getElementAt(15, 5));
        $this->assertSame($operations, (new Painter())->paint($fragment)->getOperations());
    }

    public function testPositionedContainingBlockRetainsItsOverflowClip()
    {
        [$document, $front, $uncle, $fragment] = $this->overlap(['overflow' => 'hidden', 'position' => 'relative'], new Rect(0, 0, 10, 10));
        $list = (new Painter())->paint($fragment);
        $operations = $list->getOperations();
        $this->assertSame(['Uncle', 'Front'], array_column($operations, 'text'));
        $this->assertSame(['push-clip', 'text', 'pop-clip'], array_column(\array_slice($operations, -3), 'type'));
        $result = new RenderingResult($document, new \SplObjectStorage(), $fragment, $list);
        $this->assertSame($front, $result->getElementAt(5, 5));
        $this->assertSame($uncle, $result->getElementAt(15, 5));
        $this->assertSame($operations, (new Painter())->paint($fragment)->getOperations());
    }

    private function overlap(array $parentStyle, ?Rect $parentBounds = null): array
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><main><section id="parent"><button id="front">Front</button></section><button id="uncle">Uncle</button></main>');
        $front = $document->querySelector('#front');
        $uncle = $document->querySelector('#uncle');
        $parent = new Fragment($document->querySelector('#parent'), $parentBounds ?? new Rect(0, 0, 20, 20), $parentStyle, null, [new Fragment($front, new Rect(0, 0, 20, 20), ['position' => 'absolute', 'z-index' => '100'], 'Front')]);
        $fragment = new Fragment($document->querySelector('main'), new Rect(0, 0, 20, 20), [], null, [$parent, new Fragment($uncle, new Rect(0, 0, 20, 20), ['position' => 'absolute', 'z-index' => '2'], 'Uncle')]);

        return [$document, $front, $uncle, $fragment];
    }
}
