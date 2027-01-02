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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\Html\ScrollControls;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

class ScrollButtonTest extends TestCase
{
    public function testButtonsAreSiblingsAfterTheirBoxInTheOrderOfTheirLogicalDirections()
    {
        foreach (['ltr' => ['up' => 0.0, 'left' => 20.0, 'right' => 40.0, 'down' => 60.0], 'rtl' => ['up' => 120.0, 'right' => 100.0, 'left' => 80.0, 'down' => 60.0]] as $direction => $expected) {
            $session = new HtmlRenderer()->createSession('<style>body{margin:0;direction:'.$direction.'}#s{width:160px;height:64px;line-height:16px;overflow:auto}#s::scroll-button(*){content:"Go";width:20px;padding:0;border:0}</style><div id="s">one<br>two<br>three<br>four<br>five<br>six</div>', new RenderingContext(140, 240));
            $node = $session->getDocument()->getElementById('s');
            $result = $session->render();
            $this->assertSame(64.0, $result->getBounds($node)[0]->height);
            $this->assertSame(64.0, $result->getScrollGeometry($node)->port->height);
            foreach ($expected as $button => $x) {
                $bounds = $result->getBounds($node, 'scroll-button('.$button.')')[0];
                $this->assertSame([$x, 64.0], [$bounds->x, $bounds->y], $direction.' '.$button);
            }
        }
    }

    public function testButtonsLeaveTheSizeOfTheirBox()
    {
        foreach (['' => [96.0, 96.0], 'height:96px;border:2px solid;padding:4px' => [108.0, 104.0], 'display:inline-block;height:64px' => [64.0, 64.0]] as $style => [$outer, $port]) {
            [$result, $node] = $this->render($style, 'one<br>two<br>three<br>four<br>five<br>six');
            $this->assertSame($outer, $result->getBounds($node)[0]->height, $style);
            $this->assertSame($port, $result->getScrollGeometry($node)->port->height, $style);
        }
    }

    public function testTheContentKeepsAuthoredFlexGridAndPercentageContainingBlocks()
    {
        foreach (['display:flex;flex-direction:row;column-gap:8px', 'display:grid;grid-template-columns:1fr 1fr;column-gap:8px'] as $style) {
            [$result, $node] = $this->render('height:64px;'.$style, '<span id="first" style="width:50%;height:100%">A</span><span id="second">B</span>');
            $first = $result->getDocument()->getElementById('first');
            $second = $result->getDocument()->getElementById('second');
            $this->assertSame(64.0, $result->getScrollGeometry($node)->port->height, $style);
            $this->assertSame(64.0, $result->getBounds($first)[0]->height, $style);
            $this->assertGreaterThan($result->getBounds($first)[0]->x, $result->getBounds($second)[0]->x, $style);
            $this->assertSame(str_starts_with($style, 'display:flex') ? 'flex' : 'grid', $result->getComputedStyle($node)['display']);
        }
    }

    public function testDirectionalDisabledStateUsesTheActualPortWithoutDisablingTheOrigin()
    {
        $session = new HtmlRenderer()->createSession('<style>#s{width:160px;height:64px;line-height:16px;overflow:auto}#s::scroll-button(*){content:"Go"}#s::scroll-button(*):disabled{color:red}#s::scroll-button(*):enabled{color:green}</style><div id="s">one<br>two<br>three<br>four<br>five<br>six</div>', new RenderingContext(320, 240));
        $node = $session->getDocument()->getElementById('s');
        $result = $session->render();
        $colors = [];
        $walk = static function ($fragment) use (&$walk, &$colors): void {
            if (null !== $fragment->pseudoElement && str_starts_with($fragment->pseudoElement, 'scroll-button(')) {
                $colors[$fragment->pseudoElement] = $fragment->style['color'] ?? null;
            }
            foreach ($fragment->children as $child) {
                $walk($child);
            }
        };
        $walk($result->getLayout());
        $this->assertSame('red', $colors['scroll-button(up)']);
        $this->assertSame('green', $colors['scroll-button(down)']);
        $this->assertFalse($node->hasAttribute('disabled'));
        $this->assertStringNotContainsString('scroll-button-', $session->getDocument()->saveHtml());
    }

