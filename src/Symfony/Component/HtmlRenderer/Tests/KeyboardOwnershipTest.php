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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\FormSubmission;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class KeyboardOwnershipTest extends TestCase
{
    #[DataProvider('unhandledKeys')]
    public function testTheHostCanDistinguishAnUnhandledKey(KeyboardEvent $key)
    {
        $session = (new HtmlRenderer())->createSession('<div style="height:48px;overflow:auto">short</div>', new RenderingContext(160, 160));
        $this->assertFalse($session->handleKey($key));
        $this->assertNull($session->getFocusedElement());
    }

    public static function unhandledKeys(): iterable
    {
        yield 'no scrollable room' => [new KeyboardEvent('PageDown')];
        yield 'top boundary' => [new KeyboardEvent('PageUp')];
        yield 'horizontal boundary' => [new KeyboardEvent('ArrowRight')];
        yield 'unknown unfocused key' => [new KeyboardEvent('x', 'x')];
        yield 'control modifier' => [new KeyboardEvent('PageDown', null, false, true)];
        yield 'shift modifier' => [new KeyboardEvent('PageDown', null, true)];
        yield 'alt modifier' => [new KeyboardEvent('PageDown', null, false, false, true)];
        yield 'meta modifier' => [new KeyboardEvent('PageDown', null, false, false, false, true)];
    }

    public function testOwnedScrollAndContainmentReturnNullWithoutRequiringMovement()
    {
        $session = (new HtmlRenderer())->createSession('<div id="box" style="height:48px;overflow:auto;overscroll-behavior:contain"><div style="height:160px">long</div></div>', new RenderingContext(160, 160));
        $box = $session->getDocument()->getElementById('box');
        $this->assertNull($session->handleKey(new KeyboardEvent('PageDown')));
        $this->assertSame([0.0, 32.0], $session->getScroll($box));
        $session->scroll($box, 0, 112);
        $this->assertNull($session->handleKey(new KeyboardEvent('PageDown')));
        $this->assertSame([0.0, 112.0], $session->getScroll($box));
    }

    public function testDefaultPreventionAndSubmissionsKeepTheirExistingResults()
    {
        $session = (new HtmlRenderer())->createSession('<form><input id="value" name="value" value="x"><button id="go">Go</button></form>', new RenderingContext(160, 160));
        $session->focus($session->getDocument()->getElementById('go'));
        $off = $session->on('keydown', static fn ($event) => $event->preventDefault());
        $this->assertNull($session->handleKey(new KeyboardEvent('Enter')));
        $off();
        $submission = $session->handleKey(new KeyboardEvent('Enter'));
        $this->assertInstanceOf(FormSubmission::class, $submission);
        $this->assertSame(['value' => 'x'], $submission->values);
        $this->assertSame($session->getDocument()->getElementById('go'), $submission->submitter);
    }

    public function testEscapeOwnsAnActualUnfocusedDismissal()
    {
        $session = (new HtmlRenderer())->createSession('<div id="popup" popover>Popup</div>', new RenderingContext(160, 160));
        $this->assertFalse($session->handleKey(new KeyboardEvent('Escape')));
        $session->showPopover($session->getDocument()->getElementById('popup'));
        $this->assertNull($session->getFocusedElement());
        $this->assertNull($session->handleKey(new KeyboardEvent('Escape')));
        $this->assertFalse($session->handleKey(new KeyboardEvent('Escape')));
    }

    public function testTheFocusedDocumentKeepsItsExistingUnknownKeyOwnership()
    {
        $session = (new HtmlRenderer())->createSession('<button id="go">Go</button>', new RenderingContext(160, 160));
        $session->focus($session->getDocument()->getElementById('go'));
        $this->assertNull($session->handleKey(new KeyboardEvent('x', 'x')));
        $this->assertFalse($session->handleTab(false, false));
    }
}
