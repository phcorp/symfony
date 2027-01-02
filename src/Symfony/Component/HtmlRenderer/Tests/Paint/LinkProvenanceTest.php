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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Text\TextRun;
use Symfony\Component\HtmlRenderer\Text\TextSelection;

final class LinkProvenanceTest extends TestCase
{
    public function testNestedInlineGeneratedAndWrappedTextKeepTheLink()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>*{margin:0}p{width:40px}a::before{content:"["}a::after{content:"]"}</style><p><a href="../page.html"><b>Alpha</b> Beta Gamma</a> Tail</p>');
        $document->documentURI = 'https://example.test/docs/current/index.html';
        $text = self::text((new HtmlRenderer())->render($document, new RenderingContext(160, 160))->getDisplayList()->getOperations());
        $linked = array_values(array_filter($text, static fn (array $operation) => isset($operation['href'])));
        $this->assertGreaterThan(3, \count($linked));
        $this->assertSame(['https://example.test/docs/page.html'], array_values(array_unique(array_column($linked, 'href'))));
        $this->assertStringContainsString('[', implode('', array_column($linked, 'text')));
        $this->assertStringContainsString(']', implode('', array_column($linked, 'text')));
        $this->assertStringContainsString('Alpha', implode('', array_column($linked, 'text')));
        $this->assertStringNotContainsString('Tail', implode('', array_column($linked, 'text')));
        $this->assertSame('../page.html', $document->querySelector('a')->getAttribute('href'));
    }

    public function testForeignSourceDocumentOwnsTheBaseAndSelectionRetainsMetadata()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><a href="next"><i>abc</i></a>');
        $document->documentURI = 'https://foreign.test/path/current';
        $node = $document->querySelector('i')->firstChild;
        $run = new TextRun(0, 3, new TextSelection(1, 2, false), null, [0.0, 8.0, 16.0, 24.0]);
        $fragment = new Fragment($node, new Rect(0, 0, 24, 16), ['font-size' => '16'], 'abc', [], null, null, [], $run);
        $operations = (new Painter())->paint($fragment)->getOperations();
        $text = self::text($operations);
        $this->assertCount(3, $text);
        foreach ($text as $operation) {
            $this->assertSame('abc', $operation['text']);
            $this->assertSame('https://foreign.test/path/next', $operation['href']);
        }
        $this->assertNotContains('caret', array_column($operations, 'type'));
    }

    public function testShadowAndSlottedOwnersKeepTheirOwnLinks()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><base href="https://example.test/docs/"><x-card><template shadowrootmode="open"><a href="shadow"><b>Shadow</b></a><slot></slot></template><a href="light"><i>Light</i></a></x-card>', new RenderingContext(400, 200));
        $text = self::text($session->render()->getDisplayList()->getOperations());
        $links = [];
        foreach ($text as $operation) {
            $links[$operation['text']] = $operation['href'] ?? null;
        }
        $this->assertSame('https://example.test/docs/shadow', $links['Shadow']);
        $this->assertSame('https://example.test/docs/light', $links['Light']);
        $this->assertSame('light', $session->getDocument()->querySelector('x-card > a')->getAttribute('href'));
        $this->assertStringContainsString('href="shadow"', $session->getDocument()->querySelector('template')->innerHTML);
    }

    public function testSourceLinkAndBaseMutationsInvalidateWithoutStaleMetadata()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><base href="https://one.test/"><a href="path">Link</a>', new RenderingContext(400, 200));
        $this->assertSame('https://one.test/path', self::text($session->render()->getDisplayList()->getOperations())[0]['href']);
        $session->getDocument()->querySelector('base')->setAttribute('href', 'https://two.test/');
        $this->assertSame('https://two.test/path', self::text($session->render()->getDisplayList()->getOperations())[0]['href']);
        $session->getDocument()->querySelector('a')->removeAttribute('href');
        $this->assertArrayNotHasKey('href', self::text($session->render()->getDisplayList()->getOperations())[0]);
    }

    public function testPlainTextOperationsStayUnchangedAndHaveNoFabricatedLink()
    {
        $result = (new HtmlRenderer())->render('<!doctype html><a>Text</a><span>Plain</span>', new RenderingContext(400, 200));
        foreach (self::text($result->getDisplayList()->getOperations()) as $operation) {
            $this->assertArrayNotHasKey('href', $operation);
            $this->assertArrayNotHasKey('link-id', $operation);
        }
    }

    private static function text(array $operations): array
    {
        return array_values(array_filter($operations, static fn (array $operation) => 'text' === $operation['type']));
    }
}
