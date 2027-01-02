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

final class VerticalGridAlignmentTest extends TestCase
{
    #[DataProvider('provideAlignment')]
    public function testPhysicalItemAlignmentUsesTheGridAxes(string $html, array $expected)
    {
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(400, 200, null, null, null, null, [], ''));
        $result = $session->render();
        foreach ($expected as $id => $coordinates) {
            $bounds = $result->getBounds($session->getDocument()->querySelector('#'.$id))[0];
            $this->assertSame($coordinates, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    public static function provideAlignment(): iterable
    {
        yield 'horizontal-tb-ltr-start-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:start;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 1.0, 10.0, 5.0],
                'b' => [26.0, 1.0, 10.0, 5.0],
                'c' => [4.0, 42.0, 10.0, 5.0],
                'd' => [26.0, 42.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-ltr-end-end' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:end;'
                .'align-items:end"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [8.0, 32.0, 10.0, 5.0],
                'b' => [40.0, 32.0, 10.0, 5.0],
                'c' => [8.0, 72.0, 10.0, 5.0],
                'd' => [40.0, 72.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-ltr-left-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:left;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 1.0, 10.0, 5.0],
                'b' => [26.0, 1.0, 10.0, 5.0],
                'c' => [4.0, 42.0, 10.0, 5.0],
                'd' => [26.0, 42.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-ltr-right-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:right;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [8.0, 1.0, 10.0, 5.0],
                'b' => [40.0, 1.0, 10.0, 5.0],
                'c' => [8.0, 42.0, 10.0, 5.0],
                'd' => [40.0, 42.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-ltr-center-center' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:center;'
                .'align-items:center"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [6.0, 16.5, 10.0, 5.0],
                'b' => [33.0, 16.5, 10.0, 5.0],
                'c' => [6.0, 57.0, 10.0, 5.0],
                'd' => [33.0, 57.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-ltr-normal-normal' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:normal;'
                .'align-items:normal"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 1.0, 10.0, 5.0],
                'b' => [26.0, 1.0, 10.0, 5.0],
                'c' => [4.0, 42.0, 10.0, 5.0],
                'd' => [26.0, 42.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-ltr-stretch-stretch' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:stretch;'
                .'align-items:stretch"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px">'
                .'</i><i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 1.0, 10.0, 5.0],
                'b' => [26.0, 1.0, 10.0, 5.0],
                'c' => [4.0, 42.0, 10.0, 5.0],
                'd' => [26.0, 42.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-ltr-start-end' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:start;'
                .'align-items:end"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 32.0, 10.0, 5.0],
                'b' => [26.0, 32.0, 10.0, 5.0],
                'c' => [4.0, 72.0, 10.0, 5.0],
                'd' => [26.0, 72.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-rtl-start-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:start;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 1.0, 10.0, 5.0],
                'b' => [66.0, 1.0, 10.0, 5.0],
                'c' => [88.0, 42.0, 10.0, 5.0],
                'd' => [66.0, 42.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-rtl-end-end' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:end;'
                .'align-items:end"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [84.0, 32.0, 10.0, 5.0],
                'b' => [52.0, 32.0, 10.0, 5.0],
                'c' => [84.0, 72.0, 10.0, 5.0],
                'd' => [52.0, 72.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-rtl-left-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:left;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [84.0, 1.0, 10.0, 5.0],
                'b' => [52.0, 1.0, 10.0, 5.0],
                'c' => [84.0, 42.0, 10.0, 5.0],
                'd' => [52.0, 42.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-rtl-right-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:right;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 1.0, 10.0, 5.0],
                'b' => [66.0, 1.0, 10.0, 5.0],
                'c' => [88.0, 42.0, 10.0, 5.0],
                'd' => [66.0, 42.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-rtl-center-center' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:center;'
                .'align-items:center"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [86.0, 16.5, 10.0, 5.0],
                'b' => [59.0, 16.5, 10.0, 5.0],
                'c' => [86.0, 57.0, 10.0, 5.0],
                'd' => [59.0, 57.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-rtl-normal-normal' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:normal;'
                .'align-items:normal"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 1.0, 10.0, 5.0],
                'b' => [66.0, 1.0, 10.0, 5.0],
                'c' => [88.0, 42.0, 10.0, 5.0],
                'd' => [66.0, 42.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-rtl-stretch-stretch' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:stretch;'
                .'align-items:stretch"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px">'
                .'</i><i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 1.0, 10.0, 5.0],
                'b' => [66.0, 1.0, 10.0, 5.0],
                'c' => [88.0, 42.0, 10.0, 5.0],
                'd' => [66.0, 42.0, 10.0, 5.0],
            ],
        ];
        yield 'horizontal-tb-rtl-start-end' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:horizontal-tb;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:start;'
                .'align-items:end"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 32.0, 10.0, 5.0],
                'b' => [66.0, 32.0, 10.0, 5.0],
                'c' => [88.0, 72.0, 10.0, 5.0],
                'd' => [66.0, 72.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-ltr-start-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:start;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 1.0, 10.0, 5.0],
                'b' => [88.0, 23.0, 10.0, 5.0],
                'c' => [47.0, 1.0, 10.0, 5.0],
                'd' => [47.0, 23.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-ltr-end-end' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:end;'
                .'align-items:end"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [64.0, 12.0, 10.0, 5.0],
                'b' => [64.0, 44.0, 10.0, 5.0],
                'c' => [4.0, 12.0, 10.0, 5.0],
                'd' => [4.0, 44.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-ltr-left-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:left;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 1.0, 10.0, 5.0],
                'b' => [88.0, 23.0, 10.0, 5.0],
                'c' => [47.0, 1.0, 10.0, 5.0],
                'd' => [47.0, 23.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-ltr-right-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:right;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 12.0, 10.0, 5.0],
                'b' => [88.0, 44.0, 10.0, 5.0],
                'c' => [47.0, 12.0, 10.0, 5.0],
                'd' => [47.0, 44.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-ltr-center-center' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:center;'
                .'align-items:center"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [76.0, 6.5, 10.0, 5.0],
                'b' => [76.0, 33.5, 10.0, 5.0],
                'c' => [25.5, 6.5, 10.0, 5.0],
                'd' => [25.5, 33.5, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-ltr-normal-normal' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:normal;'
                .'align-items:normal"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 1.0, 10.0, 5.0],
                'b' => [88.0, 23.0, 10.0, 5.0],
                'c' => [47.0, 1.0, 10.0, 5.0],
                'd' => [47.0, 23.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-ltr-stretch-stretch' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:stretch;'
                .'align-items:stretch"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px">'
                .'</i><i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 1.0, 10.0, 5.0],
                'b' => [88.0, 23.0, 10.0, 5.0],
                'c' => [47.0, 1.0, 10.0, 5.0],
                'd' => [47.0, 23.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-ltr-start-end' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:start;'
                .'align-items:end"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [64.0, 1.0, 10.0, 5.0],
                'b' => [64.0, 23.0, 10.0, 5.0],
                'c' => [4.0, 1.0, 10.0, 5.0],
                'd' => [4.0, 23.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-rtl-start-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:start;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 72.0, 10.0, 5.0],
                'b' => [88.0, 50.0, 10.0, 5.0],
                'c' => [47.0, 72.0, 10.0, 5.0],
                'd' => [47.0, 50.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-rtl-end-end' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:end;'
                .'align-items:end"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [64.0, 61.0, 10.0, 5.0],
                'b' => [64.0, 29.0, 10.0, 5.0],
                'c' => [4.0, 61.0, 10.0, 5.0],
                'd' => [4.0, 29.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-rtl-left-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:left;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 61.0, 10.0, 5.0],
                'b' => [88.0, 29.0, 10.0, 5.0],
                'c' => [47.0, 61.0, 10.0, 5.0],
                'd' => [47.0, 29.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-rtl-right-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:right;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 72.0, 10.0, 5.0],
                'b' => [88.0, 50.0, 10.0, 5.0],
                'c' => [47.0, 72.0, 10.0, 5.0],
                'd' => [47.0, 50.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-rtl-center-center' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:center;'
                .'align-items:center"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [76.0, 66.5, 10.0, 5.0],
                'b' => [76.0, 39.5, 10.0, 5.0],
                'c' => [25.5, 66.5, 10.0, 5.0],
                'd' => [25.5, 39.5, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-rtl-normal-normal' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:normal;'
                .'align-items:normal"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 72.0, 10.0, 5.0],
                'b' => [88.0, 50.0, 10.0, 5.0],
                'c' => [47.0, 72.0, 10.0, 5.0],
                'd' => [47.0, 50.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-rtl-stretch-stretch' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:stretch;'
                .'align-items:stretch"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px">'
                .'</i><i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [88.0, 72.0, 10.0, 5.0],
                'b' => [88.0, 50.0, 10.0, 5.0],
                'c' => [47.0, 72.0, 10.0, 5.0],
                'd' => [47.0, 50.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-rl-rtl-start-end' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:start;'
                .'align-items:end"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [64.0, 72.0, 10.0, 5.0],
                'b' => [64.0, 50.0, 10.0, 5.0],
                'c' => [4.0, 72.0, 10.0, 5.0],
                'd' => [4.0, 50.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-ltr-start-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:start;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 1.0, 10.0, 5.0],
                'b' => [4.0, 23.0, 10.0, 5.0],
                'c' => [45.0, 1.0, 10.0, 5.0],
                'd' => [45.0, 23.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-ltr-end-end' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:end;'
                .'align-items:end"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [28.0, 12.0, 10.0, 5.0],
                'b' => [28.0, 44.0, 10.0, 5.0],
                'c' => [88.0, 12.0, 10.0, 5.0],
                'd' => [88.0, 44.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-ltr-left-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:left;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 1.0, 10.0, 5.0],
                'b' => [4.0, 23.0, 10.0, 5.0],
                'c' => [45.0, 1.0, 10.0, 5.0],
                'd' => [45.0, 23.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-ltr-right-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:right;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 12.0, 10.0, 5.0],
                'b' => [4.0, 44.0, 10.0, 5.0],
                'c' => [45.0, 12.0, 10.0, 5.0],
                'd' => [45.0, 44.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-ltr-center-center' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:center;'
                .'align-items:center"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [16.0, 6.5, 10.0, 5.0],
                'b' => [16.0, 33.5, 10.0, 5.0],
                'c' => [66.5, 6.5, 10.0, 5.0],
                'd' => [66.5, 33.5, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-ltr-normal-normal' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:normal;'
                .'align-items:normal"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 1.0, 10.0, 5.0],
                'b' => [4.0, 23.0, 10.0, 5.0],
                'c' => [45.0, 1.0, 10.0, 5.0],
                'd' => [45.0, 23.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-ltr-stretch-stretch' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:stretch;'
                .'align-items:stretch"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px">'
                .'</i><i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 1.0, 10.0, 5.0],
                'b' => [4.0, 23.0, 10.0, 5.0],
                'c' => [45.0, 1.0, 10.0, 5.0],
                'd' => [45.0, 23.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-ltr-start-end' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:ltr;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:start;'
                .'align-items:end"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [28.0, 1.0, 10.0, 5.0],
                'b' => [28.0, 23.0, 10.0, 5.0],
                'c' => [88.0, 1.0, 10.0, 5.0],
                'd' => [88.0, 23.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-rtl-start-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:start;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 72.0, 10.0, 5.0],
                'b' => [4.0, 50.0, 10.0, 5.0],
                'c' => [45.0, 72.0, 10.0, 5.0],
                'd' => [45.0, 50.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-rtl-end-end' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:end;'
                .'align-items:end"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [28.0, 61.0, 10.0, 5.0],
                'b' => [28.0, 29.0, 10.0, 5.0],
                'c' => [88.0, 61.0, 10.0, 5.0],
                'd' => [88.0, 29.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-rtl-left-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:left;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 61.0, 10.0, 5.0],
                'b' => [4.0, 29.0, 10.0, 5.0],
                'c' => [45.0, 61.0, 10.0, 5.0],
                'd' => [45.0, 29.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-rtl-right-start' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:right;'
                .'align-items:start"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 72.0, 10.0, 5.0],
                'b' => [4.0, 50.0, 10.0, 5.0],
                'c' => [45.0, 72.0, 10.0, 5.0],
                'd' => [45.0, 50.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-rtl-center-center' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:center;'
                .'align-items:center"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [16.0, 66.5, 10.0, 5.0],
                'b' => [16.0, 39.5, 10.0, 5.0],
                'c' => [66.5, 66.5, 10.0, 5.0],
                'd' => [66.5, 39.5, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-rtl-normal-normal' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:normal;'
                .'align-items:normal"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 72.0, 10.0, 5.0],
                'b' => [4.0, 50.0, 10.0, 5.0],
                'c' => [45.0, 72.0, 10.0, 5.0],
                'd' => [45.0, 50.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-rtl-stretch-stretch' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:stretch;'
                .'align-items:stretch"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px">'
                .'</i><i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [4.0, 72.0, 10.0, 5.0],
                'b' => [4.0, 50.0, 10.0, 5.0],
                'c' => [45.0, 72.0, 10.0, 5.0],
                'd' => [45.0, 50.0, 10.0, 5.0],
            ],
        ];
        yield 'vertical-lr-rtl-start-end' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-lr;direction:rtl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:start;'
                .'align-items:end"><i id="a" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="b" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="c" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i>'
                .'<i id="d" tabindex="0" style="width:10px;height:5px;margin:1px 2px 3px 4px"></i></div>',
            [
                'a' => [28.0, 72.0, 10.0, 5.0],
                'b' => [28.0, 50.0, 10.0, 5.0],
                'c' => [88.0, 72.0, 10.0, 5.0],
                'd' => [88.0, 50.0, 10.0, 5.0],
            ],
        ];
    }
}
