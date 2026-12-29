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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class EmbeddedScrollRevealCoreTest extends TestCase
{
    #[DataProvider('viewports')]
    public function testRevealingAChildTargetScrollsTheAncestorDocumentViewports(float $width, float $height, float $dpr, string $transform)
    {
        $html = '<p style="margin:0">'.str_repeat('Line<br>', 12).'</p><input id="deep" style="height:4px;padding:0;border:0">';
        for ($depth = 0; $depth < 3; ++$depth) {
            $html = '<iframe style="width:240px;height:80px;overflow:auto;'.$transform.'" srcdoc="'.htmlspecialchars($html).'"></iframe>';
        }
        $root = (new HtmlRenderer())->createSession($html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $leaf = $root;
        $sources = [];
        $owners = [];
        for ($depth = 0; $depth < 3; ++$depth) {
            $sources[] = [$leaf->getDocument(), $leaf->getDocument()->saveHtml()];
            $frame = $leaf->getDocument()->querySelector('iframe');
            $owners[] = [$leaf, $frame];
            $leaf = $leaf->getEmbeddedSession($frame);
        }
        $target = $leaf->getDocument()->getElementById('deep');
        $sources[] = [$leaf->getDocument(), $leaf->getDocument()->saveHtml()];
        $leaf->scrollIntoView($target);
        $hits = [];
        for ($y = 0.5; $y < 300.0; ++$y) {
            if (self::targetAt($root, 50.5, $y) === $target) {
                $hits[] = $y;
            }
        }
        $this->assertNotSame([], $hits);
        $this->assertGreaterThan(0.0, $leaf->getScroll($leaf->getDocument()->documentElement)[1]);
        foreach ($sources as [$document,$source]) {
            $this->assertSame($source, $document->saveHtml());
        }
        $offsets = \array_map(static fn ($owner) => $owner[0]->getScroll($owner[0]->getDocument()->documentElement), $owners);
        $leaf->scrollIntoView($target);
        $this->assertSame($offsets, \array_map(static fn ($owner) => $owner[0]->getScroll($owner[0]->getDocument()->documentElement), $owners));
    }

    public function testEmbeddedContentBoundsUseAllTransformedCornersAndRetainFractions()
    {
        $session = (new HtmlRenderer())->createSession('<style>html,body{margin:0}</style><iframe style="display:block;width:100px;height:40px;padding:3.5px;border:2px solid;transform:matrix(1,.25,.5,1,12.5,7.25);transform-origin:0 0" srcdoc=""></iframe>', new RenderingContext(390, 844));
        $frame = $session->getDocument()->querySelector('iframe');
        $result = $session->render();
        $bounds = $result->getViewportBounds($frame, new Rect(2.5, 3.25, 10.5, 5.5));
        $this->assertEquals(new Rect(24.875, 18.0, 13.25, 8.125), $bounds);
        $this->assertSame([2.5, 3.25], $result->getContentPoint($frame, 24.875, 18.0, true));
    }

    public static function viewports(): iterable
    {
        foreach ([[390.0, 844.0], [768.0, 1024.0], [1440.0, 900.0]] as [$width,$height]) {
            foreach ([1.0, 2.0] as $dpr) {
                foreach (['', 'transform:translate(0.5px,2.25px) scale(0.9);transform-origin:0 0'] as $transform) {
                    yield [$width, $height, $dpr, $transform];
                }
            }
        }
    }

    private static function targetAt(RenderSession $session, float $x, float $y): ?\Dom\Element
    {
        $result = $session->render();
        $target = $result->getElementAt($x, $y);
        if (null !== $target && 'iframe' === $target->localName && null !== $point = $result->getContentPoint($target, $x, $y)) {
            $child = $session->getEmbeddedSession($target);
            if (null !== $child) {
                return self::targetAt($child, $point[0], $point[1]);
            }
        }

        return $target;
    }
}
