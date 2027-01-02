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
        $this->assertSame($svg, $data = $collection->load('icon.svg'));
        $this->assertSame(20.0, ImageResource::fromString($data)->width);
        $svg = '';
        $this->assertSame($data, $collection->load('icon.svg'));
        $this->assertNull($collection->load('missing'));
        $this->assertNull($collection->load('missing'));
        $this->assertSame(['icon.svg', 'missing'], $reads);
        $this->assertNull(new ResourceCollection(new ResourceLoader())->load('icon.svg'));
    }

    public function testRasterSourceRetainsTheOriginalBytes()
    {
        $data = file_get_contents(__DIR__.'/../Fixtures/quadrants.png');
        $collection = new ResourceCollection(new ResourceLoader());
        $source = 'data:image/png;base64,'.base64_encode($data);
        $this->assertSame($data, $collection->load($source));
        $this->assertSame($data, $collection->load($source));
        $this->assertSame($data, $collection->image($source)->data);
    }

    public function testRasterAndRawSvgShareTheBudgetBeforeRetention()
    {
        $data = file_get_contents(__DIR__.'/../Fixtures/quadrants.png');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="10"><rect width="20" height="10"/></svg>';
        $collection = new ResourceCollection(new ResourceLoader(), 4, \strlen($data) + \strlen($svg) - 1);
        $raster = 'data:image/png;base64,'.base64_encode($data);
        $vector = 'data:image/svg+xml,'.rawurlencode($svg);
        $this->assertNotNull($collection->image($raster));
        $this->assertNull($collection->load($vector));
        $this->assertNull($collection->load($vector));
        $this->assertSame('x', $collection->load('data:text/plain,x'));
        $this->assertNull(new ResourceCollection(new ResourceLoader())->load('data:image/png;base64,'.base64_encode(str_repeat('x', ResourceLoader::MAX_BYTES + 1))));
    }
}
