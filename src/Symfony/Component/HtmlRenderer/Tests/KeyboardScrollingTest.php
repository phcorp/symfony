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
use Symfony\Component\HtmlRenderer\Event\WheelEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class KeyboardScrollingTest extends TestCase
{
    public function testPageAndArrowKeysScrollTheNearestPortAndCanBeCancelled()
    {
        $session = new HtmlRenderer()->createSession('<div id="box" style="width:72px;height:64px;overflow:auto"><button id="go">Go</button><div style="width:200px;height:300px">Tail</div></div>', new RenderingContext(300, 200));
        $box = $session->getDocument()->getElementById('box');
        $session->handleKey(new KeyboardEvent('PageDown'));
        $this->assertSame([0.0, 48.0], $session->getScroll($box));
        $session->handleKey(new KeyboardEvent('PageUp'));
        $this->assertSame([0.0, 0.0], $session->getScroll($box));
        $session->focus($session->getDocument()->getElementById('go'));
        $session->handleKey(new KeyboardEvent('ArrowRight'));
        $this->assertSame([18.0, 0.0], $session->getScroll($box));
        $session->on('keydown', static fn ($event) => $event->preventDefault());
        $session->handleKey(new KeyboardEvent('PageDown'));
        $this->assertSame([18.0, 0.0], $session->getScroll($box));
    }

    public function testTextareaPagesItsCaretAndSelectionWithoutScrollingItsAncestor()
    {
        $session = new HtmlRenderer()->createSession('<style>html{line-height:16px}</style><div id="outer" style="height:64px;overflow:auto"><textarea id="edit" style="font:inherit;height:32px;border:0;padding:0">00'."\n".'11'."\n".'22'."\n".'33'."\n".'44'."\n".'55</textarea><div style="height:300px">Tail</div></div>', new RenderingContext(300, 200));
        $edit = $session->getDocument()->getElementById('edit');
        $outer = $session->getDocument()->getElementById('outer');
        $session->focus($edit);
        $session->setTextSelection($edit, 0, 0);
        $text = $session->getValue($edit);
        $session->handleKey(new KeyboardEvent('PageDown'));
        $this->assertSame([6, 6], $session->getTextSelection($edit));
        $this->assertSame([0.0, 0.0], $session->getScroll($outer));
        $this->assertGreaterThan(0, $session->getScroll($edit)[1]);
        $carets = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn ($operation) => 'caret' === $operation['type']));
        $geometry = $session->render()->getScrollGeometry($edit);
        $this->assertGreaterThanOrEqual($geometry->port->y, $carets[array_key_last($carets)]['y']);
        $this->assertLessThanOrEqual($geometry->port->y + $geometry->port->height, $carets[array_key_last($carets)]['y'] + $carets[array_key_last($carets)]['height']);
        $session->handleKey(new KeyboardEvent('PageDown', null, true));
        $this->assertSame([6, 12], $session->getTextSelection($edit));
        $edit->setAttribute('readonly', '');
        $session->handleKey(new KeyboardEvent('PageUp'));
        $this->assertSame([6, 6], $session->getTextSelection($edit));
        $this->assertSame($text, $session->getValue($edit));
        $this->assertSame([0.0, 0.0], $session->getScroll($outer));
    }

    public function testATextareaWhoseOverflowIsVisibleScrollsLikeChrome()
    {
        // Chrome computes the visible overflow of a textarea as auto, also when an author or all: unset gives it
        $session = new HtmlRenderer()->createSession('<style>html{line-height:16px}body{margin:0}textarea{font:inherit;height:32px;border:0;padding:0}</style><textarea id="a" style="overflow:visible">00'."\n".'11'."\n".'22'."\n".'33</textarea><br><textarea id="b" style="all:unset;display:inline-block;height:32px">00'."\n".'11'."\n".'22'."\n".'33</textarea>', new RenderingContext(300, 200));
        foreach (['a' => 10, 'b' => 42] as $id => $y) {
            $edit = $session->getDocument()->getElementById($id);
            $this->assertSame(['auto', 'auto'], [$session->render()->getComputedStyle($edit)['overflow-x'] ?? null, $session->render()->getComputedStyle($edit)['overflow-y'] ?? null], $id);
            $session->handleWheel(new WheelEvent(10, $y, 0.0, 16.0));
            $this->assertGreaterThan(0, $session->getScroll($edit)[1], $id);
            $session->focus($edit);
            $session->setTextSelection($edit, 0, 0);
            $session->scroll($edit, 0.0, 0.0);
            $session->handleKey(new KeyboardEvent('PageDown'));
            $this->assertGreaterThan(0, $session->getScroll($edit)[1], $id);
        }
    }

    public function testListboxPagesUseItsFittedWindowInsteadOfScrollingAnAncestor()
    {
        $options = '';
        foreach (range('A', 'F') as $value) {
            $options .= '<option>'.$value.'</option>';
        }
        $session = new HtmlRenderer()->createSession('<style>html{line-height:16px}</style><div id="outer" style="height:64px;overflow:auto"><select id="list" size="2" style="border:0;padding:0">'.$options.'</select><div style="height:300px">Tail</div></div>', new RenderingContext(300, 200));
        $list = $session->getDocument()->getElementById('list');
        $session->focus($list);
        $session->handleKey(new KeyboardEvent('PageDown'));
        $this->assertSame(['C'], $session->getSelectedValues($list));
        $session->handleKey(new KeyboardEvent('ArrowRight'));
        $this->assertSame(['D'], $session->getSelectedValues($list));
        $session->handleKey(new KeyboardEvent('PageUp'));
        $this->assertSame(['B'], $session->getSelectedValues($list));
        $this->assertSame([0.0, 0.0], $session->getScroll($session->getDocument()->getElementById('outer')));
    }

    public function testInputAndRangeOwnedKeysNeverScrollTheirAncestors()
    {
        $session = new HtmlRenderer()->createSession('<div id="box" style="width:72px;height:64px;overflow:auto"><input id="text" value="ABC"><input id="range" type="range" value="10"><div style="width:200px;height:300px">Tail</div></div>', new RenderingContext(300, 200));
        $box = $session->getDocument()->getElementById('box');
        $text = $session->getDocument()->getElementById('text');
        $session->focus($text);
        $session->handleKey(new KeyboardEvent('ArrowLeft'));
        $this->assertSame(0.0, $session->getScroll($box)[0]);
        $session->handleKey(new KeyboardEvent('PageDown'));
        $this->assertSame(48.0, $session->getScroll($box)[1]);
        $range = $session->getDocument()->getElementById('range');
        $session->focus($range);
        $before = $session->getScroll($box);
        $session->handleKey(new KeyboardEvent('PageUp'));
        $this->assertSame('20', $session->getValue($range));
        $this->assertSame($before, $session->getScroll($box));
    }

    public function testTypingAndArrowNavigationKeepTheTextareaCaretVisible()
    {
        $session = new HtmlRenderer()->createSession('<style>html{line-height:16px}</style><textarea id="edit" style="font:inherit;height:32px;border:0;padding:0"></textarea>', new RenderingContext(300, 200));
        $edit = $session->getDocument()->getElementById('edit');
        $session->focus($edit);
        $session->handleKey(new KeyboardEvent('Unidentified', "0\n1\n2\n3"));
        $this->assertGreaterThan(0, $session->getScroll($edit)[1]);
        $session->handleKey(new KeyboardEvent('Home', null, false, true));
        $this->assertSame(0.0, $session->getScroll($edit)[1]);
        $this->assertSame([0, 0], $session->getTextSelection($edit));
    }

    public function testRemovedOrAdoptedControlsAreNotRevealedAfterInputCallbacks()
    {
        foreach ([false, true] as $adopt) {
            $session = new HtmlRenderer()->createSession('<textarea></textarea>', new RenderingContext(300, 200));
            $edit = $session->getDocument()->querySelector('textarea');
            $session->focus($edit);
            $focusEvents = 0;
            $session->on('focus', static function () use (&$focusEvents): void { ++$focusEvents; });
            $session->on('input', static function () use ($edit, $adopt): void {
                if ($adopt) {
                    $other = \Dom\HTMLDocument::createFromString('<!doctype html><body>Other</body>');
                    $other->body->appendChild($other->adoptNode($edit));
                } else {
                    $edit->remove();
                }
            });
            $session->handleKey(new KeyboardEvent('Unidentified', 'X'));
            $this->assertNull($session->getFocusedElement());
            $this->assertSame(0, $focusEvents);
        }
    }

    public function testMultiselectPagingMovesTheActiveOptionWithoutChangingCheckedValues()
    {
        $session = new HtmlRenderer()->createSession('<style>html{line-height:16px}option:picker-active{font-weight:700}</style><select multiple size="2" style="border:0;padding:0"><option selected>A</option><option>B</option><option>C</option><option>D</option></select>', new RenderingContext(300, 200));
        $select = $session->getDocument()->querySelector('select');
        $options = $select->querySelectorAll('option');
        $session->focus($select);
        $session->handleKey(new KeyboardEvent('PageDown'));
        $this->assertSame(['A'], $session->getSelectedValues($select));
        $this->assertSame('700', $session->render()->getComputedStyle($options->item(2))['font-weight']);
        $session->handleKey(new KeyboardEvent('Space'));
        $this->assertSame(['A', 'C'], $session->getSelectedValues($select));
        $session->handleKey(new KeyboardEvent('PageUp'));
        $this->assertSame(['A', 'C'], $session->getSelectedValues($select));
        $session->handleKey(new KeyboardEvent('Space'));
        $this->assertSame(['C'], $session->getSelectedValues($select));
    }

    public function testDeselectedOrInvalidActiveOptionsCannotMutateStaleSelections()
    {
        foreach (['disabled', 'removed', 'cancelled'] as $change) {
            $session = new HtmlRenderer()->createSession('<style>html{line-height:16px}</style><select multiple size="2" style="border:0;padding:0"><option selected>A</option><option>B</option><option>C</option></select>', new RenderingContext(300, 200));
            $select = $session->getDocument()->querySelector('select');
            $active = $select->querySelectorAll('option')->item(2);
            $session->focus($select);
            $session->handleKey(new KeyboardEvent('PageDown'));
            $this->assertSame(['A'], $session->getSelectedValues($select));
            $session->handleKey(new KeyboardEvent('Space'));
            $session->handleKey(new KeyboardEvent('Space'));
            $this->assertSame(['A'], $session->getSelectedValues($select), 'The active option can remain unchecked.');
            $session->on('keydown', static function ($event) use ($active, $change): void {
                match ($change) {
                    'disabled' => $active->setAttribute('disabled', ''),
                    'removed' => $active->remove(),
                    default => $event->preventDefault(),
                };
            });
            $session->handleKey(new KeyboardEvent('Space'));
            $this->assertSame(['A'], $session->getSelectedValues($select));
        }
    }

    public function testKeyboardPagingChainsAcrossFramesAndHonorsChildContainment()
    {
        foreach ([false, true] as $contained) {
            $inner = ($contained ? '<style>html{overscroll-behavior:contain}</style>' : '').'<button>Inside</button><div style="height:120px">Rows</div>';
            $session = new HtmlRenderer()->createSession('<div id="outer" style="height:80px;overflow:auto"><iframe style="display:block;width:100px;height:40px;border:0" srcdoc="'.htmlspecialchars($inner).'"></iframe><div style="height:200px">Tail</div></div>', new RenderingContext(300, 200));
            $frame = $session->getDocument()->querySelector('iframe');
            $child = $session->getEmbeddedSession($frame);
            $session->focusNext();
            $childRoot = $child->getDocument()->documentElement;
            $geometry = $child->render()->getScrollGeometry($childRoot);
            $child->scroll($childRoot, 0, $geometry->maxY);
            $session->handleKey(new KeyboardEvent('PageDown'));
            $this->assertSame([0.0, $contained ? 0.0 : 64.0], $session->getScroll($session->getDocument()->getElementById('outer')));
        }
    }
}
