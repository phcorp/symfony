<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Animation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class LayoutDrivenTimelineTest extends TestCase
{
    public function testGeometryConvergenceKeepsTimeFocusAndUserAgentStyles()
    {
        $session = new HtmlRenderer()->createSession(
            '<!doctype html><style>@keyframes detect{from,to{--show:block}}@keyframes fade{from{opacity:0}'
            .'to{opacity:1}}#port{height:32px;overflow:auto;--show:none;animation:detect linear;'
            .'animation-timeline:scroll(self)}#port::scroll-button(down){content:"v"}'
            .'p{display:var(--show);animation:fade 1s linear both}p:focus{font-weight:700}'
            .'p::before{content:"Prefix";color:currentColor}</style><div id="port"><div style="height:64px"></div>'
            .'<p tabindex="0">Target</p></div>',
            new RenderingContext(400, 300),
        );
        $paragraph = $session->getDocument()->querySelector('p');
        $source = $session->getDocument()->saveHtml();
        $session->setUserAgentStyle($paragraph, ['color' => '#123456']);
        $session->focus($paragraph);
        foreach ([[0.0, '0'], [.5, '0.5']] as [$elapsed, $opacity]) {
            $session->advance($elapsed);
            $first = $session->render();
            $this->assertSame('block', $first->getComputedStyle($paragraph)['display']);
            $this->assertSame($opacity, $first->getComputedStyle($paragraph)['opacity']);
            $session->invalidate();
            $second = $session->render();
            $this->assertSame($first->getComputedStyle($paragraph), $second->getComputedStyle($paragraph));
            $this->assertSame('700', $second->getComputedStyle($paragraph)['font-weight']);
            $prefix = array_values(array_filter($second->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'Prefix' === $operation['text']));
            $this->assertCount(1, $prefix);
            $this->assertSame('#123456', $prefix[0]['color']);
            $this->assertTrue($session->isAnimating());
            $this->assertSame($source, $session->getDocument()->saveHtml());
        }
    }
}
