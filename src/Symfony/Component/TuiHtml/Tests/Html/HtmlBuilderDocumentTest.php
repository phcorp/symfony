<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class HtmlBuilderDocumentTest extends TestCase
{
    public function testSingleRootElement()
    {
        $view = (new HtmlBuilder())->build('<section id="main"></section>');
        $this->assertSame('section', $view->getById('main')->localName);
        $this->assertSame($view->getDocument()->body->firstElementChild, $view->getById('main'));
        $this->assertSame('main', $view->getById('main')->getAttribute('id'));
    }

    public function testHtmlAndBodyAreTheRoot()
    {
        $view = (new HtmlBuilder())->build('<p>a</p><p>b</p>');
        $this->assertSame('html', $view->getDocument()->documentElement->localName);
        $this->assertSame('body', $view->getDocument()->body->localName);
        $this->assertSame($view->getDocument()->documentElement, $view->getDocument()->body->parentElement);
        $this->assertCount(2, $view->querySelectorAll('body > p'));
        $this->assertSame('ab', self::paintedText($view));
    }

    #[DataProvider('provideContainers')]
    public function testContainers(string $tagName)
    {
        $view = (new HtmlBuilder())->build(\sprintf('<%1$s><p>a</p><p>b</p></%1$s>', $tagName));
        $container = $view->getDocument()->body->firstElementChild;
        $this->assertSame($tagName, $container->localName);
        $this->assertSame(2, $container->childElementCount);
        $this->assertSame('p', $container->firstElementChild->localName);
        $this->assertSame('p', $container->lastElementChild->localName);
        $this->assertSame('ab', self::paintedText($view));
    }

    public static function provideContainers(): iterable
    {
        foreach (['div', 'section', 'main', 'aside', 'header', 'footer', 'nav', 'article', 'form', 'fieldset', 'ul', 'ol', 'tui-column'] as $tagName) {
            yield $tagName => [$tagName];
        }
    }

    public function testHtmlAndBodyKeepTheirAttributes()
    {
        $view = (new HtmlBuilder())->build('<!DOCTYPE html><html lang="fr" class="page"><body dir="rtl"><p>x</p></body></html>');
        $this->assertSame('fr', $view->getDocument()->documentElement->getAttribute('lang'));
        $this->assertSame('page', $view->getDocument()->documentElement->getAttribute('class'));
        $this->assertSame('rtl', $view->getDocument()->body->getAttribute('dir'));
        $this->assertSame('x', self::paintedText($view));
    }

    public function testFullDocument()
    {
        $view = (new HtmlBuilder())->build('<!DOCTYPE html><html><head><title>T</title><style>p { color: red }</style></head><body><p>x</p></body></html>');
        $this->assertSame('x', self::paintedText($view));
        $p = $view->querySelector('p');
        $this->assertSame('red', $view->getSession()->render()->getComputedStyle($p)['color']);
        $this->assertSame('T', $view->getDocument()->title);
    }

    public function testClassesAreKeptOnTheSourceElement()
    {
        $view = (new HtmlBuilder())->build('<p class=" a  b ">x</p>');
        $this->assertSame(' a  b ', $view->querySelector('p')->getAttribute('class'));
        $this->assertSame($view->querySelector('p'), $view->querySelector('.a.b'));
        $this->assertSame('x', self::paintedText($view));
    }

    public function testSkippedElements()
    {
        $view = (new HtmlBuilder())->build('<p>a</p><script>alert(1)</script><template><p>t</p></template><p>b</p>');
        $this->assertSame('ab', self::paintedText($view));
        $this->assertCount(2, $view->querySelectorAll('body > p'));
        $this->assertSame('alert(1)', $view->querySelector('script')->textContent);
    }

    public function testStyleElementsAndInlineStyles()
    {
        $view = (new HtmlBuilder())->build('<style>p { color: red }</style><style media="(max-width: 10)">p { font-weight: bold }</style><p>a</p><p style="color: blue">b</p>');
        [$a, $b] = $view->querySelectorAll('p');
        $result = $view->getSession()->render();
        $this->assertSame('red', $result->getComputedStyle($a)['color']);
        $this->assertSame('400', $result->getComputedStyle($a)['font-weight']);
        $this->assertSame('blue', $result->getComputedStyle($b)['color']);
    }

    #[DataProvider('provideTextContent')]
    public function testTextContentKeepsItsSourceAndPaintOrder(string $html, array $expected)
    {
        $view = (new HtmlBuilder())->build($html);
        $operations = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']));
        $rows = [];
        foreach ($operations as $operation) {
            $rows[(string) $operation['y']] = ($rows[(string) $operation['y']] ?? '').$operation['text'];
        }
        $this->assertSame($expected, array_values($rows));
    }

    public static function provideTextContent(): iterable
    {
        yield 'collapsible whitespace' => ["<p>\n  a   b\n\tc  </p>", ['a b c']];
        yield 'inline content and break' => ['<p>a <strong>b</strong> <em>c</em> <code>d</code><br>e</p>', ['a b c d', 'e']];
        yield 'preformatted whitespace' => ["<pre>\n  a\n    b\n</pre>", ['  a', '    b']];
        yield 'mixed blocks' => ['<div>text <b>x</b><p>para</p> tail </div>', ['text x', 'para', 'tail']];
        yield 'whitespace only anonymous runs' => ["<div>\n  <p>a</p>\n  </div>", ['a']];
        yield 'unknown element retains children' => ['<blink><p>a</p></blink>', ['a']];
        yield 'heading and inline content' => ['<h1>Title</h1><h6>Small</h6><p>Para</p><span>Span</span><label>Label</label>', ['Title', 'Small', 'Para', 'SpanLabel']];
    }

    public function testDateAndTimeTypesAreValidatedAgainstTheirFormat()
    {
        $view = $this->statefulBuild('<input id="d" type="date" aria-label="D" value="2026-02-30">
            <input id="e" type="date" aria-label="E" value="2026-11-05" min="2026-01-01" max="2026-06-30">
            <input id="t" type="time" aria-label="T" value="23:59">
            <input id="u" type="time" aria-label="U" value="24:00">
            <input id="l" type="datetime-local" aria-label="L" value="2026-11-05 10:30" max="2026-11-05T11:00">
            <input id="m" type="month" aria-label="M" value="2026-13">
            <input id="w" type="week" aria-label="W" value="2026-W45">
            <input id="r" type="range" aria-label="R" min="0" max="10" value="3" name="r">');
        $states = static fn (string $id) => self::states($view, $id, ['valid', 'invalid', 'in-range', 'out-of-range']);
        $this->assertSame(['valid'], $states('d'), 'An invalid default value is sanitized to the empty string.');
        $this->assertSame('', $view->getSession()->getValue($view->getById('d')));
        $view->getSession()->setValue($view->getById('d'), '2026-02-30');
        $this->assertSame('', $view->getSession()->getValue($view->getById('d')), 'February has no 30th, and a value set by the application is sanitized.');
        $this->assertSame(['valid'], $states('d'));
        $this->assertSame(['invalid', 'out-of-range'], $states('e'));
        $this->assertSame(['valid'], $states('t'));
        $this->assertSame(['valid'], $states('u'));
        $view->getSession()->setValue($view->getById('u'), '24:00');
        $this->assertSame(['valid'], $states('u'));
        $this->assertSame(['valid', 'in-range'], $states('l'), 'A space between the date and the time, like a T.');
        $this->assertSame(['valid'], $states('m'));
        $view->getSession()->setValue($view->getById('m'), '2026-13', true);
        $this->assertSame(['invalid'], $states('m'), 'Edited by the user, a malformed month is bad input.');
        $this->assertSame(['valid'], $states('w'));
        $this->assertSame('range', $view->getById('r')->getAttribute('type'));
        $this->assertSame(3.0, (float) $view->getSession()->getValue($view->getById('r')));
    }

    public function testFormControlStates()
    {
        $view = $this->statefulBuild('<form>
            <input id="a" aria-label="A" placeholder="hint" required>
            <input id="b" aria-label="B" readonly value="x">
            <input id="c" aria-label="C" disabled>
            <textarea id="d" aria-label="D"></textarea>
            <select id="e" aria-label="E"><option>o</option></select>
            <input id="f" type="checkbox" aria-label="F" required>
        </form>');
        $states = static fn (string $id) => self::states($view, $id, ['required', 'optional', 'read-write', 'read-only', 'placeholder-shown']);
        $this->assertSame(['required', 'read-write', 'placeholder-shown'], $states('a'));
        $this->assertSame(['optional', 'read-only'], $states('b'));
        $this->assertSame(['optional', 'read-only'], $states('c'));
        $this->assertSame(['optional', 'read-write'], $states('d'));
        $this->assertSame(['optional', 'read-only'], $states('e'));
        $this->assertSame(['required', 'read-only'], $states('f'));
        $input = $view->getById('b');
        $this->assertSame('input', $input->localName);
        $this->assertTrue($input->hasAttribute('readonly'));
        $this->assertSame('hint', $view->getById('a')->getAttribute('placeholder'));
    }

    public function testConstraintValidationFollowsTheValue()
    {
        $view = $this->statefulBuild('<input id="code" aria-label="Code" required pattern="[a-z]+" maxlength="4">
            <input id="age" aria-label="Age" type="number" min="1" max="9" value="12">
            <input id="mail" aria-label="Mails" type="email" multiple value="a@b.c, d@e.f">
            <input id="bad" aria-label="Bad" pattern="(" value="anything">
            <textarea id="bio" aria-label="Bio" minlength="3">ab</textarea>
            <input id="box" type="checkbox" aria-label="Box" required>');
        $states = static fn (string $id) => self::states($view, $id, ['valid', 'invalid', 'user-valid', 'user-invalid', 'in-range', 'out-of-range']);
        $this->assertSame(['invalid'], $states('code'));
        $code = $view->getById('code');
        $this->assertSame('input', $code->localName);
        $view->getSession()->setValue($code, 'a', true);
        $this->assertSame(['valid', 'user-valid'], $states('code'));
        $view->getSession()->setValue($code, 'aB', true);
        $this->assertSame(['invalid', 'user-invalid'], $states('code'), 'The whole value must match the pattern.');
        $view->getSession()->setValue($code, 'abcde');
        $this->assertSame(['valid', 'user-valid'], $states('code'), 'A value set by the application is not checked against its length.');
        $this->assertSame(['invalid', 'out-of-range'], $states('age'));
        $this->assertSame(['valid'], $states('mail'));
        $this->assertSame(['valid'], $states('bad'), 'An invalid pattern is ignored.');
        $this->assertSame(['valid'], $states('bio'), 'Length constraints apply only to values the user edited.');
        $view->getSession()->setValue($view->getById('bio'), 'ab');
        $this->assertSame(['valid'], $states('bio'), 'Nor is a value set by the application.');
        $box = $view->getById('box');
        $this->assertSame('checkbox', $box->getAttribute('type'));
        $this->assertSame(['invalid'], $states('box'));
        $view->getSession()->setChecked($box, true, true);
        $this->assertSame(['valid', 'user-valid'], $states('box'));
    }

    public function testInputValuesUseTheNativeControlState()
    {
        $view = (new HtmlBuilder())->build('<input aria-label="Name" value="Pierre">');
        $input = $view->querySelector('input');
        $this->assertSame('Pierre', $view->getSession()->getValue($input));
        $this->assertSame('Name', $input->getAttribute('aria-label'));
        $view = (new HtmlBuilder())->build('<input type="search" aria-label="q">');
        $this->assertSame('search', $view->querySelector('input')->getAttribute('type'));
        $this->assertSame('', $view->getSession()->getValue($view->querySelector('input')));
    }

    public function testTextareaPreservesRowsAndDefaultText()
    {
        $view = (new HtmlBuilder())->build("<textarea aria-label=\"Body\" rows=\"4\">\nline 1\nline 2</textarea>");
        $textarea = $view->querySelector('textarea');
        $this->assertSame("line 1\nline 2", $view->getSession()->getValue($textarea));
        $this->assertSame('4', $textarea->getAttribute('rows'));
    }

    public function testSelectOptionsKeepTheirLabelsGroupsAndValues()
    {
        $view = (new HtmlBuilder())->build(<<<'HTML'
            <select aria-label="Language" size="3">
                <option value="php" title="Hypertext Preprocessor">PHP</option>
                <optgroup label="Systems">
                    <option value="rust" selected>Rust</option>
                    <option label="Go!">Go</option>
                </optgroup>
                <option disabled>Cobol</option>
            </select>
            HTML);
        $select = $view->querySelector('select');
        $items = [];
        foreach (\Symfony\Component\HtmlRenderer\Form\SelectOptions::options($select) as $option) {
            $item = ['value' => \Symfony\Component\HtmlRenderer\Form\SelectOptions::value($option), 'label' => \Symfony\Component\HtmlRenderer\Form\SelectOptions::label($option)];
            if ($option->hasAttribute('title')) {
                $item['description'] = $option->getAttribute('title');
            }
            if ('optgroup' === $option->parentElement->localName) {
                $item['group'] = $option->parentElement->getAttribute('label');
            }
            $items[] = $item;
        }
        $this->assertSame([['value' => 'php', 'label' => 'PHP', 'description' => 'Hypertext Preprocessor'], ['value' => 'rust', 'label' => 'Rust', 'group' => 'Systems'], ['value' => 'Go', 'label' => 'Go!', 'group' => 'Systems']], $items);
        $this->assertSame(['rust'], $view->getSession()->getSelectedValues($select));
        $this->assertSame('3', $select->getAttribute('size'));
    }

    public function testSelectMultiple()
    {
        $view = (new HtmlBuilder())->build('<select multiple aria-label="L"><option selected>a</option><option>b</option><option selected>c</option></select>');
        $this->assertSame(['a', 'c'], $view->getSession()->getSelectedValues($view->querySelector('select')));
    }

    public function testUnknownInputTypeRetainsItsSourceAndUsesTheTextFallback()
    {
        $view = (new HtmlBuilder())->build('<input type="nonsense" id="pick">');
        $this->assertSame('nonsense', $view->getById('pick')->getAttribute('type'));
        $view->getSession()->setValue($view->getById('pick'), 'Fallback');
        $this->assertSame('Fallback', $view->getSession()->getValue($view->getById('pick')));
        $this->assertStringContainsString('Fallback', self::paintedText($view));
    }

    public function testDisabled()
    {
        $view = (new HtmlBuilder())->build('<input disabled aria-label="x">');
        $input = $view->querySelector('input');
        $this->assertTrue(\Symfony\Component\HtmlRenderer\Form\ControlState::isDisabled($input));
        $this->assertNull($view->getSession()->getFocusedElement());
        $this->expectException(\InvalidArgumentException::class);
        $view->getSession()->focus($input);
    }

    public function testTheIdsTheParserLeftUnmarkedAreFoundOnceTheOtherElementOfTheirIdIsRemoved()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p id="a">b</p><div><p id="a">c</p></div>', \LIBXML_NOERROR);
        $second = $document->querySelector('div p');
        // What the parser of PHP < 8.4.15 does with an id already in the document, see php/php-src#20281
        $second->setIdAttribute('id', false);
        (new HtmlBuilder())->build($document);
        $document->getElementById('a')->remove();

        $this->assertSame($second, $document->getElementById('a'));
    }

    public function testTheIdOfTheRootTheParserLeftUnmarkedIsMarked()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html id="x"><body><div id="x"></div></body></html>', \LIBXML_NOERROR);
        $root = $document->documentElement;
        // What the parser of PHP < 8.4.15 does with an id already in the document, see php/php-src#20281
        $root->setIdAttribute('id', false);
        (new HtmlBuilder())->build($document);
        $document->querySelector('div')->remove();

        $this->assertSame($root, $document->getElementById('x'));
    }

    public function testDocumentsLargerThanTheLimitAreRefused()
    {
        $builder = new HtmlBuilder(null, new \Symfony\Component\HtmlRenderer\HtmlRenderer(100));
        $this->assertInstanceOf(\Symfony\Component\TuiHtml\Html\HtmlView::class, $builder->build(str_repeat('a', 100)));
        $this->expectException(\LengthException::class);
        $builder->build(str_repeat('a', 101));
    }

    public function testEscapeSequencesCannotBecomeTerminalInstructions()
    {
        $view = (new HtmlBuilder())->build("<p>\x1b[31mred\x1b]0;title\x07</p><input id=\"i\" aria-label=\"\x1b[2Jname\"><select aria-label=\"s\"><option value=\"\x1b[1mv\" title=\"\x1b[1md\">\x1b[1mo</option></select>");
        $output = implode("\n", $view->getRoot()->render(new \Symfony\Component\Tui\Render\RenderContext(80, 12)));
        $this->assertStringNotContainsString("\x1b]0;title", $output);
        $this->assertStringNotContainsString("\x1b[2J", $output);
        $this->assertStringNotContainsString("\x07", $output);
        $this->assertStringContainsString('red', \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($output));
    }

    public function testNoscriptIsDrawnWhenScriptsDoNotRun()
    {
        $html = '<html><body><p id="app">App</p><noscript><p id="fallback">No scripts</p></noscript></body></html>';
        $view = (new HtmlBuilder())->build($html);
        $this->assertNotNull($view->querySelector('#fallback'));
        $this->assertSame('AppNo scripts', self::paintedText($view));
    }

    public function testAButtonDoesNotPaintVisuallyClippedOrHiddenChildren()
    {
        $view = (new HtmlBuilder())->build('<style>.sr-only { position: absolute; clip: rect(0, 0, 0, 0) }</style><button><span class="sr-only">Close</span> × <span hidden>never</span></button>');
        $output = \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new \Symfony\Component\Tui\Render\RenderContext(20, 4))));
        $this->assertStringNotContainsString('Close', $output);
        $this->assertStringNotContainsString('never', $output);
        $this->assertStringContainsString('×', $output);
        $this->assertSame('Close', $view->querySelector('.sr-only')->textContent);
    }

    public function testListMarkers()
    {
        $view = (new HtmlBuilder())->build('<ul><li>a</li><li>b</li></ul><ol start="3"><li>c</li><li>d</li></ol><ol><li>e</li></ol>');
        $this->assertSame('• a• b3. c4. d1. e', self::paintedText($view));
    }

    public function testTextWithControlsRetainsSourceOrder()
    {
        $view = (new HtmlBuilder())->build('<label>Name <input aria-label="n"></label>');
        $operations = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']));
        $this->assertSame('Name', $operations[0]['text']);
        $this->assertSame('Name ', $view->querySelector('label')->firstChild->textContent);
        $this->assertSame('input', $view->querySelector('label')->lastChild->localName);
    }

    public function testHorizontalRulePaintsItsBorder()
    {
        $view = (new HtmlBuilder())->build('<hr>');
        $operations = $view->getSession()->render()->getDisplayList()->getOperations();
        $this->assertContains('border', array_column($operations, 'type'));
        $this->assertSame('hr', $view->getDocument()->body->firstElementChild->localName);
    }

    public function testAttributesAreKeptForSelectors()
    {
        $view = (new HtmlBuilder())->build('<p data-kind="note" role="note" lang="fr" dir="rtl" aria-invalid="true">x</p>');
        $p = $view->querySelector('p');
        $attributes = [];
        foreach ($p->attributes as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }
        $this->assertSame(['data-kind' => 'note', 'role' => 'note', 'lang' => 'fr', 'dir' => 'rtl', 'aria-invalid' => 'true'], $attributes);
        $this->assertSame($p, $view->querySelector('[data-kind="note"][role="note"][lang="fr"][dir="rtl"][aria-invalid="true"]'));
    }

    public function testCustomElementUsesExplicitNativeContentWithoutLosingSourceAttributes()
    {
        $view = (new HtmlBuilder())->build('<app-badge label="new" class="hot"></app-badge>');
        $badge = $view->querySelector('app-badge');
        $widget = new \Symfony\Component\Tui\Widget\TextWidget('['.$badge->getAttribute('label').']');
        $view->getNativeContentRegistry()->register($badge, $widget);
        $output = implode('', $view->getRoot()->render(new \Symfony\Component\Tui\Render\RenderContext(20, 4)));
        $this->assertStringContainsString('[new]', \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($output));
        $this->assertSame('hot', $badge->getAttribute('class'));
        $this->assertSame('app-badge', $badge->localName);
        $this->assertSame($widget, $view->getNativeContentRegistry()->getWidget($badge));
    }

    private function statefulBuild(string $html): \Symfony\Component\TuiHtml\Html\HtmlView
    {
        $sheet = '';
        foreach (['valid', 'invalid', 'user-valid', 'user-invalid', 'in-range', 'out-of-range', 'required', 'optional', 'read-write', 'read-only', 'placeholder-shown'] as $state) {
            $sheet .= '*{--test-'.$state.':no}:'.$state.'{--test-'.$state.':yes}';
        }

        return (new HtmlBuilder(new \Symfony\Component\HtmlRenderer\RenderingContext(640, 384, null, null, null, null, [], $sheet)))->build($html);
    }

    private static function states(\Symfony\Component\TuiHtml\Html\HtmlView $view, string $id, array $states): array
    {
        $style = $view->getSession()->render()->getComputedStyle($view->getById($id));

        return array_values(array_filter($states, static fn (string $state) => 'yes' === ($style['--test-'.$state] ?? null)));
    }

    private static function paintedText(\Symfony\Component\TuiHtml\Html\HtmlView $view): string
    {
        $operations = $view->getSession()->render()->getDisplayList()->getOperations();

        return implode('', array_column(array_filter($operations, static fn (array $operation) => 'text' === $operation['type']), 'text'));
    }
}
