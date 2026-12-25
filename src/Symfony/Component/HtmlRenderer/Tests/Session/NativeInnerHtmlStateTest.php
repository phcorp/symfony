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

final class NativeInnerHtmlStateTest extends TestCase
{
    public function testControlsOutsideAreBoundToAFormOfTheFragment()
    {
        $session = self::session('<input id="a" name="a" form="f" aria-label="a" value="1"><div id="slot"></div><button id="go" form="f" name="go" value="y">Go</button>');
        $document = $session->getDocument();
        $document->getElementById('slot')->innerHTML = '<form id="f"><input name="in" aria-label="in" value="2"></form>';
        $values = null;
        $session->on('submit', static function (DocumentEvent $event) use (&$values): void {
            $values = $event->data['submission']->values;
        }, $document->getElementById('f'));
        $session->activate($document->getElementById('go'));
        $this->assertSame(['a' => '1', 'in' => '2', 'go' => 'y'], $values, 'In the order of the document.');
    }

    public function testResetGivesControlsBoundLateTheirDefaults()
    {
        $outside = '<input id="a" name="a" form="f" aria-label="a" value="init"><select id="s" name="s" form="f" aria-label="s"><option>one</option><option>two</option></select><input type="checkbox" id="c" name="c" form="f" aria-label="c" checked>';
        $session = self::session($outside.'<div id="slot"></div><button type="reset" id="r" form="f">R</button>');
        $document = $session->getDocument();
        $select = $document->getElementById('s');
        $checkbox = $document->getElementById('c');
        $input = $document->getElementById('a');
        $session->setValue($input, 'typed');
        $session->select($select, ['two']);
        $session->setChecked($checkbox, false);
        $document->getElementById('slot')->innerHTML = '<form id="f"><input name="in" aria-label="in"></form>';
        $session->activate($document->getElementById('r'));
        $this->assertSame('init', $session->getValue($input));
        $this->assertSame(['one'], $session->getSelectedValues($select));
        $this->assertTrue($session->isChecked($checkbox));
    }

    public function testTheKeptFormSubmitsOnceAndResetsRetainedControls()
    {
        $session = self::session('<form id="f"><input id="a" name="a" aria-label="a" value="init"> <span id="slot">inline</span><input id="b" name="b" aria-label="b" value="b"><button id="go" name="go" value="y">Go</button><button type="reset" id="r">R</button></form>');
        $document = $session->getDocument();
        $input = $document->getElementById('a');
        $form = $document->getElementById('f');
        $session->setValue($input, 'typed');
        $document->getElementById('slot')->innerHTML = '<div><input name="in" aria-label="in" value="new"></div>';
        $values = [];
        $session->on('submit', static function (DocumentEvent $event) use (&$values): void {
            $values[] = $event->data['submission']->values;
        }, $form);
        $session->activate($document->getElementById('go'));
        $this->assertSame($input, $document->getElementById('a'));
        $this->assertSame($form, $document->getElementById('f'));
        $this->assertSame([['a' => 'typed', 'in' => 'new', 'b' => 'b', 'go' => 'y']], $values, 'Once, in the order of the document.');
        $session->activate($document->getElementById('r'));
        $this->assertSame('init', $session->getValue($input));
    }

    public function testSelectionAndExpandedDetailsSurviveNativeTextReplacement()
    {
        $session = self::session('<select id="s" aria-label="s"><option>one</option><option id="slot">two</option><option>three</option></select><details id="d"><summary id="summary">S</summary><p>content</p></details>');
        $document = $session->getDocument();
        $select = $document->getElementById('s');
        $details = $document->getElementById('d');
        $session->select($select, ['two']);
        $session->activate($document->getElementById('summary'));
        $session->focus($select);
        $document->getElementById('slot')->innerHTML = 'deux';
        $document->getElementById('summary')->innerHTML = 'Summary';
        $session->render();
        $this->assertSame($select, $document->getElementById('s'));
        $this->assertSame(['deux'], $session->getSelectedValues($select));
        $this->assertSame($select, $session->getFocusedElement());
        $this->assertSame($details, $document->getElementById('d'));
        $this->assertTrue($details->hasAttribute('open'));
        $this->assertSame('Summary', $document->getElementById('summary')->textContent);
    }

