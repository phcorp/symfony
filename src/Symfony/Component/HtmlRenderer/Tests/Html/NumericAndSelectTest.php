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
use Symfony\Component\HtmlRenderer\Form\NumericControl;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingFrame;

class NumericAndSelectTest extends TestCase
{
    public function testPickerGeneratesNativeOptionsInItsOwnTypedLayer()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>select::picker(select){background-color:red}</style><select><option>PHP</option><option>Rust</option></select>');
        $select = $document->querySelector('select');
        $result = (new RenderingFrame())->compute($document, new RenderingContext(800, 400), [[$select, ['picker-open' => true, 'picker-layer' => 3]]]);
        $picker = null;
        $visit = static function ($fragment) use (&$visit, &$picker) {
            if ('picker' === $fragment->pseudoElement) {
                $picker = $fragment;
            }
            foreach ($fragment->children as $child) {
                $visit($child);
            }
        };
        $visit($result->getLayout());
        $this->assertNotNull($picker);
        $this->assertSame(3, $picker->topLayer);
        $this->assertSame($select, $picker->node);
        $this->assertSame('red', $picker->style['background-color']);
        $this->assertNotEmpty($result->getBounds($document->querySelectorAll('option')[1]));
    }

    public function testAllUnsetTakesTheNativeBarsOfAProgressAndAMeterAway()
    {
        // Like Chrome in standards mode, whose bars are then laid out with no height: the quirks mode resolves their
        // percentage heights against the height of the body
        $bars = static fn (string $html): array => array_values(array_filter(new HtmlRenderer()->render('<!DOCTYPE html>'.$html, new RenderingContext(800, 600))->getDisplayList()->getOperations(), static fn (array $operation): bool => 'rectangle' === $operation['type'] && $operation['width'] > 0 && $operation['height'] > 0));
        $this->assertCount(4, $bars('<progress value=0.5></progress><meter value=0.5></meter>'));
        $this->assertSame([], $bars('<progress value=0.5 style="all:unset"></progress><meter value=0.5 style="all:initial"></meter>'));
    }

    public function testAProgressAndAMeterWithoutTheirNativeLookKeepStyledBars()
    {
        // Like Chrome's, whose screenshots show a gray bar with a green value, and the gradients of a meter
        $operations = static function (string $html, string $type): array {
            $operations = new HtmlRenderer()->render('<!DOCTYPE html><style>body{margin:0}progress,meter{appearance:none;width:200px;height:20px;vertical-align:top}</style>'.$html, new RenderingContext(800, 600))->getDisplayList()->getOperations();

            return array_values(\array_map(static fn (array $operation): array => [$operation['x'], round($operation['y']), $operation['width'], $operation['height'], $operation['color'] ?? null], array_filter($operations, static fn (array $operation): bool => $type === $operation['type'])));
        };
        $this->assertSame([[0.0, 0.0, 200.0, 20.0, '#808080'], [0.0, 0.0, 50.0, 20.0, '#008000']], $operations('<progress value=0.25></progress>', 'rectangle'));
        $this->assertSame([[0.0, 0.0, 200.0, 20.0, '#808080']], $operations('<progress></progress>', 'rectangle'));
        $this->assertSame([[0.0, 0.0, 200.0, 20.0, null], [0.0, 0.0, 50.0, 20.0, null]], $operations('<meter value=0.25 low=0.3 high=0.6 optimum=0.9></meter>', 'gradient'));
    }

    public function testNumericModelsAndBoxPrimitivesRemainIndependentOfDevices()
    {
        $session = new HtmlRenderer()->createSession('<!DOCTYPE html><style>progress,meter,input{width:200px;height:20px}</style><progress value="3" max="4"></progress><meter value=".9" low=".3" high=".7" optimum=".1"></meter><input type="range" value="25">', new RenderingContext(800, 400));
        $document = $session->getDocument();
        $this->assertSame(.75, NumericControl::progress($document->querySelector('progress'))['fraction']);
        $this->assertSame('even-less-good', NumericControl::meter($document->querySelector('meter'))['region']);
        $this->assertSame(.25, NumericControl::range($document->querySelector('input'))['fraction']);
        $result = $session->render();
        $roles = [];
        $visit = static function ($fragment) use (&$visit, &$roles) {
            if (null !== $fragment->pseudoElement) {
                $roles[$fragment->node?->localName ?? ''][$fragment->pseudoElement][] = $fragment;
            }
            foreach ($fragment->children as $child) {
                $visit($child);
            }
        };
        $visit($result->getLayout());
        $this->assertSame(150.0, $roles['progress']['bar-fill'][0]->bounds->width);
        $this->assertNotEmpty($roles['input']['thumb']);
        $this->assertNotEmpty(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'rectangle' === $operation['type']));
    }

    #[DataProvider('provideProgressValues')]
    public function testProgressUsesHtmlNumberParsingAndAttributePresence(?string $value, float $number, bool $indeterminate)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><progress></progress>');
        $progress = $document->querySelector('progress');
        if (null !== $value) {
            $progress->setAttribute('value', $value);
        }
        $model = NumericControl::progress($progress);
        $this->assertSame($number, $model['value']);
        $this->assertSame($indeterminate, $model['indeterminate']);
    }

    public static function provideProgressValues(): iterable
    {
        yield 'missing attribute' => [null, 0.0, true];
        yield 'empty attribute' => ['', 0.0, false];
        yield 'invalid attribute' => ['invalid', 0.0, false];
        yield 'overflow' => ['1e309', 0.0, false];
        yield 'valid prefix' => ['0.25tail', 0.25, false];
        yield 'trailing decimal point' => ['1.', 1.0, false];
        yield 'exponent after decimal point' => ['1.e-1', 0.1, false];
        yield 'incomplete exponent' => ['1e+', 1.0, false];
        yield 'leading plus' => ['+0.25', 0.25, false];
        yield 'ASCII whitespace' => [" \t\n\f\r0.25 ", 0.25, false];
        yield 'vertical tab is not HTML whitespace' => ["\v0.25", 0.0, false];
        yield 'no integer part' => ['.25tail', 0.25, false];
        yield 'negative values clamp to zero' => ['-.25tail', 0.0, false];
    }

    public function testMeterAndProgressAttributesAcceptNumericPrefixes()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><progress value="1tail" max="4tail"></progress><meter min="1tail" max="5tail" low="2tail" high="4tail" optimum="1.5tail" value="3tail"></meter>');
        $progress = NumericControl::progress($document->querySelector('progress'));
        $this->assertSame([1.0, 4.0, 0.25], [$progress['value'], $progress['max'], $progress['fraction']]);
        $this->assertFalse($progress['indeterminate']);
        $meter = NumericControl::meter($document->querySelector('meter'));
        $this->assertSame([1.0, 5.0, 3.0, 0.5, 'suboptimum'], [$meter['min'], $meter['max'], $meter['value'], $meter['fraction'], $meter['region']]);
    }

    #[DataProvider('provideMeterDefaults')]
    public function testMeterDefaultsToZeroBeforeClamping(string $attributes, float $value, float $fraction)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><meter '.$attributes.'></meter>');
        $model = NumericControl::meter($document->querySelector('meter'));
        $this->assertSame($value, $model['value']);
        $this->assertSame($fraction, $model['fraction']);
    }

    public static function provideMeterDefaults(): iterable
    {
        yield 'negative minimum' => ['min="-1"', 0.0, 0.5];
        yield 'invalid value' => ['min="-1" value="invalid"', 0.0, 0.5];
        yield 'overflow' => ['min="-1" value="1e309"', 0.0, 0.5];
        yield 'negative range' => ['min="-1" max="-0.25"', -0.25, 1.0];
        yield 'positive range' => ['min="1" max="5"', 1.0, 0.0];
    }

    #[DataProvider('provideFractionBounds')]
    public function testNumericFractionsStayFiniteForTinyAndExtremeBounds(string $tag, string $min, string $max, string $value, float $fraction)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><'.$tag.'>');
        $element = $document->querySelector($tag);
        foreach (['min' => $min, 'max' => $max, 'value' => $value, 'type' => 'range', 'step' => 'any'] as $name => $attribute) {
            $element->setAttribute($name, $attribute);
        }
        $model = 'meter' === $tag ? NumericControl::meter($element) : NumericControl::range($element);
        $this->assertSame($fraction, $model['fraction']);
        $this->assertTrue(is_finite($model['fraction']));
    }

    public static function provideFractionBounds(): iterable
    {
        foreach (['meter', 'input'] as $tag) {
            yield $tag.' tiny full' => [$tag, '0', '5e-324', '5e-324', 1.0];
            yield $tag.' tiny empty' => [$tag, '0', '5e-324', '0', 0.0];
            yield $tag.' tiny midpoint' => [$tag, '0', '1e-323', '5e-324', 0.5];
            yield $tag.' negative tiny' => [$tag, '-5e-324', '0', '0', 1.0];
            yield $tag.' extreme span' => [$tag, '-1e308', '1e308', '0', 0.5];
            yield $tag.' ordinary span' => [$tag, '1', '5', '3', 0.5];
            yield $tag.' equal bounds' => [$tag, '1', '1', '1', 0.0];
        }
    }

    public function testInvalidProgressValuesDoNotApplyIndeterminateStyles()
    {
        $session = new HtmlRenderer()->createSession('<style>progress {color:green}progress:indeterminate {color:red}</style><progress value="invalid"></progress>', new RenderingContext(400, 200));
        $progress = $session->getDocument()->querySelector('progress');
        $this->assertSame('green', $session->render()->getComputedStyle($progress)['color']);
        $progress->removeAttribute('value');
        $this->assertSame('red', $session->render()->getComputedStyle($progress)['color']);
    }

    public function testListboxPaintsAllOptionsWithNativeIdentityAndSelectedStyles()
    {
        $session = new HtmlRenderer()->createSession('<!DOCTYPE html><style>option:checked{color:red}</style><select size="3"><option selected>PHP</option><option>Rust</option><option>Go</option></select>', new RenderingContext(800, 400));
        $result = $session->render();
        $options = $session->getDocument()->querySelectorAll('option');
        $texts = array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text');
        $this->assertSame(['PHP', 'Rust', 'Go'], $texts);
        $this->assertNotEmpty($result->getBounds($options[1]));
        $this->assertSame('red', $result->getComputedStyle($options[0])['color']);
        $session->activate($options[1]);
        $this->assertSame('Rust', $session->getValue($session->getDocument()->querySelector('select')));
        $this->assertFalse($options[1]->hasAttribute('selected'));
    }
}
