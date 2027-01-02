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

final class ClearanceMarginsTest extends TestCase
{
    public function testGeneratedFirstChildKeepsClearanceFromAnExternalFloat()
    {
        $result = (new HtmlRenderer())->render('<style>body{font:16px/16px monospace}p{margin:0}#d::before{content:"BEF";display:block;clear:both}</style><div style="float:left;width:16px;height:32px">F</div><div id="d"><p id="c" style="margin-top:-16px">C</p></div>', new RenderingContext(160, 160, null, null, null, null, [], ''));
        $d = $result->getDocument()->getElementById('d');
        $c = $result->getDocument()->getElementById('c');
        $this->assertSame(32.0, $result->getBounds($c)[0]->y);
        $this->assertSame(32.0, $result->getBounds($d, 'before')[0]->y);
        $this->assertSame(48.0, $result->getBounds($d)[0]->height);
    }

    public function testClearingFirstChildDoesNotAddItsTopMarginTwice()
    {
        $result = (new HtmlRenderer())->render('<style>body{font:16px/16px monospace}p{margin:0}</style><p>A</p><div id="d" style="margin-top:16px"><span style="float:right">F</span><p id="b" style="margin-top:32px;clear:both">B</p></div>', new RenderingContext(160, 160, null, null, null, null, [], ''));
        $this->assertSame(48.0, $result->getBounds($result->getDocument()->getElementById('b'))[0]->y);
    }

    public function testFirstChildClearanceUsesTheHypotheticalCollapsedPosition()
    {
        foreach ([0, 1] as $padding) {
            foreach ([-16, 0, 16, 32, 64] as $margin) {
                $result = (new HtmlRenderer())->render('<style>body{font:16px/16px monospace}p{margin:0}</style><p>A</p><div style="margin-top:16px;padding-top:'.$padding.'px"><span style="float:right;height:16px">F</span><p id="b" style="margin-top:'.$margin.'px;clear:both">B</p><p id="c">C</p></div>', new RenderingContext(160, 160, null, null, null, null, [], ''));
                $expected = 0 === $padding ? 48.0 : max(49.0, 33.0 + $margin);
                $this->assertSame($expected, $result->getBounds($result->getDocument()->getElementById('b'))[0]->y);
                $this->assertSame($expected + 16.0, $result->getBounds($result->getDocument()->getElementById('c'))[0]->y);
            }
        }
    }

    public function testEmptyClearedBlockDoesNotCollapseClearanceAway()
    {
        foreach ([0, 32] as $margin) {
            $result = (new HtmlRenderer())->render('<style>body{font:16px/16px monospace}p{margin:0}</style><p>A</p><div style="margin-top:16px"><span style="float:right;height:16px">F</span><div id="b" style="margin-top:'.$margin.'px;height:0;clear:both"></div><p id="c">C</p></div>', new RenderingContext(160, 160, null, null, null, null, [], ''));
            $this->assertSame(48.0, $result->getBounds($result->getDocument()->getElementById('b'))[0]->y);
            $this->assertSame(48.0, $result->getBounds($result->getDocument()->getElementById('c'))[0]->y);
        }
    }
}
