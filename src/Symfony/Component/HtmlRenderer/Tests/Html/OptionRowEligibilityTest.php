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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingFrame;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

class OptionRowEligibilityTest extends TestCase
{
    #[DataProvider('provideNonRows')]
    public function testOnlyPaintedRowsEvaluateCheckmarkContent(string $body, bool $evaluated = false)
    {
        $html = '<!doctype html><style>:root{quotes:"[" "]"}select,select::picker(select){appearance:base-select}option::checkmark{content:open-quote}#sentinel::before{content:close-quote}</style>'.$body.'<p id="sentinel">tail</p>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(320, 240));
        $source = $session->getDocument()->saveHtml();
        $texts = array_values(array_column(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text'));
        if ($evaluated) {
            $this->assertContains(']', $texts);
            $disabled = $session->getDocument()->querySelector('option[disabled]');
            $this->assertNotEmpty($session->render()->getBounds($disabled));
            $this->assertNotEmpty($session->render()->getBounds($disabled, 'checkmark'));
        } else {
            $this->assertNotContains(']', $texts);
        }
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testAnOpenPickerHiddenByCssDoesNotEvaluateUnusedMarks()
    {
        $html = '<style>:root{quotes:"[" "]"}option::checkmark{content:open-quote}select::picker(select){display:none}#sentinel::before{content:close-quote}</style><select><option selected>a</option></select><p id="sentinel">tail</p>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(320, 240));
        $select = $session->getDocument()->querySelector('select');
        $session->showPicker($select);
        $result = $session->render();
        $texts = array_values(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text'));
        $this->assertSame([], $result->getBounds($select, 'picker'));
        $this->assertNotContains(']', $texts);
    }

    public function testTheSelectOwnerMustBeInTheHtmlNamespace()
    {
        $session = new HtmlRenderer()->createSession('<style>:root{quotes:"[" "]"}option{display:block}option::checkmark{content:open-quote}#sentinel::before{content:close-quote}</style><p id="sentinel">tail</p>', new RenderingContext(320, 240));
        $foreign = $session->getDocument()->createElementNS('urn:foreign', 'select');
        $foreign->setAttribute('size', '2');
        $option = $session->getDocument()->createElement('option');
        $option->textContent = 'a';
        $foreign->append($option);
        $session->getDocument()->body->prepend($foreign);
        $texts = array_values(array_column(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text'));
        $this->assertNotContains(']', $texts);
        $this->assertSame($foreign, $option->parentElement);
    }

    public function testTrustedUsedPickerDisplayMasksUnusedCheckmarkContent()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>:root{quotes:"[" "]"}option::checkmark{content:open-quote}#sentinel::before{content:close-quote}</style><select><option selected>a</option></select><p id="sentinel">tail</p>');
        $select = $document->querySelector('select');
        $state = ['picker-open' => true, 'picker-layer' => 1];
        $states = new \SplObjectStorage();
        $states[$select] = $state;
        $used = new \SplObjectStorage();
        $used[$select] = ['picker' => ['display' => 'none']];
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 320, 240, [[$select, $state]]);
        $box = new BoxBuilder($styles, $resolver, new ResourceCollection(new ResourceLoader()), $states, null, null, $used)->build($document->documentElement);
        $operations = new Painter()->paint(new LayoutEngine(new MonospaceTextMeasurer())->layout($box, 320, 240))->getOperations();
        $texts = array_values(array_column(array_filter($operations, static fn (array $operation): bool => 'text' === $operation['type']), 'text'));
        $this->assertNotContains(']', $texts);
        $this->assertContains('tail', $texts);
    }

    #[DataProvider('provideRows')]
    public function testActualRowsStillEvaluateTheMarkInTheirSourceScope(bool $listbox)
    {
        $html = '<style>:root{quotes:"[" "]"}option::checkmark{content:open-quote}#sentinel::before{content:close-quote}</style><select'.($listbox ? ' size="2"' : '').'><option selected>a</option></select><p id="sentinel">tail</p>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(320, 240));
        $select = $session->getDocument()->querySelector('select');
        if (!$listbox) {
            $session->showPicker($select);
        }
        $result = $session->render();
        $texts = array_values(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text'));
        $this->assertContains('[', $texts);
        $this->assertContains(']', $texts);
        $this->assertNotEmpty($result->getBounds($select->querySelector('option'), 'checkmark'));
    }

    #[DataProvider('provideNonLayers')]
    public function testADeclaredOpenStateWithoutAnActualLayerDoesNotEvaluateMarks(array $state)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>:root{quotes:"[" "]"}option{display:block}option::checkmark{content:open-quote}#sentinel::before{content:close-quote}</style><select><option selected>a</option></select><p id="sentinel">tail</p>');
        $select = $document->querySelector('select');
        $result = (new RenderingFrame())->compute($document, new RenderingContext(320, 240), [[$select, $state]]);
        $texts = array_values(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text'));
        $this->assertSame([], $result->getBounds($select, 'picker'));
        $this->assertNotContains(']', $texts);
    }

    public static function provideNonLayers(): iterable
    {
        yield 'missing layer' => [['picker-open' => true]];
        yield 'non-integer layer' => [['picker-open' => true, 'picker-layer' => '1']];
        yield 'closed layer' => [['picker-open' => false, 'picker-layer' => 1]];
    }

    public static function provideRows(): iterable
    {
        yield 'open popup' => [false];
        yield 'listbox' => [true];
    }

    public static function provideNonRows(): iterable
    {
        yield 'standalone' => ['<option style="display:block">a</option>'];
        yield 'closed author display' => ['<select><option style="display:block" selected>a</option></select>'];
        yield 'disabled painted row' => ['<style>option:not(:disabled)::checkmark{content:none}</style><select size="2"><option disabled selected>a</option><option>b</option></select>', true];
    }
}
