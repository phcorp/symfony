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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class PopoverAnchorTest extends TestCase
{
    public function testCommandSourceIsTheAnchorBeforeTheOpeningToggleListener()
    {
        $session = self::session('<button id="b" commandfor="m" command="show-popover">Open</button><div popover id="m">Menu</div>');
        $document = $session->getDocument();
        $source = $document->getElementById('b');
        $popover = $document->getElementById('m');
        $positions = [];
        $session->on('toggle', static function (DocumentEvent $event) use ($session, $source, $popover, &$positions): void {
            $result = $session->render();
            $positions[] = [$result->getBounds($source)[0]->x, $result->getBounds($popover)[0]->x];
        }, $popover);
        $session->activate($source);
        $this->assertSame([[48.0, 48.0]], $positions);
    }

    public function testAnExplicitNamedAnchorWinsOverTheImplicitInvoker()
    {
        $session = self::session('<i id="other" style="anchor-name:--other;display:block;margin-left:10ch">Other</i><button id="b" popovertarget="m">Open</button><div popover id="m" style="position-anchor:--other">Menu</div>');
        $document = $session->getDocument();
        $session->activate($document->getElementById('b'));
        $result = $session->render();
        $this->assertSame(128.0, $result->getBounds($document->getElementById('m'))[0]->x);
        $this->assertSame($result->getBounds($document->getElementById('other'))[0]->x, $result->getBounds($document->getElementById('m'))[0]->x);
    }

    public function testProgrammaticReopeningDoesNotKeepThePreviousInvoker()
    {
        $session = self::session('<button id="b" popovertarget="m">Open</button><div popover id="m">Menu</div>');
        $document = $session->getDocument();
        $popover = $document->getElementById('m');
        $session->activate($document->getElementById('b'));
        $this->assertSame(48.0, $session->render()->getBounds($popover)[0]->x);
        $session->hidePopover($popover);
        $session->showPopover($popover);
        $this->assertSame(0.0, $session->render()->getBounds($popover)[0]->x);
    }

    public function testAnInvokerRemovedByBeforeToggleDoesNotBecomeAnAnchor()
    {
        $session = self::session('<button id="b" popovertarget="m">Open</button><div popover id="m">Menu</div>');
        $document = $session->getDocument();
        $source = $document->getElementById('b');
        $popover = $document->getElementById('m');
        $session->on('beforetoggle', static function () use ($source): void { $source->remove(); }, $popover);
        $session->activate($source);
        $this->assertSame(0.0, $session->render()->getBounds($popover)[0]->x);
    }

    public function testDisconnectedInvokerIsReleasedWhileThePopoverRemainsOpen()
    {
        $session = self::session('<button id="b" popovertarget="m">Open</button><div popover id="m">Menu</div>');
        $document = $session->getDocument();
        $source = $document->getElementById('b');
        $popover = $document->getElementById('m');
        $session->activate($source);
        $this->assertSame(48.0, $session->render()->getBounds($popover)[0]->x);
        $reference = \WeakReference::create($source);
        $source->remove();
        unset($source);
        $this->assertSame(0.0, $session->render()->getBounds($popover)[0]->x);
        gc_collect_cycles();
        $this->assertNull($reference->get());
    }

    public function testAnInvokerInAShadowTreeCannotOpenOrAnchorTheOuterPopover()
    {
        $session = self::session('<div><template shadowrootmode="open"><button id="inside" popovertarget="m">Open</button></template></div><div popover id="m">Outer menu</div>');
        $inside = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('inside' === $element->getAttribute('id')) {
                $inside = $element;
                break;
            }
        }
        $this->assertInstanceOf(\Dom\Element::class, $inside);
        $session->activate($inside);
        $this->assertSame([], $session->render()->getBounds($session->getDocument()->getElementById('m')));
    }

    private static function session(string $body): RenderSession
    {
        return new HtmlRenderer()->createSession('<!doctype html><style>body {margin:0;padding-left:6ch} [popover] {position-area:bottom span-right;margin:0}</style>'.$body, new RenderingContext(480, 256));
    }
}