    public function testDetailsSummaryReplacementKeepsFocusWithoutIntermediateEvents()
    {
        $session = self::session('<details id="d"><summary id="summary">S</summary><input id="a" aria-label="a"></details>');
        $document = $session->getDocument();
        $details = $document->getElementById('d');
        $session->activate($document->getElementById('summary'));
        $input = $document->getElementById('a');
        $session->focus($input);
        $focusEvents = 0;
        $session->on('focus', static function () use (&$focusEvents): void { ++$focusEvents; });
        $session->on('blur', static function () use (&$focusEvents): void { ++$focusEvents; });
        $document->getElementById('summary')->innerHTML = 'Summary';
        $session->render();
        $this->assertSame($details, $document->getElementById('d'));
        $this->assertSame($input, $session->getFocusedElement());
        $this->assertSame(0, $focusEvents);
    }

    public function testFocusOrderFollowsTheInsertedNativeTree()
    {
        $session = self::session('<button id="a">A</button><div id="slot"><button id="old">Old</button></div><button id="z">Z</button>');
        $document = $session->getDocument();
        $document->getElementById('slot')->innerHTML = '<button id="b">B</button><button id="c">C</button>';
        $session->focus($document->getElementById('a'));
        $order = [];
        for ($i = 0; $i < 3; ++$i) {
            $session->focusNext();
            $order[] = $session->getFocusedElement()->getAttribute('id');
        }
        $this->assertSame(['b', 'c', 'z'], $order);
    }

    public function testAnInsertedAutofocusElementDoesNotStealExistingFocus()
    {
        $session = self::session('<button id="a" autofocus>A</button><div id="slot"></div>');
        $document = $session->getDocument();
        $session->focus($document->getElementById('a'));
        $focus = $session->getFocusedElement();
        $document->getElementById('slot')->innerHTML = '<button id="b" autofocus>B</button>';
        $session->render();
        $this->assertSame($focus, $session->getFocusedElement());
    }

    public function testAStyleSpliceKeepsTheOpenPopoverWithoutExtraToggleEvents()
    {
        $session = self::session('<p>one <em>two</em> three</p><div id="p" popover>pop</div><div id="slot"></div>');
        $document = $session->getDocument();
        $popover = $document->getElementById('p');
        $session->showPopover($popover);
        $this->assertNotEmpty($session->render()->getBounds($popover));
        $toggles = 0;
        $session->on('toggle', static function () use (&$toggles): void { ++$toggles; }, $popover);
        $document->getElementById('slot')->innerHTML = '<style>em { display: block }</style>';
        $this->assertNotEmpty($session->render()->getBounds($popover));
        $this->assertSame($popover, $document->getElementById('p'));
        $this->assertSame(0, $toggles);
        $session->hidePopover($popover);
        $this->assertSame([], $session->render()->getBounds($popover));
        $this->assertSame(1, $toggles);
    }

    public function testAStyleSpliceKeepsTheExistingScrollOffset()
    {
        $session = self::session('<div id="scroll" style="height:20px;width:100px;overflow:auto;scrollbar-width:none"><div style="height:100px">content</div></div><p>one <em>two</em></p><div id="slot"></div>');
        $document = $session->getDocument();
        $scroll = $document->getElementById('scroll');
        $session->scroll($scroll, 0, 30);
        $this->assertSame(30.0, $session->render()->getScrollGeometry($scroll)->offsetY);
        $document->getElementById('slot')->innerHTML = '<style>em { display:block }</style>';
        $this->assertSame(30.0, $session->render()->getScrollGeometry($scroll)->offsetY);
        $this->assertSame($scroll, $document->getElementById('scroll'));
    }

    public function testRemovedFocusablesAreNotRetainedByTheSession()
    {
        $session = self::session('<button id="a">A</button><div id="slot"></div><button id="z">Z</button>');
        $document = $session->getDocument();
        $slot = $document->getElementById('slot');
        $slot->innerHTML = '<button id="b">B</button>';
        $session->render();
        $removed = \WeakReference::create($document->getElementById('b'));
        $slot->innerHTML = '<p>nothing to focus</p>';
        $session->render();
        gc_collect_cycles();
        $this->assertNull($removed->get());
    }

    private static function session(string $body): RenderSession
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><html><body>'.$body.'</body></html>', new RenderingContext(480, 256));
        $session->render();

        return $session;
    }
}
