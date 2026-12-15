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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ScrollRevealInsetsTest extends TestCase
{
    #[DataProvider('provideInsets')]
    public function testExistingRevealUsesPhysicalPaddingAndMargin(string $port, string $target, array $expected, string $extra = '')
    {
        $html = '<!doctype html><style>html,body{margin:0}#box{width:100px;height:80px;overflow:auto;'.$port.'}#content{position:relative;width:400px;height:500px}#end{position:absolute;left:120px;top:320px;width:16px;height:16px;'.$target.'}'.$extra.'</style><div id="box"><div id="content"><div id="end">End</div></div></div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(500, 600));
        $document = $session->getDocument();
        $before = $document->saveHtml();
        $box = $document->getElementById('box');
        $end = $document->getElementById('end');
        $this->assertSame($expected, $session->render()->getScrollOffsetToReveal($end, $box, false, ['nearest', 'start']));
        $this->assertTrue($session->navigate('#end'));
        $this->assertSame($expected, $session->getScroll($box));
        $this->assertSame($before, $document->saveHtml());
    }

    public static function provideInsets(): iterable
    {
        yield 'padding' => ['scroll-padding-top:16px', '', [36.0, 304.0]];
        yield 'margin' => ['', 'scroll-margin-top:8px', [36.0, 312.0]];
        yield 'both' => ['scroll-padding-top:16px', 'scroll-margin-top:8px', [36.0, 296.0]];
        yield 'percent-height' => ['scroll-padding-top:10%', '', [36.0, 312.0]];
        yield 'fraction' => ['scroll-padding-top:16.25px', '', [36.0, 303.75]];
        yield 'negative-margin' => ['', 'scroll-margin-top:-8px', [36.0, 328.0]];
        yield 'inline-padding' => ['scroll-padding-right:10px', '', [46.0, 320.0]];
        yield 'inline-margin' => ['', 'scroll-margin-right:4px', [40.0, 320.0]];
        yield 'clamp' => ['scroll-padding-top:16px', 'top:480px', [36.0, 420.0]];
        yield 'transformed-target' => ['scroll-padding-top:16px', 'transform:translate(20px,12px)', [56.0, 316.0]];
        yield 'transformed-container' => ['scroll-padding-top:16px;transform:translate(11px,13px)', '', [36.0, 304.0]];
        yield 'clipped-target' => ['scroll-padding-top:16px', 'clip-path:inset(100%)', [36.0, 304.0]];
    }

    public function testNearestRevealRespectsTheOptimalPortAfterScrolling()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>#box{height:80px;overflow:auto;scroll-padding-top:16px}#content{height:500px;position:relative}#end{position:absolute;top:320px;height:16px}</style><div id="box"><div id="content"><div id="end">End</div></div></div>', new RenderingContext(500, 600));
        $box = $session->getDocument()->getElementById('box');
        $session->render();
        $session->scroll($box, 0, 320);
        $session->scrollIntoView($session->getDocument()->getElementById('end'));
        $this->assertSame([0.0, 304.0], $session->getScroll($box));
    }

    public function testExplicitBoundsUseTheSameOptimalPort()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0}#box{width:100px;height:80px;overflow:auto;scroll-padding-top:16px}#content{height:500px;position:relative}#end{position:absolute;top:320px;height:16px;width:16px}</style><div id="box"><div id="content"><div id="end">End</div></div></div>', new RenderingContext(500, 600));
        $box = $session->getDocument()->getElementById('box');
        $target = $session->getDocument()->getElementById('end');
        $result = $session->render();
        $this->assertSame([0.0, 304.0], $result->getScrollOffsetToRevealBounds($result->getBounds($target)[0], $box, ['nearest', 'start']));
    }

    public function testCaretRevealingUsesTheSamePaddedScrollport()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}#box{height:80px;overflow:auto;scroll-padding-top:16px}input{width:100px;height:16px;padding:0;border:0;font:inherit}</style><div id="box"><div style="height:320px"></div><input id="end" value="abc"><div style="height:320px"></div></div>', new RenderingContext(500, 600));
        $box = $session->getDocument()->getElementById('box');
        $target = $session->getDocument()->getElementById('end');
        $session->focus($target);
        $session->scroll($box, 0, 0);
        $this->assertSame([0.0, 304.0], $session->render()->getScrollOffsetToReveal($target, $box, true, ['nearest', 'start']));
    }

    public function testFreshFramesAndReusedContextsAgreeAfterOffsetsAndInsetsChange()
    {
        $context = new RenderingContext(500, 600);
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0}#box{height:80px;overflow:auto;scroll-padding-top:16px}</style><div id="box"><div style="height:320px"></div><div id="end" style="height:16px">End</div><div style="height:320px"></div></div>', $context);
        $document = $session->getDocument();
        $box = $document->getElementById('box');
        $target = $document->getElementById('end');
        foreach ([100.0, 0.0, 320.0] as $offset) {
            $session->scroll($box, 0, $offset);
            $fresh = (new HtmlRenderer())->createSession($document, $context);
            $fresh->scroll($box, 0, $offset);
            $this->assertSame($fresh->render()->getDisplayList()->getOperations(), $session->render()->getDisplayList()->getOperations());
            $this->assertSame([0.0, 304.0], $session->render()->getScrollOffsetToReveal($target, $box, false, ['nearest', 'start']));
            $this->assertSame($fresh->render()->getScrollOffsetToReveal($target, $box, false, ['nearest', 'start']), $session->render()->getScrollOffsetToReveal($target, $box, false, ['nearest', 'start']));
        }
        foreach (['0px', 'auto', '16px'] as $padding) {
            $box->setAttribute('style', 'scroll-padding-top:'.$padding);
            $expected = '16px' === $padding ? 304.0 : 320.0;
            $session->setContext($context);
            $this->assertSame([0.0, $expected], $session->render()->getScrollOffsetToReveal($target, $box, false, ['nearest', 'start']));
        }
    }

    public function testUsedInsetsDoNotDependOnPhpFloatFormattingPrecision()
    {
        $precision = \ini_get('precision');
        ini_set('precision', '3');
        try {
            $session = (new HtmlRenderer())->createSession('<!doctype html><style>#box{height:80px;overflow:auto;scroll-padding-top:.123456789012345px}#content{height:500px;position:relative}#end{position:absolute;top:320px;height:16px}</style><div id="box"><div id="content"><div id="end">End</div></div></div>', new RenderingContext(500, 600));
            $box = $session->getDocument()->getElementById('box');
            $target = $session->getDocument()->getElementById('end');
            $this->assertSame([0.0, 320.0 - .123456789012345], $session->render()->getScrollOffsetToReveal($target, $box, false, ['nearest', 'start']));
        } finally {
            ini_set('precision', $precision);
        }
    }

    public function testNestedPortsEachUseTheirOwnOptimalRegion()
    {
        $session = (new HtmlRenderer())->createSession(
            '<!doctype html><style>html,body{margin:0}'
            .'#outer{width:100px;height:100px;overflow:auto;scroll-padding-top:10px}'
            .'#inner{height:64px;overflow:auto;scroll-padding-top:16px}</style><div id="outer">'
            .'<div style="height:200px"></div><div id="inner"><div style="height:320px"></div>'
            .'<div id="end" style="height:16px">End</div><div style="height:320px"></div></div>'
            .'<div style="height:200px"></div></div>',
            new RenderingContext(500, 600),
        );
        $document = $session->getDocument();
        $this->assertTrue($session->navigate('#end'));
        $this->assertSame([0.0, 304.0], $session->getScroll($document->getElementById('inner')));
        $this->assertSame([0.0, 206.0], $session->getScroll($document->getElementById('outer')));
    }
}
