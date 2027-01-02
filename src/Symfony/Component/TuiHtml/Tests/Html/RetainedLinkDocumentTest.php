<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\TuiHtml\Tests\Compatibility\DocumentScenario;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensityNamesTrait;

final class RetainedLinkDocumentTest extends TestCase
{
    use DensityNamesTrait;

    #[DataProvider('densities')]
    public function testLinksResolveAgainstTheBase(string $density)
    {
        $html = '<!DOCTYPE html><html><head><base href="https://symfony.com/doc/current/"><base href="https://example.com/"></head><body><p><a href="components/tui.html">a</a> <a href="../index.html">b</a> <a href="#top">c</a> <a href="mailto:a@b.c">d</a></p><nav style="display: flex"><a href="/blog">e</a></nav></body></html>';
        $document = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 80, 12, ['density' => $density], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $links = self::links($session->render()->getDisplayList()->getOperations());
        $this->assertSame(['https://symfony.com/doc/current/components/tui.html', 'https://symfony.com/doc/index.html', '#top', 'mailto:a@b.c'], \array_slice($links, 0, 4));
        $this->assertStringContainsString(';https://symfony.com/doc/current/components/tui.html'."\x07", implode('', $lines));
        $this->assertSame('https://symfony.com/blog', $links[4]);
        $link = $document->querySelector('nav a');
        $this->assertSame(['a', ['href' => '/blog']], [$link->localName, ['href' => $link->getAttribute('href')]]);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($document, $session->getDocument());
    }

    #[DataProvider('densities')]
    public function testARelativeBaseIsIgnored(string $density)
    {
        $html = '<base href="/doc/"><p><a href="page.html">a</a></p>';
        $document = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 80, 12, ['density' => $density], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $this->assertSame(['page.html'], self::links($session->render()->getDisplayList()->getOperations()));
        $this->assertSame($source, $document->saveHtml());
    }

    private static function links(array $operations): array
    {
        return array_values(array_unique(array_column($operations, 'href')));
    }
}
