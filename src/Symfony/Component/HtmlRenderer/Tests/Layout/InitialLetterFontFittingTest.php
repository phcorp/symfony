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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\InitialLetterTextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class InitialLetterFontFittingTest extends TestCase
{
    public function testDeviceChoosesAnAvailableFontWhileTheEngineOwnsCssExclusion()
    {
        $measurer = new class implements InitialLetterTextMeasurerInterface {
            public array $requests = [];

            public function fitInitialLetter(FontStyle $font, float $capHeight): FontStyle
            {
                $this->requests[] = [$font->family, $font->size, $capHeight];

                return new FontStyle('Discrete', 32, 48, 400, $font->direction, 'italic');
            }

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                if ('Discrete' === $font->family) {
                    return new TextMetrics('' === $text ? 0 : 24.25, 40, 8, null, null, 48, null, 32, new Rect(-2.125, -29.375, 22.625, 34.875));
                }

                return new TextMetrics((preg_match_all('/\\X/u', $text) ?: 0) * $font->size / 2, $font->size * .8, $font->size * .2, null, null, 20.0 === $font->size ? 100.0 : null, null, $font->size * .8);
            }
        };
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}p{margin:0;width:160px}p::first-letter{initial-letter:4;font-weight:bold;font-size:20px}</style><p>Ruby letters begin this paragraph beside the initial.</p>');
        $source = $document->saveHtml();
        $result = new HtmlRenderer()->render($document, new RenderingContext(390, 844, $measurer));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame('Discrete', $text[0]['font-family']);
        $this->assertSame([400, 'italic'], [$text[0]['font-weight'], $text[0]['font-style']]);
        $this->assertSame([['monospace', 20.0, 60.8]], $measurer->requests);
        $this->assertSame([32.0, 2.125, 32.0, 24.25], [$text[0]['font-size'], $text[0]['x'], $text[0]['baseline'], $text[0]['width']]);
        $this->assertSame([2.625, 34.875], [$text[0]['y'], $text[0]['height']]);
        $box = $result->getBounds($document->querySelector('p')->firstChild, 'first-letter')[0];
        $this->assertSame([0.0, 2.625, 22.625, 34.875], [$box->x, $box->y, $box->width, $box->height]);
        $this->assertSame(20.0, $result->getBounds($document->querySelector('p')->firstChild, 'first-letter')[1]->height);
        $this->assertSame('monospace', $text[1]['font-family']);
        $this->assertSame(16.0, $text[1]['font-size']);
        $this->assertSame(22.625, $text[1]['x']);
        $this->assertSame($source, $document->saveHtml());
    }
}
