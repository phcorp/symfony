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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class UniformNowrapIntrinsicTest extends TestCase
{
    #[DataProvider('provideInlineRuns')]
    public function testUnbreakableStyledInlineRunsContributeTheirWholeWidth(string $a, string $css, float $width)
    {
        $html = '<!doctype html><style>html,body{margin:0}#port{display:flex;width:80px;overflow:auto}#port>span{white-space:nowrap;font:16px/16px monospace}i{font-style:normal}'.$css.'</style><div id="port"><span id="a">'.$a.'</span><span id="b"><i>[ </i>Close<i> ]</i></span></div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(200, 200, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        $this->assertSame($width, $result->getBounds($document->querySelector('#a'))[0]->width);
        $this->assertSame(72., $result->getBounds($document->querySelector('#b'))[0]->width);
        $this->assertSame($width, $result->getBounds($document->querySelector('#b'))[0]->x);
        $this->assertSame($width + 72. - 80., $result->getScrollGeometry($document->querySelector('#port'))->maxX);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($document, $session->getDocument());
    }

    public function testAliasedStylesAndChildrenStayFreshAcrossPublicLayouts()
    {
        $whiteSpace = 'nowrap';
        $style = ['white-space' => &$whiteSpace, 'font-size' => '16px', 'line-height' => '16px'];
        $leaf = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'inline', $style, [], 'first second');
        $children = [&$leaf];
        $child = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', ['white-space' => 'nowrap'], $children);
        $root = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'flex', [], [$child]);
        $measurer = new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer();
        $engine = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine($measurer);
        foreach (['nowrap', 'normal', 'nowrap'] as $value) {
            $whiteSpace = $value;
            $this->assertEquals((new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine($measurer))->layout($root, 80, 200), $engine->layout($root, 80, 200));
        }
        $leaf = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'inline', ['white-space' => 'normal'], [], 'replacement');
        $this->assertEquals((new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine($measurer))->layout($root, 80, 200), $engine->layout($root, 80, 200));
    }

    public function testPredicateMemoDoesNotRetainAnEarlierLayoutTree()
    {
        $measurer = new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer();
        $engine = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine($measurer);
        $make = static fn () => new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'flex', [], [new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'inline', ['white-space' => 'nowrap'], [new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'inline', ['white-space' => 'nowrap'], [], 'first second')])]);
        $root = $make();
        $weak = \WeakReference::create($root->children[0]);
        $engine->layout($root, 80, 200);
        unset($root);
        $engine->layout($make(), 80, 200);
        $this->assertNull($weak->get());
    }

    public static function provideInlineRuns(): iterable
    {
        yield 'adjacent styled runs' => ['<i>[ </i>Open<i> ]</i>', '', 64.];
        yield 'generated runs' => ['Open', '#a::before{content:"[ "}#a::after{content:" ]"}', 64.];
        yield 'different font size' => ['<i style="font-size:32px">[ </i>Open<i> ]</i>', '', 80.];
        yield 'inline padding' => ['<i style="padding:0 4px">[ </i>Open<i> ]</i>', '', 72.];
        yield 'forced line break' => ['<i>[ </i>Open<br><i> ]</i>', '', 48.];
        yield 'positioned skip' => ['<i style="position:absolute;font-size:32px">Ignored</i><i>[ </i>Open<i> ]</i>', '', 64.];
        yield 'hidden skip' => ['<i style="display:none;font-size:32px">Ignored</i><i>[ </i>Open<i> ]</i>', '', 64.];
    }
}
