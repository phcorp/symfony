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

final class FlexSubunitShrinkTest extends TestCase
{
    #[DataProvider('provideShrinkingRows')]
    public function testRemainingShrinkFactorsBelowOneLimitTheInitialFreeSpace(string $css, bool $vertical, array $expected)
    {
        $html = '<!doctype html><style>html,body{margin:0;font:16px/16px monospace}#row{display:flex;width:320px;height:64px;align-items:flex-start}#row>*{min-width:0;min-height:0;flex:0 .25 240px;height:16px}'.$css.'</style><div id="row"><div id="a">a</div><div id="b">b</div></div>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(600, 500));
        foreach ($expected as $id => $coordinates) {
            $bounds = $result->getBounds($result->getDocument()->getElementById($id))[0];
            $this->assertSame($coordinates, $vertical ? [$bounds->y, $bounds->height] : [$bounds->x, $bounds->width]);
        }
    }

    public static function provideShrinkingRows(): iterable
    {
        yield 'equal-quarter' => ['', false, ['a' => [0.0, 200.0], 'b' => [200.0, 200.0]]];
        yield 'unequal' => ['#a{flex-shrink:.125}#b{flex-shrink:.25}', false, ['a' => [0.0, 220.0], 'b' => [220.0, 200.0]]];
        yield 'frozen-min' => ['#a{min-width:230px}', false, ['a' => [0.0, 230.0], 'b' => [230.0, 200.0]]];
        yield 'frozen-max' => ['#a{max-width:180px}', false, ['a' => [0.0, 180.0], 'b' => [180.0, 200.0]]];
        yield 'margins' => ['#a{margin-inline:40px}', false, ['a' => [40.0, 180.0], 'b' => [260.0, 180.0]]];
        yield 'negative-margins' => ['#a{margin-inline:-40px}', false, ['a' => [-40.0, 220.0], 'b' => [140.0, 220.0]]];
        yield 'padding' => ['#a{padding-inline:40px}', false, ['a' => [0.0, 260.0], 'b' => [260.0, 180.0]]];
        yield 'borderbox-padding' => ['#a{padding-inline:40px;box-sizing:border-box}', false, ['a' => [0.0, 208.0], 'b' => [208.0, 192.0]]];
        yield 'row-reverse' => ['#row{flex-direction:row-reverse}', false, ['a' => [120.0, 200.0], 'b' => [-80.0, 200.0]]];
        yield 'column' => ['#row{flex-direction:column;height:320px;width:64px}#row>*{height:auto}', true, ['a' => [0.0, 200.0], 'b' => [200.0, 200.0]]];
        yield 'zero-peer' => ['#a{flex-shrink:0}', false, ['a' => [0.0, 240.0], 'b' => [240.0, 200.0]]];
        yield 'fractional-room' => ['#row{width:320.5px}', false, ['a' => [0.0, 200.125], 'b' => [200.125, 200.125]]];
        yield 'gap' => ['#row{gap:16px}', false, ['a' => [0.0, 196.0], 'b' => [212.0, 196.0]]];
        yield 'at-one' => ['#a,#b{flex-shrink:.5}', false, ['a' => [0.0, 160.0], 'b' => [160.0, 160.0]]];
        yield 'above-one' => ['#a,#b{flex-shrink:.75}', false, ['a' => [0.0, 160.0], 'b' => [160.0, 160.0]]];
    }
}
