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
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class OverflowClipTest extends TestCase
{
    public function testOverflowClipsChildrenAtPaddingEdgeWhileBorderRemainsPaintedAndHitTestable()
    {
        foreach (['hidden', 'clip'] as $overflow) {
            $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><main><div></div></main>');
            $owner = $document->querySelector('main');
            $child = $document->querySelector('div');
            $box = new Box($owner, 'block', ['width' => '20px', 'height' => '20px', 'border-width' => '5px', 'overflow' => $overflow], [new Box($child, 'block', ['width' => '30px', 'height' => '10px', 'margin-left' => '-10px', 'background-color' => 'red'])]);
            $layout = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 100, 100);
            $operations = (new Painter())->paint($layout)->getOperations();
            $clips = array_values(array_filter($operations, static fn (array $op): bool => 'push-clip' === $op['type']));
            $this->assertSame(5.0, $clips[0]['x']);
            $this->assertSame(5.0, $clips[0]['y']);
            $this->assertSame(20.0, $clips[0]['width']);
            $this->assertSame('border', $operations[0]['type']);
            $result = new RenderingResult($document, new \SplObjectStorage(), $layout, (new Painter())->paint($layout));
            $this->assertSame($owner, $result->getElementAt(2, 6));
            $this->assertSame($child, $result->getElementAt(6, 6));
        }
    }

    public function testOverflowLeavesAnInlineBoxAloneButNotAFlexItemOrAnInlineRoot()
    {
        $clips = static function (string $html): array {
            $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 100));
            $result = $session->render();
            $clips = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'push-clip' === $op['type']));

            return [\array_map(static fn (array $op): array => [$op['x'], $op['y'], $op['width'], $op['height']], $clips), null !== $result->getScrollGeometry($session->getDocument()->getElementById('s'))];
        };

        // Like Chrome, an inline box is no block container: overflow neither clips its content nor makes it scroll
        $this->assertSame([[], false], $clips('<!doctype html><body style="margin:0"><p>x<span id="s" style="overflow:hidden">a<i style="display:inline-block;width:20px;height:40px;vertical-align:top"></i>b</span>y</p>'));
        // while a flex item is one
        $this->assertSame([[[0.0, 0.0, 30.0, 20.0]], true], $clips('<!doctype html><body style="margin:0"><div style="display:flex"><span id="s" style="overflow:hidden;height:20px;width:30px;line-height:40px">longtext longtext</span></div>'));
        // and so is the root, whatever its display
        $this->assertSame([[[0.0, 0.0, 300.0, 100.0]], false], $clips('<!doctype html><style>html{display:inline}</style><body style="margin:0"><p id="s" style="height:300px">x</p>'));
    }
}
