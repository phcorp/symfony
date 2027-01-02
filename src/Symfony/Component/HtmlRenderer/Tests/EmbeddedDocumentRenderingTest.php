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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class EmbeddedDocumentRenderingTest extends TestCase
{
    public function testNestedDocumentsKeepTheirCascadeAndViewportAndStableIdentity()
    {
        $inner = '<style>p{color:green}@media(max-width:100px){p{color:blue}}</style><p id="inside">Inside</p>';
        $session = new HtmlRenderer()->createSession('<style>p{color:red}iframe{display:block;width:80px;height:60px;border:0}</style><p>Outside</p><iframe srcdoc="'.htmlspecialchars($inner).'"/>', new RenderingContext(300, 200));
        $frame = $session->getDocument()->querySelector('iframe');
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $child = $session->getEmbeddedSession($frame);
        $this->assertNotNull($child);
        $this->assertSame('blue', $child->render()->getComputedStyle($child->getDocument()->getElementById('inside'))['color']);
        $this->assertSame([], $result->getComputedStyle($child->getDocument()->getElementById('inside')));
        $this->assertSame(['Outside', 'Inside'], array_values(array_column(array_filter($result->getDisplayList()->getOperations(), static fn ($op) => 'text' === $op['type']), 'text')));
        $this->assertSame($child, $session->getEmbeddedSession($frame));
        $this->assertSame($result, $session->render());
        $this->assertSame($source, $session->getDocument()->saveHtml());
        $frame->setAttribute('style', 'width:160px');
        $this->assertSame($child, $session->getEmbeddedSession($frame));
        $this->assertSame(80.0, $child->getContext()->width);
        $session->render();
        $this->assertSame($child, $session->getEmbeddedSession($frame));
        $this->assertSame(160.0, $child->getContext()->width);
        $this->assertSame('green', $child->render()->getComputedStyle($child->getDocument()->getElementById('inside'))['color']);
        $frame->setAttribute('srcdoc', '<p>Changed</p>');
        $session->render();
        $this->assertNotSame($child, $session->getEmbeddedSession($frame));
    }

    public function testBlurDuringReplacementPreservesTheReentrantEmbeddedSession()
    {
        $session = new HtmlRenderer()->createSession('<iframe srcdoc="&lt;input value=&quot;Before&quot;&gt;"></iframe>', new RenderingContext(300, 200));
        $frame = $session->getDocument()->querySelector('iframe');
        $child = $session->getEmbeddedSession($frame);
        $child->focus($child->getDocument()->querySelector('input'));
        $replacement = null;
        $child->on('blur', static function () use ($session, $frame, &$replacement): void {
            $replacement = $session->getEmbeddedSession($frame);
        });
        $frame->setAttribute('srcdoc', '<input value="After">');
        $session->render();

        $this->assertNotNull($replacement);
        $this->assertSame($replacement, $session->getEmbeddedSession($frame));
        $this->assertSame('After', $replacement->getValue($replacement->getDocument()->querySelector('input')));
    }

    public function testDepthAndAggregateSourceBudgetApplyBeforeParsing()
    {
        $html = '<p>Deep</p>';
        for ($depth = 0; $depth < 5; ++$depth) {
            $html = '<p>Level</p><iframe srcdoc="'.htmlspecialchars($html).'"/>';
        }
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200));
        $texts = array_column(array_filter($session->render()->getDisplayList()->getOperations(), static fn ($op) => 'text' === $op['type']), 'text');
        $this->assertSame(['Level', 'Level', 'Level', 'Level'], $texts);
        $loader = new ResourceLoader(static fn () => '<p>'.str_repeat('a', 600).'</p>');
        $session = new HtmlRenderer(1000)->createSession('<iframe src="one"></iframe><iframe src="two"></iframe>', new RenderingContext(300, 200, null, $loader));
        $frames = $session->getDocument()->querySelectorAll('iframe');
        $session->render();
        $this->assertNotNull($session->getEmbeddedSession($frames->item(0)));
        $this->assertNull($session->getEmbeddedSession($frames->item(1)));
    }

    public function testFrameSourcesAndChildResourcesResolveAgainstTheDocumentBase()
    {
        $requested = [];
        $loader = new ResourceLoader(static function (string $url) use (&$requested): ?string {
            $requested[] = $url;

            return str_ends_with($url, '/frame.html') ? '<!DOCTYPE html><link rel=stylesheet href="frame.css"><p>child</p>' : null;
        });
        $html = '<!DOCTYPE html><base href="https://example.com/app/"><iframe src="frame.html" width=300 height=150></iframe><iframe srcdoc="<link rel=stylesheet href=srcdoc.css>" width=300 height=150></iframe>';
        (new HtmlRenderer())->render($html, new RenderingContext(800, 600, null, $loader));
        sort($requested);
        $this->assertSame(['https://example.com/app/frame.css', 'https://example.com/app/frame.html', 'https://example.com/app/srcdoc.css'], array_values(array_unique($requested)));
    }

    public function testParentHitTestingDoesNotReturnForeignNodes()
    {
        $session = new HtmlRenderer()->createSession('<iframe style="display:block;width:80px;height:60px;border:0" srcdoc="&lt;button&gt;Inside&lt;/button&gt;"></iframe>', new RenderingContext(300, 200));
        $frame = $session->getDocument()->querySelector('iframe');
        $result = $session->render();
        $this->assertSame($frame, $result->getElementAt(10, 10));
        $operations = $result->getDisplayList()->getOperations();
        $this->assertContains('push-transform', array_column($operations, 'type'));
        $this->assertContains('push-clip', array_column($operations, 'type'));
        $frame->remove();
        $session->render();
        $this->assertNull($session->getEmbeddedSession($frame));
    }

    public function testResourcesAreSharedAndChildInvalidationRepaintsParent()
    {
        $reads = [];
        $loader = new ResourceLoader(static function (string $source) use (&$reads): string {
            $reads[] = $source;

            return 'input{color:green}';
        });
        $inner = '<link rel="stylesheet" href="shared.css"><input value="Before">';
        $session = new HtmlRenderer()->createSession('<link rel="stylesheet" href="shared.css"><iframe style="width:120px;height:80px" srcdoc="'.htmlspecialchars($inner).'"></iframe>', new RenderingContext(300, 200, null, $loader));
        $frame = $session->getDocument()->querySelector('iframe');
        $before = $session->render();
        $child = $session->getEmbeddedSession($frame);
        $this->assertSame(['shared.css'], $reads);
        $child->setValue($child->getDocument()->querySelector('input'), 'After');
        $after = $session->render();
        $this->assertNotSame($before, $after);
        $this->assertContains('After', array_column($after->getDisplayList()->getOperations(), 'text'));
        $this->assertSame($after, $session->render());
        $frame->removeAttribute('srcdoc');
        $session->render();
        $this->assertNull($session->getEmbeddedSession($frame));
    }

    public function testEmptySrcdocAndAdoptionReleaseThePreviousSession()
    {
        $session = new HtmlRenderer()->createSession('<iframe srcdoc="&lt;p&gt;First&lt;/p&gt;"></iframe>', new RenderingContext(300, 200));
        $frame = $session->getDocument()->querySelector('iframe');
        $first = $session->getEmbeddedSession($frame);
        $frame->setAttribute('srcdoc', '');
        $empty = $session->getEmbeddedSession($frame);
        $this->assertNotSame($first, $empty);
        $this->assertSame([], $empty->render()->getDisplayList()->getOperations());
        $other = \Dom\HTMLDocument::createFromString('<!doctype html><body>Other</body>');
        $other->body->appendChild($other->adoptNode($frame));
        $session->render();
        $this->assertNull($session->getEmbeddedSession($frame));
    }

    public function testEmbeddedTopLayerRemainsInsideViewportAndOuterTransform()
    {
        $session = new HtmlRenderer()->createSession('<iframe style="position:absolute;left:30px;top:40px;width:80px;height:60px;border:0;transform:translate(5px, 6px);opacity:.5" srcdoc="&lt;div popover&gt;Popup&lt;/div&gt;"></iframe>', new RenderingContext(300, 200));
        $frame = $session->getDocument()->querySelector('iframe');
        $child = $session->getEmbeddedSession($frame);
        $child->showPopover($child->getDocument()->querySelector('[popover]'));
        $operations = $session->render()->getDisplayList()->getOperations();
        $text = array_search('Popup', array_column($operations, 'text'), true);
        $this->assertNotFalse($text);
        $types = array_column($operations, 'type');
        $this->assertCount(2, array_filter($types, static fn ($type) => 'push-transform' === $type));
        $this->assertContains('push-opacity', $types);
        $clips = array_values(array_filter($operations, static fn ($op) => 'push-clip' === $op['type']));
        $this->assertSame(['type' => 'push-clip', 'x' => 30.0, 'y' => 40.0, 'width' => 80.0, 'height' => 60.0, 'clip-x' => true, 'clip-y' => true], $clips[0]);
        $this->assertSame(['pop-transform', 'pop-clip', 'pop-opacity', 'pop-transform'], \array_slice($types, -4));
    }

    public function testDocumentCountAndLaterParentGrowthCannotExceedSharedBudget()
    {
        $session = new HtmlRenderer()->createSession(str_repeat('<iframe srcdoc=""></iframe>', 65), new RenderingContext(300, 200));
        $session->render();
        $frames = $session->getDocument()->querySelectorAll('iframe');
        $this->assertNotNull($session->getEmbeddedSession($frames->item(63)));
        $this->assertNull($session->getEmbeddedSession($frames->item(64)));
        $frames->item(0)->remove();
        $session->render();
        $this->assertNotNull($session->getEmbeddedSession($frames->item(63)));

        $loader = new ResourceLoader(static fn () => '<p>'.str_repeat('a', 600).'</p>');
        $session = new HtmlRenderer(1000)->createSession('<iframe src="one"></iframe>', new RenderingContext(300, 200, null, $loader));
        $frame = $session->getDocument()->querySelector('iframe');
        $this->assertNotNull($session->getEmbeddedSession($frame));
        $session->getDocument()->body->appendChild($session->getDocument()->createTextNode(str_repeat('b', 500)));
        $session->render();
        $this->assertNull($session->getEmbeddedSession($frame));
    }

    public function testExplicitParentRenderDetectsNativeChildDocumentMutations()
    {
        $session = new HtmlRenderer()->createSession('<iframe srcdoc="&lt;p&gt;Before&lt;/p&gt;"></iframe>', new RenderingContext(300, 200));
        $frame = $session->getDocument()->querySelector('iframe');
        $before = $session->render();
        $child = $session->getEmbeddedSession($frame);
        $child->getDocument()->querySelector('p')->textContent = 'After';
        $after = $session->render();
        $this->assertNotSame($before, $after);
        $this->assertContains('After', array_column($after->getDisplayList()->getOperations(), 'text'));
        $this->assertSame($after, $session->render());
    }

    public function testNestedNativeMutationsInvalidateOnlyTheContainingFrames()
    {
        $inner = '<iframe srcdoc="&lt;p&gt;Before&lt;/p&gt;"></iframe>';
        $session = new HtmlRenderer()->createSession('<iframe srcdoc="'.htmlspecialchars($inner).'"></iframe>', new RenderingContext(300, 200));
        $frame = $session->getDocument()->querySelector('iframe');
        $child = $session->getEmbeddedSession($frame);
        $grandchild = $child->getEmbeddedSession($child->getDocument()->querySelector('iframe'));
        $before = $session->render();
        $grandchild->getDocument()->querySelector('p')->textContent = 'After';
        $this->assertNotSame($before, $session->render());
        $this->assertContains('After', array_column($session->render()->getDisplayList()->getOperations(), 'text'));
        $this->assertSame($child, $session->getEmbeddedSession($frame));
    }

    public function testChildMutationCannotAmplifyTheAggregateDocumentBudget()
    {
        $session = new HtmlRenderer(1000)->createSession('<iframe srcdoc="&lt;p&gt;One&lt;/p&gt;"></iframe><iframe srcdoc="&lt;p&gt;Two&lt;/p&gt;"></iframe>', new RenderingContext(300, 200));
        $frames = $session->getDocument()->querySelectorAll('iframe');
        $first = $session->getEmbeddedSession($frames->item(0));
        $second = $session->getEmbeddedSession($frames->item(1));
        $first->getDocument()->querySelector('p')->textContent = str_repeat('a', 450);
        $second->getDocument()->querySelector('p')->textContent = str_repeat('b', 450);
        $this->expectException(\LengthException::class);
        $session->render();
    }

    public function testEmbeddedRootHasAnIndependentScrollableViewport()
    {
        $inner = '<p>One</p><p>Two</p><p id="last">Last</p>';
        $session = new HtmlRenderer()->createSession('<iframe style="width:100px;height:40px;border:0" srcdoc="'.htmlspecialchars($inner).'"></iframe>', new RenderingContext(300, 200));
        $child = $session->getEmbeddedSession($session->getDocument()->querySelector('iframe'));
        $root = $child->getDocument()->documentElement;
        $geometry = $child->render()->getScrollGeometry($root);
        $this->assertNotNull($geometry);
        $this->assertSame(40.0, $geometry->port->height);
        $this->assertGreaterThan(0, $geometry->maxY);
        $child->scrollIntoView($child->getDocument()->getElementById('last'));
        $this->assertGreaterThan(0, $child->render()->getScrollGeometry($root)->offsetY);
        $outer = $session->render()->getScrollGeometry($session->getDocument()->documentElement);
        $this->assertSame([0.0, 0.0, 0.0], [$outer->maxY, $outer->offsetX, $outer->offsetY]);
    }

    public function testSourceReplacementDiscardsOldChildBeforeCheckingItsMutations()
    {
        $session = new HtmlRenderer(1000)->createSession('<iframe srcdoc="&lt;p&gt;Old&lt;/p&gt;"></iframe>', new RenderingContext(300, 200));
        $frame = $session->getDocument()->querySelector('iframe');
        $child = $session->getEmbeddedSession($frame);
        $child->getDocument()->querySelector('p')->textContent = str_repeat('x', 2000);
        $frame->setAttribute('srcdoc', '<p>New</p>');
        $session->render();
        $this->assertNotSame($child, $session->getEmbeddedSession($frame));
        $this->assertContains('New', array_column($session->render()->getDisplayList()->getOperations(), 'text'));
    }

    public function testDiscardedFrameSvgResourcesDoNotRetainItsDocument()
    {
        $source = '<svg width="10" height="10"><rect width="10" height="10"/></svg>';
        $session = new HtmlRenderer()->createSession('<iframe srcdoc="'.htmlspecialchars($source).'"></iframe>', new RenderingContext(300, 200));
        $frame = $session->getDocument()->querySelector('iframe');
        $child = $session->getEmbeddedSession($frame);
        $document = \WeakReference::create($child->getDocument()->querySelector('svg'));
        unset($child);
        $frame->setAttribute('srcdoc', '<p>Replacement</p>');
        $session->render();
        gc_collect_cycles();
        $this->assertNull($document->get());
    }

    public function testRetainedOrphanSessionsCannotExhaustTheirFormerParentsSvgSlots()
    {
        $source = '<svg width="10" height="10"><rect width="10" height="10"/></svg>';
        $session = new HtmlRenderer()->createSession('<iframe srcdoc="'.htmlspecialchars($source).'"></iframe>', new RenderingContext(300, 200));
        $frame = $session->getDocument()->querySelector('iframe');
        for ($version = 0; $version < 260; ++$version) {
            $orphan = $session->getEmbeddedSession($frame);
            $frame->setAttribute('srcdoc', $source.'<!--'.$version.'-->');
            $current = $session->render();
            $orphan->render();
        }
        $this->assertContains('svg', array_column($current->getDisplayList()->getOperations(), 'type'));
        $this->assertSame($current, $session->render());
        $this->assertContains('svg', array_column($orphan->render()->getDisplayList()->getOperations(), 'type'));
    }

    public function testCachedSessionInspectionDoesNotPreflightEveryChildFrame()
    {
        $session = new HtmlRenderer()->createSession('<iframe srcdoc="&lt;p&gt;Before&lt;/p&gt;"></iframe>', new RenderingContext(300, 200));
        $frame = $session->getDocument()->querySelector('iframe');
        $child = $session->getEmbeddedSession($frame);
        $before = $session->render();
        $invalidations = 0;
        $session->onInvalidation(static function () use (&$invalidations): void { ++$invalidations; });
        $child->getDocument()->querySelector('p')->textContent = 'After';
        $this->assertSame($child, $session->getEmbeddedSession($frame));
        $this->assertSame(0, $invalidations);
        $this->assertNotSame($before, $session->render());
        $this->assertSame(1, $invalidations);
    }

    public function testRemovedAndAdoptedSessionInspectionPrunesItsNativeResources()
    {
        foreach ([false, true] as $adopt) {
            $session = new HtmlRenderer()->createSession('<iframe srcdoc="&lt;svg width=10 height=10&gt;&lt;rect width=10 height=10/&gt;&lt;/svg&gt;"></iframe>', new RenderingContext(300, 200));
            $frame = $session->getDocument()->querySelector('iframe');
            $child = $session->getEmbeddedSession($frame);
            $svg = \WeakReference::create($child->getDocument()->querySelector('svg'));
            unset($child);
            if ($adopt) {
                $other = \Dom\HTMLDocument::createFromString('<!doctype html><body>Other</body>');
                $other->body->appendChild($other->adoptNode($frame));
            } else {
                $frame->remove();
            }
            $this->assertNull($session->getEmbeddedSession($frame));
            gc_collect_cycles();
            $this->assertNull($svg->get());
        }
    }
}
