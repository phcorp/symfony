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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingFrame;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class ImageSetResolutionTest extends TestCase
{
    private const ONE = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="red"/></svg>';
    private const TWO = '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"><rect width="32" height="32" fill="blue"/></svg>';

    #[DataProvider('provideResolutions')]
    public function testBackgroundGeometryAndBorderSourceUseContextResolution(mixed $resolution, string $expected)
    {
        $reads = [];
        $loader = new ResourceLoader(static function (string $url) use (&$reads): ?string {
            $reads[] = $url;

            return match ($url) {
                'one.svg' => self::ONE, 'two.svg' => self::TWO, default => null,
            };
        });
        $html = '<!doctype html><style>#box{width:40px;height:20px;border:2px solid;background-image:image-set(url(one.svg) 1x,url(two.svg) 2x);border-image-source:image-set(url(one.svg) 1x,url(two.svg) 2x)}</style><div id="box"></div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(100, 100, null, $loader, null, null, ['resolution' => $resolution], ''));
        $source = $session->getDocument()->saveHtml();
        $operations = $session->render()->getDisplayList()->getOperations();
        $backgrounds = array_values(array_filter($operations, static fn (array $op): bool => 'background-image' === $op['type']));
        $borders = array_values(array_filter($operations, static fn (array $op): bool => 'border' === $op['type']));
        $this->assertCount(1, $backgrounds);
        $this->assertCount(1, $borders);
        $this->assertSame('two' === $expected ? self::TWO : self::ONE, $backgrounds[0]['data']);
        $this->assertSame($backgrounds[0]['data'], $borders[0]['source']['data']);
        $this->assertSame('two' === $expected ? 32. : 16., $backgrounds[0]['pattern']['x']['size']);
        $this->assertSame([$expected.'.svg'], $reads);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public static function provideResolutions(): iterable
    {
        yield [1., 'one'];
        yield [1.5, 'two'];
        yield [2, 'two'];
        yield [3., 'two'];
        foreach ([null, 0., -1., \INF, \NAN, '2', ['value' => '2dppx']] as $fallback) {
            yield [$fallback, 'one'];
        }
    }

    #[DataProvider('provideVectorDimensions')]
    public function testVectorDimensionsDoNotChangeWithAnImageSetDensity(string $svg, float $width, float $height, float $resolution)
    {
        $loader = new ResourceLoader(static fn (string $url): string => $svg);
        $result = (new HtmlRenderer())->render('<!doctype html><div style="width:40px;height:20px;background-image:url(vector.svg)"></div><div style="width:40px;height:20px;background-image:image-set(url(vector.svg) 2x)"></div>', new RenderingContext(100, 100, null, $loader, null, null, ['resolution' => $resolution], ''));
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'background-image' === $op['type']));
        $this->assertCount(2, $images);
        $this->assertSame($svg, $images[1]['data']);
        foreach ($images as $image) {
            $this->assertSame([$width, $height], [$image['pattern']['x']['size'], $image['pattern']['y']['size']]);
        }
    }

    public static function provideVectorDimensions(): iterable
    {
        foreach ([1., 2., 3.] as $resolution) {
            yield [self::TWO, 32., 32., $resolution];
            yield ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 12"><rect width="24" height="12" fill="blue"/></svg>', 24., 12., $resolution];
            yield ['<svg xmlns="http://www.w3.org/2000/svg"><rect width="300" height="150" fill="blue"/></svg>', 300., 150., $resolution];
        }
    }

    public function testRasterDensityStillAffectsItsNaturalTile()
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZlS8AAAAASUVORK5CYII=', true);
        $loader = new ResourceLoader(static fn (string $url): string => $png);
        $result = (new HtmlRenderer())->render('<!doctype html><div style="width:40px;height:20px;background-image:image-set(url(tile.png) 2x)"></div>', new RenderingContext(100, 100, null, $loader, null, null, ['resolution' => 2.], ''));
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'background-image' === $op['type']));
        $this->assertCount(1, $images);
        $this->assertSame('image/png', $images[0]['mime-type']);
        $this->assertSame($png, $images[0]['data']);
        $this->assertSame([.5, .5], [$images[0]['pattern']['x']['size'], $images[0]['pattern']['y']['size']]);
    }

    public function testSelectedGradientUsesTheSharedParserAndReceivingCurrentColor()
    {
        $html = '<!doctype html><div style="width:40px;height:20px;border:2px solid;color:lime;background-image:image-set(linear-gradient(currentColor,blue) 1x,url(two.svg) 2x);border-image-source:image-set(linear-gradient(currentColor,blue) 1x,url(two.svg) 2x)"></div>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(100, 100, null, null, null, null, [], ''));
        $gradients = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'gradient' === $op['type']));
        $this->assertCount(1, $gradients);
        $this->assertSame([[0., 1., 0.], 1.], $gradients[0]['gradient']['stops'][0][0]);
        $borders = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'border' === $op['type']));
        $this->assertSame('gradient', $borders[0]['source']['type']);
        $this->assertSame([[0., 1., 0.], 1.], $borders[0]['source']['gradient']['stops'][0][0]);
    }

    public function testSelectedQuotedResourceKeepsItsStylesheetBase()
    {
        $reads = [];
        $loader = new ResourceLoader(static function (string $url) use (&$reads): ?string {
            $reads[] = $url;

            return match ($url) {
                '/css/app.css' => '#box{width:40px;height:20px;background-image:image-set("one.svg" 1x,"two.svg" 2x)}',
                '/css/one.svg' => self::ONE,
                '/css/two.svg' => self::TWO,
                default => null,
            };
        });
        $result = (new HtmlRenderer())->render('<!doctype html><link rel="stylesheet" href="/css/app.css"><div id="box"></div>', new RenderingContext(100, 100, null, $loader, null, null, ['resolution' => 2.], ''));
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'background-image' === $op['type']));
        $this->assertSame(self::TWO, $images[0]['data']);
        $this->assertSame(['/css/app.css', '/css/two.svg'], $reads);
        $this->assertSame('image-set("/css/one.svg" 1x, "/css/two.svg" 2x)', $result->getComputedStyle($result->getDocument()->querySelector('#box'))['background-image']);
    }

    public function testUnavailableSelectedResourceKeepsAllocationAndUsesTheExistingResourceLimit()
    {
        $loader = new ResourceLoader(static fn (string $url): ?string => match ($url) {
            'one.svg' => self::ONE, 'two.svg' => self::TWO, default => null,
        }, \strlen(self::ONE));
        $result = (new HtmlRenderer())->render('<!doctype html><div id="box" style="width:40px;height:20px;border:2px solid;background-image:image-set(url(one.svg) 1x,url(two.svg) 2x);border-image-source:image-set(url(one.svg) 1x,url(two.svg) 2x)"></div>', new RenderingContext(100, 100, null, $loader, null, null, ['resolution' => 2.], ''));
        $operations = $result->getDisplayList()->getOperations();
        $this->assertSame([], array_values(array_filter($operations, static fn (array $op): bool => 'background-image' === $op['type'])));
        $borders = array_values(array_filter($operations, static fn (array $op): bool => 'border' === $op['type']));
        $this->assertCount(1, $borders);
        $this->assertArrayNotHasKey('source', $borders[0]);
        $bounds = $result->getBounds($result->getDocument()->querySelector('#box'))[0];
        $this->assertSame([44., 24.], [$bounds->width, $bounds->height]);
    }

    public function testRetainedFrameAndFreshFrameAgreeWhenOnlyResolutionChanges()
    {
        $reads = [];
        $loader = new ResourceLoader(static function (string $url) use (&$reads): ?string {
            $reads[] = $url;

            return match ($url) {
                'one.svg' => self::ONE, 'two.svg' => self::TWO, default => null,
            };
        });
        $resources = new ResourceCollection($loader);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="width:40px;height:20px;background-image:image-set(url(one.svg) 1x,url(two.svg) 2x)"></div>');
        $source = $document->saveHtml();
        $frame = new RenderingFrame(true);
        $measurer = new MonospaceTextMeasurer();
        $font = new FontStyle();
        foreach ([2., 2., 2., 1., 1., 2., 2.] as $resolution) {
            $context = new RenderingContext(100, 100, $measurer, $loader, null, $font, ['resolution' => $resolution], '');
            $result = $frame->compute($document, $context, [], null, 0, $resources);
            $fresh = (new RenderingFrame())->compute($document, $context, [], null, 0, $resources);
            $this->assertSame($fresh->getDisplayList()->getOperations(), $result->getDisplayList()->getOperations());
            $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'background-image' === $op['type']));
            $this->assertSame(2. === $resolution ? self::TWO : self::ONE, $images[0]['data']);
            $this->assertSame($document, $result->getDocument());
        }
        $this->assertSame(['two.svg', 'one.svg'], $reads);
        $this->assertSame($source, $document->saveHtml());
    }

    public function testReusedSessionChangesSourceAtTwoOneTwoWithoutChangingTheDom()
    {
        $reads = [];
        $loader = new ResourceLoader(static function (string $url) use (&$reads): ?string {
            $reads[] = $url;

            return match ($url) {
                'one.svg' => self::ONE,'two.svg' => self::TWO,default => null,
            };
        });
        $session = (new HtmlRenderer())->createSession('<!doctype html><div style="width:40px;height:20px;background-image:image-set(url(one.svg) 1x,url(two.svg) 2x)"></div>', new RenderingContext(100, 100, null, $loader, null, null, ['resolution' => 2.], ''));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        foreach ([2., 1., 2.] as $resolution) {
            $session->setContext(new RenderingContext(100, 100, null, $loader, null, null, ['resolution' => $resolution], ''));
            $images = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'background-image' === $op['type']));
            $this->assertSame(2. === $resolution ? self::TWO : self::ONE, $images[0]['data']);
            $this->assertSame($document, $session->getDocument());
            $this->assertSame($source, $document->saveHtml());
        }
        $this->assertSame(['two.svg', 'one.svg'], $reads);
    }
}
