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
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class HtmlBuilderSourcePolicyTest extends TestCase
{
    #[DataProvider('provideOriginalNameSources')]
    public function testOriginalNamingInputsRetainTheirSourceAndControlBehavior(string $source, array $attributes, ?string $labelSelector, array $references)
    {
        $document = \Dom\HTMLDocument::createFromString($source, \LIBXML_NOERROR);
        $before = $document->saveHtml();
        $view = new HtmlBuilder()->build($document);
        $control = $view->getById('control');
        self::assertSame($document, $view->getDocument());
        self::assertSame($control, $document->getElementById('control'));
        self::assertSame($attributes, array_map(static fn (\Dom\Attr $attribute): string => $attribute->value, iterator_to_array($control->attributes)));
        foreach ($references as $id => $text) {
            self::assertSame($text, $view->getById($id)->textContent);
        }
        $session = $view->getSession();
        $session->render();
        self::assertSame($before, $document->saveHtml());
        if ('input' === $control->localName) {
            if (null !== $labelSelector) {
                $label = $view->querySelector($labelSelector);
                self::assertNotNull($label);
                $session->activate($label);
            } else {
                $session->focus($control);
            }
            self::assertSame($control, $session->getFocusedElement());
            $session->setValue($control, 'Typed');
            self::assertSame('Typed', $session->getValue($control));
            self::assertStringContainsString('Typed', AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(80, 6)))));
        } else {
            self::assertSame('div', $control->localName);
            self::assertSame('Alt', $control->getAttribute('alt'));
            self::assertStringNotContainsString('Alt', AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(80, 6)))));
        }
    }

    public static function provideOriginalNameSources(): iterable
    {
        $all = '<span id="ref">Referenced</span><label for="control">For</label>';
        yield 'aria-label first' => [$all.'<input id="control" aria-label="Aria" aria-labelledby="ref" title="Title">', ['id' => 'control', 'aria-label' => 'Aria', 'aria-labelledby' => 'ref', 'title' => 'Title'], 'label', ['ref' => 'Referenced']];
        yield 'then aria-labelledby' => [$all.'<input id="control" aria-labelledby="ref missing" title="Title">', ['id' => 'control', 'aria-labelledby' => 'ref missing', 'title' => 'Title'], 'label', ['ref' => 'Referenced']];
        yield 'then label for' => [$all.'<input id="control" title="Title">', ['id' => 'control', 'title' => 'Title'], 'label', ['ref' => 'Referenced']];
        yield 'then wrapping label' => ['<label>Wrapping <input id="control" title="Title"></label>', ['id' => 'control', 'title' => 'Title'], 'label', []];
        yield 'then title' => ['<input id="control" title="Title" alt="Alt">', ['id' => 'control', 'title' => 'Title', 'alt' => 'Alt'], null, []];
        yield 'then alt' => ['<div id="control" alt="Alt"></div>', ['id' => 'control', 'alt' => 'Alt'], null, []];
    }

    public function testWrappingLabelWithoutAnIdActivatesItsSourceControl()
    {
        $source = '<label>Name <input></label>';
        $view = new HtmlBuilder()->build($source);
        $input = $view->querySelector('input');
        $label = $view->querySelector('label');
        self::assertNull($input->getAttribute('id'));
        self::assertSame('Name ', $label->textContent);
        $view->getSession()->activate($label);
        self::assertSame($input, $view->getSession()->getFocusedElement());
        $view->getSession()->setValue($input, 'Typed');
        self::assertSame('Typed', $view->getSession()->getValue($input));
        $paint = AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(80, 6))));
        self::assertStringContainsString('Name', $paint);
        self::assertStringContainsString('Typed', $paint);
    }

    public function testDanglingLabelKeepsItsSourceAndDoesNotActivateAnotherControl()
    {
        $view = new HtmlBuilder()->build('<label for="nope">Name</label><input aria-label="x">');
        $label = $view->querySelector('label');
        $input = $view->querySelector('input');
        self::assertSame('nope', $label->getAttribute('for'));
        self::assertNull($view->querySelector('#nope'));
        $view->getSession()->setValue($input, 'Keep');
        $view->getSession()->activate($label);
        self::assertNull($view->getSession()->getFocusedElement());
        self::assertSame('Keep', $view->getSession()->getValue($input));
        self::assertStringContainsString('Keep', AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(80, 6)))));
    }

    public function testDetailsDescriptionRetainsItsSourceReferenceAndOrdinaryTextPaint()
    {
        $source = '<details open aria-describedby="d"><summary>More <b>info</b></summary><p>a</p><p>b</p></details><p id="d">Extra</p>';
        $view = new HtmlBuilder()->build($source);
        $details = $view->querySelector('details');
        self::assertSame('d', $details->getAttribute('aria-describedby'));
        self::assertSame('Extra', $view->getById('d')->textContent);
        $paint = AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(80, 12))));
        self::assertSame(1, substr_count($paint, 'Extra'));
        self::assertStringContainsString('More info', $paint);
        $view->getSession()->activate($view->querySelector('summary'));
        self::assertFalse($details->hasAttribute('open'));
        self::assertStringContainsString('Extra', AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(80, 12)))));
    }

    public function testCallerUserAgentCanHideNoscriptPaintWithoutRemovingSourceNodes()
    {
        $source = '<html><body><p id="app">App</p><noscript><p id="fallback">No scripts</p></noscript></body></html>';
        $document = \Dom\HTMLDocument::createFromString($source, \LIBXML_NOERROR);
        $normal = new HtmlBuilder()->build($document);
        self::assertStringContainsString('No scripts', AnsiUtils::stripAnsiCodes(implode('', $normal->getRoot()->render(new RenderContext(20, 6)))));
        $fallback = $normal->getById('fallback');
        $userAgentStylesheet = $normal->getSession()->getContext()->userAgentStylesheet;
        self::assertNotNull($userAgentStylesheet);
        $hidden = new HtmlBuilder(new RenderingContext(160, 96, null, null, null, null, [], $userAgentStylesheet."\nnoscript{display:none}"))->build($document);
        $paint = AnsiUtils::stripAnsiCodes(implode('', $hidden->getRoot()->render(new RenderContext(20, 6))));
        self::assertSame($fallback, $hidden->getById('fallback'));
        self::assertSame('No scripts', $fallback->textContent);
        self::assertSame([], $hidden->getSession()->render()->getBounds($fallback));
        self::assertStringContainsString('App', $paint);
        self::assertStringNotContainsString('No scripts', $paint);
        self::assertStringContainsString('No scripts', AnsiUtils::stripAnsiCodes(implode('', $normal->getRoot()->render(new RenderContext(20, 6)))));
    }
}
