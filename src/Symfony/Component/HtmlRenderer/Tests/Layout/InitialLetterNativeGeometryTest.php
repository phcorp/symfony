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
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class InitialLetterNativeGeometryTest extends TestCase
{
    #[DataProvider('cases')]
    public function testUsedGlyphInkAndBodyLayoutMatchNativeChrome(array $case)
    {
        [$width, $height, $dpr] = $case['viewport'];
        $measurer = new InitialLetterMetricFixture($case);
        $document = \Dom\HTMLDocument::createFromString($case['html'], \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $context = new RenderingContext($width, $height, $measurer, null, new InitialLetterLayoutUnitMetrics(), new FontStyle('monospace', 16, 16), ['resolution' => $dpr]);
        $result = new HtmlRenderer()->render($document, $context);
        $paragraph = $document->querySelector('p');
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        if ('preceding-float' === $case['mode']) {
            $this->assertSame('F', $text[0]['text']);
            array_shift($text);
        }
        $this->assertSame($case['initialText'] ?? 'R', $text[0]['text']);
        if ('normal' === $case['value']) {
            $this->assertSame(16.0, $text[0]['font-size']);
            $this->assertSame(13.0, $text[0]['baseline']);
        } else {
            $bounds = $result->getBounds($paragraph->firstChild, 'first-letter');
            $this->assertNotEmpty($bounds);
            $box = $bounds[0];
            foreach ([$box->x, $box->y, $box->width, $box->height] as $index => $value) {
                $this->assertEqualsWithDelta($case['boxes'][0]['bounds'][$index], $value, 1e-9, 'Initial ink box coordinate '.$index);
            }
            $this->assertEqualsWithDelta($case['fitted']['size'], $text[0]['font-size'], 1e-9);
            $this->assertEqualsWithDelta($case['boxes'][1]['bounds'][0], $text[0]['x'], 1e-9);
            $this->assertEqualsWithDelta($case['boxes'][1]['bounds'][1] + $case['fitted']['letter']['fontAscent'], $text[0]['baseline'], 1e-9);
            $this->assertEqualsWithDelta($case['fitted']['letter']['advance'], $text[0]['width'], 1e-9);
        }
        $this->assertEqualsWithDelta($case['paragraph'][3], $result->getBounds($paragraph)[0]->height, .02);
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('linkedInitials')]
    public function testBlankGlyphBearingsDoNotStealHitsFromANeighboringFloat(array $case)
    {
        [$width, $height, $dpr] = $case['viewport'];
        $document = \Dom\HTMLDocument::createFromString($case['html']);
        $source = $document->saveHtml();
        $result = new HtmlRenderer()->render($document, new RenderingContext($width, $height, new InitialLetterMetricFixture($case), null, new InitialLetterLayoutUnitMetrics(), new FontStyle('monospace', 16, 16), ['resolution' => $dpr]));
        foreach ($case['hitPoints'] as [$x, $y, $id]) {
            $this->assertSame($document->getElementById($id), $result->getElementAt($x, $y), 'Source element at '.$x.','.$y);
        }
        $this->assertSame($source, $document->saveHtml());
    }

    public static function linkedInitials(): iterable
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/InitialLetterNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($fixture['cases'] as $case) {
            if (\in_array($case['mode'], ['linked-hit', 'linked-no-initial'], true)) {
                yield implode('x', $case['viewport']).' '.$case['mode'] => [$case];
            }
        }
    }

    #[DataProvider('decoratedInitials')]
    public function testInitialBorderBelongsToTheInkBoxOnce(array $case)
    {
        [$width, $height, $dpr] = $case['viewport'];
        $result = new HtmlRenderer()->render($case['html'], new RenderingContext($width, $height, new InitialLetterMetricFixture($case), null, new InitialLetterLayoutUnitMetrics(), new FontStyle('monospace', 16, 16), ['resolution' => $dpr]));
        $borders = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'border' === $operation['type']));
        $this->assertCount(1, $borders);
        foreach (['x', 'y', 'width', 'height'] as $index => $field) {
            $this->assertEqualsWithDelta($case['boxes'][0]['bounds'][$index], $borders[0][$field], 1e-9);
        }
    }

    public static function decoratedInitials(): iterable
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/InitialLetterNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($fixture['cases'] as $case) {
            if ('border' === $case['mode']) {
                yield implode('x', $case['viewport']).' '.$case['mode'] => [$case];
            }
        }
    }

    #[DataProvider('bodyFlows')]
    public function testEveryVisibleBodyGlyphFlowsBesideTheInitialAsInChrome(array $case)
    {
        [$width, $height, $dpr] = $case['viewport'];
        $measurer = new InitialLetterMetricFixture($case);
        $result = new HtmlRenderer()->render($case['html'], new RenderingContext($width, $height, $measurer, null, new InitialLetterLayoutUnitMetrics(), new FontStyle('monospace', 16, 16), ['resolution' => $dpr]));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        if ('preceding-float' === $case['mode']) {
            array_shift($text);
        }
        array_shift($text);
        $glyphs = [];
        foreach ($text as $operation) {
            $font = new FontStyle($operation['font-family'], $operation['font-size'], 16, 400, $operation['direction']);
            $run = $measurer->measure($operation['text'], $font);
            $prefix = '';
            foreach (str_split($operation['text']) as $index => $glyph) {
                if (!ctype_space($glyph)) {
                    $glyphs[] = [$glyph, $operation['x'] + (isset($run->glyphClusters[$index]) ? $run->glyphClusters[$index]['bounds']->x : $measurer->measure($prefix, $font)->width), $operation['baseline']];
                }
                $prefix .= $glyph;
            }
        }
        $this->assertSame(array_column($case['bodyGlyphs'], 0), array_column($glyphs, 0));
        foreach ($case['bodyGlyphs'] as $index => $glyph) {
            $this->assertEqualsWithDelta($glyph[1], $glyphs[$index][1], 1 / 64 + 1e-9, 'Body glyph '.$index.' horizontal origin');
            $this->assertEqualsWithDelta($glyph[2], $glyphs[$index][2], 1e-9, 'Body glyph '.$index.' baseline');
        }
    }

    public static function bodyFlows(): iterable
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/InitialLetterNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($fixture['cases'] as $case) {
            if (isset($case['bodyGlyphs'])) {
                yield implode('x', $case['viewport']).' '.$case['value'].' '.$case['mode'] => [$case];
            }
        }
    }

    #[DataProvider('nestedFonts')]
    public function testNestedFontDoesNotMoveTheContainingBlockCapitalAlignment(array $case)
    {
        [$width, $height, $dpr] = $case['viewport'];
        $document = \Dom\HTMLDocument::createFromString($case['html']);
        $source = $document->saveHtml();
        $result = new HtmlRenderer()->render($document, new RenderingContext($width, $height, new InitialLetterMetricFixture($case), null, new InitialLetterLayoutUnitMetrics(), new FontStyle('monospace', 16, 16), ['resolution' => $dpr]));
        $bounds = $result->getBounds($document->querySelector('span')->firstChild, 'first-letter')[0];
        foreach ([$bounds->x, $bounds->y, $bounds->width, $bounds->height] as $index => $value) {
            $this->assertEqualsWithDelta($case['boxes'][0]['bounds'][$index], $value, 1e-9);
        }
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertEqualsWithDelta($case['fitted']['size'], $text[0]['font-size'], 1e-9);
        $this->assertSame(24.0, $text[1]['font-size']);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function nestedFonts(): iterable
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/InitialLetterNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($fixture['cases'] as $case) {
            if ('nested-large' === $case['mode']) {
                yield implode('x', $case['viewport']).' '.$case['mode'] => [$case];
            }
        }
    }

    public static function cases(): iterable
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/InitialLetterNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($fixture['cases'] as $case) {
            if (\in_array($case['mode'], ['nested-large', 'linked-hit', 'linked-no-initial'], true)) {
                continue;
            }
            yield implode('x', $case['viewport']).' '.$case['value'].' '.$case['mode'] => [$case];
        }
    }
}

