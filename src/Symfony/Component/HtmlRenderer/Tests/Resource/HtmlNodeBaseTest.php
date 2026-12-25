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
use Symfony\Component\HtmlRenderer\Resource\UrlResolver;

final class HtmlNodeBaseTest extends TestCase
{
    #[DataProvider('provideDocumentBases')]
    public function testHyperlinksResolveTheHtmlBaseAgainstTheDocumentUrl(string $uri, string $base, string $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html>'.$base.'<a href="page.html">a</a>', \LIBXML_NOERROR);
        $document->documentURI = $uri;
        $result = (new HtmlRenderer())->render($document, new RenderingContext(640, 480));
        $this->assertSame([$expected], array_values(array_unique(array_column($result->getDisplayList()->getOperations(), 'href'))));
        $this->assertSame('page.html', $document->querySelector('a')->getAttribute('href'));
    }

    public static function provideDocumentBases(): iterable
    {
        yield 'retained-relative-base' => ['about:blank', '<base href="/relative/base">', 'page.html'];
        yield 'blank-relative' => ['about:blank', '<base href="assets/">', 'page.html'];
        yield 'blank-root-relative' => ['about:blank', '<base href="/doc/">', 'page.html'];
        yield 'data-relative' => ['data:text/html,example', '<base href="assets/">', 'page.html'];
        yield 'data-root-relative' => ['data:text/html,example', '<base href="/doc/">', 'page.html'];
        yield 'explicit-opaque-base' => ['https://example.test/doc/index.html', '<base href="about:blank">', 'page.html'];
        yield 'blank-absolute' => ['about:blank', '<base href="https://example.test/doc/">', 'https://example.test/doc/page.html'];
        yield 'https-empty' => ['https://example.test/doc/index.html?old#document', '<base href="">', 'https://example.test/doc/page.html'];
        yield 'https-fragment' => ['https://example.test/doc/index.html?old#document', '<base href="#part">', 'https://example.test/doc/page.html'];
        yield 'file-empty' => ['file:///doc/index.html?old#document', '<base href="">', 'file:///doc/page.html'];
        yield 'file-fragment' => ['file:///doc/index.html?old#document', '<base href="#part">', 'file:///doc/page.html'];
        yield 'logical-empty' => ['/doc/index.html?old#document', '<base href="">', '/doc/page.html'];
        yield 'logical-fragment' => ['/doc/index.html?old#document', '<base href="#part">', '/doc/page.html'];
        yield 'https-relative' => ['https://example.test/templates/index.html', '<base href="assets/">', 'https://example.test/templates/assets/page.html'];
        yield 'https-root-relative' => ['https://example.test/templates/index.html', '<base href="/doc/">', 'https://example.test/doc/page.html'];
        yield 'file-relative' => ['file:///templates/index.html', '<base href="assets/">', 'file:///templates/assets/page.html'];
        yield 'file-root-relative' => ['file:///templates/index.html', '<base href="/doc/">', 'file:///doc/page.html'];
        yield 'logical-relative' => ['/templates/index.html', '<base href="assets/">', '/templates/assets/page.html'];
        yield 'logical-root-relative' => ['/templates/index.html', '<base href="/doc/">', '/doc/page.html'];
        yield 'logical-document-relative' => ['templates/index.html', '', 'templates/page.html'];
        yield 'https-document' => ['https://example.test/templates/index.html', '', 'https://example.test/templates/page.html'];
        yield 'blank-document' => ['about:blank', '', 'page.html'];
    }

    public function testRetainedRelativeBaseDoesNotRewriteAnHtmlLink()
    {
        $result = (new HtmlRenderer())->render('<base href="/relative/base"><a href="doc">a</a>', new RenderingContext(640, 480));
        $this->assertSame(['doc'], array_values(array_unique(array_column($result->getDisplayList()->getOperations(), 'href'))));
    }

