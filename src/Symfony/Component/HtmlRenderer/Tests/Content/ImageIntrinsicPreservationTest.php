<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Content;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Content\IntrinsicSize;
use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class ImageIntrinsicPreservationTest extends TestCase
{
    public function testOriginalPreferredHeightAndRatioSurviveRepeatedAllocation()
    {
        foreach ([[32.0, 16.0], [8.0, 16.0]] as [$width, $height]) {
            $provider = new class($width, $height) implements ReplacedContentInterface {
                public array $allocations = [];
                private readonly IntrinsicSize $intrinsic;

                public function __construct(float $width, float $height)
                {
                    $this->intrinsic = new IntrinsicSize(0, $width, $height, 1.0);
                }

                public function getIntrinsicSize(): IntrinsicSize
                {
                    return $this->intrinsic;
                }

                public function layout(float $width, float $availableHeight): ContentLayout
                {
                    $this->allocations[] = [$width, $availableHeight];

                    return new ContentLayout($availableHeight, new DisplayList());
                }
            };
            $intrinsic = $provider->getIntrinsicSize();
            $engine = new LayoutEngine(new MonospaceTextMeasurer());
            foreach ([[], ['width' => '32px'], []] as $index => $style) {
                $fragment = $engine->layout(new Box(null, 'inline-block', $style, [], null, null, null, null, null, null, null, $provider), 200, 100);
                $this->assertSame([16.0, 32.0, 16.0][$index], $fragment->bounds->height);
                $this->assertSame([0 === $index || 2 === $index ? $width : 32.0, [16.0, 32.0, 16.0][$index]], $provider->allocations[$index]);
            }
            $this->assertSame($intrinsic, $provider->getIntrinsicSize());
            $this->assertSame([$width, $height, 1.0], [$intrinsic->preferredWidth, $intrinsic->height, $intrinsic->aspectRatio]);
        }
    }

    public function testReplacingTheResourceReaderRefreshesMetadataWithoutRasterization()
    {
        $reads = 0;
        $reader = static function (string $source) use (&$reads): string {
            ++$reads;

            return '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="32"><rect width="24" height="32"/></svg>';
        };
        $collection = new ResourceCollection(new ResourceLoader($reader));
        $image = $collection->image('image.svg');
        $this->assertNotNull($image);
        $this->assertSame([24.0, 32.0, .75], [$image->width, $image->height, $image->width / $image->height]);
        $this->assertSame(1, $reads);
        $this->assertSame($image, $collection->image('image.svg'));
        $this->assertSame(1, $reads);
        $next = (new ResourceCollection(new ResourceLoader($reader)))->image('image.svg');
        $this->assertNotNull($next);
        $this->assertNotSame($image, $next);
        $this->assertSame(24.0, $next->width);
        $this->assertSame(2, $reads);
    }

    public function testLargeAuthoredAllocationKeepsOnlyTheEncodedSourceInTheDisplayList()
    {
        $data = file_get_contents(__DIR__.'/../Fixtures/quadrants.png');
        $resource = \Symfony\Component\HtmlRenderer\Resource\ImageResource::fromString($data);
        $this->assertNotNull($resource);
        $this->assertSame([32.0, 32.0], [$resource->width, $resource->height]);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><img id="image" src="data:image/png;base64,'.base64_encode($data).'" style="font:16px/16px monospace;width:200ch;height:100lh">');
        $owner = $document->getElementById('image');
        $source = $document->saveHtml();
        $result = (new \Symfony\Component\HtmlRenderer\HtmlRenderer())->render($document, new \Symfony\Component\HtmlRenderer\RenderingContext(640, 384));
        $bounds = $result->getBounds($owner)[0];
        $this->assertSame([1600.0, 1600.0], [$bounds->width, $bounds->height]);
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
        $this->assertCount(1, $images);
        $this->assertSame([1600.0, 1600.0], [$images[0]['width'], $images[0]['height']]);
        $this->assertSame($data, $images[0]['data']);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($owner, $document->getElementById('image'));
    }
}
