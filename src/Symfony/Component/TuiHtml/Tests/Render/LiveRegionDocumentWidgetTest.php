<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Event\LiveRegionChangedEvent;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class LiveRegionDocumentWidgetTest extends TestCase
{
    public function testMountedNotificationsRetainPayloadAndNativeSourceIdentity()
    {
        $tui = new Tui(null, $terminal = new VirtualTerminal(20, 6));
        $view = (new HtmlBuilder())->build('<p role="alert">Ready</p>');
        $events = [];
        $tui->addListener(static function (LiveRegionChangedEvent $event) use (&$events): void { $events[] = $event; });
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            self::assertSame([], $events);
            $owner = $view->querySelector('p');
            $owner->textContent = 'Saving';
            $view->getSession()->invalidate();
            $tui->processRender();
            self::assertCount(1, $events);
            self::assertSame('Ready', $events[0]->getPreviousText());
            self::assertSame('Saving', $events[0]->getText());
            self::assertSame('assertive', $events[0]->getPoliteness());
            self::assertTrue($events[0]->isAssertive());
            self::assertSame($owner, $events[0]->getElement());
            self::assertSame($view->getRoot(), $events[0]->getTarget());
            $view->getSession()->invalidate();
            $tui->processRender();
            self::assertCount(1, $events);
            $view->unmount();
            $owner->textContent = 'Detached';
            $view->getSession()->render();
            self::assertCount(1, $events);
            $view->mount($tui);
            $tui->processRender();
            self::assertCount(1, $events);
        } finally {
            $tui->stop();
        }
    }

    public function testListenerMutationSchedulesANewNativeFrameWithoutLosingTheChange()
    {
        $tui = new Tui(null, $terminal = new VirtualTerminal(20, 6));
        $view = (new HtmlBuilder())->build('<p role="status">First</p>');
        $texts = [];
        $tui->addListener(static function (LiveRegionChangedEvent $event) use (&$texts, $view): void {
            $texts[] = $event->getText();
            if ('Second' === $event->getText()) {
                $event->getElement()->textContent = 'Third';
                $view->getSession()->invalidate();
            }
        });
        $view->mount($tui);
        $tui->start();
        try {
            $screen = new ScreenBuffer(20, 6);
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            $view->querySelector('p')->textContent = 'Second';
            $view->getSession()->invalidate();
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            self::assertSame(['Second', 'Third'], $texts);
            self::assertStringContainsString('Third', $screen->getScreen());
            $tui->processRender();
            self::assertSame(['Second', 'Third'], $texts);
        } finally {
            $tui->stop();
        }
    }

    public function testTerminalNotificationTextCannotIntroduceTerminalControls()
    {
        $tui = new Tui(null, new VirtualTerminal(20, 6));
        $view = (new HtmlBuilder())->build('<p role="status">Ready</p>');
        $texts = [];
        $tui->addListener(static function (LiveRegionChangedEvent $event) use (&$texts): void { $texts[] = $event->getText(); });
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $view->querySelector('p')->textContent = "Saving\x1b]0;unsafe\x07";
            $view->getSession()->invalidate();
            $tui->processRender();
            self::assertCount(1, $texts);
            self::assertStringNotContainsString("\x1b", $texts[0]);
            self::assertStringNotContainsString("\x07", $texts[0]);
        } finally {
            $tui->stop();
        }
    }

    public function testEmbeddedDocumentNotificationsReachTheMountedTerminalListener()
    {
        $tui = new Tui(null, new VirtualTerminal(30, 8));
        $view = (new HtmlBuilder())->build('<iframe srcdoc="&lt;p role=&quot;status&quot;&gt;Ready&lt;/p&gt;"></iframe>');
        $events = [];
        $tui->addListener(static function (LiveRegionChangedEvent $event) use (&$events): void { $events[] = $event; });
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $frame = $view->querySelector('iframe');
            $child = $view->getSession()->getEmbeddedSession($frame);
            self::assertNotNull($child);
            $owner = $child->getDocument()->querySelector('p');
            $owner->textContent = 'Saved';
            $child->invalidate();
            $view->getSession()->invalidate();
            $tui->processRender();
            self::assertCount(1, $events);
            self::assertSame($owner, $events[0]->getElement());
            self::assertSame('Ready', $events[0]->getPreviousText());
            self::assertSame('Saved', $events[0]->getText());
            $frame->remove();
            $view->getSession()->invalidate();
            $tui->processRender();
            $owner->textContent = 'Detached';
            $child->invalidate();
            $child->render();
            self::assertCount(1, $events);
        } finally {
            $tui->stop();
        }
    }

    public function testNestedFramesAndReplacementPruneTheirTerminalSubscriptions()
    {
        $tui = new Tui(null, new VirtualTerminal(30, 10));
        $view = (new HtmlBuilder())->build('<iframe></iframe>');
        $frame = $view->querySelector('iframe');
        $frame->setAttribute('srcdoc', '<iframe srcdoc="&lt;p role=&quot;status&quot;&gt;Ready&lt;/p&gt;"></iframe>');
        $events = [];
        $tui->addListener(static function (LiveRegionChangedEvent $event) use (&$events): void { $events[] = $event; });
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $child = $view->getSession()->getEmbeddedSession($frame);
            $nestedFrame = $child->getDocument()->querySelector('iframe');
            $nested = $child->getEmbeddedSession($nestedFrame);
            $owner = $nested->getDocument()->querySelector('p');
            $owner->textContent = 'Saved';
            $nested->invalidate();
            $tui->processRender();
            self::assertCount(1, $events);
            self::assertSame($owner, $events[0]->getElement());
            $frame->setAttribute('srcdoc', '<p role="status">Replacement</p>');
            $view->getSession()->invalidate();
            $tui->processRender();
            self::assertCount(1, $events);
            $owner->textContent = 'Ignored';
            $nested->invalidate();
            $nested->render();
            self::assertCount(1, $events);
            $replacement = $view->getSession()->getEmbeddedSession($frame);
            self::assertNotSame($child, $replacement);
            $replacement->getDocument()->querySelector('p')->textContent = 'New';
            $replacement->invalidate();
            $tui->processRender();
            self::assertCount(2, $events);
            self::assertSame('New', $events[1]->getText());
            $view->unmount();
            $replacement->getDocument()->querySelector('p')->textContent = 'Detached';
            $replacement->invalidate();
            $replacement->render();
            self::assertCount(2, $events);
            $view->mount($tui);
            $tui->processRender();
            self::assertCount(2, $events);
            $replacement->getDocument()->querySelector('p')->textContent = 'Reattached';
            $replacement->invalidate();
            $tui->processRender();
            self::assertCount(3, $events);
        } finally {
            $tui->stop();
        }
    }

    public function testReentrantFrameReplacementDoesNotForwardTheRevokedChildBatch()
    {
        $tui = new Tui(null, new VirtualTerminal(30, 10));
        $view = (new HtmlBuilder())->build('<iframe></iframe>');
        $frame = $view->querySelector('iframe');
        $frame->setAttribute('srcdoc', '<p id="first" role="status">a</p><p id="second" role="status">b</p>');
        $texts = [];
        $tui->addListener(static function (LiveRegionChangedEvent $event) use (&$texts, $view, $frame): void {
            $texts[] = $event->getText();
            if ('A' === $event->getText()) {
                $frame->setAttribute('srcdoc', '<p>Replacement</p>');
                $view->getSession()->invalidate();
                $view->getSession()->render();
            }
        });
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $child = $view->getSession()->getEmbeddedSession($frame);
            $child->getDocument()->getElementById('first')->textContent = 'A';
            $child->getDocument()->getElementById('second')->textContent = 'B';
            $child->invalidate();
            $tui->processRender();
            self::assertSame(['A'], $texts);
            $tui->processRender();
            self::assertSame(['A'], $texts);
        } finally {
            $tui->stop();
        }
    }

    public function testReentrantInsertedFrameSubscribesBeforeItsNextChildRender()
    {
        $tui = new Tui(null, new VirtualTerminal(30, 10));
        $view = (new HtmlBuilder())->build('<iframe style="width:80px;height:16px" srcdoc="static"></iframe><p role="status">Initial</p>');
        $late = null;
        $texts = [];
        $tui->addListener(static function (LiveRegionChangedEvent $event) use (&$texts, &$late, $view): void {
            $texts[] = $event->getText();
            if ('A' === $event->getText()) {
                $late = $view->getDocument()->createElement('iframe');
                $late->setAttribute('style', 'width:80px;height:64px');
                $late->setAttribute('srcdoc', '<p role="status">Late</p>');
                $view->getDocument()->querySelector('body')->appendChild($late);
                $view->getSession()->invalidate();
            }
        });
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $view->querySelector('body > p')->textContent = 'A';
            $view->getSession()->invalidate();
            $view->getRoot()->render(new \Symfony\Component\Tui\Render\RenderContext(30, 10));
            self::assertNotNull($late);
            $child = $view->getSession()->getEmbeddedSession($late);
            self::assertNotNull($child);
            $child->getDocument()->querySelector('p')->textContent = 'Saved';
            $child->invalidate();
            $view->getRoot()->render(new \Symfony\Component\Tui\Render\RenderContext(30, 10));
            self::assertSame(['A', 'Saved'], $texts);
        } finally {
            $tui->stop();
        }
    }
}
