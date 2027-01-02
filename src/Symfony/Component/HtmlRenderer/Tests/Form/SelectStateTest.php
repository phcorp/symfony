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
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Form\ControlState;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class SelectStateTest extends TestCase
{
    #[DataProvider('provideInitialSelections')]
    public function testInitialSelectionAndSuccessfulValues(string $markup, array $selected, array $submitted)
    {
        $session = new HtmlRenderer()->createSession('<form>'.$markup.'</form>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $select = $document->querySelector('select');
        $source = $document->saveHtml();
        $this->assertSame($selected, $session->getSelectedValues($select));
        $this->assertSame($selected[0] ?? '', $session->getValue($select));
        $session->render();
        $this->assertSame($submitted, $session->submit($document->querySelector('form'))?->values);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideInitialSelections(): iterable
    {
        yield 'disabled selected' => ['<select name="s" required><option value="a">A</option><option value="b" selected disabled>B</option></select>', ['b'], []];
        yield 'hidden selected' => ['<select name="s"><option value="a">A</option><option value="b" hidden selected>B</option></select>', ['b'], ['s' => 'b']];
        yield 'last selected' => ['<select name="s"><option value="a" selected>A</option><option value="b" selected>B</option></select>', ['b'], ['s' => 'b']];
        yield 'empty listbox' => ['<select name="s" size="3"><option value="a">A</option><option value="b">B</option></select>', [], []];
        yield 'disabled first' => ['<select name="s"><option value="a" disabled>A</option><option value="b">B</option></select>', ['b'], ['s' => 'b']];
        yield 'hidden first' => ['<select name="s"><option value="a" hidden>A</option><option value="b">B</option></select>', ['a'], ['s' => 'a']];
        yield 'all disabled' => ['<select name="s"><option value="a" disabled>A</option></select>', [], []];
        yield 'disabled select' => ['<select name="s" disabled><option value="a">A</option></select>', ['a'], []];
        yield 'disabled fieldset' => ['<fieldset disabled><select name="s"><option value="a">A</option></select></fieldset>', ['a'], []];
        yield 'disabled group selected' => ['<select name="s"><optgroup disabled><option value="a" selected>A</option></optgroup><option value="b">B</option></select>', ['a'], []];
        yield 'multiple selected' => ['<select name="s" multiple><option value="a" selected disabled>A</option><optgroup disabled><option value="b" selected>B</option></optgroup><option value="c" selected hidden>C</option></select>', ['a', 'b', 'c'], ['s' => ['c']]];
    }

    #[DataProvider('provideRequiredSelections')]
    public function testRequiredSelectionDistinguishesThePlaceholder(string $markup, bool $valid)
    {
        $session = new HtmlRenderer()->createSession('<style>select:valid{color:green}select:invalid{color:red}</style><form>'.$markup.'</form>', new RenderingContext(400, 300));
        $select = $session->getDocument()->querySelector('select');
        $this->assertSame($valid, null !== $session->submit($session->getDocument()->querySelector('form')));
        $this->assertSame($valid ? 'green' : 'red', $session->render()->getComputedStyle($select)['color']);
    }

    public static function provideRequiredSelections(): iterable
    {
        yield ['<select required><option value="">Choose</option><option value="" selected>Empty</option></select>', true];
        yield ['<select required><optgroup><option value="" selected>Empty</option></optgroup></select>', true];
        yield ['<select required><option value="" selected>Choose</option><option value="a">A</option></select>', false];
        yield ['<select required size="2"><option value="" selected>Empty</option></select>', true];
    }

    public function testChoosingAnEmptyRealOptionClearsPlaceholderInvalidity()
    {
        $session = new HtmlRenderer()->createSession('<style>select:valid{color:green}select:invalid{color:red}</style><form><select name="s" required><option value="" disabled selected>Choose</option><option id="real" value="">Empty</option></select></form>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $select = $document->querySelector('select');
        $source = $document->saveHtml();
        $this->assertNull($session->submit($document->querySelector('form')));
        $session->showPicker($select);
        $session->activate($document->getElementById('real'));
        $this->assertSame(['s' => ''], $session->submit($document->querySelector('form'))?->values);
        $this->assertSame('green', $session->render()->getComputedStyle($select)['color']);
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideValidationCandidates')]
    public function testValidationCandidatesMatchChrome(string $markup, string $color, bool $submitted)
    {
        $session = new HtmlRenderer()->createSession('<style>input,textarea,select,button{color:black}:valid{color:green}:invalid{color:red}</style><form>'.$markup.'</form>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $control = $document->querySelector('input,textarea,select,button');
        $this->assertSame($submitted, null !== $session->submit($document->querySelector('form')));
        $this->assertSame($color, $session->render()->getComputedStyle($control)['color']);
    }

    public static function provideValidationCandidates(): iterable
    {
        yield ['<input disabled required>', 'black', true];
        yield ['<input readonly required>', 'black', true];
        yield ['<input readonly type="checkbox" required>', 'black', true];
        yield ['<input readonly type="file" required>', 'black', true];
        yield ['<input readonly type="range">', 'black', true];
        yield ['<input readonly type="color">', 'black', true];
        yield ['<input readonly type="unknown" required>', 'black', true];
        yield ['<textarea readonly required></textarea>', 'black', true];
        yield ['<select readonly required><option value="">Empty</option></select>', 'red', false];
        yield ['<input type="checkbox" required>', 'red', false];
        yield ['<button>Submit</button>', 'green', true];
        yield ['<button type="button">Button</button>', 'black', true];
        yield ['<button type="reset">Reset</button>', 'black', true];
        yield ['<button disabled>Submit</button>', 'black', true];
        yield ['<input type="submit">', 'green', true];
        yield ['<input type="submit" readonly>', 'black', true];
        yield ['<input type="image">', 'black', true];
        yield ['<input type="hidden">', 'black', true];
    }

    public function testRetainedSelectionSurvivesDisabledAndHiddenMutations()
    {
        $session = new HtmlRenderer()->createSession('<style>option:checked{color:red}</style><form><select name="s"><option value="a">A</option><option value="b">B</option></select></form>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $select = $document->querySelector('select');
        $option = $select->querySelector('option[value="b"]');
        $session->select($select, ['b']);
        $option->setAttribute('disabled', '');
        $this->assertSame('b', $session->getValue($select));
        $this->assertSame('red', $session->render()->getComputedStyle($option)['color']);
        $this->assertSame([], $session->submit($document->querySelector('form'))?->values);
        $option->removeAttribute('disabled');
        $option->setAttribute('hidden', '');
        $this->assertSame('b', $session->getValue($select));
        $this->assertSame(['s' => 'b'], $session->submit($document->querySelector('form'))?->values);
    }

    public function testProgrammaticSelectionCanSelectDisabledOptions()
    {
        $session = new HtmlRenderer()->createSession('<form><select name="s"><option value="a">A</option><option value="b" disabled>B</option></select></form>', new RenderingContext(400, 300));
        $select = $session->getDocument()->querySelector('select');
        $session->select($select, ['b'], false);
        $this->assertSame('b', $session->getValue($select));
        $this->assertSame([], $session->submit($session->getDocument()->querySelector('form'))?->values);
        $session->select($select, ['b']);
        $this->assertSame([], $session->getSelectedValues($select));
    }

    public function testInteractiveSelectionFindsAnEnabledDuplicateValue()
    {
        $session = new HtmlRenderer()->createSession('<form><select name="s"><option value="b" disabled>Disabled</option><option value="b">Enabled</option></select></form>', new RenderingContext(400, 300));
        $select = $session->getDocument()->querySelector('select');
        $session->select($select, ['b'], false);
        $this->assertSame([], $session->submit($session->getDocument()->querySelector('form'))?->values);
        $session->select($select, ['b']);
        $this->assertSame(['s' => 'b'], $session->submit($session->getDocument()->querySelector('form'))?->values);
    }

    public function testOptgroupDisablingUpdatesOptionState()
    {
        $session = new HtmlRenderer()->createSession('<style>option:enabled{color:blue}option:disabled{color:red}</style><select size="3"><optgroup><option>A</option></optgroup></select>', new RenderingContext(400, 300));
        $group = $session->getDocument()->querySelector('optgroup');
        $option = $group->querySelector('option');
        $this->assertFalse(ControlState::isDisabled($option));
        $this->assertSame('blue', $session->render()->getComputedStyle($option)['color']);
        $group->setAttribute('disabled', '');
        $this->assertTrue(ControlState::isDisabled($option));
        $this->assertSame('red', $session->render()->getComputedStyle($option)['color']);
    }

    #[DataProvider('provideFirstKeys')]
    public function testFirstArrowFromAnEmptyListbox(string $key, string $expected)
    {
        $session = new HtmlRenderer()->createSession('<select size="3"><option value="a">A</option><option value="b">B</option></select>', new RenderingContext(400, 300));
        $select = $session->getDocument()->querySelector('select');
        $session->focus($select);
        $this->assertSame([], $session->getSelectedValues($select));
        $session->handleKey(new KeyboardEvent($key));
        $this->assertSame($expected, $session->getValue($select));
    }

    #[DataProvider('provideUnavailableSelectionKeys')]
    public function testArrowsFromUnavailableSelectedOptions(string $options, string $key, string $expected)
    {
        $session = new HtmlRenderer()->createSession('<select size="3">'.$options.'</select>', new RenderingContext(400, 300));
        $select = $session->getDocument()->querySelector('select');
        $session->focus($select);
        $session->handleKey(new KeyboardEvent($key));
        $this->assertSame($expected, $session->getValue($select));
    }

    public static function provideUnavailableSelectionKeys(): iterable
    {
        foreach (['disabled', 'hidden'] as $attribute) {
            $option = '<option value="x" selected '.$attribute.'>X</option>';
            $a = '<option value="a">A</option>';
            $b = '<option value="b">B</option>';
            yield [$option.$a.$b, 'ArrowDown', 'a'];
            yield [$option.$a.$b, 'ArrowUp', 'x'];
            yield [$a.$option.$b, 'ArrowDown', 'b'];
            yield [$a.$option.$b, 'ArrowUp', 'a'];
            yield [$a.$b.$option, 'ArrowDown', 'x'];
            yield [$a.$b.$option, 'ArrowUp', 'b'];
        }
    }

    public static function provideFirstKeys(): iterable
    {
        yield ['ArrowDown', 'a'];
        yield ['ArrowUp', 'b'];
    }
}