    public function testImagesAndStyleOriginsUseTheSameHtmlBaseAndRefreshAfterMutation()
    {
        $requests = [];
        $loader = new ResourceLoader(static function (string $url) use (&$requests): string {
            $requests[] = $url;

            return match (basename($url)) {
                'app.css' => '@import "nested.css"; #external { background-image: url(external.svg) }',
                'nested.css' => '#external { color: red }',
                default => '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="15"><rect width="20" height="15" fill="red"/></svg>',
            };
        });
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><base href="/doc/"><link rel="stylesheet" href="app.css"><style>#inline { background-image: url(inline.svg) }</style><a href="page.html">a</a><img src="image.svg"><div id="external">e</div><div id="inline">i</div>', \LIBXML_NOERROR);
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(640, 480, null, $loader));
        $result = $session->render();
        $this->assertSame(['page.html'], array_values(array_unique(array_column($result->getDisplayList()->getOperations(), 'href'))));
        foreach (['app.css', 'nested.css', 'image.svg', 'external.svg', 'inline.svg'] as $url) {
            $this->assertContains($url, $requests, json_encode($requests));
            $this->assertNotContains('/doc/'.$url, $requests);
        }
        $this->assertSame('red', $result->getComputedStyle($document->getElementById('external'))['color']);
        $document->querySelector('base')->setAttribute('href', 'https://example.test/doc/');
        $session->invalidate();
        $requests = [];
        $result = $session->render();
        $this->assertSame(['https://example.test/doc/page.html'], array_values(array_unique(array_column($result->getDisplayList()->getOperations(), 'href'))));
        foreach (['app.css', 'nested.css', 'image.svg', 'external.svg', 'inline.svg'] as $url) {
            $this->assertContains('https://example.test/doc/'.$url, $requests);
        }
    }

    public function testChangingTheDocumentUrlRefreshesAnInitiallyBlankNodeBase()
    {
        $document = \Dom\HTMLDocument::createFromString('<a href="page.html">a</a>', \LIBXML_NOERROR);
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(640, 480));
        $this->assertSame('about:blank', $document->querySelector('a')->baseURI);
        $this->assertSame(['page.html'], array_values(array_unique(array_column($session->render()->getDisplayList()->getOperations(), 'href'))));
        foreach (['https://example.test/doc/index.html' => 'https://example.test/doc/page.html', 'https://example.test/doc/index.html?query#document' => 'https://example.test/doc/page.html', 'file:///doc/index.html' => 'file:///doc/page.html', '/logical/index.html' => '/logical/page.html'] as $uri => $expected) {
            $document->documentURI = $uri;
            $session->invalidate();
            $this->assertSame($uri, $document->querySelector('a')->baseURI);
            $this->assertSame([$expected], array_values(array_unique(array_column($session->render()->getDisplayList()->getOperations(), 'href'))));
        }
    }

    public function testDocumentHostChangesInvalidateRelativeBaseLinksAndResources()
    {
        $requests = [];
        $resources = new ResourceLoader(static function (string $url) use (&$requests): string {
            $requests[] = $url;

            return str_ends_with($url, '.css') ? '#target { background-image: url(background.svg) }' : '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="15"/>';
        });
        $document = \Dom\HTMLDocument::createFromString('<base href="/doc/"><link rel="stylesheet" href="app.css"><a href="page.html">a</a><img src="image.svg"><div id="target">t</div>', \LIBXML_NOERROR);
        $document->documentURI = 'https://one.test/page';
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(640, 480, null, $resources));
        $before = $session->render();
        $this->assertSame(['https://one.test/doc/page.html'], array_values(array_unique(array_column($before->getDisplayList()->getOperations(), 'href'))));
        $document->documentURI = 'https://two.test/page';
        $requests = [];
        $after = $session->render();
        $this->assertNotSame($before, $after);
        $this->assertSame(['https://two.test/doc/page.html'], array_values(array_unique(array_column($after->getDisplayList()->getOperations(), 'href'))));
        foreach (['app.css', 'image.svg', 'background.svg'] as $file) {
            $this->assertContains('https://two.test/doc/'.$file, $requests);
        }
        $this->assertSame($after, $session->render());
    }

    public function testLogicalStylesheetOriginsRemainRelativeToTheirSource()
    {
        $this->assertSame('/styles/base.css', UrlResolver::resolve('base.css', '/styles/app.css'));
        $this->assertSame('styles/base.css', UrlResolver::resolve('base.css', 'styles/app.css'));
    }
}
