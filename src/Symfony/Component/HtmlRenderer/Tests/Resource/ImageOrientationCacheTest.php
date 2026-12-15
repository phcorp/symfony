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
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class ImageOrientationCacheTest extends TestCase
{
    public function testOrientationViewsShareOneSourceAndItsExistingPixelBudget()
    {
        $reference = json_decode(file_get_contents(__DIR__.'/../Fixtures/ImagePolicyNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        $document = \Dom\HTMLDocument::createFromString($reference['scenes'][0]['html']);
        $source = $document->getElementById('host')->getAttribute('src');
        $data = base64_decode(explode(',', $source, 2)[1], true);
        $reads = 0;
        $collection = new ResourceCollection(new ResourceLoader(static function () use (&$reads, $data): string {
            ++$reads;

            return $data;
        }), 1, \strlen($data), 512);
        $oriented = $collection->image('photo.jpg');
        $stored = $collection->image('photo.jpg', false);
        $this->assertNotNull($oriented);
        $this->assertNotNull($stored);
        $this->assertSame([16.0, 32.0], [$oriented->width, $oriented->height]);
        $this->assertSame([32.0, 16.0], [$stored->width, $stored->height]);
        $this->assertSame($data, $oriented->data);
        $this->assertSame($data, $stored->data);
        for ($frame = 0; $frame < 100; ++$frame) {
            $collection->beginFrame();
            $this->assertSame($oriented, $collection->image('photo.jpg'));
            $this->assertSame($stored, $collection->image('photo.jpg', false));
        }
        $this->assertSame(1, $reads);
        $this->assertNull($collection->image('another.jpg', false));
        $this->assertSame(1, $reads);
        $tooManyPixels = new ResourceCollection(new ResourceLoader(static fn (): string => $data), 1, \strlen($data), 511);
        $this->assertNull($tooManyPixels->image('photo.jpg'));
        $this->assertNull($tooManyPixels->image('photo.jpg', false));
    }

    public function testUnrotatedAndUnavailableSourcesKeepTheirExistingIdentity()
    {
        $data = file_get_contents(__DIR__.'/../Fixtures/quadrants.png');
        $collection = new ResourceCollection(new ResourceLoader(static fn (): string => $data));
        $image = $collection->image('pixels.png');
        $this->assertNotNull($image);
        $this->assertSame($image, $collection->image('pixels.png', false));
        $missing = new ResourceCollection(new ResourceLoader(static fn (): ?string => null));
        $this->assertNull($missing->image('missing.png', false));
        $this->assertNull($missing->image('missing.png'));
    }
}
