<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FloatWrappingReferenceTest extends TestCase
{
    #[DataProvider('cases')]
    public function testFloatPaddingIndentationAndLineBreaksMatchNativeChrome(array $case)
    {
        [$width, $height, $dpr] = $case['viewport'];
        $context = new RenderingContext($width, $height, new MonospaceTextMeasurer($case['advance'] / 16), null, null, new FontStyle('monospace', 16, 16), ['resolution' => $dpr]);
        $session = new HtmlRenderer()->createSession($case['html'], $context);
        $document = $session->getDocument();
        $root = $document->getElementById('root');
        $this->assertNotNull($root);
        $source = $document->saveHtml();
        $result = $session->render();
        $this->assertEqualsWithDelta($case['rootWidth'], $result->getBounds($root)[0]->width, .02);
        $actual = [];
        foreach ($result->getDisplayList() as $operation) {
            if ('text' !== $operation['type'] || '' === $operation['text']) {
                continue;
            }
            if (preg_match('/^• *$/u', $operation['text'])) {
                continue;
            }
            $this->assertMatchesRegularExpression('/^[A-Za-z ]+$/D', $operation['text']);
            foreach (str_split($operation['text']) as $index => $text) {
                if (' ' !== $text) {
                    $actual[] = [$text, $operation['x'] + $index * $case['advance'], $operation['y']];
                }
            }
        }
        $expected = [];
        foreach ($case['lines'] as $line) {
            foreach ($line['glyphs'] as $glyph) {
                if (' ' !== $glyph['text']) {
                    $expected[] = [$glyph['text'], $glyph['x'], $glyph['y'] - $case['origin']];
                }
            }
        }
        $sort = static fn (array $a, array $b): int => ($a[2] <=> $b[2]) ?: ($a[1] <=> $b[1]);
        usort($expected, $sort);
        usort($actual, $sort);
        $this->assertCount(\count($expected), $actual);
        foreach ($expected as $index => [$text, $x, $y]) {
            $this->assertSame($text, $actual[$index][0]);
            $this->assertEqualsWithDelta($x, $actual[$index][1], .02);
            $this->assertEqualsWithDelta($y, $actual[$index][2], .02);
        }
        if ($case['markers']) {
            $item = $document->querySelector('li');
            $this->assertNotNull($item);
            $markers = $result->getBounds($item, 'marker');
            $this->assertNotEmpty($markers);
            foreach ($markers as $marker) {
                $this->assertEqualsWithDelta($case['markers'][0][1], $marker->y, .02);
                $this->assertEqualsWithDelta($case['markers'][0][3], $marker->height, .02);
            }
        }
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($root, $document->getElementById('root'));
    }

    public static function cases(): iterable
    {
        $reference = json_decode(file_get_contents(__DIR__.'/FloatWrappingCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($reference['cases'] as $case) {
            yield $case['name'].' '.implode('x', $case['viewport']) => [$case];
        }
    }
}
