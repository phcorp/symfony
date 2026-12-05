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
        self::assertSame($number, NumericControl::range($range)['value']);
        self::assertSame($text, $session->getValue($range));
        self::assertNotEmpty($session->render()->getBounds($range, 'thumb'));
        self::assertSame($range, $document->getElementById('r'));
        self::assertSame($source, $document->saveHtml());
    }

    public static function provideOriginalValues(): iterable
    {
        foreach ([
            ['min="0" max="10" step="2" value="4.9"', 4.0, '4'],
            ['min="0" max="9" step="2" value="9"', 8.0, '8'],
            ['', 50.0, '50'],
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
