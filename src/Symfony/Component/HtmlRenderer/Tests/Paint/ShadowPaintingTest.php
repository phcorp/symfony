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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ShadowPaintingTest extends TestCase
{
    public function testBoxShadowsHaveChromePaintOrderWithoutChangingLayoutOrHitBounds()
    {
        $html = '<style>html,body{margin:0}#box{width:40px;height:24px;background:white;border:2px solid blue;border-radius:4px;box-shadow:3.25px -1.5px 2.5px -.75px rgba(255,0,0,.4),inset 2px 3px green}</style><div id="box">text</div>';
        $result = new HtmlRenderer()->render($html, new RenderingContext(200, 100));
        $control = new HtmlRenderer()->render(str_replace('box-shadow:3.25px -1.5px 2.5px -.75px rgba(255,0,0,.4),inset 2px 3px green', 'box-shadow:none', $html), new RenderingContext(200, 100));
        $this->assertEquals($control->getBounds($control->getDocument()->getElementById('box')), $result->getBounds($result->getDocument()->getElementById('box')));
        $ops = $result->getDisplayList()->getOperations();
        $shadows = array_values(array_filter($ops, static fn (array $op): bool => 'box-shadow' === $op['type']));
        $this->assertCount(2, $shadows);
        $this->assertSame(3.25, $shadows[0]['layers'][0]['x']);
        $this->assertSame(-1.5, $shadows[0]['layers'][0]['y']);
        $this->assertFalse($shadows[0]['inset']);
        $this->assertTrue($shadows[1]['inset']);
        $types = array_column($ops, 'type');
        $indices = array_keys($types, 'box-shadow', true);
        $this->assertLessThan(array_search('rectangle', $types, true), $indices[0]);
        $this->assertGreaterThan(array_search('rectangle', $types, true), $indices[1]);
        $this->assertLessThan(array_search('border', $types, true), $indices[1]);
        $this->assertNotSame($result->getDocument()->getElementById('box'), $result->getElementAt(100, 50));
    }

    public function testTextShadowsReachTextLeavesAndUseOneCompleteSourceBeforeSelection()
    {
        $result = new HtmlRenderer()->render('<style>html,body{margin:0}p{text-shadow:2px 3px red;text-decoration:underline;font-variant-caps:small-caps}</style><p>abc</p>', new RenderingContext(200, 100));
        $ops = $result->getDisplayList()->getOperations();
        $shadows = array_values(array_filter($ops, static fn (array $op): bool => 'text-shadow' === $op['type']));
        $this->assertCount(1, $shadows);
        $this->assertSame('abc', $shadows[0]['source']['text']);
        $this->assertSame('small-caps', $shadows[0]['source']['font-variant-caps']);
        $this->assertSame('underline', $shadows[0]['source']['text-decoration-line']);
    }

    public function testRootCanvasDoesNotDuplicateItsOwnBoxShadow()
    {
        $result = new HtmlRenderer()->render('<style>html{background:red;box-shadow:2px 3px blue}body{margin:0}</style>text', new RenderingContext(200, 100));
        $ops = $result->getDisplayList()->getOperations();
        $this->assertCount(1, array_filter($ops, static fn (array $op): bool => 'box-shadow' === $op['type']));
    }

    public function testSelectionAndTextMasksDoNotDuplicateOrRecolorTheShadowSilhouette()
    {
        $provider = new class implements \Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface {
            public function measure(string $text, \Symfony\Component\HtmlRenderer\Font\FontStyle $font): \Symfony\Component\HtmlRenderer\Font\TextMetrics
            {
                return 'fi' === $text ? new \Symfony\Component\HtmlRenderer\Font\TextMetrics(8, 8, 2, [0.0, 4.0, 8.0], [0, 2]) : new \Symfony\Component\HtmlRenderer\Font\TextMetrics(\Symfony\Component\HtmlRenderer\Text\LineBreaks::graphemeCount($text) * 8, 8, 2);
            }
        };
        $sources = [];
        foreach ([null, new \Symfony\Component\HtmlRenderer\Text\TextSelection(0, 1, false, 'blue', 'yellow')] as $selection) {
            $box = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'inline-block', ['font-size' => '16px', 'line-height' => '16px', 'text-shadow' => '1px 2px rgba(255,0,0,.5)', 'color' => 'red', '-webkit-text-fill-color' => 'transparent', 'background-color' => 'red', 'background-clip' => 'text', 'text-decoration-line' => 'underline'], [], 'fi', null, $selection);
            $fragment = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine($provider)->layout($box, 100, 100);
            $ops = new \Symfony\Component\HtmlRenderer\Paint\Painter($provider)->paint($fragment)->getOperations();
            $shadows = array_values(array_filter($ops, static fn (array $op): bool => 'text-shadow' === $op['type']));
            $this->assertCount(1, $shadows);
            $this->assertSame('fi', $shadows[0]['source']['text']);
            $this->assertSame([0.0, 4.0, 8.0], $shadows[0]['source']['caret-positions']);
            $this->assertSame('underline', $shadows[0]['source']['text-decoration-line']);
            $sources[] = $shadows[0];
            $masks = array_values(array_filter($ops, static fn (array $op): bool => isset($op['text-mask'])));
            $this->assertNotEmpty($masks);
            $this->assertSame(['text'], array_column($masks[0]['text-mask'], 'type'));
        }
        $this->assertSame($sources[0], $sources[1]);
    }

    public function testShadowsDoNotIncreaseScrollableOverflow()
    {
        $render = static fn (string $shadow) => new HtmlRenderer()->render('<style>html,body{margin:0}#scroll{width:40px;height:24px;overflow:auto}#child{width:40px;height:24px;box-shadow:'.$shadow.';text-shadow:'.$shadow.'}</style><div id="scroll"><div id="child">word</div></div>', new RenderingContext(200, 100));
        $plain = $render('none');
        $shadow = $render('100px 100px 20px red');
        $this->assertEquals($plain->getScrollGeometry($plain->getDocument()->getElementById('scroll')), $shadow->getScrollGeometry($shadow->getDocument()->getElementById('scroll')));
    }
}
