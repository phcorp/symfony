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

final class BodyBaseTest extends TestCase
{
    #[DataProvider('provideBases')]
    public function testFirstEligibleHtmlBaseAlsoWorksOutsideTheHead(string $source, string $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html>'.$source.'<a href="page.html">Link</a>');
        $before = $document->saveHtml();
        $anchor = $document->querySelector('a');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 300));
        $this->assertSame([$expected], array_values(array_unique(array_column($result->getDisplayList()->getOperations(), 'href'))));
        $this->assertSame($before, $document->saveHtml());
        $this->assertSame($anchor, $document->querySelector('a'));
    }

    public static function provideBases(): iterable
    {
        yield ['<body><base href="https://example.test/one/">', 'https://example.test/one/page.html'];
        yield ['<body><base><base href="https://example.test/one/"><base href="https://example.test/two/">', 'https://example.test/one/page.html'];
        yield ['<body><svg><base href="https://foreign.test/"></base></svg><base href="https://example.test/one/">', 'https://example.test/one/page.html'];
        yield ['<body><template><base href="https://inert.test/"></template><base href="https://example.test/one/">', 'https://example.test/one/page.html'];
        yield ['<head><base href="https://head.test/"></head><body><base href="https://body.test/">', 'https://head.test/page.html'];
        yield ['<body><base href="assets/">', 'page.html'];
        yield ['<body>', 'page.html'];
    }

    public function testBodyBaseFeedsStylesheetAndImageResourceOrigins()
    {
        $requests = [];
        $loader = new ResourceLoader(static function (string $url) use (&$requests): ?string {
            $requests[] = $url;

            return match ($url) {
                'https://example.test/assets/app.css' => 'p{color:lime}', 'https://example.test/assets/icon.svg' => '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><rect width="8" height="8" fill="blue"/></svg>',default => null,
            };
        });
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body><base href="https://example.test/assets/"><link rel="stylesheet" href="app.css"><p>Text</p><img src="icon.svg">');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(300, 100, null, $loader));
        $this->assertContains('https://example.test/assets/app.css', $requests);
        $this->assertContains('https://example.test/assets/icon.svg', $requests);
        $this->assertSame('lime', $result->getComputedStyle($document->querySelector('p'))['color']);
        $this->assertContains('svg', array_column($result->getDisplayList()->getOperations(), 'type'));
        $this->assertSame($source, $document->saveHtml());
    }

    public function testChangingBodyBaseRefreshesTheSameSourceOwner()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><body><base href="https://example.test/one/"><a href="page.html">Link</a>', new RenderingContext(300, 100));
        $document = $session->getDocument();
        $anchor = $document->querySelector('a');
        $this->assertSame(['https://example.test/one/page.html'], array_values(array_unique(array_column($session->render()->getDisplayList()->getOperations(), 'href'))));
        $document->querySelector('base')->setAttribute('href', 'https://example.test/two/');
        $this->assertSame(['https://example.test/two/page.html'], array_values(array_unique(array_column($session->render()->getDisplayList()->getOperations(), 'href'))));
        $this->assertSame($anchor, $document->querySelector('a'));
    }

    public function testInlineUrlsResolveLazilyWithoutRebasingCustomPropertyTokens()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body><base href="https://example.test/assets/"><div id="target" style="--image:url(icon.svg);background-image:var(--image);color:red"></div>');
        $source = $document->saveHtml();
        $resolver = new \Symfony\Component\HtmlRenderer\Css\StyleResolver();
        $styles = $resolver->resolve($document, 300, 100);
        $element = $document->getElementById('target');
        $this->assertSame('url(icon.svg)', $styles[$element]['--image']);
        $this->assertSame('url("https://example.test/assets/icon.svg")', $styles[$element]['background-image']);
        $this->assertSame('red', $styles[$element]['color']);
        $this->assertSame($source, $document->saveHtml());
    }
}