    public function testTheButtonsOfABoxThatDoesNotScrollAreDisabled()
    {
        // Like Chrome, a hidden box scrolls, a clipped one does not, and the viewport scrolls the root
        $session = new HtmlRenderer()->createSession('<style>body{margin:0;line-height:16px}.s{height:64px}#h{overflow:hidden}#c{overflow:clip}.s::scroll-button(down),html::scroll-button(down){content:"Go";color:green}.s::scroll-button(down):disabled,html::scroll-button(down):disabled{color:red}</style><div class="s" id="h">1<br>2<br>3<br>4<br>5<br>6</div><div class="s" id="c">1<br>2<br>3<br>4<br>5<br>6</div><div style="height:400px"></div>', new RenderingContext(320, 240));
        $result = $session->render();
        $colors = [];
        $walk = static function ($fragment) use (&$walk, &$colors): void {
            if ('scroll-button(down)' === $fragment->pseudoElement) {
                $colors[$fragment->node->getAttribute('id') ?: $fragment->node->localName] = $fragment->style['color'] ?? null;
            }
            foreach ($fragment->children as $child) {
                $walk($child);
            }
        };
        $walk($result->getLayout());
        $this->assertSame(['h' => 'green', 'c' => 'red', 'html' => 'green'], $colors);
        foreach (['h' => false, 'c' => true] as $id => $disabled) {
            $button = $result->getBounds($session->getDocument()->getElementById($id), 'scroll-button(down)')[0];
            $this->assertSame($disabled, $result->getScrollControlAt($button->x + 3, $button->y + 3)['disabled']);
        }
    }

    public function testAUserAgentStyleSheetCanGiveScrollButtons()
    {
        $session = new HtmlRenderer()->createSession('<div id="s">one</div>', new RenderingContext(320, 240, userAgentStylesheet: '#s::scroll-button(down){content:"Go"}'));

        $this->assertCount(2, $session->render()->getBounds($session->getDocument()->getElementById('s'), 'scroll-button(down)'));
    }

    public function testTheButtonsOfAnElementPastTheDepthLimitFollowItsContent()
    {
        $session = new HtmlRenderer()->createSession('<style>span::scroll-button(down){content:"v"}span::after{content:"A"}</style>'.str_repeat('<div>', 520).'<span id="s">text</span> next'.str_repeat('</div>', 520), new RenderingContext(400, 200));
        $result = $session->render();
        $span = $session->getDocument()->getElementById('s');

        $this->assertGreaterThan($result->getBounds($span, 'after')[0]->x, $result->getBounds($span, 'scroll-button(down)')[0]->x);
    }

    public function testABoxOfDisplayContentsKeepsItsNodeAndStyleBeforeItsButtons()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#c{display:contents;color:green}#c::scroll-button(down){content:"v"}</style><div id="d"><b id="c">x</b> y</div>');
        $resources = new ResourceCollection(new ResourceLoader());
        $resolver = new StyleResolver($resources);
        $styles = $resolver->resolve($document, 320, 240);
        $element = $document->getElementById('c');
        $box = new BoxBuilder($styles, $resolver, $resources, new \SplObjectStorage())->build($element, $styles[$document->getElementById('d')]);

