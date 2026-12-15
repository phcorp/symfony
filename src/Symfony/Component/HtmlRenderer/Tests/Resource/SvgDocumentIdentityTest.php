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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class SvgDocumentIdentityTest extends TestCase
{
    public function testSourceMutationAndDetachmentDoNotKeepAStaleSvgProjection()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><svg viewBox="0 0 10 10" width="10" height="10"><g><rect width="10" height="10"/></g></svg>');
        $svg = $document->querySelector('svg');
        $rect = $svg->querySelector('rect');
        $parent = $svg->parentNode;
        $original = $document->saveHtml();
        $session = new HtmlRenderer()->createSession($document, new RenderingContext(100, 100));
        $first = $session->render();
        self::assertSame($first, $session->render());
        self::assertSame($original, $document->saveHtml());
        self::assertSame($svg, $document->querySelector('svg'));
        self::assertSame($rect, $svg->querySelector('rect'));
        $images = array_values(array_filter($first->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        self::assertCount(1, $images);
        $rect->setAttribute('fill', 'red');
        $mutated = $document->saveHtml();
        $changed = $session->render();
        self::assertNotSame($first, $changed);
        self::assertSame('red', $changed->getComputedStyle($rect)['fill']);
        self::assertSame($mutated, $document->saveHtml());
        self::assertSame($rect, $svg->querySelector('rect'));
        $paint = array_values(array_filter($changed->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        self::assertCount(1, $paint);
        self::assertNotSame($images, $paint);
        $svg->remove();
        $detached = $session->render();
        self::assertSame([], $detached->getComputedStyle($rect));
        self::assertSame([], $detached->getBounds($svg));
        self::assertSame([], array_values(array_filter($detached->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type'])));
        self::assertSame('red', $rect->getAttribute('fill'));
        self::assertSame($svg->ownerDocument, $rect->ownerDocument);
        $parent->appendChild($svg);
        $restored = $session->render();
        self::assertSame('red', $restored->getComputedStyle($rect)['fill']);
        self::assertSame($paint, array_values(array_filter($restored->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type'])));
        self::assertSame($rect, $svg->querySelector('rect'));
        self::assertSame($mutated, $document->saveHtml());
    }
}
