<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ImageLinkProvenanceTest extends TestCase
{
    #[DataProvider('provideImages')]
    public function testNestedImagesKeepSourceLinksAndPhysicalActivation(string $mime, string $data, string $type)
    {
        $uri = 'data:'.$mime.';base64,'.base64_encode($data);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>*{margin:0}img{width:16px;height:16px}</style><base href="https://example.test/docs/"><a id="link" href="../image" target="_blank" download="saved"><span><img src="'.$uri.'"></span></a>');
        $image = $document->querySelector('img');
        $source = $document->saveHtml();
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(160, 64));
        $events = [];
        $session->on('link', static function ($event) use (&$events) {
            $events[] = $event;
        });
        $result = $session->render();
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => $type === $operation['type']));
        $this->assertCount(1, $images);
        $this->assertSame('https://example.test/image', $images[0]['href']);
        $this->assertSame($data, $images[0]['data']);
        $unlinked = (new HtmlRenderer())->render(str_replace('href="../image"', '', $source), new RenderingContext(160, 64));
        $unlinkedImages = array_values(array_filter($unlinked->getDisplayList()->getOperations(), static fn (array $operation): bool => $type === $operation['type']));
        $this->assertSame('#0000ee', $images[0]['color']);
        $this->assertSame('#000000', $unlinkedImages[0]['color']);
        $withoutLink = $images[0];
        unset($withoutLink['href']);
        $withoutLink['color'] = '#000000';
        $this->assertSame([$withoutLink], $unlinkedImages);
        $bounds = $result->getBounds($image)[0];
        $session->handlePointerAt($bounds->x + $bounds->width / 2, $bounds->y + $bounds->height / 2, true);
        $this->assertCount(1, $events);
        $this->assertSame($document->querySelector('#link'), $events[0]->target);
        $this->assertSame(['href' => 'https://example.test/image', 'target' => '_blank', 'download' => 'saved'], $events[0]->data);
        $this->assertSame('../image', $document->getElementById('link')->getAttribute('href'));
        $this->assertSame($image, $document->querySelector('img'));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideImages(): iterable
    {
        yield 'png' => ['image/png', file_get_contents(__DIR__.'/../Fixtures/quadrants.png'), 'image'];
        yield 'svg' => ['image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><rect width="8" height="8" fill="red"/></svg>', 'svg'];
    }
}
