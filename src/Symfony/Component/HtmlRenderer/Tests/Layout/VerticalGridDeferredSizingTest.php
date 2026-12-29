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

final class VerticalGridDeferredSizingTest extends TestCase
{
    #[DataProvider('provideDeferred')]
    public function testPhysicalAreasKeepTheirOwnSizeAndPercentageBases(string $html, array $expected, array $owner)
    {
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(400, 200, null, null, null, null, [], ''));
        $result = $session->render();
        $grid = $result->getBounds($session->getDocument()->querySelector('#grid'))[0];
        $this->assertSame($owner, [$grid->width, $grid->height]);
        foreach ($expected as $id => $coordinates) {
            $bounds = $result->getBounds($session->getDocument()->querySelector('#'.$id))[0];
            $this->assertSame($coordinates, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    public static function provideDeferred(): iterable
    {
        yield 'vertical-auto-height' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;width:100px;grid-template-columns:3px '
                .'4px;grid-template-rows:40px 1fr;gap:1px 2px"><i id="a" style="" tabindex="0"></i>'
                .'<i id="b" style="" tabindex="0"></i><i id="c" style="" tabindex="0"></i>'
                .'<i id="d" style="" tabindex="0"></i></div>',
            [
                'a' => [60.0, 0.0, 40.0, 3.0],
                'b' => [60.0, 5.0, 40.0, 4.0],
                'c' => [0.0, 0.0, 59.0, 3.0],
                'd' => [0.0, 5.0, 59.0, 4.0],
            ],
            [100.0, 9.0],
        ];
        yield 'vertical-auto-width' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;height:50px;grid-template-columns:3px '
                .'4px;grid-template-rows:40px 1fr;gap:1px 2px"><i id="a" style="" tabindex="0"></i>'
                .'<i id="b" style="" tabindex="0"></i><i id="c" style="" tabindex="0"></i>'
                .'<i id="d" style="" tabindex="0"></i></div>',
            [
                'a' => [1.0, 0.0, 40.0, 3.0],
                'b' => [1.0, 5.0, 40.0, 4.0],
                'c' => [0.0, 0.0, 0.0, 3.0],
                'd' => [0.0, 5.0, 0.0, 4.0],
            ],
            [41.0, 50.0],
        ];
        yield 'vertical-physical-percent' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px">'
                .'<i id="a" style="width:50%;height:50%;margin:10%;padding:5%;box-sizing:border-box" tabindex="0"></i>'
                .'<i id="b" style="width:50%;height:50%;margin:10%;padding:5%;box-sizing:border-box" tabindex="0"></i>'
                .'<i id="c" style="width:50%;height:50%;margin:10%;padding:5%;box-sizing:border-box" tabindex="0"></i>'
                .'<i id="d" style="width:50%;height:50%;margin:10%;padding:5%;box-sizing:border-box" tabindex="0"></i>'
                .'</div>',
            [
                'a' => [78.0, 2.0, 20.0, 10.0],
                'b' => [77.0, 25.0, 20.0, 15.0],
                'c' => [27.5, 2.0, 29.5, 10.0],
                'd' => [26.5, 25.0, 29.5, 15.0],
            ],
            [100.0, 80.0],
        ];
        yield 'horizontal-physical-percent' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px">'
                .'<i id="a" style="width:50%;height:50%;margin:10%;padding:5%;box-sizing:border-box" tabindex="0"></i>'
                .'<i id="b" style="width:50%;height:50%;margin:10%;padding:5%;box-sizing:border-box" tabindex="0"></i>'
                .'<i id="c" style="width:50%;height:50%;margin:10%;padding:5%;box-sizing:border-box" tabindex="0"></i>'
                .'<i id="d" style="width:50%;height:50%;margin:10%;padding:5%;box-sizing:border-box" tabindex="0"></i>'
                .'</div>',
            [
                'a' => [2.0, 2.0, 10.0, 20.0],
                'b' => [25.0, 3.0, 15.0, 20.0],
                'c' => [2.0, 43.0, 10.0, 19.5],
                'd' => [25.0, 44.0, 15.0, 19.5],
            ],
            [100.0, 80.0],
        ];
    }
}
