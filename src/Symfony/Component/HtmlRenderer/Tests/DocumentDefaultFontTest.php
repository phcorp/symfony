<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DocumentDefaultFontTest extends TestCase
{
    public function testTheUnstyledDocumentUsesTheGenericSerifProfile()
    {
        $context = new RenderingContext(390, 844);
        $session = (new HtmlRenderer())->createSession('<!doctype html><p>Default text</p>', $context);
        $this->assertSame('serif', $context->defaultFont->family);
        $this->assertSame('serif', $session->render()->getComputedStyle($session->getDocument()->querySelector('p'))['font-family']);
        $this->assertSame($context->defaultFont, $context->withViewport(800, 600)->defaultFont);
        $this->assertSame('sans-serif', (new FontStyle())->family, 'The standalone font request object keeps its existing default.');
    }

    public function testAnExplicitFontRemainsTheDocumentProfileAcrossResizingAndFrames()
    {
        $font = new FontStyle('Example Serif', 20, 25);
        $context = new RenderingContext(300, 200, null, null, null, $font);
        $session = (new HtmlRenderer())->createSession('<!doctype html><p>Parent</p><iframe srcdoc="&lt;p&gt;Child&lt;/p&gt;"></iframe>', $context);
        $session->render();
        $this->assertSame($font, $context->defaultFont);
        $this->assertSame($font, $context->withViewport(800, 600)->defaultFont);
        $this->assertSame('Example Serif', $session->render()->getComputedStyle($session->getDocument()->querySelector('p'))['font-family']);
        $child = $session->getEmbeddedSession($session->getDocument()->querySelector('iframe'));
        $this->assertNotNull($child);
        $this->assertSame($font, $child->getContext()->defaultFont);
        $this->assertSame('Example Serif', $child->render()->getComputedStyle($child->getDocument()->querySelector('p'))['font-family']);
    }

    public function testTheDefaultEmbeddedDocumentAlsoUsesTheSerifProfile()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><iframe srcdoc="&lt;p&gt;Child&lt;/p&gt;"></iframe>', new RenderingContext(300, 200));
        $child = $session->getEmbeddedSession($session->getDocument()->querySelector('iframe'));
        $this->assertNotNull($child);
        $this->assertSame('serif', $child->getContext()->defaultFont->family);
        $this->assertSame('serif', $child->render()->getComputedStyle($child->getDocument()->querySelector('p'))['font-family']);
    }
}
