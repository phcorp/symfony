<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingFrame;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class RenderingFrameResourceIdentityTest extends TestCase
{
    public function testFreshImplicitResourceCollectionsObserveFreshBackgroundBytes()
    {
        $alpha = '0';
        $calls = [];
        $loader = new ResourceLoader(static function (string $url) use (&$alpha, &$calls): string {
            $calls[] = $alpha;

            return '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" opacity="'.$alpha.'"/></svg>';
        });
        $context = new RenderingContext(200, 100, null, $loader, null, null, [], '');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#icon{width:32px;height:32px;background-image:url(icon.svg)}</style><div id="icon"></div>');
        $source = $document->saveHtml();
        $frame = new RenderingFrame(true);
        foreach (['0', '1', '0'] as $alpha) {
            $result = $frame->compute($document, $context, []);
            $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'background-image' === $operation['type']));
            $this->assertCount(1, $images);
            $this->assertStringContainsString('opacity="'.$alpha.'"', $images[0]['data']);
            $this->assertSame($source, $document->saveHtml());
        }
        $this->assertSame(['0', '1', '0'], $calls);
    }

    public function testExplicitResourceCollectionPreservesCacheAndLayoutReuse()
    {
        $calls = 0;
        $loader = new ResourceLoader(static function (string $url) use (&$calls): string {
            ++$calls;

            return '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16"/></svg>';
        });
        $context = new RenderingContext(200, 100, null, $loader, null, null, [], '');
        $resources = new ResourceCollection($loader);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#icon{width:32px;height:32px;background-image:url(icon.svg)}</style><div id="icon"></div>');
        $frame = new RenderingFrame(true);
        $frame->compute($document, $context, [], null, 0, $resources);
        $second = $frame->compute($document, $context, [], null, 0, $resources);
        $layout = new \ReflectionProperty($frame, 'layout');
        $retained = $layout->getValue($frame);
        $this->assertNotNull($retained);
        $flow = new \ReflectionProperty($retained, 'retainedFlow');
        $epoch = $flow->getValue($retained)['epoch'];
        $third = $frame->compute($document, $context, [], null, 0, $resources);
        $this->assertSame($retained, $layout->getValue($frame));
        $this->assertSame($epoch, $flow->getValue($retained)['epoch']);
        $this->assertSame($second->getDisplayList()->getOperations(), $third->getDisplayList()->getOperations());
        $this->assertSame(1, $calls);
    }
}
