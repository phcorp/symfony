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
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class EmbeddedImageRenderingTest extends TestCase
{
    #[DataProvider('viewports')]
    public function testEmbeddedImagesUseTheSharedResourcePipeline(float $width, float $height, float $dpr)
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="16"><rect width="32" height="16" fill="red"/></svg>';
        $reads = [];
        $loader = new ResourceLoader(static function (string $source) use (&$reads, $svg): ?string {
            $reads[] = $source;

            return 'https://example.test/assets/image.svg' === $source ? $svg : null;
        });
        $html = '<!doctype html><base href="https://example.test/assets/"><style>video,object,embed{display:block}</style><video id="video" poster="image.svg">video fallback</video><object id="typed" data="image.svg" type="image/svg+xml">object fallback</object><object id="untyped" data="image.svg">untyped fallback</object><embed id="embed" src="image.svg" type="image/svg+xml">';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext($width, $height, null, $loader, null, null, ['resolution' => $dpr]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $first = $session->render();
        $images = array_values(array_filter($first->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertCount(4, $images);
        foreach (['video', 'typed', 'untyped', 'embed'] as $id) {
            $owner = $document->getElementById($id);
            $bounds = $first->getBounds($owner)[0];
            $this->assertSame([32.0, 16.0], [$bounds->width, $bounds->height]);
        }
        $this->assertSame(['https://example.test/assets/image.svg'], $reads);
        $this->assertSame([], array_values(array_filter(array_column($first->getDisplayList()->getOperations(), 'text'), static fn (string $text): bool => str_contains($text, 'fallback'))));
        $this->assertSame($first, $session->render());
        $document->getElementById('typed')->setAttribute('type', 'text/html');
        $changed = $session->render();
        $this->assertCount(3, array_filter($changed->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertContains('object fallback', array_column($changed->getDisplayList()->getOperations(), 'text'));
        $document->getElementById('typed')->setAttribute('type', 'image/svg+xml');
        $this->assertSame($first->getDisplayList()->getOperations(), $session->render()->getDisplayList()->getOperations());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame(['https://example.test/assets/image.svg'], $reads);
    }

    #[DataProvider('viewports')]
    public function testImageAttributesAndFallbackChangesKeepNativeOwners(float $width, float $height, float $dpr)
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="16"><rect width="32" height="16"/></svg>';
        $url = 'data:image/svg+xml,'.rawurlencode($svg);
        $session = (new HtmlRenderer())->createSession('<!doctype html><video id="v" poster="'.$url.'" width="48" height="24">video fallback</video><object id="o" data="'.$url.'" type="text/html">object fallback</object><embed id="e" src="'.$url.'" type="text/html">', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $document = $session->getDocument();
        $video = $document->getElementById('v');
        $object = $document->getElementById('o');
        $embed = $document->getElementById('e');
        $source = $document->saveHtml();
        $first = $session->render();
        $this->assertSame([48.0, 24.0], [$first->getBounds($video)[0]->width, $first->getBounds($video)[0]->height]);
        $this->assertCount(1, array_filter($first->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertContains('object fallback', array_column($first->getDisplayList()->getOperations(), 'text'));
        $object->setAttribute('type', ' IMAGE/SVG+XML; charset=utf-8 ');
        $embed->removeAttribute('type');
        $changed = $session->render();
        $this->assertCount(3, array_filter($changed->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertNotContains('object fallback', array_column($changed->getDisplayList()->getOperations(), 'text'));
        $video->setAttribute('style', 'display:none');
        $this->assertSame([], $session->render()->getBounds($video));
        $video->removeAttribute('style');
        $object->setAttribute('type', 'text/html');
        $embed->setAttribute('type', 'text/html');
        $this->assertSame($first->getDisplayList()->getOperations(), $session->render()->getDisplayList()->getOperations());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($video, $document->getElementById('v'));
        $this->assertSame($object, $document->getElementById('o'));
        $this->assertSame($embed, $document->getElementById('e'));
    }

    #[DataProvider('viewports')]
    public function testInlineImageObjectsKeepTheirIntrinsicSize(float $width, float $height, float $dpr)
    {
        $url = 'data:image/svg+xml,'.rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="32" height="16"/>');
        $session = (new HtmlRenderer())->createSession('<!doctype html><p style="margin:0">before<object id="o" data="'.$url.'"></object><embed id="e" src="'.$url.'">after</p>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $result = $session->render();
        foreach (['o', 'e'] as $id) {
            $bounds = $result->getBounds($session->getDocument()->getElementById($id))[0];
            $this->assertSame([32.0, 16.0], [$bounds->width, $bounds->height]);
        }
        $this->assertCount(2, array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertContains('before', array_column($result->getDisplayList()->getOperations(), 'text'));
        $this->assertContains('after', array_column($result->getDisplayList()->getOperations(), 'text'));
    }

    #[DataProvider('viewports')]
    public function testLoadedImagesSuppressFallbackPseudoBoxes(float $width, float $height, float $dpr)
    {
        $url = 'data:image/svg+xml,'.rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="32" height="16"><rect width="32" height="16"/></svg>');
        $html = '<!doctype html><style>video,object,embed,img{display:block}video::before,object::before,embed::before,img::before{content:"before"}video::after,object::after,embed::after,img::after{content:"after"}</style><video id="v" poster="'.$url.'">video fallback</video><object id="o" data="'.$url.'">object fallback</object><embed id="e" src="'.$url.'"><img id="i" src="'.$url.'">';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        $this->assertCount(4, array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertSame([], array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text'));
        foreach (['v', 'o', 'e', 'i'] as $id) {
            $bounds = $result->getBounds($document->getElementById($id))[0];
            $this->assertSame([32.0, 16.0], [$bounds->width, $bounds->height]);
        }
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('counterViewports')]
    public function testOnlyTheImageElementParticipatesInCounterScopes(float $width, float $height, float $dpr, int $depth)
    {
        $url = 'data:image/svg+xml,'.rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="32" height="16"><rect width="32" height="16"/></svg>');
        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><style>body{counter-reset:n}video,object,embed,img{display:block;counter-increment:n}'
            .'video::before,object::before,embed::before,img::before{counter-increment:n;content:"before"}'
            .'video::after,object::after,embed::after,img::after{counter-increment:n;content:"after"}'
            .'span{counter-increment:n}p::before{content:counter(n)}</style><video poster="'
            .$url
            .'"><span>video fallback</span></video><object data="'
            .$url
            .'"><span>object fallback</span></object><embed src="'
            .$url
            .'"><img src="'
            .$url
            .'"><p>X</p>',
        );
        $body = $document->body;
        for ($index = 0; $index < $depth; ++$index) {
            $wrapper = $document->createElement('div');
            while (null !== $body->firstChild) {
                $wrapper->appendChild($body->firstChild);
            }
            $body->appendChild($wrapper);
            $body = $wrapper;
        }
        $source = $document->saveHtml();
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $operations = $session->render()->getDisplayList()->getOperations();
        $this->assertSame(['4', 'X'], array_column(array_filter($operations, static fn (array $operation): bool => 'text' === $operation['type']), 'text'));
        $this->assertCount(4, array_filter($operations, static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function counterViewports(): iterable
    {
        foreach (self::viewports() as $name => $profile) {
            foreach ([0, 520] as $depth) {
                yield $name.'-'.$depth => [...$profile, $depth];
            }
        }
    }

    public static function viewports(): iterable
    {
        foreach ([[390.0, 844.0], [768.0, 1024.0], [1440.0, 900.0]] as [$width, $height]) {
            foreach ([1.0, 2.0] as $dpr) {
                yield $width.'-'.$dpr => [$width, $height, $dpr];
            }
        }
    }
}
