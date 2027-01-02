<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class SourceControlActivationTest extends TestCase
{
    public function testOwnedUnslottedCheckboxAndSubmitterActivateWithoutMovingFocus()
    {
        $session = new HtmlRenderer()->createSession('<form id="f"></form><x-host><template shadowrootmode="open"><slot name="shown"></slot></template><input id="c" type="checkbox" name="c" value="yes" form="f"><button id="b" name="action" value="save" form="f">Submit</button><input id="shown" slot="shown"></x-host>', new RenderingContext(320, 100));
        $document = $session->getDocument();
        $checkbox = $document->getElementById('c');
        $button = $document->getElementById('b');
        $shown = $document->getElementById('shown');
        $session->render();
        $session->focus($shown);
        $events = [];
        foreach (['click', 'input', 'change'] as $type) {
            $session->on($type, static function ($event) use (&$events): void {
                $events[] = $event->type;
            }, $checkbox);
        }
        $this->assertFalse($session->containsElement($checkbox));
        $this->assertSame([], $session->render()->getBounds($checkbox));
        $session->activate($checkbox);
        $this->assertTrue($session->isChecked($checkbox));
        $this->assertSame(['click', 'input', 'change'], $events);
        $this->assertSame($shown, $session->getFocusedElement());
        $submission = $session->activate($button);
        $this->assertNotNull($submission);
        $this->assertSame(['c' => 'yes', 'action' => 'save'], $submission->values);
        $this->assertSame($button, $submission->submitter);
        $this->assertSame($shown, $session->getFocusedElement());
        $this->assertFalse($checkbox->hasAttribute('checked'));
    }

    public function testOwnedShadowControlsUseSourceMembershipRatherThanNativeConnection()
    {
        $session = new HtmlRenderer()->createSession('<x-host><template shadowrootmode="open"><input id="inside" type="checkbox"></template></x-host>', new RenderingContext(160, 64));
        $session->render();
        $input = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('inside' === $element->id) {
                $input = $element;
            }
        }
        $this->assertNotNull($input);
        $this->assertFalse($input->isConnected);
        $this->assertTrue($session->containsElement($input));
        $session->activate($input);
        $this->assertTrue($session->isChecked($input));
        $this->assertSame($input, $session->getFocusedElement());
    }

    public function testPointerCoordinatesDoNotActivateUncomposedControls()
    {
        $session = new HtmlRenderer()->createSession('<x-host><template shadowrootmode="open"><slot name="shown"></slot></template><input id="c" type="checkbox"></x-host>', new RenderingContext(160, 64));
        $checkbox = $session->getDocument()->getElementById('c');
        $session->render();
        $events = [];
        $session->on('click', static function () use (&$events): void {
            $events[] = 'click';
        }, $checkbox);
        $session->activate($checkbox, 1, 1);
        $session->handlePointer(new PointerEvent('down', 1, 1));
        $session->handlePointer(new PointerEvent('up', 1, 1));
        $this->assertFalse($session->isChecked($checkbox));
        $this->assertSame([], $events);
    }

    public function testForeignDetachedAndUnregisteredFragmentsDoNotActivate()
    {
        $session = new HtmlRenderer()->createSession('<p>Page</p>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $foreign = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><input type="checkbox">')->querySelector('input');
        $detached = $document->createElement('input');
        $detached->setAttribute('type', 'checkbox');
        $fragment = $document->createDocumentFragment();
        $fragment->append($unregistered = $detached->cloneNode());
        $events = [];
        $session->on('click', static function () use (&$events): void {
            $events[] = 'click';
        });
        foreach ([$foreign, $detached, $unregistered] as $input) {
            $this->assertNull($session->activate($input));
            $this->assertFalse($input->hasAttribute('checked'));
        }
        $this->assertSame([], $events);
    }

    #[DataProvider('provideBlockedSources')]
    public function testSourceFallbackKeepsDisabledInertAndModalGuards(string $blocked)
    {
        $session = new HtmlRenderer()->createSession('<x-host'.('inert' === $blocked ? ' inert' : '').'><template shadowrootmode="open"><slot name="shown"></slot></template><input id="c" type="checkbox"'.('disabled' === $blocked ? ' disabled' : '').'></x-host><dialog><button>Close</button></dialog>', new RenderingContext(320, 100));
        $document = $session->getDocument();
        $checkbox = $document->getElementById('c');
        $session->render();
        if ('modal' === $blocked) {
            $session->showModal($document->querySelector('dialog'));
        }
        $events = [];
        $session->on('click', static function () use (&$events): void {
            $events[] = 'click';
        }, $checkbox);
        $this->assertNull($session->activate($checkbox));
        $this->assertFalse($session->isChecked($checkbox));
        $this->assertSame([], $events);
    }

    public function testNestedOwnedShadowSourceInheritsOuterHostInertAdmission()
    {
        $session = new HtmlRenderer()->createSession('<x-outer inert><template shadowrootmode="open"><x-inner id="inner"><template shadowrootmode="open"><slot name="shown"></slot></template><input id="c" type="checkbox"></x-inner></template></x-outer>', new RenderingContext(320, 100));
        $session->render();
        $inner = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('inner' === $element->id) {
                $inner = $element;
            }
        }
        $this->assertNotNull($inner);
        $checkbox = $inner->querySelector('input');
        $this->assertNotNull($checkbox);
        $this->assertFalse($checkbox->isConnected);
        $this->assertFalse($session->containsElement($checkbox));
        $events = [];
        $session->on('click', static function () use (&$events): void {
            $events[] = 'click';
        }, $checkbox);
        $this->assertNull($session->activate($checkbox));
        $this->assertFalse($session->isChecked($checkbox));
        $this->assertSame([], $events);
    }

    public static function provideBlockedSources(): iterable
    {
        yield 'disabled' => ['disabled'];
        yield 'inert' => ['inert'];
        yield 'modal' => ['modal'];
    }
}
