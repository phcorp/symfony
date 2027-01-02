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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class AbsoluteFlexPositionTest extends TestCase
{
    #[DataProvider('provideAlignments')]
    public function testAbsoluteStaticPositionUsesTheFlexContentArea(string $parentStyle, string $childStyle, float $x, float $y)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>html,body{margin:0}main{position:relative;display:flex;box-sizing:border-box;width:80px;height:80px;padding-left:16px;'.$parentStyle.'}#absolute{position:absolute;width:16px;height:16px;'.$childStyle.'}</style><main><div id="absolute">A</div></main>', new RenderingContext(300, 200));
        $bounds = $session->render()->getBounds($session->getDocument()->getElementById('absolute'))[0];
        $this->assertSame([$x, $y, 16.0, 16.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
    }

    public function testViewportChangesRecomputeFractionalStaticPositions()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>html,body{margin:0}main{position:relative;display:flex;box-sizing:border-box;width:50%;height:80px;padding-left:16px;justify-content:center}#absolute{position:absolute;width:16px;height:16px}</style><main><div id="absolute">A</div></main>', new RenderingContext(200.5, 200));
        $element = $session->getDocument()->getElementById('absolute');
        $first = $session->render();
        $this->assertSame(50.125, $first->getBounds($element)[0]->x);
        $session->setContext($session->getContext()->withViewport(400.75, 200));
        $this->assertSame(100.1875, $session->render()->getBounds($element)[0]->x);
        $this->assertSame(50.125, $first->getBounds($element)[0]->x);
    }

    public static function provideAlignments(): iterable
    {
        yield 'start' => ['', '', 16.0, 0.0];
        yield 'fractional flex content dimensions' => ['width:80.5px;height:80.25px;justify-content:center;align-items:center', '', 40.25, 32.125];
        yield 'translated flex container' => ['margin-top:31.5px;top:11.125px;justify-content:center;align-items:center', '', 40.0, 74.625];
        yield 'row center' => ['justify-content:center;align-items:center', '', 40.0, 32.0];
        yield 'row end' => ['justify-content:flex-end;align-items:flex-end', '', 64.0, 64.0];
        yield 'space around' => ['justify-content:space-around', '', 40.0, 0.0];
        yield 'space between one item' => ['justify-content:space-between', '', 16.0, 0.0];
        yield 'self alignment' => ['align-items:center', 'align-self:flex-end', 16.0, 64.0];
        yield 'column center' => ['flex-direction:column;justify-content:center;align-items:center', '', 40.0, 32.0];
        yield 'column end' => ['flex-direction:column;justify-content:flex-end;align-items:flex-end', '', 64.0, 64.0];
        yield 'row reverse start' => ['flex-direction:row-reverse', '', 64.0, 0.0];
        yield 'column reverse start' => ['flex-direction:column-reverse', '', 16.0, 64.0];
        yield 'explicit horizontal inset' => ['justify-content:center;align-items:center', 'left:3.25px', 3.25, 32.0];
        yield 'explicit vertical inset' => ['justify-content:center;align-items:center', 'top:7.125px', 40.0, 7.125];
        yield 'overflow center' => ['width:24px;justify-content:center', '', 12.0, 0.0];
        yield 'overflow end' => ['width:24px;justify-content:flex-end', '', 8.0, 0.0];
        yield 'reverse logical start' => ['flex-direction:row-reverse;justify-content:start', '', 16.0, 0.0];
        yield 'reverse logical end' => ['flex-direction:row-reverse;justify-content:end', '', 64.0, 0.0];
        yield 'rtl row start' => ['direction:rtl', '', 64.0, 0.0];
        yield 'rtl row end' => ['direction:rtl;justify-content:flex-end', '', 16.0, 0.0];
        yield 'rtl column start' => ['direction:rtl;flex-direction:column', '', 64.0, 0.0];
        yield 'rtl column end' => ['direction:rtl;flex-direction:column;justify-content:flex-end', '', 64.0, 64.0];
        yield 'reverse physical left' => ['flex-direction:row-reverse;justify-content:left', '', 16.0, 0.0];
        yield 'reverse physical right' => ['flex-direction:row-reverse;justify-content:right', '', 64.0, 0.0];
        yield 'reverse column logical start' => ['flex-direction:column-reverse;justify-content:start', '', 16.0, 0.0];
        yield 'reverse column logical end' => ['flex-direction:column-reverse;justify-content:end', '', 16.0, 64.0];
        yield 'overflow distributed center' => ['width:24px;justify-content:space-around', '', 12.0, 0.0];
    }
}
