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
        $this->assertSame($document, $view->getDocument());
        $this->assertSame($control, $document->getElementById('control'));
        $this->assertSame($attributes, \array_map(static fn (\Dom\Attr $attribute): string => $attribute->value, iterator_to_array($control->attributes)));
        foreach ($references as $id => $text) {
            $this->assertSame($text, $view->getById($id)->textContent);
        }
        $session = $view->getSession();
        $session->render();
        $this->assertSame($before, $document->saveHtml());
        if ('input' === $control->localName) {
            if (null !== $labelSelector) {
                $label = $view->querySelector($labelSelector);
                $this->assertNotNull($label);
                $session->activate($label);
            } else {
                $session->focus($control);
            }
            $this->assertSame($control, $session->getFocusedElement());
            $session->setValue($control, 'Typed');
            $this->assertSame('Typed', $session->getValue($control));
            $this->assertStringContainsString('Typed', AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(80, 6)))));
        } else {
            $this->assertSame('div', $control->localName);
            $this->assertSame('Alt', $control->getAttribute('alt'));
            $this->assertStringNotContainsString('Alt', AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(80, 6)))));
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
        $this->assertNull($input->getAttribute('id'));
        $this->assertSame('Name ', $label->textContent);
        $view->getSession()->activate($label);
        $this->assertSame($input, $view->getSession()->getFocusedElement());
        $view->getSession()->setValue($input, 'Typed');
        $this->assertSame('Typed', $view->getSession()->getValue($input));
        $paint = AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(80, 6))));
        $this->assertStringContainsString('Name', $paint);
        $this->assertStringContainsString('Typed', $paint);
    }

    public function testDanglingLabelKeepsItsSourceAndDoesNotActivateAnotherControl()
    {
        $view = new HtmlBuilder()->build('<label for="nope">Name</label><input aria-label="x">');
        $label = $view->querySelector('label');
        $input = $view->querySelector('input');
        $this->assertSame('nope', $label->getAttribute('for'));
        $this->assertNull($view->querySelector('#nope'));
        $view->getSession()->setValue($input, 'Keep');
        $view->getSession()->activate($label);
        $this->assertNull($view->getSession()->getFocusedElement());
        $this->assertSame('Keep', $view->getSession()->getValue($input));
        $this->assertStringContainsString('Keep', AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(80, 6)))));
    }

    public function testDetailsDescriptionRetainsItsSourceReferenceAndOrdinaryTextPaint()
    {
        $source = '<details open aria-describedby="d"><summary>More <b>info</b></summary><p>a</p><p>b</p></details><p id="d">Extra</p>';
        $view = new HtmlBuilder()->build($source);
        $details = $view->querySelector('details');
        $this->assertSame('d', $details->getAttribute('aria-describedby'));
        $this->assertSame('Extra', $view->getById('d')->textContent);
        $paint = AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(80, 12))));
        $this->assertSame(1, substr_count($paint, 'Extra'));
        $this->assertStringContainsString('More info', $paint);
        $view->getSession()->activate($view->querySelector('summary'));
        $this->assertFalse($details->hasAttribute('open'));
        $this->assertStringContainsString('Extra', AnsiUtils::stripAnsiCodes(implode('', $view->getRoot()->render(new RenderContext(80, 12)))));
    }

    public function testCallerUserAgentCanHideNoscriptPaintWithoutRemovingSourceNodes()
    {
        $source = '<html><body><p id="app">App</p><noscript><p id="fallback">No scripts</p></noscript></body></html>';
        $document = \Dom\HTMLDocument::createFromString($source, \LIBXML_NOERROR);
        $normal = new HtmlBuilder()->build($document);
        $this->assertStringContainsString('No scripts', AnsiUtils::stripAnsiCodes(implode('', $normal->getRoot()->render(new RenderContext(20, 6)))));
        $fallback = $normal->getById('fallback');
        $userAgentStylesheet = $normal->getSession()->getContext()->userAgentStylesheet;
        $this->assertNotNull($userAgentStylesheet);
        $hidden = new HtmlBuilder(new RenderingContext(160, 96, null, null, null, null, [], $userAgentStylesheet."\nnoscript{display:none}"))->build($document);
        $paint = AnsiUtils::stripAnsiCodes(implode('', $hidden->getRoot()->render(new RenderContext(20, 6))));
        $this->assertSame($fallback, $hidden->getById('fallback'));
        $this->assertSame('No scripts', $fallback->textContent);
        $this->assertSame([], $hidden->getSession()->render()->getBounds($fallback));
        $this->assertStringContainsString('App', $paint);
        $this->assertStringNotContainsString('No scripts', $paint);
        $this->assertStringContainsString('No scripts', AnsiUtils::stripAnsiCodes(implode('', $normal->getRoot()->render(new RenderContext(20, 6)))));
    }
}
