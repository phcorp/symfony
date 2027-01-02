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

final class RootRelativeLengthTest extends TestCase
{
    public function testRemUsesTheRootComputedFontRatherThanSixteenOrTheChildFont()
    {
        $result = (new HtmlRenderer())->render('<!doctype html><style>html{font-size:20px}body{margin:0}#box{font-size:40px;margin-left:1rem;width:2rem;height:1rem}</style><div id="box"></div>', new RenderingContext(200, 200));
        $box = $result->getDocument()->getElementById('box');
        $bounds = $result->getBounds($box)[0];
        $this->assertEquals([20, 40, 20], [$bounds->x, $bounds->width, $bounds->height]);
    }

    public function testRootRelativeMathAndInheritedFontsRefreshAfterRootMutation()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>html{font-size:1.5rem}body{margin:0}#box{font-size:40px;margin-left:calc(1rem + 2px);width:min(3rem,100px);height:.5rem}</style><div id="box"></div>', new RenderingContext(200, 200));
        $box = $session->getDocument()->getElementById('box');
        $before = $session->render()->getBounds($box)[0];
        $this->assertEquals([26, 72, 12], [$before->x, $before->width, $before->height]);
        $session->getDocument()->documentElement->setAttribute('style', 'font-size:30px');
        $after = $session->render()->getBounds($box)[0];
        $this->assertEquals([32, 90, 15], [$after->x, $after->width, $after->height]);
        $this->assertSame(72.0, $before->width);
    }

    public function testRootFontCanBeZeroAndBodyFontDoesNotBecomeTheRootReference()
    {
        foreach ([0, 25] as $size) {
            $result = new HtmlRenderer()->render('<!doctype html><style>html{font-size:'.$size.'px}body{margin:0;font-size:50px}#box{width:2rem;height:1rem}</style><div id="box"></div>', new RenderingContext(200, 200));
            $bounds = $result->getBounds($result->getDocument()->getElementById('box'))[0];
            $this->assertEquals([$size * 2, $size], [$bounds->width, $bounds->height]);
        }
    }

    public function testReusedLayoutEngineUsesEachComputedRootFont()
    {
        $engine = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine(new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer());
        foreach (['32px' => 32.0, '20px' => 20.0] as $size => $expected) {
            $box = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', ['font-size' => $size], [new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', ['font-size' => '2rem', 'width' => '1rem', 'height' => '1em'])]);
            $fragment = $engine->layout($box, 200, 200)->children[0];
            $this->assertSame($expected, $fragment->bounds->width);
            $this->assertSame($expected * 2, $fragment->bounds->height);
        }
    }

    public function testRootCharacterAndLineUnitsUseTheRootFontRatherThanTheChildFont()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html{font-family:monospace;font-size:20px;line-height:30px}body{margin:0}#box{font-size:40px;line-height:50px;margin-left:2rex;width:2rch;height:2rlh}</style><div id="box"></div>', new RenderingContext(200, 200));
        $bounds = $result->getBounds($result->getDocument()->getElementById('box'))[0];
        $this->assertEquals([20, 20, 60], [$bounds->x, $bounds->width, $bounds->height]);
    }

    public function testRootZeroAdvanceAndUnknownXHeightAreIndependentMetrics()
    {
        $result = new HtmlRenderer()->render(
            '<!doctype html><style>html{font-size:20px;line-height:30px;letter-spacing:10px}body{margin:0}'
            .'#box{font-size:40px;line-height:50px;margin-left:2rex;width:2rch;height:2rlh}'
            .'#local{margin-left:2ex;width:2ch;height:2lh}</style><div id="box"></div><div id="local"></div>',
            new RenderingContext(400, 400, new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer(.75)),
        );
        $bounds = $result->getBounds($result->getDocument()->getElementById('box'))[0];
        $this->assertEquals([20, 30, 60], [$bounds->x, $bounds->width, $bounds->height]);
        $local = $result->getBounds($result->getDocument()->getElementById('local'))[0];
        $this->assertEquals([20, 30, 60], [$local->x, $local->width, $local->height]);
    }

    public function testExIsHalfTheFontSizeInLayoutSpacingFontSizeAndContainerQueries()
    {
        $result = new HtmlRenderer()->render(
            '<!doctype html><style>html{font-size:20px}body{margin:0}'
            .'#container{container-type:inline-size;width:200px}#box{width:6ex;height:1px;letter-spacing:1ex}'
            .'#font{font-size:3ex}#query{width:10px;height:1px}@container (width >= 15ex){#query{width:50px}}'
            .'</style><div id="container"><div id="box"></div><div id="font">x</div><div id="query"></div></div>',
            new RenderingContext(400, 400, new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer(.75)),
        );
        $document = $result->getDocument();
        $this->assertSame(60.0, $result->getBounds($document->getElementById('box'))[0]->width);
        $this->assertSame('10px', $result->getComputedStyle($document->getElementById('box'))['letter-spacing']);
        $this->assertSame('30px', $result->getComputedStyle($document->getElementById('font'))['font-size']);
        $this->assertSame(50.0, $result->getBounds($document->getElementById('query'))[0]->width);
    }

    public function testRootUnitDeclarationsAreAcceptedWithoutAdmittingInvalidSuffixes()
    {
        $parser = new \Symfony\Component\HtmlRenderer\Css\CssParser();
        foreach (['rch', 'rex', 'rlh'] as $unit) {
            $this->assertTrue($parser->supports('(width:2'.$unit.')'));
            $this->assertFalse($parser->supports('(width:2'.$unit.'x)'));
            $result = new HtmlRenderer()->render('<!doctype html><style>html{font-size:20px;line-height:30px}body{margin:0}#box{width:7px;width:2'.$unit.';height:1px}#invalid{width:7px;width:2'.$unit.'x;height:1px}</style><div id="box"></div><div id="invalid"></div>', new RenderingContext(200, 200));
            $this->assertSame('2'.$unit, $result->getComputedStyle($result->getDocument()->getElementById('box'))['width']);
            $this->assertSame(7.0, $result->getBounds($result->getDocument()->getElementById('invalid'))[0]->width);
        }
    }

    public function testRegisteredLengthValuesAcceptRootUnitsAndRejectInvalidSuffixes()
    {
        foreach (['rch' => 20.0, 'rex' => 20.0, 'rlh' => 60.0] as $unit => $expected) {
            $result = new HtmlRenderer()->render('<!doctype html><style>@property --w{syntax:"<length>";inherits:false;initial-value:1px}html{font-size:20px;line-height:30px}body{margin:0}#valid{--w:2'.$unit.';width:var(--w);height:1px}#invalid{--w:2'.$unit.'x;width:var(--w);height:1px}</style><div id="valid"></div><div id="invalid"></div>', new RenderingContext(200, 200));
            $this->assertSame($expected, $result->getBounds($result->getDocument()->getElementById('valid'))[0]->width);
            $this->assertSame(1.0, $result->getBounds($result->getDocument()->getElementById('invalid'))[0]->width);
        }
    }

    public function testPublicRootRemFontSizeIsComputedBeforeLayout()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html{font-size:2rem}body{margin:0}#box{width:2rem;height:1rem}</style><div id="box"></div>', new RenderingContext(200, 200));
        $root = $result->getDocument()->documentElement;
        $this->assertSame('32px', $result->getComputedStyle($root)['font-size']);
        $bounds = $result->getBounds($result->getDocument()->getElementById('box'))[0];
        $this->assertSame([64.0, 32.0], [$bounds->width, $bounds->height]);
    }
}
