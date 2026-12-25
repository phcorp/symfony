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
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class CollapsedInteractionTest extends TestCase
{
    public function testSequentialFocusSkipsCollapsedControlsAndCollapsedTableAncestors()
    {
        foreach (['<button id="hidden" style="visibility:collapse">H</button>', '<table><tr style="visibility:collapse"><td style="visibility:visible"><button id="hidden">H</button></td></tr></table>', '<table><tbody style="visibility:collapse"><tr style="visibility:visible"><td><button id="hidden">H</button></td></tr></tbody></table>'] as $body) {
            $session = new HtmlRenderer()->createSession('<!doctype html><button id="before">B</button>'.$body.'<button id="after">A</button>', new RenderingContext(400, 300));
            $session->focus($session->getDocument()->getElementById('before'));
            $this->assertTrue($session->focusNext());
            $this->assertSame('after', $session->getFocusedElement()?->id);
            $this->assertTrue($session->focusNext(true));
            $this->assertSame('before', $session->getFocusedElement()?->id);
        }
    }

    public function testVisibleDescendantOverridesOrdinaryHiddenAndCollapsedAncestors()
    {
        foreach (['hidden', 'collapse'] as $visibility) {
            $session = new HtmlRenderer()->createSession('<!doctype html><button id="before">B</button><div style="visibility:'.$visibility.'"><button id="visible" style="visibility:visible">V</button></div><button id="after">A</button>', new RenderingContext(400, 300));
            $session->focus($session->getDocument()->getElementById('before'));
            $this->assertTrue($session->focusNext());
            $this->assertSame('visible', $session->getFocusedElement()?->id);
        }
    }

    public function testKeyboardScrollCandidateSkipsCollapsedContainer()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><div id="hidden" style="visibility:collapse;height:40px;overflow:auto"><div style="height:400px">H</div></div><div id="visible" style="height:40px;overflow:auto"><div style="height:400px">V</div></div>', new RenderingContext(400, 300));
        $session->handleKey(new KeyboardEvent('PageDown'));
        $result = $session->render();
        $this->assertSame(0.0, $result->getScrollGeometry($session->getDocument()->getElementById('hidden'))->offsetY);
        $this->assertGreaterThan(0, $result->getScrollGeometry($session->getDocument()->getElementById('visible'))->offsetY);
    }
}
