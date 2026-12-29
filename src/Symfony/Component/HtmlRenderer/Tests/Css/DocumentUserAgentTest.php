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
        $this->assertNull($context->userAgentStylesheet);
        $result = (new HtmlRenderer())->render('<h1 id="heading">Heading</h1><p id="paragraph">Paragraph</p><strong id="strong">Strong</strong>', $context);
        $document = $result->getDocument();
        $this->assertSame(8.0, $result->getBounds($document->querySelector('body'))[0]->x);
        $this->assertSame('32px', $result->getComputedStyle($document->getElementById('heading'))['font-size']);
        $this->assertSame('700', $result->getComputedStyle($document->getElementById('heading'))['font-weight']);
        $this->assertSame('700', $result->getComputedStyle($document->getElementById('strong'))['font-weight']);
        $this->assertSame('1em', $result->getComputedStyle($document->getElementById('paragraph'))['margin-top']);
    }

    public function testAuthorsCannotObserveTheQuirkyMarginsOfQuirksMode()
    {
        // In quirks mode the marker of the quirky margins of the HTML style sheet is internal, like Chrome's: author styles
        // neither read it nor set it
        $html = '<style>body{margin:0}td{padding:0;vertical-align:top}p{padding-top:var(--html-quirky-margin-top, 3px)}</style>'
            .'<table><tr><td id="a"><p id="p">x</p></td><td id="b"><div id="d" style="-renderer-quirky-margins:top;--html-quirky-margin-top:5px;margin-top:5px">y</div></td></tr></table>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(400, 300));
        $document = $result->getDocument();
        $this->assertArrayNotHasKey('--html-quirky-margin-top', $result->getComputedStyle($document->getElementById('p')));
        $this->assertSame('3px', $result->getComputedStyle($document->getElementById('p'))['padding-top']);
        // The first cell drops the quirky top margin of the paragraph at its start, the second keeps the margin of the author
        $this->assertSame(0.0, $result->getBounds($document->getElementById('p'))[0]->y - $result->getBounds($document->getElementById('a'))[0]->y);
        $this->assertSame(5.0, $result->getBounds($document->getElementById('d'))[0]->y - $result->getBounds($document->getElementById('b'))[0]->y);
    }

    public function testExplicitEmptyOrCustomDocumentPolicyKeepsControlDefaults()
    {
        foreach (['' => 0.0, 'body{margin:3px}' => 3.0] as $policy => $left) {
            $context = new RenderingContext(400, 300, null, null, null, null, [], $policy);
            $result = (new HtmlRenderer())->render('<h1 id="heading">Heading</h1><iframe id="frame"></iframe>', $context);
            $this->assertSame($left, $result->getBounds($result->getDocument()->querySelector('body'))[0]->x);
            $this->assertSame('16px', $result->getComputedStyle($result->getDocument()->getElementById('heading'))['font-size']);
            $this->assertSame('300px', $result->getComputedStyle($result->getDocument()->getElementById('frame'))['width']);
            $this->assertSame($policy, $context->withViewport(500, 400)->userAgentStylesheet);
        }
    }

    public function testControlDefaultBorderStyleKeepsAnAuthorBorderWidthUnderACustomDocumentPolicy()
    {
        $html = '<style>body{margin:0}.w{border-width:3px}.s{border:3px}.n{appearance:none;border-width:3px}</style>'
            .'<input id="text" class="w"><textarea id="area" class="w"></textarea><select id="select" class="w"></select><button id="button" class="w"></button>'
            .'<input id="checkbox" type="checkbox" class="w"><input id="plain-text" class="n"><input id="plain-checkbox" type="checkbox" class="n"><input id="shorthand" class="s"><div id="div" class="w"></div>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(800, 300, null, null, null, null, [], ''));
        $document = $result->getDocument();
        foreach (['text', 'area', 'select', 'button', 'checkbox', 'plain-text'] as $id) {
            $this->assertSame('3px', $result->getComputedStyle($document->getElementById($id))['border-top-width'], $id);
        }
        // Without the native appearance a checkbox has no default border, and the border shorthand resets the style
        foreach (['plain-checkbox', 'shorthand', 'div'] as $id) {
            $this->assertSame('0', $result->getComputedStyle($document->getElementById($id))['border-top-width'], $id);
        }
        $this->assertSame(6.0, $result->getBounds($document->getElementById('text'))[0]->width - $result->getBounds($document->getElementById('shorthand'))[0]->width);
    }

    public function testAuthorDeclarationsOverrideTheDefaultDocumentOrigin()
    {
        $result = (new HtmlRenderer())->render('<style>body{margin:0}h1{font-size:11px;font-weight:400;margin:0}</style><h1 id="heading">Heading</h1>', new RenderingContext(400, 300));
        $this->assertSame(0.0, $result->getBounds($result->getDocument()->querySelector('body'))[0]->x);
        $style = $result->getComputedStyle($result->getDocument()->getElementById('heading'));
        $this->assertSame('11px', $style['font-size']);
        $this->assertSame('400', $style['font-weight']);
    }

    public function testPreparsedAuthorRulesKeepTheSameDefaultOrigin()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{color:red}</style><p id="text">Text</p>');
        $native = (new StyleResolver())->resolve($document, 400, 300);
        $parsed = new ParsedStylesheet((new CssParser())->parse('p{color:red}'));
        $bundled = (new StyleResolver())->resolve($document, 400, 300, [], null, 0, null, $parsed);
        $this->assertSame($native[$document->getElementById('text')], $bundled[$document->getElementById('text')]);
    }

    public function testEmbeddedDocumentsInheritTheSelectedProfile()
    {
        foreach ([null, '', 'body{margin:3px}'] as $policy) {
            $session = (new HtmlRenderer())->createSession('<iframe id="frame" srcdoc="<body id=b>Child</body>"></iframe>', new RenderingContext(600, 400, null, null, null, null, [], $policy));
            $session->render();
            $child = $session->getEmbeddedSession($session->getDocument()->getElementById('frame'));
            $this->assertNotNull($child);
            $result = $child->render();
            $this->assertSame(null === $policy ? 8.0 : ('' === $policy ? 0.0 : 3.0), $result->getBounds($result->getDocument()->querySelector('body'))[0]->x);
            $this->assertSame($policy, $session->getContext()->userAgentStylesheet);
        }
    }
}
