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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class NumericPartContentTest extends TestCase
{
    #[DataProvider('provideContent')]
    public function testRangeThumbGeneratesIndependentTextFragments(string $content, string $expected, int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0}input::thumb{content:'.$content.';width:1ch;height:1lh;top:0;transform:none}</style><input id="r" type="range" value="5">', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $range = $document->getElementById('r');
        $result = $session->render();
        $text = array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text');
        $this->assertContains($expected, $text);
        $this->assertNotEmpty($result->getBounds($range, 'thumb'));
        $this->assertSame(0, $range->childElementCount);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($range, $document->getElementById('r'));
    }

    #[DataProvider('provideViewports')]
    public function testRangeFillUsesItsOwnPseudoStyleAndFractionalBounds(int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0}input::track-fill{width:30.25px;height:2.5px;top:0;background:red}</style><input id="r" type="range" value="50">', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $range = $document->getElementById('r');
        $result = $session->render();
        $bounds = $result->getBounds($range, 'track-fill');
        $this->assertCount(1, $bounds);
        $this->assertSame([30.25, 2.5], [$bounds[0]->width, $bounds[0]->height]);
        $this->assertSame([], $result->getBounds($range, 'bar-fill'));
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideHiddenParts')]
    public function testHiddenRangePartsGenerateNoBoxes(string $part, string $content, int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>input::'.$part.'{display:none;content:'.$content.'}</style><input id="r" type="range">', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $range = $document->getElementById('r');
        $result = $session->render();
        $this->assertSame([], $result->getBounds($range, $part));
        $text = array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text');
        $this->assertNotContains('X', $text);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideHiddenParts(): iterable
    {
        foreach (['track', 'track-fill', 'thumb'] as $part) {
            foreach (['"X"', 'none'] as $content) {
                foreach (self::provideViewports() as $viewport => [$width, $height, $resolution]) {
                    yield $part.' '.$content.' '.$viewport => [$part, $content, $width, $height, $resolution];
                }
            }
        }
    }

    public static function provideContent(): iterable
    {
        foreach (['"X"' => 'X', '"●"' => '●', 'attr(value)' => '5'] as $content => $expected) {
            foreach (self::provideViewports() as $viewport => [$width, $height, $resolution]) {
                yield $content.' '.$viewport => [$content, $expected, $width, $height, $resolution];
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
