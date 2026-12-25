<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Session;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class LiveRegionNotificationsTest extends TestCase
{
    public function testOriginalRoleDefaultsNotifyOnlyActualLiveOwners()
    {
        $session = (new HtmlRenderer())->createSession('<p role="status">a</p><p aria-live="assertive">b</p><p role="alert">c</p><p role="alert" aria-live="off">d</p><p role="log">e</p><p>f</p>', new RenderingContext(640, 480));
        $events = [];
        $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events): void { $events[] = $event; });
        $first = $session->render();
        $this->assertSame([], $events);
        $this->assertSame($first, $session->render());
        $elements = iterator_to_array($session->getDocument()->querySelectorAll('p'), false);
        foreach ($elements as $element) {
            $element->textContent = strtoupper($element->textContent);
        }
        $session->render();
        $this->assertCount(4, $events);
        $politeness = array_fill(0, 6, null);
        foreach ($events as $event) {
            $index = array_search($event->target, $elements, true);
            $politeness[$index] = $event->data['politeness'];
            $this->assertSame(strtolower($event->data['text']), $event->data['previousText']);
        }
        $this->assertSame(['polite', 'assertive', 'assertive', null, 'polite', null], $politeness);
        $session->render();
        $this->assertCount(4, $events);
    }

    public function testNearestExplicitOwnerAndOffBoundaryPreventDuplicateNotifications()
    {
        $session = (new HtmlRenderer())->createSession('<div role="status">outer <span aria-live="assertive">inner</span> <span aria-live="off">quiet</span></div>', new RenderingContext(640, 480));
        $events = [];
        $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events): void { $events[] = $event; });
        $session->render();
        $inner = $session->getDocument()->querySelector('[aria-live="assertive"]');
        $inner->textContent = 'changed';
        $session->render();
        $this->assertCount(1, $events);
        $this->assertSame($inner, $events[0]->target);
        $this->assertSame('inner', $events[0]->data['previousText']);
        $this->assertSame('changed', $events[0]->data['text']);
        $session->getDocument()->querySelector('[aria-live="off"]')->textContent = 'silent';
        $session->render();
        $this->assertCount(1, $events);
        $session->getDocument()->querySelector('div')->firstChild->textContent = 'updated ';
        $session->render();
        $this->assertCount(2, $events);
        $this->assertSame('outer', $events[1]->data['previousText']);
        $this->assertSame('updated', $events[1]->data['text']);
    }

    public function testLogicalTextExcludesCodeAndHiddenContentWhileVisibleDescendantsCanReturn()
    {
        $session = (new HtmlRenderer())->createSession(
            '<div role="status"><span id="text">shown </span><script>secret()</script><style>.none{display:none}'
            .'</style><template>template</template><span hidden>hidden</span><span inert>inert</span>'
            .'<span aria-hidden="true">aria</span>'
            .'<span style="visibility:hidden">quiet<span style="visibility:visible">loud</span></span></div>',
            new RenderingContext(640, 480),
        );
        $events = [];
        $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events): void { $events[] = $event; });
        $session->render();
        $session->getDocument()->getElementById('text')->textContent = 'updated ';
        $session->render();
        $this->assertCount(1, $events);
        $this->assertSame('shown loud', $events[0]->data['previousText']);
        $this->assertSame('updated loud', $events[0]->data['text']);
    }

    public function testFormattingAndCollapsedWhitespaceChangesDoNotNotify()
    {
        $session = (new HtmlRenderer())->createSession('<p role="status">Ready   now</p>', new RenderingContext(640, 480));
        $events = [];
        $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events): void { $events[] = $event; });
        $session->render();
        $p = $session->getDocument()->querySelector('p');
        $p->textContent = ' Ready now ';
        $session->render();
        $p->setAttribute('style', 'text-transform:uppercase;color:red');
        $session->render();
        $this->assertSame([], $events);
        $p->textContent = 'Saved';
        $session->render();
        $this->assertCount(1, $events);
        $this->assertSame('Ready now', $events[0]->data['previousText']);
        $this->assertSame('Saved', $events[0]->data['text']);
    }

    public function testWhitespaceFormattingDoesNotNotifyButUpdatesTheNextPayload()
    {
        $session = (new HtmlRenderer())->createSession("<p role=\"status\">a\nb</p>", new RenderingContext(640, 480));
        $events = [];
        $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events): void { $events[] = $event; });
        $session->render();
        $p = $session->getDocument()->querySelector('p');
        $p->setAttribute('style', 'white-space:pre');
        $session->render();
        $this->assertSame([], $events);
        $p->textContent = "c\nd";
        $session->render();
        $this->assertCount(1, $events);
        $this->assertSame("a\nb", $events[0]->data['previousText']);
        $this->assertSame("c\nd", $events[0]->data['text']);
    }

    public function testAuthorDisplayCanReenableAHiddenAttribute()
    {
        $session = (new HtmlRenderer())->createSession('<p role="status" hidden style="display:block">Ready</p>', new RenderingContext(640, 480));
        $events = [];
        $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events): void { $events[] = $event; });
        $session->render();
        $session->getDocument()->querySelector('p')->textContent = 'Saved';
        $session->render();
        $this->assertCount(1, $events);
        $this->assertSame('Ready', $events[0]->data['previousText']);
        $this->assertSame('Saved', $events[0]->data['text']);
    }

    public function testListenerFailureDoesNotReplayAndResetsTheDispatchGuard()
    {
        $session = (new HtmlRenderer())->createSession('<p role="status">Ready</p>', new RenderingContext(640, 480));
        $session->render();
        $unsubscribe = $session->on('liveregionchange', static function (): void { throw new \RuntimeException('listener'); });
        $p = $session->getDocument()->querySelector('p');
        $p->textContent = 'Saving';
        try {
            $session->render();
            $this->fail('The listener must run.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('listener', $exception->getMessage());
        }
        $unsubscribe();
        $events = [];
        $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events): void { $events[] = $event; });
        $session->render();
        $this->assertSame([], $events);
        $p->textContent = 'Saved';
        $session->render();
        $this->assertCount(1, $events);
        $this->assertSame('Saving', $events[0]->data['previousText']);
    }

    public function testReentrantRenderingKeepsLaterListenerMutationsPending()
    {
        $session = (new HtmlRenderer())->createSession('<p role="status">First</p>', new RenderingContext(640, 480));
        $session->render();
        $events = [];
        $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events, $session): void {
            $events[] = $event->data['text'];
            $session->render();
            if ('Second' === $event->data['text']) {
                $event->target->textContent = 'Third';
                $session->invalidate();
                $session->render();
            }
        });
        $session->getDocument()->querySelector('p')->textContent = 'Second';
        $session->render();
        $this->assertSame(['Second'], $events);
        $session->render();
        $this->assertSame(['Second', 'Third'], $events);
        $session->render();
        $this->assertSame(['Second', 'Third'], $events);
    }

    public function testEmptyOwnerAndTextBudgetsFailBeforeAnyNotification()
    {
        $document = \Dom\HTMLDocument::createFromString('<p role="status">Ready</p>', \LIBXML_NOERROR);
        $session = new RenderSession($document, new RenderingContext(640, 480), 65536, 4096);
        $events = [];
        $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events): void { $events[] = $event; });
        $session->render();
        $p = $document->querySelector('p');
        $p->textContent = 'Changed';
        $extra = $document->createElement('div');
        $extra->innerHTML = str_repeat('<p role="status"></p>', 128);
        $document->querySelector('body')->appendChild($extra);
        try {
            $session->render();
            $this->fail('Empty owner records must consume the text-resource budget.');
        } catch (\LengthException) {
            $this->assertSame([], $events);
        }
        $extra->remove();
        $session->render();
        $this->assertCount(1, $events);
        $this->assertSame('Ready', $events[0]->data['previousText']);
        $p->textContent = str_repeat('x', 4097);
        try {
            $session->render();
            $this->fail('Text must be checked before notifying.');
        } catch (\LengthException) {
            $this->assertCount(1, $events);
        }
    }

    public function testComposedSlotsCountAssignedTextOnceAndExcludeUnassignedLightContent()
    {
        $session = (new HtmlRenderer())->createSession('<div id="host"><template shadowrootmode="open"><div id="region" role="status">prefix <slot></slot><span id="inner" aria-live="assertive">nested</span></div></template><span id="assigned">light</span><span id="unassigned" slot="unused" role="alert">quiet</span></div>', new RenderingContext(640, 480));
        $events = [];
        $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events): void { $events[] = $event; });
        $session->render();
        $region = self::composed($session, 'region');
        $session->getDocument()->getElementById('assigned')->textContent = 'changed';
        $session->render();
        $this->assertCount(1, $events);
        $this->assertSame($region, $events[0]->target);
        $this->assertSame('prefix light', $events[0]->data['previousText']);
        $this->assertSame('prefix changed', $events[0]->data['text']);
        $session->getDocument()->getElementById('unassigned')->textContent = 'silent';
        $session->render();
        $this->assertCount(1, $events);
        $inner = self::composed($session, 'inner');
        $inner->textContent = 'updated';
        $session->render();
        $this->assertCount(2, $events);
        $this->assertSame($inner, $events[1]->target);
        $session->getDocument()->getElementById('host')->remove();
        $session->render();
        $region->textContent = 'revoked';
        $session->render();
        $this->assertCount(2, $events);
    }

    public function testQueuedOwnerThatBecomesUnassignedIsSkippedWithoutThrowing()
    {
        $session = (new HtmlRenderer())->createSession('<div id="host"><template shadowrootmode="open"><slot></slot></template><p id="first" role="status">a</p><p id="second" role="status">b</p></div>', new RenderingContext(640, 480));
        $session->render();
        $second = $session->getDocument()->getElementById('second');
        $events = [];
        $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events, $second): void {
            $events[] = $event->target->getAttribute('id');
            if ('first' === $event->target->getAttribute('id')) {
                $second->setAttribute('slot', 'unassigned');
            }
        });
        $session->getDocument()->getElementById('first')->textContent = 'A';
        $second->textContent = 'B';
        $session->render();
        $this->assertSame(['first'], $events);
    }

    public function testDetachedOwnerLeasesAreReleasedAfterTheNextRender()
    {
        $session = (new HtmlRenderer())->createSession('<p role="status">Ready</p>', new RenderingContext(640, 480));
        $session->render();
        $owner = $session->getDocument()->querySelector('p');
        $reference = \WeakReference::create($owner);
        $owner->remove();
        unset($owner);
        $session->render();
        gc_collect_cycles();
        $this->assertNull($reference->get());
    }

    public function testZeroSizeAndClippedContentStillHaveLogicalText()
    {
        $session = (new HtmlRenderer())->createSession('<p role="status" style="width:0;height:0;overflow:hidden">Ready</p>', new RenderingContext(640, 480));
        $events = [];
        $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events): void { $events[] = $event; });
        $session->render();
        $session->getDocument()->querySelector('p')->textContent = 'Saved';
        $session->render();
        $this->assertCount(1, $events);
        $this->assertSame('Ready', $events[0]->data['previousText']);
        $this->assertSame('Saved', $events[0]->data['text']);
    }

    public function testNewAndReenabledRegionsSeedWithoutAnnouncingOldText()
    {
        $session = (new HtmlRenderer())->createSession('<p aria-live="off">Ready</p>', new RenderingContext(640, 480));
        $events = [];
        $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events): void { $events[] = $event; });
        $session->render();
        $p = $session->getDocument()->querySelector('p');
        $p->setAttribute('aria-live', 'polite');
        $session->render();
        $this->assertSame([], $events);
        $p->textContent = 'Saved';
        $session->render();
        $this->assertCount(1, $events);
        $p->setAttribute('aria-live', 'off');
        $p->textContent = 'Silent';
        $session->render();
        $this->assertCount(1, $events);
        $p->setAttribute('aria-live', 'polite');
        $session->render();
        $this->assertCount(1, $events);
    }

    public function testRevokedShadowOwnerIsNotKeptByItsSnapshot()
    {
        $session = (new HtmlRenderer())->createSession('<div id="host"><template shadowrootmode="open"><p id="region" role="status">Ready</p></template></div>', new RenderingContext(640, 480));
        $session->render();
        $owner = self::composed($session, 'region');
        $reference = \WeakReference::create($owner);
        $session->getDocument()->getElementById('host')->remove();
        unset($owner);
        $session->render();
        gc_collect_cycles();
        $this->assertNull($reference->get());
    }

    public function testDetachedAndSemanticallyHiddenQueuedOwnersAreNotDelivered()
    {
        foreach (['remove', 'aria-hidden', 'inert', 'off'] as $mutation) {
            $session = (new HtmlRenderer())->createSession('<p id="first" role="status">a</p><p id="second" role="status">b</p>', new RenderingContext(640, 480));
            $session->render();
            $second = $session->getDocument()->getElementById('second');
            $events = [];
            $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events, $second, $mutation): void {
                $events[] = $event->target->getAttribute('id');
                if ('first' === $event->target->getAttribute('id')) {
                    match ($mutation) {
                        'remove' => $second->remove(),
                        'aria-hidden' => $second->setAttribute('aria-hidden', 'true'),
                        'inert' => $second->setAttribute('inert', ''),
                        'off' => $second->setAttribute('aria-live', 'off'),
                    };
                }
            });
            $session->getDocument()->getElementById('first')->textContent = 'A';
            $second->textContent = 'B';
            $session->render();
            $this->assertSame(['first'], $events, $mutation);
        }
    }

    public function testPublicDispatchStillRejectsAForeignTarget()
    {
        $session = (new HtmlRenderer())->createSession('<p>Ready</p>', new RenderingContext(640, 480));
        $foreign = \Dom\HTMLDocument::createFromString('<p>Foreign</p>', \LIBXML_NOERROR);
        $this->expectException(\InvalidArgumentException::class);
        $session->dispatch(new DocumentEvent('custom', $foreign->querySelector('p')));
    }

    public function testOpaqueContentDoesNotResolveAgainForNotifications()
    {
        $provider = new class implements \Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface {
            public array $queries = [];

            public function getIntrinsicSize(): \Symfony\Component\HtmlRenderer\Content\IntrinsicSize
            {
                $this->queries[] = 'intrinsic';

                return new \Symfony\Component\HtmlRenderer\Content\IntrinsicSize(20, 20, 16);
            }

            public function layout(float $width, float $availableHeight): \Symfony\Component\HtmlRenderer\Content\ContentLayout
            {
                $this->queries[] = [$width, $availableHeight];

                return new \Symfony\Component\HtmlRenderer\Content\ContentLayout(16, new \Symfony\Component\HtmlRenderer\Paint\DisplayList());
            }
        };
        $trace = [];
        $resolver = static function (\Dom\Element $element, array $style) use (&$trace, $provider): ?\Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface {
            $trace[] = [$element->localName, $style];

            return 'x-opaque' === $element->localName ? $provider : null;
        };
        $context = new RenderingContext(640, 480, null, null, null, null, [], null, [], null, $resolver);
        $html = '<div%s><span id="text">Ready </span><x-opaque><span>secret</span></x-opaque></div>';
        (new HtmlRenderer())->render(\sprintf($html, ''), $context);
        $ordinaryTrace = $trace;
        $ordinaryQueries = $provider->queries;
        $trace = $provider->queries = [];
        $session = (new HtmlRenderer())->createSession(\sprintf($html, ' role="status"'), $context);
        $events = [];
        $session->on('liveregionchange', static function (DocumentEvent $event) use (&$events): void { $events[] = $event; });
        $session->render();
        $this->assertSame($ordinaryTrace, $trace);
        $this->assertSame($ordinaryQueries, $provider->queries);
        $trace = $provider->queries = [];
        $session->render();
        $this->assertSame([], $trace);
        $this->assertSame([], $provider->queries);
        $session->getDocument()->querySelector('x-opaque span')->textContent = 'invisible';
        $session->render();
        $this->assertSame([], $events);
        $session->getDocument()->getElementById('text')->textContent = 'Saved';
        $session->render();
        $this->assertCount(1, $events);
        $this->assertSame('Ready', $events[0]->data['previousText']);
        $this->assertSame('Saved', $events[0]->data['text']);
    }

    public function testPreparedEmbeddingInspectionNeverRendersOrQueriesProviders()
    {
        $queries = 0;
        $resolver = static function (\Dom\Element $element, array $style) use (&$queries): ?\Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface {
            ++$queries;

            return null;
        };
        $context = new RenderingContext(640, 480, null, null, null, null, [], null, [], null, $resolver);
        $session = (new HtmlRenderer())->createSession('<iframe srcdoc="&lt;p role=status&gt;Initial&lt;/p&gt;"></iframe>', $context);
        $this->assertSame([], iterator_to_array($session->getEmbeddedSessions(), false));
        $this->assertSame(0, $queries);
        $session->render();
        $frame = $session->getDocument()->querySelector('iframe');
        $child = $session->getEmbeddedSession($frame);
        $events = [];
        $child->on('liveregionchange', static function (DocumentEvent $event) use (&$events): void { $events[] = $event; });
        $child->getDocument()->querySelector('p')->textContent = 'Changed';
        $child->invalidate();
        $session->invalidate();
        $before = $queries;
        $this->assertSame([[$frame, $child]], iterator_to_array($session->getEmbeddedSessions(), false));
        $this->assertSame($before, $queries);
        $this->assertSame([], $events);
        $frame->setAttribute('srcdoc', '<p>Replacement</p>');
        $this->assertSame([], iterator_to_array($session->getEmbeddedSessions(), false));
        $this->assertSame($before, $queries);
        $this->assertSame([], $events);
        $frame->setAttribute('srcdoc', '<p role=status>Initial</p>');
        $this->assertSame([[$frame, $child]], iterator_to_array($session->getEmbeddedSessions(), false));
        $frame->remove();
        $this->assertSame([], iterator_to_array($session->getEmbeddedSessions(), false));
        $this->assertSame($before, $queries);
        $this->assertSame([], $events);
    }

    public function testWidePreparedLayoutReservesPendingPointersBeforeGrowingTheLiveWalk()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p role="status">Ready</p>');
        $leaf = new \Symfony\Component\HtmlRenderer\Layout\Fragment(null, new \Symfony\Component\HtmlRenderer\Geometry\Rect(0, 0, 0, 0));
        $layout = new \Symfony\Component\HtmlRenderer\Layout\Fragment(null, new \Symfony\Component\HtmlRenderer\Geometry\Rect(0, 0, 0, 0), [], null, array_fill(0, 100000, $leaf));
        $result = new \Symfony\Component\HtmlRenderer\RenderingResult($document, new \SplObjectStorage(), $layout, new \Symfony\Component\HtmlRenderer\Paint\DisplayList());
        memory_reset_peak_usage();
        $before = memory_get_usage();
        try {
            \Symfony\Component\HtmlRenderer\Html\LiveRegions::update($document, $result, [], 32);
            $this->fail('The pending layout walk exceeded its resource budget.');
        } catch (\LengthException $exception) {
            $this->assertSame('Live-region notifications exceed the configured text-resource limit.', $exception->getMessage());
        }
        $this->assertLessThan(524288, memory_get_peak_usage() - $before, 'A tiny notification budget must not allocate a second wide layout stack.');
    }

    private static function composed(RenderSession $session, string $id): \Dom\Element
    {
        foreach ($session->getComposedElements() as [$element]) {
            if ($id === $element->getAttribute('id')) {
                return $element;
            }
        }
        throw new \LogicException('The composed element was not found.');
    }
}
