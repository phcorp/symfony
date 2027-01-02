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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class DefiniteHeightTest extends TestCase
{
    public function testPercentageChildrenUseTheUsedParentContentHeight()
    {
        foreach (['block', 'flex', 'grid'] as $display) {
            foreach (['height:64px' => 64.0, 'height:64px;padding:4px;border:2px solid;box-sizing:border-box' => 52.0, 'height:64px;padding:4px;border:2px solid;box-sizing:content-box' => 64.0, 'height:64.5px' => 64.5] as $style => $expected) {
                $session = new HtmlRenderer()->createSession('<div style="display:'.$display.';'.$style.'"><div id="child" style="height:100%">A</div></div>', new RenderingContext(320, 240));
                $this->assertSame($expected, $session->render()->getBounds($session->getDocument()->getElementById('child'))[0]->height, $display.' '.$style);
            }
        }
    }

    public function testAPercentageOfAnAutoHeightIsAuto()
    {
        // Chrome: 20px, its content, not half of the viewport; 120px through html and body of 100%; 0px with only body
        foreach ([
            '<div><div id="child" style="height:50%"><div style="height:20px"></div></div></div>' => 20.0,
            '<style>html,body{height:100%;margin:0}</style><div id="child" style="height:50%"></div>' => 120.0,
            '<style>body{height:100%;margin:0}</style><div id="child" style="height:50%"></div>' => 0.0,
            '<div style="position:relative"><div id="child" style="position:absolute;height:50%"></div><div style="height:40px"></div></div>' => 20.0,
        ] as $html => $expected) {
            $session = new HtmlRenderer()->createSession('<!doctype html>'.$html, new RenderingContext(320, 240));
            $this->assertSame($expected, $session->render()->getBounds($session->getDocument()->getElementById('child'))[0]->height, $html);
        }
    }

    public function testAForcedColumnFlexItemSuppliesThePercentageBasisOfItsDescendants()
    {
        $session = new HtmlRenderer()->createSession('<div style="display:flex;flex-direction:column;height:64px"><div id="item" style="display:flex;flex:1;min-height:0"><span id="child" style="height:100%">A</span></div></div>', new RenderingContext(320, 240));
        $result = $session->render();
        $this->assertSame(64.0, $result->getBounds($session->getDocument()->getElementById('item'))[0]->height);
        $this->assertSame(64.0, $result->getBounds($session->getDocument()->getElementById('child'))[0]->height);
    }
}