final class InitialLetterMetricFixture implements TextMeasurerInterface
{
    public function __construct(private readonly array $case)
    {
    }

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        $ratio = $font->size / 16;
        $width = 0.0;
        preg_match_all('/\\X/u', $text, $glyphs);
        foreach ($glyphs[0] as $glyph) {
            $width += preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $glyph) ? $font->size : $this->case['capMetrics']['advance'] * $ratio;
        }
        $ascent = 14.5 * $ratio;
        $descent = 4.5 * $ratio;
        $normal = 19 * $ratio;
        // Chrome's ascent, descent and normal line height of the 8px monospace font of the ruby annotations
        if (8.0 === $font->size) {
            $ascent = 7.0;
            $descent = 2.0;
            $normal = 9.0;
        }
        $ink = null;
        if ('H' === $text || ($this->case['initialText'] ?? 'R') === $text) {
            $metrics = null;
            if (16.0 === $font->size) {
                $metrics = 'H' === $text ? $this->case['capMetrics'] : $this->case['letterMetrics'];
            } elseif (abs($font->size - $this->case['fitted']['size']) < 1e-9) {
                $metrics = $this->case['fitted']['H' === $text ? 'cap' : 'letter'];
                $ascent = $metrics['fontAscent'];
                $descent = $metrics['fontDescent'];
                $normal = $ascent + $descent;
            }
            if (null !== $metrics) {
                $width = $metrics['advance'];
                $ink = new Rect(-$metrics['left'], -$metrics['inkAscent'], $metrics['left'] + $metrics['right'], $metrics['inkAscent'] + $metrics['inkDescent']);
            }
        }

        $clusters = null;
        if (16.0 === $font->size && 'rtl' === $font->direction && isset($this->case['shapedRuns'][$text])) {
            $clusters = [];
            foreach ($this->case['shapedRuns'][$text] as $index => [$left, $advance]) {
                $clusters[] = ['start' => $index, 'end' => $index + 1, 'bounds' => new Rect($left, 0, $advance, $font->lineHeight)];
            }
        }

        return new TextMetrics($width, $ascent, $descent, null, null, $normal, $clusters, $this->case['capMetrics']['inkAscent'] * $ratio, $ink);
    }
}

final class InitialLetterLayoutUnitMetrics implements LayoutMetricsInterface
{
    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        return $resolved;
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
        return match ($property) {
            'text-hit-top' => floor($length),
            'initial-letter-ink-start' => floor($length * 64) / 64,
            'initial-letter-ink-end' => ceil($length * 64) / 64,
            default => $length,
        };
    }

    public function outsideMarkerGutter(float $naturalGroupWidth): float
    {
        return $naturalGroupWidth;
    }

    public function scrollbarThickness(bool $vertical, bool $thin = false): float
    {
        return 0.0;
    }

    public function distribute(array $lengths, bool $vertical): array
    {
        return $lengths;
    }
}
