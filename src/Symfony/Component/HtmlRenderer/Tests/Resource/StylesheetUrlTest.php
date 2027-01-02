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

final class StylesheetUrlTest extends TestCase
{
    #[DataProvider('provideResourceUrls')]
    public function testResourceUrlsNormalizeDotSegments(string $source, string $expected)
    {
        $requests = [];
        $resources = new ResourceLoader(static function (string $url) use (&$requests, $source): ?string {
            $requests[] = $url;

            return 'https://example.test/assets/css/app.css' === $url ? '#box{width:10px;height:10px;background-image:url('.$source.')}' : null;
        });
        $result = new HtmlRenderer()->render('<link rel="stylesheet" href="https://example.test/assets/css/app.css"><div id="box"></div>', new RenderingContext(100, 100, null, $resources));
        $this->assertSame('url("'.$expected.'")', $result->getComputedStyle($result->getDocument()->getElementById('box'))['background-image']);
        $this->assertContains($expected, $requests);
    }

    public static function provideResourceUrls(): iterable
    {
        yield ['%2e%2e/logo.svg', 'https://example.test/assets/logo.svg'];
        yield ['https://cdn.test/a/%2e%2e/logo.svg', 'https://cdn.test/logo.svg'];
        yield ['//cdn.test/a/../logo.svg', 'https://cdn.test/logo.svg'];
        yield ['file:///assets/css/../logo.svg', 'file:///assets/logo.svg'];
    }

    public function testImageSetStringResourcesUseTheirStylesheetBase()
    {
        $requests = [];
        $resources = new ResourceLoader(static function (string $url) use (&$requests): ?string {
            $requests[] = $url;

            return '/css/app.css' === $url ? '#box{width:10px;height:10px;background-image:image-set("one.svg" 1x)}' : null;
        });
        $result = new HtmlRenderer()->render('<link rel="stylesheet" href="/css/app.css"><div id="box"></div>', new RenderingContext(100, 100, null, $resources));
        $this->assertSame('image-set("/css/one.svg" 1x)', $result->getComputedStyle($result->getDocument()->getElementById('box'))['background-image']);
        $this->assertContains('/css/one.svg', $requests);
        $this->assertNotContains('one.svg', $requests);
    }

    public function testVariableUrlsUseTheConsumingStylesheetForElementsAndPseudos()
    {
        $requests = [];
        $sources = [
            '/a/variables.css' => ':root{--picture:url(icon.svg)}',
            '/b/rules.css' => '#box{width:10px;height:10px;background-image:var(--picture)}#box::before{content:"";display:block;width:5px;height:5px;background-image:var(--picture)}',
            '/b/icon.svg' => '<svg xmlns="http://www.w3.org/2000/svg" width="4" height="2"><rect width="4" height="2" fill="blue"/></svg>',
        ];
        $resources = new ResourceLoader(static function (string $url) use ($sources, &$requests): ?string {
            $requests[] = $url;

            return $sources[$url] ?? null;
        });
        $result = new HtmlRenderer()->render('<link rel="stylesheet" href="/a/variables.css"><link rel="stylesheet" href="/b/rules.css"><div id="box"></div>', new RenderingContext(100, 100, null, $resources));
        $this->assertSame('url("/b/icon.svg")', $result->getComputedStyle($result->getDocument()->getElementById('box'))['background-image']);
        $this->assertContains('/b/icon.svg', $requests);
        $this->assertNotContains('/a/icon.svg', $requests);
        $this->assertCount(2, array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'background-image' === $operation['type']));
    }

    public function testVariableUrlsInKeyframesUseTheirStylesheetBase()
    {
        $resources = new ResourceLoader(static fn (string $url): ?string => match ($url) {
            '/a/variables.css' => ':root{--picture:url(icon.svg)}',
            '/b/animation.css' => '@keyframes picture{from{background-image:var(--picture)}to{background-image:var(--picture)}}#box{width:10px;height:10px;animation:picture 1s linear both}',
            default => null,
        });
        $result = new HtmlRenderer()->render('<link rel="stylesheet" href="/a/variables.css"><link rel="stylesheet" href="/b/animation.css"><div id="box"></div>', new RenderingContext(100, 100, null, $resources));
        $this->assertSame('url("/b/icon.svg")', $result->getComputedStyle($result->getDocument()->getElementById('box'))['background-image']);
    }

    public function testChangingTheDocumentUriInvalidatesCachedResources()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><link rel="stylesheet" href="app.css"><div id="box"></div>');
        $document->documentURI = 'https://example.test/first/page';
        $resources = new ResourceLoader(static fn (string $url): ?string => match ($url) {
            'https://example.test/first/app.css' => '#box{width:20px}',
            'https://example.test/second/app.css' => '#box{width:40px}',
            default => null,
        });
        $session = new HtmlRenderer()->createSession($document, new RenderingContext(100, 100, null, $resources));
        $first = $session->render();
        $this->assertSame(20.0, $first->getBounds($document->getElementById('box'))[0]->width);
        $document->documentURI = 'https://example.test/second/page';
        $second = $session->render();
        $this->assertNotSame($first, $second);
        $this->assertSame(40.0, $second->getBounds($document->getElementById('box'))[0]->width);
        $this->assertSame($second, $session->render());
    }

    public function testEscapedRelativeImportsAndCyclesRetainTheirSource()
    {
        $requests = [];
        $resources = new ResourceLoader(static function (string $url) use (&$requests): ?string {
            $requests[] = $url;

            return match ($url) {
                '/css/app.css' => '@import "theme\\2e css";',
                '/css/theme.css' => '@import "./app.css"; #box{width:35px}',
                default => null,
            };
        });
        $result = new HtmlRenderer()->render('<link rel="stylesheet" href="/css/app.css"><div id="box"></div>', new RenderingContext(100, 100, null, $resources));
        $this->assertSame(['/css/app.css', '/css/theme.css'], $requests);
        $this->assertSame(35.0, $result->getBounds($result->getDocument()->getElementById('box'))[0]->width);
    }

    public function testImageSourcesUseTheNativeDocumentBaseUri()
    {
        $requests = [];
        $resources = new ResourceLoader(static function (string $url) use (&$requests): ?string {
            $requests[] = $url;

            return 'https://example.test/assets/icon.svg' === $url ? '<svg xmlns="http://www.w3.org/2000/svg" width="4" height="2"/>' : null;
        });
        $result = new HtmlRenderer()->render('<!doctype html><base href="https://example.test/assets/"><img id="image" src="icon.svg">', new RenderingContext(100, 100, null, $resources));
        $this->assertSame(['https://example.test/assets/icon.svg'], $requests);
        $this->assertCount(1, array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertSame('icon.svg', $result->getDocument()->getElementById('image')->getAttribute('src'));
    }

    public function testLinkedStylesheetsUseTheNativeDocumentBaseUri()
    {
        $requests = [];
        $resources = new ResourceLoader(static function (string $url) use (&$requests): ?string {
            $requests[] = $url;

            return 'https://example.test/page/styles/app.css' === $url ? '#box{width:50px}' : null;
        });
        $result = new HtmlRenderer()->render('<!doctype html><base href="https://example.test/page/"><link rel="stylesheet" href="styles/app.css"><div id="box"></div>', new RenderingContext(100, 100, null, $resources));
        $this->assertContains('https://example.test/page/styles/app.css', $requests);
        $this->assertSame(50.0, $result->getBounds($result->getDocument()->getElementById('box'))[0]->width);
    }
}
