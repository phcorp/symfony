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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\HtmlRenderer\Vector\SvgDocument;

final class SvgResourceBudgetTest extends TestCase
{
    #[DataProvider('provideRejectedSubtrees')]
    public function testSourceBudgetsRejectBeforeCascadeWithoutChangingNativeNodes(bool $html, string $kind)
    {
        [$document, $root, $last] = self::source($html, $kind, 'depth' === $kind ? 513 : 20000);
        $first = $root->firstChild;
        $this->assertFalse(SvgDocument::isWithinBudget($root, ResourceLoader::MAX_BYTES));
        $calls = 0;
        $this->assertNull(ImageResource::fromSvg($root, static function (\Dom\Element $node) use (&$calls): array {
            ++$calls;

            return [];
        }));
        $this->assertSame(0, $calls);
        $this->assertSame($root, $document->documentElement);
        $this->assertSame($first, $root->firstChild);
        $this->assertSame($document, $last->ownerDocument);
    }

    public static function provideRejectedSubtrees(): iterable
    {
        foreach ([false, true] as $html) {
            foreach (['depth', 'wide', 'bytes'] as $kind) {
                yield ($html ? 'HTML ' : 'XML ').$kind => [$html, $kind];
            }
        }
    }

    #[DataProvider('provideRejectedSubtrees')]
    public function testCollectionRejectsBeforeFingerprintSerializationAndCascade(bool $html, string $kind)
    {
        [$document, $root] = self::source($html, $kind, 'depth' === $kind ? 513 : 20000);
        $collection = new ResourceCollection(new ResourceLoader());
        $calls = 0;
        $this->assertNull($collection->svg($root, static function (\Dom\Element $node) use (&$calls): array {
            ++$calls;

            return [];
        }));
        $this->assertSame(0, $calls);
        $this->assertSame($root, $document->documentElement);
    }

    #[DataProvider('provideAcceptedBoundaries')]
    public function testExactDepthAndNodeBoundariesRemainAvailable(bool $html, string $kind, int $size, int $expectedCalls)
    {
        [$document, $root, $last] = self::source($html, $kind, $size);
        $before = $document->saveXml($root);
        $calls = 0;
        $lastSeen = null;
        $resource = ImageResource::fromSvg($root, static function (\Dom\Element $node) use (&$calls, &$lastSeen): array {
            ++$calls;
            $lastSeen = $node;

            return [];
        });
        $this->assertNotNull($resource);
        $this->assertSame($expectedCalls, $calls);
        $this->assertSame($last, $lastSeen);
        $this->assertSame($before, $document->saveXml($root));
        $this->assertNotNull(new ResourceCollection(new ResourceLoader())->svg($root));
    }

    public static function provideAcceptedBoundaries(): iterable
    {
        foreach ([false, true] as $html) {
            yield ($html ? 'HTML ' : 'XML ').'512 levels' => [$html, 'depth', 512, 513];
            yield ($html ? 'HTML ' : 'XML ').'20000 nodes' => [$html, 'wide', 19999, 20000];
        }
    }

    #[DataProvider('provideEscapingPatterns')]
    public function testExactSerializedByteBoundaryIncludesEscaping(string $character, int $encodedBytes, int $children = 0)
    {
        [$document, $root] = self::source(false, 'wide', $children);
        $root->setAttribute('data-large', '');
        $room = ResourceLoader::MAX_BYTES - \strlen($document->saveXml($root));
        $value = str_repeat($character, intdiv($room, $encodedBytes)).str_repeat('a', $room % $encodedBytes);
        $root->setAttribute('data-large', $value);
        $this->assertSame(ResourceLoader::MAX_BYTES, \strlen($document->saveXml($root)));
        $resource = ImageResource::fromSvg($root);
        $this->assertNotNull($resource);
        $this->assertSame(ResourceLoader::MAX_BYTES, \strlen($resource->data));
        $this->assertSame($value, $root->getAttribute('data-large'));
        $collection = new ResourceCollection(new ResourceLoader());
        $this->assertNotNull($collection->svg($root));
        $root->setAttribute('data-large', $value.'a');
        $calls = 0;
        $this->assertNull(ImageResource::fromSvg($root, static function (\Dom\Element $node) use (&$calls): array {
            ++$calls;

            return [];
        }));
        $this->assertSame(0, $calls);
        $this->assertNull($collection->svg($root, static function (\Dom\Element $node) use (&$calls): array {
            ++$calls;

            return [];
        }));
        $this->assertSame(0, $calls);
        $this->assertSame($value.'a', $root->getAttribute('data-large'));
    }

    public static function provideEscapingPatterns(): iterable
    {
        yield 'plain text' => ['a', 1];
        yield 'ampersands' => ['&', 5];
        yield 'double quotes' => ['"', 6];
        yield 'apostrophes need no XML attribute escaping' => ["'", 1];
        yield '20000 nodes at the exact byte limit' => ['a', 1, 19999];
    }