        $this->assertSame($element, $box->node);
        $this->assertSame('contents', $box->display);
        $this->assertSame('green', $box->style['color'] ?? null);
        $this->assertSame([null, 'scroll-button(down)'], \array_map(static fn (Box $child): ?string => $child->pseudoElement, $box->children));
    }

    public function testABoxOfDisplayContentsShowsTheLineBreaksItsButtonsPreserve()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#c{display:contents}#c::scroll-button(down){content:"1\\A 2";white-space:pre;display:contents}</style><span id="s">a<b id="c">x</b>b</span>');
        $resources = new ResourceCollection(new ResourceLoader());
        $resolver = new StyleResolver($resources);
        $styles = $resolver->resolve($document, 320, 240);
        $box = new BoxBuilder($styles, $resolver, $resources, new \SplObjectStorage())->build($document->getElementById('c'), $styles[$document->getElementById('s')]);

        $this->assertSame('1', $box->style['-renderer-preserved-breaks'] ?? null);
    }

    public function testPointerButtonsScrollAPageAndDoNotActivateTheOwner()
    {
        $session = new HtmlRenderer()->createSession('<style>#s{display:block;width:160px;height:64px;line-height:16px;overflow:auto}#s::scroll-button(up){content:"Up"}#s::scroll-button(down){content:"Down"}</style><a id="s" href="#target">1<br>2<br>3<br>4<br>5<br>6<br>7<br>8<br>9<br>10<br>11<br>12</a><p id="target">Target</p>', new RenderingContext(320, 240));
        $node = $session->getDocument()->getElementById('s');
        $button = $session->render()->getBounds($node, 'scroll-button(down)')[0];
        [$x, $y] = [$button->x + $button->width / 2, $button->y + $button->height / 2];
        $hit = $session->render()->getScrollControlAt($x, $y);
        $this->assertSame($node, $hit['element']);
        $this->assertSame('down', $hit['action']);
        $this->assertFalse($hit['disabled']);
        $session->handlePointer(new \Symfony\Component\HtmlRenderer\Event\PointerEvent('up', $x, $y));
        $this->assertSame(0.0, $session->render()->getScrollGeometry($node)->offsetY);
        $session->handlePointer(new \Symfony\Component\HtmlRenderer\Event\PointerEvent('down', $x, $y));
        $session->handlePointer(new \Symfony\Component\HtmlRenderer\Event\PointerEvent('up', $x, $y));
        // Like Chrome, 87.5% of the port, rounded down
        $this->assertSame(56.0, $session->render()->getScrollGeometry($node)->offsetY);
        $this->assertNull($session->getFocusedElement());
        $session->handlePointerAt($x, $y, true);
        $this->assertSame(112.0, $session->render()->getScrollGeometry($node)->offsetY);
    }

    public function testAPageIsAllOfALargePortButFortyPixels()
    {
        $this->assertSame(56.0, ScrollControls::pageSize(64.5));
        $this->assertSame(360.0, ScrollControls::pageSize(400.0));
        $this->assertSame(1.0, ScrollControls::pageSize(0.0));
    }

    public function testCanceledAndRemovedControlOriginsNeverApplyTheDefaultScroll()
    {
        foreach ([false, true] as $remove) {
            $session = new HtmlRenderer()->createSession('<style>#s{width:160px;height:64px;line-height:16px;overflow:auto}#s::scroll-button(down){content:"Down"}</style><div id="s">one<br>two<br>three<br>four<br>five<br>six</div>', new RenderingContext(320, 240));
            $node = $session->getDocument()->getElementById('s');
            $session->on('click', static function ($event) use ($remove, $node): void {
                if ($remove) {
                    $node->remove();
                } else {
                    $event->preventDefault();
                }
            }, $node);
            $button = $session->render()->getBounds($node, 'scroll-button(down)')[0];
            $session->handlePointerAt($button->x + 1, $button->y + 1, true);
            $this->assertSame($remove, !$node->isConnected);
            $this->assertNull($session->getFocusedElement());
            if (!$remove) {
                $this->assertSame(0.0, $session->render()->getScrollGeometry($node)->offsetY);
            }
        }
    }

    public function testEveryElementWithABoxOrItsChildrenHasButtons()
    {
        foreach (['inline' => true, 'contents' => true, 'none' => false] as $display => $buttons) {
            [$result, $node] = $this->render('display:'.$display, 'Text');
            $this->assertSame($buttons, [] !== $result->getBounds($node, 'scroll-button(up)'), $display);
            $this->assertSame($buttons, [] !== $result->getBounds($node, 'scroll-button(down)'), $display);
        }
    }

    private function render(string $style, string $content): array
    {
        $session = new HtmlRenderer()->createSession('<style>#s{width:160px;line-height:16px;overflow:auto;'.$style.'}#s::scroll-button(up){content:"Up"}#s::scroll-button(down){content:"Down"}</style><div id="s">'.$content.'</div>', new RenderingContext(320, 240));

        return [$session->render(), $session->getDocument()->getElementById('s')];
    }
}
