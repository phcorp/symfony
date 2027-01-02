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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class OptgroupProjectionTest extends TestCase
{
    public function testGroupsPaintHeadersAndDisabledOptionsWithoutChangingEnabledSelection()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>body{margin:0}select{font:16px/16px monospace;width:220px}</style><select size="10"><optgroup id="g" label="Compiled"><option>Rust</option><option>Go</option></optgroup><optgroup label="Disabled" disabled><option>PHP</option></optgroup><option selected>Shell</option></select>', new RenderingContext(400, 400));
        $result = $session->render();
        $texts = [];
        foreach ($result->getDisplayList() as $operation) {
            if ('text' === $operation['type']) {
                $texts[] = $operation['text'];
            }
        }
        $this->assertSame('CompiledRustGoDisabledPHPShell', implode('', $texts));
    }

    #[DataProvider('provideModes')]
    public function testGroupSourceOwnsHeaderAndChildPaint(bool $listbox)
    {
        $session = (new HtmlRenderer())->createSession(
            '<!doctype html><style>body{margin:0}select{font:16px/16px monospace;width:220px}'
            .'optgroup{padding:3px;border:2px solid blue;background:yellow;color:red;font-weight:400;'
            .'font-style:italic}option{color:green}</style><select'
            .($listbox ? ' size="10"' : '')
            .'><optgroup id="g" label="Compiled"><option>Rust</option><option>Go</option></optgroup><option selected>Shell</option></select>',
            new RenderingContext(400, 400),
        );
        $select = $session->getDocument()->querySelector('select');
        $group = $session->getDocument()->querySelector('#g');
        $rust = $group->querySelector('option');
        if (!$listbox) {
            $session->showPicker($select);
        }
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $groupBounds = $result->getBounds($group)[0];
        $rustBounds = $result->getBounds($rust)[0];
        $this->assertSame($groupBounds->x + 5, $rustBounds->x);
        $this->assertGreaterThan($groupBounds->y + 5, $rustBounds->y);
        $this->assertGreaterThan($rustBounds->height, $groupBounds->height);
        $this->assertSame($group, $result->getElementAt($groupBounds->x + 6, $groupBounds->y + 6));
        $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        if (!$listbox) {
            $this->assertSame('Shell', array_shift($texts)['text']);
        }
        $this->assertSame(['Compiled', 'Rust', 'Go', 'Shell'], array_column($texts, 'text'));
        $this->assertSame('#ff0000', $texts[0]['color']);
        $this->assertSame('#008000', $texts[1]['color']);
        $this->assertSame('400', $result->getComputedStyle($group)['font-weight']);
        $this->assertSame('Shell', $session->getValue($select));
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    #[DataProvider('provideGroups')]
    public function testEmptyHiddenAndContentsGroups(string $attributes, string $label, array $expected, bool $headerSpace)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>body{margin:0}select{font:16px/16px monospace;width:220px}</style><select size="10"><optgroup id="g" '.$attributes.' label="'.$label.'"><option id="a">A</option></optgroup><option id="b" selected>B</option></select>', new RenderingContext(400, 400));
        $result = $session->render();
        $texts = array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text');
        $this->assertSame($expected, array_values($texts));
        $a = $session->getDocument()->querySelector('#a');
        $b = $session->getDocument()->querySelector('#b');
        if ($headerSpace) {
            $this->assertGreaterThanOrEqual(16.0, $result->getBounds($a)[0]->y - $result->getBounds($session->getDocument()->querySelector('select'))[0]->y);
        } else {
            $this->assertSame([], $result->getBounds($a));
        }
        $this->assertNotEmpty($result->getBounds($b));
    }

    public function testDisabledRowsPaintButCannotBecomeSelected()
    {
        $session = (new HtmlRenderer())->createSession('<select size="8"><optgroup label="Disabled" disabled><option value="a">A</option></optgroup><optgroup label="Enabled"><option disabled value="b">B</option><option value="c" selected>C</option></optgroup></select>', new RenderingContext(400, 400));
        $select = $session->getDocument()->querySelector('select');
        $this->assertSame('c', $session->getValue($select));
        $this->assertSame(['Disabled', 'A', 'Enabled', 'B', 'C'], array_values(array_column(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text')));
        $session->select($select, ['a', 'b', 'c']);
        $this->assertSame('c', $session->getValue($select));
    }

    public function testEmptyGroupsStillReserveTheirHeaderRows()
    {
        $session = (new HtmlRenderer())->createSession('<select size="8" style="font:16px/16px monospace"><optgroup label="Empty"></optgroup><option id="a" selected>A</option><optgroup label="Last"></optgroup></select>', new RenderingContext(400, 400));
        $result = $session->render();
        $this->assertSame(['Empty', 'A', 'Last'], array_values(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text')));
        $group = $session->getDocument()->querySelector('optgroup');
        // An empty group keeps its label, a row as tall as an option's
        $this->assertSame($result->getBounds($session->getDocument()->getElementById('a'))[0]->height, $result->getBounds($group)[0]->height);
        $this->assertGreaterThan(0.0, $result->getBounds($group)[0]->height);
        $this->assertSame('700', $result->getComputedStyle($group)['font-weight']);
        $this->assertSame('400', $result->getComputedStyle($session->getDocument()->querySelector('option'))['font-weight']);
    }

    #[DataProvider('provideGroupOrder')]
    public function testDisabledRichRowsAndCheckmarksDoNotDependOnGroupDiscoveryOrder(bool $groupFirst, bool $label)
    {
        $calls = [];
        $context = new RenderingContext(400, 400, null, null, null, null, [], null, [], null, static function (\Dom\Element $element) use (&$calls) {
            if ('rich' === $element->id) {
                $calls[] = $element;
            }

            return null;
        });
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>option{counter-increment:n}option::checkmark{content:counter(n) ":";visibility:visible}span{color:red}</style><select size="8"></select>', $context);
        $document = $session->getDocument();
        $select = $document->querySelector('select');
        $plain = $document->createElement('option');
        $plain->textContent = 'Plain';
        $group = $document->createElement('optgroup');
        $group->setAttribute('label', 'Group');
        $option = $document->createElement('option');
        $option->setAttribute('disabled', '');
        if ($label) {
            $option->setAttribute('label', 'Label');
        }
        $span = $document->createElement('span');
        $span->id = 'rich';
        $span->textContent = 'Rich';
        $option->append($span);
        $group->append($option);
        $select->append(...($groupFirst ? [$group, $plain] : [$plain, $group]));
        $source = $document->saveHtml();
        $result = $session->render();
        $this->assertNotEmpty($result->getBounds($option, 'checkmark'));
        $texts = array_values(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text'));
        $this->assertContains($groupFirst ? '1:' : '2:', $texts);
        $this->assertContains($label ? 'Label' : 'Rich', $texts);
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

    public static function provideGroupOrder(): iterable
    {
        yield 'plain first rich' => [false, false];
        yield 'plain first label' => [false, true];
        yield 'group first rich' => [true, false];
        yield 'group first label' => [true, true];
    }

    public static function provideModes(): iterable
    {
        yield 'listbox' => [true];
        yield 'picker' => [false];
    }

    public static function provideGroups(): iterable
    {
        yield 'empty label' => ['', '', ['A', 'B'], true];
        yield 'contents' => ['style="display:contents"', 'Contents', ['Contents', 'A', 'B'], true];
        yield 'hidden' => ['hidden', 'Hidden', ['B'], false];
        yield 'none' => ['style="display:none"', 'Hidden', ['B'], false];
    }
}