    #[DataProvider('provideDocumentKinds')]
    public function testNodesOutsideTheRequestedSubtreeDoNotConsumeItsBudget(bool $html)
    {
        $document = $html ? \Dom\HTMLDocument::createEmpty() : \Dom\XMLDocument::createEmpty();
        $container = $document->createElement('container');
        $document->appendChild($container);
        $before = $document->createElement('outside');
        $before->setAttribute('data-large', str_repeat('a', ResourceLoader::MAX_BYTES));
        $container->appendChild($before);
        $root = $document->createElementNS('http://www.w3.org/2000/svg', 'svg');
        $container->appendChild($root);
        $rect = $document->createElementNS('http://www.w3.org/2000/svg', 'rect');
        $root->appendChild($rect);
        $after = $document->createElement('outside');
        $after->setAttribute('data-large', str_repeat('a', ResourceLoader::MAX_BYTES));
        $container->appendChild($after);
        $seen = [];
        $this->assertNotNull(ImageResource::fromSvg($root, static function (\Dom\Element $node) use (&$seen): array {
            $seen[] = $node;

            return [];
        }));
        $this->assertSame([$root, $rect], $seen);
        $seen = [];
        $this->assertNotNull(new ResourceCollection(new ResourceLoader())->svg($root, static function (\Dom\Element $node) use (&$seen): array {
            $seen[] = $node;

            return [];
        }));
        $this->assertSame([$root, $rect, $root, $rect], $seen);
        $this->assertSame($before, $root->previousSibling);
        $this->assertSame($after, $root->nextSibling);
    }

    public static function provideDocumentKinds(): iterable
    {
        yield 'XML' => [false];
        yield 'HTML' => [true];
    }

    #[DataProvider('provideOversizedEngineSources')]
    public function testDocumentSessionKeepsOversizedSvgUnavailableWithoutChangingSource(string $kind, int $size)
    {
        [$document, $root] = self::source(true, $kind, $size);
        $html = $document->createElement('html');
        $document->replaceChild($html, $root);
        $body = $document->createElement('body');
        $html->appendChild($body);
        $body->appendChild($root);
        $first = $root->firstChild;
        $before = $document->saveHtml();
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(64, 64));
        $result = $session->render();
        $this->assertSame([], array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => \in_array($operation['type'], ['svg', 'image'], true))));
        $this->assertSame($root, $body->firstChild);
        $this->assertSame($first, $root->firstChild);
        $this->assertSame($before, $document->saveHtml());
    }

    public function testDocumentSessionStillEmitsAnAdmissibleSvgResource()
    {
        [$document, $root] = self::source(true, 'wide', 1);
        $html = $document->createElement('html');
        $document->replaceChild($html, $root);
        $body = $document->createElement('body');
        $html->appendChild($body);
        $body->appendChild($root);
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(64, 64));
        $images = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => \in_array($operation['type'], ['svg', 'image'], true)));
        $this->assertCount(1, $images);
        $this->assertSame('svg', $images[0]['type']);
        $this->assertSame($root, $body->firstChild);
    }

    public static function provideOversizedEngineSources(): iterable
    {
        yield '513 levels' => ['depth', 513];
        yield '20001 nodes' => ['wide', 20000];
    }

    public function testCollectionCacheHitsKeepTheirExistingCallbackAndIdentityContract()
    {
        [$document, $root] = self::source(false, 'wide', 1);
        $before = $document->saveXml($root);
        $collection = new ResourceCollection(new ResourceLoader());
        $calls = 0;
        $fill = 'red';
        $cascade = static function (\Dom\Element $node) use (&$calls, &$fill): array {
            ++$calls;

            return 'rect' === $node->localName ? ['fill' => $fill] : [];
        };
        $first = $collection->svg($root, $cascade);
        $this->assertNotNull($first);
        $this->assertSame(4, $calls);
        $this->assertSame($first, $collection->svg($root, $cascade));
        $this->assertSame(6, $calls);
        $fill = 'blue';
        $second = $collection->svg($root, $cascade);
        $this->assertNotSame($first, $second);
        $this->assertSame(10, $calls);
        $this->assertStringContainsString('fill:blue', $second->data);
        $this->assertSame($before, $document->saveXml($root));
    }

    public function testNonElementDescendantsAlsoConsumeTheNodeBudget()
    {
        [$document, $root] = self::source(false, 'empty', 0);
        for ($index = 0; $index < 20000; ++$index) {
            $root->appendChild($document->createComment('x'));
        }
        $calls = 0;
        $this->assertNull(ImageResource::fromSvg($root, static function (\Dom\Element $node) use (&$calls): array {
            ++$calls;

            return [];
        }));
        $this->assertSame(0, $calls);
        $this->assertNull(new ResourceCollection(new ResourceLoader())->svg($root, static function (\Dom\Element $node) use (&$calls): array {
            ++$calls;

            return [];
        }));
        $this->assertSame(0, $calls);
    }

    private static function source(bool $html, string $kind, int $size): array
    {
        $document = $html ? \Dom\HTMLDocument::createEmpty() : \Dom\XMLDocument::createEmpty();
        $root = $document->createElementNS('http://www.w3.org/2000/svg', 'svg');
        $document->appendChild($root);
        $last = $root;
        if ('depth' === $kind) {
            for ($depth = 0; $depth < $size; ++$depth) {
                $last->appendChild($next = $document->createElementNS('http://www.w3.org/2000/svg', 'g'));
                $last = $next;
            }
        } elseif ('wide' === $kind) {
            for ($index = 0; $index < $size; ++$index) {
                $root->appendChild($last = $document->createElementNS('http://www.w3.org/2000/svg', 'rect'));
            }
        } elseif ('bytes' === $kind) {
            $root->setAttribute('data-large', str_repeat('a', ResourceLoader::MAX_BYTES));
        }

        return [$document, $root, $last];
    }
}
