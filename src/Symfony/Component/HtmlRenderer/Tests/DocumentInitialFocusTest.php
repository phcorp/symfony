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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DocumentInitialFocusTest extends TestCase
{
    public function testFirstAutofocusWinsAfterTheFirstComputedFrame()
    {
        $s = (new HtmlRenderer())->createSession('<input id="a" aria-label="a"><input id="b" aria-label="b" autofocus><input id="c" aria-label="c" autofocus>', new RenderingContext(320, 160));
        $s->render();
        $this->assertSame($s->getDocument()->querySelector('#b'), $s->getFocusedElement());
    }

    public function testAccessKeyFocusIsCaseInsensitiveAndDoesNotInsertItsKey()
    {
        $s = (new HtmlRenderer())->createSession('<input id="a" aria-label="a"><input id="b" aria-label="b" accesskey="S">', new RenderingContext(320, 160));
        $this->assertNull($s->handleKey(new KeyboardEvent('s', 's', false, false, true)));
        $this->assertSame($s->getDocument()->querySelector('#b'), $s->getFocusedElement());
        $this->assertSame('', $s->getValue($s->getDocument()->querySelector('#b')));
        $s->handleKey(new KeyboardEvent('x', 'x', false, false, true));
        $this->assertSame('b', $s->getFocusedElement()->id);
        $this->assertSame('', $s->getValue($s->getFocusedElement()));
    }

    #[DataProvider('provideAutofocusCandidates')]
    public function testAutofocusUsesSourceOrderAndActualEligibility(string $html, string $id)
    {
        $s = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160));
        $s->render();
        $this->assertSame($s->getDocument()->querySelector('#'.$id), $s->getFocusedElement());
    }

    public static function provideAutofocusCandidates(): iterable
    {
        yield 'disabled' => ['<input id="a" disabled autofocus><input id="b" autofocus>', 'b'];
        yield 'display none' => ['<input id="a" style="display:none" autofocus><input id="b" autofocus>', 'b'];
        yield 'inert' => ['<div inert><input id="a" autofocus></div><input id="b" autofocus>', 'b'];
        yield 'negative tabindex' => ['<div id="b" tabindex="-1" autofocus>Focus</div>', 'b'];
        yield 'unfocusable' => ['<div id="a" autofocus>Text</div><input id="b" autofocus>', 'b'];
        yield 'source order over sequential tabindex' => ['<input id="a" autofocus tabindex="8"><input id="b" autofocus tabindex="1">', 'a'];
    }

    public function testAutofocusPreservesAnExistingTargetAndDoesNotRestart()
    {
        $s = (new HtmlRenderer())->createSession('<input id="a"><input id="b" autofocus>', new RenderingContext(320, 160));
        $a = $s->getDocument()->querySelector('#a');
        $s->focus($a);
        $s->render();
        $this->assertSame($a, $s->getFocusedElement());
        $s->focus(null);
        $s->setContext($s->getContext()->withViewport(640, 320));
        $s->render();
        $this->assertNull($s->getFocusedElement());
        $a->setAttribute('autofocus', '');
        $s->invalidate();
        $s->render();
        $this->assertNull($s->getFocusedElement());
    }

    public function testFocusCallbacksCanRenderAndRetargetWithoutRepeatingAutofocus()
    {
        $s = (new HtmlRenderer())->createSession('<style>input:focus{color:red}</style><input id="a" autofocus><input id="b">', new RenderingContext(320, 160));
        $a = $s->getDocument()->querySelector('#a');
        $b = $s->getDocument()->querySelector('#b');
        $events = [];
        $s->on('focus', static function (DocumentEvent $e) use ($s, $a, $b, &$events): void {
            $events[] = $e->target;
            $s->render();
            if ($e->target === $a) {
                $s->focus($b);
                $a->remove();
                $s->invalidate();
            }
        });
        $result = $s->render();
        $this->assertSame([$a, $b], $events);
        $this->assertSame($b, $s->getFocusedElement());
        $this->assertSame('red', $result->getComputedStyle($b)['color']);
        $this->assertSame($result, $s->render());
    }

    public function testShadowAutofocusAndAccessKeyRetainTheSourceOwner()
    {
        $s = (new HtmlRenderer())->createSession('<div><template shadowrootmode="open"><input id="b" autofocus accesskey="s"></template></div>', new RenderingContext(320, 160));
        $s->render();
        $source = null;
        foreach ($s->getComposedElements() as [$element]) {
            if ('b' === $element->id) {
                $source = $element;
            }
        }
        $this->assertNotNull($source);
        $this->assertSame($source, $s->getFocusedElement());
        $this->assertSame($s->getDocument(), $source->ownerDocument);
        $s->focus(null);
        $this->assertTrue($s->focusAccessKey('S'));
        $this->assertSame($source, $s->getFocusedElement());
        $this->assertTrue($source->hasAttribute('autofocus'));
    }

    #[DataProvider('provideAccessKeys')]
    public function testAccessKeyMatchingRejectsInvalidTokensAndSkipsUnavailableTargets(string $html, string $key, ?string $id)
    {
        $s = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160));
        $this->assertSame(null !== $id, $s->focusAccessKey($key));
        $this->assertSame(null === $id ? null : $s->getDocument()->querySelector('#'.$id), $s->getFocusedElement());
    }

    public static function provideAccessKeys(): iterable
    {
        yield 'first duplicate' => ['<input id="a" accesskey="s"><input id="b" accesskey="s">', 'S', 'a'];
        yield 'multiple tokens' => ['<input id="a" accesskey="s x">', 'x', 'a'];
        yield 'invalid token' => ['<input id="a" accesskey="ss">', 's', null];
        yield 'invalid caller key' => ['<input id="a" accesskey="s">', 'ss', null];
        yield 'whitespace caller key' => ['<input id="a" accesskey=" ">', ' ', null];
        yield 'disabled' => ['<input id="a" disabled accesskey="s"><input id="b" accesskey="s">', 's', 'b'];
        yield 'inert' => ['<div inert><input id="a" accesskey="s"></div><input id="b" accesskey="s">', 's', 'b'];
        yield 'display none' => ['<input id="a" style="display:none" accesskey="s"><input id="b" accesskey="s">', 's', 'b'];
        yield 'negative tabindex' => ['<input id="a" tabindex="-1" accesskey="s">', 's', 'a'];
    }

    public function testAccessKeysStayInTheActiveEmbeddedDocument()
    {
        $s = (new HtmlRenderer())->createSession('<input id="parent" accesskey="s"><iframe srcdoc="&lt;input id=&quot;child&quot; accesskey=&quot;s&quot;&gt;"></iframe>', new RenderingContext(640, 320));
        $s->render();
        $frame = $s->getDocument()->querySelector('iframe');
        $child = $s->getEmbeddedSession($frame);
        $s->focus($frame);
        $s->handleKey(new KeyboardEvent('s', 's', false, false, true));
        $this->assertSame($frame, $s->getFocusedElement());
        $this->assertSame($child->getDocument()->querySelector('#child'), $child->getFocusedElement());
        $this->assertSame($child, $s->getFocusedSession());
    }

    public function testAKeydownHandlerCanPreventTheAccessKeyDefault()
    {
        $s = (new HtmlRenderer())->createSession('<input id="a"><input id="b" accesskey="s">', new RenderingContext(320, 160));
        $a = $s->getDocument()->querySelector('#a');
        $s->focus($a);
        $events = [];
        $s->on('keydown', static function (DocumentEvent $event) use (&$events): void {
            $events[] = $event->target;
            $event->preventDefault();
        });
        $s->handleKey(new KeyboardEvent('s', 's', false, false, true));
        $this->assertSame([$a], $events);
        $this->assertSame($a, $s->getFocusedElement());
    }

    #[DataProvider('provideOriginalSelectCycles')]
    public function testTheFocusCycleGoesThroughSelects(string $select, array $order)
    {
        $s = (new HtmlRenderer())->createSession('<form><input id="a" aria-label="a">'.$select.'<input id="c" aria-label="c"></form>', new RenderingContext(640, 160));
        foreach ($order as $id) {
            $this->assertTrue($s->focusNext());
            $this->assertSame($s->getDocument()->querySelector('#'.$id), $s->getFocusedElement());
        }
        foreach ([...\array_slice(array_reverse($order), 1), $order[\count($order) - 1]] as $id) {
            $this->assertTrue($s->focusNext(true));
            $this->assertSame($s->getDocument()->querySelector('#'.$id), $s->getFocusedElement());
        }
    }

    public static function provideOriginalSelectCycles(): iterable
    {
        $options = '<option>x</option><option>y</option>';
        yield 'dropdown' => ['<select id="b" name="b">'.$options.'</select>', ['a', 'b', 'c']];
        yield 'multiple' => ['<select id="b" name="b" multiple>'.$options.'</select>', ['a', 'b', 'c']];
        yield 'list box' => ['<select id="b" name="b" size="4">'.$options.'</select>', ['a', 'b', 'c']];
        yield 'disabled' => ['<select id="b" name="b" disabled>'.$options.'</select>', ['a', 'c']];
        yield 'in a disabled fieldset' => ['<fieldset disabled><select id="b" name="b">'.$options.'</select></fieldset>', ['a', 'c']];
    }

    public function testOriginalPositiveTabIndexOrderAndProgrammaticNegativeIndex()
    {
        $html = <<<'HTML'
            <input id="a" aria-label="a">
            <input id="b" aria-label="b" tabindex="2">
            <input id="c" aria-label="c" tabindex="-1">
            <input id="d" aria-label="d" tabindex="1">
            <input id="e" aria-label="e" disabled>
            <input id="f" aria-label="f" tabindex="0">
            HTML;
        $s = (new HtmlRenderer())->createSession($html, new RenderingContext(640, 160));
        $this->assertNull($s->getFocusedElement());
        $this->assertTrue($s->focusNext());
        $this->assertSame('d', $s->getFocusedElement()->id);
        $order = [];
        for ($i = 0; $i < 5; ++$i) {
            $s->focusNext();
            $order[] = $s->getFocusedElement()->id;
        }
        $this->assertSame(['b', 'a', 'f', 'd', 'b'], $order);
        $s->focus($s->getDocument()->querySelector('#c'));
        $this->assertSame('c', $s->getFocusedElement()->id);
    }

    #[DataProvider('provideNestedInitialFocus')]
    public function testInitialAutofocusInEmbeddedDocumentsIsCoherentWithItsParent(string $html, ?string $rootId, ?string $childId)
    {
        $s = (new HtmlRenderer())->createSession($html, new RenderingContext(640, 320));
        $result = $s->render();
        $this->assertSame($rootId, $s->getFocusedElement()?->id);
        $frame = $s->getDocument()->querySelector('iframe');
        $child = $s->getEmbeddedSession($frame);
        $this->assertSame($childId, $child?->getFocusedElement()?->id);
        $carets = array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'caret' === $op['type']);
        $this->assertCount(null === $rootId ? 0 : 1, $carets);
    }

    public static function provideNestedInitialFocus(): iterable
    {
        yield 'frame only' => ['<iframe id="frame" srcdoc="&lt;input id=child autofocus&gt;"></iframe>', 'frame', 'child'];
        yield 'parent first' => ['<input id="parent" autofocus><iframe id="frame" srcdoc="&lt;input id=child autofocus&gt;"></iframe>', 'parent', null];
        yield 'parent after' => ['<iframe id="frame" srcdoc="&lt;input id=child autofocus&gt;"></iframe><input id="parent" autofocus>', 'parent', null];
        yield 'hidden parent' => ['<input id="parent" style="display:none" autofocus><iframe id="frame" srcdoc="&lt;input id=child autofocus&gt;"></iframe>', 'frame', 'child'];
        yield 'hidden frame' => ['<iframe id="frame" style="display:none" srcdoc="&lt;input id=child autofocus&gt;"></iframe>', null, null];
        yield 'existing inert policy' => ['<div inert><iframe id="frame" srcdoc="&lt;input id=child autofocus&gt;"></iframe></div>', null, null];
    }

    public function testOnlyTheFirstEligibleEmbeddedDocumentAppliesAutofocus()
    {
        $s = (new HtmlRenderer())->createSession('<iframe id="one" srcdoc="&lt;input id=first autofocus&gt;"></iframe><iframe id="two" srcdoc="&lt;input id=second autofocus&gt;"></iframe>', new RenderingContext(640, 320));
        $s->render();
        $one = $s->getDocument()->querySelector('#one');
        $two = $s->getDocument()->querySelector('#two');
        $this->assertSame($one, $s->getFocusedElement());
        $this->assertSame('first', $s->getEmbeddedSession($one)->getFocusedElement()?->id);
        $this->assertNull($s->getEmbeddedSession($two)->getFocusedElement());
    }

    public function testFrameFocusCallbacksCanRemoveTheFrameAndRetargetTheParent()
    {
        $s = (new HtmlRenderer())->createSession('<iframe id="frame" srcdoc="&lt;input id=child autofocus&gt;"></iframe><input id="other">', new RenderingContext(640, 320));
        $frame = $s->getDocument()->querySelector('#frame');
        $other = $s->getDocument()->querySelector('#other');
        $events = [];
        $s->on('focus', static function (DocumentEvent $event) use ($s, $frame, $other, &$events): void {
            $events[] = $event->target;
            if ($event->target === $frame) {
                $frame->remove();
                $s->focus($other);
                $s->render();
            }
        });
        $result = $s->render();
        $this->assertSame([$frame, $other], $events);
        $this->assertSame($other, $s->getFocusedElement());
        $this->assertNull($s->getEmbeddedSession($frame));
        $this->assertSame($result, $s->render());
    }

    public function testReentrantInvalidationCanHideAFrameBeforePromotion()
    {
        $s = (new HtmlRenderer())->createSession('<iframe id="frame" srcdoc="&lt;input id=child autofocus&gt;"></iframe>', new RenderingContext(640, 320));
        $frame = $s->getDocument()->querySelector('iframe');
        $hidden = false;
        $s->onInvalidation(static function () use ($frame, &$hidden): void {
            if (!$hidden) {
                $hidden = true;
                $frame->setAttribute('style', 'display:none');
            }
        });
        $result = $s->render();
        $this->assertTrue($hidden);
        $this->assertNull($s->getFocusedElement());
        $this->assertSame([], $result->getBounds($frame));
    }

    public function testAPriorParentTargetPreventsEmbeddedAutofocus()
    {
        $s = (new HtmlRenderer())->createSession('<input id="prior"><iframe srcdoc="&lt;input id=child autofocus&gt;"></iframe>', new RenderingContext(640, 320));
        $prior = $s->getDocument()->querySelector('#prior');
        $s->focus($prior);
        $s->render();
        $this->assertSame($prior, $s->getFocusedElement());
        $this->assertNull($s->getEmbeddedSession($s->getDocument()->querySelector('iframe'))->getFocusedElement());
    }

    public function testAccessKeyIsAFocusCommandWithoutActivatingAButton()
    {
        $s = (new HtmlRenderer())->createSession('<form><button id="save" accesskey="s">Save</button></form>', new RenderingContext(320, 160));
        $submitted = 0;
        $s->on('submit', static function () use (&$submitted): void {++$submitted; });
        $this->assertTrue($s->focusAccessKey('s'));
        $this->assertSame('save', $s->getFocusedElement()->id);
        $this->assertSame(0, $submitted);
    }

    public function testAutofocusPreservesTheNativeSourceDocument()
    {
        $s = (new HtmlRenderer())->createSession('<input id="a" autofocus>', new RenderingContext(320, 160));
        $before = $s->getDocument()->saveHtml();
        $owner = $s->getDocument()->querySelector('#a');
        $s->render();
        $this->assertSame($owner, $s->getFocusedElement());
        $this->assertSame($before, $s->getDocument()->saveHtml());
    }

    public function testTheFirstDuplicateAccessKeyWinsOverTheCurrentTarget()
    {
        $s = (new HtmlRenderer())->createSession('<input id="a" aria-label="a" accesskey="s"><input id="b" aria-label="b" accesskey="s">', new RenderingContext(320, 160));
        $s->focus($s->getDocument()->querySelector('#b'));
        $this->assertTrue($s->focusAccessKey('s'));
        $this->assertSame('a', $s->getFocusedElement()->id);
    }
}
