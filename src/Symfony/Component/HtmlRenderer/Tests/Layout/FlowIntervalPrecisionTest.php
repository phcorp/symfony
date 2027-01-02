<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\FlowGeometry;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FlowIntervalPrecisionTest extends TestCase
{
    public function testAnUnobstructedIntervalKeepsItsIndependentFractionalWidth()
    {
        foreach ([0.1, 100.1, 1e16, -1e16] as $origin) {
            $this->assertSame([$origin, .25], FlowGeometry::interval([], $origin, 0, .25, 16));
            $this->assertSame([$origin, .25], FlowGeometry::interval([['side' => 'left', 'bounds' => new Rect($origin, 32, .125, 16)]], $origin, 0, .25, 16));
        }
    }

    public function testLeftFloatWidthsAreAppliedRelativeToTheContainingOrigin()
    {
        $this->assertSame([128.125, .125], FlowGeometry::interval([['side' => 'left', 'bounds' => new Rect(124, 0, 4.125, 16)]], 128, 0, .25, 16));
        $this->assertSame([1e16, .125], FlowGeometry::interval([['side' => 'left', 'bounds' => new Rect(1e16, 0, .125, 16)]], 1e16, 0, .25, 16));
    }

    public function testRightAndOpposingFloatsKeepFractionalRemainders()
    {
        $this->assertSame([128.0, .125], FlowGeometry::interval([['side' => 'right', 'bounds' => new Rect(128.125, 0, .125, 16)]], 128, 0, .25, 16));
        $this->assertSame([128.0625, .125], FlowGeometry::interval([['side' => 'left', 'bounds' => new Rect(126, 0, 2.0625, 16)], ['side' => 'right', 'bounds' => new Rect(128.1875, 0, .0625, 16)]], 128, 0, .25, 16));
        $this->assertSame([128.0, .25], FlowGeometry::interval([['side' => 'left', 'bounds' => new Rect(0, 0, 1, 16)], ['side' => 'right', 'bounds' => new Rect(256, 0, 1, 16)]], 128, 0, .25, 16));
    }

    public function testVerticallyTouchingAndEmptyFloatsDoNotReduceTheInterval()
    {
        foreach ([new Rect(128, 16, .125, 16), new Rect(128, -16, .125, 16), new Rect(128, 0, .125, 0)] as $bounds) {
            $this->assertSame([128.0, .25], FlowGeometry::interval([['side' => 'left', 'bounds' => $bounds]], 128, 0, .25, 16));
        }
    }

    public function testFiniteOppositeOriginsDoNotMakeTheReturnedBoundaryInfinite()
    {
        $this->assertSame([1e308, 0.0], FlowGeometry::interval([['side' => 'left', 'bounds' => new Rect(1e308, 0, 0, 16)]], -1e308, 0, 1e308, 16));
        $this->assertSame([1e308, 0.0], FlowGeometry::interval([['side' => 'right', 'bounds' => new Rect(-1e308, 0, 0, 16)]], 1e308, 0, .25, 16));
    }

    public function testFractionalTypographyDoesNotGenerateEmptyFloatAvoidanceLines()
    {
        foreach ([['font-size:10px', 'font-size:10.001px'], ['letter-spacing:0px', 'letter-spacing:.00001px'], ['font-size:10px;letter-spacing:0px;font-weight:400', 'font-size:10.001px;letter-spacing:.00001px;font-weight:400.001']] as [$before, $style]) {
            $html = '<!doctype html><style>html,body,p{margin:0;font:16px/16px monospace}body{width:800px}</style><p style="'.$before.'">Paragraph 0 has ordinary words and <a href="/zero">a link</a>.</p><p style="'.$style.'">Paragraph 1 has ordinary words and <a href="/one">a link</a>.</p>';
            $document = \Dom\HTMLDocument::createFromString($html);
            $source = $document->saveHtml();
            $result = (new HtmlRenderer())->render($document, new RenderingContext(800, 400));
            $this->assertSame($source, $document->saveHtml());
            $paragraphs = $result->getDocument()->querySelectorAll('p');
            $this->assertSame(0.0, $result->getBounds($paragraphs[0])[0]->y);
            $this->assertSame(16.0, $result->getBounds($paragraphs[1])[0]->y);
            $this->assertSame(16.0, $result->getBounds($paragraphs[1])[0]->height);
            $this->assertSame(32.0, $result->getLayout()->bounds->height);
            $this->assertLessThan(30, \count($result->getDisplayList()->getOperations()));
        }
    }
}
