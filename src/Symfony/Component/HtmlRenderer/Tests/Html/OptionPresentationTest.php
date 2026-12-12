<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class OptionPresentationTest extends TestCase
{
    #[DataProvider('provideModes')]
    public function testPreservedNativeOptionChildrenPaintTheirOwnStyle(bool $listbox)
    {
        [$session, $select, $option, $span] = $this->richOption($listbox);
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $red = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'down' === $operation['text'] && 'red' === $operation['color']));
        self::assertCount(1, $red);
        $bounds = $result->getBounds($span)[0];
        self::assertSame($span, $result->hitTest($bounds->x + 1, $bounds->y + 1));
        self::assertSame($span, $option->querySelector('span'));
        self::assertSame('Boston down', $session->getValue($select));
        self::assertSame($source, $session->getDocument()->saveHtml());
    }

    #[DataProvider('provideModes')]
    public function testExplicitOptionLabelWinsOverItsRichNativeBody(bool $listbox)
    {
        [$session, $select, $option, $span] = $this->richOption($listbox);
        $option->setAttribute('label', 'Label');
        $texts = $this->texts($session->render());
        self::assertContains('Label', $texts);
        self::assertNotContains('down', $texts);
        self::assertSame('Boston down', $session->getValue($select));
        self::assertSame($span, $option->querySelector('span'));
    }

    #[DataProvider('provideModes')]
    public function testAuthoredCheckmarksFollowLiveSelectionWithoutChangingDefaults(bool $listbox)
    {
        $session = new HtmlRenderer()->createSession('<style>select,select::picker(select){appearance:base-select}option::checkmark{content:"*"}</style><select'.($listbox ? ' size="3"' : '').'><option value="a">a</option><option value="b" selected>b</option></select>', new RenderingContext(320, 240));
        $select = $session->getDocument()->querySelector('select');
        [$a, $b] = iterator_to_array($select->querySelectorAll('option'));
        if (!$listbox) {
            $session->showPicker($select);
        }
        $source = $session->getDocument()->saveHtml();
        self::assertNotEmpty($session->render()->getBounds($a, 'checkmark'));
        self::assertNotEmpty($session->render()->getBounds($b, 'checkmark'));
        $marks = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && '*' === $operation['text']));
        self::assertCount(1, $marks);
        self::assertSame($session->render()->getBounds($b, 'checkmark')[0]->y, $marks[0]['y']);
        $session->select($select, ['a']);
        self::assertNotEmpty($session->render()->getBounds($a, 'checkmark'));
        self::assertNotEmpty($session->render()->getBounds($b, 'checkmark'), 'A hidden mark retains its advance after its live selected state becomes false.');
        $marks = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && '*' === $operation['text']));
        self::assertCount(1, $marks);
        self::assertSame($session->render()->getBounds($a, 'checkmark')[0]->y, $marks[0]['y']);
        self::assertTrue($b->hasAttribute('selected'));
        self::assertSame($source, $session->getDocument()->saveHtml());
    }

    #[DataProvider('provideModes')]
    public function testFirstOptionDefaultSelectionAndNoneContent(bool $listbox)
    {
        $session = new HtmlRenderer()->createSession('<style>option::checkmark{content:"*"}option.none::checkmark{content:none}</style><select'.($listbox ? ' size="3"' : '').'><option value="a">a</option><option class="none" value="b">b</option></select>', new RenderingContext(320, 240));
        $select = $session->getDocument()->querySelector('select');
        [$a, $b] = iterator_to_array($select->querySelectorAll('option'));
        if (!$listbox) {
            $session->showPicker($select);
        }
        self::assertNotEmpty($session->render()->getBounds($a, 'checkmark'));
        $session->select($select, ['b']);
        self::assertNotEmpty($session->render()->getBounds($a, 'checkmark'));
        self::assertSame([], $session->render()->getBounds($b, 'checkmark'));
        self::assertNotContains('*', $this->texts($session->render()));
    }

    #[DataProvider('provideModes')]
    public function testRichOptionWithinAnOptgroupUsesTheNativeSource(bool $listbox)
    {
        [$session, $select, $option, $span] = $this->richOption($listbox, true);
        $source = $session->getDocument()->saveHtml();
        self::assertNotEmpty($session->render()->getBounds($span));
        self::assertSame($option, $span->parentElement);
        self::assertSame('optgroup', $option->parentElement->localName);
        self::assertSame('Boston down', $session->getValue($select));
        self::assertSame($source, $session->getDocument()->saveHtml());
    }

    #[DataProvider('provideModes')]
    public function testDisabledRowsPaintWhileHiddenAndDisplayNoneOptionsStayExcluded(bool $listbox)
    {
        $session = new HtmlRenderer()->createSession('<style>option::checkmark{content:"*"}.gone{display:none}</style><select'.($listbox ? ' size="4"' : '').'><option value="a">a</option><option hidden>Hidden</option><option disabled>Disabled</option><option class="gone">Gone</option></select>', new RenderingContext(320, 240));
        $select = $session->getDocument()->querySelector('select');
        if (!$listbox) {
            $session->showPicker($select);
        }
        $texts = $this->texts($session->render());
        foreach (['Hidden', 'Gone'] as $excluded) {
            self::assertNotContains($excluded, $texts);
        }
        self::assertContains('Disabled', $texts);
        $disabled = $select->querySelector('option[disabled]');
        self::assertNotEmpty($session->render()->getBounds($disabled));
        self::assertNotEmpty($session->render()->getBounds($disabled, 'checkmark'));
        self::assertSame($listbox ? '' : 'a', $session->getValue($select));
    }

    #[DataProvider('provideModes')]
    public function testCheckmarkCountersUseEachOptionScope(bool $listbox)
    {
        $html = '<style>select{counter-reset:n}option{counter-increment:n}option::checkmark{content:counter(n) ":"}</style><select'.($listbox ? ' size="3"' : '').'><option selected>a</option><option>b</option><option>c</option></select>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(320, 240));
        $select = $session->getDocument()->querySelector('select');
        if (!$listbox) {
            $session->showPicker($select);
        }
        $texts = $this->texts($session->render());
        self::assertContains('1:', $texts);
        self::assertNotContains('3:', $texts);
    }

    #[DataProvider('provideModes')]
    public function testCheckmarkQuotesPrecedeBeforeContentInTheSameSourceScope(bool $listbox)
    {
        $html = '<style>select{quotes:"[" "]" "{" "}"}option::checkmark{content:open-quote}option::before{content:close-quote}</style><select'.($listbox ? ' size="3"' : '').'><option selected></option><option></option></select>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(320, 240));
        $select = $session->getDocument()->querySelector('select');
        foreach (iterator_to_array($select->querySelectorAll('option')) as $index => $option) {
            $span = $session->getDocument()->createElement('span');
            $span->textContent = ['a', 'b'][$index];
            $option->append($span);
        }
        if (!$listbox) {
            $session->showPicker($select);
        }
        $texts = $this->texts($session->render());
        self::assertCount(1, array_filter($texts, static fn (string $text): bool => '[' === $text));
        self::assertCount(2, array_filter($texts, static fn (string $text): bool => ']' === $text));
    }

    #[DataProvider('provideVisibility')]
    public function testAuthoredVisibilityOverridesTheUncheckedDefault(bool $listbox, string $visibility, int $painted)
    {
        $session = new HtmlRenderer()->createSession('<style>option::checkmark{content:"MMM";visibility:'.$visibility.'}</style><select'.($listbox ? ' size="3"' : '').'><option selected>a</option><option>b</option></select>', new RenderingContext(320, 240));
        $select = $session->getDocument()->querySelector('select');
        if (!$listbox) {
            $session->showPicker($select);
        }
        $result = $session->render();
        self::assertCount($painted, array_filter($this->texts($result), static fn (string $text): bool => 'MMM' === $text));
        foreach ($select->querySelectorAll('option') as $option) {
            self::assertSame(24.0, $result->getBounds($option, 'checkmark')[0]->width);
        }
    }

    #[DataProvider('provideModes')]
    public function testDisplayNoneMarksHaveNoGeometryOrQuoteEffects(bool $listbox)
    {
        $html = '<style>select{quotes:"[" "]"}option::checkmark{display:none;content:open-quote}option::before{content:close-quote}</style><select'.($listbox ? ' size="3"' : '').'><option selected></option></select>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(320, 240));
        $select = $session->getDocument()->querySelector('select');
        $option = $select->querySelector('option');
        $span = $session->getDocument()->createElement('span');
        $span->textContent = 'a';
        $option->append($span);
        if (!$listbox) {
            $session->showPicker($select);
        }
        self::assertSame([], $session->render()->getBounds($option, 'checkmark'));
        self::assertNotContains(']', $this->texts($session->render()));
        self::assertNotContains('[', $this->texts($session->render()));
    }

    public static function provideVisibility(): iterable
    {
        foreach ([false, true] as $listbox) {
            foreach (['visible' => 2, 'inherit' => 2, 'initial' => 2, 'hidden' => 0] as $visibility => $painted) {
                yield ($listbox ? 'listbox' : 'popup').' '.$visibility => [$listbox, $visibility, $painted];
            }
        }
    }

    public function testForeignOptionNamesDoNotGenerateHtmlCheckmarks()
    {
        $session = new HtmlRenderer()->createSession('<style>option::checkmark{content:"*"}</style><select size="3"><option>a</option></select>', new RenderingContext(320, 240));
        $select = $session->getDocument()->querySelector('select');
        $foreign = $session->getDocument()->createElementNS('http://www.w3.org/2000/svg', 'option');
        $foreign->textContent = 'Foreign';
        $select->append($foreign);
        self::assertSame([], $session->render()->getBounds($foreign, 'checkmark'));
        self::assertSame('http://www.w3.org/2000/svg', $foreign->namespaceURI);
    }

    public function testCheckedMarkInheritsItsHiddenOwnerVisibility()
    {
        $session = new HtmlRenderer()->createSession('<style>option{visibility:hidden}option::checkmark{content:"*"}</style><select size="3"><option selected>a</option><option>b</option></select>', new RenderingContext(320, 240));
        $select = $session->getDocument()->querySelector('select');
        self::assertNotContains('*', $this->texts($session->render()));
        $session->getDocument()->querySelector('style')->textContent .= 'option::checkmark{visibility:visible}';
        self::assertCount(2, array_filter($this->texts($session->render()), static fn (string $text): bool => '*' === $text));
        self::assertNotContains('a', $this->texts($session->render()));
        self::assertNotContains('b', $this->texts($session->render()));
        self::assertSame('a', $session->getValue($select));
    }

    #[DataProvider('provideModes')]
    public function testPointerOnRichBodySelectsItsActualNativeOption(bool $listbox)
    {
        [$session, $select, $option, $span] = $this->richOption($listbox);
        $session->select($select, ['Paris up']);
        $targets = [];
        $changes = [];
        $session->on('click', static function ($event) use (&$targets): void { $targets[] = $event->target; });
        $session->on('change', static function ($event) use (&$changes): void { $changes[] = $event->target; });
        $source = $session->getDocument()->saveHtml();
        $bounds = $session->render()->getBounds($span)[0];
        $session->handlePointer(new PointerEvent('down', $bounds->x + 1, $bounds->y + 1));
        $session->handlePointer(new PointerEvent('up', $bounds->x + 1, $bounds->y + 1));
        self::assertSame([$span], $targets);
        self::assertSame([$select], $changes);
        self::assertSame('Boston down', $session->getValue($select));
        self::assertSame($select, $session->getFocusedElement());
        self::assertSame([], $session->render()->getBounds($select, 'picker'));
        self::assertSame($option, $span->parentElement);
        self::assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testClosedSelectKeepsItsPlainNativePresentation()
    {
        [$session, $select, $option, $span] = $this->richOption(false);
        $session->hidePicker($select);
        $operations = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        self::assertSame(['Boston down'], array_column($operations, 'text'));
        self::assertSame('#000000', $operations[0]['color']);
        self::assertSame([], $session->render()->getBounds($span));
        self::assertSame($span, $option->querySelector('span'));
    }

    public static function provideModes(): iterable
    {
        yield 'popup' => [false];
        yield 'listbox' => [true];
    }

    private function richOption(bool $listbox, bool $group = false): array
    {
        $html = '<style>select,select::picker(select){appearance:base-select}option .ko{color:red}</style><select'.($listbox ? ' size="3"' : '').'>'.($group ? '<optgroup label="Group">' : '').'<option>Paris up</option><option selected>Boston </option>'.($group ? '</optgroup>' : '').'</select>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(320, 240));
        $select = $session->getDocument()->querySelector('select');
        $option = $select->querySelector('[selected]');
        $span = $session->getDocument()->createElement('span');
        $span->className = 'ko';
        $span->textContent = 'down';
        $option->append($span);
        if (!$listbox) {
            $session->showPicker($select);
        }

        return [$session, $select, $option, $span];
    }

    private function texts($result): array
    {
        return array_values(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text'));
    }
}
