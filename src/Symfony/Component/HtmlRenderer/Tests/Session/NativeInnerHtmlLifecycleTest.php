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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Form\SelectOptions;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class NativeInnerHtmlLifecycleTest extends TestCase
{
    public function testRepeatedScopedStylesMatchFreshRenderingWithoutDuplicatingSourceNodes()
    {
        $session = self::session('<div><style>@scope { p { color: red } }</style><p>kept</p></div><div id="slot"></div>');
        $document = $session->getDocument();
        $kept = $document->querySelector('p');
        $slot = $document->getElementById('slot');
        foreach (['', '<style>* { display: block }</style>', '<style>* { display: block; float: none }</style>'] as $extra) {
            $slot->innerHTML = '<div><style>@scope { b { color: blue } }</style><b>new</b></div>'.$extra;
            $result = $session->render();
            $this->assertSame('red', $result->getComputedStyle($kept)['color']);
            $this->assertSame('blue', $result->getComputedStyle($slot->querySelector('b'))['color']);
            $this->assertEquals(self::paint(self::fresh($session)), self::paint($session));
        }
        $this->assertSame(3, $document->querySelectorAll('style')->length);
        $this->assertSame($kept, $document->querySelector('p'));
    }

    public function testColorOnlyStylesPreserveOtherNativeNodes()
    {
        $session = self::session('<p id="a">one <em>two</em></p><div id="slot"></div><p id="b" class="x">three</p>');
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $document->getElementById('slot')->innerHTML = '<style>.x { color: green } em { font-weight: bold }</style>';
        $this->assertSame('green', $session->render()->getComputedStyle($b)['color']);
        $this->assertSame($a, $document->getElementById('a'));
        $this->assertSame($b, $document->getElementById('b'));
    }

    public function testLayoutStylesPreserveNativeAncestorsAndSiblings()
    {
        $session = self::session('<p id="a">one <em>two</em></p><div id="slot"></div><p id="b">three</p>');
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $document->getElementById('slot')->innerHTML = '<style>em { display: block }</style>';
        $this->assertSame($a, $document->getElementById('a'));
        $this->assertSame($b, $document->getElementById('b'));
        $this->assertEquals(self::paint(self::fresh($session)), self::paint($session));
    }

    public function testStylesAffectingMostOfThePagePreserveNativeIdentity()
    {
        $page = str_repeat('<p>one <em>two</em></p>', 20).'<p id="x">three</p><div id="slot"></div>';
        $session = self::session($page);
        $x = $session->getDocument()->getElementById('x');
        $session->getDocument()->getElementById('slot')->innerHTML = '<style>em { display: block }</style>';
        $this->assertSame($x, $session->getDocument()->getElementById('x'));
        $this->assertEquals(self::paint(self::fresh($session)), self::paint($session));
    }

    public function testStylesAffectingManyFormFieldsPreserveOtherNativeNodes()
    {
        $page = '<h1 id="x">T</h1><form>'.implode('', \array_map(static fn (int $i) => '<p><label for="f'.$i.'">F'.$i.'</label> <input id="f'.$i.'"> <em>hint</em></p>', range(1, 20))).'</form><div id="slot"></div>';
        $session = self::session($page);
        $x = $session->getDocument()->getElementById('x');
        $session->getDocument()->getElementById('slot')->innerHTML = '<style>em { display: block }</style>';
        $this->assertSame($x, $session->getDocument()->getElementById('x'));
        $this->assertEquals(self::paint(self::fresh($session)), self::paint($session));
    }

    public function testForeignElementsAreNotInteractiveMembersOfTheSession()
    {
        $session = self::session('<div id="slot"></div>');
        $document = $session->getDocument();
        $before = $document->saveHtml();
        $this->assertNull($document->getElementById('nope'));
        $foreign = \Dom\HTMLDocument::createFromString('<!doctype html><button>foreign</button>')->querySelector('button');
        $this->assertFalse($session->containsElement($foreign));
        try {
            $session->focus($foreign);
            $this->fail('A foreign element must not receive document focus.');
        } catch (\InvalidArgumentException) {
        }
        $this->assertSame($before, $document->saveHtml());
    }

    public function testNativeBlockContainerAndParentRelationshipAreKept()
    {
        $session = self::session('<div id="slot"><p>one</p></div>');
        $slot = $session->getDocument()->getElementById('slot');
        $slot->innerHTML = '<p id="two">two</p>';
        $session->render();
        $this->assertSame($slot, $session->getDocument()->getElementById('slot'));
        $this->assertSame($slot, $session->getDocument()->getElementById('two')->parentElement);
    }

    public function testLabelsActivateControlsAcrossTheReplacedFragment()
    {
        $session = self::session('<div id="slot"><label for="x">Old name</label></div><input id="x"><label for="y">Outside</label>');
        $document = $session->getDocument();
        $slot = $document->getElementById('slot');
        $slot->innerHTML = '<p>no label</p><input id="y">';
        $session->activate($document->querySelector('label[for="y"]'));
        $this->assertSame($document->getElementById('y'), $session->getFocusedElement());
        $this->assertStringNotContainsString('Old name', self::text($session));
        $this->assertStringContainsString('Outside', self::text($session));
        $slot->innerHTML = '<label for="x">New name</label>';
        $session->activate($slot->querySelector('label'));
        $this->assertSame($document->getElementById('x'), $session->getFocusedElement());
        $this->assertStringContainsString('New name', self::text($session));
    }

    public function testOutsideControlsKeepValuesFocusListenersAndTreeOrder()
    {
        $session = self::session('<div><input id="a" aria-label="a" value="init"> <select id="s" aria-label="s"><option>one</option><option>two</option></select> <span id="slot">inline</span></div><button id="z">Z</button>');
        $document = $session->getDocument();
        $input = $document->getElementById('a');
        $select = $document->getElementById('s');
        $session->setValue($input, 'typed');
        $session->select($select, ['two']);
        $session->focus($input);
        $keys = 0;
        $session->on('keydown', static function () use (&$keys): void { ++$keys; }, $input);
        $focusEvents = 0;
        $session->on('focus', static function () use (&$focusEvents): void { ++$focusEvents; });
        $document->getElementById('slot')->innerHTML = '<div>a block</div>';
        $session->render();
        $this->assertSame($input, $document->getElementById('a'));
        $this->assertSame('typed', $session->getValue($input));
        $this->assertSame($select, $document->getElementById('s'));
        $this->assertSame(['two'], $session->getSelectedValues($select));
        $this->assertSame($input, $session->getFocusedElement());
        $this->assertSame(0, $focusEvents);
        $session->handleKey(new KeyboardEvent('Enter'));
        $this->assertSame(1, $keys);
        $session->focusNext();
        $this->assertSame($select, $session->getFocusedElement());
        $session->focusNext();
        $this->assertSame('z', $session->getFocusedElement()->getAttribute('id'));
    }

    public function testSeparateSplicesUpdateLabelsAndExternalFormAssociations()
    {
        $session = self::session('<div id="s1"></div><div id="s2"><span id="n">One</span><input id="y"></div><button id="go" form="f" name="go" value="g">Go</button>');
        $document = $session->getDocument();
        $document->getElementById('s1')->innerHTML = '<input id="x" aria-labelledby="n"><label for="y">Named</label><input name="a" form="f" aria-label="a" value="1">';
        $document->getElementById('s2')->innerHTML = '<span id="n">Two</span><input id="y"><form id="f"><input name="in" aria-label="in" value="2"></form>';
        $this->assertStringContainsString('Two', self::text($session));
        $session->activate($document->querySelector('label[for="y"]'));
        $this->assertSame($document->getElementById('y'), $session->getFocusedElement());
        $this->assertSame(['a' => '1', 'in' => '2', 'go' => 'g'], $session->activate($document->getElementById('go'))->values);
        $document->getElementById('s1')->innerHTML = '<p>none</p>';
        $document->getElementById('s2')->innerHTML = '<input id="y" title="T">';
        $this->assertSame(0, $document->querySelectorAll('label[for="y"]')->length);
        $this->assertSame('T', $document->querySelector('#y')->getAttribute('title'));
        $this->assertNull($session->activate($document->getElementById('go')));
    }

    public function testOptionLabelsRemainIndependentOfDescriptionReferences()
    {
        $session = self::session('<select id="x" size="2" aria-label="x"><option aria-describedby="d" title="T">a</option><option aria-describedby="d">b</option></select><div id="slot"><p id="d">One</p></div>');
        $document = $session->getDocument();
        $document->getElementById('slot')->innerHTML = '<p id="d">Two</p>';
        $options = SelectOptions::options($document->getElementById('x'));
        $this->assertSame(['a', 'b'], \array_map(SelectOptions::label(...), $options));
        $this->assertSame('T', $options[0]->getAttribute('title'));
        $this->assertNull($options[1]->getAttribute('title'));
        $this->assertSame([], $session->getSelectedValues($document->getElementById('x')));
    }

    public function testHeadStylesCanBeEditedThroughTheNativeDocument()
    {
        $session = self::session('<style id="st">p { color: red }</style><p id="p">x</p>');
        $document = $session->getDocument();
        $p = $document->getElementById('p');
        $this->assertSame('red', $session->render()->getComputedStyle($p)['color']);
        $document->getElementById('st')->innerHTML = 'p { color: blue }';
        $this->assertSame('blue', $session->render()->getComputedStyle($p)['color']);
        $this->assertSame($p, $document->getElementById('p'));
    }

    public function testSelectedOptionSurvivesEditingAnotherOption()
    {
        $session = self::session('<select id="s" size="3" aria-label="s"><option id="slot">apple</option><option>banana</option><option>cherry</option></select>');
        $document = $session->getDocument();
        $select = $document->getElementById('s');
        $session->select($select, ['cherry']);
        $this->assertSame(['cherry'], $session->getSelectedValues($select));
        $document->getElementById('slot')->innerHTML = 'apricot';
        $session->render();
        $this->assertSame(['cherry'], $session->getSelectedValues($select));
        $this->assertSame($select, $document->getElementById('s'));
    }

    public function testSummaryReplacementKeepsDetailsOpenWithoutUserEvents()
    {
        $session = self::session('<details id="d"><summary id="summary">S</summary><p>c</p></details>');
        $document = $session->getDocument();
        $details = $document->getElementById('d');
        $session->activate($document->getElementById('summary'));
        $events = [];
        $session->on('toggle', static function (DocumentEvent $event) use (&$events): void { $events[] = $event->type; });
        $document->getElementById('summary')->innerHTML = 'T';
        $session->render();
        $this->assertSame($details, $document->getElementById('d'));
        $this->assertTrue($details->hasAttribute('open'));
        $this->assertSame([], $events);
    }

    public function testRetainedControlsSubmitTheirCurrentFormOnlyOnce()
    {
        $session = self::session('<form id="g"><button id="gb" name="gb" value="1">G</button></form><form id="f"><input id="a" name="a" form="g" aria-label="a" value="x"> <span id="slot">s</span></form>');
        $document = $session->getDocument();
        $document->getElementById('slot')->innerHTML = '<div>block</div>';
        $submits = 0;
        $session->on('submit', static function () use (&$submits): void { ++$submits; }, $document->getElementById('g'));
        $session->focus($document->getElementById('a'));
        $session->handleKey(new KeyboardEvent('Enter'));
        $this->assertSame(1, $submits);
        $session = self::session('<form id="f"><input id="a" name="a" aria-label="a" value="x"> <span id="slot">s</span><button id="go" name="go" value="1">Go</button></form>');
        $document = $session->getDocument();
        $form = $document->getElementById('f');
        $values = [];
        $session->on('submit', static function (DocumentEvent $event) use (&$values): void { $values[] = $event->data['submission']->values; }, $form);
        $document->getElementById('slot')->innerHTML = '<div>block</div>';
        $session->focus($document->getElementById('a'));
        $session->handleKey(new KeyboardEvent('Enter'));
        $this->assertSame($form, $document->getElementById('f'));
        $this->assertSame([['a' => 'x', 'go' => '1']], $values);
    }

    public function testOutsideFormControlsRemainAssociatedAfterContentChanges()
    {
        $session = self::session('<form id="f"><input id="a" name="a" aria-label="a" value="x"> <span id="slot">s</span></form><button id="go" form="f" name="go" value="1">Go</button><button type="reset" id="r" form="f">R</button>');
        $document = $session->getDocument();
        $input = $document->getElementById('a');
        $session->setValue($input, 'typed');
        $document->getElementById('slot')->innerHTML = '<div><input name="n" aria-label="n" value="n"></div>';
        $values = [];
        $session->on('submit', static function (DocumentEvent $event) use (&$values): void { $values[] = $event->data['submission']->values; }, $document->getElementById('f'));
        $session->activate($document->getElementById('go'));
        $this->assertSame([['a' => 'typed', 'n' => 'n', 'go' => '1']], $values);
        $session->activate($document->getElementById('r'));
        $this->assertSame('x', $session->getValue($input));
    }

    public function testDuplicateFormIdsUseTheFirstFormInTheCurrentTree()
    {
        $session = self::session('<div id="slot"></div><input id="a" name="a" form="f" aria-label="a" value="x"><form id="f"><button id="go" name="go" value="1">Go</button></form>');
        $document = $session->getDocument();
        $old = $document->getElementById('f');
        $slot = $document->getElementById('slot');
        $slot->innerHTML = '<form id="f"><button id="go2" name="go2" value="2">Go</button></form>';
        $added = $slot->firstElementChild;
        $values = [];
        foreach ([$old, $added] as $i => $form) {
            $session->on('submit', static function (DocumentEvent $event) use (&$values, $i): void { $values[] = [$i, $event->data['submission']->values]; }, $form);
        }
        $session->activate($document->getElementById('go'));
        $session->activate($document->getElementById('go2'));
        $this->assertSame([[0, ['go' => '1']], [1, ['go2' => '2', 'a' => 'x']]], $values);
        $slot->innerHTML = '';
        $values = [];
        $session->activate($document->getElementById('go'));
        $this->assertSame([[0, ['a' => 'x', 'go' => '1']]], $values);
    }

    public function testOutsideControlCannotSubmitARemovedForm()
    {
        $session = self::session('<input id="a" name="a" form="f" aria-label="a" value="x"><div id="slot"><form id="f"><input name="in" aria-label="in"><button>Go</button></form></div>');
        $document = $session->getDocument();
        $submits = 0;
        $session->on('submit', static function () use (&$submits): void { ++$submits; }, $document->getElementById('f'));
        $session->focus($document->getElementById('a'));
        $session->handleKey(new KeyboardEvent('Enter'));
        $this->assertSame(1, $submits);
        $document->getElementById('slot')->innerHTML = '<p>none</p>';
        $session->handleKey(new KeyboardEvent('Enter'));
        $this->assertSame(1, $submits);
    }

    public function testEditingASelectedOptionDoesNotMoveFocusElsewhere()
    {
        $session = self::session('<button id="z">Z</button><select id="s" aria-label="s"><option>one</option><option id="slot">two</option></select>');
        $document = $session->getDocument();
        $select = $document->getElementById('s');
        $session->focus($select);
        $events = [];
        $session->on('focus', static function (DocumentEvent $event) use (&$events): void { $events[] = $event->target; });
        $document->getElementById('slot')->innerHTML = 'deux';
        $session->render();
        $this->assertSame($select, $session->getFocusedElement());
        $this->assertSame([], $events);
    }

    public function testAStyleSpliceKeepsInputValueFocusAndOpenDetails()
    {
        $session = self::session('<p>one <em>two</em> <input id="a" aria-label="a" value="init"></p><details id="d"><summary>S</summary><p>c</p></details><div id="slot"></div>');
        $document = $session->getDocument();
        $input = $document->getElementById('a');
        $details = $document->getElementById('d');
        $session->setValue($input, 'typed');
        $session->focus($input);
        $session->activate($details->querySelector('summary'));
        $session->focus($input);
        $document->getElementById('slot')->innerHTML = '<style>em { display: block }</style>';
        $session->render();
        $this->assertSame($input, $document->getElementById('a'));
        $this->assertSame('typed', $session->getValue($input));
        $this->assertSame($input, $session->getFocusedElement());
        $this->assertSame($details, $document->getElementById('d'));
        $this->assertTrue($details->hasAttribute('open'));
    }

    public static function provideModalDialogsBuiltAgain(): iterable
    {
        $page = '<button id="opener">Open</button><p><button id="out">Out</button></p>';
        // The <span> holds a block now: the <dialog> is built again, the field beside it kept
        yield 'a slot in the dialog, the focus kept' => [$page.'<dialog id="d"><input id="a" aria-label="a"><span id="slot">x</span><button id="b">B</button></dialog>', 'slot', '<div>block <input id="c" aria-label="c"></div>', 'a', ['c', 'b', 'a', 'c']];
        // The focused element removed: none has the focus, like the focus fixup of a browser, the next Tab in the dialog
        // Displayed inline by the page: the <p> around it is built again, not the dialog
        yield 'a slot in a dialog displayed inline' => ['<style>dialog { display: inline }</style>'.$page.'<p>Text <dialog id="d"><input id="a" aria-label="a"><span id="slot">x</span><button id="b">B</button></dialog> after</p>', 'slot', '<div>block <input id="c" aria-label="c"></div>', 'a', ['c', 'b', 'a', 'c'], false];
        yield 'the content of the dialog, the focus in it' => [$page.'<dialog id="d"><input id="a" aria-label="a"><button id="b">B</button></dialog>', 'd', '<input id="a2" aria-label="a"><button id="c">C</button>', null, ['a2', 'c', 'a2', 'c']];
    }

    public static function provideLinksOfTextBuiltAgain(): iterable
    {
        yield 'inline content' => ['<span id="slot">x</span>', '<b>bold</b>'];
        yield 'a block now' => ['<span id="slot">x</span>', '<div>block</div>'];
        yield 'links in the slot before' => ['<span id="slot"><a href="#s">s</a></span>', 'no link'];
    }

    public static function provideLinksBecomingCards(): iterable
    {
        // The <a> holds a block now: a card, the <p> built again around it
        $p = '<p>text <a href="#o">other</a> <a href="#c">card <span id="slot">x</span></a> end</p>';
        yield 'on the link that becomes a card' => [$p, 1, '#c'];
        yield 'on the link before it' => [$p, 0, '#o'];
        // A card already, built again: the link around the blocks
        yield 'on a card built again' => ['<div><a href="#c"><div>Title</div>caption <span id="slot">x</span></a></div><p><a href="#o">other</a></p>', 0, '#c'];
    }

    public static function provideTargetTexts(): iterable
    {
        $style = '<style>::target-text { background: yellow; color: black }</style>';
        yield 'a style splice' => [$style.'<p>one <em>two</em> three</p><div id="slot"></div>', 'slot', '<style>em { display: block }</style>', ':~:text=two'];
        yield 'the line around the splice' => [$style.'<p>alpha <span id="slot">x</span> beta</p>', 'slot', '<b>y</b>', ':~:text=beta'];
    }

    public static function provideTargetTextsAroundOtherNodes(): iterable
    {
        // A text block built again with a single match: found again by its pattern
        yield 'after a <br>' => ['<p>alpha<br>same words <span id="slot">a</span></p>', 'b', ':~:text=same', ':~:text=same'];
        yield 'text around a block' => ['<div>Intro<p>x</p>same words <span id="slot">a</span></div>', 'b', ':~:text=same', ':~:text=same'];
        yield 'after a <select>' => ['<p>a <select aria-label="s"><option>same</option></select> same words <span id="slot">x</span></p>', 'b', ':~:text=same', ':~:text=same'];
    }

    public static function provideFocusablesBuiltAgainForAStyle(): iterable
    {
        yield 'a <details>' => ['<div><details id="f" class="x"><summary>S</summary>c</details></div>', '.x { float: none }'];
        yield 'a link of a block' => ['<div><p class="x" id="f"><a href="#a">link</a> text</p></div>', '.x { display: flex }'];
        yield 'an element with a tab index' => ['<div><div id="f" class="x" tabindex="0">t</div></div>', '.x { display: flex }'];
    }

    public static function provideContentOutsideAModalDialog(): iterable
    {
        // The <table> outside it built again whole, in the place of the inert one
        yield 'a table built again' => ['<div><dialog id="d"><button id="c">c</button></dialog></div><p>t</p><table id="s"><tr><td><button id="x">x</button></td></tr></table>', 's', '<tr><td><button id="y">y</button></td></tr>'];
        // A block beside the dialog in a container whose content is built again, the dialog kept
        yield 'a block beside it' => ['<div id="t"><div><dialog id="d"><button id="c">c</button></dialog></div> <span id="s">x</span></div>', 's', '<div><button id="y">y</button></div>'];
    }

    #[DataProvider('provideModalDialogsBuiltAgain')]
    public function testModalStateAndTabScopeSurviveNativeContentReplacement(string $body, string $slot, string $html, ?string $focus, array $tabs, bool $kept = true)
    {
        $session = self::session($body);
        $document = $session->getDocument();
        $session->focus($document->getElementById('opener'));
        $dialog = $document->getElementById('d');
        $session->showModal($dialog);
        $session->focus($document->getElementById('a'));
        $document->getElementById($slot)->innerHTML = $html;
        $result = $session->render();
        $this->assertSame($dialog, $document->getElementById('d'));
        $this->assertTrue($dialog->hasAttribute('open'));
        $this->assertSame($focus, $session->getFocusedElement()?->getAttribute('id'));
        $outsideClicks = 0;
        $session->on('click', static function () use (&$outsideClicks): void { ++$outsideClicks; }, $document->getElementById('out'));
        $session->activate($document->getElementById('out'));
        $this->assertSame(0, $outsideClicks);
        $order = [];
        foreach ($tabs as $_) {
            $session->focusNext();
            $order[] = $session->getFocusedElement()?->getAttribute('id');
        }
        $this->assertSame($tabs, $order, 'Tab stays in the dialog.');
        $session->focus($document->getElementById('c'));
        $fresh = self::fresh($session);
        $fresh->showModal($fresh->getDocument()->getElementById('d'));
        $fresh->focus($fresh->getDocument()->getElementById('c'));
        $this->assertEquals(self::paint($fresh), self::paint($session));
        $session->close($dialog);
        $this->assertFalse($dialog->hasAttribute('open'));
        $this->assertSame('opener', $session->getFocusedElement()?->getAttribute('id'));
        $session->activate($document->getElementById('out'));
        $this->assertSame(1, $outsideClicks);
    }

    #[DataProvider('provideContentOutsideAModalDialog')]
    public function testInsertedContentOutsideAModalDialogRemainsInert(string $body, string $slot, string $html)
    {
        $session = self::session($body);
        $document = $session->getDocument();
        $dialog = $document->getElementById('d');
        $session->showModal($dialog);
        $document->getElementById($slot)->innerHTML = $html;
        $session->render();
        $outsideClicks = 0;
        $session->on('click', static function () use (&$outsideClicks): void { ++$outsideClicks; }, $document->getElementById('y'));
        $session->activate($document->getElementById('y'));
        $this->assertSame(0, $outsideClicks);
        $session->focus($document->getElementById('c'));
        $order = [];
        for ($i = 0; $i < 3; ++$i) {
            $session->focusNext();
            $order[] = $session->getFocusedElement()?->getAttribute('id');
        }
        $this->assertSame(['c', 'c', 'c'], $order);
        $session->close($dialog);
        $session->activate($document->getElementById('y'));
        $this->assertSame(1, $outsideClicks);
    }

    #[DataProvider('provideLinksOfTextBuiltAgain')]
    public function testUnchangedLinkFocusSurvivesNativeInlineReplacement(string $slot, string $html)
    {
        $session = self::session('<button id="a">A</button><div><a href="#1">one</a> <a href="#2">two</a> '.$slot.' <a href="#3">three</a></div><button id="z">Z</button>');
        $document = $session->getDocument();
        $link = $document->querySelector('a[href="#2"]');
        $session->focus($link);
        $events = 0;
        $session->on('focus', static function () use (&$events): void { ++$events; });
        $document->getElementById('slot')->innerHTML = $html;
        $session->render();
        $this->assertSame($link, $session->getFocusedElement());
        $this->assertSame('#2', $session->getFocusedElement()->getAttribute('href'));
        $this->assertSame(0, $events);
    }

    #[DataProvider('provideLinksBecomingCards')]
    public function testLinkFocusSurvivesInlineContentBecomingBlockContent(string $body, int $link, string $href)
    {
        $session = self::session('<button id="a">A</button>'.$body.'<button id="z">Z</button>');
        $document = $session->getDocument();
        $target = $document->querySelectorAll('a')[$link];
        $session->focus($target);
        $events = 0;
        $session->on('focus', static function () use (&$events): void { ++$events; });
        $document->getElementById('slot')->innerHTML = '<div>block</div>';
        $session->render();
        $this->assertSame($target, $session->getFocusedElement());
        $this->assertSame($href, $session->getFocusedElement()->getAttribute('href'));
        $this->assertSame(0, $events);
    }

    public function testOutsideTabIndexFocusSurvivesAStyleSplice()
    {
        $session = self::session('<p>one <em>two</em></p><div id="f" tabindex="0">focus me</div><div id="slot"></div>');
        $document = $session->getDocument();
        $target = $document->getElementById('f');
        $session->focus($target);
        $document->getElementById('slot')->innerHTML = '<style>em { display:block }</style>';
        $session->render();
        $this->assertNotNull($session->getFocusedElement());
        $this->assertSame($target, $session->getFocusedElement());
    }

    #[DataProvider('provideFocusablesBuiltAgainForAStyle')]
    public function testFocusedNativeControlsStayInTheTabOrderAfterStyleChanges(string $body, string $css)
    {
        $session = self::session('<button id="a">A</button>'.$body.'<p>after</p><div id="slot"></div><button id="z">Z</button>');
        $document = $session->getDocument();
        $owner = $document->getElementById('f');
        $target = match ($owner->localName) {
            'details' => $owner->querySelector('summary'),
            'p' => $owner->querySelector('a'),
            default => $owner,
        };
        $session->focus($target);
        $this->assertNotNull($session->getFocusedElement());
        $document->getElementById('slot')->innerHTML = '<style>'.$css.'</style>';
        $session->render();
        $this->assertSame($target, $session->getFocusedElement());
        $this->assertTrue($session->containsElement($target));
        $session->focusNext();
        $this->assertSame('z', $session->getFocusedElement()?->getAttribute('id'));
    }

    public function testFragmentTargetStaysTheSameNativeElementAfterStyleChanges()
    {
        $session = self::session('<p>one <em>two</em></p><h2 id="t">target</h2><div id="slot"></div>');
        $document = $session->getDocument();
        $this->assertTrue($session->navigate('#t'));
        $target = $document->getElementById('t');
        $document->getElementById('slot')->innerHTML = '<style>em { display:block }</style>';
        $session->render();
        $this->assertSame($target, $session->getTarget());
        $style = $document->createElement('style');
        $style->textContent = ':target { color:red }';
        $document->head->appendChild($style);
        $this->assertSame('red', $session->render()->getComputedStyle($target)['color']);
    }

    public function testNamedAccordionMembershipTracksOnlyCurrentNativeNodes()
    {
        $details = static fn (string $id, bool $open = false) => '<details name="x" id="'.$id.'"'.($open ? ' open' : '').'><summary id="s'.$id.'">'.$id.'</summary><p>content</p></details>';
        $session = self::session($details('a', true).'<div id="slot">'.$details('r', true).'</div>'.$details('b').'<div id="slot2">'.$details('g').'</div>');
        $document = $session->getDocument();
        $this->assertFalse($document->getElementById('r')->hasAttribute('open'), 'One open at most.');
        $a = $document->getElementById('a');
        $document->getElementById('sa')->innerHTML = 'A';
        $session->render();
        $this->assertSame($a, $document->getElementById('a'));
        $this->assertTrue($a->hasAttribute('open'));
        $b = $document->getElementById('b');
        $session->activate($document->getElementById('sb'));
        $this->assertFalse($a->hasAttribute('open'));
        $session->activate($document->getElementById('sa'));
        $this->assertTrue($a->hasAttribute('open'), 'The retained native node is still the live control.');
        $this->assertFalse($b->hasAttribute('open'));
        $session->activate($document->getElementById('sa'));
        $this->assertFalse($a->hasAttribute('open'));
        $session->activate($document->getElementById('sb'));
        $gone = $document->getElementById('g');
        $document->getElementById('slot2')->innerHTML = '<p>none</p>';
        $this->assertNull($session->activate($gone));
        $this->assertTrue($b->hasAttribute('open'));
        $old = $document->getElementById('r');
        $session->activate($document->getElementById('sr'));
        $this->assertFalse($b->hasAttribute('open'));
        $document->getElementById('slot')->innerHTML = $details('n', true);
        $session->render();
        $n = $document->getElementById('n');
        $this->assertTrue($n->hasAttribute('open'));
        $this->assertNull($session->activate($old));
        $this->assertTrue($n->hasAttribute('open'));
        $session->activate($document->getElementById('sb'));
        $this->assertFalse($n->hasAttribute('open'));
        $document->getElementById('slot')->innerHTML = $details('m', true);
        $session->render();
        $this->assertFalse($document->getElementById('m')->hasAttribute('open'));
    }

    public function testInlineScrollContainerKeepsItsOffsetAndNativeIdentity()
    {
        $body = '<style>#box { display:inline-block;overflow:auto;max-height:3lh;width:12ch;vertical-align:top;scrollbar-width:none } p { margin:0;line-height:16px }</style><p>text <span id="box">0<br>1<br>2<br>3<br>4 <span id="slot">x</span></span> after</p>';
        $session = self::session($body);
        $document = $session->getDocument();
        $box = $document->getElementById('box');
        $this->assertSame(48.0, $session->render()->getScrollGeometry($box)->port->height);
        $session->scroll($box, 0, 32);
        $this->assertSame(32.0, $session->render()->getScrollGeometry($box)->offsetY);
        $document->getElementById('slot')->innerHTML = '<div>block</div>';
        $session->render();
        $this->assertSame($box, $document->getElementById('box'));
        $this->assertSame(32.0, $session->render()->getScrollGeometry($box)->offsetY);
    }

    public function testScrollOffsetSurvivesReplacingTheWholeFormContent()
    {
        $lines = '<p>0</p><p>1</p><p>2</p><p>3</p><p>4</p><p>5</p>';
        $session = self::session('<style>#f {overflow:auto;max-height:3lh;line-height:16px;scrollbar-width:none} p {margin:0}</style><form id="f">'.$lines.'</form>');
        $form = $session->getDocument()->getElementById('f');
        $this->assertSame(48.0, $session->render()->getScrollGeometry($form)->port->height);
        $session->scroll($form, 0, 32);
        $session->render();
        $form->innerHTML = $lines;
        $this->assertSame($form, $session->getDocument()->getElementById('f'));
        $this->assertSame(32.0, $session->render()->getScrollGeometry($form)->offsetY);
    }

    public function testScrollStateIsIndependentAndDoesNotKeepAReleasedSessionAlive()
    {
        $body = '<style>.box {overflow:auto;max-height:2lh;line-height:16px;scrollbar-width:none} p {margin:0}</style><p>line <span id="slot">x</span></p><div class="box" id="box"><p>0</p><p>1</p><p>2</p><p>3</p></div>';
        $a = self::session($body);
        $b = self::session($body);
        $boxA = $a->getDocument()->getElementById('box');
        $this->assertSame(32.0, $a->render()->getScrollGeometry($boxA)->port->height);
        $a->scroll($boxA, 0, 32);
        $this->assertSame(32.0, $a->render()->getScrollGeometry($boxA)->offsetY);
        $b->getDocument()->getElementById('slot')->innerHTML = '<style>* {float:none}</style>';
        $boxB = $b->getDocument()->getElementById('box');
        $this->assertSame(0.0, $b->render()->getScrollGeometry($boxB)->offsetY);
        $this->assertSame(32.0, $a->render()->getScrollGeometry($boxA)->offsetY);
        $sessionReference = \WeakReference::create($a);
        $boxReference = \WeakReference::create($boxA);
        unset($a, $boxA);
        gc_collect_cycles();
        $this->assertNull($sessionReference->get());
        $this->assertNull($boxReference->get());
    }

    public function testInlineFormattingKeepsTheOldFrameAndMountsTheNewFrame()
    {
        $frame = static fn (string $id) => '<iframe srcdoc="&lt;button id=&quot;'.$id.'1&quot; tabindex=&quot;-1&quot;&gt;x&lt;/button&gt;&lt;button id=&quot;'.$id.'2&quot;&gt;y&lt;/button&gt;"></iframe>';
        $session = self::session('<style>div:has(b) > p {display:inline}</style><div><p>text '.$frame('old').'</p> <span id="slot">x</span></div>');
        $document = $session->getDocument();
        $old = $document->querySelector('iframe');
        $oldSession = $session->getEmbeddedSession($old);
        $document->getElementById('slot')->innerHTML = '<b>b</b><div>'.$frame('new').'</div>';
        $session->render();
        $frames = $document->querySelectorAll('iframe');
        $this->assertSame(2, $frames->length);
        $this->assertSame($old, $frames[0]);
        $this->assertSame($oldSession, $session->getEmbeddedSession($old));
        $this->assertNotSame($oldSession, $session->getEmbeddedSession($frames[1]));
        $session->focus(null);
        $order = [];
        for ($i = 0; $i < 2; ++$i) {
            $session->focusNext();
            $order[] = $session->getFocusedSession()->getFocusedElement()?->getAttribute('id');
        }
        $this->assertSame(['old2', 'new2'], $order);
    }

    public function testPopoverKeepsItsActualButtonAnchorAcrossAnUnrelatedStyleMutation()
    {
        $session = self::session('<style>[popover] {position-area:bottom span-right;margin:0}</style><div style="padding-left:8ch"><button id="b" popovertarget="m">Tools</button></div><div popover id="m">One</div><p>one <em>two</em></p><div id="slot"></div>');
        $document = $session->getDocument();
        $session->activate($document->getElementById('b'));
        $popover = $document->getElementById('m');
        $before = $session->render()->getBounds($popover)[0];
        $this->assertSame(72.0, $before->x);
        $this->assertSame($session->render()->getBounds($document->getElementById('b'))[0]->x, $before->x);
        $document->getElementById('slot')->innerHTML = '<style>em {display:block}</style>';
        $this->assertSame($popover, $document->getElementById('m'));
        $this->assertEquals($before, $session->render()->getBounds($popover)[0]);
    }

    public function testPopoverTracksItsNamedNativeAnchorAfterTheAnchorChangesLayout()
    {
        $session = self::session('<style>[popover] {position-area:bottom span-right;position-anchor:--inv;margin:0}.lead {anchor-name:--inv;margin-left:10ch}</style><p>top</p><div><p class="lead" id="inv">invoker <b>here</b></p></div><div popover id="m">One</div><div id="slot"></div>');
        $document = $session->getDocument();
        $popover = $document->getElementById('m');
        $invoker = $document->getElementById('inv');
        $session->showPopover($popover);
        $document->getElementById('slot')->innerHTML = '<style>.lead {display:flex;margin-left:20ch}</style><p>moved down</p>';
        $actual = $session->render()->getBounds($popover)[0];
        $this->assertSame($popover, $document->getElementById('m'));
        $this->assertSame($invoker, $document->getElementById('inv'));
        $fresh = self::fresh($session);
        $fresh->showPopover($fresh->getDocument()->getElementById('m'));
        $this->assertEquals($fresh->render()->getBounds($fresh->getDocument()->getElementById('m'))[0], $actual);
        $this->assertSame($session->render()->getBounds($invoker)[0]->x, $actual->x);
    }

    public function testPopoverTracksTheHeightOfItsRetainedNamedAnchorAfterInnerHtmlChanges()
    {
        $session = self::session('<style>[popover] {position-area:bottom span-right;position-anchor:--inv;margin:0} p {margin:0} #inv {anchor-name:--inv}</style><p id="inv">invoker <span id="slot">x</span></p><div popover id="m">One</div><p>after</p>');
        $document = $session->getDocument();
        $popover = $document->getElementById('m');
        $invoker = $document->getElementById('inv');
        $session->showPopover($popover);
        $document->getElementById('slot')->innerHTML = '<b>bold</b><br>second line';
        $result = $session->render();
        $this->assertSame($popover, $document->getElementById('m'));
        $this->assertSame($invoker, $document->getElementById('inv'));
        $anchor = $result->getBounds($invoker)[0];
        $this->assertSame($anchor->y + $anchor->height, $result->getBounds($popover)[0]->y);
        $fresh = self::fresh($session);
        $fresh->showPopover($fresh->getDocument()->getElementById('m'));
        $this->assertEquals($fresh->render()->getBounds($fresh->getDocument()->getElementById('m')), $result->getBounds($popover));
    }

    public function testAnOpenPopoverKeepsNativeIdentityWhenItsInlineContentBecomesBlockContent()
    {
        $session = self::session('<style>[popover] {position-area:bottom span-right;margin:0} p {margin:0}</style><p style="padding-left:6ch"><button id="b" popovertarget="m">open</button></p><div>line <span popover id="m">pop <span id="slot">x</span></span> after</div>');
        $document = $session->getDocument();
        $session->activate($document->getElementById('b'));
        $popover = $document->getElementById('m');
        $document->getElementById('slot')->innerHTML = '<div>block</div>';
        $result = $session->render();
        $this->assertSame($popover, $document->getElementById('m'));
        $this->assertNotSame([], $session->render()->getBounds($popover));
        $fresh = self::fresh($session);
        $fresh->activate($fresh->getDocument()->getElementById('b'));
        $this->assertEquals($fresh->render()->getDisplayList()->getOperations(), $result->getDisplayList()->getOperations());
        $session->hidePopover($popover);
        $this->assertSame([], $session->render()->getBounds($popover));
    }

    public function testAnInterestPopoverClosesAfterFocusLeavesItsRetainedInvoker()
    {
        $session = self::session('<p><button id="save" interestfor="tip">Save</button> <input id="field" aria-label="f"></p><div popover="hint" id="tip">Saves</div><p>one <em>two</em></p><div id="slot"></div>');
        $document = $session->getDocument();
        $popover = $document->getElementById('tip');
        $session->focus($document->getElementById('save'));
        $this->assertNotSame([], $session->render()->getBounds($popover));
        $document->getElementById('slot')->innerHTML = '<style>em {display:block}</style>';
        $session->render();
        $this->assertNotSame([], $session->render()->getBounds($popover));
        $session->focus($document->getElementById('field'));
        $this->assertSame([], $session->render()->getBounds($popover));
    }

    #[DataProvider('provideTargetTexts')]
    public function testTargetTextKeepsItsNativeSourceAcrossAnUnrelatedInnerHtmlMutation(string $body, string $id, string $html, string $fragment)
    {
        $session = self::session($body);
        $this->assertTrue($session->navigate($fragment));
        $session->getDocument()->getElementById($id)->innerHTML = $html;
        $fresh = self::fresh($session);
        $this->assertTrue($fresh->navigate($fragment));
        $this->assertSame(self::paint($fresh), self::paint($session));
        $this->assertNotSame(self::paint(self::fresh($session)), self::paint($session));
    }

    #[DataProvider('provideTargetTextsAroundOtherNodes')]
    public function testTargetTextUsesTheSameActualTextBlockAsAFreshSession(string $body, string $html, string $fragment, string $wholeFragment)
    {
        $session = self::session('<style>::target-text {background:yellow;color:black}</style>'.$body);
        $this->assertTrue($session->navigate($fragment));
        $session->getDocument()->getElementById('slot')->innerHTML = $html;
        $fresh = self::fresh($session);
        $this->assertTrue($fresh->navigate($wholeFragment));
        $this->assertSame(self::paint($fresh), self::paint($session));
        $this->assertNotSame(self::paint(self::fresh($session)), self::paint($session));
    }

    public function testReplacingTheMatchedNativeTextDropsItsTargetRangeWithoutClosingAPopover()
    {
        $session = self::session('<style>::target-text {background:yellow;color:black}</style><div id="m" popover>pop</div><div id="slot">same text</div>');
        $popover = $session->getDocument()->getElementById('m');
        $session->showPopover($popover);
        $this->assertTrue($session->navigate(':~:text=same'));
        $session->getDocument()->getElementById('slot')->innerHTML = '<style>p {color:red}</style>same other';
        $this->assertNotSame([], $session->render()->getBounds($popover));
        $fresh = self::fresh($session);
        $fresh->showPopover($fresh->getDocument()->getElementById('m'));
        $this->assertSame(self::paint($fresh), self::paint($session));
    }

    public function testIdenticalReplacementTextDoesNotKeepTheRemovedNodesTargetRange()
    {
        $session = self::session('<style>::target-text {background:yellow;color:black}</style><p>keep</p><div id="slot"><p>gone</p></div>');
        $this->assertTrue($session->navigate(':~:text=gone'));
        $session->getDocument()->getElementById('slot')->innerHTML = '<p>gone</p>';
        $this->assertSame(self::paint(self::fresh($session)), self::paint($session));
    }

    private static function session(string $body): RenderSession
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><html><body>'.$body.'</body></html>', new RenderingContext(480, 256));
        $session->render();

        return $session;
    }

    private static function fresh(RenderSession $session): RenderSession
    {
        $document = $session->getDocument()->cloneNode(true);
        self::assertInstanceOf(\Dom\HTMLDocument::class, $document);

        return new HtmlRenderer()->createSession($document, $session->getContext());
    }

    private static function paint(RenderSession $session): array
    {
        return $session->render()->getDisplayList()->getOperations();
    }

    private static function text(RenderSession $session): string
    {
        return implode('', \array_map(static fn (array $operation): string => 'text' === $operation['type'] ? $operation['text'] : '', self::paint($session)));
    }
}
