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
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\RenderSession;

final class FragmentScrollOwnershipTest extends TestCase
{
    public function testMovingAClippingAncestorMovesTheChildHitRegion()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}#box{position:absolute;top:32px;left:0;width:80px;height:48px;overflow:clip}#text{height:80px;background:red}</style><div id="box"><div id="text">hello</div></div>', new RenderingContext(240, 320));
        $box = $session->getDocument()->getElementById('box');
        $text = $session->getDocument()->getElementById('text');
        $before = $session->render();
        $this->assertSame([[0.0, 32.0, 80.0, 80.0]], $this->bounds($before, $text));
        $box->setAttribute('style', 'top:192px;left:32px');
        $after = $session->render();
        $this->assertSame([[32.0, 192.0, 80.0, 80.0]], $this->bounds($after, $text));
        $this->assertTrue(array_any($after->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-clip' === $operation['type'] && [32.0, 192.0, 80.0, 48.0] === [$operation['x'], $operation['y'], $operation['width'], $operation['height']]));
        $this->assertSame($text, $after->getElementAt(33, 225));
        $this->assertNotSame($text, $after->getElementAt(33, 240));
        $this->assertSame([[0.0, 32.0, 80.0, 80.0]], $this->bounds($before, $text));
        $this->assertSame($text, $session->getDocument()->getElementById('text'));
    }

    public function testVerticalScrollingKeepsEveryFragmentAndClipsTheirHits()
    {
        $session = $this->columns(176, 32);
        $owner = $session->getDocument()->getElementById('owner');
        $port = $session->getDocument()->getElementById('port');
        $source = $session->getDocument()->saveHtml();
        $initial = $session->render();
        $this->assertSame([[0.0, 32.0, 80.0, 64.0], [96.0, 32.0, 80.0, 32.0]], $this->bounds($initial, $owner));
        $session->scroll($port, 0, 16);
        $this->assertSame([[0.0, 16.0, 80.0, 64.0], [96.0, 16.0, 80.0, 32.0]], $this->bounds($session->render(), $owner));
        $session->scroll($port, 0, 48);
        $result = $session->render();
        $this->assertSame([[0.0, -16.0, 80.0, 64.0], [96.0, -16.0, 80.0, 32.0]], $this->bounds($result, $owner));
        $this->assertSame($owner, $result->getElementAt(112, 8)?->parentElement);
        $this->assertNotSame($owner, $result->getElementAt(112, 24)?->parentElement);
        $this->assertSame($source, $session->getDocument()->saveHtml());
        $this->assertSame([[0.0, 32.0, 80.0, 64.0], [96.0, 32.0, 80.0, 32.0]], $this->bounds($initial, $owner));
    }

    public function testAContinuationKeepsHitOwnershipWhenAnEarlierFragmentIsOutsideTheClip()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="owner">a</div>');
        $owner = $document->getElementById('owner');
        foreach ([[new Rect(0, -32, 80, 32), new Rect(96, 0, 80, 32), true], [new Rect(0, -64, 80, 32), new Rect(96, -32, 80, 32), false]] as [$first, $second, $visible]) {
            $layout = new Fragment($document->body, new Rect(0, 0, 176, 160), ['overflow' => 'clip'], null, [new Fragment($owner, $first, [], 'a'), new Fragment($owner, $second, [], 'a')]);
            $result = new RenderingResult($document, new \SplObjectStorage(), $layout, (new Painter())->paint($layout));
            $this->assertEquals([$first, $second], $result->getBounds($owner));
            $this->assertNotSame($owner, $result->getElementAt(40, 8));
            $this->assertSame($visible ? $owner : $document->body, $result->getElementAt(112, 8));
            $this->assertSame($owner, $document->getElementById('owner'));
        }
    }

    public function testHorizontalClippingKeepsTheVisibleContinuationAndFirstFragment()
    {
        $session = $this->columns(120, 0);
        $owner = $session->getDocument()->getElementById('owner');
        $port = $session->getDocument()->getElementById('port');
        $result = $session->render();
        $this->assertSame([[0.0, 0.0, 80.0, 64.0], [96.0, 0.0, 80.0, 32.0]], $this->bounds($result, $owner));
        $this->assertSame($owner, $result->getElementAt(112, 24)?->parentElement);
        $this->assertNotSame($owner, $result->getElementAt(128, 24)?->parentElement);
        $this->assertSame($owner, $result->getElementAt(40, 56)?->parentElement);
        $session->scroll($port, 32, 0);
        $result = $session->render();
        $this->assertSame([[-32.0, 0.0, 80.0, 64.0], [64.0, 0.0, 80.0, 32.0]], $this->bounds($result, $owner));
        $this->assertSame($owner, $result->getElementAt(112, 24)?->parentElement);
        $this->assertNotSame($owner, $result->getElementAt(128, 24)?->parentElement);
    }

    private function columns(int $width, int $before, bool $break = false): RenderSession
    {
        $html =
            '<!doctype html><style>html,body,p{margin:0;padding:0;font:16px/16px monospace}#port{width:'
            .$width
            .'px;height:160px;overflow:hidden;scrollbar-width:none}#before{height:'
            .$before
            .'px}#columns{width:176px;height:64px;column-count:2;column-gap:16px;column-fill:auto}'
            .'#owner{background:red}#tail{height:400px}</style><div id="port"><div id="before"></div>'
            .'<div id="columns"><section id="owner"><p>a</p><p>a</p><p'
            .($break ? ' style="break-before:column"' : '')
            .'>a</p><p>a</p><p>a</p><p>a</p></section></div><div id="tail"></div></div>';

        return (new HtmlRenderer())->createSession($html, new RenderingContext(240, 320));
    }

    private function bounds(RenderingResult $result, \Dom\Element $element): array
    {
        return \array_map(static fn ($rect): array => [$rect->x, $rect->y, $rect->width, $rect->height], $result->getBounds($element));
    }
}
