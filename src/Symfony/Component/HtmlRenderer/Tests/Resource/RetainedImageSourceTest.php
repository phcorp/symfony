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
use Symfony\Component\HtmlRenderer\Resource\ImageResource;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class RetainedImageSourceTest extends TestCase
{
    public function testAuthorizedSourcesAndMissingAddressesAreReadOnce()
    {
        $reads = [];
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="10"><rect width="20" height="10" fill="red"/></svg>';
        $collection = new ResourceCollection(new ResourceLoader(static function (string $source) use (&$reads, &$svg): string {
            $reads[] = $source;

            return 'icon.svg' === $source ? $svg : '';
        }));
        self::assertSame($svg, $data = $collection->load('icon.svg'));
        self::assertSame(20.0, ImageResource::fromString($data)->width);
        $svg = '';
        self::assertSame($data, $collection->load('icon.svg'));
        self::assertNull($collection->load('missing'));
        self::assertNull($collection->load('missing'));
        self::assertSame(['icon.svg', 'missing'], $reads);
        self::assertNull(new ResourceCollection(new ResourceLoader())->load('icon.svg'));
    }

    public function testRasterSourceRetainsTheOriginalBytes()
    {
        $data = file_get_contents(__DIR__.'/../Fixtures/quadrants.png');
        $collection = new ResourceCollection(new ResourceLoader());
        $source = 'data:image/png;base64,'.base64_encode($data);
        self::assertSame($data, $collection->load($source));
        self::assertSame($data, $collection->load($source));
        self::assertSame($data, $collection->image($source)->data);
    }

    public function testRasterAndRawSvgShareTheBudgetBeforeRetention()
    {
        $data = file_get_contents(__DIR__.'/../Fixtures/quadrants.png');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="10"><rect width="20" height="10"/></svg>';
        $collection = new ResourceCollection(new ResourceLoader(), 4, \strlen($data) + \strlen($svg) - 1);
        $raster = 'data:image/png;base64,'.base64_encode($data);
        $vector = 'data:image/svg+xml,'.rawurlencode($svg);
        self::assertNotNull($collection->image($raster));
        self::assertNull($collection->load($vector));
        self::assertNull($collection->load($vector));
        self::assertSame('x', $collection->load('data:text/plain,x'));
        self::assertNull(new ResourceCollection(new ResourceLoader())->load('data:image/png;base64,'.base64_encode(str_repeat('x', ResourceLoader::MAX_BYTES + 1))));
    }
}
