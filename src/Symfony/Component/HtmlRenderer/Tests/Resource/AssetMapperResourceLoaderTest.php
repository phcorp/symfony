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
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\MappedAsset;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Resource\AssetMapperResourceLoader;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class AssetMapperResourceLoaderTest extends TestCase
{
    protected function setUp(): void
    {
        if (!interface_exists(AssetMapperInterface::class)) {
            $this->markTestSkipped('The optional AssetMapper component is not installed.');
        }
    }

    public function testLoadsALogicalPath()
    {
        $loader = new AssetMapperResourceLoader($this->createAssetMapper());
        $this->assertSame('.card { color: cyan }', $loader->load('styles/card.css'));
    }

    public function testLoadsTheDigestedPublicPathOfAsset()
    {
        $loader = new AssetMapperResourceLoader($this->createAssetMapper());
        $this->assertSame('.card { color: cyan }', $loader->load('/assets/styles/card-abc123.css'));
        $this->assertSame('.card { color: cyan }', $loader->load('/assets/styles/card-abc123.css?v=1'), 'The query string is ignored.');
    }

    public function testReadsTheSourceWhenTheContentIsNotCompiled()
    {
        $file = tempnam(sys_get_temp_dir(), 'html-renderer');
        file_put_contents($file, 'p { color: red }');
        try {
            $assetMapper = $this->createStub(AssetMapperInterface::class);
            $assetMapper->method('getAsset')->willReturn(new MappedAsset('raw.css', $file, '/assets/raw-1.css', '/assets/raw.css'));
            $this->assertSame('p { color: red }', (new AssetMapperResourceLoader($assetMapper))->load('raw.css'));
        } finally {
            unlink($file);
        }
    }

    public function testRefusesASourceLargerThanTheResourceLimit()
    {
        $file = tempnam(sys_get_temp_dir(), 'html-renderer');
        $handle = fopen($file, 'w');
        ftruncate($handle, ResourceLoader::MAX_BYTES + 1);
        fclose($handle);
        try {
            $assetMapper = $this->createStub(AssetMapperInterface::class);
            $assetMapper->method('getAsset')->willReturn(new MappedAsset('big.css', $file, '/assets/big-1.css', '/assets/big.css'));
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('The resource "big.css" is larger than 8388608 bytes.');
            (new AssetMapperResourceLoader($assetMapper))->load('big.css');
        } finally {
            unlink($file);
        }
    }

    public function testRejectsAStreamAsTheMappedSource()
    {
        $assetMapper = $this->createStub(AssetMapperInterface::class);
        $assetMapper->method('getAsset')->willReturn(new MappedAsset('raw.css', 'data:text/plain,p%20%7B%20color:%20red%20%7D', '/assets/raw-1.css', '/assets/raw.css'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The resource "raw.css" has no readable local source.');
        (new AssetMapperResourceLoader($assetMapper))->load('raw.css');
    }

    public function testThrowsForAnUnmappedStylesheet()
    {
        $loader = new AssetMapperResourceLoader($this->createAssetMapper());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The resource "missing.css" is not a mapped asset.');
        $loader->load('missing.css');
    }

    private function createAssetMapper(): AssetMapperInterface
    {
        $asset = new MappedAsset('styles/card.css', '/app/assets/styles/card.css', '/assets/styles/card-abc123.css', '/assets/styles/card.css', '.card { color: cyan }', 'abc123');
        $assetMapper = $this->createStub(AssetMapperInterface::class);
        $assetMapper->method('getAsset')->willReturnCallback(static fn (string $path) => 'styles/card.css' === $path ? $asset : null);
        $assetMapper->method('allAssets')->willReturn([$asset]);

        return $assetMapper;
    }
}
