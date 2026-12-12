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
use Symfony\Component\HtmlRenderer\Html\ShadowRendering;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry;
use Symfony\Component\HtmlRenderer\Paint\MaskGeometry;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;

final class MaskPaintingTest extends TestCase
{
    public function testMaskIsAResolvedPaintGroupAndKeepsHitOwnership()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><main><section><button id="inside">Inside</button></section><button id="after">After</button></main>');
        $inside = $document->getElementById('inside');
        $after = $document->getElementById('after');
        $mask = $this->mask();
        $child = new Fragment($inside, new Rect(10, 20, 32, 32), ['position' => 'absolute', 'z-index' => '100'], 'Inside');
        $masked = $this->fragment($document->querySelector('section'), ['background-color' => 'red'], [$child], $mask);
        $root = new Fragment($document->querySelector('main'), new Rect(0, 0, 100, 100), [], null, [$masked, new Fragment($after, new Rect(10, 20, 32, 32), ['position' => 'absolute', 'z-index' => '2'], 'After')]);
        $list = (new Painter())->paint($root);
        self::assertSame(['push-mask', 'rectangle', 'text', 'pop-mask', 'text'], array_column($list->getOperations(), 'type'));
        self::assertSame(['Inside', 'After'], array_column($list->getOperations(), 'text'));
        $operation = $list->getOperations()[0];
        self::assertSame(10.0, $operation['x']);
        self::assertSame(20.0, $operation['y']);
        self::assertSame(['data' => $mask->image->data, 'mime-type' => 'image/svg+xml'], $operation['source']);
        self::assertSame($mask->pattern, $operation['pattern']);
        self::assertSame(['x' => 10.0, 'y' => 20.0, 'width' => 32.0, 'height' => 32.0], $operation['clip']);
        self::assertSame('alpha', $operation['mode']);
        self::assertSame($after, (new RenderingResult($document, new \SplObjectStorage(), $root, $list))->hitTest(11, 21));
        $own = new RenderingResult($document, new \SplObjectStorage(), $masked, (new Painter())->paint($masked));
        self::assertSame($inside, $own->hitTest(11, 21));
    }

    public function testUnavailableMaskKeepsTheGroupAndHasNoHitClip()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><button>Content</button>');
        $node = $document->querySelector('button');
        $fragment = $this->fragment($node, ['background-color' => 'red'], [new Fragment($node, new Rect(10, 20, 32, 32), [], 'Content')], $this->mask(false));
        $list = (new Painter())->paint($fragment);
        self::assertSame(['push-mask', 'rectangle', 'text', 'pop-mask'], array_column($list->getOperations(), 'type'));
        self::assertNull($list->getOperations()[0]['source']);
        self::assertSame($node, (new RenderingResult($document, new \SplObjectStorage(), $fragment, $list))->hitTest(11, 21));
    }

    public function testMaskFollowsFilterAndPrecedesGroupOpacity()
    {
        $fragment = $this->fragment(null, ['background-color' => 'red', 'opacity' => '.5', 'filter' => 'invert(1)'], [], $this->mask());
        self::assertSame(['push-opacity', 'push-mask', 'push-filter', 'rectangle', 'pop-filter', 'pop-mask', 'pop-opacity'], array_column((new Painter())->paint($fragment)->getOperations(), 'type'));
    }

    public function testShadowOwnerMappingPreservesUsedMaskAndNoMaskOutputIsUnchanged()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div></div>');
        $original = $document->querySelector('div');
        $visual = $original->cloneNode();
        $owners = new \SplObjectStorage();
        $owners[$visual] = $original;
        $mask = $this->mask();
        $mapped = ShadowRendering::fragment($this->fragment($visual, [], [], $mask), $owners);
        self::assertSame($original, $mapped->node);
        self::assertSame($mask, $mapped->mask);
        self::assertSame([['type' => 'rectangle', 'x' => 10.0, 'y' => 20.0, 'width' => 32.0, 'height' => 32.0, 'color' => 'red']], (new Painter())->paint(new Fragment(null, new Rect(10, 20, 32, 32), ['background-color' => 'red']))->getOperations());
    }

    private function mask(bool $available = true): MaskGeometry
    {
        $image = $available ? ImageResource::fromString('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><circle cx="8" cy="8" r="8"/></svg>') : null;
        $axis = BackgroundGeometry::axis(0, 32, 32, ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], 'no-repeat');

        return new MaskGeometry($image, new Rect(0, 0, 32, 32), ['x' => $axis, 'y' => $axis]);
    }

    private function fragment(?\Dom\Node $node, array $style, array $children, MaskGeometry $mask): Fragment
    {
        return new Fragment($node, new Rect(10, 20, 32, 32), $style, null, $children, null, null, [], null, null, null, null, null, null, null, null, null, null, null, null, $mask);
    }
}
