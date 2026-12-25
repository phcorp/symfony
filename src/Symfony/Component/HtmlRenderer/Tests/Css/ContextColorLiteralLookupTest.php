<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ContextColorLiteralLookupTest extends TestCase
{
    #[DataProvider('provideProfiles')]
    public function testLiteralAndFunctionalColorsUseTheSameExplicitLookup(string $value, string $profile, int $width, int $height, int $resolution)
    {
        $lookup = match ($profile) {
            'override' => static fn (string $name, string $scheme): ?array => 'blue' === $name ? [[0.25, 0.5, 0.75], 1.0] : null,
            'standard' => static fn (string $name, string $scheme): ?array => 'blue' === $name ? [[0, 0, 1], 1] : null,
            'none' => null,
            default => throw new \LogicException('Unknown color lookup profile.'),
        };
        $context = new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution], null, [], null, null, $lookup);
        $html = '<!doctype html><p id="literal" style="--ink:blue;color:'.$value.';background-color:'.$value.';border:1px solid '.$value.'">Literal</p><p id="function" style="color:color-mix(in srgb,blue 100%,black 0%)">Function</p>';
        $session = new HtmlRenderer()->createSession($html, $context);
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        $element = $document->getElementById('literal');
        $style = $result->getComputedStyle($element);
        $expected = 'override' === $profile ? '#4080bf' : '#0000ff';
        foreach (['color', 'background-color', 'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color'] as $property) {
            $this->assertSame($expected, ColorValue::stringify(ColorValue::parse($style[$property])), $property);
        }
        $this->assertSame($expected, ColorValue::stringify(ColorValue::parse($result->getComputedStyle($document->getElementById('function'))['color'])));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type'] && 'Literal' === $operation['text']));
        $this->assertCount(1, $text);
        $this->assertSame($expected, ColorValue::stringify(ColorValue::parse($text[0]['color'])));
        $this->assertSame($result, $session->render());
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideValues')]
    public function testAStandardLookupKeepsExistingComputedDataAndPaint(string $value, int $width, int $height, int $resolution)
    {
        $context = new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]);
        $session = new HtmlRenderer()->createSession('<!doctype html><p id="literal" style="--ink:blue;color:'.$value.';background-color:'.$value.';border:1px solid '.$value.'">Literal</p>', $context);
        $document = $session->getDocument();
        $element = $document->getElementById('literal');
        $source = $document->saveHtml();
        $before = $session->render();
        $lookup = static fn (string $name, string $scheme): ?array => 'blue' === $name ? [[0, 0, 1], 1] : null;
        $session->setContext(new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution], null, [], null, null, $lookup));
        $after = $session->render();
        $this->assertSame($before->getComputedStyle($element), $after->getComputedStyle($element));
        $this->assertSame($before->getDisplayList()->getOperations(), $after->getDisplayList()->getOperations());
        $this->assertEquals($before->getBounds($element), $after->getBounds($element));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideValues(): iterable
    {
        foreach (['blue', 'BlUe', 'var(--ink)'] as $value) {
            foreach (['mobile' => [390, 844], 'tablet' => [768, 1024], 'desktop' => [1440, 900]] as $viewport => [$width, $height]) {
                foreach ([1, 2] as $resolution) {
                    yield $value.' '.$viewport.' @'.$resolution => [$value, $width, $height, $resolution];
                }
            }
        }
    }

    public static function provideProfiles(): iterable
    {
        foreach (['blue', 'BlUe', 'var(--ink)'] as $value) {
            foreach (['none', 'standard', 'override'] as $profile) {
                foreach (['mobile' => [390, 844], 'tablet' => [768, 1024], 'desktop' => [1440, 900]] as $viewport => [$width, $height]) {
                    foreach ([1, 2] as $resolution) {
                        yield $value.' '.$profile.' '.$viewport.' @'.$resolution => [$value, $profile, $width, $height, $resolution];
                    }
                }
            }
        }
    }
}
