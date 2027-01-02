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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\Form\NumericControl;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedRangeValueTest extends TestCase
{
    #[DataProvider('provideOriginalValues')]
    public function testOriginalRangeValuesSnapAndKeepTheirDecimalSpelling(string $attributes, float $number, string $text, int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<input type="range" id="r" '.$attributes.'>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $range = $document->getElementById('r');
        $this->assertSame($number, NumericControl::range($range)['value']);
        $this->assertSame($text, $session->getValue($range));
        $this->assertNotEmpty($session->render()->getBounds($range, 'thumb'));
        $this->assertSame($range, $document->getElementById('r'));
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideEditedValues')]
    public function testEditedValuesKeepTheStepBaseAndSubmissionValue(string $attributes, string $edited, string $expected)
    {
        $session = new HtmlRenderer()->createSession('<form><input type="range" name="range" '.$attributes.'></form>', new RenderingContext(400, 300));
        $form = $session->getDocument()->querySelector('form');
        $range = $session->getDocument()->querySelector('input');
        $session->setValue($range, $edited);
        $this->assertSame($expected, $session->getValue($range));
        $this->assertSame(['range' => $expected], $session->submit($form)?->values);
        $session->reset($form);
        $this->assertSame($range->getAttribute('value'), $session->getValue($range));
    }

    public static function provideEditedValues(): iterable
    {
        yield 'any' => ['min="0" max="1" step="any" value="0.125"', '0.375', '0.375'];
        yield 'invalid value uses midpoint' => ['value="20"', 'invalid', '50'];
        yield 'empty value uses midpoint' => ['min="0" max="1" step="any" value="0.3"', '', '0.5'];
        yield 'midpoint snaps from attribute base' => ['value="5" step="2"', 'invalid', '51'];
        yield 'whitespace is invalid' => ['value="20"', ' 25 ', '50'];
        yield 'leading plus is invalid' => ['value="20"', '+25', '50'];
        yield 'trailing decimal point is invalid' => ['value="20"', '25.', '50'];
        yield 'overflow is invalid' => ['value="20"', '1e309', '50'];
        yield 'unrestricted tiny value' => ['min="0" max="1" step="any" value="0.3"', '3e-16', '0.0000000000000003'];
        yield 'tiny step' => ['min="0" max="1" step="1e-16" value="0.3"', '4e-16', '0.0000000000000004'];
        yield 'decimal midpoint rounds upward' => ['min="0.15" max="10" step="0.1" value="5.05"', '6', '6.05'];
        yield 'fractional base maximum' => ['max="10" step="0.1" value="0.125"', '10', '9.925'];
        yield 'attribute base' => ['step="2" value="5"', '6', '7'];
        yield 'fractional base' => ['step="2" value="0.5"', '3.2', '2.5'];
        yield 'maximum with attribute base' => ['max="10" step="2" value="5"', '10', '9'];
        yield 'minimum with attribute base' => ['step="2" value="5"', '-1', '1'];
    }

    public function testKeyboardUsesAnUnrestrictedRangeIncrementAndTheAttributeStepBase()
    {
        $session = new HtmlRenderer()->createSession('<input id="any" type="range" min="0" max="1" step="any" value="0.125"><input id="base" type="range" step="2" value="1">', new RenderingContext(400, 300));
        $any = $session->getDocument()->getElementById('any');
        $session->focus($any);
        foreach (['ArrowRight' => '0.135', 'PageUp' => '0.235', 'End' => '1', 'Home' => '0'] as $key => $expected) {
            $session->handleKey(new KeyboardEvent($key));
            $this->assertSame($expected, $session->getValue($any));
        }
        $range = $session->getDocument()->getElementById('base');
        $session->focus($range);
        foreach (['ArrowRight' => '3', 'End' => '99', 'Home' => '1'] as $key => $expected) {
            $session->handleKey(new KeyboardEvent($key));
            $this->assertSame($expected, $session->getValue($range));
        }
    }

    #[DataProvider('providePointerValues')]
    public function testPointerKeepsTheRangeStepSemantics(string $attributes, float $fraction, string $expected)
    {
        $session = new HtmlRenderer()->createSession('<input type="range" '.$attributes.'>', new RenderingContext(400, 300));
        $range = $session->getDocument()->querySelector('input');
        $track = $session->render()->getBounds($range, 'track')[0];
        $session->handlePointer(new PointerEvent('down', $track->x + $track->width * $fraction, $track->y + 1));
        $this->assertSame($expected, $session->getValue($range));
    }

    public static function providePointerValues(): iterable
    {
        yield 'any' => ['min="0" max="1" step="any" value="0.125"', 0.375, '0.375'];
        yield 'attribute base' => ['max="10" step="2" value="0.5"', 0.5, '4.5'];
    }

    public static function provideOriginalValues(): iterable
    {
        foreach ([
            ['min="0" max="10" step="2" value="4.9"', 4.0, '4'],
            ['min="0" max="9" step="2" value="9"', 8.0, '8'],
            ['', 50.0, '50'],
            ['step="any" value="0.125"', 0.125, '0.125'],
            ['step="any" value="1e-16"', 1.0E-16, '0.0000000000000001'],
            ['min="0" max="1" step="1e-16" value="3e-16"', 3.0E-16, '0.0000000000000003'],
            ['value=" 20 "', 50.0, '50'],
            ['value="+20"', 50.0, '50'],
            ['value="20."', 50.0, '50'],
            ['value="1e309"', 50.0, '50'],
            ['min=" 0.5 " max="1" step="any" value="0.25"', 0.25, '0.25'],
            ['min="0" max="1." step="any" value="2"', 2.0, '2'],
            ['min="0" max="10" step="+2" value="3"', 3.0, '3'],
            ['step="any" value="0.123456789012"', 0.123456789012, '0.123456789012'],
            ['min="0" max="1" step="1e-12" value="3e-12"', 0.000000000003, '0.000000000003'],
            ['min="0" max="1" step="ANY" value="0.125"', 0.125, '0.125'],
            ['step="2" value="5"', 5.0, '5'],
            ['min="invalid" step="2" value="5"', 5.0, '5'],
            ['step="2" value="0.5"', 0.5, '0.5'],
            ['min="0" step="2" value="5"', 6.0, '6'],
            ['min="0" max="1" step="0.1" value="0.3"', 0.3, '0.3'],
            ['min="0" max="1" step="1e-5" value="3e-5"', 0.00003, '0.00003'],
        ] as [$attributes, $number, $text]) {
            foreach (self::provideViewports() as $viewport => [$width, $height, $resolution]) {
                yield $text.' '.$attributes.' '.$viewport => [$attributes, $number, $text, $width, $height, $resolution];
            }
        }
    }

    public static function provideViewports(): iterable
    {
        foreach (['mobile' => [390, 844], 'tablet' => [768, 1024], 'desktop' => [1440, 900]] as $viewport => [$width, $height]) {
            foreach ([1, 2] as $resolution) {
                yield $viewport.' @'.$resolution => [$width, $height, $resolution];
            }
        }
    }
}
