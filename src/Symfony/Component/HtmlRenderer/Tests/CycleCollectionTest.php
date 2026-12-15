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
    public function testRenderingKeepsTheCollectorEnabled()
    {
        gc_enable();
        $session = (new HtmlRenderer())->createSession('<p>Text</p>', new RenderingContext(100, 50));
        $session->render();

        self::assertTrue(gc_enabled());
    }

    public function testRenderingKeepsADisabledCollectorDisabled()
    {
        gc_disable();
        try {
            $session = (new HtmlRenderer())->createSession('<p>Text</p>', new RenderingContext(100, 50));
            $session->render();

            self::assertFalse(gc_enabled());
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

        self::assertLessThan((new \ReflectionProperty(RenderingFrame::class, 'collectionThreshold'))->getValue(), gc_status()['roots']);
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

            self::assertSame(0, gc_collect_cycles());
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

            self::assertNull($reference->get());
        } finally {
            gc_enable();
        }
    }
}
