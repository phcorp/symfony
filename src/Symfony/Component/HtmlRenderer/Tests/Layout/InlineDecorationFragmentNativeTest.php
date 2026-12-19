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
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class InlineDecorationFragmentNativeTest extends TestCase
{
    #[DataProvider('nativeScenes')]
    public function testDecoratedInlineFragmentsKeepChromeGeometry(array $scene, int $width, int $height, int $dpr)
    {
        $reference = $scene['rects'];
        $measurer = new InlineDecorationNativeTextMeasurer($reference);
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height, $measurer, null, null, null, ['resolution' => $dpr]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $span = $document->getElementById('span');
        $result = $session->render();
        $fragments = $result->getBounds($span);
        self::assertCount(\count($reference['fragments']), $fragments);
        foreach ($fragments as $index => $bounds) {
            self::assertEqualsWithDelta($reference['fragments'][$index][0], $bounds->x, 0.02, 'fragment x '.$index);
            self::assertEqualsWithDelta($reference['fragments'][$index][2], $bounds->width, 0.02, 'fragment width '.$index);
            self::assertEqualsWithDelta($reference['fragments'][$index][1], $bounds->y, 0.02, 'fragment y '.$index);
            self::assertEqualsWithDelta($reference['fragments'][$index][3], $bounds->height, 0.02, 'fragment height '.$index);
            if ($index) {
                self::assertEqualsWithDelta($reference['font']['lineHeight'], $bounds->y - $fragments[$index - 1]->y, 0.02, 'line advance '.$index);
            }
        }
        foreach ($reference['targets'] ?? [] as $id => $expected) {
            $owner = $document->getElementById($id);
            $actual = $result->getBounds($owner);
            self::assertCount(\count($expected), $actual, $id);
            usort($expected, static fn (array $a, array $b): int => [$a[1], $a[0], $a[2]] <=> [$b[1], $b[0], $b[2]]);
            usort($actual, static fn (Rect $a, Rect $b): int => [$a->y, $a->x, $a->width] <=> [$b->y, $b->x, $b->width]);
            foreach ($actual as $index => $bounds) {
                $anchor = $fragments[array_key_last($fragments)];
                $nativeAnchor = $reference['fragments'][array_key_last($reference['fragments'])];
                self::assertEqualsWithDelta($expected[$index][0] - $nativeAnchor[0], $bounds->x - $anchor->x, 0.02, $id.' relative fragment x '.$index);
                self::assertSame((int) floor($expected[$index][0] * $dpr), (int) floor($bounds->x * $dpr), $id.' device coverage start '.$index);
                self::assertSame((int) ceil(($expected[$index][0] + $expected[$index][2]) * $dpr), (int) ceil(($bounds->x + $bounds->width) * $dpr), $id.' device coverage end '.$index);
                self::assertEqualsWithDelta($expected[$index][2], $bounds->width, 0.02, $id.' fragment width '.$index);
                self::assertSame($owner, $result->hitTest($expected[$index][0] + $expected[$index][2] / 2, $expected[$index][1] + $expected[$index][3] / 2));
            }
            self::assertSame($owner, $document->getElementById($id));
        }
        foreach ($reference['paintDirections'] ?? [] as $id => $direction) {
            $owner = $document->getElementById($id);
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && $op['text'] === $owner->textContent));
            self::assertCount(1, $text);
            self::assertSame($direction, $text[0]['direction']);
            self::assertSame('rtl', $result->getComputedStyle($owner)['direction']);
        }
        $paragraph = $result->getBounds($document->getElementById('p'))[0];
        self::assertEqualsWithDelta($reference['paragraph'][2], $paragraph->width, 0.02);
        self::assertEqualsWithDelta($reference['paragraph'][3], $paragraph->height, 0.02);
        self::assertSame($reference['decoration']['mode'], $result->getComputedStyle($span)['box-decoration-break'] ?? 'slice');
        self::assertSame($span, $document->getElementById('span'));
        self::assertSame($source, $document->saveHtml());
        if (isset($reference['shapedRuns'])) {
            self::assertContains($document->getElementById('p')->textContent, $measurer->runRequests);
        }
    }

    public static function nativeScenes(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/InlineDecorationFragmentNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $scene) {
            foreach ($data['viewports'] as [$width, $height]) {
                foreach ($data['devicePixelRatios'] as $dpr) {
                    yield $scene['name'].' '.$width.' '.$dpr => [$scene, $width, $height, $dpr];
                }
            }
        }
    }
}

final class InlineDecorationNativeTextMeasurer implements TextRunMeasurerInterface
{
    public array $runRequests = [];

    private readonly MonospaceTextMeasurer $fallback;

    public function __construct(private readonly array $reference)
    {
        $this->fallback = new MonospaceTextMeasurer($reference['advance'] / $reference['font']['size']);
    }

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        $metrics = $this->fallback->measure($text, $font);
        $scale = $font->size / $this->reference['font']['size'];
        $lineBaseline = match ($font->lineHeight) {
            $this->reference['font']['lineHeight'] * $scale => $this->reference['font']['lineBaseline'] * $scale,
            $this->reference['font']['normalHeight'] * $scale => $this->reference['font']['normalBaseline'] * $scale,
            default => null,
        };
        $metrics = new TextMetrics($metrics->width, $this->reference['font']['ascent'] * $scale, $this->reference['font']['descent'] * $scale, $metrics->caretPositions, $metrics->atomicClusterBoundaries, $this->reference['font']['normalHeight'] * $scale, $metrics->glyphClusters, null, null, $lineBaseline);
        if ('rtl' !== $font->direction || !isset($this->reference['shapedRuns'][$text])) {
            return $metrics;
        }
        $record = $this->reference['shapedRuns'][$text];
        $advance = $this->reference['advance'];
        $clusters = [];
        foreach ($record['glyphs'] as $index => [$left, $width]) {
            $cluster = ['start' => $index, 'end' => $index + 1, 'bounds' => new Rect(round($left / $advance) * $advance * $scale, 0, $advance * $scale, $font->lineHeight)];
            if (isset($record['directions'][$index])) {
                $cluster['direction'] = $record['directions'][$index];
            }
            $clusters[] = $cluster;
        }
        $carets = array_map(static fn (float $position): float => round($position / $advance) * $advance * $scale, $record['carets']);

        return new TextMetrics($metrics->width, $metrics->ascent, $metrics->descent, $carets, null, $metrics->normalLineHeight, $clusters, null, null, $lineBaseline);
    }

    public function measureRun(string $text, FontStyle $font): TextMetrics
    {
        $this->runRequests[] = $text;
        $metrics = $this->measure($text, $font);

        if (null !== $metrics->glyphClusters) {
            return $metrics;
        }
        $run = $this->fallback->measureRun($text, $font);

        return new TextMetrics($metrics->width, $metrics->ascent, $metrics->descent, $run->caretPositions, $run->atomicClusterBoundaries, $metrics->normalLineHeight, $run->glyphClusters, null, null, $metrics->lineBaseline ?? null);
    }
}
