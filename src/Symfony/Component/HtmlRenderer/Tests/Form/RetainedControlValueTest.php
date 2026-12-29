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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedControlValueTest extends TestCase
{
    public function testInputValuesAndSearchControlsUseNativeOwners()
    {
        $renderer = new HtmlRenderer();
        $session = $renderer->createSession('<input aria-label="Name" value="Pierre">', new RenderingContext(400, 200));
        $input = $session->getDocument()->body->firstElementChild;
        $this->assertInstanceOf(\Dom\HTMLElement::class, $input);
        $this->assertSame('input', $input->localName);
        $this->assertSame('Pierre', $session->getValue($input));
        $search = $renderer->createSession('<input type="search" aria-label="q">', new RenderingContext(400, 200));
        $input = $search->getDocument()->querySelector('input');
        $source = $search->getDocument()->saveHtml();
        $this->assertSame('search', $input->getAttribute('type'));
        $search->focus($input);
        $search->handleKey(new KeyboardEvent('Text', 'query'));
        $this->assertSame($input, $search->getFocusedElement());
        $this->assertSame('query', $search->getValue($input));
        $this->assertSame($source, $search->getDocument()->saveHtml());
    }

    public function testTextareaKeepsItsParsedValueAndFourVisibleRows()
    {
        $session = new HtmlRenderer()->createSession("<textarea aria-label=\"Body\" rows=\"4\">\nline 1\nline 2</textarea>", new RenderingContext(400, 200, null, null, null, null, [], 'textarea{font:16px/16px monospace;padding:0;border:0}'));
        $textarea = $session->getDocument()->querySelector('textarea');
        $source = $session->getDocument()->saveHtml();
        $this->assertInstanceOf(\Dom\HTMLElement::class, $textarea);
        $this->assertSame("line 1\nline 2", $session->getValue($textarea));
        $this->assertSame(64., $session->render()->getBounds($textarea)[0]->height);
        $this->assertSame($textarea, $session->getDocument()->querySelector('textarea'));
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testMultipleSelectKeepsBothOriginalSelectedValues()
    {
        $session = new HtmlRenderer()->createSession('<select multiple aria-label="L"><option selected>a</option><option>b</option><option selected>c</option></select>', new RenderingContext(400, 200));
        $select = $session->getDocument()->querySelector('select');
        $source = $session->getDocument()->saveHtml();
        $this->assertSame(['a', 'c'], $session->getSelectedValues($select));
        $session->render();
        $this->assertSame(['a', 'c'], $session->getSelectedValues($select));
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testTextareaValuesNormalizeLineBreaksSoLineNavigationWorks()
    {
        $session = new HtmlRenderer()->createSession('<textarea aria-label="Body"></textarea>', new RenderingContext(400, 200));
        $textarea = $session->getDocument()->querySelector('textarea');
        $values = [];
        $session->on('input', static function ($event) use (&$values): void { $values[] = $event->data['value']; }, $textarea);
        $session->setValue($textarea, "ab\r\ncd\ref", true);
        $this->assertSame("ab\ncd\nef", $session->getValue($textarea));
        $this->assertSame(["ab\ncd\nef"], $values);
        $session->focus($textarea);
        $session->handleKey(new KeyboardEvent('ArrowUp'));
        $session->handleKey(new KeyboardEvent('Text', 'X'));
        $this->assertSame("ab\ncdX\nef", $session->getValue($textarea));
    }

    public function testInputEventsReportTheSanitizedValue()
    {
        $session = new HtmlRenderer()->createSession('<input type="email" aria-label="Email">', new RenderingContext(400, 200));
        $input = $session->getDocument()->querySelector('input');
        $values = [];
        $session->on('input', static function ($event) use (&$values): void { $values[] = $event->data['value']; }, $input);
        $session->focus($input);
        $session->handleKey(new KeyboardEvent('Text', ' '));
        $session->handleKey(new KeyboardEvent('Text', 'x'));
        $session->setValue($input, ' y ', true);
        $this->assertSame(['', 'x', 'y'], $values);
    }
}
