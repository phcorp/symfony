<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Font;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class LineBaselineMetricsTest extends TestCase
{
    public function testOmittingTheProviderBaselineKeepsTheDefault()
    {
        $metrics = new TextMetrics(8, 15, 4);
        $this->assertArrayHasKey('lineBaseline', get_object_vars($metrics));
        $this->assertNull($metrics->lineBaseline);
    }

    #[DataProvider('finiteBaselines')]
    public function testProviderBaselinesMayBeFractionalOrOutsideTheLineBox(float $baseline)
    {
        $metrics = new TextMetrics(8, 15, 4, null, null, 19, null, null, null, $baseline);
        $this->assertArrayHasKey('lineBaseline', get_object_vars($metrics));
        $this->assertSame($baseline, $metrics->lineBaseline);
    }

    public static function finiteBaselines(): iterable
    {
        yield [0.0];
        yield [13.25];
        yield [-2.5];
    }

    #[DataProvider('invalidBaselines')]
    public function testNonFiniteBaselinesAreRejected(float $baseline)
    {
        $this->expectException(\InvalidArgumentException::class);
        new TextMetrics(8, 15, 4, null, null, 19, null, null, null, $baseline);
    }

    public static function invalidBaselines(): iterable
    {
        yield [\INF];
        yield [-\INF];
        yield [\NAN];
    }

    #[DataProvider('lineTexts')]
    public function testProviderBaselineControlsTextPlacementIncludingTabSegments(string $text)
    {
        $provider = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return new TextMetrics((preg_match_all('/\X/u', $text) ?: 0) * 8, 15, 4, null, null, 19, null, null, null, $font->lineHeight / 2 + 5.25);
            }
        };
        $precision = \ini_get('precision');
        try {
            foreach ([17, 3] as $digits) {
                ini_set('precision', (string) $digits);
                $result = new HtmlRenderer()->render('<!doctype html><style>html,body,p{margin:0;padding:0;font:16px/16px monospace;white-space:pre}</style><p>'.$text.'<br>C</p>', new RenderingContext(200, 100, $provider));
                $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
                $this->assertGreaterThanOrEqual(2, \count($operations));
                foreach ($operations as $operation) {
                    $this->assertSame('C' === $operation['text'] ? 29.25 : 13.25, $operation['baseline']);
                }
            }
        } finally {
            ini_set('precision', $precision);
        }
    }

    public static function lineTexts(): iterable
    {
        yield 'ordinary' => ['AB'];
        yield 'tabs' => ["A\tB"];
    }
}
