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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ForcedColorAdjustmentPaintingTest extends TestCase
{
    public function testInheritedOptOutAndExplicitAutoKeepTheirOwnPaintOwnership()
    {
        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><style>body{margin:0}#owner{forced-color-adjust:none;background:blue;color:yellow}'
            .'#auto{forced-color-adjust:auto;color:red}#again{forced-color-adjust:none;color:lime}'
            .'#owner::before{content:"Pseudo"}</style><div id="owner">Direct<span>Inherited</span>'
            .'<span id="auto">Automatic<span id="again">OptedOut</span></span></div><p>Ordinary</p>',
        );
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(500, 300));
        $ops = $result->getDisplayList()->getOperations();
        $texts = [];
        foreach ($ops as $op) {
            if ('text' === $op['type']) {
                $texts[$op['text']] = $op;
            }
        }
        foreach (['Direct', 'Inherited', 'OptedOut', 'Pseudo'] as $text) {
            $this->assertSame('none', $texts[$text]['forced-color-adjust']);
        }
        foreach (['Automatic', 'Ordinary'] as $text) {
            $this->assertArrayNotHasKey('forced-color-adjust', $texts[$text]);
        }
        $backgrounds = array_values(array_filter($ops, static fn ($o) => 'rectangle' === $o['type'] && '#0000ff' === $o['color']));
        $this->assertCount(1, $backgrounds);
        $this->assertSame('none', $backgrounds[0]['forced-color-adjust']);
        $this->assertSame($source, $document->saveHtml());
    }

    public function testDocumentCanvasUsesItsActualBackgroundSource()
    {
        foreach (['html{forced-color-adjust:none}body{forced-color-adjust:auto;background:blue}' => false, 'body{forced-color-adjust:none;background:blue}' => true] as $css => $none) {
            $doc = \Dom\HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style><p>Text</p>');
            $result = (new HtmlRenderer())->render($doc, new RenderingContext(300, 200));
            $ops = array_values(array_filter($result->getDisplayList()->getOperations(), static fn ($o) => 'rectangle' === $o['type'] && '#0000ff' === $o['color']));
            $this->assertNotEmpty($ops);
            foreach ($ops as $op) {
                $this->assertSame($none, isset($op['forced-color-adjust']));
            }
        }
    }

    public function testOrdinaryPaintDoesNotAcquireAdjustmentMetadata()
    {
        $doc = \Dom\HTMLDocument::createFromString('<!doctype html><p style="color:red;background:blue;border:1px solid green;filter:invert(1)">Plain</p>');
        $ops = (new HtmlRenderer())->render($doc, new RenderingContext(300, 200))->getDisplayList()->getOperations();
        $this->assertNotEmpty($ops);
        foreach ($ops as $op) {
            $this->assertArrayNotHasKey('forced-color-adjust', $op);
        }
    }

    public function testEmbeddedDocumentsKeepTheirOwnAdjustmentPolicy()
    {
        foreach (['none', 'auto'] as $parent) {
            $inner = '<p>AutomaticChild</p><p style="forced-color-adjust:none">OptedOutChild</p>';
            $session = (new HtmlRenderer())->createSession('<!doctype html><style>iframe{forced-color-adjust:'.$parent.';width:200px;height:100px}</style><iframe srcdoc="'.htmlspecialchars($inner).'"/>', new RenderingContext(400, 300));
            $source = $session->getDocument()->saveHtml();
            $result = $session->render();
            $frame = $session->getDocument()->querySelector('iframe');
            $child = $session->getEmbeddedSession($frame);
            $texts = [];
            foreach ($result->getDisplayList()->getOperations() as $op) {
                if ('text' === $op['type']) {
                    $texts[$op['text']] = $op;
                }
            }
            $this->assertArrayNotHasKey('forced-color-adjust', $texts['AutomaticChild']);
            $this->assertSame('none', $texts['OptedOutChild']['forced-color-adjust']);
            $this->assertSame($source, $session->getDocument()->saveHtml());
            $this->assertSame($child, $session->getEmbeddedSession($frame));
            $this->assertSame($result, $session->render());
            $frame->setAttribute('style', 'forced-color-adjust:'.('none' === $parent ? 'auto' : 'none'));
            $after = [];
            foreach ($session->render()->getDisplayList()->getOperations() as $op) {
                if ('text' === $op['type']) {
                    $after[$op['text']] = $op;
                }
            }$this->assertSame($texts, $after);
            $this->assertSame($child, $session->getEmbeddedSession($frame));
        }
    }

    public function testReplacedContentKeepsItsHostOptOut()
    {
        $provider = new class implements \Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface {
            public function getIntrinsicSize(): \Symfony\Component\HtmlRenderer\Content\IntrinsicSize
            {
                return new \Symfony\Component\HtmlRenderer\Content\IntrinsicSize(16, 32, 16);
            }

            public function layout(float $width, float $availableHeight): \Symfony\Component\HtmlRenderer\Content\ContentLayout
            {
                return new \Symfony\Component\HtmlRenderer\Content\ContentLayout(16, new \Symfony\Component\HtmlRenderer\Paint\DisplayList([['type' => 'text', 'x' => 0., 'y' => 0., 'width' => $width, 'height' => 16., 'text' => 'Replacement', 'color' => 'red']]));
            }
        };
        $resolver = static fn (\Dom\Element $element) => 'custom-view' === $element->localName ? $provider : null;
        $context = new RenderingContext(300, 200, null, null, null, null, [], null, [], null, $resolver);
        $result = (new HtmlRenderer())->render('<!doctype html><custom-view style="display:block;forced-color-adjust:none"></custom-view>', $context);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn ($o) => 'text' === $o['type'] && 'Replacement' === $o['text']));
        $this->assertCount(1, $text);
        $this->assertSame('none', $text[0]['forced-color-adjust'] ?? null);
    }
}
