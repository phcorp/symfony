<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LazyTranslation;

final class LazyTranslationTest extends TestCase
{
    public function testACopyOfACopyMovesTheFirstFragmentByBothOffsets()
    {
        $source = new Fragment(null, new Rect(1, 2, 3, 4), [], null, [new Fragment(null, new Rect(1, 2, 1, 1))]);
        $copy = LazyTranslation::translate($source, 10, 20);
        $twice = LazyTranslation::translate($copy, 100, 200);
        $class = new \ReflectionClass(Fragment::class);

        $this->assertSame([$source, 110.0, 220.0], LazyTranslation::of($twice));
        $this->assertSame($source, LazyTranslation::origin($twice));
        $this->assertTrue($class->isUninitializedLazyObject($twice));
        $this->assertSame(111.0, $twice->bounds->x);
        $this->assertSame(222.0, $twice->bounds->y);
    }

    public function testWalkingBoundsGivesThoseOfTheCopiesWithoutBuildingThem()
    {
        $document = \Dom\HTMLDocument::createEmpty();
        $node = static fn (string $name): \Dom\Element => $document->createElement($name);
        $fixed = new Fragment($node('fixed'), new Rect(5, 5, 1, 1), ['position' => 'fixed'], null, [new Fragment($node('in-fixed'), new Rect(6, 6, 1, 1))]);
        // A fixed box moves with a containing block that a transform makes fixed
        $contained = new Fragment($node('contained'), new Rect(7, 7, 1, 1), ['transform' => 'scale(2)'], null, [new Fragment($node('fixed-inside'), new Rect(8, 8, 1, 1), ['position' => 'fixed'])]);
        $source = new Fragment($node('root'), new Rect(1, 2, 3, 4), [], null, [
            new Fragment($node('child'), new Rect(1, 2, 1, 1), [], null, [new Fragment($node('grandchild'), new Rect(0.1, 0.2, 1, 1))]),
            $fixed,
            $contained,
            new Fragment($node('layer'), new Rect(9, 9, 1, 1), [], null, [], null, null, [], null, null, 1),
            new Fragment($node('marker'), new Rect(3, 3, 1, 1), [], null, [], null, null, [], null, '::marker'),
        ]);
        // Offsets whose sum rounds otherwise than adding them one after the other, as copies do
        $twice = LazyTranslation::translate(LazyTranslation::translate($source, 0.7, 20), 0.1, 200.7);
        $walked = [];
        LazyTranslation::walkBounds($twice, static function (\Dom\Node $node, ?string $pseudoElement, Rect $bounds) use (&$walked): void {
            $walked[] = [$node->nodeName, $pseudoElement, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]];
        });
        $class = new \ReflectionClass(Fragment::class);

        $this->assertTrue($class->isUninitializedLazyObject($twice));
        // Reading builds the copies, whose bounds the walk gave in the same order
        $read = [];
        $visit = static function (Fragment $fragment) use (&$visit, &$read): void {
            $read[] = [$fragment->node->nodeName, $fragment->pseudoElement, [$fragment->bounds->x, $fragment->bounds->y, $fragment->bounds->width, $fragment->bounds->height]];
            \array_map($visit, $fragment->children);
        };
        $visit($twice);
        $this->assertSame($read, $walked);
        $this->assertSame(['ROOT', 'CHILD', 'GRANDCHILD', 'FIXED', 'IN-FIXED', 'CONTAINED', 'FIXED-INSIDE', 'LAYER', 'MARKER'], array_column($walked, 0));
        $this->assertSame([(1 + 0.7) + 0.1, (2 + 20.0) + 200.7, 3.0, 4.0], $walked[0][2]);
        $this->assertSame([5.0, 5.0, 1.0, 1.0], $walked[3][2]);
        $this->assertSame([(8 + 0.7) + 0.1, (8 + 20.0) + 200.7, 1.0, 1.0], $walked[6][2]);
        $this->assertSame([9.0, 9.0, 1.0, 1.0], $walked[7][2]);
    }

    public function testAFragmentThatCopiesNoneHasNoOrigin()
    {
        $fragment = new Fragment(null, new Rect(0, 0, 1, 1));

        $this->assertNull(LazyTranslation::of($fragment));
        $this->assertSame($fragment, LazyTranslation::origin($fragment));
        $this->assertTrue(LazyTranslation::isBuilt($fragment));
    }
}
