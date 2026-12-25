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

final class CommandTest extends TestCase
{
    public function testCustomCommandsPreserveCaseAndTargetAndSource()
    {
        $session = (new HtmlRenderer())->createSession('<button id="n" commandfor="p" command="--Next"><span>Next</span></button><button id="bad" commandfor="p" command="next">Bad</button><p id="p">1</p>', new RenderingContext(80, 24));
        $events = [];
        $session->on('command', static function (DocumentEvent $event) use (&$events): void {
            $events[] = [$event->target->id, $event->data['command'], $event->data['source']->id];
        });
        $session->activate($session->getDocument()->querySelector('span'));
        $session->activate($session->getDocument()->getElementById('bad'));
        $this->assertSame([['p', '--Next', 'n']], $events);
    }

    public function testBuiltInCommandsCanBeCanceledAndRevalidateAfterListeners()
    {
        $session = (new HtmlRenderer())->createSession('<button id="o" commandfor="d" command="SHOW-MODAL">Open</button><dialog id="d"><button id="x" commandfor="d" command="close">Close</button></dialog>', new RenderingContext(80, 24));
        $dialog = $session->getDocument()->getElementById('d');
        $unsubscribe = $session->on('command', static fn (DocumentEvent $event) => $event->preventDefault());
        $session->activate($session->getDocument()->getElementById('o'));
        $this->assertFalse($dialog->hasAttribute('open'));
        $unsubscribe();
        $session->activate($session->getDocument()->getElementById('o'));
        $this->assertTrue($dialog->hasAttribute('open'));
        $session->activate($session->getDocument()->getElementById('x'));
        $this->assertFalse($dialog->hasAttribute('open'));
        $session->on('command', static fn (DocumentEvent $event) => $event->target->remove());
        $session->activate($session->getDocument()->getElementById('o'));
        $this->assertFalse($dialog->hasAttribute('open'));
    }

    public function testModalInvokerCanOpenASiblingDialog()
    {
        $session = (new HtmlRenderer())->createSession('<dialog id="first"><button commandfor="second" command="show-modal">Next</button></dialog><dialog id="second"><button>Done</button></dialog>', new RenderingContext(300, 200));
        $first = $session->getDocument()->getElementById('first');
        $second = $session->getDocument()->getElementById('second');
        $session->showModal($first);
        $invoker = $first->querySelector('button');
        $session->activate($invoker);
        $this->assertTrue($second->hasAttribute('open'));
        $this->assertTrue($second->contains($session->getFocusedElement()));
        $session->close($second);
        $this->assertSame($invoker, $session->getFocusedElement());
    }

    public function testMalformedPopoverInvokersAreInert()
    {
        $session = (new HtmlRenderer())->createSession('<form><button id="invalid" type="button" popovertarget="plain">Invalid</button><button id="missing" type="button" popovertarget="absent">Missing</button></form><div id="plain">Ordinary content</div>', new RenderingContext(300, 200));
        $this->assertNull($session->activate($session->getDocument()->getElementById('invalid')));
        $this->assertNull($session->activate($session->getDocument()->getElementById('missing')));
    }

    public function testFormActionsTakePrecedenceOverCommandAndPopoverTargets()
    {
        $session = new HtmlRenderer()->createSession('<form><input value="initial"><button type="submit" commandfor="dialog" command="show-modal" name="go" value="yes">Submit</button><button type="reset" popovertarget="menu">Reset</button></form><dialog id="dialog"></dialog><div id="menu" popover>Menu</div>', new RenderingContext(300, 200));
        $document = $session->getDocument();
        $this->assertSame(['go' => 'yes'], $session->activate($document->querySelector('[type=submit]'))?->values);
        $this->assertFalse($document->getElementById('dialog')->hasAttribute('open'));
        $input = $document->querySelector('input');
        $session->setValue($input, 'changed');
        $session->activate($document->querySelector('[type=reset]'));
        $this->assertSame('initial', $session->getValue($input));
        $this->assertSame([], $session->render()->getBounds($document->getElementById('menu')));
    }

    public function testAutoCommandButtonWithFormOwnerIsInert()
    {
        $session = new HtmlRenderer()->createSession('<form><button commandfor="dialog" command="show-modal">Open</button></form><dialog id="dialog"></dialog>', new RenderingContext(300, 200));
        $this->assertNull($session->activate($session->getDocument()->querySelector('button')));
        $this->assertFalse($session->getDocument()->getElementById('dialog')->hasAttribute('open'));
    }

    public function testPopoverCommandsAndUnknownTargetsDoNotSubmitForms()
    {
        $session = (new HtmlRenderer())->createSession('<form><button id="s" type="button" commandfor="p" command="show-popover">Show</button><button id="h" type="button" commandfor="p" command="hide-popover">Hide</button><button id="missing" type="button" commandfor="absent" command="close">Missing</button></form><div id="p" popover>Menu</div>', new RenderingContext(80, 24));
        $this->assertNull($session->activate($session->getDocument()->getElementById('s')));
        $this->assertNotEmpty($session->render()->getBounds($session->getDocument()->getElementById('p')));
        $session->activate($session->getDocument()->getElementById('h'));
        $this->assertSame([], $session->render()->getBounds($session->getDocument()->getElementById('p')));
        $this->assertNull($session->activate($session->getDocument()->getElementById('missing')));
    }
}
