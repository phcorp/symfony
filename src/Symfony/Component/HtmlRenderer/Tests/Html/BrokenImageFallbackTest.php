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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Html\ShadowRoots;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingFrame;

final class BrokenImageFallbackTest extends TestCase
{
    #[DataProvider('provideFallbacks')]
    public function testFallbackGeometryPreservesSourceStylesAndOwnership(string $doctype, string $alt, string $extra, float $viewport, float $width, float $height, bool $indicator)
    {
        $document = \Dom\HTMLDocument::createFromString($doctype.'<style>html,body,p{margin:0;padding:0}p{font:16px/20px monospace}img{width:20px;height:20px;border:1px solid;'.$extra.'}</style><p>A <a href="https://example.test/image"><img id="image" alt="'.$alt.'"></a> Z</p>', \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $image = $document->getElementById('image');
        $result = (new HtmlRenderer())->render($document, self::context($viewport));
        $bounds = $result->getBounds($image)[0];
        $this->assertEqualsWithDelta($width, $bounds->width, 1 / 64);
        $this->assertEqualsWithDelta($height, $bounds->height, 1 / 64);
        $this->assertSame('20px', $result->getComputedStyle($image)['width']);
        $this->assertSame('20px', $result->getComputedStyle($image)['height']);
        $icons = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertCount($indicator ? 1 : 0, $icons);
        if ($indicator) {
            $this->assertSame([16.0, 16.0], [$icons[0]['width'], $icons[0]['height']]);
            $this->assertSame($image, $result->getElementAt($icons[0]['x'] + 8, $icons[0]['y'] + 8));
            if (str_contains($extra, 'direction:rtl')) {
                $this->assertEqualsWithDelta($bounds->x + $bounds->width - 17, $icons[0]['x'], 1 / 64);
            }
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && str_contains($operation['text'], 'missing')));
            if ('missing' === $alt) {
                $this->assertNotEmpty($text);
                $this->assertSame('https://example.test/image', $text[0]['href']);
            }
        }
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideFallbacks(): iterable
    {
        yield 'standards nonempty' => ['<!doctype html>', 'missing', '', 160.0, 85.4375, 22.0, true];
        yield 'zero font still contains indicator' => ['<!doctype html>', 'missing', 'font-size:0;line-height:0', 160.0, 18.0, 18.0, true];
        yield 'right to left' => ['<!doctype html>', 'missing', 'direction:rtl', 160.0, 85.4375, 22.0, true];
        yield 'no wrap' => ['<!doctype html>', 'one two three four', 'white-space:nowrap', 96.0, 175.390625, 22.0, true];
        yield 'standards empty' => ['<!doctype html>', '', '', 160.0, 22.0, 22.0, false];
        yield 'nonstrict remains atomic' => ['', 'missing', '', 160.0, 22.0, 22.0, false];
        yield 'authored inline block' => ['<!doctype html>', 'missing', 'display:inline-block', 160.0, 22.0, 22.0, true];
        yield 'authored block' => ['<!doctype html>', 'missing', 'display:block', 160.0, 22.0, 22.0, true];
        yield 'wrapping alternative' => ['<!doctype html>', 'one two three four', '', 96.0, 96.0, 62.0, true];
        yield 'minimum width remains active' => ['<!doctype html>', 'one two three four', 'min-width:120px', 160.0, 160.0, 42.0, true];
        yield 'inline aspect ratio is a used fallback override' => ['<!doctype html>', 'one two three four', 'aspect-ratio:2 / 1', 160.0, 160.0, 42.0, true];
        yield 'preserved alternative line break' => ['<!doctype html>', "one\ntwo three", 'white-space:pre', 96.0, 88.703125, 42.0, true];
        yield 'maximum width remains active' => ['<!doctype html>', 'one two three four', 'max-width:80px', 160.0, 82.0, 82.0, true];
    }

    public function testLoadedImagesKeepTheirReplacedSizingAndSource()
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20"><rect width="20" height="20" fill="red"/></svg>';
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>img{width:20px;height:20px;border:1px solid}</style><img id="image" alt="missing" src="data:image/svg+xml,'.rawurlencode($svg).'">');
        $image = $document->getElementById('image');
        $result = (new HtmlRenderer())->render($document, self::context(160));
        $this->assertSame(22.0, $result->getBounds($image)[0]->width);
        $this->assertSame(22.0, $result->getBounds($image)[0]->height);
        $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertCount(1, $operations);
        $this->assertStringContainsString('fill="red"', $operations[0]['data']);
        $this->assertSame('inline', $result->getComputedStyle($image)['display']);
    }

    public function testTheAlternativeTextOfABlockImageButtonFillsItsWidth()
    {
        foreach (['ltr' => [0.0, 108.0], 'rtl' => [184.0, 92.0]] as $direction => [$indicator, $center]) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}</style><input type="image" alt="Go" dir="'.$direction.'" style="display:block;width:200px;text-align:center">');
            $operations = (new HtmlRenderer())->render($document, self::context(400))->getDisplayList()->getOperations();
            $texts = array_values(array_filter($operations, static fn (array $operation): bool => 'text' === $operation['type']));
            $icons = array_values(array_filter($operations, static fn (array $operation): bool => 'svg' === $operation['type']));
            $this->assertCount(1, $texts);
            $this->assertCount(1, $icons);
            // Like Chrome, the line beside the 16px indicator spans the button, which centers the text in it
            $this->assertEqualsWithDelta($center, $texts[0]['x'] + $texts[0]['width'] / 2, 1 / 64, $direction);
            $this->assertEqualsWithDelta($indicator, $icons[0]['x'], 1 / 64, $direction);
        }
    }

    public function testComposedRenderingUsesTheSemanticSourceDocumentMode()
    {
        foreach (['<!doctype html>' => 85.4375, '' => 22.0] as $doctype => $width) {
            $document = \Dom\HTMLDocument::createFromString($doctype.'<style>html,body{margin:0}img{font:16px/20px monospace;width:20px;height:20px;border:1px solid}</style><img id="image" alt="missing">', \LIBXML_NOERROR);
            $source = $document->saveHtml();
            $image = $document->getElementById('image');
            $view = (new ShadowRoots())->createView($document);
            $result = (new RenderingFrame())->compute($document, self::context(160), [], null, 0, null, null, null, $view);
            $this->assertSame($document, $result->getDocument());
            $this->assertEqualsWithDelta($width, $result->getBounds($image)[0]->width, 1 / 64);
            $this->assertSame($source, $document->saveHtml());
        }
    }

    public function testImageOverflowIsAUserAgentDefaultThatAuthorsCanReset()
    {
        foreach (['' => 'clip', 'overflow:hidden' => 'hidden', 'overflow:visible' => 'visible', 'all:initial' => 'visible', 'all:unset' => 'visible'] as $declarations => $expected) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><img id="image" style="'.$declarations.'">');
            $result = (new HtmlRenderer())->render($document, self::context(160));
            $this->assertSame($expected, $result->getComputedStyle($document->getElementById('image'))['overflow'] ?? 'visible');
        }
    }

    private static function context(float $width): RenderingContext
    {
        $measurer = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return new TextMetrics(mb_strlen($text) * 9.6328125 * $font->size / 16, 15 * $font->size / 16, 4 * $font->size / 16, null, null, 19 * $font->size / 16);
            }
        };

        return new RenderingContext($width, 240, $measurer, null, null, new FontStyle('monospace', 16, 20));
    }
}
