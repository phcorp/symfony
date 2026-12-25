<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Resource;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingFrame;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class MaskImageRenderingTest extends TestCase
{
    public function testRatioOnlySvgUsesThePositioningAreaAndExplicitSizeUsesItsDimensions()
    {
        foreach (['viewBox="0 0 16 16"' => 32.0, 'viewBox="0 0 16 16" width="16" height="16"' => 16.0, 'viewBox="0 0 16 16" width="100%" height="100%"' => 32.0] as $attributes => $size) {
            $source = '<svg xmlns="http://www.w3.org/2000/svg" '.$attributes.'><circle cx="8" cy="8" r="8"/></svg>';
            $url = 'data:image/svg+xml,'.rawurlencode($source);
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#icon{width:48px;height:32px;background:red;mask-image:url("'.$url.'");mask-repeat:no-repeat}</style><div id="icon"></div>');
            $icon = $document->getElementById('icon');
            $before = $document->saveHtml();
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100));
            $masks = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-mask' === $operation['type']));
            $this->assertCount(1, $masks, $attributes);
            $this->assertSame($size, $masks[0]['pattern']['x']['size']);
            $this->assertSame($size, $masks[0]['pattern']['y']['size']);
            $this->assertSame('image/svg+xml', $masks[0]['source']['mime-type']);
            $this->assertSame('auto', $result->getComputedStyle($icon)['mask-size'] ?? 'auto');
            $this->assertSame(48.0, $result->getBounds($icon)[0]->width);
            $this->assertSame(32.0, $result->getBounds($icon)[0]->height);
            $this->assertSame($icon, $result->getElementAt(9, 9));
            $this->assertSame($before, $document->saveHtml());
        }
    }

    public function testMaskResourcesUseTheirStylesheetBaseAndKeepSourceDeclarations()
    {
        $requests = [];
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><rect width="16" height="16" opacity=".5"/></svg>';
        $resources = new ResourceLoader(static function (string $url) use (&$requests, $svg): ?string {
            $requests[] = $url;

            return match ($url) {
                'https://example.test/css/theme.css' => '#icon{width:32px;height:32px;background:red;mask:url(../images/icon.svg) no-repeat}',
                'https://example.test/images/icon.svg' => $svg,
                default => null,
            };
        });
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><link rel="stylesheet" href="https://example.test/css/theme.css"><div id="icon"></div>');
        $before = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, $resources));
        $masks = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-mask' === $operation['type']));
        $this->assertCount(1, $masks);
        $this->assertStringContainsString('opacity=".5"', $masks[0]['source']['data']);
        $this->assertSame(['https://example.test/css/theme.css', 'https://example.test/images/icon.svg'], $requests);
        $this->assertStringContainsString('https://example.test/images/icon.svg', $result->getComputedStyle($document->getElementById('icon'))['mask-image']);
        $this->assertSame($before, $document->saveHtml());
    }

    public function testUnavailableAndUnsafeMasksKeepTheirLayoutAndHitOwnership()
    {
        foreach (['missing.svg', 'file:///private/mask.svg', 'https://unavailable.example/mask.svg'] as $url) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#icon{width:32px;height:32px;background:red;mask-image:url("'.$url.'")}</style><div id="icon">Inside</div>');
            $icon = $document->getElementById('icon');
            $before = $document->saveHtml();
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100));
            $masks = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-mask' === $operation['type']));
            $this->assertCount(1, $masks);
            $this->assertNull($masks[0]['source']);
            $this->assertSame(32.0, $result->getBounds($icon)[0]->width);
            $this->assertSame(32.0, $result->getBounds($icon)[0]->height);
            $this->assertSame($icon, $result->getElementAt(9, 9));
            $this->assertSame($before, $document->saveHtml());
        }
    }

    public function testUnsupportedMaskFeaturesKeepTheExplicitNoMaskFallback()
    {
        foreach (['mask-image:url(one.svg),url(two.svg)', 'mask-image:linear-gradient(black,transparent)', 'mask-image:url(icon.svg);mask-mode:luminance', 'mask-image:url(#svg-mask)'] as $declaration) {
            $requests = [];
            $resources = new ResourceLoader(static function (string $url) use (&$requests): ?string {
                $requests[] = $url;

                return null;
            });
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#icon{width:32px;height:32px;background:red;'.$declaration.'}</style><div id="icon"></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, $resources));
            $this->assertSame([], $requests);
            $this->assertSame([], array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => str_contains($operation['type'], 'mask'))));
            $this->assertArrayHasKey('mask-image', $result->getComputedStyle($document->getElementById('icon')));
            $this->assertSame('rectangle', $result->getDisplayList()->getOperations()[0]['type']);
        }
    }

    public function testNewResourceContextsRefreshMasksWithoutSourceMutation()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#icon{width:32px;height:32px;mask-image:url(icon.svg)}</style><div id="icon"></div>');
        $before = $document->saveHtml();
        $renderer = new HtmlRenderer();
        foreach (['0', '1', '0'] as $alpha) {
            $calls = [];
            $resources = new ResourceLoader(static function (string $url) use (&$calls, $alpha): ?string {
                $calls[] = $url;

                return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><rect width="16" height="16" opacity="'.$alpha.'"/></svg>';
            });
            $result = $renderer->render($document, new RenderingContext(200, 100, null, $resources));
            $masks = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-mask' === $operation['type']));
            $this->assertCount(1, $masks);
            $this->assertStringContainsString('opacity="'.$alpha.'"', $masks[0]['source']['data']);
            $this->assertSame(['icon.svg'], $calls);
            $this->assertSame($before, $document->saveHtml());
        }
    }

    public function testMaskResourcesRespectExistingBytePixelAndAggregateSourceBudgets()
    {
        foreach ([['16', 32], ['5000', ResourceLoader::MAX_BYTES]] as [$size, $limit]) {
            $calls = [];
            $loader = new ResourceLoader(static function (string $url) use (&$calls, $size): ?string {
                $calls[] = $url;

                return '5000' === $size ? 'GIF89a'.pack('vv', 5000, 5000)."\x80\x00\x00\x00\x00\x00\xff\xff\xff;" : '<svg xmlns="http://www.w3.org/2000/svg" width="'.$size.'" height="'.$size.'"><rect width="'.$size.'" height="'.$size.'"/></svg>';
            }, $limit);
            $result = (new HtmlRenderer())->render('<!doctype html><style>div{width:32px;height:32px;mask-image:url(mask.svg)}</style><div></div>', new RenderingContext(200, 100, null, $loader));
            $masks = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-mask' === $operation['type']));
            $this->assertCount(1, $masks);
            $this->assertNull($masks[0]['source']);
            $this->assertSame(['mask.svg'], $calls);
        }
        $calls = [];
        $loader = new ResourceLoader(static function (string $url) use (&$calls): ?string {
            $calls[] = $url;

            return '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16"/></svg>';
        });
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>div{width:32px;height:32px}#a{mask-image:url(a.svg)}#b{mask-image:url(b.svg)}</style><div id="a"></div><div id="b"></div>');
        $before = $document->saveHtml();
        $result = (new RenderingFrame())->compute($document, new RenderingContext(200, 100, null, $loader), [], null, 0, new ResourceCollection($loader, 1));
        $masks = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-mask' === $operation['type']));
        $this->assertCount(2, $masks);
        $this->assertNotNull($masks[0]['source']);
        $this->assertNull($masks[1]['source']);
        $this->assertSame(['a.svg'], $calls);
        $this->assertSame($before, $document->saveHtml());
    }

    public function testNoMaskDoesNotRequestAnUnusedImage()
    {
        $requests = [];
        $resources = new ResourceLoader(static function (string $url) use (&$requests): ?string {
            $requests[] = $url;

            return null;
        });
        $result = (new HtmlRenderer())->render('<!doctype html><style>#icon{width:32px;height:32px;background:red;mask-image:url(unused.svg);mask:none}</style><div id="icon"></div>', new RenderingContext(200, 100, null, $resources));
        $this->assertSame([], $requests);
        $this->assertSame([], array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => str_contains($operation['type'], 'mask'))));
    }
}
