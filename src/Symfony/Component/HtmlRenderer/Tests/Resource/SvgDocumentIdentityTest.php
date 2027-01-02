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
        $this->assertSame($first, $session->render());
        $this->assertSame($original, $document->saveHtml());
        $this->assertSame($svg, $document->querySelector('svg'));
        $this->assertSame($rect, $svg->querySelector('rect'));
        $images = array_values(array_filter($first->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertCount(1, $images);
        $rect->setAttribute('fill', 'red');
        $mutated = $document->saveHtml();
        $changed = $session->render();
        $this->assertNotSame($first, $changed);
        $this->assertSame('red', $changed->getComputedStyle($rect)['fill']);
        $this->assertSame($mutated, $document->saveHtml());
        $this->assertSame($rect, $svg->querySelector('rect'));
        $paint = array_values(array_filter($changed->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertCount(1, $paint);
        $this->assertNotSame($images, $paint);
        $svg->remove();
        $detached = $session->render();
        $this->assertSame([], $detached->getComputedStyle($rect));
        $this->assertSame([], $detached->getBounds($svg));
        $this->assertSame([], array_values(array_filter($detached->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type'])));
        $this->assertSame('red', $rect->getAttribute('fill'));
        $this->assertSame($svg->ownerDocument, $rect->ownerDocument);
        $parent->appendChild($svg);
        $restored = $session->render();
        $this->assertSame('red', $restored->getComputedStyle($rect)['fill']);
        $this->assertSame($paint, array_values(array_filter($restored->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type'])));
        $this->assertSame($rect, $svg->querySelector('rect'));
        $this->assertSame($mutated, $document->saveHtml());
    }
}
