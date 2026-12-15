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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingFrame;

class CycleCollectionTest extends TestCase
{
    /** Indented, justified, multi-column, list and plaintext paragraphs: the layouts that walk their boxes recursively */
    private const TYPICAL_DOCUMENT = '<style>p { text-indent: 2em } .j { text-align: justify; width: 20em } .c { columns: 2 }</style>'
        .'<h1>Title</h1><p>Some text with <b>bold</b> and <a href="#x">a link</a> that wraps across several lines of the page body.</p>'
        .'<p class="j">Justified text with enough words to fill more than one line so that the free space is shared out between the words.</p>'
        .'<div class="c"><p>First column text that goes on.</p><p>Second column text that goes on too.</p></div>'
        .'<ul><li>One</li><li>Two <i>items</i></li></ul><p style="unicode-bidi: plaintext">Plain text paragraph</p>'
        .'<table><tr><td>a</td><td>b</td></tr></table>';

    public function testRenderingKeepsTheCollectorEnabled()
    {
        gc_enable();
        $session = (new HtmlRenderer())->createSession('<p>Text</p>', new RenderingContext(100, 50));
        $session->render();

        $this->assertTrue(gc_enabled());
    }

    public function testRenderingKeepsADisabledCollectorDisabled()
    {
        gc_disable();
        try {
            $session = (new HtmlRenderer())->createSession('<p>Text</p>', new RenderingContext(100, 50));
            $session->render();

            $this->assertFalse(gc_enabled());
        } finally {
            gc_enable();
        }
    }

    public function testRenderingLeavesFewerRootsThanStartACollection()
    {
        gc_enable();
        gc_collect_cycles();
        $session = (new HtmlRenderer())->createSession(str_repeat('<p>Some <b>text</b> with <a href="#">a link</a></p>', 300), new RenderingContext(400, 300));
        $session->render();

        $this->assertLessThan((new \ReflectionProperty(RenderingFrame::class, 'collectionThreshold'))->getValue(), gc_status()['roots']);
    }

    public function testChangedFramesLeaveNoCyclesToCollect()
    {
        gc_disable();
        try {
            $session = (new HtmlRenderer())->createSession('<select><option>One</option><option>Two</option></select>'.str_repeat('<p>Some <b>text</b> with <a href="#">a link</a></p>', 20), new RenderingContext(400, 300));
            $session->render();
            gc_collect_cycles();
            $session->getDocument()->querySelector('p')->classList->add('changed');
            $session->render();

            $this->assertSame(0, gc_collect_cycles());
        } finally {
            gc_enable();
        }
    }

    public function testATypicalDocumentLeavesNoCyclesToCollect()
    {
        gc_disable();
        try {
            (new HtmlRenderer())->render('<p>Warm-up</p>', new RenderingContext(400, 300));
            gc_collect_cycles();
            $result = (new HtmlRenderer())->render(self::TYPICAL_DOCUMENT, new RenderingContext(400, 300));

            $this->assertNotEmpty($result->getDisplayList());
            $this->assertSame(0, gc_collect_cycles());
        } finally {
            gc_enable();
        }
    }

    public function testADroppedSessionIsFreedWithoutTheCollector()
    {
        gc_disable();
        try {
            $session = (new HtmlRenderer())->createSession('<select><option>One</option></select><details open><summary>S</summary><p>Some <b>text</b></p></details>', new RenderingContext(400, 300));
            $session->render();
            $session->getDocument()->querySelector('p')->classList->add('changed');
            $session->render();
            $reference = \WeakReference::create($session);
            unset($session);

            $this->assertNull($reference->get());
        } finally {
            gc_enable();
        }
    }
}
