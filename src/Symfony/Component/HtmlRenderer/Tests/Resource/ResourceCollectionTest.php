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

final class ResourceCollectionTest extends TestCase
{
    public function testResourcesAreLoadedOnceAndAggregateBytesAreReservedBeforeRetention()
    {
        $calls = 0;
        $collection = new ResourceCollection(new ResourceLoader(static function (string $source) use (&$calls): string {
            ++$calls;

            return $source;
        }), 3, 5);
        $this->assertSame('abc', $collection->load('abc'));
        $this->assertSame('abc', $collection->load('abc'));
        $this->assertNull($collection->load('def'));
        $this->assertSame('xy', $collection->load('xy'));
        $this->assertSame(3, $calls);
    }

    public function testDataUrlsUseTheSameAggregateAndSourceBudgets()
    {
        $collection = new ResourceCollection(new ResourceLoader(), 3, 5);
        $this->assertSame('abc', $collection->load('data:text/plain,abc'));
        $this->assertSame('abc', $collection->load('data:text/plain,abc'));
        $this->assertNull($collection->load('data:text/plain,def'));
        $this->assertSame('xy', $collection->load('data:text/plain,xy'));
        $this->assertNull($collection->load('data:text/plain,z'));
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6R5sAAAAASUVORK5CYII=');
        $collection = new ResourceCollection(new ResourceLoader(), 3, 1024, 1);
        $this->assertNotNull($collection->image('data:image/png;base64,'.base64_encode($png)));
        $this->assertNull($collection->image('data:image/png;base64,'.base64_encode($png.'different')));
    }

