<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ImagePaintPolicyTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testImageOperationsRetainTheCascadedSamplingAndOrientation(string $rendering, string $orientation, bool $inherited, int $width, int $height, int $dpr)
    {
        $data = file_get_contents(__DIR__.'/../Fixtures/quadrants.png');
        $css = 'image-rendering:'.$rendering.';image-orientation:'.$orientation;
        $html = '<!doctype html><div style="'.($inherited ? $css : '').'"><img id="image" src="data:image/png;base64,'.base64_encode($data).'" style="width:24px;height:32px;'.($inherited ? '' : $css).'"></div>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $element = $session->getDocument()->getElementById('image');
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'image' === $operation['type']));
        $this->assertCount(1, $operations);
        $this->assertSame(strtolower($rendering), $operations[0]['image-rendering'] ?? null);
        $this->assertSame(strtolower($orientation), $operations[0]['image-orientation'] ?? null);
        $this->assertSame($data, $operations[0]['data']);
        $this->assertSame('image/png', $operations[0]['mime-type']);
        $this->assertSame([24.0, 32.0], [$operations[0]['width'], $operations[0]['height']]);
        $this->assertSame($source, $session->getDocument()->saveHtml());
        $this->assertSame($element, $session->getDocument()->getElementById('image'));
        $wire = $operations;
        $wire[0]['data'] = base64_encode($wire[0]['data']);
        $this->assertSame($wire, json_decode(json_encode($wire, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION), true, 512, \JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('Symfony', json_encode($wire, \JSON_THROW_ON_ERROR));
        $element->setAttribute('style', 'width:24px;height:32px;image-rendering:auto;image-orientation:from-image');
        $result = $session->render();
        $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'image' === $operation['type']));
        $this->assertSame('auto', $operations[0]['image-rendering'] ?? null);
        $this->assertSame('from-image', $operations[0]['image-orientation'] ?? null);
        $this->assertSame($element, $session->getDocument()->getElementById('image'));
    }

    #[DataProvider('profiles')]
    public function testBorderImageSourcesRetainTheSameCascadedPolicy(string $rendering, string $orientation, bool $inherited, int $width, int $height, int $dpr)
    {
        $data = file_get_contents(__DIR__.'/../Fixtures/quadrants.png');
        $css = 'image-rendering:'.$rendering.';image-orientation:'.$orientation;
        $html = '<!doctype html><section style="'.($inherited ? $css : '').'"><div style="width:24px;height:32px;border:4px solid;border-image:url(data:image/png;base64,'.base64_encode($data).') 1 / 1 stretch;'.($inherited ? '' : $css).'"></div></section>';
        $result = new HtmlRenderer()->render($html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'border' === $operation['type']));
        $this->assertCount(1, $operations);
        $this->assertSame(strtolower($rendering), $operations[0]['source']['image-rendering'] ?? null);
        $this->assertSame(strtolower($orientation), $operations[0]['source']['image-orientation'] ?? null);
        $this->assertSame($data, $operations[0]['source']['data']);
        $this->assertSame('image/png', $operations[0]['source']['mime-type']);
    }

    public static function profiles(): iterable
    {
        foreach (['auto', 'pixelated', 'crisp-edges', 'PIXELATED'] as $rendering) {
            foreach (['from-image', 'none', 'NONE'] as $orientation) {
                foreach ([false, true] as $inherited) {
                    foreach ([[390, 844], [768, 1024], [1440, 900]] as [$width, $height]) {
                        foreach ([1, 2] as $dpr) {
                            yield $rendering.' '.$orientation.' '.(int) $inherited.' '.$width.' dpr'.$dpr => [$rendering, $orientation, $inherited, $width, $height, $dpr];
                        }
                    }
                }
            }
        }
    }
}
