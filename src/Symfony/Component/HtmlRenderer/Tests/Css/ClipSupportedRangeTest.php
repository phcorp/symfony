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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ClipSupportedRangeTest extends TestCase
{
    public function testKnownUnsupportedInfiniteClipKeepsTheEarlierSupportedDeclaration()
    {
        foreach (['calc(infinity * 1px)', 'calc(-infinity * 1px)', 'calc(1e308px * 1e308)'] as $value) {
            $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}</style><div id="b" style="position:absolute;width:40px;height:30px;clip:rect(1px,10px,10px,1px);clip:rect('.$value.',auto,auto,auto)">Text</div>', new RenderingContext(100, 100));
            $this->assertSame('rect(1px, 10px, 10px, 1px)', $result->getComputedStyle($result->getDocument()->getElementById('b'))['clip'], $value);
        }
    }

    public function testRepresentableNanClipUsesZero()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}</style><div id="b" style="position:absolute;width:40px;height:30px;clip:rect(1px,10px,10px,1px);clip:rect(calc(NaN * 1px),auto,auto,auto)">Text</div>', new RenderingContext(100, 100));
        $b = $result->getDocument()->getElementById('b');
        $this->assertSame('rect(0px, auto, auto, auto)', $result->getComputedStyle($b)['clip']);
        $this->assertSame($b, $result->getElementAt(5, 5));
        $clips = array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'push-clip' === $op['type'] && 40.0 === $op['width'] && 30.0 === $op['height']);
        $this->assertNotEmpty($clips);
    }

    public function testClipSupportQueriesUseTheImplementedRange()
    {
        $parser = new CssParser();
        foreach (['rect(1px,10px,10px,1px)', 'rect(calc(2px),auto,auto,auto)', 'rect(calc(NaN * 1px),auto,auto,auto)', 'auto'] as $value) {
            $this->assertTrue($parser->supports('(clip:'.$value.')'), $value);
        }
        foreach (['rect(calc(2),auto,auto,auto)', 'rect(calc(infinity * 1px),auto,auto,auto)', 'rect(calc(-infinity * 1px),auto,auto,auto)'] as $value) {
            $this->assertFalse($parser->supports('(clip:'.$value.')'), $value);
        }
    }

    public function testSupportedFiniteClipKeepsItsPaintAndHitBounds()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}</style><div id="b" style="position:absolute;width:40px;height:30px;clip:rect(1px,10px,10px,1px)">Text</div>', new RenderingContext(100, 100));
        $b = $result->getDocument()->getElementById('b');
        $this->assertSame($b, $result->getElementAt(5, 5));
        $this->assertNotSame($b, $result->getElementAt(15, 5));
        $clips = array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'push-clip' === $op['type'] && 1.0 === $op['x'] && 1.0 === $op['y'] && 9.0 === $op['width'] && 9.0 === $op['height']);
        $this->assertNotEmpty($clips);
    }

    public function testConditionalRulesObserveTheSupportedClipRange()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>#b{width:4px;height:4px}@supports(clip:rect(1px,10px,10px,1px)){#b{width:12px}}@supports(clip:rect(calc(infinity * 1px),auto,auto,auto)){#b{width:99px}}@supports(clip:rect(calc(NaN * 1px),auto,auto,auto)){#b{height:8px}}</style><div id="b"></div>', new RenderingContext(100, 100));
        $bounds = $result->getBounds($result->getDocument()->getElementById('b'))[0];
        $this->assertSame([12.0, 8.0], [$bounds->width, $bounds->height]);
    }
}