    public function testDecodedPixelBudgetCountsEachResourceOnlyOnce()
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6R5sAAAAASUVORK5CYII=');
        $collection = new ResourceCollection(new ResourceLoader(static fn (string $source): string => $png.$source), 3, 1024, 1);
        $this->assertNotNull($first = $collection->image('a'));
        $this->assertSame($first, $collection->image('a'));
        $this->assertNull($collection->image('b'));
    }

    public function testInlineSvgStyleChangesReplaceTheSameResourceSlot()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><svg width="10" height="10"><rect width="10" height="10"/></svg>');
        $svg = $document->querySelector('svg');
        $collection = new ResourceCollection(new ResourceLoader(), 1, 2048);
        foreach (['red', 'green', 'blue', 'yellow'] as $color) {
            $image = $collection->svg($svg, static fn (): array => ['fill' => $color]);
            $this->assertNotNull($image);
            $this->assertStringContainsString('fill:'.$color, $image->data);
        }
    }

    public function testResourceCountIncludesFailedSources()
    {
        $calls = 0;
        $collection = new ResourceCollection(new ResourceLoader(static function () use (&$calls): string {
            ++$calls;
            throw new \RuntimeException();
        }), 2);
        $this->assertNull($collection->load('a'));
        $this->assertNull($collection->load('b'));
        $this->assertNull($collection->load('c'));
        $this->assertSame(2, $calls);
    }

    public function testReleasingDocumentRefundsOnlyItsInlineSvgBytesAndSlots()
    {
        $first = \Dom\HTMLDocument::createFromString('<!doctype html><svg width="10" height="10"><rect width="10" height="10"/></svg>');
        $second = \Dom\HTMLDocument::createFromString('<!doctype html><svg width="10" height="10"><rect width="10" height="10"/></svg>');
        $loader = new ResourceLoader(static fn (string $source): string => $source);
        $bytes = \strlen(new ResourceCollection($loader)->svg($first->querySelector('svg'))->data);
        $collection = new ResourceCollection($loader, 2, $bytes + 3);
        $this->assertSame('abc', $collection->load('abc'));
        $this->assertNotNull($collection->svg($first->querySelector('svg')));
        $this->assertNull($collection->svg($second->querySelector('svg')));
        $collection->releaseDocument($first);
        $this->assertNotNull($secondImage = $collection->svg($second->querySelector('svg')));
        $collection->releaseDocument($first);
        $this->assertSame($secondImage, $collection->svg($second->querySelector('svg')));
        $this->assertSame('abc', $collection->load('abc'));
        $this->assertNull($collection->load('def'));
    }

    public function testSourcesNotUsedInTheCurrentFrameMakeRoomForNewOnes()
    {
        $collection = new ResourceCollection(new ResourceLoader(static fn (string $source): string => $source), 2, 6);
        $this->assertSame('abc', $collection->load('abc'));
        $this->assertSame('def', $collection->load('def'));
        $this->assertNull($collection->load('ghi'));
        $collection->endFrame();
        $collection->beginFrame();
        $this->assertSame('def', $collection->load('def'));
        $this->assertSame('ghi', $collection->load('ghi'));
        $this->assertNull($collection->load('jkl'));
    }

    public function testImagesNotUsedInTheCurrentFrameRefundTheirPixels()
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6R5sAAAAASUVORK5CYII=');
        $collection = new ResourceCollection(new ResourceLoader(static fn (string $source): string => $png.$source), 3, 1024, 1);
        $this->assertNotNull($collection->image('a'));
        $this->assertNull($collection->image('b'));
        $collection->endFrame();
        $collection->beginFrame();
        $this->assertNotNull($collection->image('c'));
        $this->assertNull($collection->image('a'));
    }

    public function testReleasedImagesKeepTheirBudgetWhileTheyAreStillReferenced()
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6R5sAAAAASUVORK5CYII=');
        $collection = new ResourceCollection(new ResourceLoader(static fn (string $source): string => $png.$source), 3, 1024, 1);
        $held = $collection->image('a');
        $collection->endFrame();
        $collection->beginFrame();
        $this->assertNull($collection->image('b'));
        unset($held);
        $this->assertNotNull($collection->image('c'));
    }

    public function testSourcesReleaseTheirImagesWithThem()
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6R5sAAAAASUVORK5CYII=');
        $collection = new ResourceCollection(new ResourceLoader(static fn (string $source): string => $png.$source), 1, 1024, 1);
        $held = $collection->image('a');
        $collection->endFrame();
        $collection->beginFrame();
        $this->assertNull($collection->image('b'));
        unset($held);
        $collection->endFrame();
        $collection->beginFrame();
        $this->assertNotNull($collection->image('c'));
    }

    public function testNestedFramesKeepTheResourcesOfTheOuterFrame()
    {
        $collection = new ResourceCollection(new ResourceLoader(static fn (string $source): string => $source), 2, 6);
        $collection->beginFrame();
        $this->assertSame('abc', $collection->load('abc'));
        $collection->beginFrame();
        $this->assertSame('def', $collection->load('def'));
        $this->assertNull($collection->load('ghi'));
        $collection->endFrame();
        $this->assertSame('abc', $collection->load('abc'));
        $collection->endFrame();
    }

    public function testSourcesRefusedForTheBudgetAreLoadedAgainOnceThereIsRoom()
    {
        $calls = 0;
        $collection = new ResourceCollection(new ResourceLoader(static function (string $source) use (&$calls): string {
            ++$calls;

            return $source;
        }), 3, 6);
        $this->assertSame('abcdef', $collection->load('abcdef'));
        $this->assertNull($collection->load('ghi'));
        $this->assertNull($collection->load('ghi'));
        $this->assertSame(2, $calls);
        $collection->endFrame();
        $collection->beginFrame();
        $this->assertSame('ghi', $collection->load('ghi'));
        $this->assertSame(3, $calls);
    }

    public function testInlineSvgMakesRoomFromSourcesOfEarlierFrames()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><svg width="10" height="10"><rect width="10" height="10"/></svg>');
        $collection = new ResourceCollection(new ResourceLoader(static fn (string $source): string => $source), 1);
        $this->assertSame('a', $collection->load('a'));
        $this->assertNull($collection->svg($document->querySelector('svg')));
        $collection->endFrame();
        $collection->beginFrame();
        $this->assertNotNull($collection->svg($document->querySelector('svg')));
    }

    public function testSourcesRefusedForTheBudgetLoadOnceAReleaseMakesRoom()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><svg width="10" height="10"><rect width="10" height="10"/></svg>');
        $loader = new ResourceLoader(static fn (string $source): string => $source);
        $svgBytes = \strlen((new ResourceCollection($loader))->svg($document->querySelector('svg'))->data);
        $collection = new ResourceCollection($loader, 8, $svgBytes + 3);
        $this->assertNotNull($collection->svg($document->querySelector('svg')));
        $this->assertNull($collection->load('abcdef'));
        $collection->releaseDocument($document);
        $this->assertSame('abcdef', $collection->load('abcdef'));
    }
}
