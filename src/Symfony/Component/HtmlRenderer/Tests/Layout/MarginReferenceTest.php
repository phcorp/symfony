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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class MarginReferenceTest extends TestCase
{
    public function testNegativeTopMarginsMoveFlexAndGridItemsOverTheirContainerBorder()
    {
        foreach (['flex', 'grid'] as $display) {
            $result = $this->render('<div id="d" style="display:'.$display.';border:1px solid"><p id="a" style="margin-top:-16px">One</p></div>');
            $this->assertSame(-15.0, $result->getBounds($result->getDocument()->getElementById('a'))[0]->y);
            $this->assertSame(2.0, $result->getBounds($result->getDocument()->getElementById('d'))[0]->height);
        }
    }

    public function testNegativeMarginCanMoveAChildAboveItsParentsGeneratedFirstLine()
    {
        $result = $this->render('<style>#d::before{content:"BEF";display:block}</style><p>A</p><p>B</p><div id="d"><p id="c" style="text-align:right;margin-top:-32px">C</p><p id="e">D</p></div>');
        $d = $result->getDocument()->getElementById('d');
        $this->assertSame(32.0, $result->getBounds($d, 'before')[0]->y);
        $this->assertSame(16.0, $result->getBounds($result->getDocument()->getElementById('c'))[0]->y);
        $this->assertSame(32.0, $result->getBounds($result->getDocument()->getElementById('e'))[0]->y);
    }

    public function testTableCaptionCanWrapAtItsMinContentWidth()
    {
        $result = $this->render('<table id="t" style="border:1px solid;border-spacing:0"><caption id="c" style="margin-top:-1px;border:1px solid">a b</caption><tr><td style="padding:0">x</td></tr></table>');
        $this->assertSame(10.0, $result->getBounds($result->getDocument()->getElementById('t'))[0]->width);
        $this->assertSame(34.0, $result->getBounds($result->getDocument()->getElementById('c'))[0]->height);
        $ops = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(['a', 'b', 'x'], array_column($ops, 'text'));
        $this->assertSame([0.0, 16.0, 34.0], array_column($ops, 'y'));
    }

    public function testContentBoxHeightRetainsBothBorders()
    {
        $result = $this->render('<div id="d" style="border:1px solid;height:48px;overflow:auto"><p>p1</p><p>p2</p><p>p3</p><p>p4</p><p style="margin-bottom:-16px">p5</p></div>');
        $this->assertSame(50.0, $result->getBounds($result->getDocument()->getElementById('d'))[0]->height);
        $scroll = $result->getScrollGeometry($result->getDocument()->getElementById('d'));
        $this->assertSame(48.0, $scroll->port->height);
        $this->assertSame(80.0, $scroll->content->height);
    }

    public function testVisibleOverflowIsNotImplicitlyClippedByMaxHeight()
    {
        $result = $this->render('<div id="d" style="border:1px solid;max-height:0"><p id="b" style="margin-top:-16px">B</p></div><p id="c">C</p>');
        $this->assertSame(-15.0, $result->getBounds($result->getDocument()->getElementById('b'))[0]->y);
        $this->assertSame(2.0, $result->getBounds($result->getDocument()->getElementById('d'))[0]->height);
        $this->assertSame($result->getDocument()->getElementById('c'), $result->getElementAt(20, 8));
        $this->assertSame('B', array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']))[0]['text']);
    }

    public function testFractionalNegativeMarginKeepsItsExactCssOverlap()
    {
        $result = $this->render('<div id="a" style="border:1px solid">top</div><div id="b" style="border:1px solid;margin-top:-1px"><p style="margin-top:-16px">blk</p></div>');
        $a = $result->getBounds($result->getDocument()->getElementById('a'))[0];
        $b = $result->getBounds($result->getDocument()->getElementById('b'))[0];
        $this->assertSame(18.0, $a->height);
        $this->assertSame(17.0, $b->y);
        $this->assertSame(1.0, $a->y + $a->height - $b->y);
    }

    private function render(string $html): RenderingResult
    {
        return (new HtmlRenderer())->render('<style>body{font:16px/16px monospace}p{margin:0}</style>'.$html, new RenderingContext(160, 160, null, null, null, null, [], ''));
    }
}
