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

final class AnchorOverflowTest extends TestCase
{
    #[DataProvider('heights')]
    public function testRootScrollableContentProvidesRoomForAnchorPlacement(int $height, float $y)
    {
        $html =
            '<!doctype html><style>*{margin:0;padding:0;border:0}'
            .'#a{anchor-name:--a;position:fixed;left:16px;top:48px;width:64px;height:16px}'
            .'.popup{position:fixed;position-anchor:--a;position-area:bottom span-right;width:96px;height:144px}'
            .'#missing{position-try-fallbacks:--missing}#flipped{position-try-fallbacks:flip-block}</style>'
            .'<div id="a"></div><div class="popup" id="normal"></div><div class="popup" id="missing"></div>'
            .'<div class="popup" id="flipped"></div><div style="height:'
            .$height
            .'px"></div>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(480, 160));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        foreach (['normal', 'missing', 'flipped'] as $id) {
            $bounds = $result->getBounds($document->querySelector('#'.$id))[0];
            $this->assertSame([16., $y, 96., 144.], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
        $this->assertSame($source, $document->saveHtml());
    }

    public function testDocumentHeightChangesPreserveTheSourceAndPriorResult()
    {
        $session = new HtmlRenderer()->createSession(
            '<!doctype html><style>*{margin:0;padding:0;border:0}'
            .'#a{anchor-name:--a;position:fixed;left:16px;top:48px;width:64px;height:16px}'
            .'#popup{position:fixed;position-anchor:--a;position-area:bottom span-right;width:96px;height:144px}'
            .'</style><div id="a"></div><div id="popup"></div><div id="spacer" style="height:0px"></div>',
            new RenderingContext(480, 160),
        );
        $document = $session->getDocument();
        $popup = $document->querySelector('#popup');
        $first = $session->render();
        $this->assertSame(16., $first->getBounds($popup)[0]->y);
        foreach ([400 => 64., 0 => 16.] as $height => $expected) {
            $document->querySelector('#spacer')->setAttribute('style', 'height:'.$height.'px');
            $source = $document->saveHtml();
            $this->assertSame($expected, $session->render()->getBounds($popup)[0]->y);
            $this->assertSame($source, $document->saveHtml());
            $this->assertSame(16., $first->getBounds($popup)[0]->y);
            $this->assertSame($popup, $document->querySelector('#popup'));
        }
    }

    public function testRootOverflowAlignmentPreservesPercentageSizing()
    {
        $html =
            '<!doctype html><style>*{margin:0;padding:0;border:0}'
            .'#a{anchor-name:--a;position:fixed;left:16px;top:48px;width:64px;height:16px}'
            .'#percent{position:fixed;position-anchor:--a;position-area:bottom span-right;width:96px;height:50%}'
            .'#b{anchor-name:--b;position:fixed;left:16px;top:300px;width:64px;height:16px}'
            .'#center{position:fixed;position-anchor:--b;position-area:center right;width:96px;height:20px}'
            .'</style><div id="a"></div><div id="percent"></div><div id="b"></div><div id="center"></div>'
            .'<div style="height:400px"></div>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(480, 160));
        $document = $session->getDocument();
        $result = $session->render();
        $percent = $result->getBounds($document->querySelector('#percent'))[0];
        $this->assertSame([16., 64., 96., 48.], [$percent->x, $percent->y, $percent->width, $percent->height]);
        $center = $result->getBounds($document->querySelector('#center'))[0];
        $this->assertSame([80., 298., 96., 20.], [$center->x, $center->y, $center->width, $center->height]);
    }

    #[DataProvider('localContexts')]
    public function testLocalContainingBlocksKeepTheirOwnConstraint(string $position, string $transform)
    {
        $session = new HtmlRenderer()->createSession(
            '<!doctype html><style>*{margin:0;padding:0;border:0}#scope{position:relative;width:480px;height:160px;'
            .$transform
            .'}#a{anchor-name:--a;position:absolute;left:16px;top:48px;width:64px;height:16px}#popup{position:'
            .$position
            .';position-anchor:--a;position-area:bottom span-right;width:96px;height:144px}</style>'
            .'<section id="scope"><div id="a"></div><div id="popup"></div></section><div style="height:400px">'
            .'</div>',
            new RenderingContext(480, 160),
        );
        $document = $session->getDocument();
        $bounds = $session->render()->getBounds($document->querySelector('#popup'))[0];
        $this->assertSame([16., 16., 96., 144.], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
    }

    public static function localContexts(): iterable
    {
        yield 'absolute' => ['absolute', ''];
        yield 'fixed in transform' => ['fixed', 'transform:translate(0px)'];
    }

    #[DataProvider('alternativeHeights')]
    public function testFallbackFitStillUsesTheViewport(int $height, float $normal)
    {
        $session = new HtmlRenderer()->createSession(
            '<!doctype html><style>*{margin:0;padding:0;border:0}'
            .'#a{anchor-name:--a;position:fixed;left:16px;top:100px;width:64px;height:16px}'
            .'.popup{position:fixed;position-anchor:--a;position-area:bottom span-right;width:96px;height:60px}'
            .'#flip{position-try-fallbacks:flip-block}</style><div id="a"></div><div class="popup" id="normal">'
            .'</div><div class="popup" id="flip"></div><div style="height:'
            .$height
            .'px"></div>',
            new RenderingContext(480, 160),
        );
        $document = $session->getDocument();
        $result = $session->render();
        $this->assertSame($normal, $result->getBounds($document->querySelector('#normal'))[0]->y);
        $this->assertSame(40., $result->getBounds($document->querySelector('#flip'))[0]->y);
    }

    public static function alternativeHeights(): iterable
    {
        yield 'viewport only' => [0, 100.];
        yield 'scrollable document' => [400, 116.];
    }

    #[DataProvider('fallbackLists')]
    public function testSeparateFlipAlternativesAreNotCombined(string $fallback, array $expected)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>*{margin:0;padding:0;border:0}#a{anchor-name:--a;position:fixed;left:180px;top:80px;width:10px;height:10px}#popup{position:fixed;position-anchor:--a;position-area:bottom right;width:30px;height:30px;position-try-fallbacks:'.$fallback.'}</style><div id="a"></div><div id="popup"></div>', new RenderingContext(200, 100));
        $bounds = $session->render()->getBounds($session->getDocument()->querySelector('#popup'))[0];
        $this->assertSame($expected, [$bounds->x, $bounds->y]);
    }

    public static function fallbackLists(): iterable
    {
        yield 'two alternatives' => ['flip-block, flip-inline', [170., 70.]];
        yield 'one combined alternative' => ['flip-block flip-inline', [150., 50.]];
    }

    public static function heights(): iterable
    {
        yield 'viewport only' => [0, 16.];
        yield 'scrollable document' => [400, 64.];
    }
}
