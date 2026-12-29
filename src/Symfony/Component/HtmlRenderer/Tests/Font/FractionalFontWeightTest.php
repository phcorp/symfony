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

final class FractionalFontWeightTest extends TestCase
{
    public function testMeasurementKeepsTheComputedFractionalWeight()
    {
        $measurer = $this->measurer();
        $result = $this->render('<p id="p" style="font-weight:540.5">X</p>', $measurer);
        $this->assertSame('540.5', $result->getComputedStyle($result->getDocument()->getElementById('p'))['font-weight']);
        $this->assertTrue(\in_array(540.5, $measurer->weights, true));
        // The advance of 5.405, rounded up to layout units of 1/64 pixel like Chrome's
        $this->assertSame(346 / 64, $result->getBounds($result->getDocument()->getElementById('p')->firstChild)[0]->width);
    }

    public function testDisplayListKeepsTheFractionalWeight()
    {
        $result = $this->render('<p style="font-weight:540.5">X</p>', $this->measurer());
        $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(540.5, $texts[0]['font-weight']);
    }

    #[DataProvider('fontVariants')]
    public function testDifferentWeightsCannotShareRoundedMeasurementKeys(string $variant)
    {
        $previous = ini_set('serialize_precision', '2');
        try {
            $measurer = $this->measurer();
            $this->render('<p id="a" style="font-weight:540.5;'.$variant.'">X</p><p id="b" style="font-weight:540.6;'.$variant.'">X</p>', $measurer);
            // Both weights are measured: their advances of 5.405 and 5.406 round up to the same layout unit of 1/64 pixel
            $this->assertContains(540.5, $measurer->weights);
            $this->assertContains(540.6, $measurer->weights);
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    public static function fontVariants(): iterable
    {
        yield [''];
        yield ['font-variant-caps:small-caps'];
    }

    public function testSelectionPointerAndEllipsisKeepProviderWeights()
    {
        $measure = $this->measurer();
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><input>');
        $input = $document->querySelector('input');
        $box = new \Symfony\Component\HtmlRenderer\Layout\Box($input, 'inline-block', ['width' => '100px', 'font-size' => '16px', 'line-height' => '16px', 'font-weight' => '540.5'], [], 'abcd', null, new \Symfony\Component\HtmlRenderer\Text\TextSelection(1, 3));
        $fragment = (new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine($measure))->layout($box, 100, 100);
        $measure->weights = [];
        $list = (new \Symfony\Component\HtmlRenderer\Paint\Painter($measure))->paint($fragment);
        $result = new \Symfony\Component\HtmlRenderer\RenderingResult($document, new \SplObjectStorage(), $fragment, $list, $measure);
        $this->assertSame(2, $result->getTextPosition($input, 10.81, 1));
        $this->assertNotEmpty($measure->weights);
        $this->assertSame([540.5], array_values(array_unique($measure->weights)));
        $measure->weights = [];
        $result = $this->render('<p style="font-weight:540.5;width:28px;overflow:hidden;white-space:nowrap;text-overflow:ellipsis">abcdef</p>', $measure);
        $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(['abcdef', '…'], array_column($texts, 'text'));
        $this->assertSame([540.5, 540.5], array_column($texts, 'font-weight'));
    }

    #[DataProvider('wholeSpellings')]
    public function testWholeSpellingsKeepTheOriginalIntegerDisplayWeight(string $weight)
    {
        $result = $this->render('<p style="font-weight:'.$weight.'">X</p>', $this->measurer());
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(400, $text[0]['font-weight']);
        $fragment = new \Symfony\Component\HtmlRenderer\Layout\Fragment(null, new \Symfony\Component\HtmlRenderer\Geometry\Rect(0, 0, 8, 16), ['font-weight' => $weight], 'X');
        $text = (new \Symfony\Component\HtmlRenderer\Paint\Painter())->paint($fragment)->getOperations();
        $this->assertSame(400, $text[0]['font-weight']);
    }

    public static function wholeSpellings(): iterable
    {
        yield ['400'];
        yield ['400.0'];
        yield ['4e2'];
    }

    public function testShadowAndBackgroundTextMasksKeepTheSourceWeight()
    {
        $result = $this->render('<p style="font-weight:540.5;text-shadow:1px 2px red;background-color:blue;background-clip:text">AB</p>', $this->measurer());
        $ops = $result->getDisplayList()->getOperations();
        $shadows = array_values(array_filter($ops, static fn (array $op): bool => 'text-shadow' === $op['type']));
        $this->assertCount(1, $shadows);
        $this->assertSame(540.5, $shadows[0]['source']['font-weight']);
        $masks = array_values(array_filter($ops, static fn (array $op): bool => isset($op['text-mask'])));
        $this->assertNotEmpty($masks);
        $this->assertSame(540.5, $masks[0]['text-mask'][0]['font-weight']);
    }

    #[DataProvider('weights')]
    public function testFontStyleOwnsTheFiniteNumericContract(int|float $weight, int|float $expected)
    {
        $this->assertSame($expected, new FontStyle('monospace', 16, 16, $weight)->weight);
    }

    public static function weights(): iterable
    {
        yield [400, 400];
        yield [400.0, 400];
        yield [540.5, 540.5];
        yield [\PHP_INT_MAX, \PHP_INT_MAX];
        // The first float past the largest integer stays a float, whatever the size of integers
        yield [-(float) \PHP_INT_MIN, -(float) \PHP_INT_MIN];
        yield [1.0E30, 1.0E30];
        yield [-1.0E30, -1.0E30];
    }

    #[DataProvider('nonFiniteWeights')]
    public function testNonFiniteWeightsAreRejected(float $weight)
    {
        $this->expectException(\InvalidArgumentException::class);
        new FontStyle('monospace', 16, 16, $weight);
    }

    public static function nonFiniteWeights(): iterable
    {
        yield [\NAN];
        yield [\INF];
        yield [-\INF];
    }

    private function measurer(): TextMeasurerInterface
    {
        return new class implements TextMeasurerInterface {
            public array $weights = [];

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $this->weights[] = $font->weight;

                return new TextMetrics(\strlen($text) * $font->weight / 100, 12, 4);
            }
        };
    }

    private function render(string $html, TextMeasurerInterface $measurer): \Symfony\Component\HtmlRenderer\RenderingResult
    {
        return (new HtmlRenderer())->render($html, new RenderingContext(100, 100, $measurer, null, null, new FontStyle('monospace', 16, 16), [], 'html,body,p{display:block;margin:0}'));
    }
}
