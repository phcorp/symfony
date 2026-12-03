<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Css\ParsedStylesheet;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class DocumentUserAgentTest extends TestCase
{
    public function testDefaultContextUsesTheMeasuredDocumentRules()
    {
        $context = new RenderingContext(400, 300);
        self::assertNull($context->userAgentStylesheet);
        $result = (new HtmlRenderer())->render('<h1 id="heading">Heading</h1><p id="paragraph">Paragraph</p><strong id="strong">Strong</strong>', $context);
        $document = $result->getDocument();
        self::assertSame(8.0, $result->getBounds($document->querySelector('body'))[0]->x);
        self::assertSame('32px', $result->getComputedStyle($document->getElementById('heading'))['font-size']);
        self::assertSame('700', $result->getComputedStyle($document->getElementById('heading'))['font-weight']);
        self::assertSame('700', $result->getComputedStyle($document->getElementById('strong'))['font-weight']);
        self::assertSame('1em', $result->getComputedStyle($document->getElementById('paragraph'))['margin-top']);
    }

    public function testExplicitEmptyOrCustomDocumentPolicyKeepsControlDefaults()
    {
        foreach (['' => 0.0, 'body{margin:3px}' => 3.0] as $policy => $left) {
            $context = new RenderingContext(400, 300, null, null, null, null, [], $policy);
            $result = (new HtmlRenderer())->render('<h1 id="heading">Heading</h1><iframe id="frame"></iframe>', $context);
            self::assertSame($left, $result->getBounds($result->getDocument()->querySelector('body'))[0]->x);
            self::assertSame('16px', $result->getComputedStyle($result->getDocument()->getElementById('heading'))['font-size']);
            self::assertSame('300px', $result->getComputedStyle($result->getDocument()->getElementById('frame'))['width']);
            self::assertSame($policy, $context->withViewport(500, 400)->userAgentStylesheet);
        }
    }

    public function testAuthorDeclarationsOverrideTheDefaultDocumentOrigin()
    {
        $result = (new HtmlRenderer())->render('<style>body{margin:0}h1{font-size:11px;font-weight:400;margin:0}</style><h1 id="heading">Heading</h1>', new RenderingContext(400, 300));
        self::assertSame(0.0, $result->getBounds($result->getDocument()->querySelector('body'))[0]->x);
        $style = $result->getComputedStyle($result->getDocument()->getElementById('heading'));
        self::assertSame('11px', $style['font-size']);
        self::assertSame('400', $style['font-weight']);
    }

    public function testPreparsedAuthorRulesKeepTheSameDefaultOrigin()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{color:red}</style><p id="text">Text</p>');
        $native = (new StyleResolver())->resolve($document, 400, 300);
        $parsed = new ParsedStylesheet((new CssParser())->parse('p{color:red}'));
        $bundled = (new StyleResolver())->resolve($document, 400, 300, [], null, 0, null, $parsed);
        self::assertSame($native[$document->getElementById('text')], $bundled[$document->getElementById('text')]);
    }

    public function testEmbeddedDocumentsInheritTheSelectedProfile()
    {
        foreach ([null, '', 'body{margin:3px}'] as $policy) {
            $session = (new HtmlRenderer())->createSession('<iframe id="frame" srcdoc="<body id=b>Child</body>"></iframe>', new RenderingContext(600, 400, null, null, null, null, [], $policy));
            $session->render();
            $child = $session->getEmbeddedSession($session->getDocument()->getElementById('frame'));
            self::assertNotNull($child);
            $result = $child->render();
            self::assertSame(null === $policy ? 8.0 : ('' === $policy ? 0.0 : 3.0), $result->getBounds($result->getDocument()->querySelector('body'))[0]->x);
            self::assertSame($policy, $session->getContext()->userAgentStylesheet);
        }
    }
}
