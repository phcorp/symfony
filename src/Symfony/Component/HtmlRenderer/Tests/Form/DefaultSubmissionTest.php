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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DefaultSubmissionTest extends TestCase
{
    public function testTheDefaultButtonTracksNativeContentChangesInDocumentOrder()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>button{color:blue}button:default{color:red}</style><form id="f"><div id="s1"><button id="b1">One</button></div><input aria-label="in"><div id="s2"></div></form><button id="go" form="f">Go</button>', new RenderingContext(480, 256));
        $document = $session->getDocument();
        $document->getElementById('s2')->innerHTML = '<button id="b2">Two</button>';
        $this->assertSame('red', $session->render()->getComputedStyle($document->getElementById('b1'))['color']);
        $this->assertSame('blue', $session->render()->getComputedStyle($document->getElementById('b2'))['color']);
        $document->getElementById('s1')->innerHTML = '<p>none</p>';
        $this->assertSame('red', $session->render()->getComputedStyle($document->getElementById('b2'))['color']);
        $this->assertSame('blue', $session->render()->getComputedStyle($document->getElementById('go'))['color']);
        $document->getElementById('s1')->innerHTML = '<button id="b3">Three</button>';
        $this->assertSame('red', $session->render()->getComputedStyle($document->getElementById('b3'))['color']);
        $this->assertSame('blue', $session->render()->getComputedStyle($document->getElementById('b2'))['color']);
    }

    #[DataProvider('provideImplicitSubmissions')]
    public function testEnterUsesTheFirstAssociatedDefaultButton(string $html, ?array $expected)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html>'.$html, new RenderingContext(480, 256));
        $input = $session->getDocument()->getElementById('field');
        $session->focus($input);
        $submission = $session->handleKey(new KeyboardEvent('Enter'));
        $this->assertSame($expected, $submission?->values);
        $this->assertSame($input, $session->getFocusedElement(), 'Implicit activation retains the text field focus.');
    }

    public static function provideImplicitSubmissions(): iterable
    {
        yield 'named default' => ['<form><input id="field" name="value" value="x"><button name="go" value="first">First</button><button name="go" value="second">Second</button></form>', ['value' => 'x', 'go' => 'first']];
        yield 'command button before submitter' => ['<form><input id="field"><button command="show-modal" commandfor="dialog" name="ignored">Open</button><button name="go" value="yes">Send</button></form><dialog id="dialog"></dialog>', ['go' => 'yes']];
        yield 'invalid button type with command' => ['<form><input id="field"><button type="other" command="--do" name="ignored">Command</button><button name="go" value="yes">Send</button></form>', ['go' => 'yes']];
        yield 'command target alone' => ['<form><input id="field"><button commandfor="" name="ignored">Command</button><button name="go" value="yes">Send</button></form>', ['go' => 'yes']];
        yield 'external first default' => ['<button form="f" name="go" value="external">External</button><form id="f"><input id="field" name="value" value="x"><button name="go" value="inside">Inside</button></form>', ['go' => 'external', 'value' => 'x']];
        yield 'disabled first blocks enter' => ['<form><input id="field" name="value" value="x"><button disabled name="go" value="first">First</button><button name="go" value="second">Second</button></form>', null];
        yield 'one blocking field without button' => ['<form><input id="field" name="value" value="x"></form>', ['value' => 'x']];
        yield 'two blocking fields without button' => ['<form><input id="field" name="value" value="x"><input name="second" value="y"></form>', null];
    }

    public function testDefaultClickCancellationPreventsImplicitSubmission()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form><input id="field" name="value" value="x"><button id="go" name="go" value="y">Go</button></form>', new RenderingContext(480, 256));
        $clicks = 0;
        $session->on('click', static function (DocumentEvent $event) use (&$clicks): void {
            ++$clicks;
            $event->preventDefault();
        }, $session->getDocument()->getElementById('go'));
        $session->focus($session->getDocument()->getElementById('field'));
        $this->assertNull($session->handleKey(new KeyboardEvent('Enter')));
        $this->assertSame(1, $clicks);
    }

    public function testDefaultCheckedAndSelectedAttributesAreIndependentOfLiveState()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>input,option{color:blue}input:default,option:default{color:red}</style><input type="checkbox" checked id="check"><input type="radio" checked id="radio"><input type="text" checked id="text"><select id="select"><option selected id="one">one</option><option id="two">two</option></select>', new RenderingContext(480, 256));
        $document = $session->getDocument();
        $session->setChecked($document->getElementById('check'), false);
        $session->select($document->getElementById('select'), ['two']);
        $result = $session->render();
        foreach (['check', 'radio', 'one'] as $id) {
            $this->assertSame('red', $result->getComputedStyle($document->getElementById($id))['color'], $id);
        }
        foreach (['text', 'two'] as $id) {
            $this->assertSame('blue', $result->getComputedStyle($document->getElementById($id))['color'], $id);
        }
    }

    public function testDefaultButtonUsesNativeTreeOrderAcrossReorderedSlots()
    {
        $session = new HtmlRenderer()->createSession(
            '<!doctype html><style>button{color:blue}button:default{color:red}</style><form>'
            .'<input id="field" name="value" value="x"><div><template shadowrootmode="open"><slot name="second">'
            .'</slot><slot name="first"></slot></template>'
            .'<button slot="first" id="first" name="go" value="first">First</button>'
            .'<button slot="second" id="second" name="go" value="second">Second</button></div></form>',
            new RenderingContext(480, 256),
        );
        $document = $session->getDocument();
        $result = $session->render();
        $this->assertSame('red', $result->getComputedStyle($document->getElementById('first'))['color']);
        $this->assertSame('blue', $result->getComputedStyle($document->getElementById('second'))['color']);
        $session->focus($document->getElementById('field'));
        $this->assertSame(['value' => 'x', 'go' => 'first'], $session->handleKey(new KeyboardEvent('Enter'))->values);
    }

    public function testShadowButtonDoesNotAcquireAnOuterFormOwner()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form id="f"><input id="field" name="value" value="x"><div><template shadowrootmode="open"><button form="f" name="go" value="shadow">Shadow</button></template></div><button name="go" value="outer">Outer</button></form>', new RenderingContext(480, 256));
        $session->render();
        $session->focus($session->getDocument()->getElementById('field'));
        $this->assertSame(['value' => 'x', 'go' => 'outer'], $session->handleKey(new KeyboardEvent('Enter'))->values);
    }

    public function testSubmissionRetainsTheExplicitImplicitAndProgrammaticSubmitter()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form id="f"><input id="field" name="value" value="x"><button id="a" name="go" value="same">A</button><button id="b" name="go" value="same">B</button></form>', new RenderingContext(480, 256));
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $this->assertSame($a, $session->activate($a)->submitter);
        $this->assertSame($b, $session->activate($b)->submitter);
        $session->focus($document->getElementById('field'));
        $this->assertSame($a, $session->handleKey(new KeyboardEvent('Enter'))->submitter);
        $this->assertNull($session->submit($document->getElementById('f'))->submitter);
        $this->assertSame($b, $session->submit($document->getElementById('f'), $b)->submitter);
    }

    public function testReentrantSubmissionsKeepIndependentSubmitterIdentity()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form id="f"><button id="a" name="go" value="same">A</button></form><form id="g"><button id="b" name="go" value="same">B</button></form>', new RenderingContext(480, 256));
        $document = $session->getDocument();
        $form = $document->getElementById('f');
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $otherForm = $document->getElementById('g');
        $nested = null;
        $events = [];
        $session->on('submit', static function (DocumentEvent $event) use ($session, $otherForm, $a, $b, &$nested, &$events): void {
            $events[] = $event->data['submission']->submitter;
            if ($event->data['submission']->submitter === $a) {
                $nested = $session->submit($otherForm, $b);
            }
        });
        $outer = $session->submit($form, $a);
        $this->assertSame([$a, $b], $events);
        $this->assertSame($a, $outer->submitter);
        $this->assertSame($b, $nested->submitter);
        $this->assertSame($outer->values, $nested->values);
    }

    public function testCanceledSubmissionStillReportsItsOwnSubmitterToListeners()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form id="f"><button id="a">A</button><button id="b">B</button></form>', new RenderingContext(480, 256));
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $seen = null;
        $session->on('submit', static function (DocumentEvent $event) use (&$seen): void {
            $seen = $event->data['submission']->submitter;
            $event->preventDefault();
        }, $document->getElementById('f'));
        $this->assertNull($session->activate($a));
        $this->assertSame($a, $seen);
    }

    public function testDisabledDefaultStillMatchesTheDefaultPseudoClass()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>button{color:blue}button:default{color:red}</style><form><input><button id="first" disabled>First</button><button id="second">Second</button></form>', new RenderingContext(480, 256));
        $result = $session->render();
        $this->assertSame('red', $result->getComputedStyle($session->getDocument()->getElementById('first'))['color']);
        $this->assertSame('blue', $result->getComputedStyle($session->getDocument()->getElementById('second'))['color']);
    }

    public function testImplicitDefaultActivationRespectsCallbackFocusChanges()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form><input id="field" name="value" value="x"><input id="other" value="y"><button id="go" name="go" value="yes">Go</button></form>', new RenderingContext(480, 256));
        $document = $session->getDocument();
        $other = $document->getElementById('other');
        $session->on('click', static function () use ($session, $other): void { $session->focus($other); }, $document->getElementById('go'));
        $session->focus($document->getElementById('field'));
        $this->assertSame($document->getElementById('go'), $session->handleKey(new KeyboardEvent('Enter'))->submitter);
        $this->assertSame($other, $session->getFocusedElement());
    }

    public function testImplicitDefaultActivationRevalidatesAfterCallbackRemoval()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form><input id="field" name="value" value="x"><button id="go" name="go" value="yes">Go</button></form>', new RenderingContext(480, 256));
        $document = $session->getDocument();
        $button = $document->getElementById('go');
        $session->on('click', static function () use ($button): void { $button->remove(); }, $button);
        $session->focus($document->getElementById('field'));
        $this->assertNull($session->handleKey(new KeyboardEvent('Enter')));
    }

    public function testUnslottedDefaultButtonStillBelongsToItsNativeForm()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form><input id="field" name="value" value="x"><div><template shadowrootmode="open"><slot name="visible"></slot></template><button id="hidden" name="go" value="first">First</button><button slot="visible" name="go" value="second">Second</button></div></form>', new RenderingContext(480, 256));
        $session->render();
        $session->focus($session->getDocument()->getElementById('field'));
        $this->assertSame(['value' => 'x', 'go' => 'first'], $session->handleKey(new KeyboardEvent('Enter'))->values);
    }

    public function testEditedThenUnslottedInputKeepsItsSubmittedValue()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form><div><template shadowrootmode="open"><slot></slot></template><input id="field" name="value" value="initial"></div><button id="go" name="go" value="yes">Go</button></form>', new RenderingContext(480, 256));
        $document = $session->getDocument();
        $field = $document->getElementById('field');
        $session->setValue($field, 'typed');
        $field->setAttribute('slot', 'missing');
        $session->render();
        $this->assertSame('typed', $session->getValue($field));
        $this->assertSame(['value' => 'typed', 'go' => 'yes'], $session->activate($document->getElementById('go'))->values);
        $field->setAttribute('required', '');
        $session->setValue($field, '');
        $this->assertNull($session->activate($document->getElementById('go')), 'Required unslotted controls still participate in constraint validation.');
    }

    public function testFormResetIncludesAnEditedThenUnslottedInput()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form id="f"><div><template shadowrootmode="open"><slot></slot></template><input id="field" name="value" value="initial"></div><button>Go</button></form>', new RenderingContext(480, 256));
        $document = $session->getDocument();
        $field = $document->getElementById('field');
        $session->setValue($field, 'typed');
        $field->setAttribute('slot', 'missing');
        $session->render();
        $session->reset($document->getElementById('f'));
        $this->assertSame('initial', $session->getValue($field));
    }

    public function testInertTemplateContentsDoNotParticipateInSubmissionOrDefaults()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form><input id="field" name="value" value="x"><template><input name="ignored" value="inert"><button name="go" value="inert">Inert</button></template><button name="go" value="live">Live</button></form>', new RenderingContext(480, 256));
        $session->focus($session->getDocument()->getElementById('field'));
        $this->assertSame(['value' => 'x', 'go' => 'live'], $session->handleKey(new KeyboardEvent('Enter'))->values);
    }

    public function testNativeFormScopesKeepShadowFormControlsIndependent()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form id="outer"><input name="value" value="outer"><div><template shadowrootmode="open"><form id="inner"><input name="value" value="inner"><button id="inside" name="go" value="inside">Inside</button></form></template></div><button id="outside" name="go" value="outside">Outside</button></form>', new RenderingContext(480, 256));
        $document = $session->getDocument();
        $inner = $inside = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('inner' === $element->getAttribute('id')) {
                $inner = $element;
            } elseif ('inside' === $element->getAttribute('id')) {
                $inside = $element;
            }
        }
        $this->assertInstanceOf(\Dom\Element::class, $inner);
        $this->assertInstanceOf(\Dom\Element::class, $inside);
        $this->assertSame(['value' => 'inner', 'go' => 'inside'], $session->submit($inner, $inside)->values);
        $this->assertSame(['value' => 'outer', 'go' => 'outside'], $session->submit($document->getElementById('outer'), $document->getElementById('outside'))->values);
    }

    public function testReslottingKeepsTypedValuesCheckedSelectionAndCaretState()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form><div><template shadowrootmode="open"><slot></slot></template><input id="field" value="initial"><input id="check" type="checkbox" checked><select id="select"><option>one</option><option>two</option></select></div></form>', new RenderingContext(480, 256));
        $document = $session->getDocument();
        $field = $document->getElementById('field');
        $check = $document->getElementById('check');
        $select = $document->getElementById('select');
        $session->setValue($field, 'typed');
        $session->setTextSelection($field, 1, 3);
        $session->setChecked($check, false);
        $session->select($select, ['two']);
        foreach ([$field, $check, $select] as $control) {
            $control->setAttribute('slot', 'missing');
        }
        $session->render();
        $this->assertFalse($session->containsElement($field));
        $this->assertSame('typed', $session->getValue($field));
        $this->assertSame([1, 3], $session->getTextSelection($field));
        $this->assertFalse($session->isChecked($check));
        $this->assertSame(['two'], $session->getSelectedValues($select));
        foreach ([$field, $check, $select] as $control) {
            $control->removeAttribute('slot');
        }
        $session->render();
        $this->assertTrue($session->containsElement($field));
        $this->assertSame('typed', $session->getValue($field));
        $this->assertSame([1, 3], $session->getTextSelection($field));
        $this->assertFalse($session->isChecked($check));
        $this->assertSame(['two'], $session->getSelectedValues($select));
    }

    public function testSourceSetterEventsBubbleFromAnUnslottedControl()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form id="f"><div><template shadowrootmode="open"><slot></slot></template><input id="field" value="x"></div></form>', new RenderingContext(480, 256));
        $document = $session->getDocument();
        $field = $document->getElementById('field');
        $field->setAttribute('slot', 'missing');
        $session->render();
        $events = [];
        $session->on('input', static function () use (&$events): void { $events[] = 'field'; }, $field);
        $session->on('input', static function () use (&$events): void { $events[] = 'form'; }, $document->getElementById('f'));
        $session->setValue($field, 'typed', true);
        $this->assertSame(['field', 'form'], $events);
        $this->assertSame('typed', $session->getValue($field));
        try {
            $session->focus($field);
            $this->fail('An unrendered control must not acquire visual focus.');
        } catch (\InvalidArgumentException) {
        }
        $this->assertFalse($session->containsElement($field));
    }

    public function testActualDetachReleasesRetainedLogicalFormState()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><form><input id="field" value="x"></form>', new RenderingContext(480, 256));
        $field = $session->getDocument()->getElementById('field');
        $session->setValue($field, 'typed');
        $session->setTextSelection($field, 1, 3);
        $session->render();
        $reference = \WeakReference::create($field);
        $field->remove();
        unset($field);
        $session->render();
        gc_collect_cycles();
        $this->assertNull($reference->get());
    }

    public function testSemanticValuesRejectForeignInertAndRevokedShadowControls()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><template id="inert"><input id="inertfield"></template><div><template id="shadow" shadowrootmode="open"><input id="inside" value="x"></template></div>', new RenderingContext(480, 256));
        $document = $session->getDocument();
        $foreign = \Dom\HTMLDocument::createFromString('<!doctype html><input>')->querySelector('input');
        $fragment = $document->createDocumentFragment();
        $inert = $document->createElement('input');
        $fragment->appendChild($inert);
        $inside = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('inside' === $element->getAttribute('id')) {
                $inside = $element;
                break;
            }
        }
        $this->assertInstanceOf(\Dom\Element::class, $inside);
        $session->setValue($inside, 'typed');
        $document->getElementById('shadow')->innerHTML = '<input id="replacement">';
        foreach ([$foreign, $inert, $inside] as $control) {
            try {
                $session->getValue($control);
                $this->fail('Only currently owned source controls are valid semantic targets.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
