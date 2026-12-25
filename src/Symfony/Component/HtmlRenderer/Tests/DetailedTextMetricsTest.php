<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DetailedTextMetricsTest extends TestCase
{
    #[DataProvider('fonts')]
    public function testDetailedMetricsMatchEveryCompactPrefixWithoutChangingOrdinaryMetrics(string $text, FontStyle $font)
    {
        $measurer = new MonospaceTextMeasurer(.6, .7);
        $ordinary = $measurer->measure($text, $font);
        $this->assertNull($ordinary->caretPositions);
        $run = $measurer->measureRun($text, $font);
        $this->assertSame([$ordinary->width, $ordinary->ascent, $ordinary->descent, $ordinary->normalLineHeight, $ordinary->atomicClusterBoundaries], [$run->width, $run->ascent, $run->descent, $run->normalLineHeight, $run->atomicClusterBoundaries]);
        preg_match_all('/\X/u', $text, $matches);
        $prefix = '';
        $positions = ['rtl' === $font->direction ? $ordinary->width : 0.0];
        foreach ($matches[0] as $grapheme) {
            $prefix .= $grapheme;
            $width = $measurer->measure($prefix, $font)->width;
            $positions[] = 'rtl' === $font->direction ? $ordinary->width - $width : $width;
        }
        $this->assertSame($positions, $run->caretPositions);
        $this->assertNull($measurer->measure($text, $font)->caretPositions);
    }

    public function testGlyphDecorationUsesOneBatchQueryWithoutQuadraticPrefixMeasurements()
    {
        $provider = new class implements TextRunMeasurerInterface {
            public int $calls = 0;
            public int $runCalls = 0;
            public int $bytes = 0;
            private MonospaceTextMeasurer $metrics;

            public function __construct()
            {
                $this->metrics = new MonospaceTextMeasurer();
            }

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                ++$this->calls;
                $this->bytes += \strlen($text);

                return $this->metrics->measure($text, $font);
            }

            public function measureRun(string $text, FontStyle $font): TextMetrics
            {
                ++$this->runCalls;

                return $this->metrics->measureRun($text, $font);
            }
        };
        $source = '<style>*{margin:0}p{font:16px/16px monospace;text-emphasis:circle}</style><p>'.str_repeat('a', 2048).'</p>';
        $result = new HtmlRenderer()->render($source, new RenderingContext(400, 100, $provider));
        $marks = array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && '●' === $operation['text']);
        $this->assertCount(2048, $marks);
        $this->assertSame(1, $provider->runCalls);
        $this->assertLessThan(64, $provider->calls);
        $this->assertLessThan(2048 * 16, $provider->bytes);
        $provider->runCalls = 0;
        new HtmlRenderer()->render('<p>plain</p>', new RenderingContext(400, 100, $provider));
        $this->assertSame(0, $provider->runCalls);
    }

    public static function fonts(): iterable
    {
        foreach (['', 'abc', "Ae\u{0301} ا ", "a \u{0301}b", '日本語'] as $text) {
            foreach (['ltr', 'rtl'] as $direction) {
                yield json_encode($text).' '.$direction => [$text, new FontStyle('Example', 10.5, 14.25, 400, $direction, 'italic', .25, 1.125)];
            }
        }
    }
}
