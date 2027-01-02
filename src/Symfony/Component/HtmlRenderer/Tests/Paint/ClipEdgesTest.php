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
use Symfony\Component\HtmlRenderer\Html\EmbeddedDocuments;
use Symfony\Component\HtmlRenderer\Paint\BackgroundCompositor;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;

final class ClipEdgesTest extends TestCase
{
    public function testExplicitEdgesOverrideAxisAndRetainAncestorBounds()
    {
        $outer = ['type' => 'push-clip', 'x' => 0.0, 'y' => 0.0, 'width' => 16.0, 'height' => 8.0, 'clip-y' => false];
        $inner = ['type' => 'push-clip', 'x' => 8.0, 'y' => 0.0, 'width' => 8.0, 'height' => 8.0, 'clip-x' => false, 'clip-left' => true, 'clip-y' => false];
        $rect = ['type' => 'rectangle', 'x' => 0.0, 'y' => -20.0, 'width' => 24.0, 'height' => 40.0, 'color' => 'rgba(255,0,0,.5)'];
        $ops = [$outer, $inner, $rect, ['type' => 'pop-clip'], ['type' => 'pop-clip']];
        $image = static fn (): array => [[0.0, 0.0, 0.0], 0.0];
        $this->assertSame(0.0, BackgroundCompositor::sample($ops, 4, -6, $image)[1]);
        $this->assertSame(.5, BackgroundCompositor::sample($ops, 12, -6, $image)[1]);
        $this->assertSame(0.0, BackgroundCompositor::sample($ops, 20, -6, $image)[1]);
        $this->assertSame(.5, BackgroundCompositor::sample([$inner, $rect, ['type' => 'pop-clip']], 20, -6, $image)[1]);
    }

    public function testEmbeddedDocumentKeepsLocalEdgeFlagsAndOuterClip()
    {
        $edge = ['type' => 'push-clip', 'x' => 8.0, 'y' => 0.0, 'width' => 8.0, 'height' => 8.0, 'clip-left' => false, 'clip-right' => true, 'clip-y' => false];
        $ops = EmbeddedDocuments::place(new DisplayList([$edge, ['type' => 'pop-clip']]), new Rect(10, 20, 30, 40));
        $this->assertSame($edge, $ops[2]);
        $this->assertSame(['type' => 'push-clip', 'x' => 10.0, 'y' => 20.0, 'width' => 30.0, 'height' => 40.0, 'clip-x' => true, 'clip-y' => true], $ops[0]);
    }
}
