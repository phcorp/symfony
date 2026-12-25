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
use Symfony\Component\HtmlRenderer\Css\HtmlUserAgent;
use Symfony\Component\HtmlRenderer\Form\NumericControl;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedMeterElementTest extends TestCase
{
    #[DataProvider('provideRegions')]
    public function testOriginalMeterRegionsReachTheIndependentCascade(string $attributes, string $expected, int $width, int $height, int $resolution)
    {
        $stylesheet = HtmlUserAgent::DOCUMENT.'meter:optimum{--observed-region:optimum}meter:suboptimum{--observed-region:suboptimum}meter:even-less-good{--observed-region:even-less-good}';
        $session = new HtmlRenderer()->createSession('<meter id="m" '.$attributes.'></meter>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution], $stylesheet));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $meter = $document->getElementById('m');
        $result = $session->render();
        $this->assertSame($expected, NumericControl::meter($meter)['region']);
        $this->assertSame($expected, $result->getComputedStyle($meter)['--observed-region'] ?? null);
        $this->assertNotEmpty($result->getBounds($meter));
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideViewports')]
    public function testOriginalMeterRangesClampTheModelAndGeneratedFill(int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<meter id="m" min="10" max="20" value="15"></meter><meter id="n" value="2"></meter><meter id="o" min="1" max="1"></meter>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        foreach (['m' => 0.5, 'n' => 1.0, 'o' => 0.0] as $id => $expected) {
            $meter = $document->getElementById($id);
            $this->assertInstanceOf(\Dom\Element::class, $meter);
            $this->assertSame($expected, NumericControl::meter($meter)['fraction']);
            $track = $result->getBounds($meter, 'bar');
            $this->assertCount(1, $track);
            $this->assertGreaterThan(0.0, $track[0]->width);
            $fill = $result->getBounds($meter, 'bar-fill');
            if (0.0 === $expected) {
                $this->assertSame(0.0, array_reduce($fill, static fn (float $sum, \Symfony\Component\HtmlRenderer\Geometry\Rect $bounds): float => $sum + $bounds->width, 0.0));
            } else {
                $this->assertCount(1, $fill);
                $this->assertSame($expected, $fill[0]->width / $track[0]->width);
            }
        }
        $this->assertSame($result, $session->render());
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideRegions(): iterable
    {
        foreach ([
            ['value="0.5" low="0.3" high="0.7"', 'optimum'],
            ['value="0.9" low="0.3" high="0.7"', 'suboptimum'],
            ['value="0.1" low="0.3" high="0.7" optimum="0"', 'optimum'],
            ['value="0.5" low="0.3" high="0.7" optimum="0"', 'suboptimum'],
            ['value="0.9" low="0.3" high="0.7" optimum="0"', 'even-less-good'],
            ['value="0.9" low="0.3" high="0.7" optimum="1"', 'optimum'],
            ['value="0.1" low="0.3" high="0.7" optimum="1"', 'even-less-good'],
            ['value="0.2"', 'optimum'],
        ] as [$attributes, $expected]) {
            foreach (self::provideViewports() as $viewport => [$width, $height, $resolution]) {
                yield $attributes.' '.$viewport => [$attributes, $expected, $width, $height, $resolution];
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
