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

final class IntrinsicFlexBasisTest extends TestCase
{
    #[DataProvider('basisCases')]
    public function testIntrinsicRowsRespectNonShrinkingDefiniteBases(string $declaration, string $content, float $expected, float $width, float $height, int $dpr)
    {
        $html = '<!doctype html><style>*{box-sizing:border-box}body{margin:0;width:40ch}.row{display:flex}#a{display:flex;flex:none}#a>span{display:block;margin:0 1ch;'.$declaration.'}#b{flex:none}</style><div class="row"><div id="a">'.$content.'</div><div id="b">b</div></div>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext($width, $height, null, null, null, new FontStyle('monospace', 16, 16), ['resolution' => $dpr.'dppx']));
        $frame = $session->render();
        $row = $session->getDocument()->getElementById('a');
        $sibling = $session->getDocument()->getElementById('b');
        $this->assertSame($expected * 8, $frame->getBounds($row)[0]->width);
        $this->assertSame(8.0, $frame->getBounds($sibling)[0]->width);
        $this->assertSame($expected * 8, $frame->getBounds($sibling)[0]->x);
    }

    #[DataProvider('chromeCases')]
    public function testBasisFloorsRespectFractionalBorderBoxAndContentBoxConstraints(string $declaration, float $expected, float $width, float $height, int $dpr)
    {
        $html = '<!doctype html><style>*{box-sizing:border-box}body{margin:0;width:40ch}.row{display:flex}#a{display:flex;flex:none}#a>span{display:block;margin:0 8px;padding:0 3px;border:2px solid;flex:1 0 40.5px;'.$declaration.'}#b{flex:none}</style><div class="row"><div id="a"><span>a</span><span>b</span></div><div id="b">b</div></div>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext($width, $height, null, null, null, new FontStyle('monospace', 16, 16), ['resolution' => $dpr.'dppx']));
        $frame = $session->render();
        $this->assertSame($expected, $frame->getBounds($session->getDocument()->getElementById('a'))[0]->width);
        $this->assertSame($expected, $frame->getBounds($session->getDocument()->getElementById('b'))[0]->x);
    }

    public static function chromeCases(): iterable
    {
        foreach ([
            ['box-sizing:content-box', 133.0],
            ['box-sizing:border-box', 113.0],
            ['box-sizing:content-box;max-width:20px', 92.0],
            ['box-sizing:border-box;min-width:60px', 152.0],
        ] as [$declaration, $expected]) {
            foreach ([[390.0, 844.0], [768.0, 1024.0], [1440.0, 900.0]] as [$width, $height]) {
                foreach ([1, 2] as $dpr) {
                    yield [$declaration, $expected, $width, $height, $dpr];
                }
            }
        }
    }

    public static function basisCases(): iterable
    {
        foreach ([
            ['flex:1 0 4ch', 12.0, 14.0],
            ['flex:1 1 4ch', 6.0, 14.0],
            ['flex:0 0 4ch', 12.0, 14.0],
            ['flex:0 1 4ch', 6.0, 14.0],
            ['flex:2 1 4ch', 6.0, 14.0],
            ['flex:0.5 1 4ch', 6.0, 14.0],
            ['flex:1 0 25%', 6.0, 14.0],
            ['flex:1 0 0%', 6.0, 14.0],
            ['flex:1 0 auto', 6.0, 14.0],
            ['flex:1 0 content', 6.0, 14.0],
            ['flex:1 0 4ch;width:2ch', 12.0, 12.0],
            ['flex:1 0 4ch;max-width:2ch', 8.0, 8.0],
        ] as [$declaration, $short, $long]) {
            foreach ([['<span>a</span><span>b</span>', $short], ['<span>aaaaaa</span><span>bbbb</span>', $long]] as [$content, $expected]) {
                foreach ([[390.0, 844.0], [768.0, 1024.0], [1440.0, 900.0]] as [$width, $height]) {
                    foreach ([1, 2] as $dpr) {
                        yield [$declaration, $content, $expected, $width, $height, $dpr];
                    }
                }
            }
        }
    }
}
