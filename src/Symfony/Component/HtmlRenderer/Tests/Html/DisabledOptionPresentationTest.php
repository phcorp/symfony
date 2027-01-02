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
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DisabledOptionPresentationTest extends TestCase
{
    #[DataProvider('provideModes')]
    public function testDisabledRowsPaintWithoutBecomingEnabledChoices(bool $listbox)
    {
        $session = (new HtmlRenderer())->createSession('<form><select name="s"'.($listbox ? ' size="4"' : '').'><option value="a" selected>Alpha</option><option value="b" disabled>Beta</option><option value="c">Gamma</option></select></form>', new RenderingContext(400, 300));
        $select = $session->getDocument()->querySelector('select');
        $disabled = $select->querySelector('option[disabled]');
        if (!$listbox) {
            $session->showPicker($select);
        }
        $source = $session->getDocument()->saveHtml();
        $this->assertNotEmpty($session->render()->getBounds($disabled));
        $this->assertContains('Beta', $this->texts($session->render()));
        $this->assertSame('a', $session->getValue($select));
        $session->select($select, ['b']);
        $this->assertSame([], $session->getSelectedValues($select));
        $session->select($select, ['a']);
        $this->assertSame(['s' => 'a'], $session->submit($session->getDocument()->querySelector('form'))->values);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    #[DataProvider('provideRichRows')]
    public function testDisabledRichAndCheckmarkSourcesAreVisitedOnce(bool $listbox, bool $label)
    {
        $calls = [];
        $session = (new HtmlRenderer())->createSession(
            '<style>option{counter-increment:n}option::checkmark{content:counter(n) ":";visibility:visible}span{color:red}</style>'
            .'<select'.($listbox ? ' size="4"' : '').'><option>Plain</option><option id="disabled" disabled'.($label ? ' label="Label"' : '').'></option></select>',
            new RenderingContext(400, 300, null, null, null, null, [], null, [], null, static function (\Dom\Element $element) use (&$calls) {
                if ('rich' === $element->id) {
                    $calls[] = $element;
                }

                return null;
            }),
        );
        $document = $session->getDocument();
        $select = $document->querySelector('select');
        $option = $document->querySelector('#disabled');
        $span = $document->createElement('span');
        $span->id = 'rich';
        $span->textContent = 'Rich';
        $option->append($span);
        if (!$listbox) {
            $session->showPicker($select);
        }
        $source = $document->saveHtml();
        $result = $session->render();
        $this->assertNotEmpty($result->getBounds($option, 'checkmark'));
        $this->assertContains('2:', $this->texts($result));
        $this->assertContains($label ? 'Label' : 'Rich', $this->texts($result));
        if ($label) {
            $this->assertSame([], $result->getBounds($span));
        } else {
            $bounds = $result->getBounds($span)[0];
            $this->assertSame($span, $result->getElementAt($bounds->x + 1, $bounds->y + 1));
        }
        $this->assertSame([$span], $calls);
        $this->assertSame($span, $option->firstElementChild);
        $this->assertSame($source, $document->saveHtml());
        $session->render();
        $this->assertSame([$span], $calls);
    }

    public function testHiddenAndDisplayNoneOptionsRemainUnpainted()
    {
        $session = (new HtmlRenderer())->createSession('<select size="6"><option selected>Alpha</option><option disabled>Beta</option><option id="hidden" hidden disabled>Hidden</option><option id="none" style="display:none" disabled>None</option><optgroup hidden label="Hidden group"><option id="group" disabled>Group child</option></optgroup></select>', new RenderingContext(400, 300));
        $result = $session->render();
        $this->assertSame(['Alpha', 'Beta'], $this->texts($result));
        foreach (['hidden', 'none', 'group'] as $id) {
            $this->assertSame([], $result->getBounds($session->getDocument()->querySelector('#'.$id)));
        }
    }

    public function testAnAuthorCanShowAHiddenDisabledOptionWithoutEnablingIt()
    {
        $session = (new HtmlRenderer())->createSession('<select size="3"><option value="a" selected>Alpha</option><option value="b" hidden disabled style="display:block">Beta</option></select>', new RenderingContext(400, 300));
        $select = $session->getDocument()->querySelector('select');
        $option = $select->querySelector('option[hidden]');
        $this->assertSame(['Alpha', 'Beta'], $this->texts($session->render()));
        $this->assertNotEmpty($session->render()->getBounds($option));
        $session->select($select, ['b']);
        $this->assertSame([], $session->getSelectedValues($select));
        $this->assertTrue($option->hasAttribute('hidden'));
        $this->assertTrue($option->hasAttribute('disabled'));
    }

    public function testDisabledOrderAndGroupMutationsRetainSourceAndPaint()
    {
        $session = (new HtmlRenderer())->createSession('<select size="6"><option value="a" selected>Alpha</option><option value="b" id="beta">Beta</option></select>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $select = $document->querySelector('select');
        $beta = $document->querySelector('#beta');
        $this->assertSame(['Alpha', 'Beta'], $this->texts($session->render()));
        $beta->setAttribute('disabled', '');
        $select->prepend($beta);
        $this->assertSame(['Beta', 'Alpha'], $this->texts($session->render()));
        $group = $document->createElement('optgroup');
        $group->setAttribute('label', 'Group');
        $select->append($group);
        $group->append($beta);
        $this->assertSame(['Alpha', 'Group', 'Beta'], $this->texts($session->render()));
        $select->prepend($beta);
        $group->remove();
        $this->assertSame(['Beta', 'Alpha'], $this->texts($session->render()));
        $beta->removeAttribute('disabled');
        $this->assertSame(['Beta', 'Alpha'], $this->texts($session->render()));
        $this->assertSame('a', $session->getValue($select));
        $this->assertSame($beta, $document->querySelector('#beta'));
    }

    public function testKeyboardSkipsThePaintedDisabledChoice()
    {
        $session = (new HtmlRenderer())->createSession('<select size="4"><option value="a" selected>Alpha</option><option disabled>Beta</option><option value="c">Gamma</option></select>', new RenderingContext(400, 300));
        $select = $session->getDocument()->querySelector('select');
        $session->focus($select);
        $session->handleKey(new KeyboardEvent('ArrowDown'));
        $this->assertSame('c', $session->getValue($select));
        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $this->texts($session->render()));
    }

    public function testClosedDisabledChoiceRemainsOutsideTheFieldLabel()
    {
        $session = (new HtmlRenderer())->createSession('<select><option selected>Alpha</option><option id="beta" disabled>Beta</option></select>', new RenderingContext(400, 300));
        $this->assertSame(['Alpha'], $this->texts($session->render()));
        $this->assertSame([], $session->render()->getBounds($session->getDocument()->querySelector('#beta')));
    }

    #[DataProvider('provideOwnership')]
    public function testPaintRowsUseTheirActualNativeSelectScope(string $wrapper, bool $foreign, bool $visible)
    {
        $session = (new HtmlRenderer())->createSession('<select size="8"><option selected>Alpha</option></select>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $select = $document->querySelector('select');
        if ('option' === $wrapper) {
            $row = $document->createElementNS('urn:foreign', 'option');
            $row->textContent = 'Foreign';
            $select->append($row);
        } else {
            $container = $foreign ? $document->createElementNS('urn:foreign', $wrapper) : $document->createElement(\in_array($wrapper, ['hidden-div', 'shown-div'], true) ? 'div' : $wrapper);
            $container->setAttribute('label', 'Group');
            if (\in_array($wrapper, ['hidden-div', 'shown-div'], true)) {
                $container->setAttribute('hidden', '');
                $container->setAttribute('style', 'display:'.('shown-div' === $wrapper ? 'block' : 'none'));
            }
            if ('select' === $wrapper) {
                $container->setAttribute('size', '3');
            }
            $row = $document->createElement('option');
            $row->textContent = 'Beta';
            $container->append($row);
            $select->append($container);
        }
        $source = $document->saveHtml();
        $result = $session->render();
        $this->assertSame($visible ? ['Alpha', 'Beta'] : ['Alpha'], $this->texts($result));
        if ($visible) {
            $this->assertNotEmpty($result->getBounds($row));
        } else {
            $this->assertSame([], $result->getBounds($row));
        }
        $this->assertSame($source, $document->saveHtml());
    }

    public function testForeignSelectDoesNotAcquireNativeOptionRows()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        $select = $document->createElementNS('urn:foreign', 'select');
        $select->setAttribute('size', '3');
        $option = $document->createElement('option');
        $option->textContent = 'Foreign owner';
        $select->append($option);
        $document->body->append($select);
        $this->assertSame([], $session->render()->getBounds($option));
        $this->assertNotContains('Foreign owner', $this->texts($session->render()));
        $this->assertSame($select, $option->parentElement);
    }

    public static function provideOwnership(): iterable
    {
        yield 'foreign option' => ['option', true, false];
        yield 'foreign group' => ['optgroup', true, false];
        yield 'nested select' => ['select', false, false];
        yield 'native wrapper' => ['div', false, true];
        yield 'hidden wrapper' => ['hidden-div', false, false];
        yield 'author visible wrapper' => ['shown-div', false, true];
    }

    public static function provideModes(): iterable
    {
        yield 'listbox' => [true];
        yield 'picker' => [false];
    }

    public static function provideRichRows(): iterable
    {
        foreach (self::provideModes() as $name => [$mode]) {
            yield $name.' rich' => [$mode, false];
            yield $name.' label' => [$mode, true];
        }
    }

    private function texts(\Symfony\Component\HtmlRenderer\RenderingResult $result): array
    {
        return array_values(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text'));
    }
}
