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
        self::assertSame('abc', $collection->load('abc'));
        self::assertSame('abc', $collection->load('abc'));
        self::assertNull($collection->load('def'));
        self::assertSame('xy', $collection->load('xy'));
        self::assertSame(3, $calls);
    }

    public function testDataUrlsUseTheSameAggregateAndSourceBudgets()
    {
        $collection = new ResourceCollection(new ResourceLoader(), 3, 5);
        self::assertSame('abc', $collection->load('data:text/plain,abc'));
        self::assertSame('abc', $collection->load('data:text/plain,abc'));
        self::assertNull($collection->load('data:text/plain,def'));
        self::assertSame('xy', $collection->load('data:text/plain,xy'));
        self::assertNull($collection->load('data:text/plain,z'));
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6R5sAAAAASUVORK5CYII=');
        $collection = new ResourceCollection(new ResourceLoader(), 3, 1024, 1);
        self::assertNotNull($collection->image('data:image/png;base64,'.base64_encode($png)));
        self::assertNull($collection->image('data:image/png;base64,'.base64_encode($png.'different')));
    }

    public function testDecodedPixelBudgetCountsEachResourceOnlyOnce()
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6R5sAAAAASUVORK5CYII=');
        $collection = new ResourceCollection(new ResourceLoader(static fn (string $source): string => $png.$source), 3, 1024, 1);
        self::assertNotNull($first = $collection->image('a'));
        self::assertSame($first, $collection->image('a'));
        self::assertNull($collection->image('b'));
    }

    public function testInlineSvgStyleChangesReplaceTheSameResourceSlot()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><svg width="10" height="10"><rect width="10" height="10"/></svg>');
        $svg = $document->querySelector('svg');
        $collection = new ResourceCollection(new ResourceLoader(), 1, 2048);
        foreach (['red', 'green', 'blue', 'yellow'] as $color) {
            $image = $collection->svg($svg, static fn (): array => ['fill' => $color]);
            self::assertNotNull($image);
            self::assertStringContainsString('fill:'.$color, $image->data);
        }
    }

    public function testResourceCountIncludesFailedSources()
    {
        $calls = 0;
        $collection = new ResourceCollection(new ResourceLoader(static function () use (&$calls): string {
            ++$calls;
            throw new \RuntimeException();
        }), 2);
        self::assertNull($collection->load('a'));
        self::assertNull($collection->load('b'));
        self::assertNull($collection->load('c'));
        self::assertSame(2, $calls);
    }

    public function testReleasingDocumentRefundsOnlyItsInlineSvgBytesAndSlots()
    {
        $first = \Dom\HTMLDocument::createFromString('<!doctype html><svg width="10" height="10"><rect width="10" height="10"/></svg>');
        $second = \Dom\HTMLDocument::createFromString('<!doctype html><svg width="10" height="10"><rect width="10" height="10"/></svg>');
        $loader = new ResourceLoader(static fn (string $source): string => $source);
        $bytes = \strlen(new ResourceCollection($loader)->svg($first->querySelector('svg'))->data);
        $collection = new ResourceCollection($loader, 2, $bytes + 3);
        self::assertSame('abc', $collection->load('abc'));
        self::assertNotNull($collection->svg($first->querySelector('svg')));
        self::assertNull($collection->svg($second->querySelector('svg')));
        $collection->releaseDocument($first);
        self::assertNotNull($secondImage = $collection->svg($second->querySelector('svg')));
        $collection->releaseDocument($first);
        self::assertSame($secondImage, $collection->svg($second->querySelector('svg')));
        self::assertSame('abc', $collection->load('abc'));
        self::assertNull($collection->load('def'));
    }

    public function testSourcesNotUsedInTheCurrentFrameMakeRoomForNewOnes()
    {
        $collection = new ResourceCollection(new ResourceLoader(static fn (string $source): string => $source), 2, 6);
        self::assertSame('abc', $collection->load('abc'));
        self::assertSame('def', $collection->load('def'));
        self::assertNull($collection->load('ghi'));
        $collection->endFrame();
        $collection->beginFrame();
        self::assertSame('def', $collection->load('def'));
        self::assertSame('ghi', $collection->load('ghi'));
        self::assertNull($collection->load('jkl'));
    }

    public function testImagesNotUsedInTheCurrentFrameRefundTheirPixels()
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6R5sAAAAASUVORK5CYII=');
        $collection = new ResourceCollection(new ResourceLoader(static fn (string $source): string => $png.$source), 3, 1024, 1);
        self::assertNotNull($collection->image('a'));
        self::assertNull($collection->image('b'));
        $collection->endFrame();
        $collection->beginFrame();
        self::assertNotNull($collection->image('c'));
        self::assertNull($collection->image('a'));
    }

    public function testReleasedImagesKeepTheirBudgetWhileTheyAreStillReferenced()
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6R5sAAAAASUVORK5CYII=');
        $collection = new ResourceCollection(new ResourceLoader(static fn (string $source): string => $png.$source), 3, 1024, 1);
        $held = $collection->image('a');
        $collection->endFrame();
        $collection->beginFrame();
        self::assertNull($collection->image('b'));
        unset($held);
        self::assertNotNull($collection->image('c'));
    }

    public function testSourcesReleaseTheirImagesWithThem()
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6R5sAAAAASUVORK5CYII=');
        $collection = new ResourceCollection(new ResourceLoader(static fn (string $source): string => $png.$source), 1, 1024, 1);
        $held = $collection->image('a');
        $collection->endFrame();
        $collection->beginFrame();
        self::assertNull($collection->image('b'));
        unset($held);
        $collection->endFrame();
        $collection->beginFrame();
        self::assertNotNull($collection->image('c'));
    }

    public function testNestedFramesKeepTheResourcesOfTheOuterFrame()
    {
        $collection = new ResourceCollection(new ResourceLoader(static fn (string $source): string => $source), 2, 6);
        $collection->beginFrame();
        self::assertSame('abc', $collection->load('abc'));
        $collection->beginFrame();
        self::assertSame('def', $collection->load('def'));
        self::assertNull($collection->load('ghi'));
        $collection->endFrame();
        self::assertSame('abc', $collection->load('abc'));
        $collection->endFrame();
    }

    public function testSourcesRefusedForTheBudgetAreLoadedAgainOnceThereIsRoom()
    {
        $calls = 0;
        $collection = new ResourceCollection(new ResourceLoader(static function (string $source) use (&$calls): string {
            ++$calls;

            return $source;
        }), 3, 6);
        self::assertSame('abcdef', $collection->load('abcdef'));
        self::assertNull($collection->load('ghi'));
        self::assertNull($collection->load('ghi'));
        self::assertSame(2, $calls);
        $collection->endFrame();
        $collection->beginFrame();
        self::assertSame('ghi', $collection->load('ghi'));
        self::assertSame(3, $calls);
    }

    public function testInlineSvgMakesRoomFromSourcesOfEarlierFrames()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><svg width="10" height="10"><rect width="10" height="10"/></svg>');
        $collection = new ResourceCollection(new ResourceLoader(static fn (string $source): string => $source), 1);
        self::assertSame('a', $collection->load('a'));
        self::assertNull($collection->svg($document->querySelector('svg')));
        $collection->endFrame();
        $collection->beginFrame();
        self::assertNotNull($collection->svg($document->querySelector('svg')));
    }

    public function testSourcesRefusedForTheBudgetLoadOnceAReleaseMakesRoom()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><svg width="10" height="10"><rect width="10" height="10"/></svg>');
        $loader = new ResourceLoader(static fn (string $source): string => $source);
        $svgBytes = \strlen((new ResourceCollection($loader))->svg($document->querySelector('svg'))->data);
        $collection = new ResourceCollection($loader, 8, $svgBytes + 3);
        self::assertNotNull($collection->svg($document->querySelector('svg')));
        self::assertNull($collection->load('abcdef'));
        $collection->releaseDocument($document);
        self::assertSame('abcdef', $collection->load('abcdef'));
    }
}
