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
        self::assertInstanceOf(\Dom\HTMLElement::class, $input);
        self::assertSame('input', $input->localName);
        self::assertSame('Pierre', $session->getValue($input));
        $search = $renderer->createSession('<input type="search" aria-label="q">', new RenderingContext(400, 200));
        $input = $search->getDocument()->querySelector('input');
        $source = $search->getDocument()->saveHtml();
        self::assertSame('search', $input->getAttribute('type'));
        $search->focus($input);
        $search->key(new KeyboardEvent('Text', 'query'));
        self::assertSame($input, $search->getFocusedElement());
        self::assertSame('query', $search->getValue($input));
        self::assertSame($source, $search->getDocument()->saveHtml());
    }

    public function testTextareaKeepsItsParsedValueAndFourVisibleRows()
    {
        $session = new HtmlRenderer()->createSession("<textarea aria-label=\"Body\" rows=\"4\">\nline 1\nline 2</textarea>", new RenderingContext(400, 200, null, null, null, null, [], 'textarea{font:16px/16px monospace;padding:0;border:0}'));
        $textarea = $session->getDocument()->querySelector('textarea');
        $source = $session->getDocument()->saveHtml();
        self::assertInstanceOf(\Dom\HTMLElement::class, $textarea);
        self::assertSame("line 1\nline 2", $session->getValue($textarea));
        self::assertSame(64., $session->render()->getBounds($textarea)[0]->height);
        self::assertSame($textarea, $session->getDocument()->querySelector('textarea'));
        self::assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testMultipleSelectKeepsBothOriginalSelectedValues()
    {
        $session = new HtmlRenderer()->createSession('<select multiple aria-label="L"><option selected>a</option><option>b</option><option selected>c</option></select>', new RenderingContext(400, 200));
        $select = $session->getDocument()->querySelector('select');
        $source = $session->getDocument()->saveHtml();
        self::assertSame(['a', 'c'], $session->getSelectedValues($select));
        $session->render();
        self::assertSame(['a', 'c'], $session->getSelectedValues($select));
        self::assertSame($source, $session->getDocument()->saveHtml());
    }
}
