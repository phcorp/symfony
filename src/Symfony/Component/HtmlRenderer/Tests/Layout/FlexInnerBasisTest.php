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
use Symfony\Component\HtmlRenderer\Layout\FlexGeometry;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FlexInnerBasisTest extends TestCase
{
    #[DataProvider('shrinkingItems')]
    public function testShrinkUsesTheInnerFlexBase(string $css, array $expected, string $html)
    {
        $result = (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}#row{display:flex;width:320px;height:64px;align-items:flex-start}#row>*{min-width:0;min-height:0;height:16px}'.$css.'</style><div id="row">'.$html.'</div>', new RenderingContext(400, 400));
        foreach ($expected as $id => $values) {
            $owner = $result->getDocument()->getElementById($id);
            $bounds = $result->getBounds($owner)[0];
            foreach ($values as $field => $value) {
                $this->assertSame($value, $bounds->$field, $id.'.'.$field);
            }
            $this->assertSame($id, $owner->textContent);
        }
    }

    public function testSignedOuterAllocationFreezesTheNegativeInnerBase()
    {
        $items = [
            ['basis' => -100.0, 'innerBasis' => -80.0, 'minimum' => -20.0, 'maximum' => null, 'grow' => 0.0, 'shrink' => 1.0],
            ['basis' => 500.0, 'innerBasis' => 500.0, 'minimum' => 0.0, 'maximum' => null, 'grow' => 0.0, 'shrink' => 1.0],
        ];
        $this->assertSame([-20.0, 340.0], FlexGeometry::resolve($items, 320.0, 0.0));
    }

    public function testExistingDirectCallersCanOmitTheInnerBase()
    {
        $item = ['basis' => 40.0, 'minimum' => 0.0, 'maximum' => null, 'grow' => 0.0, 'shrink' => 1.0];
        $this->assertSame([20.0, 20.0], FlexGeometry::resolve([$item, $item], 40.0, 0.0));
    }

    public static function shrinkingItems(): iterable
    {
        yield 'shrink-margin' => ['#a{flex:0 1 240px;margin:0 40px}#b{flex:0 1 240px}', ['a' => ['x' => 40.0, 'y' => 0.0, 'width' => 120.0], 'b' => ['x' => 200.0, 'y' => 0.0, 'width' => 120.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'shrink-asymmetric' => ['#a{flex:0 1 240px;margin:0 40px}#b{flex:0 3 240px}', ['a' => ['x' => 40.0, 'y' => 0.0, 'width' => 180.0], 'b' => ['x' => 260.0, 'y' => 0.0, 'width' => 60.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'shrink-padding' => ['#a{flex:0 1 240px;padding:0 40px}#b{flex:0 1 240px}', ['a' => ['x' => 0.0, 'y' => 0.0, 'width' => 200.0], 'b' => ['x' => 200.0, 'y' => 0.0, 'width' => 120.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'shrink-borderbox' => ['#a{box-sizing:border-box;flex:0 1 240px;padding:0 40px}#b{flex:0 1 240px}', ['a' => ['x' => 0.0, 'y' => 0.0, 'width' => 176.0], 'b' => ['x' => 176.0, 'y' => 0.0, 'width' => 144.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'shrink-zero-base' => ['#a{flex:0 1 0px;margin:0 40px}#b{flex:0 1 400px}', ['a' => ['x' => 40.0, 'y' => 0.0, 'width' => 0.0], 'b' => ['x' => 80.0, 'y' => 0.0, 'width' => 240.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'no-outer' => ['#a{flex:0 1 240px}#b{flex:0 1 240px}', ['a' => ['x' => 0.0, 'y' => 0.0, 'width' => 160.0], 'b' => ['x' => 160.0, 'y' => 0.0, 'width' => 160.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'subunit-grow' => ['#a{flex:.5;min-width:0}#b{width:8px;flex:none}', ['a' => ['x' => 0.0, 'y' => 0.0, 'width' => 156.0], 'b' => ['x' => 156.0, 'y' => 0.0, 'width' => 8.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'overflow-minima' => ['#a,#b{flex:1;min-width:240px}', ['a' => ['x' => 0.0, 'y' => 0.0, 'width' => 240.0], 'b' => ['x' => 240.0, 'y' => 0.0, 'width' => 240.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'row-reverse-margin' => ['#row{flex-direction:row-reverse}#a{flex:0 1 240px;margin:0 40px}#b{flex:0 1 240px}', ['a' => ['x' => 160.0, 'y' => 0.0, 'width' => 120.0], 'b' => ['x' => 0.0, 'y' => 0.0, 'width' => 120.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'column-margin' => ['#row{width:64px;height:320px;flex-direction:column}#row>*{min-height:0;height:auto}#a{flex:0 1 240px;margin:40px 0}#b{flex:0 1 240px}', ['a' => ['y' => 40.0, 'height' => 120.0], 'b' => ['y' => 200.0, 'height' => 120.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'column-reverse-padding' => ['#row{width:64px;height:320px;flex-direction:column-reverse}#row>*{min-height:0;height:auto}#a{flex:0 1 240px;padding:40px 0}#b{flex:0 1 240px}', ['a' => ['y' => 120.0, 'height' => 200.0], 'b' => ['y' => 0.0, 'height' => 120.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'percent-basis' => ['#a{flex:0 1 75%;margin:0 40px}#b{flex:0 1 75%}', ['a' => ['x' => 40.0, 'y' => 0.0, 'width' => 120.0], 'b' => ['x' => 200.0, 'y' => 0.0, 'width' => 120.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'border' => ['#a{flex:0 1 240px;border-left:40px solid;border-right:40px solid}#b{flex:0 1 240px}', ['a' => ['x' => 0.0, 'y' => 0.0, 'width' => 200.0], 'b' => ['x' => 200.0, 'y' => 0.0, 'width' => 120.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'frozen-minimum' => ['#a{flex:0 1 240px;margin:0 40px;min-width:160px}#b{flex:0 1 240px}', ['a' => ['x' => 40.0, 'y' => 0.0, 'width' => 160.0], 'b' => ['x' => 240.0, 'y' => 0.0, 'width' => 80.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-inner' => ['#a{box-sizing:border-box;flex:0 1 0px;padding:0 40px}#b{flex:0 1 400px}', ['a' => ['x' => 0.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => 80.0, 'y' => 0.0, 'width' => 240.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'no-shrink' => ['#a{flex:0 0 240px;margin:0 40px}#b{flex:0 1 240px}', ['a' => ['x' => 40.0, 'y' => 0.0, 'width' => 240.0], 'b' => ['x' => 320.0, 'y' => 0.0, 'width' => 0.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'fractional' => ['#row{width:320.5px}#a{flex:0 1 240px;margin:0 40px}#b{flex:0 1 240px}', ['a' => ['x' => 40.0, 'y' => 0.0, 'width' => 120.25], 'b' => ['x' => 200.25, 'y' => 0.0, 'width' => 120.25]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'huge-finite' => ['#a{flex:0 1e200 240px;margin:0 40px}#b{flex:0 1e200 240px}', ['a' => ['x' => 40.0, 'y' => 0.0, 'width' => 120.0], 'b' => ['x' => 200.0, 'y' => 0.0, 'width' => 120.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-inner-max-zero' => ['#a{box-sizing:border-box;flex:0 1 0px;padding:0 40px;max-width:0}#b{flex:0 1 400px}', ['a' => ['x' => 0.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => 80.0, 'y' => 0.0, 'width' => 240.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-inner-min-max' => ['#a{box-sizing:border-box;flex:0 1 40px;padding:0 40px;min-width:20px;max-width:40px}#b{flex:0 1 400px}', ['a' => ['x' => 0.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => 80.0, 'y' => 0.0, 'width' => 240.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'content-zero' => ['#a{flex:0 1 0px;padding:0 40px}#b{flex:0 1 400px}', ['a' => ['x' => 0.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => 80.0, 'y' => 0.0, 'width' => 240.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'column-negative-inner' => ['#row{width:64px;height:320px;flex-direction:column}#row>*{min-height:0;height:auto}#a{box-sizing:border-box;flex:0 1 0px;padding:40px 0}#b{flex:0 1 400px}', ['a' => ['y' => 0.0, 'height' => 80.0], 'b' => ['y' => 80.0, 'height' => 240.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-border-40' => ['#a{box-sizing:border-box;flex:0 1 0px;padding:0 40px;margin:0 -40px}#b{flex:0 1 500px}', ['a' => ['x' => -40.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => 0.0, 'y' => 0.0, 'width' => 320.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-content-40' => ['#a{box-sizing:content-box;flex:0 1 0px;padding:0 40px;margin:0 -40px}#b{flex:0 1 500px}', ['a' => ['x' => -40.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => 0.0, 'y' => 0.0, 'width' => 320.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'column-negative-margin-40' => ['#row{width:64px;height:320px;flex-direction:column}#row>*{min-height:0;height:auto}#a{box-sizing:border-box;flex:0 1 0px;padding:40px 0;margin:-40px 0}#b{flex:0 1 500px}', ['a' => ['y' => -40.0, 'height' => 80.0], 'b' => ['y' => 0.0, 'height' => 320.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-border-50' => ['#a{box-sizing:border-box;flex:0 1 0px;padding:0 40px;margin:0 -50px}#b{flex:0 1 500px}', ['a' => ['x' => -50.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => -20.0, 'y' => 0.0, 'width' => 340.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-content-50' => ['#a{box-sizing:content-box;flex:0 1 0px;padding:0 40px;margin:0 -50px}#b{flex:0 1 500px}', ['a' => ['x' => -50.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => -20.0, 'y' => 0.0, 'width' => 340.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'column-negative-margin-50' => ['#row{width:64px;height:320px;flex-direction:column}#row>*{min-height:0;height:auto}#a{box-sizing:border-box;flex:0 1 0px;padding:40px 0;margin:-50px 0}#b{flex:0 1 500px}', ['a' => ['y' => -50.0, 'height' => 80.0], 'b' => ['y' => -20.0, 'height' => 340.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-border-80' => ['#a{box-sizing:border-box;flex:0 1 0px;padding:0 40px;margin:0 -80px}#b{flex:0 1 500px}', ['a' => ['x' => -80.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => -80.0, 'y' => 0.0, 'width' => 400.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-content-80' => ['#a{box-sizing:content-box;flex:0 1 0px;padding:0 40px;margin:0 -80px}#b{flex:0 1 500px}', ['a' => ['x' => -80.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => -80.0, 'y' => 0.0, 'width' => 400.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'column-negative-margin-80' => ['#row{width:64px;height:320px;flex-direction:column}#row>*{min-height:0;height:auto}#a{box-sizing:border-box;flex:0 1 0px;padding:40px 0;margin:-80px 0}#b{flex:0 1 500px}', ['a' => ['y' => -80.0, 'height' => 80.0], 'b' => ['y' => -80.0, 'height' => 400.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-border-100' => ['#a{box-sizing:border-box;flex:0 1 0px;padding:0 40px;margin:0 -100px}#b{flex:0 1 500px}', ['a' => ['x' => -100.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => -120.0, 'y' => 0.0, 'width' => 440.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-content-100' => ['#a{box-sizing:content-box;flex:0 1 0px;padding:0 40px;margin:0 -100px}#b{flex:0 1 500px}', ['a' => ['x' => -100.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => -120.0, 'y' => 0.0, 'width' => 440.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'column-negative-margin-100' => ['#row{width:64px;height:320px;flex-direction:column}#row>*{min-height:0;height:auto}#a{box-sizing:border-box;flex:0 1 0px;padding:40px 0;margin:-100px 0}#b{flex:0 1 500px}', ['a' => ['y' => -100.0, 'height' => 80.0], 'b' => ['y' => -120.0, 'height' => 440.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-gap' => ['#row{gap:20px}#a{box-sizing:border-box;flex:0 1 0px;padding:0 40px;margin:0 -50px}#b{flex:0 1 500px}', ['a' => ['x' => -50.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => 0.0, 'y' => 0.0, 'width' => 320.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-reverse' => ['#row{flex-direction:row-reverse}#a{box-sizing:border-box;flex:0 1 0px;padding:0 40px;margin:0 -50px}#b{flex:0 1 500px}', ['a' => ['x' => 290.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => 0.0, 'y' => 0.0, 'width' => 340.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-percent' => ['#a{box-sizing:border-box;flex:0 1 0%;padding:0 40px;margin:0 -50px}#b{flex:0 1 500px}', ['a' => ['x' => -50.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => -20.0, 'y' => 0.0, 'width' => 340.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-max' => ['#a{box-sizing:border-box;flex:0 1 240px;max-width:80px;padding:0 40px;margin:0 -100px}#b{flex:0 1 500px}', ['a' => ['x' => -100.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => -120.0, 'y' => 0.0, 'width' => 440.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-wrap' => ['#row{flex-wrap:wrap;gap:32px}#a{box-sizing:border-box;flex:0 1 0px;padding:0 40px;margin:0 -100px}#b{flex:0 1 400px}', ['a' => ['x' => -100.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => -88.0, 'y' => 0.0, 'width' => 400.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-wrap-next-line' => ['#row{flex-wrap:wrap}#a{box-sizing:border-box;flex:0 1 0px;padding:0 40px;margin:0 -50px}#b{flex:0 1 400px}', ['a' => ['x' => -50.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => 0.0, 'y' => 32.0, 'width' => 320.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'column-negative-margin-reverse' => ['#row{width:64px;height:320px;flex-direction:column-reverse}#row>*{min-height:0;height:auto}#a{box-sizing:border-box;flex:0 1 0px;padding:40px 0;margin:-50px 0}#b{flex:0 1 500px}', ['a' => ['y' => 290.0, 'height' => 80.0], 'b' => ['y' => 0.0, 'height' => 340.0]], '<div id="a">a</div><div id="b">b</div>'];
        yield 'negative-margin-three-items' => ['#a,#b{box-sizing:border-box;flex:0 1 0px;padding:0 40px;margin:0 -50px}#c{flex:0 1 500px}', ['a' => ['x' => -50.0, 'y' => 0.0, 'width' => 80.0], 'b' => ['x' => -70.0, 'y' => 0.0, 'width' => 80.0], 'c' => ['x' => -40.0, 'y' => 0.0, 'width' => 360.0]], '<div id="a">a</div><div id="b">b</div><div id="c">c</div>'];
    }
}
